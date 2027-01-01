<?php
/**
 * Broken Link Checker, Lauf und Ansicht (4.5.1, V45-LINK): Der Durchgang wird trotz kaputter Inhalte fertig, verliert nach einem
 * Abbruch nichts und die Seite entwarnt nur, wenn das Ergebnis vollständig ist.
 *
 * Teil 1 ohne Datenbank: fremde Server, die auf HEAD nicht antworten.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation. Fehler einzelner Inhalte lösen Trigger auf den
 * beiden Link-Tabellen aus, damit der Test nicht an einem bestimmten kaputten Datensatz hängt.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/link-checker-run/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://www.example.test');
define('SITE_URL_PATH', '/');
T::$verbose = in_array('-v', $argv ?? [], true);

spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Links\ExternalLinkProbe;

T::run('Fremde Server ohne Antwort auf HEAD', static function (): void {
    $url = 'https://a.example/x';
    $calls = [];
    $check = static function (string $error, int $get) use ($url, &$calls): string {
        $calls = [];

        return (new ExternalLinkProbe(static function (string $method, string $u, int $timeout) use ($error, $get, &$calls): array {
            $calls[] = $method . ' ' . $timeout;

            return $method === 'HEAD' ? ['status' => 0, 'error' => 'HTTP-Request fehlgeschlagen: ' . $error] : ['status' => $get];
        }))->check($url)['result'];
    };
    foreach (['Operation timed out after 8001 milliseconds with 0 bytes received', 'Empty reply from server', 'Recv failure: Connection reset by peer', 'OpenSSL SSL_read: Connection reset by peer, errno 104'] as $error) {
        T::same('ok', $check($error, 200), 'GET geht: ' . $error);
        T::same(['HEAD 8', 'GET 5'], $calls, 'zweiter Versuch mit kürzerem Zeitlimit');
    }
    foreach (['Failed to connect to a.example port 443: Connection refused', 'Connection timed out after 4001 milliseconds', 'SSL certificate problem: certificate has expired', 'Could not resolve host: a.example'] as $error) {
        T::same('failed', $check($error, 200), 'kein zweiter Versuch: ' . $error);
        T::same(['HEAD 8'], $calls, 'nur HEAD');
    }
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('link-checker-run');
}

$site = LiveSite::start('linkcheckerrun');
$pdo = $site->pdo();
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$author = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'admin'")->fetchColumn();
$post = static fn (string $slug, string $html): int => $insert('posts', ['title' => 'Beitrag ' . $slug, 'slug' => $slug, 'content' => $html, 'status' => 'published', 'author_id' => $author, 'published_at' => '2026-01-02 10:00:00', 'created_at' => '2026-01-02 10:00:00']);
$page = static fn (string $slug): int => $insert('pages', ['title' => 'Seite ' . $slug, 'slug' => $slug, 'content' => '<p>Text</p>', 'status' => 'published', 'author_id' => $author, 'published_at' => '2026-01-02 10:00:00']);
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$url = '/admin/seo-broken-links';
$view = static fn (string $query = ''): string => $site->request($url . $query, $admin)['body'];
$submit = static function (string $action, array $fields = []) use ($site, $admin, $url, $view): array {
    return $site->request($url, $admin, ['csrf_token' => LiveSite::csrfToken($view(), 'admin-section-toolbar__actions'), 'action' => $action] + $fields);
};
$send = static fn (string $action, array $fields = []): string => $site->request((string) preg_replace('#^https?://[^/]+#', '', $submit($action, $fields)['location']), $admin)['body'];
$status = static function (string $path) use ($pdo): string {
    $statement = $pdo->prepare('SELECT status FROM cms_link_targets WHERE url = ?');
    $statement->execute([$path]);

    return (string) ($statement->fetchColumn() ?: 'fehlt');
};
$service = '\\CMS\\Bootstrap::instance(); $s = \\CMS\\Services\\Links\\LinkCheckService::getInstance(); ';
$settings = '\\CMS\\Services\\SettingsService::getInstance()';
$state = static fn (): array => (array) json_decode((string) $site->runPhp("echo json_encode(\\CMS\\Services\\Links\\LinkCheckService::getInstance()->state());"), true);
$setState = static fn (string $changes) => $site->runPhp("{$settings}->set('seo_broken_links', 'state', {$changes} + \\CMS\\Services\\Links\\LinkCheckService::getInstance()->state());");
$trigger = static function (string $name, string $event, string $body) use ($pdo): \Closure {
    $pdo->exec("CREATE TRIGGER {$name} {$event} FOR EACH ROW {$body}");

    return static fn () => $pdo->exec("DROP TRIGGER {$name}");
};
$link = static fn (string $path, string $text = 'x'): string => '<p><a href="' . $path . '">' . $text . '</a></p>';
// Ab Werk verlinkt die Startseite auf Seiten, die der Betreiber erst anlegt; hier soll nur zählen, was der Test schreibt.
$pdo->exec('DELETE FROM cms_landing_sections');
$pdo->exec('DELETE FROM cms_posts');
$pdo->exec('DELETE FROM cms_pages');

T::run('Alte Ignorierliste mit unbrauchbarem Eintrag', static function () use ($site, $settings, $service, $trigger, $pdo): void {
    $drop = $trigger('t_ign', 'BEFORE INSERT ON cms_link_targets', "BEGIN IF NEW.url = '/kaputt' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Testfehler'; END IF; END");
    $site->runPhp("{$settings}->set('seo_broken_links', 'ignored_paths', [['path' => '/kaputt'], ['path' => 'https://" . str_repeat('a', 60) . '.' . str_repeat('b', 250) . ".example/x'], ['path' => '/alt-ignoriert']]);");
    $output = $site->runPhp($service . "echo '@@' . (int) \$s->continueRound(20.0);");
    $drop();
    T::check(str_contains($output, '@@1'), 'Durchgang wird fertig', $output);
    T::same(['/alt-ignoriert'], $pdo->query("SELECT url FROM cms_link_targets WHERE ignored_at IS NOT NULL AND kind = 'internal'")->fetchAll(\PDO::FETCH_COLUMN), 'brauchbarer Eintrag übernommen');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_link_targets WHERE ignored_at IS NOT NULL AND kind = 'external'")->fetchColumn(), 'überlanger Host gekürzt übernommen');
    $pdo->exec('DELETE FROM cms_link_targets');
});

T::run('Entwarnung nennt, was fehlt', static function () use ($send, $view, $post, $link, $site, $pdo): void {
    $post('fremd', $link('https://fremd.example/x'));
    $message = $send('run_link_check');
    T::check(str_contains($message, 'Alle Inhalte sind geprüft.') && str_contains($message, 'nicht geprüft, weil der Abruf ausgeschaltet ist'), 'Meldung nennt ungeprüfte fremde Adressen');
    T::check(!str_contains($message, 'keine defekten Links'), 'keine pauschale Entwarnung');
    $body = $view();
    T::check(str_contains($body, 'Unter den geprüften Adressen ist kein defekter Link.') && str_contains($body, 'Fremde Adressen, nicht geprüft, Abruf ausgeschaltet: '), 'Ansicht nennt sie auch');
    T::check(str_contains($body, 'Geprüfte Inhalte') && preg_match('/Beitrag 1\b/', $body) === 1, 'Zahl der Inhalte je Quelle');
    T::check(!str_contains($body, 'Offene Adressen im 404-Monitor'), 'ohne 404-Einträge kein Hinweis');
    T::check(!str_contains($body, 'nicht prüfen lassen'), 'ohne nicht prüfbare Ziele kein Hinweis');
    $relative = $post('relativ', $link('seite.html'));
    $send('run_link_check');
    T::check(str_contains($view(), 'Ziele, die sich nicht prüfen lassen: 1</a>'), 'nicht prüfbare Ziele');
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$relative}");
    $send('run_link_check');

    $pdo->exec("DELETE FROM cms_not_found_logs");
    $site->request('/gibt-es-nicht-1');
    $site->request('/gibt-es-nicht-2');
    $pdo->exec("INSERT INTO cms_redirect_rules (source_path, target_url, redirect_type, is_active) VALUES ('/gibt-es-nicht-2', '/', 301, 1)");
    T::check(str_contains($view(), 'aufgerufen haben: 1</a>'), 'offene 404-Adressen ohne Weiterleitung');
    $pdo->exec("DELETE FROM cms_redirect_rules WHERE source_path = '/gibt-es-nicht-2'");

    $id = (int) $pdo->query("SELECT id FROM cms_link_targets WHERE url = 'https://fremd.example/x'")->fetchColumn();
    $send('ignore_link', ['target_id' => $id]);
    T::check(str_contains($view(), 'Von dir ignorierte Ziele: 1'), 'ignorierte Ziele in der Ansicht');
    T::check(str_contains($send('run_link_check'), 'Ein Ziel ignorierst du.'), 'ignorierte Ziele in der Meldung');
    $send('unignore_link', ['target_id' => $id]);
});

T::run('Ein kaputter Inhalt hält den Durchgang nicht auf', static function () use ($send, $view, $post, $link, $status, $state, $trigger, $pdo, $site, $service): void {
    // Links je einzeln: Der zweite von dreien lässt sich nicht speichern.
    $links = $post('drei-links', '<p><a href="/tot-a">x</a> <a href="/tot-b">kaputt</a> <a href="/tot-c">x</a></p>');
    // Ganzer Inhalt: Das Entfernen der alten Fundstelle scheitert.
    $content = $post('ganz', $link('/tot-alt'));
    $last = $post('danach', $link('/tot-danach'));
    $send('run_link_check');
    T::same(['broken', 'broken', 'broken'], [$status('/tot-b'), $status('/tot-alt'), $status('/tot-danach')], 'Ausgangslage');
    $pdo->exec('DELETE FROM cms_link_targets');
    $pdo->exec("DELETE FROM cms_link_usages WHERE source_id <> {$content}");
    $pdo->exec("UPDATE cms_posts SET content = '" . $link('/tot-neu') . "' WHERE id = {$content}");
    $drops = [
        $trigger('t_link', 'BEFORE INSERT ON cms_link_usages', "BEGIN IF NEW.link_text = 'kaputt' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Testfehler Link'; END IF; END"),
        $trigger('t_content', 'BEFORE DELETE ON cms_link_usages', "BEGIN IF OLD.source_id = {$content} AND OLD.source_type = 'post' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Testfehler Inhalt'; END IF; END"),
    ];
    // Eine ganze Quelle ist unlesbar.
    $pdo->exec('ALTER TABLE cms_reusable_blocks RENAME COLUMN status TO status_weg');
    $message = $send('run_link_check');
    $pdo->exec('ALTER TABLE cms_reusable_blocks RENAME COLUMN status_weg TO status');
    foreach ($drops as $drop) {
        $drop();
    }
    T::same(['broken', 'broken', 'broken'], [$status('/tot-a'), $status('/tot-c'), $status('/tot-danach')], 'übrige Links und Inhalte werden bewertet');
    T::check(str_contains($message, 'nicht vollständig') && str_contains($message, '3 Inhalte ließen sich nicht vollständig lesen'), 'Meldung nennt die Zahl');
    $now = $state();
    T::same([['post', $links], ['post', $content], ['reusable_block', 0]], array_map(static fn (array $entry): array => [$entry['type'], $entry['id']], $now['skipped']), 'Art und Nummer im Stand');
    T::check($now['type'] === '' && $now['finished_at'] !== '' && str_contains((string) ($now['error']['message'] ?? ''), 'Vorlage'), 'Durchgang beendet, letzter Fehler im Stand', (string) json_encode($now));
    $body = $view();
    T::check(str_contains($body, 'Übersprungene Inhalte') && str_contains($body, 'action=edit&amp;id=' . $content) && str_contains($body, 'Letzter Fehler') && str_contains($body, 'Alle Inhalte der Art „Vorlage“'), 'Ansicht nennt und verlinkt sie');
    $pdo->exec("DELETE FROM cms_posts WHERE id IN ({$links}, {$content}, {$last})");
    $send('run_link_check');
    $now = $state();
    T::same([0, null], [$now['skipped_total'], $now['error']], 'nach der Reparatur wieder sauber');
});

T::run('Gescheiterte Prüfung ist keine Entwarnung', static function () use ($site, $service, $view, $post, $link, $pdo): void {
    $id = $post('ziel-wirft', $link('/ziel-wirft'));
    $output = $site->runPhp($service . "\\CMS\\Hooks::addFilter('cms_link_is_reachable', static function (mixed \$value, string \$path) { if (\$path === '/ziel-wirft') { throw new \\RuntimeException('Testfehler'); } return \$value; }); echo '@@', json_encode(\$s->runManually(), JSON_UNESCAPED_UNICODE);");
    T::check(str_contains($output, 'Bei einem eigenen Ziel ist die Prüfung fehlgeschlagen.') && str_contains($output, '"type":"warning"') && !str_contains($output, 'kein defekter Link'), 'Meldung', $output);
    $body = $view();
    T::check(str_contains($body, 'Bei einem eigenen Ziel ist die Prüfung fehlgeschlagen.') && str_contains($body, 'Das Ergebnis ist unvollständig') && !str_contains($body, 'ist kein defekter Link.'), 'Ansicht');
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$id}");
    $site->runPhp($service . '$s->runManually();');
    T::check(!str_contains($view(), 'fehlgeschlagen'), 'danach wieder ohne Hinweis');
    $id = $post('ziel-plugin', $link('/plugin/seite'));
    $output = $site->runPhp($service . "\\CMS\\Hooks::addAction('register_routes', static function (): void { throw new \\RuntimeException('Testfehler'); }); echo '@@', json_encode(\$s->runManually(), JSON_UNESCAPED_UNICODE);");
    T::check(str_contains($output, 'Ein Plugin ist beim Nachschlagen seiner Adressen ausgefallen.') && !str_contains($output, 'kein defekter Link'), 'ausgefallenes Plugin in der Meldung', $output);
    $body = $view();
    T::check(str_contains($body, 'Ein Plugin ist beim Nachschlagen') && !str_contains($body, 'ist kein defekter Link.'), 'ausgefallenes Plugin');
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$id}");
    $site->runPhp($service . '$s->runManually();');
    T::check(!str_contains($view(), 'Ein Plugin ist beim Nachschlagen'), 'nächster Durchgang ohne Ausfall');
});

T::run('Eigene Ziele vor dem letzten Inhalt', static function () use ($site, $service, $post, $link, $status, $state, $view, $pdo): void {
    $ids = [$post('frueh', $link('/tot-frueh')), $post('spaet', $link('/tot-spaet'))];
    $pdo->exec('DELETE FROM cms_link_targets');
    // Ohne Zeit schafft ein Teillauf genau einen Inhalt; der erste Beitrag ist „fremd“, der zweite „frueh“.
    $site->runPhp($service . '$s->continueRound(0.0); $s->continueRound(0.0);');
    T::same(['broken', 'fehlt'], [$status('/tot-frueh'), $status('/tot-spaet')], 'schon bewertet, obwohl der Durchgang noch läuft');
    $now = $state();
    T::same(['post', $ids[0], ['post' => 2], false], [$now['type'], $now['after_id'], $now['indexed'], $now['open']], 'Fortschritt im Stand');
    $body = $view();
    T::check(str_contains($body, 'Laufender Durchgang') && preg_match('/Quelle 1 von \d+: Beitrag/', $body) === 1 && str_contains($body, 'Letzter vollständiger Durchgang'), 'Fortschritt in der Ansicht');

    // Fast die ganze Zeit gehört den Inhalten: höchstens ein Viertel für neue Ziele.
    $many = implode(' ', array_map(static fn (int $n): string => '<a href="/masse-' . $n . '">x</a>', range(1, 3000)));
    $ids[] = $post('masse', $many);
    $site->runPhp($service . '$s->continueRound(20.0);');
    T::same('broken', $status('/masse-3000'), 'am Ende alles bewertet');
    $pdo->exec('DELETE FROM cms_posts WHERE id IN (' . implode(',', $ids) . ')');
    $site->runPhp($service . '$s->runManually();');
});

T::run('Abgebrochener Prozess', static function () use ($site, $service, $post, $link, $status, $state, $trigger, $pdo, $insert, $author): void {
    if (!function_exists('pcntl_alarm')) {
        return;
    }
    $rows = [];
    for ($i = 0; $i < 150; $i++) {
        $rows[] = "('F{$i}', 'fuell-{$i}', '<p>x</p>', 'draft', {$author}, '2026-01-01 00:00:00')";
    }
    $pdo->exec('INSERT INTO cms_posts (title, slug, content, status, author_id, created_at) VALUES ' . implode(',', $rows));
    $bad = $post('haenger', $link('/tot-haenger', 'haengt'));
    $after = $post('nach-haenger', $link('/tot-nach-haenger'));
    $drop = $trigger('t_hang', 'BEFORE INSERT ON cms_link_usages', "BEGIN IF NEW.link_text = 'haengt' THEN DO SLEEP(6); END IF; END");
    // Das Zeitsignal beendet den Prozess hart, wie ein Hoster oder ein Speicherlimit.
    $die = static fn () => $site->runPhp($service . 'pcntl_alarm(4); $s->continueRound(30.0); echo "fertig";');
    T::check(!str_contains($die(), 'fertig'), 'erster Lauf stirbt');
    $first = $state();
    T::same(['post', true, ''], [$first['type'], $first['open'], $first['marked']], 'Stand gesichert, Block offen');
    T::check($first['after_id'] > 0 && $first['after_id'] < $bad, 'erster Block muss nicht wiederholt werden', (string) $first['after_id']);
    T::check(!str_contains($die(), 'fertig'), 'zweiter Lauf stirbt an derselben Stelle');
    T::same('post:' . $bad, $state()['marked'], 'der Inhalt ist vermerkt');
    T::check(str_contains($site->runPhp($service . '$s->continueRound(30.0); echo "fertig";'), 'fertig'), 'dritter Lauf wird fertig');
    $drop();
    $last = $state();
    T::same([['type' => 'post', 'id' => $bad]], array_map(static fn (array $entry): array => ['type' => $entry['type'], 'id' => $entry['id']], $last['skipped']), 'nur der Schuldige fehlt');
    T::same(['broken', ''], [$status('/tot-nach-haenger'), $last['type']], 'der Rest ist geprüft');
    $pdo->exec("DELETE FROM cms_posts WHERE slug LIKE 'fuell-%' OR id IN ({$bad}, {$after})");
    $site->runPhp($service . '$s->runManually();');
});

T::run('Ausgeschaltet, überfällig, stehen geblieben', static function () use ($send, $view, $setState): void {
    $send('save_link_check_settings', []);
    $setState("['finished_at' => '2026-01-01 00:00:00']");
    $body = $view();
    T::check(str_contains($body, 'Die tägliche Link-Prüfung ist ausgeschaltet') && !str_contains($body, 'ist kein Durchgang mehr fertig geworden'), 'ausgeschaltet: nur diese Warnung');
    T::check(!str_contains($body, 'ist kein defekter Link.'), 'keine Entwarnung');
    $message = $send('save_link_check_settings', ['external' => '1']);
    T::check(str_contains($message, 'Fremde Adressen werden erst abgerufen, wenn auch'), 'zweiter Haken braucht den ersten');
    T::check(str_contains($send('run_link_check'), 'Fremde Adressen prüft der Cron erst, wenn auch die tägliche Prüfung eingeschaltet ist.'), 'auch nach „Jetzt prüfen“');
    T::check(!str_contains($send('save_link_check_settings', ['enabled' => '1']), 'erst abgerufen'), 'wieder eingeschaltet');
    $setState("['finished_at' => '2026-01-01 00:00:00']");
    $body = $view();
    T::check(str_contains($body, 'ist kein Durchgang mehr fertig geworden') && !str_contains($body, 'ist kein defekter Link.'), 'Cron läuft nicht');
    $setState("['type' => 'page', 'started_at' => '2026-01-02 00:00:00']");
    // Ein laufender Durchgang mit frischem Lebenszeichen ist kein Grund zur Warnung.
    $body = $view();
    T::check(!str_contains($body, 'alert-warning'), 'langer, aber lebender Durchgang');
    T::check(str_contains($body, 'Der laufende Durchgang ist noch nicht fertig.'), 'Entwarnung nennt den laufenden Durchgang');
});

T::run('Stehen gebliebener Durchgang', static function () use ($site, $view, $pdo): void {
    $pdo->exec("UPDATE cms_settings SET option_value = REPLACE(option_value, SUBSTRING(option_value, LOCATE('\"beat_at\":\"', option_value), 31), '\"beat_at\":\"2026-01-02 00:00:00\"') WHERE option_name LIKE '%seo_broken_links%state%'");
    $body = $view();
    T::check(str_contains($body, 'Der Durchgang kommt nicht weiter, letztes Lebenszeichen: 02.01.2026') && str_contains($body, 'Durchgang steht, begonnen'), 'als stehen geblieben zu erkennen');
    $site->runPhp("\\CMS\\Bootstrap::instance(); \\CMS\\Services\\Links\\LinkCheckService::getInstance()->runManually();");
    T::check(!str_contains($view(), 'alert-warning'), 'nach einem Durchgang ohne Warnung');
});

T::run('Verschwundenes Ziel im stündlichen Lauf', static function () use ($site, $service, $post, $page, $link, $status, $pdo): void {
    $gone = $page('bald-weg');
    $source = $post('verweist', $link('/bald-weg'));
    $site->runPhp($service . '$s->runManually();');
    T::same('ok', $status('/bald-weg'), 'Ausgangslage');
    $pdo->exec("DELETE FROM cms_pages WHERE id = {$gone}");
    $site->runPhp($service . '$s->runScheduled();');
    T::same('ok', $status('/bald-weg'), 'ohne Anlass kein neues Urteil');
    $site->runPhp($service . '$s->dueInternal(); $s->runScheduled();');
    T::same('broken', $status('/bald-weg'), 'nach dueInternal() beim nächsten Cron, obwohl kein Durchgang ansteht');
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$source}");
    $site->runPhp($service . '$s->runManually();');
});

T::run('Fremde Adressen hinter einem oft verlinkten Server', static function () use ($site, $pdo, $post, $link, $status, $trigger, $service, $state): void {
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('seo_link_check_external', '1', 1) ON DUPLICATE KEY UPDATE option_value = '1'");
    $many = implode(' ', array_map(static fn (int $n): string => '<a href="https://viel.example/' . $n . '">x</a>', range(1, 450)));
    $ids = [$post('viele', $many), $post('einer', $link('https://einzeln.example/'))];
    $site->runPhp($service . '$s->runManually();');
    $probe = "\\CMS\\Bootstrap::instance(); \$s = new \\CMS\\Services\\Links\\LinkCheckService(null, new \\CMS\\Services\\Links\\ExternalLinkProbe(static fn (): array => ['status' => 200])); ";
    $site->runPhp($probe . '$s->checkExternal(40, 2.0);');
    T::same('ok', $status('https://einzeln.example/'), 'der andere Server kommt im selben Lauf dran');

    // Scheitert der Durchgang selbst, laufen die fremden Adressen trotzdem.
    $pdo->exec("UPDATE cms_link_targets SET status = 'new', next_check_at = NULL WHERE url = 'https://einzeln.example/'");
    $pdo->exec("UPDATE cms_link_targets SET next_check_at = '2099-01-01' WHERE kind = 'external' AND url <> 'https://einzeln.example/'");
    $pdo->exec("INSERT INTO cms_link_targets (url_hash, kind, url, created_at) VALUES ('waise', 'internal', '/waise', '2026-01-01')");
    $drop = $trigger('t_orphan', 'BEFORE DELETE ON cms_link_targets', "BEGIN IF OLD.url = '/waise' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Testfehler Aufräumen'; END IF; END");
    $site->runPhp("\\CMS\\Services\\SettingsService::getInstance()->set('seo_broken_links', 'state', ['finished_at' => '2026-01-01 00:00:00']);");
    $site->runPhp($probe . '$s->runScheduled();');
    $drop();
    T::same('ok', $status('https://einzeln.example/'), 'fremde Adressen trotz abgebrochenem Durchgang');
    T::check(str_contains((string) ($state()['error']['message'] ?? ''), 'Testfehler'), 'der Fehler steht im Stand');
    $pdo->exec('DELETE FROM cms_posts WHERE id IN (' . implode(',', $ids) . ')');
    $pdo->exec("UPDATE cms_settings SET option_value = '0' WHERE option_name = 'seo_link_check_external'");
    $site->runPhp($service . '$s->runManually();');
});

T::run('Reiter, Vorschlag und Rücksprung', static function () use ($site, $admin, $url, $view, $submit, $post, $page, $link, $service, $pdo): void {
    $page('ziel');
    $source = $post('vorschlag', '<p><a href="/tot-1">x</a> <a href="/tot-2">x</a> <a href="/tot-3">x</a></p>');
    $site->runPhp($service . '$s->runManually();');
    $id = static fn (string $path): int => (int) $pdo->query("SELECT id FROM cms_link_targets WHERE url = '{$path}'")->fetchColumn();
    [$one, $two, $three] = [$id('/tot-1'), $id('/tot-2'), $id('/tot-3')];
    $pdo->exec("UPDATE cms_link_targets SET status = 'redirect', reason = NULL, final_url = '/ziel' WHERE id = {$one}");
    $pdo->exec("UPDATE cms_link_targets SET status = 'mismatch', reason = 'Falsche Kategorie', final_url = '/ziel' WHERE id = {$two}");
    $pdo->exec("UPDATE cms_link_targets SET final_url = '/ziel' WHERE id = {$three}");
    $list = $view('?status=mismatch');
    T::check(str_contains($list, 'Abweichend (1)') && str_contains($list, 'Falsche Kategorie') && str_contains($list, 'Vorschlag: /ziel'), 'Reiter „Abweichend“');
    T::check(str_contains($view('?status=redirect'), 'Trage besser gleich die heutige Adresse ein') && str_contains($view('?status=redirect'), 'Neu: /ziel'), 'Reiter „Umgezogen“ für eigene Adressen');
    foreach (['umgezogen' => $one, 'abweichend' => $two, 'defekt' => $three] as $label => $target) {
        T::check(str_contains($view('?link=' . $target), 'placeholder="/neue-seite oder https://…" value="/ziel"'), 'Vorschlag vorbelegt: ' . $label);
    }
    $pdo->exec("UPDATE cms_link_targets SET kind = 'invalid', url = 'www.partner.example' WHERE id = {$two}");
    T::check(str_contains($view('?status=mismatch'), 'Unvollständige Adresse') && !str_contains($view('?status=mismatch'), 'href="' . $site->base . 'www.partner'), 'unvollständige Adresse ohne Link ins Leere');

    $listQuery = 'status=broken&link=' . $three . '&new_url=%2Fziel&page=2';
    $failed = $submit('replace_link', ['target_id' => (string) $three, 'new_url' => 'javascript:alert(1)', 'list_query' => $listQuery])['location'];
    T::check(str_contains($failed, 'link=' . $three) && str_contains($failed, 'new_url='), 'abgelehnt: Ansicht bleibt offen', $failed);
    $done = $submit('replace_link', ['target_id' => (string) $three, 'new_url' => '/ziel', 'list_query' => $listQuery])['location'];
    T::check(str_contains($done, 'status=broken') && str_contains($done, 'page=2') && !str_contains($done, 'link=') && !str_contains($done, 'new_url'), 'ersetzt: zurück zur Liste', $done);
    T::check(str_contains((string) $pdo->query("SELECT content FROM cms_posts WHERE id = {$source}")->fetchColumn(), 'href="/ziel"'), 'der Link ist ersetzt');
});

T::run('Abfrage und Archivseite beim Ersetzen', static function () use ($site, $pdo, $post, $submit, $view, $service): void {
    $source = $post('abfrage', '<p><a href="/alt-anfrage?betreff=a&amp;thema=b#form">x</a> <a href="/blog?utm=x&amp;page=99">x</a></p>');
    $site->runPhp($service . "\$s->indexSource('post', {$source}, true);");
    $id = static fn (string $path): int => (int) $pdo->query("SELECT id FROM cms_link_targets WHERE url = '{$path}'")->fetchColumn();
    [$query, $archive] = [$id('/alt-anfrage'), $id('/blog?page=99')];
    T::check(str_contains($view("?link={$query}&new_url=/ziel"), 'value="redirect_link"') && !str_contains($view("?link={$archive}&new_url=/blog"), 'value="redirect_link"'), '„Weiterleitung anlegen“ nicht für eine einzelne Archivseite');
    $submit('redirect_link', ['target_id' => (string) $archive, 'new_url' => '/ziel']);
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_redirect_rules WHERE source_path = '/blog'")->fetchColumn(), 'das ganze Archiv wird nicht umgeleitet');
    $submit('replace_link', ['target_id' => (string) $query, 'new_url' => '/ziel']);
    $submit('replace_link', ['target_id' => (string) $archive, 'new_url' => '/blog']);
    T::same('<p><a href="/ziel?betreff=a&amp;thema=b#form">x</a> <a href="/blog?utm=x">x</a></p>', $pdo->query("SELECT content FROM cms_posts WHERE id = {$source}")->fetchColumn(), 'Abfrage und Anker bleiben, nur die Seitenzahl fällt weg');
});

$log = array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/Fatal|Uncaught|PHP (?:Warning|Deprecated|Notice)/', $line) === 1);
T::same([], array_values($log), 'keine PHP-Fehler im Protokoll');
$site->stop();
T::finish('link-checker-run');
