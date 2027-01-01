<?php
/**
 * Einträge der Wissensdatenbank aus dem Editor speichern (4.5.0).
 *
 * Prüfen, vorbereiten, schreiben und bekanntgeben sind getrennt, damit auch die Arbeitsfassung diese Regeln nutzt. Importe
 * schreiben weiter über `EntryRepository::saveEntry()`.
 *
 * @package CMSv2\Core\Services\Knowledgebase
 */

declare(strict_types=1);

namespace CMS\Services\Knowledgebase\Service;

use CMS\Database;
use CMS\Logger;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\Translation\FeatureTranslation;
use CMS\Services\FeatureHooks\ContentExpiryHooks;
use CMS\Services\Knowledgebase\Repository\EntryRepository;
use CMS\Services\Knowledgebase\Support\ContentSections;

if (!defined('ABSPATH')) {
    exit;
}

final class EntryEditorService
{
    private static ?self $instance = null;

    private readonly EntryRepository $repository;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?EntryRepository $repository = null)
    {
        $this->repository = $repository ?? EntryRepository::instance();
    }

    /**
     * Felder der Arbeitsfassung und ihre Gruppe. Weitere Sprachen stehen in `content_translations`, deshalb gibt es kein `en`.
     * „Aktiv“ fehlt: Das ist der Status und gilt immer sofort.
     *
     * @return array<string, string>
     */
    public static function fields(): array
    {
        return array_fill_keys(['title', 'slug', 'excerpt', ...ContentSections::columns(), 'tooltip_text'], 'de')
            + array_fill_keys([
                'keyword', 'synonyms', 'category', 'priority', 'is_case_sensitive', 'is_whole_word', 'max_links_per_page',
                CustomFieldService::COLUMN, 'expires_at', 'review_due_at',
            ], 'shared');
    }

    /**
     * Fingerabdruck eines gespeicherten Eintrags samt „Aktiv“ und Terminen, für Formular und Arbeitsfassung derselbe.
     *
     * @param array<string, mixed> $entry alle Spalten; ohne die, die sich ohne Bearbeitung ändern
     * @param bool $previous wie vor 4.5.0, siehe EditVersionGuard::previous()
     */
    public static function version(array $entry, bool $previous = false): string
    {
        $values = array_diff_key($entry, array_flip(['id', 'created_at', 'updated_at', 'expiry_notified_at', 'review_notified_at']));

        return $previous ? EditVersionGuard::previous($values, $entry[CustomFieldService::COLUMN] ?? null) : EditVersionGuard::fingerprint($values, 'kb_entry:' . (int) $entry['id']);
    }

    /**
     * Formular speichern: `clean()`, `prepare()`, `apply()` und `announce()` nacheinander.
     *
     * @param array<string, mixed> $post
     * @return array{success: bool, id?: int, message?: string, error?: string}
     */
    public function save(array $post): array
    {
        $change = $this->clean($post);
        if ($change['error'] !== null) {
            return ['success' => false, 'error' => $change['error']];
        }
        $change = $this->apply($this->prepare($change));
        $this->announce($change);

        return self::answer($change);
    }

    /**
     * Antwort nach dem Speichern.
     *
     * @param array<string, mixed> $change aus `apply()`
     * @return array{success: true, message: string, id: int}
     */
    public static function answer(array $change): array
    {
        return [
            'success' => true,
            'message' => (string) __($change['created'] ? 'knowledgebase.admin.entry_created' : 'knowledgebase.admin.entry_updated'),
            'id' => $change['id'],
        ];
    }

    /**
     * Phase 1: Eingaben prüfen und bereinigen, ohne etwas zu schreiben.
     *
     * @param array<string, mixed> $post Formularwerte
     * @param bool $fieldsOnly nur Felder der Arbeitsfassung: „Aktiv“ bleibt, Pflichtfelder und Ablauf prüft erst die Veröffentlichung
     * @param array<string, mixed>|null $draft bisherige Werte der Arbeitsfassung, wenn die Eingaben zu einer gehören, siehe
     *        `ContentEntryService::clean()`
     * @return array{error: ?string, id?: int, created?: bool, values?: array<string, mixed>, dates?: ?array{expires_at: ?string, review_due_at: ?string}, review_done?: bool}
     *     `dates` ist null, wenn das Formular keine Termine enthält
     */
    public function clean(array $post, bool $fieldsOnly = false, ?array $draft = null): array
    {
        $id = (int) ($post['entry_id'] ?? 0);
        $stored = $id > 0 ? $this->repository->getEntry($id) : null;
        // Ohne Zeile träfe das Schreiben nichts und meldete trotzdem Erfolg (4.5.1).
        if ($id > 0 && $stored === null) {
            return ['error' => (string) __('knowledgebase.admin.error_not_found')];
        }
        if ($fieldsOnly) {
            $post['is_active'] = (string) (int) ($stored['is_active'] ?? 0);
        }
        $active = !$fieldsOnly && !empty($post['is_active']);
        $text = static fn (string $key): string => is_scalar($post[$key] ?? null) ? (string) $post[$key] : '';

        $error = ContentExpiryHooks::validate($post);
        // Eigene Felder (4.4.0): Das JSON kommt nur aus der geprüften Eingabe, nie direkt aus der Anfrage.
        unset($post[CustomFieldService::COLUMN]);
        $storedFields = $stored[CustomFieldService::COLUMN] ?? null;
        $custom = CustomFieldService::getInstance()->applyInput(FeatureTranslation::KB_ENTRY, $post, CustomFieldService::getInstance()->draftJson(FeatureTranslation::KB_ENTRY, $post, is_string($storedFields) ? $storedFields : null, $draft), $active);
        $error ??= $custom['error'];
        $dates = array_key_exists('expires_date', $post) ? [
            'expires_at' => ContentExpiryService::normalizeInput($text('expires_date'), $text('expires_time'), 'Ablaufdatum')['value'],
            'review_due_at' => ContentExpiryService::normalizeInput($text('review_due_date'), '', 'Wiedervorlage')['value'],
        ] : null;
        // Aktiv mit abgelaufenem Datum: Der nächste Stundenlauf schaltete den Eintrag sofort wieder ab (4.4.6).
        if ($active) {
            $error ??= ContentExpiryService::instance()->publishError('published', $dates !== null ? $dates['expires_at'] : (string) ($stored['expires_at'] ?? ''));
        }
        if ($error !== null) {
            return ['error' => $error];
        }
        if ($custom['json'] !== $storedFields) {
            $post[CustomFieldService::COLUMN] = $custom['json'];
        }
        $change = $this->repository->cleanEntry($post, false, array_values(array_filter([$stored, $draft])), $draft !== null);

        return $change['error'] !== null ? $change : $change + ['created' => $id <= 0, 'dates' => $dates, 'review_done' => $text('review_done') === '1'];
    }

    /**
     * Phase 2, vor einer Transaktion: Dienste erzeugen.
     *
     * @param array<string, mixed> $change aus `clean()`
     * @return array<string, mixed>
     */
    public function prepare(array $change): array
    {
        ContentExpiryService::instance();

        return $change;
    }

    /**
     * Phase 3: Eintrag und Termine schreiben. Nur Datenbank, läuft auch in einer äußeren Transaktion.
     *
     * @param array<string, mixed> $change aus `prepare()`
     * @return array<string, mixed> $change mit der Nummer eines neuen Eintrags
     */
    public function apply(array $change): array
    {
        $change['id'] = $this->repository->writeEntry($change['id'], $change['values']);
        if ($change['dates'] === null || $change['id'] <= 0) {
            return $change;
        }
        $inTransaction = Database::instance()->getPdo()->inTransaction();
        $expiry = ContentExpiryService::instance();
        try {
            $expiry->saveDates('kb', $change['id'], $change['dates']['expires_at'], $change['dates']['review_due_at']);
            if ($change['review_done']) {
                $expiry->markReviewed('kb', $change['id']);
            }
        } catch (\Throwable $e) {
            // In einer Transaktion entscheidet der Aufrufer; sonst bleibt der Eintrag gespeichert, auch wenn die Termine fehlen.
            if ($inTransaction) {
                throw $e;
            }
            Logger::instance()->withChannel('content.expiry')->warning('Ablauf-/Prüfdaten: Aktion fehlgeschlagen.', ['exception' => $e->getMessage()]);
        }

        return $change;
    }

    /**
     * Phase 4, nach dem Commit: Zwischenspeicher, Protokoll und `cms_knowledgebase_entry_saved` (Suchindex, Cache).
     *
     * @param array<string, mixed> $change aus `apply()`
     */
    public function announce(array $change): void
    {
        $this->repository->entrySaved($change['id'], (string) $change['values']['slug'], $change['created']);
    }
}
