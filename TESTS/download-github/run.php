<?php
/**
 * download-github: Downloads mit GitHub abgleichen (4.5.3, V45-GH). Alles läuft ohne Netz gegen das nachgestellte GitHub aus `github.php`.
 *
 * Ohne Datenbank: `adresse.php` Adressen und Links (T453-20, T453-31), `abruf.php` Repository, Umleitungen, Schlüssel und Grenzen (T453-21 bis
 * T453-23), `baum.php` Inhalt, Zwischenspeicher, READMEs und Bilder (T453-24, T453-26, T453-35), `releases.php` Releases (T453-53, T453-54),
 * `text.php` Texte, Lizenz und Themen (T453-34), `regeln.php` Einstellungen, Feldprüfung und Versionsnummern (T453-40, T453-48, T453-50). `texte.php` Sprachschlüssel der Verwaltung. Mit Datenbank: `schluessel.php` gespeicherter Zugangsschlüssel in einer Testinstallation,
 * `verbindung.php` Verbindungen und Abgleich (T453-21, -25, -26, -33, -40 bis -54, -60, -61) mit den Abläufen aus `abgleich/`,
 * `verwaltung.php` Reiter „GitHub“, Editor und Bildvorschläge über echtes HTTP mit den Teilen aus `verwaltung/` und im Browser (T453-30 bis -32, -35, -46 bis -48, -60),
 * `website.php` Ausgabe auf der Website samt Browser (T453-49, T453-62 bis -64).
 *
 *   php TESTS/download-github/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once __DIR__ . '/github.php';

T::$verbose = in_array('-v', $argv ?? [], true);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs-download-github-' . getmypid() . '/');
define('SITE_URL', 'https://example.test');
date_default_timezone_set('Europe/Berlin');
ini_set('error_log', '/dev/null');
$ablage = (string) realpath(sys_get_temp_dir()) . '/cms-download-github-' . bin2hex(random_bytes(4));
mkdir($ablage);
define('CMS_PRIVATE_PATH', $ablage . '/privat');
register_shutdown_function(static function () use ($ablage): void {
    exec('rm -rf ' . escapeshellarg($ablage) . ' ' . escapeshellarg(LOG_PATH));
});

require_once ABSPATH . 'core/autoload.php';

/** Grund der GithubException oder null */
function grund(Closure $aufruf): ?string
{
    try {
        $aufruf();
    } catch (CMS\Services\Downloads\Github\GithubException $e) {
        return $e->reason;
    }

    return null;
}

/** @return array<string, string> Texte der Oberfläche unter `downloads.github.error.` */
function fehlertexte(string $sprache): array
{
    preg_match_all('/^  "downloads\.github\.error\.([a-z_]+)": "(.+)"$/m', (string) file_get_contents(ABSPATH . 'lang/' . $sprache . '.yaml'), $treffer);

    return array_combine($treffer[1], $treffer[2]);
}

foreach (['adresse', 'abruf', 'baum', 'releases', 'text', 'regeln', 'texte'] as $teil) {
    require __DIR__ . '/' . $teil . '.php';
}

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}
require __DIR__ . '/schluessel.php';
require __DIR__ . '/verbindung.php';
require __DIR__ . '/verwaltung.php';
require __DIR__ . '/website.php';
T::finish();
