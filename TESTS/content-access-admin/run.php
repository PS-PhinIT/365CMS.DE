<?php
/**
 * content-access-admin: Zugriffsregeln verwalten und zuordnen (Release 4.6.1, V50-03). Wegwerf-Installation über HTTP, auf MariaDB oder
 * MySQL (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`).
 *
 * `regeln.php` Seite „Zugriffsregeln“ samt Vorgaben, Rückfragen, Rechten und Protokoll; `karte.php` Karte „Zugriff“ in den drei Editoren;
 * `lockern.php` Lockern und Verschärfen ohne Pflicht, mit Pflicht und mit Stufen über alle Wege (T461-83, T461-86, T461-101);
 * `listen.php` Statusfeld, Filter, Sammelaktion, Kategorien löschen und verschieben, Häkchen „Im Teaser zeigen“; `browser.php` Tastatur,
 * axe, zwei Breiten (T461-95, T461-96).
 *
 *   php TESTS/content-access-admin/run.php [-v]      einzelne Teile: CONTENT_ACCESS_ADMIN_TEILE=regeln,karte
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once __DIR__ . '/helfer.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Texte in beiden Sprachen, jeder benutzte Schlüssel vorhanden', static function (): void {
    $wurzel = dirname(__DIR__, 2) . '/CMS/';
    $schluessel = static function (string $sprache) use ($wurzel): array {
        preg_match_all('/^  "content_access\.([a-z_.]+)": "(.+)"$/m', (string) file_get_contents($wurzel . 'lang/' . $sprache . '.yaml'), $treffer);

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
    $quelle = '';
    foreach ([...glob($wurzel . 'core/Services/Access/*.php'), ...glob($wurzel . 'admin/views/access/*.php'), $wurzel . 'admin/modules/content/AccessRulesModule.php', $wurzel . 'admin/views/partials/content-access-card.php', $wurzel . 'admin/modules/posts/PostsModule.php', $wurzel . 'admin/views/posts/list.php', $wurzel . 'admin/views/pages/list.php', $wurzel . 'admin/views/content-entries/list.php'] as $datei) {
        $quelle .= file_get_contents($datei);
    }
    preg_match_all("/(?:AccessText::get|\\\$a[rc]T)\(([^\n]{1,200})/", $quelle, $aufrufe);
    preg_match_all("/'((?:ui|sites|card|confirm|bulk|list|option|summary|refused|error)\.[a-z_.]*[a-z_])'/", implode("\n", $aufrufe[1]), $benutzt);
    T::check(count($benutzt[1]) > 100, 'Aufrufe gefunden', (string) count($benutzt[1]));
    T::same([], array_values(array_diff(array_unique($benutzt[1]), array_keys($de))), 'alle benutzten Texte vorhanden');
    $neu = array_filter(array_keys($de), static fn (string $key): bool => preg_match('/^(ui|card|confirm|bulk|list|option|summary|refused)\./', $key) === 1);
    T::same([], array_values(array_filter($neu, static fn (string $key): bool => !str_contains($quelle, "'" . $key) && !str_contains($quelle, "'" . preg_replace('/_one$/', '', $key)) && preg_match('/^(ui\.(template|roles|groups|plans|notice)|refused\.)/', $key) !== 1)), 'kein Text ohne Verwendung');
});

if (!LiveSite::configured()) {
    echo '  ' . LiveSite::skipNotice() . PHP_EOL;
    T::info(LiveSite::skipNotice());
    T::finish();
}

$r = new Redaktion('contentaccessadmin');
$p = new Regelpflege($r);
$r->php("CMS\\Services\\Content\\Types\\ContentTypeRepository::getInstance()->save(0, ['key' => 'projekt', 'label' => 'Projekte', 'singular' => 'Projekt', 'route_prefix' => 'projekte', 'content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'is_active' => '1']);");
$gruppe = $r->einfuegen('user_groups', ['name' => 'Kunden', 'slug' => 'kunden']);
$paket = $r->einfuegen('subscription_plans', ['name' => 'Premium', 'slug' => 'premium-test']);
$schreiben = ['content.editors', 'edit_all_posts', 'edit_own_posts', 'manage_pages', 'manage_translations', 'manage_content_projekt', 'edit_content_projekt'];
// Veröffentlicht, schreibt nur, verwaltet Regeln ohne Adminrolle.
$r->konto('petra', 'redaktion_a', [...$schreiben, 'posts.publish', 'pages.publish']);
$r->konto('simon', 'redaktion_b', $schreiben);
$r->konto('regina', 'regelteam', ['content_access.manage']);

/** Editor je Art: [Adresse, Kennung des Formulars, Formularziel] */
$editoren = ['post' => ['/admin/posts?', 'postForm'], 'page' => ['/admin/pages?', 'pageForm'], 'projekt' => ['/admin/content-entries?type=projekt&', 'entryForm']];
$karte = static function (string $konto, string $art, int $id) use ($r, $editoren): string {
    $feld = Rollenpflege::dokument($r->holen($konto, $editoren[$art][0] . ($id > 0 ? 'action=edit&id=' . $id : 'action=edit'))['body'])->querySelector('#contentAccessCard');

    return $feld === null ? '' : trim((string) preg_replace('/\s+/u', ' ', $feld->textContent));
};
$speichern = static function (string $konto, string $art, int $id, array $werte) use ($p, $editoren): array {
    return $p->senden($konto, $editoren[$art][0] . ($id > 0 ? 'action=edit&id=' . $id : 'action=edit'), $editoren[$art][1], $werte);
};

$teile = array_filter(explode(',', (string) getenv('CONTENT_ACCESS_ADMIN_TEILE'))) ?: ['regeln', 'karte', 'lockern', 'listen', 'browser'];
foreach ($teile as $teil) {
    require __DIR__ . '/' . basename($teil) . '.php';
}
T::same('', $r->fehler(), 'keine Fehler im Protokoll');

T::finish();
