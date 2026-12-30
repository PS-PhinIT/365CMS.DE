<?php
/**
 * Quelle einer Änderung, gemeinsame Speichersperre und Datenschutz der Arbeitsfassungen (4.5.0).
 *
 * Teil 1 (immer): Verschachtelung und Rückfall von ChangeSource, Beschriftung.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation: Quelle beim Speichern im Browser, beim Import,
 * beim Übersetzungsdienst und im Cron, Anzeige bei den Versionen, Sperren, Deadlock in einer Transaktion, Auskunft und Löschung.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/change-source/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Content\ChangeSource;

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Quelle setzen', static function (): void {
    $_POST['source'] = $_GET['source'] = $_REQUEST['source'] = $_SERVER['HTTP_X_SOURCE'] = 'human';
    T::same('system', ChangeSource::current(), 'Konsole ohne Angabe: System, die Anfrage zählt nicht');
    $seen = ChangeSource::during('import', static function (): array {
        $inner = ChangeSource::during('ai', ChangeSource::current(...));

        return [$inner, ChangeSource::current()];
    });
    T::same(['ai', 'import'], $seen, 'der innerste Vorgang gilt, danach wieder der äußere');
    try {
        ChangeSource::during('api', static fn () => throw new \RuntimeException('Abbruch'));
    } catch (\RuntimeException) {
    }
    T::same('system', ChangeSource::current(), 'nach einem Fehler zurückgesetzt');
    try {
        ChangeSource::during('chef', static fn (): string => 'lief');
        T::check(false, 'unbekannte Quelle abgelehnt');
    } catch (\InvalidArgumentException) {
        T::check(true, 'unbekannte Quelle abgelehnt');
    }
    T::same(['', '', '', ''], [ChangeSource::note('human'), ChangeSource::note(null), ChangeSource::note('fremd'), ChangeSource::note(['x'])], 'kein Zusatz bei Mensch, alten Versionen und unbekannten Werten');
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('change-source');
}

$site = LiveSite::start('changesource');
$pdo = $site->pdo();
if (is_link($site->dir . '/plugins')) {
    unlink($site->dir . '/plugins');
}
mkdir($site->dir . '/plugins/test-uebersetzer', 0777, true);
file_put_contents($site->dir . '/plugins/test-uebersetzer/test-uebersetzer.php', <<<'PHP'
<?php
/**
 * Plugin Name: Test-Übersetzer
 * Version: 1.0.0
 */
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }
\CMS\Hooks::addFilter('cms_translation_providers', static function (array $providers): array {
    $providers[] = new class implements \CMS\Services\Content\Translation\Provider\TranslationProviderInterface {
        public function slug(): string { return 'test'; }
        public function label(): string { return 'Testdienst'; }
        public function translate(array $texts, string $source, string $target, string $apiKey): array { return array_map(strtoupper(...), $texts); }
    };
    return $providers;
});
\CMS\Hooks::addAction('cms_after_translation_save', static function (): void {
    file_put_contents(__DIR__ . '/saved.log', \CMS\Services\Content\ChangeSource::current() . "\n", FILE_APPEND);
});
PHP);
$site->request('/');
$pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('active_plugins', '[\"test-uebersetzer\"]', 1)");
$chef = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);

$json = static fn (string $text): string => (string) json_encode(['time' => 1, 'version' => '2.30', 'blocks' => [['id' => 'b1', 'type' => 'paragraph', 'data' => ['text' => $text]]]]);
$one = static function (string $sql, array $values = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($values);

    return $statement->fetchColumn();
};
$column = static function (string $sql) use ($pdo): array {
    return $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
};
$php = static fn (string $code): mixed => json_decode($output = $site->runPhp('require_once ABSPATH . "includes/functions/translation.php";' . $code), true) ?? $output;
$pdo->prepare("INSERT INTO cms_posts (id, title, slug, content, excerpt, status, author_id) VALUES (50, 'Beitrag', 'beitrag', ?, '', 'draft', 1)")->execute([$json('Beitragstext')]);
$pdo->prepare("INSERT INTO cms_pages (id, title, slug, content, status, author_id) VALUES (60, 'Seite', 'seite', ?, 'draft', 1)")->execute([$json('Seitentext')]);

$fields = static function (string $kind, int $id) use ($site, $chef): array {
    $form = (string) (explode('id="' . ($kind === 'posts' ? 'postForm' : 'pageForm') . '"', $site->request("/admin/{$kind}?action=edit&id={$id}", $chef)['body'], 2)[1] ?? '');
    $fields = [];
    foreach (['csrf_token', 'editor_locale', 'edit_base_version', 'edit_session', 'seo_form_complete'] as $name) {
        preg_match('/name="' . $name . '" value="([^"]*)"/', $form, $match);
        $fields[$name] = html_entity_decode($match[1] ?? '', ENT_QUOTES);
    }

    return $fields + ['_action' => 'save', 'id' => (string) $id];
};
$translations = static function (array $post) use ($site, $chef): void {
    $token = LiveSite::csrfToken($site->request('/admin/translations', $chef)['body'], 'action="/admin/translations"');
    $site->request('/admin/translations', $chef, ['csrf_token' => $token] + $post);
};

T::run('Speichern im Browser: Mensch, ein mitgeschicktes Feld wirkt nicht', static function () use ($site, $chef, $fields, $json, $column): void {
    $forged = ['source' => 'ai', 'change_source' => 'import'];
    $site->request('/admin/posts', $chef, $forged + ['title' => 'Beitrag neu', 'slug' => 'beitrag', 'content' => $json('Neuer Text'), 'status' => 'draft'] + $fields('posts', 50));
    T::same(['human'], array_values(array_unique($column('SELECT source FROM cms_post_revisions WHERE post_id = 50'))), 'Beitrag');
    $site->request('/admin/pages', $chef, $forged + ['title' => 'Seite neu', 'slug' => 'seite', 'content' => $json('Neue Seite'), 'status' => 'draft'] + $fields('pages', 60));
    T::same(['human'], array_values(array_unique($column('SELECT source FROM cms_page_revisions WHERE page_id = 60'))), 'Seite');
});

T::run('Sprachfassungen: Übersetzungsdienst und Handarbeit', static function () use ($translations, $column, $json, $site, $chef): void {
    $translations(['action' => 'save_locales', 'locales' => ['fr']]);
    $translations(['action' => 'save_service', 'provider' => 'test', 'keys' => ['test' => 'schluessel-123'], 'limit' => '100000', 'allow_external' => '1']);
    $translations(['action' => 'translate', 'type' => 'post', 'id' => 50, 'locale' => 'fr']);
    $translations(['action' => 'save', 'type' => 'post', 'id' => 50, 'locale' => 'fr', 'title' => 'De main', 'content' => $json('Fait main'), 'status' => 'draft', 'source' => 'import']);
    $xml = $site->request('/admin/translations?action=xliff&type=post&id=50&locale=fr', $chef)['body'];
    $file = $site->dir . '/private/rueck.xlf';
    file_put_contents($file, preg_replace('~<target[^>]*>.*?</target>~s', '<target>Texte importé</target>', $xml, -1, $count));
    $translations(['action' => 'import_xliff', 'xliff_file' => new CURLFile($file, 'application/octet-stream', 'rueck.xlf')]);
    T::check($count > 0, 'Austauschdatei mit Zieltexten');
    T::same(['ai', 'human', 'import'], file($site->dir . '/plugins/test-uebersetzer/saved.log', FILE_IGNORE_NEW_LINES), 'Übersetzungsdienst, Handarbeit, Import');
    // Eine Version enthält den Stand vor dem Speichern; die erste Fassung hat noch keine.
    T::same(['human', 'import'], $column("SELECT source FROM cms_content_translation_revisions WHERE entity_id = 50 AND locale = 'fr' ORDER BY id"), 'Quelle an den Versionen');
    $page = html_entity_decode($site->request('/admin/translations?action=edit&type=post&id=50&locale=fr', $chef)['body']);
    T::same([1, false], [substr_count($page, 'Ersetzt durch Import'), str_contains($page, 'Ersetzt durch Mensch')], 'Versionsliste nennt den Import, Mensch bleibt ungenannt');
});

T::run('Import, API und Cron', static function () use ($php, $column, $pdo, $one): void {
    $result = $php('$source = CMS\Services\Content\ChangeSource::current(...); $seen = [];
        CMS\Hooks::addAction("probe", static function () use (&$seen, $source) { $seen[] = $source(); });
        $save = static function (string $type, string $title): void {
            CMS\Database::instance()->execute("UPDATE cms_posts SET title = ? WHERE id = 50", [$title]);
            CMS\Services\PostRevisionService::getInstance()->record(50, $type, 1);
        };
        foreach (["import", "api", "ai"] as $kind) { CMS\Services\Content\ChangeSource::during($kind, static fn () => $save("manual", "Titel " . $kind)); }
        $save("manual", "Titel Konsole");
        CMS\Services\Content\ChangeSource::during("import", static fn () => $save("baseline", "Titel vorher"));
        $list = array_map(static fn (array $row): string => $row["source_label"], CMS\Services\PostRevisionService::getInstance()->listRevisions(50, 6));
        echo json_encode($list);');
    T::same(['Ersetzt durch Import', 'Quelle: System', 'Quelle: KI', 'Quelle: API', 'Quelle: Import', ''], $result, 'Versionsliste der Beiträge; der Ausgangsstand nennt, was ihn ersetzt hat');
    T::same(['import', 'system', 'ai', 'api', 'import', 'human'], array_slice($column('SELECT source FROM cms_post_revisions WHERE post_id = 50 ORDER BY id DESC'), 0, 6), 'gespeicherte Quellen');

    // Der Cron-Dienst läuft immer als System, auch aus der Verwaltung heraus („Jetzt ausführen“).
    $result = $php('$seen = [];
        CMS\Hooks::addAction("cms_cron_hourly", static function () use (&$seen): void { $seen[] = CMS\Services\Content\ChangeSource::current(); });
        CMS\Services\Content\ChangeSource::during("human", static fn () => CMS\Services\CronRunnerService::getInstance()->run(["task" => "hourly", "force" => true]));
        $seen[] = CMS\Services\Content\ChangeSource::current(); echo json_encode($seen);');
    T::same(['system', 'system'], $result, 'Cron läuft als System');
});

T::run('Anzeige im Beitrag und in der Seite', static function () use ($site, $chef, $pdo): void {
    $post = html_entity_decode($site->request('/admin/posts?action=edit&id=50', $chef)['body']);
    T::check(str_contains($post, 'Quelle: Import') && str_contains($post, 'Ersetzt durch Import') && !str_contains($post, 'Quelle: Mensch'), 'Beitragseditor');
    $pdo->exec("UPDATE cms_page_revisions SET source = 'import' WHERE page_id = 60");
    $page = html_entity_decode($site->request('/admin/pages?action=edit&id=60', $chef)['body']);
    T::check(str_contains($page, 'Ersetzt durch Import'), 'Seiteneditor');
});

T::run('Einträge eigener Inhaltstypen', static function () use ($php, $column): void {
    $result = $php('$service = new CMS\Services\Content\Types\ContentEntryRevisions();
        $entry = ["id" => 70, "title" => "Eintrag", "status" => "draft"];
        $done = CMS\Services\Content\ChangeSource::during("import", static fn () => $service->record($entry, "manual", 1));
        echo json_encode([$done, array_column($service->list(70), "source_label")]);');
    T::same([true, ['Quelle: Import']], $result, 'Quelle gespeichert und gelistet');
    T::same(['import'], $column('SELECT source FROM cms_content_entry_revisions WHERE entry_id = 70'), 'Spalte');
});

T::run('Sperren', static function () use ($php, $site, $pdo): void {
    $key = 'post12';
    $dbName = $site->dbName;
    $expected = substr('365cms_edit_' . hash('sha256', $dbName . 'cms_' . $key), 0, 60);
    $result = $php('use CMS\Services\Content\ContentLock; $db = CMS\Database::instance();
        $free = static fn (string $key): bool => (int) $db->get_var("SELECT IS_FREE_LOCK(?)", [ContentLock::name($key)]) === 1;
        $inside = ContentLock::runMany(["page7", "post12", "page7"], static fn (): array => [$free("page7"), $free("post12")]);
        $after = [$free("page7"), $free("post12")];
        try { ContentLock::run("post12", static fn () => throw new RuntimeException("x")); } catch (RuntimeException) {}
        echo json_encode([ContentLock::name("post12"), $inside, $after, $free("post12")]);');
    T::same([$expected, [false, false], [true, true], true], $result, 'Name wie in 4.4, beide belegt, danach frei, auch nach einem Fehler');

    $holder = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $holder->execute([$expected]);
    $holder->fetchAll();
    $result = $php('use CMS\Services\Content\ContentLock; $db = CMS\Database::instance(); $ran = false; $start = microtime(true);
        $busy = ContentLock::runMany(["page1", "page2", "post12", "zz9"], static function () use (&$ran): array { $ran = true; return []; }, null, 1);
        $own = ContentLock::run("post12", static fn (): string => "lief", static fn (): string => "belegt", 0);
        $left = array_map(static fn (string $key): int => (int) $db->get_var("SELECT IS_FREE_LOCK(?)", [ContentLock::name($key)]), ["page1", "page2", "zz9"]);
        echo json_encode([$busy["success"], str_contains($busy["error"], "von einer anderen Anfrage gespeichert"), $ran, $own, $left, microtime(true) - $start < 5]);');
    T::same([false, true, false, 'belegt', [1, 1, 1], true], $result, 'belegt: nichts ausgeführt, übrige Sperren wieder frei, Wartezeit gilt für alle zusammen');
    $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $release->execute([$expected]);
    $release->fetchAll();
});

T::run('Deadlock beim Schreiben einer Version', static function () use ($php, $pdo, $column): void {
    foreach (['post_revisions', 'content_entry_revisions'] as $table) {
        $pdo->exec("CREATE TRIGGER probe_{$table} BEFORE INSERT ON cms_{$table} FOR EACH ROW SIGNAL SQLSTATE '40001' SET MESSAGE_TEXT = 'Deadlock found'");
    }
    $code = static fn (bool $transaction): string => '$db = CMS\Database::instance(); $out = [];
        $work = ["post" => static fn () => CMS\Services\PostRevisionService::getInstance()->record(50, "manual", 1)["reason"],
            "entry" => static fn () => (new CMS\Services\Content\Types\ContentEntryRevisions())->record(["id" => 70, "title" => "Anders", "status" => "draft"], "manual", 1)];
        $db->execute("UPDATE cms_posts SET title = ? WHERE id = 50", ["Titel " . bin2hex(random_bytes(3))]);
        foreach ($work as $name => $run) {
            ' . ($transaction ? '$db->getPdo()->beginTransaction();' : '') . '
            try { $out[$name] = $run(); } catch (Throwable $e) { $out[$name] = CMS\Services\Community\Support\Transaction::isRetryable($e) ? "weitergeworfen" : get_class($e); }
            ' . ($transaction ? '$db->getPdo()->rollBack();' : '') . '
        }
        echo json_encode($out);';
    T::same(['post' => 'weitergeworfen', 'entry' => 'weitergeworfen'], $php($code(true)), 'in einer Transaktion bricht das Speichern ab');
    T::same(['post' => 'failed', 'entry' => false], $php($code(false)), 'ohne Transaktion bleibt es bei einer fehlenden Version');
    foreach (['post_revisions', 'content_entry_revisions'] as $table) {
        $pdo->exec("DROP TRIGGER probe_{$table}");
    }
});

T::run('Auskunft und Löschung', static function () use ($php, $pdo): void {
    $insert = $pdo->prepare("INSERT INTO cms_content_drafts (entity_type, entity_id, locale, title, fields_json, base_json, editors_json, created_by, updated_by, submitted_by, created_at, updated_at)
        VALUES ('post', ?, '', 'Geheimer Titel', '{}', '{}', ?, ?, ?, ?, NOW(), NOW())");
    foreach ([[1, '[7,17]', 7, 17, null], [2, '[ "7" , 8]', 8, 8, 8], [3, '[17,71]', 17, 17, null], [4, 'kaputt 7', 8, 8, 7], [5, '[7]', 7, 7, 7]] as $values) {
        $insert->execute($values);
    }
    $export = $php('echo json_encode(CMS\Services\UserDataExporter::collect(CMS\Database::instance()->getPdo(), "cms_", 7)["content_drafts"] ?? null);');
    T::same([5, 4, 2, 1], array_map(static fn (array $row): int => (int) $row['entity_id'], $export), 'Auskunft: eigene und mitbearbeitete Fassungen, nicht Konto 17 oder 71');
    T::check(!str_contains((string) json_encode($export), 'Geheimer Titel'), 'Auskunft ohne Inhalt');

    $result = $php('echo json_encode(CMS\Services\UserDataEraser::erase(CMS\Database::instance()->getPdo(), "cms_", 7)["content_drafts"] ?? null);');
    T::same(5, $result, 'geleerte Felder gezählt');
    $rows = $pdo->query('SELECT entity_id, editors_json, created_by, updated_by, submitted_by FROM cms_content_drafts ORDER BY entity_id')->fetchAll(PDO::FETCH_NUM);
    T::same([[1, '[17]', null, 17, null], [2, '[8]', 8, 8, 8], [3, '[17,71]', 17, 17, null], [4, 'kaputt 7', 8, 8, null], [5, '[]', null, null, null]],
        array_map(static fn (array $row): array => array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, $row), $rows), 'Konto entfernt, Fassungen und andere Konten bleiben');
});

T::run('Protokolle', static function () use ($site): void {
    T::check(!preg_match('/PHP (Fatal|Warning|Notice|Deprecated)/', $site->logs()), 'keine PHP-Meldungen', implode(' ## ', preg_grep('~PHP (Fatal|Warning|Notice|Deprecated)~', explode("\n", $site->logs()))));
});

T::finish('change-source');
