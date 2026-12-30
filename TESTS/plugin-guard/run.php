<?php
/**
 * Fehlerschutz für Plugins und Notzugang (4.4.3, V50-56).
 *
 * Teil 1 ohne Datenbank: Zuordnung von Dateien und Ausnahmen zu einem Plugin, Zähler, Entscheidung, Meldungstext.
 * Teil 2 mit `CMS_TEST_DB_*` gegen eine Wegwerf-Installation per HTTP: absichtlich defekte Plugins. Abnahme von 4.4.3:
 * Ein defektes Plugin sperrt den Admin nicht aus.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

$repo = dirname(__DIR__, 2);
$pluginRoot = sys_get_temp_dir() . '/cms-plugin-guard-' . getmypid();
define('ABSPATH', $repo . '/CMS/');
define('PLUGIN_PATH', $pluginRoot . '/');
spl_autoload_register(static function (string $class) use ($repo): void {
    $file = $repo . '/CMS/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'CMS\\') && is_file($file)) {
        require_once $file;
    }
});

use CMS\PluginGuard;

function guardRemove(string $dir): void
{
    if (is_link($dir)) {
        unlink($dir);

        return;
    }
    if (!is_dir($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
}
mkdir($pluginRoot . '/shop', 0755, true);
register_shutdown_function(static fn () => guardRemove($pluginRoot));

T::run('Zuordnung: Datei im Pluginordner', static function () use ($pluginRoot, $repo): void {
    T::same('shop', PluginGuard::slugFromPath($pluginRoot . '/shop/src/A.php'), 'Datei im Plugin');
    T::same('shop', PluginGuard::slugFromPath(str_replace('/', '\\', $pluginRoot . '/shop/a.php')), 'Schreibweise mit Backslash');
    T::same(null, PluginGuard::slugFromPath($repo . '/CMS/core/Router.php'), 'Kerndatei');
    T::same(null, PluginGuard::slugFromPath($pluginRoot . '-other/shop/a.php'), 'Ordner mit gleichem Anfang');
    T::same(null, PluginGuard::slugFromPath(''), 'ohne Datei');
});

T::run('Zuordnung: Ausnahme aus dem Kern', static function () use ($pluginRoot): void {
    file_put_contents($pluginRoot . '/shop/call.php', "<?php\nreturn static fn (callable \$run) => \$run();\n");
    $call = require $pluginRoot . '/shop/call.php';
    $thrown = static function (Throwable $e) use ($call): Throwable {
        try {
            // Neu erzeugt, damit der Aufrufweg durch das Plugin führt.
            $call(static fn () => throw new ($e::class)($e->getMessage(), 0, $e->getPrevious()));
        } catch (Throwable $caught) {
            return $caught;
        }
        throw new LogicException('nicht geworfen');
    };
    T::same('shop', PluginGuard::slugFromThrowable($thrown(new TypeError('x'))), 'Programmierfehler: innerste Plugin-Datei im Aufrufweg');
    T::same(null, PluginGuard::slugFromThrowable($thrown(new RuntimeException('Netz'))), 'Laufzeitfehler im Kern ist kein defektes Plugin');
    T::same('shop', PluginGuard::slugFromThrowable($thrown(new RuntimeException('Start')), true), 'vor dem Routing zählt jeder Aufrufweg');
    T::same(null, PluginGuard::slugFromThrowable(new TypeError('Kern'), true), 'ohne Plugin im Aufrufweg');
});

T::run('Entscheidung: wann pausiert wird', static function (): void {
    $pause = PluginGuard::shouldPause(...);
    T::same([true, true, false], [$pause('load', false, 1, false, 0), $pause('load', false, 1, true, 0), $pause('load', false, 0, false, 0)], 'Laden: sofort, wenn der Aufruf zählt');
    foreach (['load' => true, 'init' => false] as $scope => $transient) {
        T::same([false, false, true], array_map(static fn (int $n): bool => $pause($scope, $transient, $n, true, 0), [1, 2, 3]), $scope . ' als Admin: beim dritten Mal');
        T::same([false, true], [$pause($scope, $transient, 9, false, PluginGuard::MIN_SPAN - 1), $pause($scope, $transient, 3, false, PluginGuard::MIN_SPAN)], $scope . ' ohne Anmeldung: erst nach der Mindestdauer');
    }
    T::same([false, true, false], [$pause('admin', false, 2, true, 0), $pause('admin', false, 3, true, 0), $pause('admin', false, 9, false, 99)], 'Admin: beim dritten Mal, nur mit Anmeldung');
    T::same([false, false], [$pause('login', false, 99, true, 99), $pause('page', false, 99, true, 99)], 'Anmeldung und Seiten: nie');
    $first = PluginGuard::nextCount(null, 1000);
    T::same(['n' => 1, 'first' => 1000], $first, 'erster Absturz');
    T::same(['n' => 2, 'first' => 1000], PluginGuard::nextCount($first, 1000 + PluginGuard::WINDOW), 'am Rand des Zeitfensters');
    T::same(['n' => 1, 'first' => 1001 + PluginGuard::WINDOW], PluginGuard::nextCount($first, 1001 + PluginGuard::WINDOW), 'danach neu');
    T::same(['n' => 1, 'first' => 500], PluginGuard::nextCount($first, 500), 'Uhr zurückgestellt: neu');
});

T::run('Meldungstext: ohne Pfade und Geheimnisse', static function (): void {
    $text = PluginGuard::cleanMessage('Fehler in ' . ABSPATH . "core/A.php\nZeile 2 mit password=geheim123");
    T::check(!str_contains($text, ABSPATH) && str_contains($text, 'core/A.php'), 'Pfad gekürzt', $text);
    T::check(!str_contains($text, 'geheim123'), 'Kennwort entfernt', $text);
    T::same(300, mb_strlen(PluginGuard::cleanMessage(str_repeat('ä', 900))), 'höchstens 300 Zeichen');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('pluginguard');
$pdo = $site->pdo();
unlink($site->dir . '/plugins'); // Verknüpfung auf das Repository; eigene Plugins kommen in ein eigenes Verzeichnis
mkdir($site->dir . '/plugins');
$html = ['Accept: text/html'];

$option = static function (string $name) use ($pdo): mixed {
    $statement = $pdo->prepare('SELECT option_value FROM cms_settings WHERE option_name = ?');
    $statement->execute([$name]);
    $value = $statement->fetchColumn();

    return is_string($value) ? json_decode($value, true) : null;
};
$set = static function (string $name, mixed $value) use ($pdo): void {
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')
        ->execute([$name, is_string($value) ? $value : json_encode($value)]);
};
/** Genau ein Plugin einschalten; Stand des Fehlerschutzes leeren. */
$plugin = static function (string $slug, string $body, array $more = []) use ($site, $set, $pdo): void {
    foreach (glob($site->dir . '/plugins/*') ?: [] as $dir) {
        guardRemove($dir);
    }
    mkdir($site->dir . '/plugins/' . $slug);
    foreach (['' . $slug . '.php' => $body] + $more as $name => $code) {
        file_put_contents($site->dir . '/plugins/' . $slug . '/' . $name, "<?php\n/* Plugin Name: {$slug}\n * Version: 1.2.3 */\n" . $code);
    }
    $pdo->exec("DELETE FROM cms_settings WHERE option_name IN ('plugins_paused', 'plugin_guard_counters', 'plugin_incidents', 'emergency_access')");
    $set('active_plugins', [$slug]);
};
$paused = static fn (): array => (array) ($option('plugins_paused') ?? []);
$get = static fn (string $path, ?string $jar = null): array => $site->request($path, $jar, null, $html);

$site->request('/');
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
T::check($admin !== '', 'Administration angemeldet');

T::run('Laden bricht ab: dieselbe Anfrage läuft ohne das Plugin weiter, der erste Aufruf eines Admins pausiert', static function () use ($plugin, $get, $paused, $option, $site, $admin, $pdo): void {
    foreach (['wirft' => "throw new RuntimeException('kaputt');", 'syntax' => 'function ( {', 'fehlt' => 'gibt_es_nicht();'] as $slug => $body) {
        $plugin($slug, $body);
        T::same(200, $get('/cms-login')['status'], $slug . ': Anmeldung antwortet schon beim ersten Aufruf');
        T::same($slug === 'syntax' ? ['syntax'] : [], array_keys($paused()), $slug . ': Besucher pausieren nur bei einem Syntaxfehler sofort');
        T::same(200, $get('/admin', $admin)['status'], $slug . ': Admin erreichbar');
        T::same([$slug], array_keys($paused()), $slug . ': pausiert');
        T::same([$slug], $option('active_plugins'), $slug . ': bleibt eingeschaltet');
        T::check($site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD) !== null, $slug . ': Anmeldung gelingt');
    }
    T::same(['load', '1.2.3'], [$paused()['fehlt']['scope'], $paused()['fehlt']['version']], 'Grund und Fassung gemerkt');
    $alert = $pdo->query("SELECT severity, resolved_at FROM cms_alert_state WHERE alert_key = 'plugin.paused:fehlt'")->fetch(PDO::FETCH_ASSOC);
    T::same(['severity' => 'error', 'resolved_at' => null], $alert ?: [], 'Alarm offen');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'plugin.paused' AND metadata LIKE '%fehlt%'")->fetchColumn(), 'Audit-Eintrag');
});

T::run('Übersetzungsfehler, den PHP nicht abfängt: zweiter Aufruf läuft', static function () use ($plugin, $get, $paused, $admin): void {
    $plugin('doppelt', "require __DIR__ . '/b.php';", ['b.php' => 'class GuardDoppelt implements GibtEsNicht2 { abstract function a(); }']);
    $first = $get('/cms-login');
    T::same(500, $first['status'], 'erster Aufruf bricht ab');
    T::check(!str_contains($first['body'], 'doppelt'), 'Besucher sehen den Namen des Plugins nicht');
    T::same(['doppelt'], array_keys($paused()), 'pausiert');
    T::same([200, 200], [$get('/cms-login')['status'], $get('/admin', $admin)['status']], 'danach erreichbar');
});

T::run('Speicherlimit und exit beim Laden: nach drei Aufrufen pausiert', static function () use ($plugin, $get, $paused, $admin, $option, $site, $set): void {
    $plugin('speicher', "ini_set('memory_limit', '40M'); \$x = []; while (true) { \$x[] = str_repeat('x', 1000000); }");
    T::same([500, 500, 500], array_map(static fn (): int => $get('/admin', $admin)['status'], [1, 2, 3]), 'drei Abbrüche');
    T::same(['speicher'], array_keys($paused()), 'pausiert');

    T::same(200, $get('/admin', $admin)['status'], 'danach erreichbar');

    $plugin('ende', "echo 'fertig'; exit;");
    $get('/');
    $site->request('/admin', $admin);
    T::same(null, $option('plugin_guard_counters'), 'Startseite und Aufrufe ohne Seitenansicht zählen nicht');
    for ($i = 0; $i < 4; $i++) {
        $get('/cms-login');
    }
    T::same([], $paused(), 'ohne Anmeldung kurz nacheinander: noch nicht');
    $counters = $option('plugin_guard_counters');
    $counters['load:ende']['first'] -= PluginGuard::MIN_SPAN;
    $set('plugin_guard_counters', $counters);
    $set('emergency_access', []);
    $get('/cms-login');
    T::same([], $paused(), 'auch nach der Mindestdauer nicht durch Besucher');
    T::check(($option('emergency_access')['sent']['auto'] ?? 0) > 0, 'dafür geht der Notzugang per Mail hinaus');
    $get('/admin', $admin);
    T::same(['ende'], array_keys($paused()), 'der Aufruf eines Admins pausiert');
    T::check($site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD) !== null, 'Anmeldung gelingt');
});

T::run('Abbruch beim Start jeder Seite (cms_init): Admin sieht den Grund, nach drei Aufrufen pausiert', static function () use ($plugin, $get, $paused, $admin, $option, $set): void {
    $plugin('start', "CMS\\Hooks::addAction('cms_init', static function (): void { throw new RuntimeException('Start <b>kaputt</b>'); });");
    $public = $get('/');
    T::same(500, $public['status'], 'Website bricht ab');
    T::check(!str_contains($public['body'], 'kaputt'), 'Besucher sehen die Meldung nicht');
    $page = $get('/admin', $admin);
    T::check($page['status'] === 500 && str_contains($page['body'], '<strong>start</strong>') && str_contains($page['body'], '/cms-emergency'), 'Admin sieht Plugin und Ausweg', $page['body']);
    T::check(str_contains($page['body'], 'Start &lt;b&gt;kaputt'), 'Meldung maskiert');
    $get('/');
    $get('/admin', $admin);
    T::same(['start'], array_keys($paused()), 'nach drei Abstürzen pausiert');
    T::same([200, 200], [$get('/')['status'], $get('/admin', $admin)['status']], 'Website und Admin laufen');

    $set('fault_protection.probe', '1');
    $plugin('selten', "if (is_file(__DIR__ . '/an')) { CMS\\Hooks::addAction('cms_init', static function (): void { throw new RuntimeException('x'); }); }");
    $flag = $GLOBALS['site']->dir . '/plugins/selten/an';
    foreach ([1, 2] as $_) {
        touch($flag);
        $get('/');
        $get('/');
        unlink($flag);
        T::same(200, $get('/')['status'], 'zwischendurch ein gelungener Aufruf');
        T::same([], $option('plugin_guard_counters'), 'Zähler beginnt neu');
    }
    T::same([], $paused(), 'nicht pausiert');
});

T::run('Abbruch nur im Adminbereich: nach drei Seiten pausiert, Besucher zählen nicht', static function () use ($plugin, $get, $paused, $admin): void {
    $plugin('adminkaputt', "CMS\\Hooks::addAction('admin_head', static function (): void { strlen(); });");
    T::same(200, $get('/')['status'], 'Website läuft');
    T::check(str_contains($get('/admin', $admin)['body'], 'adminkaputt'), 'erste Seite nennt das Plugin');
    $get('/admin/posts', $admin);
    T::same([], $paused(), 'zweimal: noch nicht');
    $third = $get('/admin/plugins', $admin);
    T::check(str_contains($third['body'], 'wurde pausiert'), 'dritte Seite meldet die Pause', $third['body']);
    T::same(200, $get('/admin/plugins', $admin)['status'], 'Plugin-Verwaltung erreichbar');
});

T::run('Präparierte Anfrage: schaltet ein Plugin nicht ab', static function () use ($plugin, $get, $paused, $option, $site): void {
    $plugin('eingabe', "if (is_array(\$_GET['x'] ?? null) || \$_POST !== []) { throw new TypeError('Array'); }");
    for ($i = 0; $i < 5; $i++) {
        T::same(200, $get('/?x[]=1')['status'], 'Seite kommt ohne das Plugin');
    }
    $site->request('/cms-login', null, ['x' => '1'], ['Accept: text/html']);
    T::same([], $paused(), 'nicht pausiert');
    T::same('eingabe', $option('plugin_incidents')[0]['slug'] ?? null, 'Vorfall steht trotzdem im Admin');

    $plugin('sperre', "http_response_code(403); echo 'gesperrt'; exit;");
    $get('/cms-login');
    T::same([null, []], [$option('plugin_guard_counters'), $paused()], 'Firewall-Plugin weist Besucher ab: kein Absturz');
    $plugin('umleitung', "header('Location: /anderswo'); exit;");
    $get('/cms-login');
    T::same(null, $option('plugin_guard_counters'), 'Weiterleitung beim Laden: kein Absturz');
    $plugin('cookie', "if (is_array(\$_COOKIE['x'] ?? null)) { throw new TypeError('Array'); }");
    foreach ([1, 2, 3] as $_) {
        T::same(200, $site->request('/', null, null, ['Accept: text/html', 'Cookie: x[]=1'])['status'], 'Seite kommt ohne das Plugin');
    }
    T::same(null, $option('plugin_guard_counters'), 'präpariertes Cookie zählt nicht');
});

T::run('Abschaltbar: ohne selbsttätiges Pausieren bleibt der Notzugang', static function () use ($plugin, $get, $paused, $admin, $pdo): void {
    $statement = $pdo->prepare("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)");
    $statement->execute(['fault_protection.auto_pause', '0']);
    $plugin('dauer', "CMS\\Hooks::addAction('cms_init', static function (): void { throw new RuntimeException('x'); });");
    for ($i = 0; $i < 5; $i++) {
        $get('/admin', $admin);
    }
    T::same([], $paused(), 'nicht pausiert');
    T::same(200, $get('/cms-emergency', $admin)['status'], 'Notseite erreichbar');
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'fault_protection.auto_pause'");
});

T::run('Plugin sperrt nur die Anmeldung: Notzugang per Link, Pausieren, Fortsetzen', static function () use ($plugin, $get, $paused, $site, $pdo, $option, $admin): void {
    $plugin('tuersteher', "CMS\\Hooks::addAction('cms_before_route', static function (): void { if (str_starts_with(\$_SERVER['REQUEST_URI'], '/cms-login')) { throw new RuntimeException('zu'); } });");
    for ($i = 0; $i < 6; $i++) {
        T::same(500, $get('/cms-login')['status'], 'Anmeldung bricht ab');
    }
    T::same([], $paused(), 'Besucher können das Plugin nicht abschalten');
    $state = $option('emergency_access');
    T::same([1, ['auto']], [count($state['tokens'] ?? []), array_keys($state['sent'] ?? [])], 'genau eine Mail mit einem Link vorgesehen');

    $code = static fn (string $php): string => trim($site->runPhp($php));
    $link = $code("echo CMS\\Services\\Security\\EmergencyAccessService::getInstance()->createLink('cli');");
    $path = (string) parse_url($link, PHP_URL_PATH) . '?' . parse_url($link, PHP_URL_QUERY);
    $token = substr($path, -64);
    T::check(!str_contains((string) json_encode($option('emergency_access')), $token), 'nur der Hash ist gespeichert', $link);

    $jar = $site->newJar();
    $page = $get($path, $jar);
    T::check($page['status'] === 200 && str_contains($page['body'], 'Starten und anmelden'), 'Link zeigt eine Bestätigung', $page['body']);
    T::same(['no-referrer', 'no-store, private'], [end($page['headers']['referrer-policy']), end($page['headers']['cache-control'])], 'Kopfzeilen schützen das Token');
    T::same(500, $get('/cms-login', $jar)['status'], 'Ansehen allein ändert nichts');
    T::same(200, $get($path, $jar)['status'], 'Vorschau verbraucht den Link nicht');
    $started = $site->request('/cms-emergency', $jar, ['action' => 'redeem', 'token' => $token]);
    T::same(303, $started['status'], 'Link eingelöst');
    T::same(403, $site->request('/cms-emergency', $site->newJar(), ['action' => 'redeem', 'token' => $token])['status'], 'gilt nur einmal');
    T::same(403, $get('/cms-emergency?token=' . str_repeat('a', 64), $site->newJar())['status'], 'falscher Link');

    $form = $get('/cms-login', $jar);
    T::same(200, $form['status'], 'Anmeldung im abgesicherten Modus');
    T::check(!in_array($get('/admin/plugins', $jar)['status'], [200], true), 'der Modus meldet niemanden an');
    $login = $site->request('/cms-login', $jar, ['csrf_token' => LiveSite::csrfToken($form['body']), 'redirect' => '/admin/plugins', 'username' => LiveSite::ADMIN_USER, 'password' => LiveSite::ADMIN_PASSWORD]);
    T::same(302, $login['status'], 'angemeldet');
    $list = $get('/admin/plugins', $jar);
    T::check($list['status'] === 200 && str_contains($list['body'], 'Abgesicherter Modus: Für deine Sitzung'), 'Hinweis im Admin', substr($list['body'], 0, 400));
    T::check(str_contains($list['body'], 'Letzter Absturz'), 'letzter Absturz steht beim Plugin');
    T::same(500, $get('/cms-login')['status'], 'andere Sitzungen bleiben unverändert');

    $act = static fn (string $action): array => $site->request('/admin/plugins', $jar, ['csrf_token' => LiveSite::csrfToken($get('/admin/plugins', $jar)['body'], 'name="action" value="' . ($action === 'pause' ? 'pause' : 'resume')) ?: LiveSite::csrfToken($get('/admin/plugins', $jar)['body'], 'page-body'), 'action' => $action, 'slug' => 'tuersteher']);
    $act('pause');
    T::same(['tuersteher' => 'manual'], array_map(static fn (array $row): string => $row['scope'], $paused()), 'von Hand pausiert');
    T::same(200, $get('/cms-login')['status'], 'Anmeldung läuft für alle');
    T::check(str_contains($get('/admin/plugins', $jar)['body'], 'Fortsetzen'), 'Knopf Fortsetzen');
    $act('resume');
    T::same([], $paused(), 'fortgesetzt');
    T::same(['tuersteher'], $option('active_plugins'), 'Liste der eingeschalteten Plugins unverändert');

    $leave = $get('/cms-emergency', $jar)['body'];
    T::same(303, $site->request('/cms-emergency', $jar, ['action' => 'leave', 'csrf_token' => LiveSite::csrfToken($leave)])['status'], 'Modus beendet');
    T::same(500, $get('/cms-login', $jar)['status'], 'Plugins laden wieder');
});

T::run('Notseite: Anforderung, Rechte, Grenzen', static function () use ($plugin, $get, $site, $option, $admin, $pdo): void {
    $plugin('haengt', "CMS\\Hooks::addAction('cms_init', static function (): void { exit('leer'); });");
    T::same('leer', $get('/cms-login')['body'], 'Plugin beantwortet jede Anfrage selbst');
    $jar = $site->newJar();
    $page = $get('/cms-emergency', $jar);
    T::check($page['status'] === 200 && str_contains($page['body'], 'Link anfordern') && !str_contains($page['body'], LiveSite::ADMIN_EMAIL), 'Notseite trotzdem da, ohne Adresse', $page['body']);
    T::same(403, $site->request('/cms-emergency', $jar, ['action' => 'request', 'csrf_token' => 'falsch'])['status'], 'ohne gültiges Formular');
    T::same(null, $option('emergency_access'), 'kein Link erzeugt');
    $token = LiveSite::csrfToken($page['body']);
    $answer = $site->request('/cms-emergency', $jar, ['action' => 'request', 'csrf_token' => $token]);
    T::same(1, count($option('emergency_access')['tokens'] ?? []), 'Link erzeugt', $answer['body']);
    $again = $site->request('/cms-emergency', $jar, ['action' => 'request', 'csrf_token' => LiveSite::csrfToken($get('/cms-emergency', $jar)['body'])]);
    T::same(1, count($option('emergency_access')['tokens'] ?? []), 'zweite Anforderung: keine weitere Mail');
    $plain = static fn (array $page): string => (string) preg_replace('/nonce="[^"]*"/', '', $page['body']);
    T::same($plain($answer), $plain($again), 'Antwort verrät das nicht');

    // Ohne Anmeldung startet „enter“ nichts.
    $site->request('/cms-emergency', $jar, ['action' => 'enter', 'csrf_token' => LiveSite::csrfToken($get('/cms-emergency', $jar)['body'])]);
    T::same('leer', $get('/cms-login', $jar)['body'], 'Besucher starten den Modus nicht');
    $member = $site->createUser('mitglied', 'Mitglied-Live-2026!x');
    T::check($member > 0, 'Mitglied angelegt');
    $site->request('/cms-emergency', $admin, ['action' => 'enter', 'csrf_token' => LiveSite::csrfToken($get('/cms-emergency', $admin)['body'])]);
    T::same(200, $get('/admin/plugins', $admin)['status'], 'Admin startet den Modus direkt');

    $pdo->exec('DELETE FROM cms_login_attempts');
    $statuses = [];
    for ($i = 0; $i < 12; $i++) {
        $statuses[] = $get('/cms-emergency?token=' . str_repeat('b', 64), $jar)['status'];
    }
    T::same(429, end($statuses), 'Durchprobieren wird gebremst', implode(',', $statuses));
});

T::run('CMS_SAFE_MODE in der Konfiguration', static function () use ($plugin, $get, $site, $paused): void {
    $plugin('wirft', "throw new RuntimeException('kaputt');");
    $config = $site->dir . '/config/app.php';
    $before = (string) file_get_contents($config);
    file_put_contents($config, str_replace("define('CMS_DEBUG'", "define('CMS_SAFE_MODE', true);\ndefine('CMS_DEBUG'", $before));
    sleep(3); // OPcache prüft Dateien alle zwei Sekunden
    T::same([200, []], [$get('/cms-login')['status'], $paused()], 'kein Plugin geladen');
    file_put_contents($config, $before);
});

T::run('Konsole: auflisten, pausieren, fortsetzen, Link', static function () use ($plugin, $site, $paused, $option, $pdo): void {
    $plugin('sperrt', "exit('weg');");
    $cli = static function (string ...$args) use ($site): array {
        $process = proc_open([PHP_BINARY, $site->dir . '/cli.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = [(string) stream_get_contents($pipes[1]), (string) stream_get_contents($pipes[2])];

        return [proc_close($process), ...$out];
    };
    $pause = $cli('--no-plugins', 'plugin:pause', 'sperrt', '--allow-root');
    T::same([0, ['sperrt']], [$pause[0], array_keys($paused())], 'pausiert, obwohl das Plugin die Konsole beendet', implode(' | ', $pause));
    T::same(['sperrt'], $option('active_plugins'), 'Liste unverändert');
    $list = $cli('plugin:list', '--json', '--allow-root');
    $data = json_decode($list[1], true)['data'] ?? [];
    T::same([1, 'sperrt', true, 'manual'], [$data['paused'] ?? null, $data['plugins'][0]['plugin'] ?? null, $data['plugins'][0]['paused'] ?? null, $data['plugins'][0]['reason'] ?? null], 'Liste', $list[1] . $list[2]);
    T::same(1, $cli('plugin:pause', 'gibtesnicht', '--allow-root')[0], 'nicht eingeschaltet: Exit 1');
    T::same(2, $cli('plugin:pause', '../x', '--allow-root')[0], 'ungültiger Name: Exit 2');
    $link = $cli('plugin:emergency-link', '--allow-root');
    T::check($link[0] === 0 && preg_match('#/cms-emergency\?token=([a-f0-9]{64})\s#', $link[1], $m) === 1, 'Link ausgegeben', $link[1] . $link[2]);
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE CONCAT_WS(' ', description, metadata) LIKE '%" . ($m[1] ?? 'token=') . "%'")->fetchColumn(), 'Audit ohne Link');
    T::same([0, []], [$cli('--no-plugins', 'plugin:resume', 'sperrt', '--allow-root')[0], $paused()], 'fortgesetzt');
});

T::run('Einschalten, Fortsetzen und Löschen', static function () use ($plugin, $get, $site, $paused, $option, $admin, $set): void {
    $plugin('probe', "throw new RuntimeException('beim Einschalten');");
    $set('active_plugins', []);
    $act = static fn (string $action): array => $site->request('/admin/plugins', $admin, ['csrf_token' => LiveSite::csrfToken($get('/admin/plugins', $admin)['body'], 'page-body'), 'action' => $action, 'slug' => 'probe']);
    $act('activate');
    T::same([], $option('active_plugins'), 'bricht beim Einschalten ab: bleibt ausgeschaltet');
    T::check(str_contains($get('/admin/plugins', $admin)['body'], 'beim Einschalten'), 'Meldung nennt den Grund');
    $set('active_plugins', ['probe']);
    $set('plugins_paused', ['probe' => ['since' => time(), 'scope' => 'load']]);
    $act('deactivate');
    T::same([[], []], [$option('active_plugins'), $paused()], 'Ausschalten hebt die Pause auf');
    file_put_contents($site->dir . '/plugins/probe/probe.php', "<?php\n// Version: 1\nfunction ( {");
    $set('active_plugins', ['probe']);
    $set('plugins_paused', ['probe' => ['since' => time(), 'scope' => 'load']]);
    $act('resume');
    T::same(['probe'], array_keys($paused()), 'Fortsetzen lehnt einen Syntaxfehler ab');
});

T::finish();
