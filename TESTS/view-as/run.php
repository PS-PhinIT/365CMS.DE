<?php
/**
 * view-as: „Als Benutzer ansehen“, Kern (4.5.4, V50-14). Wegwerf-Installationen über HTTP, auf MariaDB oder MySQL
 * (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`).
 *
 * `schichten.php` Schreibsperre Schicht für Schicht (T454-40 bis T454-42), `start.php` Start und angesehenes Konto (T454-50, T454-51),
 * `wege.php` Positivliste der Wege, Schreibweisen, Dateien, Token im Protokoll (T454-52 bis T454-54, T454-57, T454-60),
 * `spuren.php` Datenbank und Dateien bleiben unverändert (T454-43, T454-44), `ende.php` Ende, Ablauf, Protokollfehler (T454-56, T454-58, T454-59),
 * `plugins.php` Hooks, Filter, Kacheln und die ausgeschaltete Funktion, `oberflaeche.php` Schalter, Start, Balken, gesperrte Seiten und Meldung
 * nach dem Ende (T454-60, T454-61), `protokoll.php` Seite /admin/view-as-log, `browser.php` Bedienung bei 390 und 1280 Pixeln mit axe (T454-61).
 *
 *   php TESTS/view-as/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once __DIR__ . '/helfer.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Texte und Hooks stehen an ihrem Platz', static function (): void {
    $wurzel = dirname(__DIR__, 2);
    $schluessel = static function (string $sprache) use ($wurzel): array {
        preg_match_all('/^  "(view_as\.[a-z_.]+)": "(.+)"$/m', (string) file_get_contents($wurzel . '/CMS/lang/' . $sprache . '.yaml'), $treffer);

        return array_combine($treffer[1], $treffer[2]);
    };
    [$de, $en] = [$schluessel('de'), $schluessel('en')];
    T::same(array_keys($de), array_keys($en), 'Texte in beiden Sprachen');
    foreach (['method', 'disabled', 'forbidden', 'reason', 'password', 'failed', 'missing', 'inactive', 'self', 'admin', 'rights'] as $grund) {
        T::check(isset($de['view_as.error.' . $grund]), 'Text für ' . $grund);
    }
    foreach (['ended', 'expired', 'replaced', 'disabled', 'rights', 'target'] as $grund) {
        T::check(isset($de['view_as.over.' . $grund]), 'Text für das Ende ' . $grund);
    }
    $hooks = (string) file_get_contents($wurzel . '/DOC/core/HOOKS-REFERENCE.md');
    foreach (['cms_view_as_started', 'cms_view_as_ended', 'cms_view_as_safe_routes', 'view_as_safe'] as $name) {
        T::check(str_contains($hooks, '`' . $name . '`'), $name . ' dokumentiert');
    }
});

if (!LiveSite::configured()) {
    echo '  ' . LiveSite::skipNotice() . PHP_EOL;
    T::info(LiveSite::skipNotice());
    T::finish();
}

$a = new Ansicht('viewas');
$teile = array_filter(explode(',', (string) getenv('VIEW_AS_TEILE'))) ?: ['schichten', 'start', 'wege', 'spuren', 'ende', 'plugins', 'oberflaeche', 'protokoll', 'browser'];
foreach ($teile as $teil) {
    require __DIR__ . '/' . $teil . '.php';
}

T::run('Keine Fehler im Protokoll', static function () use ($a): void {
    T::same('', $a->fehler(), 'PHP-Meldungen und durchgeschlagene Sperren');
});

T::finish('view-as');
