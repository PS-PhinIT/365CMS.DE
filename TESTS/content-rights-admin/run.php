<?php
/**
 * content-rights-admin: Bereichsregeln in der Oberfläche (Release 4.6.1). Wegwerf-Installation über HTTP, auf MariaDB oder MySQL (nur mit
 * `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`).
 *
 * `regeln.php` Reiter „Bereiche“: anlegen, ändern, löschen, gleichzeitiges Ändern, Vorlagen, Vergleich, Kopie, Umbenennen, Audit-Protokoll
 * (T461-35, T461-45), `felder.php` gesperrte Felder und „Warum?“ in Editoren und Listen ohne Skript, `pruefen.php` „Rechte prüfen“ gegen echte
 * Speicherversuche (T461-39), `browser.php` Tastatur, axe, Breiten, beide Sprachen, Block-Editor (T461-47).
 *
 *   php TESTS/content-rights-admin/run.php [-v]      einzelne Teile: CONTENT_RIGHTS_ADMIN_TEILE=regeln,felder
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once __DIR__ . '/helfer.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Texte in beiden Sprachen, jeder benutzte Schlüssel vorhanden', static function (): void {
    $wurzel = dirname(__DIR__, 2) . '/CMS/';
    $schluessel = static function (string $sprache) use ($wurzel): array {
        preg_match_all('/^  "(content_rights\.[a-z_.]+)": "(.+)"$/m', (string) file_get_contents($wurzel . 'lang/' . $sprache . '.yaml'), $treffer);

        return array_combine($treffer[1], $treffer[2]);
    };
    [$de, $en] = [$schluessel('de'), $schluessel('en')];
    T::same([], array_merge(array_diff(array_keys($de), array_keys($en)), array_diff(array_keys($en), array_keys($de))), 'dieselben Schlüssel');
    $platzhalter = static function (string $text): array {
        preg_match_all('/\{[a-z]+\}/', $text, $treffer);
        sort($treffer[0]);

        return $treffer[0];
    };
    T::same([], array_keys(array_filter($de, static fn (string $text, string $key): bool => $platzhalter($text) !== $platzhalter($en[$key] ?? ''), ARRAY_FILTER_USE_BOTH)), 'dieselben Platzhalter');
    $fehlt = [];
    foreach ([...glob($wurzel . 'core/Services/Content/Access/*.php'), ...glob($wurzel . 'admin/views/users/role-*.php'), $wurzel . 'admin/modules/users/RoleAreasModule.php'] as $datei) {
        preg_match_all("/RightsText::get\('([a-z_.]+)'/", (string) file_get_contents($datei), $treffer);
        $fehlt = [...$fehlt, ...array_filter($treffer[1], static fn (string $key): bool => !str_ends_with($key, '.') && !isset($de['content_rights.' . $key]))];
    }
    T::same([], $fehlt, 'alle benutzten Texte vorhanden');
});

if (!LiveSite::configured()) {
    echo '  ' . LiveSite::skipNotice() . PHP_EOL;
    T::info(LiveSite::skipNotice());
    T::finish();
}

$r = new Redaktion('contentrightsadmin');
$p = new Rollenpflege($r);
$kategorie = [];
foreach (['news' => 0, 'regional' => 'news', 'technik' => 0] as $slug => $eltern) {
    $kategorie[$slug] = $r->einfuegen('post_categories', ['name' => ucfirst($slug), 'slug' => $slug, 'parent_id' => $eltern ? $kategorie[$eltern] : null]);
}
$r->php("CMS\\Services\\Content\\Types\\ContentTypeRepository::getInstance()->save(0, ['key' => 'projekt', 'label' => 'Projekte', 'singular' => 'Projekt', 'route_prefix' => 'projekte', 'content' => '1', 'excerpt' => '1', 'is_active' => '1']);");
$typ = (int) $r->wert("SELECT id FROM cms_content_types WHERE slug = 'projekt'");
$alles = ['content.editors', 'edit_all_posts', 'manage_pages', 'posts.publish', 'pages.publish', 'manage_translations', 'manage_content_projekt', 'edit_content_projekt'];
foreach (['nina' => 'nachrichten', 'sven' => 'seo_team', 'frei' => 'ohne_regel'] as $name => $rolle) {
    $r->konto($name, $rolle, $alles);
}

$teile = array_filter(explode(',', (string) getenv('CONTENT_RIGHTS_ADMIN_TEILE'))) ?: ['regeln', 'felder', 'pruefen', 'browser'];
foreach ($teile as $teil) {
    require __DIR__ . '/' . basename($teil) . '.php';
}
T::same('', $r->fehler(), 'keine Fehler im Protokoll');

T::finish();
