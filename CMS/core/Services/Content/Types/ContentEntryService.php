<?php
/**
 * Einträge eigener Inhaltstypen speichern, wiederherstellen und prüfen, wer sie bearbeiten darf.
 *
 * Gleiche Regeln wie bei Seiten: Freigabe über ContentWorkflow, Editor.js-Inhalt und eigene Felder geprüft, Medien aus dem
 * Zwischenordner umgezogen, Weiterleitung nach einer Slug-Änderung. Danach feuert `cms_after_content_entry_save` (ID, Werte, Formular).
 *
 * @package CMSv2\Core\Services\Content\Types
 */

declare(strict_types=1);

namespace CMS\Services\Content\Types;

use CMS\Auth;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Access\AccessEditor;
use CMS\Services\Access\BlockRules;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGroups;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\EntryDraftProvider;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\ContentMediaPlacementService;
use CMS\Services\EditorJs\EditorJsBlockIdentity;
use CMS\Services\EditorJs\EditorJsSanitizer;
use CMS\Services\Media\TemporaryUploads;
use CMS\Services\PostRevisionService;
use CMS\Services\RedirectService;
use CMS\Slug;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentEntryService
{
    public const SAVE_HOOK = 'cms_after_content_entry_save';
    public const DELETED_HOOK = 'content_entry_deleted';
    /** Typ in Medien- und Vorlagenindex: Eintrags-IDs sind über alle Typen eindeutig. */
    public const INDEX_TYPE = 'content_entry';
    public const SLUG_MAX = 190;

    /**
     * Felder der Arbeitsfassung und ihre Gruppe (4.5.0): `de` und `en` gehören zu einer Sprache, `shared` zu beiden. Status und
     * Veröffentlichungsdatum fehlen, sie gelten immer sofort. Die eingeschalteten Felder eines Typs liefert `fields()`.
     */
    public const FIELDS = [
        'title' => 'de', 'slug' => 'de', 'excerpt' => 'de', 'content' => 'de',
        'title_en' => 'en', 'slug_en' => 'en', 'excerpt_en' => 'en', 'content_en' => 'en',
        'featured_image' => 'shared', 'custom_fields_json' => 'shared',
    ];
    private const CONTENT_FIELDS = ['content', 'content_en'];

    private static ?self $instance = null;

    private Database $db;
    private ContentEntryRepository $entries;
    private ContentEntryRevisions $revisions;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct()
    {
        $this->db = Database::instance();
        $this->entries = ContentEntryRepository::getInstance();
        $this->revisions = new ContentEntryRevisions();
    }

    /** @return array<string, string> Feld => Gruppe, ohne abgeschaltete Bereiche */
    public static function fields(ContentTypeDefinition $type): array
    {
        $off = [
            ...($type->hasContent ? [] : ['content', 'content_en']),
            ...($type->hasExcerpt ? [] : ['excerpt', 'excerpt_en']),
            ...($type->hasImage ? [] : ['featured_image']),
        ];

        return array_diff_key(self::FIELDS, array_flip($off));
    }

    /**
     * Fingerabdruck eines gespeicherten Eintrags samt Status und Termin, für Formular und Arbeitsfassung derselbe.
     *
     * @param array<string, mixed> $entry
     * @param bool $previous wie vor 4.5.0, siehe EditVersionGuard::previous()
     */
    public static function version(array $entry, bool $previous = false): string
    {
        // Alles, was eine Fassung aufhebt, dazu Status, Person und Termin. Die Reihenfolge gehört zum Fingerabdruck.
        $texts = array_diff(ContentEntryRevisions::FIELDS, ['custom_fields_json']);
        $values = array_map(static fn (string $column): mixed => $entry[$column] ?? null, [...array_values($texts), 'status', 'author_id', 'custom_fields_json', 'published_at']);

        return $previous ? EditVersionGuard::previous($values, $entry['custom_fields_json'] ?? null) : EditVersionGuard::fingerprint($values, 'entry:' . (int) $entry['id']);
    }

    // ── Rechte des angemeldeten Kontos ──────────────────────────────────────

    public static function canManage(ContentTypeDefinition $type): bool
    {
        return Auth::instance()->hasCapability($type->manageCapability());
    }

    /** Darf das Konto die Liste öffnen und neue Einträge anlegen? Ob die Bereichsregeln das Anlegen erlauben, prüft das Speichern (4.6.1). */
    public static function canCreate(ContentTypeDefinition $type): bool
    {
        return self::canManage($type) || Auth::instance()->hasCapability($type->editCapability());
    }

    /** @param array<string, mixed> $entry */
    public static function canEdit(ContentTypeDefinition $type, array $entry, int $userId): bool
    {
        return (self::canManage($type)
            || ($userId > 0 && (int) ($entry['author_id'] ?? 0) === $userId && Auth::instance()->hasCapability($type->editCapability())))
            && FieldGuard::allows($userId, ContentRights::EDIT, RightsSubject::ofRow($type->key, $entry + ['author_id' => 0]));
    }

    // ── Speichern ───────────────────────────────────────────────────────────

    /**
     * Formular speichern: `clean()`, `prepare()`, `apply()` und `announce()` nacheinander.
     *
     * @param array<string, mixed> $post Formularwerte
     * @return array{success:bool, id?:int, status?:string, message?:string, error?:string}
     */
    public function save(ContentTypeDefinition $type, int $id, array $post, int $userId): array
    {
        return ApprovalRunService::exclusive([['type' => 'content_entry', 'id' => $id]], fn (): array => $this->write($type, $id, $post, $userId));
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function write(ContentTypeDefinition $type, int $id, array $post, int $userId): array
    {
        $existing = $id > 0 ? $this->entries->stored($type, $id) : null;
        if ($id > 0 && $existing === null) {
            return self::error('Diesen Eintrag gibt es nicht mehr.');
        }
        if ($existing !== null ? !self::canEdit($type, $existing, $userId) : !self::canCreate($type)) {
            return self::error('Dafür fehlt die Berechtigung.');
        }
        $drafts = ContentDraftService::getInstance();
        $key = $existing !== null ? new DraftKey('content_entry', $id) : null;
        if ($key !== null && $drafts->isHeld($key, $userId)) {
            // Freigabepflicht (4.5.0): Ohne Freigaberecht kommt die Eingabe in die Arbeitsfassung.
            return $drafts->hold($key, $drafts->providerFor($key)?->formFields($post) ?? [], $userId, '', $post);
        }
        // Feldschutz (4.6.1); null ohne Bereichsregeln für die Rolle.
        $guard = FieldGuard::of($userId, $existing !== null ? RightsSubject::ofRow($type->key, $existing) : RightsSubject::draft($type->key, $userId));
        if ($guard !== null) {
            $refused = $existing !== null ? null : $guard->createRefusal();
            if ($refused !== null) {
                return FieldGuard::allows($userId, ContentRights::CREATE, RightsSubject::draft($type->key, $userId)) ? $refused : self::error('Dafür fehlt die Berechtigung.');
            }
            $provider = (new EntryDraftProvider($this->db))->forType($type);
            $stored = $provider->columnFields((array) $existing);
            $post = $guard->protect($provider, $post, $stored, $provider->controls((array) $existing), array_keys($stored));
        }
        $change = $this->clean($type, $existing, $post, $userId, guard: $guard);
        if ($change['error'] !== null) {
            return self::error($change['error']);
        }
        $refused = self::blockRefusal($type, $existing, $change['values'], $userId);
        if ($refused !== null) {
            return $refused;
        }
        // Release-Paket (4.5.1): Solange der Inhalt dort steht, erscheint er mit dem Paket.
        $inRelease = ReleaseService::getInstance()->saveRefusal($type->key, $id, (string) ($existing['status'] ?? ''), $existing['published_at'] ?? null, (string) $change['values']['status'], $change['values']['published_at'] ?? null);
        if ($inRelease !== null) {
            return self::error($inRelease);
        }
        if ($existing !== null && (string) $guard?->notice() !== '' && array_intersect_key($existing, $change['values']) == $change['values']) {
            // Nur Gesperrtes geändert: nichts schreiben, auch keine Version.
            return ['message' => $guard->withNotice('Eintrag gespeichert.')] + self::answer($change, null);
        }
        $change = $this->prepare($type, $change);
        try {
            $change = $this->apply($type, $change);
        } catch (\DomainException $e) {
            return self::error($e->getMessage());
        } catch (\Throwable $e) {
            $this->logWarning('Eintrag konnte nicht gespeichert werden.', $id, $e);

            return self::error($this->entries->slugTaken($type, (string) $change['slug'], $id)
                ? sprintf('Den Slug „%s“ gibt es bei „%s“ schon.', $change['slug'], $type->label)
                : 'Speichern fehlgeschlagen. Bitte erneut versuchen.');
        }
        $action = $this->announce($type, $change);
        $answer = self::answer($change, $action);

        return $guard !== null ? ['message' => $guard->withNotice($answer['message'])] + $answer : $answer;
    }

    /**
     * Antwort nach dem Speichern.
     *
     * @param array<string, mixed> $change aus `apply()`
     * @param string|null $action aus `announce()`
     * @return array{success: true, id: int, status: string, message: string}
     */
    public static function answer(array $change, ?string $action): array
    {
        $message = $change['existing'] !== null ? 'Eintrag gespeichert.' : 'Eintrag angelegt.';
        if ($change['private_held'] ?? false) {
            $message .= ' ' . ApprovalStages::text('private_held');
        } elseif ($change['downgraded']) {
            $message .= ' Er wartet jetzt auf die Freigabe.';
        } elseif ($action === ContentWorkflow::ACTION_SUBMITTED) {
            $message .= ' Zur Prüfung eingereicht.';
        }

        return ['success' => true, 'id' => $change['id'], 'status' => (string) $change['values']['status'], 'message' => $message];
    }

    /**
     * Phase 1: Eingaben prüfen und bereinigen, ohne etwas zu schreiben. Das Recht am Eintrag prüft der Aufrufer.
     *
     * Die Rückgabe durchläuft `prepare()`, `apply()` und `announce()`. `values` enthält die bereinigten Spalten.
     *
     * @param array<string, mixed>|null $existing gespeicherte Zeile, null = neuer Eintrag
     * @param array<string, mixed> $post Formularwerte
     * @param bool $fieldsOnly nur Felder der Arbeitsfassung: Status und Termin bleiben, Pflichtfelder prüft erst die Veröffentlichung
     * @param array<string, mixed>|null $draft bisherige Werte der Arbeitsfassung, wenn die Eingaben zu einer gehören: Was darin schon
     *        geprüft ist, bleibt, auch eigene Felder anderer Rollen und Blöcke, deren Plugin gerade fehlt
     * @param FieldGuard|null $guard Feldschutz (4.6.1), wenn `$post` daraus kommt: Gesperrte Spalten bleiben, wie sie sind
     * @return array{error:?string, id:int, existing:?array<string, mixed>, values:array<string, mixed>, slug:string, approved_status:string,
     *     can_publish:bool, downgraded:bool, private_held:bool, fields_only:bool, image_sent:bool, post:array<string, mixed>, user_id:int, relocate:bool}
     */
    public function clean(ContentTypeDefinition $type, ?array $existing, array $post, int $userId, bool $fieldsOnly = false, ?array $draft = null, ?FieldGuard $guard = null): array
    {
        $id = (int) ($existing['id'] ?? 0);
        $currentStatus = (string) ($existing['status'] ?? '');
        if ($currentStatus === ContentStatus::TRASH) {
            return self::rejected((string) __('content_drafts.entry_in_trash'));
        }
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? $post[$key] : '';

        $title = self::line($text('title'), 255);
        $titleEn = self::line($text('title_en'), 255);
        if ($title === '' && $titleEn === '') {
            return self::rejected('Bitte einen Titel angeben.');
        }
        $slug = self::slug(trim($text('slug')) !== '' ? $text('slug') : ($title !== '' ? $title : $titleEn));
        if ($slug === '') {
            return self::rejected('Aus dem Titel lässt sich keine Adresse bilden. Bitte einen Slug angeben.');
        }
        $slugEn = self::slug($text('slug_en'));
        // Automatisch gebildete Slugs weichen aus, eingetippte melden den Konflikt.
        if (trim($text('slug')) === '') {
            $slug = $this->freeSlug($type, $slug, $id);
        } elseif ($this->entries->slugTaken($type, $slug, $id)) {
            return self::rejected(sprintf('Den Slug „%s“ gibt es bei „%s“ schon.', $slug, $type->label) . TranslationRepository::getInstance()->trashNote('content_entry', $slug, $id, $type->id));
        }
        if ($slugEn !== '' && $this->entries->slugTaken($type, $slugEn, $id)) {
            return self::rejected(sprintf('Den englischen Slug „%s“ gibt es bei „%s“ schon.', $slugEn, $type->label) . TranslationRepository::getInstance()->trashNote('content_entry', $slugEn, $id, $type->id));
        }
        $blocked = $this->redirectedPath($type, $existing, ['title' => $title, 'slug' => $slug, 'slug_en' => $slugEn]);
        if ($blocked !== null) {
            return self::rejected(sprintf('Für „%s“ ist eine Weiterleitung eingerichtet. Anderen Slug wählen oder die Weiterleitung unter „Werkzeuge → Weiterleitungen“ entfernen lassen.', $blocked));
        }

        if ($fieldsOnly) {
            // Status und Termin gehören nicht zur Arbeitsfassung.
            $publishedAt = ['value' => $existing['published_at'] ?? null, 'error' => null];
            $approvedStatus = $currentStatus !== '' ? $currentStatus : ContentStatus::DRAFT;
            $canPublish = false;
            $decision = ['status' => $approvedStatus, 'downgraded' => false];
        } else {
            $publishedAt = ContentExpiryService::normalizeInput($text('published_date'), $text('published_time'), 'Veröffentlichung');
            if ($publishedAt['error'] !== null) {
                return self::rejected($publishedAt['error']);
            }
            $publishedAt['value'] = ContentExpiryService::keepSeconds($publishedAt['value'], $existing['published_at'] ?? null);
            $requested = $text('publish_intent') === 'submit' ? ContentStatus::PENDING : $text('status');
            $requested = ContentStatus::isEditable($requested) ? $requested : ($currentStatus !== '' ? $currentStatus : ContentStatus::DRAFT);
            $workflow = ContentWorkflow::instance();
            $canPublish = $workflow->canPublish(
                $type->key,
                $userId,
                (int) ($existing['author_id'] ?? $userId),
                null,
                $currentStatus === ContentStatus::PENDING ? $workflow->lastSubmitterId($type->key, $id) : 0
            ) && ($guard === null || $guard->publishes());
            // Geplant heißt freigegeben, aber noch nicht erschienen: Ohne Freigaberecht verlangt jede Änderung eine neue Freigabe.
            $approvedStatus = $currentStatus === ContentStatus::PUBLISHED && self::isScheduled($existing ?? []) ? ContentStatus::DRAFT : $currentStatus;
            $decision = ContentWorkflow::resolveSaveStatus($requested, $approvedStatus, $canPublish, $type->key);
        }

        $customFields = CustomFieldService::getInstance()->applyInput(
            $type->key,
            $post,
            CustomFieldService::getInstance()->draftJson($type->key, $post, is_string($existing['custom_fields_json'] ?? null) ? $existing['custom_fields_json'] : null, $draft),
            !$fieldsOnly && $decision['status'] !== ContentStatus::DRAFT
        );
        if ($customFields['error'] !== null) {
            return self::rejected($customFields['error']);
        }

        // Abgeschaltete Bereiche stehen nicht im Formular: gespeicherte Werte bleiben. Das gilt auch, wenn jemand den Bereich
        // einschaltet, während das Formular offen ist: Nur gesendete Felder zählen.
        $sent = static fn (bool $enabled, string $field): bool => $enabled && is_string($post[$field] ?? null);
        $stored = static fn (string $field): mixed => $existing[$field] ?? null;
        $texts = static fn (array $values): array => array_filter(array_intersect_key($values, array_flip(self::CONTENT_FIELDS)), is_string(...));
        $known = [...array_values($texts((array) $existing)), ...array_values($texts($draft ?? []))];
        [$content, $contentEn] = array_map(fn (string $field): mixed => $sent($type->hasContent, $field)
            ? $this->content($text($field), $stored($field), $draft !== null ? (string) ($draft[$field] ?? '') : null, $known)
            : $stored($field), self::CONTENT_FIELDS);
        $image = $sent($type->hasImage, 'featured_image') ? self::image($text('featured_image')) : $stored('featured_image');
        $values = [
            'title' => $title,
            'title_en' => $titleEn !== '' ? $titleEn : null,
            'slug' => $slug,
            'slug_en' => $slugEn !== '' ? $slugEn : null,
            'content' => $content,
            'content_en' => $contentEn,
            'excerpt' => $sent($type->hasExcerpt, 'excerpt') ? self::multiline($text('excerpt'), 1000) : $stored('excerpt'),
            'excerpt_en' => $sent($type->hasExcerpt, 'excerpt_en') ? self::multiline($text('excerpt_en'), 1000) : $stored('excerpt_en'),
            'featured_image' => (string) $image !== '' ? $image : null,
            'status' => $decision['status'],
            'custom_fields_json' => $customFields['json'],
            'published_at' => $publishedAt['value'] ?? ($decision['status'] === ContentStatus::PUBLISHED ? date('Y-m-d H:i:s') : null),
        ];
        if ($guard !== null && $existing !== null) {
            $values = FieldGuard::keepNull($guard->restoreColumns($values, $existing), $existing);
            $slug = (string) $values['slug'];
        }

        return [
            'error' => null, 'id' => $id, 'existing' => $existing, 'values' => $values, 'slug' => $slug, 'approved_status' => $approvedStatus,
            'can_publish' => $canPublish, 'downgraded' => $decision['downgraded'], 'private_held' => isset($decision['private_held']), 'fields_only' => $fieldsOnly,
            'image_sent' => $sent($type->hasImage, 'featured_image'), 'post' => $post, 'user_id' => $userId, 'relocate' => false,
        ];
    }

    /**
     * Phase 2, vor einer Transaktion: Dienste mit eigenem Tabellenaufbau erzeugen, hochgeladene Medien in den Zielordner
     * verschieben und den Filter `cms_prepare_content_entry_save_payload` anwenden.
     *
     * @param array<string, mixed> $change aus `clean()`
     * @param (\Closure(array<string, mixed>): void)|null $mediaMoved bekommt Inhalte und Bild, sobald Dateien verschoben sind
     * @return array<string, mixed>
     */
    public function prepare(ContentTypeDefinition $type, array $change, ?\Closure $mediaMoved = null): array
    {
        PostRevisionService::getInstance();
        RedirectService::getInstance();
        $values = $change['values'];
        $post = $change['post'];
        try {
            $placement = ContentMediaPlacementService::getInstance();
            // Andere Konten verschieben nur, was sie selbst hochgeladen haben (4.6.1). Sonst stünde dort höchstens das Bild
            // eines noch nicht gespeicherten Entwurfs einer anderen Person (4.4.6). `relocate` setzt die Arbeitsfassung, die das schon beim Eintragen prüft.
            $mayRelocate = $change['relocate'] || Auth::instance()->isAdmin()
                || array_all($placement->temporaryFiles([$values['content'], $values['content_en'], $values['featured_image'], $post['featured_image_temp_path'] ?? ''], 'page'), TemporaryUploads::mayUse(...));
            if ($mayRelocate && $type->hasContent) {
                [$values['content'], $values['content_en']] = array_map(
                    static fn (string $value): ?string => $value !== '' ? $value : null,
                    $placement->relocateTemporaryContentMediaBatch([(string) $values['content'], (string) $values['content_en']], 'page', $change['slug'])
                );
            }
            if ($mayRelocate && $change['image_sent']) {
                $uploaded = is_string($post['featured_image_temp_path'] ?? null) ? $post['featured_image_temp_path'] : '';
                $image = (string) $placement->relocateTemporaryFeaturedImage((string) $values['featured_image'], self::image($uploaded), 'page', $change['slug']);
                $values['featured_image'] = $image !== '' ? $image : null;
            }
        } catch (\Throwable $e) {
            $this->logWarning('Hochgeladene Medien konnten nicht in den Zielordner verschoben werden.', (int) $change['id'], $e);
        }

        $media = array_map(strval(...), array_intersect_key($values, array_flip([...self::CONTENT_FIELDS, 'featured_image'])));
        if ($mediaMoved !== null && $media !== array_map(strval(...), array_intersect_key($change['values'], $media))) {
            $mediaMoved($media);
        }

        $filtered = Hooks::applyFilters('cms_prepare_content_entry_save_payload', $values, $type->key, $post, $change['id'], $change['user_id']);
        if (is_array($filtered)) {
            $cleanStatus = (string) $values['status'];
            $values = array_merge($values, array_intersect_key($filtered, $values));
            // Auch ein Filter darf das Freigaberecht nicht umgehen.
            $status = !$change['fields_only'] && ContentStatus::isEditable((string) $values['status']) ? (string) $values['status'] : $cleanStatus;
            $again = ContentWorkflow::resolveSaveStatus($status, $change['approved_status'], $change['can_publish'], $type->key);
            $values['status'] = $again['status'];
            $change['downgraded'] = $change['downgraded'] || $again['downgraded'];
            $change['private_held'] = $change['private_held'] || isset($again['private_held']);
        }

        return ['values' => $values] + $change;
    }

    /**
     * Phase 3: Zeile und Revisionen schreiben. Nur Datenbank, läuft auch in einer äußeren Transaktion.
     *
     * @param array<string, mixed> $change aus `prepare()`
     * @return array<string, mixed> $change mit der Nummer eines neuen Eintrags
     * @throws \DomainException wenn sich der Eintrag inzwischen geändert hat (Meldung für die Oberfläche)
     * @throws \Throwable bei einem Fehler der Datenbank
     */
    public function apply(ContentTypeDefinition $type, array $change): array
    {
        $values = $change['values'];
        $existing = $change['existing'];
        $table = $this->db->getPrefix() . 'content_entries';
        if ($existing !== null) {
            $currentStatus = (string) $existing['status'];
            $this->revisions->record($existing, PostRevisionService::TYPE_BASELINE, 0);
            $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values)));
            if (EditorJsBlockIdentity::onlyIdsDiffer($existing, $values, self::CONTENT_FIELDS)) {
                $set .= ', updated_at = updated_at';
            }
            // Status in der Bedingung: Verschiebt jemand den Eintrag gleichzeitig in den Papierkorb, gewinnt der Papierkorb.
            $statement = $this->db->execute(
                "UPDATE {$table} SET {$set} WHERE id = ? AND content_type_id = ? AND status = ?",
                [...array_values($values), $change['id'], $type->id, $currentStatus]
            );
            if ($statement->rowCount() < 1 && ($this->entries->stored($type, $change['id'])['status'] ?? '') !== $currentStatus) {
                throw new \DomainException('Der Eintrag wurde zwischenzeitlich geändert. Bitte neu laden.');
            }
        } else {
            $row = $values + ['content_type_id' => $type->id, 'author_id' => $change['user_id'] > 0 ? $change['user_id'] : null];
            $this->db->execute(
                "INSERT INTO {$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
                array_values($row)
            );
            $change['id'] = (int) $this->db->getPdo()->lastInsertId();
            if ($change['id'] <= 0) {
                throw new \RuntimeException('Keine ID erhalten.');
            }
            // Regel aus der Karte „Zugriff“ (4.6.1), in derselben Transaktion: kein Augenblick ohne sie.
            AccessEditor::applyNew($type->key, $change['id'], $change['post'], $change['user_id']);
        }
        $this->revisions->record(['id' => $change['id']] + $values, PostRevisionService::TYPE_MANUAL, $change['user_id']);

        return $change;
    }

    /**
     * Phase 4, nach dem Commit: Weiterleitungen, `cms_after_content_entry_save` (Suchindex, Cache, Webhooks) und Statuswechsel.
     *
     * @param array<string, mixed> $change aus `apply()`
     * @return string|null Schritt im Freigabeablauf (ContentWorkflow::ACTION_*)
     */
    public function announce(ContentTypeDefinition $type, array $change): ?string
    {
        $existing = $change['existing'];
        if ($existing !== null) {
            $this->redirectOldSlugs($type, $existing, $change['values']);
        }
        Hooks::doAction(self::SAVE_HOOK, $change['id'], $change['values'], $change['post']);
        $comment = $change['post']['workflow_comment'] ?? null;
        ApprovalRunService::getInstance()->afterEdit($type->key, $change['id'], $change['user_id']);

        return ContentWorkflow::instance()->recordTransition(
            $type->key,
            $change['id'],
            (string) ($existing['status'] ?? ''),
            (string) $change['values']['status'],
            $change['user_id'],
            ContentWorkflow::cleanComment(is_string($comment) ? $comment : '')
        );
    }

    /**
     * Inhalt einer Revision zurückschreiben; Status, Autor und Termine bleiben.
     *
     * @return array{success:bool, message?:string, error?:string}
     */
    public function restoreRevision(ContentTypeDefinition $type, int $id, int $revisionId, int $userId): array
    {
        return ApprovalRunService::exclusive([['type' => 'content_entry', 'id' => $id]], fn (): array => $this->writeRevision($type, $id, $revisionId, $userId));
    }

    /** @return array<string, mixed> */
    private function writeRevision(ContentTypeDefinition $type, int $id, int $revisionId, int $userId): array
    {
        $entry = $this->entries->stored($type, $id);
        if ($entry === null || (string) $entry['status'] === ContentStatus::TRASH) {
            return self::error('Diesen Eintrag gibt es nicht mehr.');
        }
        if (!self::canEdit($type, $entry, $userId)) {
            return self::error('Dafür fehlt die Berechtigung.');
        }
        if (!self::canManage($type) && (string) $entry['status'] === ContentStatus::PUBLISHED && self::isScheduled($entry)) {
            return self::error('Der Eintrag ist freigegeben und noch nicht erschienen. Eine frühere Fassung kann nur zurücksetzen, wer Einträge veröffentlichen darf.');
        }
        $revision = $this->revisions->find($id, $revisionId);
        if ($revision === null) {
            return self::error('Diese Fassung gibt es nicht mehr.');
        }

        $key = new DraftKey('content_entry', $id);
        $drafts = ContentDraftService::getInstance();
        if ($drafts->isHeld($key, $userId)) {
            // Freigabepflicht (4.5.0): Die Fassung kommt in die Arbeitsfassung.
            $shown = FieldGuard::restrictedActor($userId, $type->key) !== null ? (new DraftEditor())->fields($key, $userId) : null;
            [$fields, $notes] = $this->restorable($type, $entry, $revision, $shown ?? $drafts->providerFor($key)?->currentFields($key) ?? [], $userId);
            $held = $drafts->hold($key, $fields, $userId);

            return $held['success'] && $notes !== [] ? ['message' => trim(($held['message'] ?? '') . ' ' . implode(' ', $notes))] + $held : $held;
        }

        $values = array_intersect_key($revision, array_flip(ContentEntryRevisions::FIELDS));
        $notice = '';
        $guard = FieldGuard::of($userId, RightsSubject::ofRow($type->key, $entry));
        if ($guard !== null) {
            // Was die Rolle nicht schreiben darf, bleibt auf dem heutigen Stand; die Meldung nennt es.
            $provider = (new EntryDraftProvider($this->db))->forType($type);
            $shown = $provider->columnFields($entry);
            $guard->restorable($provider, self::revisionFields($revision, $shown) + array_map(strval(...), array_intersect_key($values, ['slug' => 1, 'slug_en' => 1])), $shown, $userId);
            foreach ($values as $column => $value) {
                $values[$column] = match (true) {
                    $column === CustomFieldService::COLUMN => $guard->mergeCustom($entry[$column] ?? null, $value),
                    $guard->writesGroup(FieldGroups::column($column), FieldGroups::locale($column)) => $value,
                    default => $entry[$column] ?? null,
                };
            }
            $notice = $guard->notice();
            if ($notice !== '' && array_intersect_key($entry, $values) == $values) {
                return ['success' => true, 'message' => $notice];
            }
        }
        $refused = self::blockRefusal($type, $entry, $values, $userId);
        if ($refused !== null) {
            return $refused;
        }
        $notice = trim($notice . ' ' . BlockRules::restoreNotice($entry, array_intersect_key($values, ['content' => 1, 'content_en' => 1])));
        $this->revisions->record($entry, PostRevisionService::TYPE_BASELINE, $userId);
        $kept = [];
        foreach (['slug' => false, 'slug_en' => true] as $column => $english) {
            $slug = (string) ($values[$column] ?? '');
            if (($slug === '' && !$english) || ($slug !== '' && $this->entries->slugTaken($type, $slug, $id))) {
                $values[$column] = $entry[$column];
                $kept[] = $slug;
            }
        }
        if ($this->redirectedPath($type, $entry, $values) !== null) {
            $kept[] = (string) $values['slug'];
            [$values['slug'], $values['slug_en']] = [$entry['slug'], $entry['slug_en']];
        }
        try {
            if (!$this->db->update('content_entries', $values, ['id' => $id])) {
                throw new \RuntimeException('Datenbank hat die Änderung abgelehnt.');
            }
        } catch (\Throwable $e) {
            $this->logWarning('Fassung konnte nicht wiederhergestellt werden.', $id, $e);

            return self::error('Wiederherstellen fehlgeschlagen. Bitte erneut versuchen.');
        }
        $this->redirectOldSlugs($type, $entry, $values);
        $this->revisions->record($values + $entry, PostRevisionService::TYPE_RESTORE, $userId);
        Hooks::doAction(self::SAVE_HOOK, $id, $values, []);
        ApprovalRunService::getInstance()->afterEdit($type->key, $id, $userId);

        return ['success' => true, 'message' => 'Fassung wiederhergestellt.' . ($kept !== [] ? ' Die Adresse blieb unverändert, weil die alte inzwischen vergeben ist.' : '') . ($notice !== '' ? ' ' . $notice : '')];
    }

    /**
     * Felder einer früheren Fassung, die das Konto in die Arbeitsfassung holen darf (4.6.1).
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $revision
     * @param array<string, mixed> $current Felder, die gerade gelten
     * @return array{array<string, mixed>, list<string>} Felder und der Hinweis, was nicht dabei ist
     */
    public function restorable(ContentTypeDefinition $type, array $entry, array $revision, array $current, int $userId): array
    {
        $fields = self::revisionFields($revision, $current);
        $guard = FieldGuard::of($userId, RightsSubject::ofRow($type->key, $entry));
        if ($guard !== null) {
            $fields = $guard->restorable((new EntryDraftProvider($this->db))->forType($type), $fields, $current, $userId);
        }

        return [$fields, array_values(array_filter([(string) $guard?->notice(), BlockRules::restoreNotice($current, $fields)]))];
    }

    /**
     * Blockregeln (4.6.1, D46-50).
     *
     * @param array<string, mixed>|null $entry gespeicherter Eintrag
     * @param array<string, mixed> $values
     * @return array{success: false, code: string, error: string}|null
     */
    private static function blockRefusal(ContentTypeDefinition $type, ?array $entry, array $values, int $userId): ?array
    {
        if ($entry === null || !BlockRules::inUse((string) ($entry['content'] ?? ''), (string) ($entry['content_en'] ?? ''))) {
            return null;
        }

        return BlockRules::refusal(RightsSubject::ofRow($type->key, $entry), ContentStatus::isPublishing((string) $entry['status']), $entry, array_intersect_key($values, ['content' => 1, 'content_en' => 1]), $userId);
    }

    /**
     * Felder einer früheren Fassung für die Arbeitsfassung, ohne Adresse (4.5.0).
     *
     * @param array<string, mixed> $revision
     * @param array<string, mixed> $current Felder, die gerade gelten
     * @return array<string, mixed>
     */
    public static function revisionFields(array $revision, array $current): array
    {
        $fields = ['featured_image' => (string) $revision['featured_image'], 'featured_image_temp_path' => ''];
        foreach (['title', 'content', 'excerpt'] as $field) {
            $fields[$field] = (string) $revision[$field];
            $fields[DraftFields::english($field)] = (string) $revision[DraftFields::english($field)];
        }
        // Felder, die es damals nicht gab, werden leer, wie beim Wiederherstellen.
        $fields += [CustomFieldService::FIELD_PRESENT => '1', CustomFieldService::FIELD_VALUES => CustomFieldService::getInstance()->formValues($revision[CustomFieldService::COLUMN]) + array_fill_keys(array_keys((array) ($current[CustomFieldService::FIELD_VALUES] ?? [])), '')];

        return array_intersect_key($fields, $current);
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $entry */
    public static function isScheduled(array $entry): bool
    {
        $time = strtotime((string) ($entry['published_at'] ?? ''));

        return $time !== false && $time > time();
    }

    /**
     * Neue Adresse, für die jemand eine Weiterleitung eingerichtet hat, sonst null. Sie ginge vor und der Eintrag wäre dort nicht
     * erreichbar; automatisch angelegte Regeln schaltet releasePaths() ab.
     *
     * @param array<string, mixed>|null $before @param array<string, mixed> $after
     */
    private function redirectedPath(ContentTypeDefinition $type, ?array $before, array $after): ?string
    {
        foreach (['de', 'en'] as $locale) {
            $path = $type->entryPath($after, $locale);
            if (($before === null || $path !== $type->entryPath($before, $locale)) && RedirectService::getInstance()->hasManualRule($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Ein veröffentlichter Eintrag gewinnt gegen automatische Weiterleitungen, die von seiner Adresse wegführen. */
    public function releasePaths(ContentTypeDefinition $type, int $id): void
    {
        $entry = $this->entries->stored($type, $id);
        if ($entry !== null && (string) $entry['status'] === ContentStatus::PUBLISHED) {
            RedirectService::getInstance()->releaseAutomaticRules([$type->entryPath($entry, 'de'), $type->entryPath($entry, 'en')]);
        }
    }

    /** @param array<string, mixed> $before @param array<string, mixed> $after */
    private function redirectOldSlugs(ContentTypeDefinition $type, array $before, array $after): void
    {
        // Nur öffentliche Einträge hatten eine Adresse, die jemand verlinkt haben kann.
        if ((string) ($before['status'] ?? '') !== ContentStatus::PUBLISHED
            || (function_exists('get_option') && (string) get_option('seo_technical_auto_redirect_slug', '1') === '0')) {
            return;
        }
        foreach (['de', 'en'] as $locale) {
            $old = $type->entryPath($before, $locale);
            $new = $type->entryPath($after, $locale);
            if ($old === $new) {
                continue;
            }
            try {
                RedirectService::getInstance()->createAutomaticRedirect($old, $new, RedirectService::AUTOMATIC_NOTE . ' eines Eintrags angelegt');
            } catch (\Throwable $e) {
                $this->logWarning('Weiterleitung nach Slug-Änderung konnte nicht angelegt werden.', (int) ($before['id'] ?? 0), $e);
            }
        }
    }

    /**
     * @param mixed $draft bisheriger Text der Arbeitsfassung, null beim direkten Speichern
     * @param list<string> $known alle bisherigen Texte des Eintrags, auch die der anderen Sprache
     */
    private function content(string $submitted, mixed $stored, mixed $draft, array $known): ?string
    {
        $submitted = trim($submitted);
        if ($submitted === '') {
            return null;
        }
        if ($submitted === $stored || $submitted === $draft) {
            return $submitted;
        }
        // Ein Block, dessen Plugin gerade fehlt, bleibt auch beim direkten Speichern.
        $clean = (new EditorJsSanitizer())->sanitizeKeeping($submitted, $known);
        $decoded = json_decode($clean, true, 64);

        return is_array($decoded) && !empty($decoded['blocks']) ? $clean : null;
    }

    private function freeSlug(ContentTypeDefinition $type, string $slug, int $ignoreId): string
    {
        $candidate = $slug;
        for ($n = 2; $n < 1000 && $this->entries->slugTaken($type, $candidate, $ignoreId); $n++) {
            $candidate = mb_substr($slug, 0, self::SLUG_MAX - 5) . '-' . $n;
        }

        return $candidate;
    }

    private static function slug(string $value): string
    {
        return trim($value) !== '' ? trim(mb_substr(Slug::fromText($value), 0, self::SLUG_MAX), '-') : '';
    }

    /** Bildadresse: http(s) oder ein Pfad dieser Website, sonst leer. */
    public static function image(string $value): string
    {
        $value = mb_substr(trim(str_replace('\\', '/', $value)), 0, 500);

        return $value !== '' && preg_match('/[\x00-\x20"\'<>]/', $value) !== 1 && preg_match('#^(?:https?://|(?![a-z][a-z0-9+.-]*:|//))#i', $value) === 1 ? $value : '';
    }

    private static function line(string $value, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', \CMS\PlainText::stripTags($value))), 0, $max);
    }

    private static function multiline(string $value, int $max): ?string
    {
        $value = str_replace(["\r\n", "\r"], "\n", \CMS\PlainText::stripTags($value));
        $value = mb_substr(trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $value)), 0, $max);

        return $value !== '' ? $value : null;
    }

    private function logWarning(string $message, int $id, \Throwable $e): void
    {
        Logger::instance()->withChannel('content.types')->warning($message, ['entry_id' => $id, 'exception' => $e->getMessage()]);
    }

    /** @return array{error:string} */
    private static function rejected(string $message): array
    {
        return ['error' => $message];
    }

    /** @return array{success:false, error:string} */
    private static function error(string $message): array
    {
        return ['success' => false, 'error' => $message];
    }
}
