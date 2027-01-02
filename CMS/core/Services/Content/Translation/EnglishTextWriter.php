<?php
/**
 * Englische Texte aus Plugins und Themes schreiben (4.5.0, V45-EN).
 *
 * Schreibt bis 5.0.0 in Spalten wie `title_en` und gleicht danach den Spiegel in `content_translations` an. Rechte, Bereinigung,
 * eindeutige Adressen, Revisionen und die Speicher-Hooks sind Sache des Aufrufers, wie bei `Database::insert()` und `update()`.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Database;
use CMS\Logger;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\ContentEditPermission;

if (!defined('ABSPATH')) {
    exit;
}

final class EnglishTextWriter
{
    /**
     * Beitrag, Seite oder Eintrag samt englischer Fassung anlegen.
     *
     * @param array<string, mixed> $data Spalten der Inhaltszeile ohne die englischen
     * @param array<string, string|null> $english `title`, `slug`, `content`, `excerpt` (bei Seiten ohne Wirkung)
     * @return int|false ID; false bei einem Fehler, der Grund steht in `Database::$last_error`
     */
    public static function insert(string $type, array $data, array $english): int|false
    {
        $id = Database::instance()->insert(self::table($type), $data + self::columns($type, $english));
        if (!is_int($id)) {
            return false;
        }
        if (array_filter($english, static fn (?string $text): bool => trim((string) $text) !== '') !== []) {
            self::mirror($type, $id);
        }

        return $id;
    }

    /**
     * Genannte englische Texte eines Inhalts ersetzen, dazu auf Wunsch weitere Spalten der Zeile in derselben Anweisung.
     *
     * @param array<string, string|null> $english wie bei `insert()`; nicht genannte Felder bleiben
     * @param array<string, mixed> $data ohne `updated_at` gilt die aktuelle Zeit
     * @return bool auch false, wenn der Inhalt veröffentlicht ist und das angemeldete Konto Änderungen freigeben lassen muss
     */
    public static function update(string $type, int $id, array $english, array $data = []): bool
    {
        return ApprovalRunService::exclusive([['type' => $type, 'id' => $id]], static fn (): bool => self::write($type, $id, $english, $data), static fn (): bool => false);
    }

    /** @param array<string, string|null> $english @param array<string, mixed> $data */
    private static function write(string $type, int $id, array $english, array $data): bool
    {
        $table = self::table($type);
        $data += self::columns($type, $english);
        if ($id > 0 && RuleFlags::hasAccessRules()) {
            // Was EnglishTextReader wegen einer Zugriffsregel leer geliefert hat, kommt nicht leer zurück in den Inhalt (4.6.1).
            $stored = Database::instance()->get_row('SELECT * FROM ' . Database::instance()->getPrefix() . $table . ' WHERE id = ?', [$id]);
            $data = $stored === null ? $data : ContentAccess::withoutBlanks((array) $stored, $data, $type);
            if ($data === null) {
                Database::instance()->last_error = (string) __('content_access.block.lost_refused');

                return false;
            }
        }
        $data += ['updated_at' => date('Y-m-d H:i:s')];
        if ($id > 0 && PublishGate::instance()->heldIds($type, [$id], true) !== []) {
            // Freigabepflicht: Plugins und Themes ändern veröffentlichte Texte nicht für ein Konto ohne Freigaberecht.
            Database::instance()->last_error = (string) __('content_drafts.held_refused');

            return false;
        }
        if ($id <= 0 || !Database::instance()->update($table, $data, ['id' => $id])) {
            return false;
        }
        self::mirror($type, $id);
        ApprovalRunService::getInstance()->afterEdit(
            $type !== 'content_entry' || ApprovalStages::types() === [] ? $type : ContentEntryRepository::getInstance()->typeOf($id)->key ?? '',
            $id,
            ContentEditPermission::currentUserId()
        );

        return true;
    }

    /**
     * @param array<string, string|null> $english
     * @return array<string, string|null>
     */
    private static function columns(string $type, array $english): array
    {
        $columns = [];
        foreach ($english as $field => $text) {
            if (!in_array($field, ['title', 'slug', 'content', 'excerpt'], true)) {
                throw new \InvalidArgumentException('Kein englischer Text: ' . $field);
            }
            if (in_array($field, EnglishTextReader::FIELDS[$type], true)) {
                // Eine leere Adresse ist NULL, sonst stießen zwei Einträge ohne englische Adresse am eindeutigen Schlüssel zusammen.
                $columns[$field . '_en'] = $field === 'slug' && trim((string) $text) === '' ? null : (string) $text;
            }
        }

        return $columns;
    }

    private static function table(string $type): string
    {
        $source = TranslationRepository::TYPES[$type] ?? null;

        return $source !== null && $source['columns'] ? $source['table'] : throw new \InvalidArgumentException('Typ ohne englische Spalten: ' . $type);
    }

    /** Scheitert der Spiegel, holt ihn der stündliche Lauf nach; maßgeblich sind die Spalten. */
    private static function mirror(string $type, int $id): void
    {
        try {
            TranslationMirror::getInstance()->sync($type, $id);
        } catch (\Throwable $e) {
            // Verbindung weg, Deadlock oder Wartezeit: Der Server kann die Transaktion des Aufrufers schon verworfen haben.
            if (Database::isConnectionLost($e) || ($e instanceof \PDOException && in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true))) {
                throw $e;
            }
            Logger::instance()->withChannel('translations')->warning('Sprachfassung konnte nicht gespiegelt werden.', ['type' => $type, 'id' => $id, 'exception' => $e->getMessage()]);
        }
    }
}
