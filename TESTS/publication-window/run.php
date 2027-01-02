<?php
/**
 * Veröffentlicht oder geplant? (4.6.1: B46-05, B46-06, B46-09)
 *
 *  - eine Bedingung für Beiträge, Seiten und Einträge, als SQL und für eine gelesene Zeile, auch in der Zeitumstellung;
 *  - Hinweis der Vorprüfung auf Seiten mit Termin in der Zukunft;
 *  - `http.php`: geplante Seite auf allen Wegen der Website vor und nach dem Termin, Zwischenspeicher, Kommentare vor dem Termin,
 *    Weiterleitungen auf private und geplante Inhalte.
 *
 * Die Datenbankteile brauchen `CMS_TEST_DB_HOST`, `CMS_TEST_DB_USER` (und `CMS_TEST_DB_PASS`) und entfallen sonst mit Hinweis.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/publication-window/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
define('SITE_URL', 'https://cms.test');

require_once dirname(__DIR__) . '/lib/Mutant.php';
spl_autoload_register(static function (string $class): void {
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'CMS\\') && is_file($file)) {
        Mutant::load($file);
    }
});
require_once ABSPATH . 'includes/functions.php';
require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

use CMS\Database;
use CMS\Ops\Preflight;
use CMS\Ops\ScheduledPages;
use CMS\Routing\ContentVisibility;
use CMS\SchemaManager;
use CMS\Services\Content\Publication;

T::$verbose = in_array('-v', $argv ?? [], true);
date_default_timezone_set('Europe/Berlin');

T::run('B46-05: Bedingung als SQL bleibt wörtlich wie in 4.6.0', static function (): void {
    foreach (['' => '', 'p' => 'p.', 'pg.' => 'pg.'] as $alias => $column) {
        $sql = (string) preg_replace('/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', 'JETZT', cms_post_publication_where($alias));
        T::same("({$column}status = 'published' AND ({$column}published_at IS NULL OR {$column}published_at <= 'JETZT'))", $sql, 'Alias „' . $alias . '“');
    }
    T::check(abs((int) strtotime(substr(Publication::sql(), -22, 19)) - time()) <= 2, 'Vergleich mit der aktuellen Ortszeit');
});

T::run('B46-05: gelesene Zeile', static function (): void {
    $past = date('Y-m-d H:i:s', time() - 60);
    $future = date('Y-m-d H:i:s', time() + 3600);
    $cases = [
        'ohne Termin' => [['status' => 'published', 'published_at' => null], true, false],
        'Termin vorbei' => [['status' => 'published', 'published_at' => $past], true, false],
        'Termin in der Zukunft' => [['status' => 'published', 'published_at' => $future], false, true],
        'Schreibweise mit T, ohne Sekunden' => [['status' => 'published', 'published_at' => str_replace(' ', 'T', substr($future, 0, 16))], false, true],
        'Entwurf' => [['status' => 'draft', 'published_at' => $past], false, false],
        'privat mit Termin' => [['status' => 'private', 'published_at' => $future], false, false],
        'kein Datum: gesperrt' => [['status' => 'published', 'published_at' => 'irgendwann'], false, true],
        'leere Zeile' => [[], false, false],
    ];
    foreach ($cases as $label => [$row, $public, $scheduled]) {
        T::same([$public, $scheduled, $public, $scheduled], [cms_post_is_publicly_visible($row), cms_post_is_scheduled($row), Publication::isPublic((object) $row), Publication::isScheduled((object) $row)], $label);
    }
    T::same(ContentVisibility::DENY, ContentVisibility::decide(['status' => 'published', 'published_at' => $future], 'manage_pages'), 'decide(): vor dem Termin wie ein Entwurf');
    T::same(ContentVisibility::PUBLIC, ContentVisibility::decide(['status' => 'published', 'published_at' => $past], 'manage_pages'), 'decide(): nach dem Termin öffentlich');
    T::same(ContentVisibility::LOGIN, ContentVisibility::decide(['status' => 'private', 'published_at' => $future], 'manage_pages'), 'decide(): privat bleibt beim bisherigen Verhalten');
});

T::run('B46-05: die Zeile der Vorprüfung nennt Zahl und zugeordnete Seiten', static function (): void {
    T::same([], Preflight::scheduledPagesRows(['count' => 0, 'pages' => [], 'assigned' => []]), 'ohne betroffene Seite keine Zeile');
    $page = ['title' => 'Aktion', 'published_at' => '2030-05-01 09:30:00'];
    $row = Preflight::scheduledPagesRows(['count' => 1, 'pages' => [$page], 'assigned' => []])[0];
    T::same(['1', 'info'], [$row['current'], $row['status']], 'eine Seite: Hinweis, keine Warnung');
    T::check(str_contains($row['instruction'], '„Aktion“ (01.05.2030 09:30)'), 'mit Titel und Termin', $row['instruction']);
    $row = Preflight::scheduledPagesRows(['count' => 12, 'pages' => [$page], 'assigned' => [['role' => 'Impressum'] + $page]])[0];
    T::same(['12', 'warning'], [$row['current'], $row['status']], 'zugeordnete Seite: Warnung');
    T::check(str_contains($row['instruction'], 'Impressum „Aktion“'), 'Zuordnung einzeln genannt', $row['instruction']);
});

if (!MariaDbTestDatabase::configured()) {
    T::info(MariaDbTestDatabase::skipNotice());
    T::finish();
}

/** @param list<string> $tables */
function publicationDatabase(array $tables): MariaDbTestDatabase
{
    $db = MariaDbTestDatabase::create();
    $queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
    foreach ($tables as $table) {
        $db->getPdo()->exec($queries[$table]);
    }
    (new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);

    return $db;
}

T::run('B46-05: SQL und PHP urteilen gleich, in jeder Zeitzone und um die aktuelle Sekunde', static function (): void {
    $db = publicationDatabase(['pages']);
    try {
        foreach (['Europe/Berlin', 'UTC', 'America/St_Johns', 'Pacific/Kiritimati'] as $zone) {
            date_default_timezone_set($zone);
            $db->execute('DELETE FROM cms_pages');
            $id = 0;
            foreach ([null, -86400, -3600, -5, 3600, 86400] as $offset) {
                foreach (['published', 'draft', 'private'] as $status) {
                    $db->execute("INSERT INTO cms_pages (id, title, slug, content, status, published_at) VALUES (?, 'x', ?, '', ?, ?)",
                        [++$id, 's' . $id, $status, $offset === null ? null : date('Y-m-d H:i:s', time() + $offset)]);
                }
            }
            $sql = array_map(intval(...), $db->get_col('SELECT id FROM cms_pages WHERE ' . Publication::sql() . ' ORDER BY id'));
            $rows = $db->get_results('SELECT id, status, published_at FROM cms_pages ORDER BY id');
            $php = array_values(array_map(static fn (object $row): int => (int) $row->id, array_filter($rows, Publication::isPublic(...))));
            T::same([1, 4, 7, 10], $sql, $zone . ': SQL');
            T::same($sql, $php, $zone . ': PHP wie SQL');
            $sql = array_map(intval(...), $db->get_col('SELECT id FROM cms_pages WHERE ' . Publication::scheduledSql() . ' ORDER BY id'));
            T::same([13, 16], $sql, $zone . ': geplant in SQL');
        }
    } finally {
        date_default_timezone_set('Europe/Berlin');
        $db->dispose();
    }
});

T::run('B46-05: Vorprüfung ermittelt betroffene Seiten nur vor dem Datenbank-Update', static function (): void {
    $db = publicationDatabase(['pages', 'settings']);
    $future = date('Y-m-d H:i:s', time() + 86400);
    $insert = static function (int $id, string $title, string $slug, ?string $date, string $status = 'published') use ($db): void {
        $db->execute("INSERT INTO cms_pages (id, title, slug, content, status, published_at) VALUES (?, ?, ?, '', ?, ?)", [$id, $title, $slug, $status, $date]);
    };
    $insert(1, 'Impressum neu', 'impressum', $future);
    $insert(2, 'Kontakt', 'kontakt', $future);
    $insert(3, 'Aktion', 'aktion', $future);
    $insert(4, 'Datenschutz', 'datenschutz', null);
    $insert(5, 'Geplanter Entwurf', 'entwurf', $future, 'draft');
    $insert(6, 'AGB neu', 'agb', $future);
    foreach (['imprint_page_id' => '1', 'privacy_page_id' => '4', 'cms_loginpage_terms_page_id' => '6', 'installed_cms_schema_version' => 'v36'] as $name => $value) {
        $db->execute('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)', [$name, $value]);
    }
    T::check(ScheduledPages::isNoticeDue($db), 'Stand v36: Hinweis fällig');
    $report = ScheduledPages::report($db);
    T::same(4, $report['count'], 'Zahl ohne Entwurf und ohne Seiten ohne Termin');
    T::same(['Impressum neu', 'Kontakt', 'AGB neu'], array_column($report['assigned'], 'title'), 'Impressum, Kontaktseite und AGB der Anmeldung einzeln');
    $db->execute("UPDATE cms_settings SET option_value = 'v37' WHERE option_name = 'installed_cms_schema_version'");
    T::check(!ScheduledPages::isNoticeDue($db), 'ab v37 kein Hinweis');
    $db->execute("DELETE FROM cms_settings WHERE option_name = 'installed_cms_schema_version'");
    T::check(!ScheduledPages::isNoticeDue($db), 'Neuinstallation: kein Hinweis');
    ScheduledPages::remember($db, '');
    ScheduledPages::remember($db, 'v37');
    T::check(!ScheduledPages::isNoticeDue($db), 'Neuinstallation und aktueller Stand merken nichts');
    ScheduledPages::remember($db, 'v36');
    $insert(7, 'Erst nach dem Update geplant', 'danach', $future);
    T::same([true, 4], [ScheduledPages::isNoticeDue($db), ScheduledPages::report($db)['count']], 'beim Update gemerkt: nur die Seiten von damals');
    $db->execute("UPDATE cms_pages SET published_at = NULL WHERE id < 7");
    T::same(0, ScheduledPages::report($db)['count'], 'ohne wartende Seite von damals leer');
    $db->dispose();
});

require __DIR__ . '/http.php';
T::finish();
