<?php
/**
 * Mehrfachauswahl in Admin-Listen (4.5.1): gemeinsamer Baustein `CMS\Http\BulkAction` und die Listen Plugins, Themes und Broken Link
 * Checker.
 *
 * Teil 1 ohne Datenbank: Prüfung der Auswahl, Teilergebnis, Rückfrage.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation über HTTP, ohne JavaScript. Ein Plugin mit einem
 * Übersetzungsfehler und eines mit `exit` brechen die Anfrage wirklich ab.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/admin-bulk/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
T::$verbose = in_array('-v', $argv ?? [], true);

spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Http\BulkAction;

$_SESSION = [];
$make = static fn (string $pattern = BulkAction::IDS): BulkAction => new BulkAction('probe', [
    'mark' => ['label' => 'Merken', 'done' => ['Einer gemerkt.', '%d gemerkt.'], 'max' => 5],
    'slow' => ['label' => 'Langsam', 'done' => ['Einer.', '%d.'], 'seconds' => 0.0],
    'delete' => ['label' => 'Löschen', 'done' => ['Einer gelöscht.', '%d gelöscht.'], 'question' => ['Einen löschen?', '%d löschen?'], 'danger' => true],
], $pattern);

T::run('Auswahl wird geprüft', static function () use ($make): void {
    $calls = 0;
    $send = static function (array $post, string $pattern = BulkAction::IDS) use ($make, &$calls): array {
        return $make($pattern)->handle($post, static function () use (&$calls): array {
            $calls++;

            return ['success' => true];
        });
    };
    foreach ([
        'ohne Aktion' => ['ids' => ['1']],
        'unbekannte Aktion' => ['bulk_action' => 'drop', 'ids' => ['1']],
        'Aktion als Liste' => ['bulk_action' => ['mark'], 'ids' => ['1']],
        'nichts ausgewählt' => ['bulk_action' => 'mark'],
        'Auswahl ist Text' => ['bulk_action' => 'mark', 'ids' => '1'],
        'verschachtelte Auswahl' => ['bulk_action' => 'mark', 'ids' => [['1']]],
        'über der Obergrenze' => ['bulk_action' => 'mark', 'ids' => ['1', '2', '3', '4', '5', '6']],
    ] as $label => $post) {
        T::same(false, $send($post)['success'], $label);
    }
    foreach (['0', '-1', '01', '1.5', '1e3', "1\n", '1 OR 1=1', '99999999999', ''] as $id) {
        T::same(false, $send(['bulk_action' => 'mark', 'ids' => ['1', $id]])['success'], 'keine Nummer: ' . json_encode($id));
    }
    foreach (['../x', 'a/b', '-a', 'ä', "a\n", str_repeat('a', 101), '.'] as $id) {
        T::same(false, $send(['bulk_action' => 'mark', 'ids' => [$id]], BulkAction::SLUGS)['success'], 'kein Ordnername: ' . json_encode($id));
    }
    T::same(0, $calls, 'bis hierher nichts ausgeführt');
    T::same('2 gemerkt.', $send(['bulk_action' => 'mark', 'ids' => ['1', '2', '1']])['message'], 'doppelte zählen einmal');
    T::same(2, $calls, 'je Eintrag ein Aufruf');
});

T::run('Ein Fehler hält die übrigen nicht auf', static function () use ($make): void {
    $seen = [];
    $level = ob_get_level();
    $result = $make()->handle(['bulk_action' => 'mark', 'ids' => ['1', '2', '3', '4']], static function (string $id) use (&$seen): array {
        $seen[] = $id;
        echo 'Ausgabe';
        ob_start();

        return match ($id) {
            '1' => throw new RuntimeException('geheimer Pfad'),
            '2' => ['success' => false, 'error' => 'Gesperrt.'],
            default => ['success' => true, 'message' => 'ok'],
        };
    }, ['name' => static fn (string $id): string => 'Eintrag ' . $id, 'order' => static fn (array $ids): array => ['4', '99', '3']]);
    T::same(['4', '3', '1', '2'], $seen, 'Reihenfolge: ergänzt Fehlendes, lässt Fremdes weg');
    T::same([true, 'warning', '2 gemerkt. 2 Einträge wurden nicht bearbeitet.'], [$result['success'], $result['type'] ?? '', $result['message']], 'Teilergebnis');
    T::same(['Eintrag 1: Unerwarteter Fehler. Die Ursache steht im Protokoll.', 'Eintrag 2: Gesperrt.'], $result['details'], 'Name und Grund');
    T::same($level, ob_get_level(), 'Ausgaben verworfen, Puffer wie vorher');

    $result = $make()->handle(['bulk_action' => 'mark', 'ids' => ['1']], static fn (): array => ['success' => false, 'error' => 'Nein.']);
    T::same([false, 'Der Eintrag wurde nicht bearbeitet.', ['1: Nein.']], [$result['success'], $result['error'], $result['details']], 'alles gescheitert');

    $result = $make()->handle(['bulk_action' => 'slow', 'ids' => ['1', '2', '3']], static fn (): array => ['success' => true]);
    T::check($result['success'] && str_contains($result['details'][0] ?? '', 'bitte noch einmal auswählen: 2, 3'), 'Zeit abgelaufen: einer läuft immer, der Rest wird genannt', json_encode($result, JSON_UNESCAPED_UNICODE));
});

T::run('Rückfrage vor dem Löschen', static function () use ($make): void {
    $calls = 0;
    $run = static function () use (&$calls): array {
        $calls++;

        return ['success' => true];
    };
    $post = ['action' => 'bulk', 'bulk_action' => 'delete', 'ids' => ['1', '2']];
    foreach ([$post, $post + ['bulk_confirmed' => '0'], $post + ['bulk_confirmed' => ['1']]] as $sent) {
        $asked = $make()->handle($sent, $run, ['name' => static fn (string $id): string => 'Name ' . $id]);
        $confirm = $asked['runtime_context']['template_vars']['bulkConfirm'] ?? [];
        T::same([true, '2 löschen?', ['Name 1', 'Name 2']], [$asked['render_inline'] ?? false, $confirm['title'] ?? '', array_map(static fn (array $row): string => $row['cells'][0], $confirm['rows'] ?? [])], 'fragt nach und nennt Anzahl und Namen');
    }
    T::same(0, $calls, 'noch nichts gelöscht');
    T::same('2 gelöscht.', $make()->handle($post + ['bulk_confirmed' => '1'], $run)['message'], 'bestätigt');
});

T::run('Kästchen', static function () use ($make): void {
    $open = $make()->checkbox('7', 'A "B" <c>');
    T::check(str_contains($open, 'form="probe"') && str_contains($open, 'aria-label="A &quot;B&quot; &lt;c&gt; auswählen"') && !str_contains($open, 'disabled'), 'gehört über form zur Leiste, Name maskiert', $open);
    T::check(preg_match('/aria-label="X ist nicht auswählbar: Aktiv\." title="Aktiv\." disabled/', $make()->checkbox('7', 'X', 'Aktiv.')) === 1, 'gesperrt mit Grund');
    T::check(str_contains($make()->headCheckbox(), ' hidden'), 'Kopf-Kästchen erst mit JavaScript');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish('admin-bulk');
}

$site = LiveSite::start('adminbulk');
$pdo = $site->pdo();
// Verknüpfungen auf das Repository durch eigene Verzeichnisse ersetzen: Der Test löscht darin.
$repo = dirname(__DIR__, 2) . '/CMS';
foreach (['plugins', 'themes'] as $dir) {
    unlink($site->dir . '/' . $dir);
    mkdir($site->dir . '/' . $dir);
}
exec('cp -R ' . escapeshellarg($repo . '/themes/cms-default') . ' ' . escapeshellarg($site->dir . '/themes/cms-default'));
mkdir($site->dir . '/plugins/cms-importer');
file_put_contents($site->dir . '/plugins/cms-importer/cms-importer.php', "<?php\n/* Plugin Name: Importer\n * Version: 1.0 */\n");

$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
T::check($admin !== '', 'Administration angemeldet');
$get = static fn (string $path, ?string $jar = null): string => $site->request($path, $jar ?? $admin)['body'];
/** Sammelaktion absenden wie ein Browser ohne JavaScript: 307 wiederholt dieselbe Anfrage. */
$redirects = 0;
$post = static function (string $path, array $fields, ?string $token = null) use ($site, $admin, $get, &$redirects): array {
    $action = ['/admin/seo-broken-links' => 'bulk_links'][$path] ?? 'bulk';
    $fields += ['csrf_token' => $token ?? LiveSite::csrfToken($get($path), 'page-body'), 'action' => $action];
    $redirects = -1;
    do {
        $response = $site->request($path, $admin, $fields);
        $redirects++;
    } while ($response['status'] === 307 && $redirects < 25);

    return $response;
};
/** Meldung nach der Weiterleitung als Text. */
$follow = static fn (array $response): string => preg_match('/<div class="alert cms-admin-alert(.*?)<button type="button" class="btn-close"/s', $get((string) preg_replace('#^https?://[^/]+#', '', $response['location'])), $m) === 1
    ? trim(html_entity_decode((string) preg_replace(['/<[^>]+>/', '/\s+/'], ' ', $m[1]), ENT_QUOTES)) : 'keine Meldung (' . $response['status'] . ' ' . $response['location'] . ')';
$confirmFields = static function (string $html): array {
    $form = preg_match('/<form[^>]+data-bulk-confirm>(.*?)<\/form>/s', $html, $m) === 1 ? $m[1] : '';
    preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $form, $inputs, PREG_SET_ORDER);
    parse_str(implode('&', array_map(static fn (array $input): string => rawurlencode(html_entity_decode($input[1], ENT_QUOTES)) . '=' . rawurlencode(html_entity_decode($input[2], ENT_QUOTES)), $inputs)), $fields);

    return $fields;
};

// ── Plugins ─────────────────────────────────────────────────────────────────

$plugin = static function (string $slug, string $body = '', string $requires = '') use ($site): void {
    @mkdir($site->dir . '/plugins/' . $slug);
    file_put_contents($site->dir . '/plugins/' . $slug . '/' . $slug . '.php', "<?php\n/* Plugin Name: Plugin {$slug}\n * Version: 1.0" . ($requires !== '' ? "\n * Requires Plugins: {$requires}" : '') . " */\n" . $body);
};
$active = static function () use ($pdo): array {
    $list = json_decode((string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'active_plugins'")->fetchColumn(), true) ?: [];
    sort($list);

    return $list;
};
$paused = static function () use ($pdo): array {
    $list = array_keys(json_decode((string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'plugins_paused'")->fetchColumn(), true) ?: []);
    sort($list);

    return $list;
};
$plugin('basis');
$plugin('aufsatz', '', 'basis');
$plugin('doppelt', "function cms_asset_url() {}");
$plugin('ende', "echo 'Ausgabe'; exit;");
$plugin('wirft', "throw new RuntimeException('kaputt');");
$plugin('zuletzt');

T::run('Plugins: Liste', static function () use ($get): void {
    $html = $get('/admin/plugins');
    T::same(1, substr_count($html, 'id="pluginsBulk"'), 'eine Leiste');
    T::same(7, preg_match_all('/<input class="form-check-input[^>]+name="ids\[\]" value="[a-z-]+" form="pluginsBulk"/', $html), 'je Plugin ein Kästchen');
    T::check(str_contains($html, 'aria-label="Plugin basis auswählen"') && str_contains($html, 'js/admin-bulk'), 'Name im aria-label, Skript geladen');
    preg_match('/<form[^>]+id="pluginsBulk".*?<\/form>/s', $html, $form);
    T::same(1, substr_count($form[0] ?? '', '<form'), 'kein Formular im Formular');
});

T::run('Plugins: Abhängigkeiten und echte Abstürze beim Aktivieren', static function () use ($post, $follow, $active, $get, &$redirects): void {
    $response = $post('/admin/plugins', ['bulk_action' => 'activate', 'ids' => ['doppelt', 'aufsatz', 'ende', 'basis', 'wirft', 'zuletzt'], 'list_query' => '']);
    T::same(303, $response['status'], 'endet mit der normalen Weiterleitung');
    T::same(2, $redirects, 'zwei Abbrüche, zweimal wiederholt');
    $message = $follow($response);
    T::same(['aufsatz', 'basis', 'zuletzt'], $active(), 'Basis vor dem abhängigen, die übrigen trotz Abstürzen');
    T::check(str_contains($message, '3 Plugins aktiviert. 3 Einträge wurden nicht bearbeitet.'), 'Anzahl', $message);
    T::check(preg_match('/Plugin doppelt: Abgestürzt: Cannot redeclare/i', $message) === 1 && str_contains($message, 'Plugin ende: Der Code hat die Anfrage vorzeitig beendet') && str_contains($message, 'Plugin wirft: Das Plugin bricht beim Laden ab'), 'Name und Grund', $message);
    T::check(!str_contains($get('/admin/plugins'), 'cms-admin-alert'), 'Meldung erscheint einmal');
});

T::run('Plugins: pausieren, fortsetzen, deaktivieren', static function () use ($post, $follow, $active, $paused): void {
    T::check(str_contains($follow($post('/admin/plugins', ['bulk_action' => 'pause', 'ids' => ['basis']])), 'Wird benötigt von: aufsatz'), 'Basis allein nicht');
    $follow($post('/admin/plugins', ['bulk_action' => 'pause', 'ids' => ['basis', 'aufsatz']]));
    T::same(['aufsatz', 'basis'], $paused(), 'beide, der Aufsatz zuerst');
    $message = $follow($post('/admin/plugins', ['bulk_action' => 'resume', 'ids' => ['aufsatz', 'basis', 'zuletzt']]));
    T::check($paused() === [] && str_contains($message, 'Plugin zuletzt: Plugin ist nicht pausiert.'), 'Basis zuerst fortgesetzt', $message);
    $message = $follow($post('/admin/plugins', ['bulk_action' => 'deactivate', 'ids' => ['basis', 'aufsatz', 'wirft']]));
    T::same(['zuletzt'], $active(), 'Aufsatz vor der Basis');
    T::check(str_contains($message, '2 Plugins deaktiviert.') && str_contains($message, 'Plugin wirft: Plugin ist nicht aktiviert.'), 'Teilergebnis', $message);
});

T::run('Plugins: löschen', static function () use ($post, $follow, $confirmFields, $site, $plugin, $get): void {
    $plugin('stuerzt', "function stuerzt_uninstall() { exit; }");
    $ids = ['aufsatz', 'stuerzt', 'basis', 'zuletzt', 'cms-importer'];
    $asked = $post('/admin/plugins', ['bulk_action' => 'delete', 'ids' => $ids]);
    T::check($asked['status'] === 200 && str_contains($asked['body'], '3 Plugins löschen?') && str_contains($asked['body'], 'Plugin aufsatz') && is_dir($site->dir . '/plugins/aufsatz'), 'Zwischenseite mit Anzahl und Namen, nichts gelöscht');
    $fields = $confirmFields($asked['body']);
    T::same(['aufsatz', 'stuerzt', 'basis'], $fields['ids'] ?? [], 'nur Löschbares geht mit');
    T::check(str_contains($asked['body'], 'noch aktiv, bitte zuerst deaktivieren.') && str_contains($asked['body'], 'mitgeliefert und nicht löschbar.'), 'Ausgelassene mit Grund');
    // Die Zwischenseite ist keine Schranke: Untergeschobene Einträge lehnt das Löschen selbst ab.
    $response = $post('/admin/plugins', ['ids' => $ids] + $fields);
    $message = $follow($response);
    clearstatcache();
    T::same([false, false, true, true, true], array_map(static fn (string $slug): bool => is_dir($site->dir . '/plugins/' . $slug), ['aufsatz', 'basis', 'zuletzt', 'cms-importer', 'stuerzt']), 'aktives und mitgeliefertes bleiben, Absturz hält nicht auf');
    T::check(str_contains($message, 'Plugin zuletzt: Plugin muss zuerst deaktiviert werden.') && str_contains($message, 'Importer: Das mitgelieferte Kern-Plugin') && str_contains($message, 'Plugin stuerzt: Der Code hat'), 'Gründe', $message);
    T::check(!str_contains($get('/admin/plugins'), 'Plugin basis'), 'Liste ohne gelöschte');
});

T::run('Plugins: Schutz', static function () use ($post, $site, $admin, $active, $get): void {
    $before = $active();
    $token = LiveSite::csrfToken($get('/admin/plugins'), 'page-body');
    T::same(303, $site->request('/admin/plugins', $admin, ['csrf_token' => 'falsch', 'action' => 'bulk', 'bulk_action' => 'deactivate', 'ids' => ['zuletzt']])['status'], 'falsches Token');
    T::same($before, $active(), 'ohne Token nichts');
    $post('/admin/plugins', ['bulk_action' => 'deactivate', 'ids' => ['zuletzt']], $token);
    T::same([], $active(), 'mit Token');
    $post('/admin/plugins', ['bulk_action' => 'activate', 'ids' => ['zuletzt']], $token);
    T::same([], $active(), 'Token gilt nur einmal');
    $site->createUser('redaktion', 'Redaktion-2026!x', 'editor');
    $editor = (string) $site->login('redaktion', 'Redaktion-2026!x');
    $site->request('/admin/plugins', $editor, ['csrf_token' => LiveSite::csrfToken($get('/admin/plugins'), 'page-body'), 'action' => 'bulk', 'bulk_action' => 'activate', 'ids' => ['zuletzt']]);
    T::same([], $active(), 'ohne Recht nichts');
});

// ── Themes ──────────────────────────────────────────────────────────────────

foreach (['alt' => 'Altes Theme', 'zwei' => 'Zweites Theme'] as $folder => $name) {
    mkdir($site->dir . '/themes/' . $folder);
    file_put_contents($site->dir . '/themes/' . $folder . '/style.css', "/*\nTheme Name: {$name}\nVersion: 1.0\n*/\n");
}

T::run('Themes', static function () use ($get, $post, $follow, $confirmFields, $site): void {
    $html = $get('/admin/themes');
    T::check(str_contains($html, 'value="alt" form="themesBulk"') && !str_contains($html, 'value="cms-default" form="themesBulk"'), 'aktives Theme ohne Kästchen');
    T::same(1, preg_match_all('/<option value="[a-z]+" data-max/', $html), 'nur Löschen, kein gesammeltes Aktivieren');
    $asked = $post('/admin/themes', ['bulk_action' => 'delete', 'ids' => ['alt', 'cms-default', 'zwei']]);
    T::check(str_contains($asked['body'], '3 Themes löschen?') && str_contains($asked['body'], 'Altes Theme') && is_dir($site->dir . '/themes/alt'), 'Rückfrage');
    $message = $follow($post('/admin/themes', $confirmFields($asked['body'])));
    clearstatcache();
    T::same([false, false, true], array_map(static fn (string $theme): bool => is_dir($site->dir . '/themes/' . $theme), ['alt', 'zwei', 'cms-default']), 'aktives bleibt auch bei untergeschobener Auswahl');
    T::check(str_contains($message, '2 Themes gelöscht.') && str_contains($message, 'Das aktive Theme kann nicht gelöscht werden.'), 'Meldung', $message);
    T::check(!str_contains($get('/admin/themes'), 'themesBulk'), 'nur noch das aktive: keine Leiste');
});

// ── Broken Link Checker ─────────────────────────────────────────────────────

$pdo->exec('DELETE FROM cms_landing_sections');
$pdo->exec('DELETE FROM cms_posts');
$pdo->exec('DELETE FROM cms_pages');
$author = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'admin'")->fetchColumn();
$insert = static function (string $table, string $slug, string $content) use ($pdo, $author): int {
    $pdo->prepare("INSERT INTO cms_{$table} (title, slug, content, status, author_id, published_at) VALUES (?, ?, ?, 'published', ?, '2026-01-02 10:00:00')")->execute(['Titel ' . $slug, $slug, $content, $author]);

    return (int) $pdo->lastInsertId();
};
$insert('pages', 'kontaktformular', '<p>x</p>');
$insert('pages', 'datenschutzhinweis', '<p>x</p>');
$first = $insert('posts', 'eins', '<p><a href="/kontaktformula">a</a> <a href="/kontaktformula">b</a> <a href="/datenschutzhinwei">c</a> <a href="/voellig-fremd">d</a></p>');
$second = $insert('posts', 'zwei', '<p><a href="/kontaktformula">a</a></p>');
$links = '/admin/seo-broken-links';
$service = '\\CMS\\Bootstrap::instance(); $s = \\CMS\\Services\\Links\\LinkCheckService::getInstance(); ';
$output = $site->runPhp($service . 'echo (int) $s->continueRound(20.0);');
T::check(str_contains($output, '1'), 'Durchgang fertig', $output);
$target = static function (string $url) use ($pdo): array {
    $statement = $pdo->prepare('SELECT * FROM cms_link_targets WHERE url = ?');
    $statement->execute([$url]);

    return $statement->fetch() ?: [];
};
$id = static fn (string $url): string => (string) ($target($url)['id'] ?? '0');

T::run('Links: Vorschläge übernehmen', static function () use ($get, $post, $follow, $confirmFields, $links, $id, $target, $pdo, $first, $second): void {
    T::same(['/kontaktformular', '/datenschutzhinweis', ''], array_map(static fn (string $url): string => $target($url) === [] ? 'fehlt' : (string) $target($url)['final_url'], ['/kontaktformula', '/datenschutzhinwei', '/voellig-fremd']), 'Ausgangslage: zwei Vorschläge');
    $html = $get($links . '?status=broken');
    T::check(str_contains($html, '<option value="replace" data-max="20">') && str_contains($html, 'aria-label="/kontaktformula auswählen"') && str_contains($html, 'name="list_query" value="status=broken"'), 'Leiste mit Vorschlag und Filter');
    $ids = [$id('/datenschutzhinwei'), $id('/kontaktformula'), $id('/voellig-fremd')];
    $asked = $post($links, ['bulk_action' => 'replace', 'ids' => $ids, 'list_query' => 'status=broken&page=2&link=' . $ids[0]]);
    $text = (string) preg_replace(['/<[^>]+>/', '/\s+/'], ' ', $asked['body']);
    T::check(str_contains($text, 'Vorschläge für 2 Ziele übernehmen?') && str_contains($text, '/kontaktformula /kontaktformular 3') && str_contains($text, '/datenschutzhinwei /datenschutzhinweis 1'), 'je Ziel alte und neue Adresse und Fundstellen');
    T::check(str_contains($text, 'Wird ausgelassen: kein eindeutiger Vorschlag.'), 'ohne Vorschlag ausgelassen');
    T::check(str_contains($asked['body'], 'href="/admin/seo-broken-links?status=broken&amp;page=2"'), 'Abbrechen führt zurück zur gefilterten Liste');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_posts WHERE content LIKE '%kontaktformular%'")->fetchColumn(), 'noch nichts ersetzt');
    $fields = $confirmFields($asked['body']);
    T::same(array_slice($ids, 0, 2), $fields['ids'] ?? [], 'nur Ziele mit Vorschlag');
    $pdo->exec("UPDATE cms_link_targets SET final_url = '/anders' WHERE url = '/datenschutzhinwei'");
    $response = $post($links, $fields);
    T::check(str_contains($response['location'], 'status=broken') && str_contains($response['location'], 'page=2') && !str_contains($response['location'], 'link='), 'Filter und Seite bleiben', $response['location']);
    $message = $follow($response);
    T::check(str_contains($message, 'Bei einem Ziel den Vorschlag übernommen.') && str_contains($message, '/datenschutzhinwei: Der Vorschlag hat sich inzwischen geändert.') && str_contains($message, '3 Links in 2 Inhalten ersetzt'), 'Meldung', $message);
    $content = static fn (int $post): string => (string) $pdo->query("SELECT content FROM cms_posts WHERE id = {$post}")->fetchColumn();
    T::check(substr_count($content($first), 'href="/kontaktformular"') === 2 && str_contains($content($first), 'href="/datenschutzhinwei"') && str_contains($content($second), 'href="/kontaktformular"'), 'genau die gezeigten ersetzt');
    T::check((int) $pdo->query("SELECT COUNT(*) FROM cms_post_revisions WHERE post_id IN ({$first}, {$second})")->fetchColumn() >= 2, 'mit Revisionen');
});

T::run('Links: ignorieren, wieder melden, prüfen', static function () use ($get, $post, $follow, $links, $id, $target, $pdo): void {
    $ids = [$id('/datenschutzhinwei'), $id('/voellig-fremd')];
    $message = $follow($post($links, ['bulk_action' => 'ignore', 'ids' => [...$ids, '4000000']]));
    T::check(str_contains($message, '2 Ziele werden nicht mehr gemeldet. Ein Eintrag wurde nicht bearbeitet.') && str_contains($message, 'Ziel 4000000: Diesen Link gibt es nicht mehr.'), 'ignoriert', $message);
    $html = $get($links . '?status=ignored');
    T::check(str_contains($html, '<option value="unignore"') && !str_contains($html, '<option value="ignore"'), 'unter „Ignoriert“ nur „Wieder melden“');
    $follow($post($links, ['bulk_action' => 'unignore', 'ids' => $ids]));
    T::same([null, null], array_map(static fn (string $url): mixed => $target($url)['ignored_at'], ['/datenschutzhinwei', '/voellig-fremd']), 'wieder gemeldet');
    $pdo->exec("UPDATE cms_link_targets SET checked_at = NULL");
    $message = $follow($post($links, ['bulk_action' => 'recheck', 'ids' => $ids]));
    T::check(str_contains($message, '2 Ziele geprüft. Ergebnis: 2 defekt.') && $target('/voellig-fremd')['checked_at'] !== null, 'geprüft', $message);
    $pdo->exec("INSERT INTO cms_link_targets (url_hash, kind, url, host, created_at) VALUES (REPEAT('a', 40), 'external', 'https://fremd.example/x', 'fremd.example', NOW())");
    $message = $follow($post($links, ['bulk_action' => 'recheck', 'ids' => [$id('https://fremd.example/x')]]));
    T::check(str_contains($message, 'https://fremd.example/x: Die Prüfung fremder Adressen ist ausgeschaltet.'), 'fremde Adressen nur nach Freigabe', $message);
});

require __DIR__ . '/content-lists.php';

$log = array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/Fatal|Uncaught|PHP (?:Warning|Deprecated|Notice)/', $line) === 1 && !str_contains($line, '/plugins/doppelt/'));
T::same([], array_values($log), 'keine PHP-Fehler außer dem absichtlichen');
$site->stop();
T::finish('admin-bulk');
