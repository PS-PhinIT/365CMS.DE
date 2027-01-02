<?php
/**
 * Import und Export mit Zugriffsregeln (Release 4.6.1, K461-37; T461-80 und T461-86, Teil Import): Regeln, Inhalte, Kategorien,
 * Inhaltstypen und Blockregeln wandern auf eine Website mit anderen Nummern.
 *
 * Aufruf: php TESTS/content-access-exchange/run.php [-v]   (braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('accessexchange');
$site->request('/');
$site->createUser('schreiber', 'Passwort-123!', 'editor');
foreach (['manage_settings' => true, 'manage_categories' => true, 'edit_all_posts' => true, 'manage_pages' => true, 'posts.publish' => false, 'pages.publish' => false, 'content_access.manage' => false] as $right => $granted) {
    $site->grant('editor', $right, $granted);
}
$output = $site->runPhp('require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . ";\nCMS\\Bootstrap::instance();\nrequire " . var_export(__DIR__ . '/dienst.php', true) . ';');
$data = json_decode(explode('@@', $output)[1] ?? '', true);
T::check(is_array($data), 'Lauf in der Installation', mb_substr($output, 0, 3000));
foreach ($data ?? [] as [$section, $checks]) {
    T::run($section, static function () use ($checks): void {
        foreach ($checks as [$expected, $actual, $text]) {
            T::same($expected, $actual, $text);
        }
    });
}
T::run('Protokolle ohne Fehler', static function () use ($site): void {
    T::same([], array_values(preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: []), 'keine PHP-Meldung');
});

T::finish();
