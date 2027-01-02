<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Database;
use CMS\Services\Content\ContentStatus;
use CMS\Services\ContentTypes\ContentTypeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sammelaktionen für Rollen mit Bereichsregeln (4.6.1): welche der gewählten Inhalte das angemeldete Konto so ändern darf. Die übrigen
 * überspringt die Aktion; die Meldung nennt nur ihre Zahl. Ein fremder Inhalt und eine Nummer, die es nicht gibt, zählen gleich.
 */
final class BulkRights
{
    /** Sammelaktion => Aktion der Regel und Feldgruppe; alles Übrige verlangt „bearbeiten“. */
    private const REQUIRED = [
        'trash' => [ContentRights::TRASH, null],
        'delete' => [ContentRights::TRASH, null],
        'restore' => [ContentRights::TRASH, null],
        'delete_permanently' => [ContentRights::DELETE, null],
        'set_category' => [ContentRights::EDIT, 'category'],
        'clear_category' => [ContentRights::EDIT, 'category'],
        'set_author_display_name' => [ContentRights::EDIT, 'byline'],
        'clear_author_display_name' => [ContentRights::EDIT, 'byline'],
    ];

    /**
     * Die erlaubten Nummern in der Reihenfolge der Auswahl; null, wenn für die Rolle keine Regeln gelten. Höchstens eine Abfrage.
     *
     * @param list<int> $ids
     * @return list<int>|null
     */
    public static function allowed(string $type, string $action, array $ids): ?array
    {
        $actor = RightsActor::current();
        if (!ContentRights::restricts($actor, $type)) {
            return null;
        }
        [$right, $group] = self::REQUIRED[$action] ?? [ContentRights::EDIT, null];
        // Die Zugriffsregel gilt für alle Sprachfassungen und gehört wie jede gemeinsame Angabe zu Deutsch.
        $scope = RightsScope::forType($actor, $right, $type, 't', $group !== null || $action === 'set_access' ? ContentRights::MAIN_LOCALE : null, $group);
        if ($ids === [] || $scope->isEmpty()) {
            return [];
        }
        [$condition, $params] = [$scope->sql, $scope->params];
        if ($action === 'draft') {
            // Aus einem sichtbaren Inhalt einen Entwurf zu machen, nimmt ihn von der Website.
            $publish = RightsScope::forType($actor, ContentRights::PUBLISH, $type, 't', ContentRights::MAIN_LOCALE);
            $visible = "'" . ContentStatus::PUBLISHED . "', '" . ContentStatus::PRIVATE . "'";
            $condition .= " AND (t.status NOT IN ({$visible}) OR {$publish->sql})";
            array_push($params, ...$publish->params);
        }
        $db = Database::instance();
        $table = $type === 'post' ? 'posts' : ($type === 'page' ? 'pages' : 'content_entries');
        $found = array_map(intval(...), $db->get_col("SELECT t.id FROM {$db->getPrefix()}{$table} t WHERE t.id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ") AND {$condition}", [...$ids, ...$params]) ?: []);

        return array_values(array_intersect($ids, $found));
    }

    /** „15 Inhalte übersprungen: nicht gefunden oder nicht in deinem Bereich.“ */
    public static function skippedNote(int $count): string
    {
        return $count <= 0 ? '' : RightsText::get($count === 1 ? 'bulk.skipped_one' : 'bulk.skipped_many', ['count' => $count]);
    }

    /**
     * Ergebnis einer Sammelaktion mit dem Hinweis auf die übersprungenen Inhalte.
     *
     * @param array<string, mixed>|null $result null: Es blieb nichts übrig
     * @return array<string, mixed>
     */
    public static function withSkipped(?array $result, int $count): array
    {
        if ($count <= 0 && $result !== null) {
            return $result;
        }
        $result ??= ['success' => false, 'error' => RightsText::get('bulk.none')];
        $text = !empty($result['success']) ? 'message' : 'error';
        $type = !empty($result['success']) ? 'warning' : ($result['type'] ?? 'danger');

        return ['type' => $type, $text => trim((string) ($result[$text] ?? '') . ' ' . self::skippedNote($count))] + $result;
    }
}
