<?php
declare(strict_types=1);

namespace CMS\Ops;

use CMS\Database;
use CMS\Services\Content\Publication;
use CMS\Services\Trash\PageTrashProvider;
use CMS\Services\Trash\TrashSupport;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Veröffentlichte Seiten, deren Termin noch in der Zukunft liegt (4.6.1, B46-05). Nur für den Hinweis rund um das Update auf v37.
 *
 * Der erste Aufruf nach dem Tausch der Dateien hebt das Schema selbst an, bevor jemand die Vorprüfung öffnet. Die Migration merkt sich
 * deshalb die betroffenen Seiten; der Hinweis bleibt, bis keine davon mehr auf ihren Termin wartet.
 */
final class ScheduledPages
{
    /** Ab diesem Schemastand gilt der Termin als bekannt. */
    private const NOTICE_UNTIL_SCHEMA = 37;
    /** Höchste Seitennummer beim Update auf v37, nur gesetzt, wenn es betroffene Seiten gab. */
    public const OPTION = 'scheduled_pages_notice';
    private const MAX_LISTED = 10;
    /** Adressen, unter denen die Website ohne Zuordnung eine Seite erwartet. */
    private const CONTACT_SLUGS = ['contact', 'kontakt'];

    private function __construct()
    {
    }

    /** Steht das Datenbank-Update noch aus, das die Änderung ankündigt, oder hat es betroffene Seiten gemerkt? */
    public static function isNoticeDue(Database $db): bool
    {
        $versions = [];
        $remembered = false;
        foreach ($db->get_results("SELECT option_name, option_value FROM {$db->getPrefix()}settings WHERE option_name IN ('installed_cms_schema_version', 'db_schema_version', '" . self::OPTION . "')") ?: [] as $row) {
            if ($row->option_name === self::OPTION) {
                $remembered = (int) $row->option_value > 0;
            } elseif (preg_match('/^v(\d+)$/', trim((string) $row->option_value), $match) === 1) {
                $versions[] = (int) $match[1];
            }
        }

        // Ohne gespeicherten Stand (Neuinstallation) gibt es nichts anzukündigen.
        return $remembered || ($versions !== [] && max($versions) < self::NOTICE_UNTIL_SCHEMA);
    }

    /** Vor dem Anheben des Schemas: betroffene Seiten für den Hinweis merken. `$schema` ist der bisherige Stand, leer bei der Neuinstallation. */
    public static function remember(Database $db, string $schema): void
    {
        if (preg_match('/^v(\d+)$/', trim($schema), $match) !== 1 || (int) $match[1] >= self::NOTICE_UNTIL_SCHEMA) {
            return;
        }
        $last = (int) $db->get_var("SELECT MAX(p.id) FROM {$db->getPrefix()}pages p WHERE " . Publication::scheduledSql('p'));
        if ($last > 0) {
            $db->execute(
                "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                [self::OPTION, (string) $last]
            );
        }
    }

    /**
     * @return array{count: int, pages: list<array{title: string, published_at: string}>, assigned: list<array{role: string, title: string, published_at: string}>}
     */
    public static function report(Database $db): array
    {
        $prefix = $db->getPrefix();
        $where = Publication::scheduledSql('p');
        $last = (int) $db->get_var("SELECT option_value FROM {$prefix}settings WHERE option_name = ?", [self::OPTION]);
        if ($last > 0) {
            // Seiten, die erst nach dem Update dazukamen, betrifft die Änderung nicht.
            $where .= " AND p.id <= {$last}";
        }
        $options = PageTrashProvider::PAGE_ASSIGNMENT_OPTIONS;
        $roles = [];
        // Vor 4.1 speicherten die Anmeldeseiten ihre Auswahl mit eigenem Präfix; gleiche Seiten erscheinen nur einmal.
        $names = [...array_keys($options), ...array_map(static fn (string $name): string => 'cms_loginpage_' . $name, array_keys($options))];
        $rows = $db->get_results(
            "SELECT option_name, option_value FROM {$prefix}settings WHERE option_name IN (" . implode(', ', array_fill(0, count($names), '?')) . ')',
            $names
        ) ?: [];
        foreach ($rows as $row) {
            $name = (string) $row->option_name;
            $login = str_starts_with($name, 'cms_loginpage_');
            $label = TrashSupport::t($options[$login ? substr($name, strlen('cms_loginpage_')) : $name]);
            if ((int) $row->option_value > 0) {
                $roles[(int) $row->option_value][$label] = $label;
            }
        }

        $listed = $db->get_results("SELECT p.id, p.title, p.slug, p.published_at FROM {$prefix}pages p WHERE {$where} ORDER BY p.published_at, p.id LIMIT " . self::MAX_LISTED) ?: [];
        $contact = "'" . implode("', '", self::CONTACT_SLUGS) . "'";
        $assigned = $db->get_results(
            "SELECT p.id, p.title, p.slug, p.published_at FROM {$prefix}pages p WHERE {$where} AND (p.slug IN ({$contact})"
                . ($roles !== [] ? ' OR p.id IN (' . implode(', ', array_keys($roles)) . ')' : '') . ') ORDER BY p.published_at, p.id'
        ) ?: [];

        return [
            'count' => (int) $db->get_var("SELECT COUNT(*) FROM {$prefix}pages p WHERE {$where}"),
            'pages' => array_map(self::entry(...), $listed),
            'assigned' => array_map(static fn (object $page): array => [
                'role' => implode(', ', [...array_values($roles[(int) $page->id] ?? []), ...(in_array((string) $page->slug, self::CONTACT_SLUGS, true) ? ['Kontaktseite'] : [])]),
            ] + self::entry($page), $assigned),
        ];
    }

    /** @return array{title: string, published_at: string} */
    private static function entry(object $page): array
    {
        $title = trim((string) $page->title);

        return ['title' => mb_substr($title !== '' ? $title : '/' . $page->slug, 0, 120), 'published_at' => (string) $page->published_at];
    }
}
