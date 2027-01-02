<?php
/**
 * Sprachfassungen im Austauschpaket (4.4.0, V44-02): als Feld `translations` im Datensatz von Seite, Beitrag und Eintrag.
 *
 * Deutsch und Englisch stehen wie bisher in den Spalten des Datensatzes; für Englisch reisen hier nur die SEO-Angaben mit.
 * Fassungen einer Sprache, die auf der Zielinstallation nicht eingeschaltet ist, werden gespeichert, aber nicht ausgeliefert.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Access\AccessExchange;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\ContentTypes\ImportResult;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Content\Translation\FeatureTranslation;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\TranslationStatusService;

if (!defined('ABSPATH')) {
    exit;
}

final class TranslationExchange
{
    /**
     * @param array<string, mixed>|null $source deutsche Fassung (4.5.0); damit gelten auch Fingerabdrücke aus früheren Versionen
     * @return list<array<string, mixed>> leer ohne weitere Sprachfassungen
     */
    public static function export(string $type, int $id, string $sourceVersion, ?array $source = null): array
    {
        $db = Database::instance();
        try {
            $rows = $db->execute(
                "SELECT locale, slug, title, content_json, excerpt, status, meta_json, source_version FROM {$db->getPrefix()}" . TranslationRepository::TABLE . "
                 WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale <> 'de' ORDER BY locale",
                [TranslationRepository::SITE_ID, $type, $id]
            )->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
        $records = [];
        foreach ($rows as $row) {
            $meta = json_decode((string) $row['meta_json'], true);
            $meta = is_array($meta) ? $meta : [];
            if ($row['locale'] === 'en' && !TranslationRepository::isTableOnly($type)) {
                if ($meta !== []) {
                    $records[] = ['locale' => 'en', 'meta' => $meta];
                }
                continue;
            }
            $records[] = [
                'locale' => (string) $row['locale'],
                'slug' => (string) $row['slug'],
                'title' => (string) $row['title'],
                'content' => (string) $row['content_json'],
                'excerpt' => (string) $row['excerpt'],
                'status' => (string) $row['status'],
                'meta' => $meta,
                'outdated' => (string) $row['source_version'] !== $sourceVersion && ($source === null || !TranslationStatusService::matchesSource((string) $row['source_version'], $source)),
            ];
        }

        return $records;
    }

    /**
     * Nach dem Speicher-Hook des Inhalts aufrufen: Der Spiegel der Spalten steht dann schon.
     *
     * @return string Hinweis auf Sprachfassungen, die wegen ihrer Blockregeln beim alten Stand blieben (4.6.1); sonst leer
     */
    public static function import(string $type, int $id, mixed $records, ImportContext $context): string
    {
        $source = TranslationRepository::TYPES[$type] ?? null;
        if (!is_array($records) || $records === [] || $source === null || $id <= 0) {
            return '';
        }
        $db = Database::instance();
        $entity = $db->execute("SELECT * FROM {$db->getPrefix()}{$source['table']} WHERE id = ?", [$id])->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($entity)) {
            return '';
        }
        $entity = FeatureTranslation::source($type, $entity);
        $repository = TranslationRepository::getInstance();
        $scopeId = $source['scope'] !== '' ? (int) $entity[$source['scope']] : 0;
        // Freigabepflicht (4.5.0): Ohne Freigaberecht bleiben auch die Sprachfassungen Entwürfe.
        $workflowType = $type === 'content_entry' ? ContentEntryRepository::getInstance()->typeOf($id)->key ?? '' : $type;
        $draftsOnly = $context->importAsDraft || PublishGate::instance()->holdsNew($workflowType);
        $notices = [];
        foreach (array_slice($records, 0, count(LocaleRegistry::KNOWN)) as $record) {
            $locale = is_array($record) && is_string($record['locale'] ?? null) ? $record['locale'] : '';
            if (!isset(LocaleRegistry::KNOWN[$locale]) || $locale === LocaleRegistry::SOURCE) {
                continue;
            }
            $meta = [];
            foreach (FeatureTranslation::metaFields($type) as $field => $max) {
                $value = is_array($record['meta'] ?? null) ? ExchangeSupport::text($record['meta'][$field] ?? '', $max) : '';
                $meta[$field] = in_array($field, ['og_image', 'twitter_image'], true) ? ExchangeSupport::rewriteMedia($value, $context) : $value;
                if (in_array($field, ['canonical_url', 'og_image', 'twitter_image'], true)) {
                    $meta[$field] = TranslationEditorService::url($meta[$field]);
                }
            }
            try {
                if ($locale === 'en' && !TranslationRepository::isTableOnly($type)) {
                    $repository->saveMeta($type, $id, 'en', $meta);
                    continue;
                }
                $title = ExchangeSupport::text($record['title'] ?? '', 255);
                if ($title === '') {
                    continue;
                }
                $slug = ExchangeSupport::slug(is_string($record['slug'] ?? null) ? $record['slug'] : '', '');
                $content = is_string($record['content'] ?? null) && $record['content'] !== '' ? ExchangeSupport::rewriteMedia($record['content'], $context) : '';
                $content = $type === FeatureTranslation::KB_ENTRY ? FeatureTranslation::clean($content) : ($content !== '' ? ExchangeSupport::editorJson($content) : '');
                $existing = $repository->find($type, $id, $locale);
                // Blockregeln (4.6.1, D46-50): gleiche Prüfung wie im Übersetzungseditor.
                $refused = $existing !== null && ContentWorkflow::isSupportedType($workflowType)
                    ? AccessExchange::blockRefusal($workflowType, ['status' => $existing['status'], 'content' => TranslationEditorService::snapshot($existing)['content'] ?? '', 'content_en' => ''] + $entity, ['content' => (string) $content], $context)
                    : null;
                if ($refused !== null) {
                    $notices[] = strtoupper($locale) . ': ' . $refused;
                    continue;
                }
                if ($existing !== null) {
                    // Die ersetzte Fassung bleibt als Version, wie beim Speichern im Editor (4.5.0).
                    $repository->addRevision($type, $id, $locale, TranslationEditorService::snapshot($existing), max(0, $context->userId));
                }
                // Release-Paket (4.5.1): Solange die Fassung dort steht, erscheint sie mit dem Paket.
                $held = ($existing['status'] ?? '') === TranslationRepository::DRAFT && ReleaseService::getInstance()->holding($workflowType, $id, $locale) !== null;
                $repository->save($type, $id, $locale, [
                    'scope_id' => $scopeId,
                    // Belegte Adresse: Die Fassung nutzt dann den deutschen Slug.
                    'slug' => !FeatureTranslation::slugAllowed($type, $slug) || $repository->slugTaken($type, $slug, $id, $locale, $scopeId)
                        || $repository->sourceSlugTaken($type, $slug, $id, $scopeId) ? '' : $slug,
                    'title' => $title,
                    'content' => (string) $content,
                    'excerpt' => ExchangeSupport::text($record['excerpt'] ?? '', 5000, true),
                    'status' => !$draftsOnly && !$held && ($record['status'] ?? '') === TranslationRepository::PUBLISHED ? TranslationRepository::PUBLISHED : TranslationRepository::DRAFT,
                    'meta' => $meta,
                    'source_locale' => LocaleRegistry::SOURCE,
                    'source_version' => empty($record['outdated']) ? TranslationStatusService::sourceHash($entity) : null,
                    'method' => 'import',
                    'updated_by' => max(0, $context->userId),
                ]);
                ApprovalRunService::getInstance()->afterImport($workflowType, $id, max(0, $context->userId), $locale);
                Hooks::doAction(TranslationEditorService::SAVE_HOOK, $type, $id, $locale);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('exchange')->warning('Import einer Sprachfassung fehlgeschlagen.', ['type' => $type, 'locale' => $locale, 'exception' => $e->getMessage()]);
            }
        }

        return implode(' ', $notices);
    }

    /**
     * Überschreibt ein Import einen Inhalt, läuft er unter dessen Sperre und der seiner Sprachfassungen (4.5.1, `ApprovalRunService::exclusive()`).
     *
     * @param \Closure(): ?int $target vorhandener Inhalt zur Adresse
     * @param \Closure(): ImportResult $work
     */
    public static function exclusive(string $type, \Closure $target, mixed $records, ImportContext $context, \Closure $work): ImportResult
    {
        $id = $context->conflictStrategy === ImportContext::STRATEGY_OVERWRITE && ApprovalStages::types() !== [] ? (int) $target() : 0;
        $contents = [['type' => $type, 'id' => $id]];
        foreach (is_array($records) ? array_slice($records, 0, count(LocaleRegistry::KNOWN)) : [] as $record) {
            $locale = is_array($record) && is_string($record['locale'] ?? null) ? $record['locale'] : '';
            if (TranslationRepository::storesLocale($type, $locale)) {
                $contents[] = ['type' => $type, 'id' => $id, 'locale' => $locale];
            }
        }

        return ApprovalRunService::exclusive($contents, $work, static fn (): ImportResult => new ImportResult(ImportResult::FAILED, $id, (string) __('exchange.error.save')));
    }
}
