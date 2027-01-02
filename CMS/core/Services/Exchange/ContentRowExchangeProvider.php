<?php
/**
 * Export/Import von Seiten (`pages`, Typ `page`) und Beiträgen (`posts`, Typ `post`) samt Übersetzung (EN-Spalten),
 * SEO-Feldern, Kategorien und Schlagwörtern.
 *
 * Filter: Status und Zeitraum (Änderungsdatum). Inhalte im Papierkorb werden nicht exportiert.
 * Import: Konfliktschlüssel ist der Slug; `skip` ordnet zu, `overwrite` überschreibt die vorhandene Seite bzw. den
 * Beitrag, `rename` legt mit freiem Slug an. Autoren über die Autorenzuordnung, Kategorien/Schlagwörter über die
 * zuvor importierten Begriffe, Medienadressen werden umgeschrieben und Editor.js-Inhalte erneut bereinigt.
 * „Als Entwurf importieren“ setzt den Status auf `draft`. Nach dem Speichern laufen die normalen Speicher-Hooks
 * (Suchindex, Verwendungen, Übersetzungsstatus).
 *
 * 4.3.5: Das öffentliche Aktualisierungsdatum (`content_updated_at`, Update-Badge) und die Kennzeichnung „Anzeige“
 * (`post_meta_json` → `_cms.sponsored`, geprüft) überstehen Export und Import. Ein Import entfernt eine gespeicherte
 * Kennzeichnung nie (S-04, D435-14): Fehlt sie im Datensatz (z. B. älterer Export), bleibt die des vorhandenen Beitrags.
 * Jede übernommene Änderung schreibt `post.sponsored_changed` mit `source = import` (S-03).
 *
 * 4.4.0 (V44-01): Eigene Felder (`custom_fields_json`) laufen über CustomFieldService: Nur exportierbare Felder mit Definition
 * gelangen ins Paket, beim Import wird jeder Wert gegen die Definition dieser Installation geprüft.
 *
 * 4.4.6: Ablauf und Wiedervorlage reisen mit, ebenso die SEO-Angaben des deutschen Inhalts als Block `seo`. Kategorien und
 * Schlagwörter stehen zusätzlich mit ihrer Adresse im Paket (`category_slugs`, `tag_slugs`), damit sie sich auch ohne eigenen
 * Export der Begriffe zuordnen lassen. Vor dem Überschreiben entsteht eine Revision.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

use CMS\Database;
use CMS\Hooks;
use CMS\PageManager;
use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessExchange;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\PostRevisionService;
use CMS\Services\SEOService;
use CMS\Services\TranslationStatusService;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\SponsoredContentService;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\ContentTypes\ExchangeProvider;
use CMS\Services\ContentTypes\ExportBatch;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\ContentTypes\ImportPreview;
use CMS\Services\ContentTypes\ImportResult;
use CMS\Services\ContentTypes\PreviewsInBatches;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\FeatureHooks\SponsoredContentHooks;
use CMS\Services\SEO\SeoMetaRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentRowExchangeProvider implements ExchangeProvider, PreviewsInBatches
{
    public const STATUSES = ['published', 'draft', 'private', 'scheduled', 'pending'];

    /** Spalten, die exportiert werden (sofern vorhanden). */
    private const COLUMNS = [
        'page' => ['title', 'title_en', 'slug', 'slug_en', 'content', 'content_en', 'excerpt', 'status', 'hide_title', 'show_title_toc',
            'featured_image', 'meta_title', 'meta_description', 'page_template', 'page_meta_json', 'custom_fields_json', 'author_id', 'category_id',
            'created_at', 'updated_at', 'published_at', 'planned_at', 'content_updated_at', 'expires_at', 'review_due_at'],
        'post' => ['title', 'title_en', 'slug', 'slug_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'featured_image', 'status',
            'author_id', 'author_display_name', 'author_display_url', 'post_template', 'post_meta_json', 'custom_fields_json', 'category_id', 'tags',
            'allow_comments', 'meta_title', 'meta_description', 'created_at', 'updated_at', 'published_at', 'planned_at', 'content_updated_at', 'expires_at', 'review_due_at'],
    ];

    private Database $db;
    private string $prefix;
    /** @var list<string>|null */
    private ?array $columns = null;
    private ?SlugPreload $preload = null;

    /** @param 'page'|'post' $type */
    public function __construct(private readonly string $type)
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    public function type(): string
    {
        return $this->type;
    }

    public function label(): string
    {
        return (string) __('exchange.type.' . $this->type);
    }

    public function capability(): string
    {
        return $this->type === 'page' ? 'manage_pages' : 'edit_all_posts';
    }

    public function importPriority(): int
    {
        return $this->type === 'page' ? 50 : 51;
    }

    public function countExport(ExchangeFilter $filter): int
    {
        [$where, $params] = $this->where($filter);

        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table()} WHERE {$where}", $params);
    }

    public function exportBatch(ExchangeFilter $filter, int $cursor, int $limit): ExportBatch
    {
        $limit = max(1, min(200, $limit));
        [$where, $params] = $this->where($filter);
        $columns = implode(', ', array_merge(['id'], $this->columns()));
        $rows = $this->db->execute(
            "SELECT {$columns} FROM {$this->table()} WHERE {$where} AND id > ? ORDER BY id ASC LIMIT ?",
            array_merge($params, [$cursor, $limit + 1])
        )->fetchAll(\PDO::FETCH_ASSOC);
        $done = count($rows) <= $limit;
        $rows = array_slice($rows, 0, $limit);

        $records = [];
        $next = $cursor;
        foreach ($rows as $row) {
            $next = (int) $row['id'];
            $row['id'] = (int) $row['id'];
            $translations = TranslationExchange::export($this->type, $row['id'], TranslationStatusService::sourceHash($row), $row);
            if ($translations !== []) {
                $row['translations'] = $translations;
            }
            if (array_key_exists('custom_fields_json', $row)) {
                $row['custom_fields_json'] = CustomFieldService::getInstance()->exportJson($row['custom_fields_json'] !== null ? (string) $row['custom_fields_json'] : null);
            }
            if ($this->type === 'post') {
                $row['category_ids'] = array_map('intval', $this->db->get_col("SELECT category_id FROM {$this->prefix}post_category_rel WHERE post_id = ?", [$row['id']]) ?: []);
                $row['tag_ids'] = array_map('intval', $this->db->get_col("SELECT tag_id FROM {$this->prefix}post_tag_rel WHERE post_id = ?", [$row['id']]) ?: []);
            }
            $row['seo'] = SEOService::getInstance()->getContentMeta($this->type, $row['id']);
            $records[] = $row;
        }
        $records = $this->withTermSlugs($records);

        return new ExportBatch($records, [], $next, $done);
    }

    public function preparePreview(array $records): void
    {
        $this->preload = $records !== [] ? new SlugPreload() : null;
        $this->preload?->load($this->table(), 'slug', array_map(static fn (array $record): string => ExchangeSupport::slug((string) ($record['slug'] ?? ''), ExchangeSupport::text($record['title'] ?? '', 255)), $records));
    }

    public function preview(array $record, ImportContext $context): ImportPreview
    {
        $title = ExchangeSupport::text($record['title'] ?? '', 255);
        $slug = ExchangeSupport::slug((string) ($record['slug'] ?? ''), $title);
        if ($title === '' || $slug === '') {
            return new ImportPreview(ImportPreview::ACTION_INVALID, $title !== '' ? $title : '#' . (int) ($record['id'] ?? 0), '', (string) __('exchange.error.invalid_record'));
        }

        return $this->idBySlug($slug) !== null
            ? new ImportPreview(ImportPreview::ACTION_CONFLICT, $title, $slug, (string) __('exchange.preview.slug_exists'))
            : new ImportPreview(ImportPreview::ACTION_CREATE, $title, $slug);
    }

    public function import(array $record, ImportContext $context): ImportResult
    {
        $target = fn (): ?int => $this->idBySlug(ExchangeSupport::slug((string) ($record['slug'] ?? ''), ExchangeSupport::text($record['title'] ?? '', 255)));

        return TranslationExchange::exclusive($this->type, $target, $record['translations'] ?? null, $context, fn (): ImportResult => $this->write($record, $context));
    }

    /** @param array<string, mixed> $record */
    private function write(array $record, ImportContext $context): ImportResult
    {
        // 4.6.1: Ein Import kennt keinen Bereich.
        $refused = ContentRights::siteWideRefusal($context->userId);
        if ($refused !== null) {
            return new ImportResult(ImportResult::FAILED, null, $refused);
        }
        $preview = $this->preview($record, $context);
        if ($preview->action === ImportPreview::ACTION_INVALID) {
            return new ImportResult(ImportResult::FAILED, null, $preview->message);
        }

        $oldId = (int) ($record['id'] ?? 0);
        $values = $this->values($record, $context);
        // Seiten kennen keinen Veröffentlichungstermin (4.4.6): Ein künftiges Datum würde sie sofort zeigen, deshalb als Entwurf.
        $postponed = $this->type === 'page' && ($values['status'] ?? '') === 'published' && (string) ($values['published_at'] ?? '') > date('Y-m-d H:i:s');
        if ($postponed) {
            $values = ['status' => 'draft', 'published_at' => null] + $values;
        }
        // Freigabepflicht (4.5.0): Ohne Freigaberecht legt ein Import nur Entwürfe an und ersetzt nichts Veröffentlichtes.
        $held = ContentStatus::isPublishing((string) ($values['status'] ?? '')) && PublishGate::instance()->holdsNew($this->type);
        if ($held) {
            $values['status'] = ContentStatus::DRAFT;
        }
        $slug = $preview->conflictKey;
        $status = ImportResult::CREATED;
        $targetId = 0;

        if ($preview->action === ImportPreview::ACTION_CONFLICT) {
            $existing = $this->idBySlug($slug);
            if ($existing !== null && $context->conflictStrategy === ImportContext::STRATEGY_SKIP) {
                $context->map($this->type, $oldId, $existing);

                return new ImportResult(ImportResult::SKIPPED, $existing, $preview->message);
            }
            if ($existing !== null && $context->conflictStrategy === ImportContext::STRATEGY_OVERWRITE) {
                if (PublishGate::instance()->heldIds($this->type, [$existing]) !== []) {
                    $context->map($this->type, $oldId, $existing);

                    return new ImportResult(ImportResult::FAILED, $existing, ContentDraftService::text('held_refused'));
                }
                // Release-Paket (4.5.1): Ein Import soll nicht vorab zeigen, was mit dem Paket erscheint.
                $row = ReleaseService::isUsed() ? $this->db->execute("SELECT status, published_at FROM {$this->table()} WHERE id = ?", [$existing])->fetch(\PDO::FETCH_ASSOC) : null;
                $inRelease = is_array($row) ? ReleaseService::getInstance()->saveRefusal($this->type, $existing, (string) $row['status'], $row['published_at'], (string) ($values['status'] ?? ''), $values['published_at'] ?? null) : null;
                if ($inRelease !== null) {
                    $context->map($this->type, $oldId, $existing);

                    return new ImportResult(ImportResult::FAILED, $existing, $inRelease);
                }
                $targetId = $existing;
                $status = ImportResult::UPDATED;
            } else {
                $slug = $this->freeSlug($slug);
                $status = ImportResult::RENAMED;
            }
        }
        $values['slug'] = $slug;
        if (!empty($values['slug_en']) && $this->slugEnTaken((string) $values['slug_en'], $targetId)) {
            $values['slug_en'] = null;
        }
        $notices = $this->resolveCategory($values, $record, $context);
        // Zugriffsregeln (4.6.1, D46-50): Ersetzt das Paket die Kategorie, darf der Inhalt dadurch nicht ohne das Recht dazu offener werden.
        $opened = $targetId > 0 && array_key_exists('category_id', $values) ? AccessChange::categoryRefusal($context->userId, $this->type, $targetId, (int) $values['category_id'], $slug) : null;
        if ($opened !== null) {
            $context->map($this->type, $oldId, $targetId);

            return new ImportResult(ImportResult::FAILED, $targetId, $opened['error']);
        }
        $blocks = $targetId > 0 && RuleFlags::hasAccessRules()
            ? AccessExchange::blockRefusal($this->type, (array) $this->db->get_row("SELECT * FROM {$this->table()} WHERE id = ?", [$targetId]), $values, $context) : null;
        if ($blocks !== null) {
            $context->map($this->type, $oldId, $targetId);

            return new ImportResult(ImportResult::FAILED, $targetId, $blocks);
        }
        $row = ($targetId > 0 && isset($record[AccessExchange::KEY]) ? AccessChange::row($this->type, $targetId) ?? [] : []) + ['author_id' => (int) ($values['author_id'] ?? 0)];
        $access = AccessExchange::forContent($this->type, $record, $context, array_intersect_key(['slug' => $slug] + $values, ['slug' => 1, 'category_id' => 1]) + $row);
        $values = $access['values'] + $values;
        if ($access['draft']) {
            $values['status'] = ContentStatus::DRAFT;
        }
        $sponsorship = $this->reconcileSponsorship($values, $targetId, $context);
        if (array_key_exists('custom_fields_json', $values)) {
            $stored = $targetId > 0 ? $this->db->get_var("SELECT custom_fields_json FROM {$this->table()} WHERE id = ? LIMIT 1", [$targetId]) : null;
            $values['custom_fields_json'] = CustomFieldService::getInstance()->importJson($values['custom_fields_json'], is_string($stored) ? $stored : null, $context);
        }

        try {
            $seoService = SEOService::getInstance();
            $termNotices = [];
            $seo = is_array($record['seo'] ?? null) ? $this->seoValues($record, $context, $status === ImportResult::RENAMED) : null;
            $longUrls = $seo !== null && $this->dropLongUrls($seo);
            if ($targetId > 0) {
                $this->keepRevision($targetId);
                unset($values['created_at']);
                $values['updated_at'] = date('Y-m-d H:i:s');
            }
            // Zusammen oder gar nicht (4.4.6): Ein als fehlgeschlagen gemeldeter Inhalt bleibt nicht halb zurück.
            $newId = Transaction::run($this->db, function () use ($targetId, $values, $record, $context, $seo, $seoService, &$termNotices): int {
                $newId = $targetId;
                if ($targetId > 0) {
                    // update() wirft nicht: Ohne Prüfung bekäme der alte Text die Kategorien und SEO-Angaben des Pakets.
                    if (!$this->db->update($this->type === 'page' ? 'pages' : 'posts', $values, ['id' => $targetId])) {
                        throw new \RuntimeException('Inhalt nicht überschrieben.');
                    }
                } else {
                    $newId = $this->db->insert($this->type === 'page' ? 'pages' : 'posts', $values);
                    if (!is_int($newId) || $newId <= 0) {
                        return 0;
                    }
                }
                $termNotices = $this->type === 'post' ? $this->syncTerms($newId, $record, $context) : [];
                // Vor dem Speicher-Hook wie im Editor: Sitemap und Verwendungsindex lesen diese Angaben. Pakete ohne den Block
                // lassen die Angaben des Ziels stehen.
                if ($seo !== null) {
                    $seoService->saveContentMeta($this->type, $newId, $seo);
                }

                return $newId;
            });
            if ($newId <= 0) {
                return new ImportResult(ImportResult::FAILED, null, (string) __('exchange.error.save'));
            }
            array_push($notices, ...$termNotices);
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('exchange')->warning('Import eines Inhalts fehlgeschlagen.', ['type' => $this->type, 'exception' => $e->getMessage()]);

            return new ImportResult(ImportResult::FAILED, null, (string) __('exchange.error.save'));
        }

        $context->map($this->type, $oldId, $newId);
        if ($sponsorship !== null) {
            try {
                SponsoredContentService::getInstance()->forgetCache('post', $newId);
                SponsoredContentHooks::recordChange($newId, $sponsorship['old'], $sponsorship['new'], max(0, $context->userId), 'import');
            } catch (\Throwable) {
            }
        }
        try {
            Hooks::doAction($this->type === 'page' ? 'cms_after_page_save' : 'cms_after_post_save', $newId, $values, []);
        } catch (\Throwable) {
        }
        $translationNotice = TranslationExchange::import($this->type, $newId, $record['translations'] ?? null, $context);
        ApprovalRunService::getInstance()->afterImport($this->type, $newId, max(0, $context->userId));

        $messages = array_filter([
            $status === ImportResult::RENAMED ? sprintf((string) __('exchange.result.renamed'), $slug) : '',
            $postponed ? (string) __('exchange.result.page_postponed') : '',
        ]);

        return new ImportResult(
            $status,
            $newId,
            implode('; ', $messages),
            implode(' ', array_filter([
                $notices !== [] ? sprintf((string) __('exchange.notice.terms_missing'), implode(', ', array_unique($notices))) : '',
                $longUrls ? (string) __('exchange.notice.long_urls') : '',
                $held ? (string) __('exchange.notice.held') : '',
                $access['notice'],
                $translationNotice,
            ]))
        );
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    private function table(): string
    {
        return $this->prefix . ($this->type === 'page' ? 'pages' : 'posts');
    }

    /** @return list<string> */
    private function columns(): array
    {
        if ($this->columns !== null) {
            return $this->columns;
        }
        $existing = [];
        foreach ($this->db->execute("SHOW COLUMNS FROM {$this->table()}")->fetchAll(\PDO::FETCH_ASSOC) as $column) {
            $existing[(string) $column['Field']] = true;
        }

        return $this->columns = array_values(array_filter(self::COLUMNS[$this->type], static fn (string $column): bool => isset($existing[$column])));
    }

    /** @return array{0:string,1:list<mixed>} */
    private function where(ExchangeFilter $filter): array
    {
        $where = ['trashed_at IS NULL'];
        $params = [];
        $statuses = array_values(array_intersect(self::STATUSES, $filter->statuses));
        if ($statuses !== []) {
            $where[] = 'status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
            array_push($params, ...$statuses);
        }
        if ($filter->dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filter->dateFrom) === 1) {
            $where[] = 'updated_at >= ?';
            $params[] = $filter->dateFrom . ' 00:00:00';
        }
        if ($filter->dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filter->dateTo) === 1) {
            $where[] = 'updated_at <= ?';
            $params[] = $filter->dateTo . ' 23:59:59';
        }

        return [implode(' AND ', $where), $params];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function values(array $record, ImportContext $context): array
    {
        $values = [];
        foreach ($this->columns() as $column) {
            if (!array_key_exists($column, $record)) {
                continue;
            }
            $value = $record[$column];
            $values[$column] = match ($column) {
                'title', 'title_en', 'meta_title', 'author_display_name' => ExchangeSupport::text($value, 255),
                'slug_en' => ExchangeSupport::slug((string) $value, '') ?: null,
                'content', 'content_en' => ExchangeSupport::editorJson(ExchangeSupport::rewriteMedia(is_string($value) ? $value : '', $context)),
                'excerpt', 'excerpt_en', 'meta_description' => ExchangeSupport::text($value, 5000, true),
                'featured_image' => mb_substr(ExchangeSupport::rewriteMedia(ExchangeSupport::text($value, 500), $context), 0, 500),
                'author_display_url' => filter_var($value, FILTER_VALIDATE_URL) !== false ? mb_substr((string) $value, 0, 500) : '',
                'page_meta_json', 'post_meta_json' => $this->metaJson($value, $context),
                'custom_fields_json' => is_string($value) ? ExchangeSupport::rewriteMedia($value, $context) : null,
                'status' => in_array($value, self::STATUSES, true) ? $value : 'draft',
                'author_id' => $context->authorFor((int) $value),
                'category_id' => (int) $value > 0 ? (int) $value : null,
                'hide_title', 'show_title_toc', 'allow_comments' => (int) (bool) $value,
                'page_template', 'post_template' => preg_replace('/[^a-z0-9_\-]/i', '', (string) $value) ?: null,
                'tags' => ExchangeSupport::text($value, 500),
                'created_at', 'updated_at', 'published_at', 'planned_at', 'content_updated_at', 'expires_at', 'review_due_at' => self::dateTime($value),
                default => $value,
            };
        }
        if ($context->importAsDraft) {
            $values['status'] = 'draft';
        }
        if (($values['created_at'] ?? null) === null) {
            unset($values['created_at']);
        }

        return $values;
    }

    /**
     * Meta-JSON eines Datensatzes: nur gültiges JSON, Medienadressen umgeschrieben. Der reservierte Kernblock `_cms`
     * (4.3.5, S-04) wird nicht blind übernommen: Bei Beiträgen bleibt nur `_cms.sponsored`, geprüft über
     * `SponsoredContentService::normalizeStored()` (unbekannte Schlüssel und ungültige Werte fallen weg); `set_by` ist
     * das importierende Konto, weil Konto-IDs der Quellinstallation hier nichts bedeuten.
     */
    private function metaJson(mixed $value, ImportContext $context): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            return null;
        }

        $json = ExchangeSupport::rewriteMedia($value, $context);
        if (!array_key_exists(SponsoredContentService::META_NAMESPACE, $decoded)) {
            return $json;
        }

        $service = SponsoredContentService::getInstance();
        $sponsorship = $this->type === 'post' ? $service->fromMetaJson($json) : null;
        if ($sponsorship !== null) {
            $sponsorship['set_by'] = max(0, $context->userId);
            if ($sponsorship['set_at'] === '') {
                $sponsorship['set_at'] = date(DATE_ATOM);
            }
        }

        return $service->mergeIntoMetaJson($service->carryReservedNamespace($json, null), $sponsorship);
    }

    /**
     * Kennzeichnung „Anzeige“ des Ziels mit dem Import abgleichen (nur Beiträge, nur wenn der Datensatz `post_meta_json`
     * mitbringt; sonst bleibt die Spalte beim Überschreiben ohnehin unberührt). Bringt der Import gültiges Meta-JSON ohne
     * Kennzeichnung, entfernt er eine gespeicherte nach derselben Regel wie der Editor (D435-14): bei veröffentlichten
     * Beiträgen nur mit Veröffentlichungsrecht des importierenden Kontos, sonst bleibt sie. Ungültiges Meta-JSON lässt
     * sie stehen. Bei gleichen sichtbaren Angaben bleiben `set_by`/`set_at` des Bestands.
     *
     * @param array<string, mixed> $values Spaltenwerte, `post_meta_json` wird ggf. angepasst
     * @return array{old:?array,new:?array}|null alter und neuer Zustand für den Audit-Eintrag; `null` = nichts zu prüfen
     */
    private function reconcileSponsorship(array &$values, int $targetId, ImportContext $context): ?array
    {
        if ($this->type !== 'post' || !array_key_exists('post_meta_json', $values)) {
            return null;
        }

        $service = SponsoredContentService::getInstance();
        $importedJson = is_string($values['post_meta_json']) ? $values['post_meta_json'] : null;
        $old = null;
        $storedRow = null;
        if ($targetId > 0) {
            $row = $this->db->get_row("SELECT post_meta_json, status, author_id FROM {$this->table()} WHERE id = ? LIMIT 1", [$targetId]);
            $storedRow = $row !== null ? (array) $row : null;
            $old = $service->fromMetaJson(is_string($storedRow['post_meta_json'] ?? null) ? $storedRow['post_meta_json'] : null);
        }
        $new = $service->fromMetaJson($importedJson);

        // Ein Datensatz mit gültigem Meta-JSON ohne Kennzeichnung entfernt sie, wenn das importierende Konto das dürfte wie im
        // Editor (D435-14: bei veröffentlichten Beiträgen nur mit Veröffentlichungsrecht). Ungültiges JSON sagt nichts aus.
        $removable = $old !== null && $new === null && $importedJson !== null && is_array(json_decode($importedJson, true))
            && (($storedRow['status'] ?? '') !== 'published'
                || SponsoredContentHooks::mayRemove(max(0, $context->userId), (int) ($storedRow['author_id'] ?? 0)));

        if ($old !== null && $new === null && !$removable) {
            $new = $old;
            $values['post_meta_json'] = $service->mergeIntoMetaJson($importedJson, $old);
        } elseif ($old !== null && $new !== null && $service->sameDisclosure($old, $new)) {
            $new['set_by'] = $old['set_by'];
            $new['set_at'] = $old['set_at'];
            $values['post_meta_json'] = $service->mergeIntoMetaJson($importedJson, $new);
        }

        return ['old' => $old, 'new' => $new];
    }

    /**
     * Adressen der zugeordneten Begriffe je Datensatz, gesammelt gelesen.
     *
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    private function withTermSlugs(array $records): array
    {
        $slugs = ['category' => [], 'tag' => []];
        foreach (['category' => 'post_categories', 'tag' => 'post_tags'] as $term => $table) {
            $ids = array_values(array_unique(array_merge([], ...array_map(static fn (array $record): array => self::termIds($record, $term), $records))));
            foreach (array_chunk($ids, 500) as $chunk) {
                $slugs[$term] += $this->db->execute(
                    "SELECT id, slug FROM {$this->prefix}{$table} WHERE id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')',
                    $chunk
                )->fetchAll(\PDO::FETCH_KEY_PAIR) ?: [];
            }
        }
        foreach ($records as &$record) {
            foreach ($slugs as $term => $known) {
                $own = array_intersect_key($known, array_flip(self::termIds($record, $term)));
                if ($own !== []) {
                    $record[$term . '_slugs'] = $own;
                }
            }
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $record
     * @param 'category'|'tag'     $term
     * @return list<int>
     */
    private static function termIds(array $record, string $term): array
    {
        $ids = array_map('intval', array_filter(is_array($record[$term . '_ids'] ?? null) ? $record[$term . '_ids'] : [], 'is_scalar'));
        if ($term === 'category') {
            $ids[] = is_scalar($record['category_id'] ?? null) ? (int) $record['category_id'] : 0;
        }

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    /**
     * Begriff dieser Installation: der in diesem Lauf importierte, sonst der mit derselben Adresse. Die Nummer der Quelle gilt
     * hier nie, sie kann zu einem anderen Begriff gehören.
     *
     * @param array<string, mixed> $record
     * @param 'category'|'tag'     $term
     */
    private function resolveTerm(array $record, string $term, int $id, ImportContext $context): int
    {
        $target = (int) ($context->resolve($term, $id) ?? 0);
        $slug = self::termSlug($record, $term, $id);
        if ($target <= 0 && $slug !== '') {
            $table = $this->prefix . ($term === 'category' ? 'post_categories' : 'post_tags');
            $target = (int) $this->db->get_var("SELECT id FROM {$table} WHERE slug = ? LIMIT 1", [$slug]);
        }

        return $target;
    }

    private static function termSlug(array $record, string $term, int $id): string
    {
        $slugs = is_array($record[$term . '_slugs'] ?? null) ? $record[$term . '_slugs'] : [];

        return is_string($slugs[$id] ?? null) ? $slugs[$id] : '';
    }

    /**
     * Hauptkategorie auflösen; ist sie hier unbekannt, bleibt die vorhandene Zuordnung stehen.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $record
     * @return list<string> unbekannte Begriffe
     */
    private function resolveCategory(array &$values, array $record, ImportContext $context): array
    {
        $id = (int) ($values['category_id'] ?? 0);
        if ($id <= 0) {
            return [];
        }
        $target = $this->resolveTerm($record, 'category', $id, $context);
        if ($target > 0) {
            $values['category_id'] = $target;

            return [];
        }
        unset($values['category_id']);

        return [self::termSlug($record, 'category', $id) ?: '#' . $id];
    }

    /**
     * Zuordnungen setzen. Leere Listen leeren, nicht auflösbare lassen den Bestand stehen.
     *
     * @param array<string, mixed> $record
     * @return list<string> unbekannte Begriffe
     */
    private function syncTerms(int $postId, array $record, ImportContext $context): array
    {
        $missing = [];
        foreach (['category', 'tag'] as $term) {
            $named = array_values(array_unique(array_filter(array_map('intval', array_filter(
                is_array($record[$term . '_ids'] ?? null) ? $record[$term . '_ids'] : [],
                'is_scalar'
            )))));
            $targets = [];
            foreach ($named as $id) {
                $target = $this->resolveTerm($record, $term, $id, $context);
                if ($target > 0) {
                    $targets[$target] = $target;
                } else {
                    $missing[] = self::termSlug($record, $term, $id) ?: '#' . $id;
                }
            }
            if ($named !== [] && $targets === []) {
                continue;
            }
            $this->db->execute("DELETE FROM {$this->prefix}post_{$term}_rel WHERE post_id = ?", [$postId]);
            foreach ($targets as $target) {
                $this->db->execute("INSERT INTO {$this->prefix}post_{$term}_rel (post_id, {$term}_id) VALUES (?, ?)", [$postId, $target]);
            }
        }

        return $missing;
    }

    /** Bisherigen Stand sichern, wie beim Speichern im Editor. Ein Fehler dabei verhindert das Überschreiben. */
    private function keepRevision(int $id): void
    {
        if ($this->type === 'page') {
            if (!PageManager::instance()->captureRevision($id)) {
                throw new \RuntimeException('Revision vor dem Überschreiben nicht gespeichert.');
            }

            return;
        }
        if (PostRevisionService::getInstance()->record($id, PostRevisionService::TYPE_BASELINE)['reason'] === 'failed') {
            throw new \RuntimeException('Revision vor dem Überschreiben nicht gespeichert.');
        }
    }

    /**
     * SEO-Angaben aus dem Paket: Bildadressen umschreiben, ein Canonical auf die Quellinstallation auf diese hier.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function seoValues(array $record, ImportContext $context, bool $renamed): array
    {
        $values = [];
        foreach ($record['seo'] as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $values[$key] = is_bool($value) || is_int($value) ? $value : ExchangeSupport::text($value, 5000, true);
            }
        }
        foreach (['og_image', 'twitter_image'] as $field) {
            $values[$field] = ExchangeSupport::rewriteMedia((string) ($values[$field] ?? ''), $context);
        }

        $canonical = (string) ($values['canonical_url'] ?? '');
        $source = rtrim((string) ($context->manifest['site_url'] ?? ''), '/');
        if ($source !== '' && ($canonical === $source || str_starts_with($canonical, $source . '/'))) {
            // Zusätzlich angelegt: Der eigene Canonical zeigte sonst auf den schon vorhandenen Inhalt.
            $own = $renamed && basename(rtrim($canonical, '/')) === basename((string) ($record['slug'] ?? ''));
            $values['canonical_url'] = $own ? '' : rtrim((string) SITE_URL, '/') . substr($canonical, strlen($source));
        }

        return $values;
    }

    /** Zu lange Adressen lehnt SeoMetaRepository ab, auch wenn erst die Domain des Ziels sie verlängert. Der Inhalt kommt dann ohne sie. */
    private function dropLongUrls(array &$seo): bool
    {
        $dropped = false;
        foreach (['canonical_url', 'og_image', 'twitter_image'] as $field) {
            if (mb_strlen(trim((string) ($seo[$field] ?? ''))) > SeoMetaRepository::MAX_URL_LENGTH) {
                $seo[$field] = '';
                $dropped = true;
            }
        }

        return $dropped;
    }

    private function idBySlug(string $slug): ?int
    {
        if ($this->preload?->knows($slug)) {
            return $this->preload->id($slug);
        }
        $id = $this->db->get_var("SELECT id FROM {$this->table()} WHERE slug = ? LIMIT 1", [$slug]);

        return $id !== null ? (int) $id : null;
    }

    private function slugEnTaken(string $slugEn, int $exceptId): bool
    {
        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table()} WHERE slug_en = ? AND id <> ?", [$slugEn, $exceptId]) > 0;
    }

    private function freeSlug(string $slug): string
    {
        for ($n = 2; $n < 1000; $n++) {
            $candidate = mb_substr($slug, 0, 180) . '-' . $n;
            if ($this->idBySlug($candidate) === null) {
                return $candidate;
            }
        }

        return $slug . '-' . bin2hex(random_bytes(3));
    }

    private static function dateTime(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $time = strtotime($value);

        return $time !== false ? date('Y-m-d H:i:s', $time) : null;
    }
}
