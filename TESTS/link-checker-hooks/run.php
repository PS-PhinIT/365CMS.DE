<?php
/**
 * Broken Link Checker (4.5.1, V45-LINK): Nachführen nach dem Speichern, Platz im stündlichen Cron, kaputte Einstellungen von Tabellen.
 *
 * Teil 1 ohne Datenbank: keine Abfrage liest JSON-Spalten ungeschützt.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation. Die Abfragen auf kaputtes JSON brechen nur unter MySQL ab,
 * dafür die Gruppe zusätzlich mit `CMS_TEST_DB_HOST="…;port=…"` gegen einen MySQL-Server laufen lassen.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/link-checker-hooks/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('JSON-Spalten werden nur geschützt gelesen', static function (): void {
    $found = [];
    foreach (['core', 'admin', 'member'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/CMS/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/(?<!\) THEN )JSON_(?:EXTRACT|LENGTH|CONTAINS|SEARCH|KEYS)\(\s*(?:\w+\.)?\w+_json\b/', (string) file_get_contents($file->getPathname()), $match) === 1) {
                $found[] = $file->getFilename() . ': ' . $match[0];
            }
        }
    }
    T::same([], $found, 'MySQL bricht sonst bei leerem oder kaputtem JSON die ganze Abfrage ab');
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('link-checker-hooks');
}

$site = LiveSite::start('linkhooks');
$pdo = $site->pdo();
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$value = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
/** Code wie eine eigene Anfrage ausführen; das Nachführen läuft am Ende. */
$run = static fn (string $code): string => $site->runPhp('\CMS\Bootstrap::instance(); ' . $code);
/** @return string Fundstelle und Befund einer Adresse, '' ohne Fundstelle */
$found = static function (string $url) use ($pdo): string {
    $statement = $pdo->prepare("SELECT CONCAT(u.source_type, ' ', u.source_id, ' ', t.status) FROM cms_link_usages u JOIN cms_link_targets t ON t.id = u.target_id WHERE t.url = ? ORDER BY u.id");
    $statement->execute([$url]);

    return implode(', ', $statement->fetchAll(\PDO::FETCH_COLUMN));
};
$sources = array_flip(explode(' ', $site->runPhp("echo implode(' ', array_keys(\\CMS\\Services\\Links\\LinkSources::TYPES));")));
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$send = static function (string $page, array $fields) use ($site, $admin): string {
    $body = $site->request($page, $admin)['body'];
    preg_match('/name="csrf_token" value="([^"]+)"/', $body, $token);
    $response = $site->request($page, $admin, ['csrf_token' => $token[1] ?? ''] + $fields);

    return $response['location'] !== '' ? $site->request((string) preg_replace('#^https?://[^/]+#', '', $response['location']), $admin)['body'] : $response['body'];
};

T::run('Seiten im Adminbereich trotz kaputter Einstellungen', static function () use ($site, $admin, $insert, $pdo): void {
    $ids = [];
    foreach (['leer' => '', 'abgeschnitten' => '{"content_mode":"hub","hub_slug":"x', 'serialisiert' => 'a:1:{s:1:"a";i:1;}'] as $name => $json) {
        $ids[] = $insert('site_tables', ['table_name' => 'Kaputt ' . $name, 'table_slug' => 'kaputt-' . $name, 'columns_json' => $json, 'rows_json' => $json, 'settings_json' => $json]);
    }
    $insert('site_tables', ['table_name' => 'Heiler Hub', 'table_slug' => 'heiler-hub', 'columns_json' => '[]', 'rows_json' => '[]', 'settings_json' => '{"content_mode":"hub","hub_slug":"heiler-hub","hub_template":"general-it"}']);
    foreach (['/admin/site-tables' => 'Kaputt abgeschnitten', '/admin/site-tables?action=settings' => 'Tabelle', '/admin/hub-sites' => 'Heiler Hub', '/admin/hub-sites?action=templates' => 'Template', '/admin/redirect-manager' => 'Heiler Hub', '/admin/translations' => '', '/heiler-hub' => 'Heiler Hub'] as $path => $text) {
        $response = $site->request($path, $admin);
        T::same(200, $response['status'], $path);
        T::check($text === '' || str_contains($response['body'], $text), $path . ' zeigt „' . $text . '“');
    }
    T::check(!str_contains($site->request('/admin/hub-sites', $admin)['body'], 'Kaputt'), 'kaputte Zeilen zählen als Tabelle');
    T::same(404, $site->request('/kaputt-leer')['status'], 'Slug einer kaputten Tabelle');
    $output = $site->runPhp("\\CMS\\Bootstrap::instance(); \$db = \\CMS\\Database::instance(); \$e = new \\CMS\\Services\\Media\\Usage\\HubSiteReferenceExtractor(); echo '@@', count(\$e->ids(0, 50)), '|', (new \\CMS\\Services\\Trash\\HubSiteTrashProvider(\$db))->countTrashed(), '|';");
    T::check(str_contains($output, '@@1|0|'), 'Medienverwendung und Papierkorb', $output);
    $pdo->exec('DELETE FROM cms_site_tables WHERE id IN (' . implode(',', $ids) . ')');
});

// Ein vollständiger Durchgang vorab: Danach prüft der Cron einen Tag lang nichts mehr von selbst.
$run('while (!\CMS\Services\Links\LinkCheckService::getInstance()->continueRound(60.0)) {}');

T::run('Tabellen', static function () use ($send, $found, $value, $site): void {
    $rows = static fn (string $url): string => (string) json_encode([['L' => '<a href="' . $url . '">x</a>']]);
    $form = ['action' => 'save', 'id' => 0, 'table_name' => 'Linkliste', 'columns_json' => '[{"label":"L","type":"text"}]', 'rows_json' => $rows('/tot-tabelle')];
    $send('/admin/site-tables?action=edit', $form);
    $id = (int) $value("SELECT id FROM cms_site_tables WHERE table_name = 'Linkliste'");
    T::same("site_table {$id} broken", $found('/tot-tabelle'), 'neu angelegt');
    $send('/admin/site-tables?action=edit&id=' . $id, ['id' => $id, 'rows_json' => $rows('/tot-tabelle-zwei')] + $form);
    T::same(['', "site_table {$id} broken"], [$found('/tot-tabelle'), $found('/tot-tabelle-zwei')], 'geändert');
    $send('/admin/site-tables', ['action' => 'duplicate', 'id' => $id]);
    $copy = (int) $value("SELECT MAX(id) FROM cms_site_tables");
    T::same("site_table {$id} broken, site_table {$copy} broken", $found('/tot-tabelle-zwei'), 'dupliziert');
    $send('/admin/site-tables', ['action' => 'delete', 'id' => $id]);
    T::same("site_table {$copy} broken", $found('/tot-tabelle-zwei'), 'gelöscht');
    T::check(!str_contains($site->logs(), 'Folgeaktion nach dem Speichern'), 'keine Fehler');
});

T::run('Menüs', static function () use ($send, $found, $value): void {
    $send('/admin/menu-editor', ['action' => 'save_menu', 'menu_name' => 'Links']);
    $menu = (int) $value("SELECT id FROM cms_menus WHERE name = 'Links'");
    $items = static fn (string ...$urls): string => (string) json_encode(array_map(static fn (string $url, int $i): array => ['id' => 'n' . $i, 'title' => 'P' . $i, 'url' => $url, 'target' => '_self', 'icon' => '', 'parent_id' => '0'], $urls, array_keys($urls)));
    $page = '/admin/menu-editor?menu=' . $menu;
    $row = static fn (string $url): string => 'menu_item ' . $value("SELECT id FROM cms_menu_items WHERE url = '{$url}'") . ' broken';
    $send($page, ['action' => 'save_items', 'menu_id' => $menu, 'items' => $items('/tot-menue-a', '/tot-menue-b')]);
    T::same([$row('/tot-menue-a'), $row('/tot-menue-b')], [$found('/tot-menue-a'), $found('/tot-menue-b')], 'gespeichert');
    $send($page, ['action' => 'save_items', 'menu_id' => $menu, 'items' => $items('/tot-menue-b')]);
    T::same(['', $row('/tot-menue-b')], [$found('/tot-menue-a'), $found('/tot-menue-b')], 'neue Zeilen-IDs, keine alten Fundstellen');
    $send($page, ['action' => 'delete_menu', 'menu_id' => $menu]);
    T::same('', $found('/tot-menue-b'), 'gelöscht');
});

T::run('Startseite', static function () use ($run, $found): void {
    $output = $run("\$r = new \\CMS\\Services\\Landing\\LandingRepository(); echo '@@', \$r->saveFeature(null, ['title' => 'T', 'button_url' => '/tot-start', 'link' => '/tot-start', 'url' => '/tot-start'], 99);");
    $id = (int) (explode('@@', $output)[1] ?? 0);
    T::same("landing_section {$id} broken", $found('/tot-start'), 'Baustein gespeichert');
    $run("(new \\CMS\\Services\\Landing\\LandingRepository())->deleteFeature({$id});");
    T::same('', $found('/tot-start'), 'Baustein gelöscht');
});

T::run('Weiterleitungen', static function () use ($run, $found, $value): void {
    $service = '$s = \CMS\Services\RedirectService::getInstance(); ';
    $id = static fn (string $path): int => (int) $value("SELECT id FROM cms_redirect_rules WHERE source_path = '{$path}'");
    $save = static fn (int $rule, string $to): string => "\$s->saveRedirect(['redirect_id' => {$rule}, 'source_path' => '/alt-a', 'target_kind' => 'manual', 'target_url_manual' => '{$to}', 'redirect_type' => '301', 'is_active' => '1', 'notes' => '']);";
    $run($service . $save(0, '/tot-regel'));
    $rule = $id('/alt-a');
    T::same("redirect {$rule} broken", $found('/tot-regel'), 'angelegt');
    $run($service . $save($rule, '/tot-regel-zwei'));
    T::same(['', "redirect {$rule} broken"], [$found('/tot-regel'), $found('/tot-regel-zwei')], 'geändert');
    $run($service . "\$s->toggleRedirect({$rule});");
    T::same('', $found('/tot-regel-zwei'), 'ausgeschaltet');
    $run($service . "\$s->toggleRedirect({$rule});");
    T::same("redirect {$rule} broken", $found('/tot-regel-zwei'), 'wieder eingeschaltet');
    $run($service . "\$s->createAutomaticRedirect('/tot-regel-zwei', '/tot-regel-drei');");
    T::same(['', "redirect {$rule} broken, redirect " . $id('/tot-regel-zwei') . ' broken'], [$found('/tot-regel-zwei'), $found('/tot-regel-drei')], 'Slug-Änderung löst die Kette auf');
    $run($service . "\$s->deleteRedirect({$rule}); \$s->deleteRedirectsBySlug('tot-regel-zwei');");
    T::same('', $found('/tot-regel-drei'), 'gelöscht, einzeln und nach Slug');
    $output = $run("\\CMS\\Hooks::addAction('cms_redirects_changed', static function (array \$ids): void { echo '@@', count(\$ids), \\CMS\\Database::instance()->getPdo()->inTransaction() ? 'offen' : 'fertig'; }); " . $service . "\$s->importRedirectsFromCsv(\"source_path;target_url\\n/csv-a;/tot-csv\\n/csv-b;/tot-csv\");");
    T::check(str_contains($output, '@@2fertig'), 'CSV-Import meldet einmal, nach dem Commit', $output);
    T::same('redirect ' . $id('/csv-a') . ' broken, redirect ' . $id('/csv-b') . ' broken', $found('/tot-csv'), 'CSV-Import');
});

T::run('Kategorien, Schlagwörter, Profile, Formulare, Theme', static function () use ($run, $found, $value, $sources, $site, $admin): void {
    $link = static fn (string $path): string => '<a href="' . $path . '">x</a>';
    $announced = "foreach (['cms_after_term_save', 'cms_term_deleted', 'cms_after_profile_save', 'cms_after_form_save', 'cms_hub_templates_saved'] as \$h) { \\CMS\\Hooks::addAction(\$h, static function (mixed ...\$a) use (\$h): void { echo '@', \$h, ' ', implode(' ', \$a), '@'; }); } ";
    $module = "require_once ABSPATH . 'admin/modules/posts/PostsCategoryViewModelBuilder.php'; require_once ABSPATH . 'admin/modules/posts/PostsModule.php'; \$m = new PostsModule(); ";
    foreach (['category' => ['saveCategory', 'cat', 'deleteCategory', 'bulkDeleteCategories', 'post_categories'], 'tag' => ['saveTag', 'tag', 'deleteTag', 'bulkDeleteTags', 'post_tags']] as $type => [$save, $field, $delete, $bulk, $table]) {
        $last = static fn (): int => (int) $value("SELECT MAX(id) FROM cms_{$table}");
        $output = $run($announced . $module . "\$m->{$save}(['{$field}_name' => 'Begriff']);");
        $id = $last();
        T::check(str_contains($output, "@cms_after_term_save {$type} {$id}@"), $type . ' angelegt', $output);
        T::check(str_contains($run($announced . $module . "\$m->{$save}(['{$field}_id' => {$id}, '{$field}_name' => 'Begriff']);"), "@cms_after_term_save {$type} {$id}@"), $type . ' geändert');
        T::check(str_contains($run($announced . "\\CMS\\Services\\Content\\Translation\\TermTranslationService::getInstance()->save('{$type}', 'en', [{$id} => ['name' => 'Term']], 1);"), "@cms_after_term_save {$type} {$id}@"), $type . ' übersetzt');
        if (isset($sources[$type])) {
            $run($module . "\$m->{$save}(['{$field}_id' => {$id}, '{$field}_name' => 'Begriff', '{$field}_description' => 'Mehr: ' . SITE_URL . '/tot-{$type}']);");
            T::same("{$type} {$id} broken", $found('/tot-' . $type), $type . ': Beschreibung erfasst');
        }
        T::check(str_contains($run($announced . $module . "\$m->{$delete}({$id});"), "@cms_term_deleted {$type} {$id}@"), $type . ' gelöscht');
        T::same('', $found('/tot-' . $type), $type . ' gelöscht: keine Fundstelle mehr');
        $run($module . "\$m->{$save}(['{$field}_name' => 'Zwei']);");
        $id = $last();
        T::check(str_contains($run($announced . $module . "\$m->{$bulk}([{$id}]);"), "@cms_term_deleted {$type} {$id}@"), $type . ' in der Sammelaktion gelöscht');
    }
    $user = $site->createUser('autor', 'Autor-Passwort-123!', 'author');
    $output = $run($announced . "\$m = \\CMS\\Services\\MemberService::getInstance(); \$m->updateProfile({$user}, ['bio' => '" . $link('/tot-profil') . "']); \$m->updatePrivacySettings({$user}, ['profile_visibility' => 'public', 'public_profile_fields' => ['bio']]);");
    T::same(2, substr_count($output, "@cms_after_profile_save {$user}@"), 'Profil und Sichtbarkeit gespeichert');
    if (isset($sources['user_profile'])) {
        T::same("user_profile {$user} broken", $found('/tot-profil'), 'Autorenprofil');
        $run("\\CMS\\Services\\UserService::getInstance()->deleteUser({$user}, true);");
        T::same('', $found('/tot-profil'), 'Konto gelöscht');
        T::same(0, (int) $value("SELECT COUNT(*) FROM cms_link_targets WHERE url = '/tot-profil'"), 'Konto gelöscht: auch die Adresse aus dem Profil ist weg');
        $other = $site->createUser('autorin', 'Autor-Passwort-123!', 'author');
        $run("\\CMS\\Services\\MemberService::getInstance()->updateProfile({$other}, ['bio' => '" . $link('/tot-profil-2') . "']); \\CMS\\Services\\MemberService::getInstance()->updatePrivacySettings({$other}, ['profile_visibility' => 'public', 'public_profile_fields' => ['bio']]);");
        T::same("user_profile {$other} broken", $found('/tot-profil-2'), 'zweites Profil erfasst');
        $run("\\CMS\\Database::instance()->execute(\"REPLACE INTO cms_settings (option_name, option_value) VALUES ('seo_technical_broken_link_scan', '0')\");");
        $run("\\CMS\\Services\\UserService::getInstance()->deleteUser({$other}, true);");
        T::same([0, 0], [(int) $value("SELECT COUNT(*) FROM cms_link_usages WHERE source_type = 'user_profile' AND source_id = {$other}"), (int) $value("SELECT COUNT(*) FROM cms_link_targets WHERE url = '/tot-profil-2'")], 'Konto gelöscht, Prüfung ausgeschaltet: keine Reste');
        $run("\\CMS\\Database::instance()->execute(\"REPLACE INTO cms_settings (option_name, option_value) VALUES ('seo_technical_broken_link_scan', '1')\");");
    }
    $output = $run($announced . "\$f = \\CMS\\Services\\Forms\\FormService::getInstance(); \$r = \$f->create(['title' => 'F', 'form_key' => 'f', 'status' => 'active', 'fields' => [['type' => 'text', 'name' => 'a', 'label' => 'A']], 'settings' => ['redirect_url' => '/tot-formular']], 1); echo '#', json_encode(\$r), '#';");
    $form = (int) $value('SELECT MAX(id) FROM cms_form_forms');
    if (isset($sources['form'])) {
        T::same("form {$form} broken", $found('/tot-formular'), 'Formular');
    }
    T::check(str_contains($run($announced . "\\CMS\\Services\\Forms\\FormService::getInstance()->trash({$form}, 1);"), "@cms_after_form_save {$form}@"), 'Formular in den Papierkorb', $output);
    T::same('', $found('/tot-formular'), 'Formular im Papierkorb zählt nicht');
    T::check(str_contains($run($announced . "\\CMS\\Services\\Forms\\FormService::getInstance()->restore({$form});"), "@cms_after_form_save {$form}@"), 'Formular zurückgeholt');
    if (isset($sources['theme_setting'])) {
        $run("\\CMS\\Services\\ThemeCustomizer::instance()->set('footer', 'custom_footer_code', '" . $link('/tot-theme') . "');");
        T::check(str_contains($found('/tot-theme'), 'theme_setting') && str_contains($found('/tot-theme'), 'broken'), 'Theme-Einstellung', $found('/tot-theme'));
        $run("\\CMS\\Services\\ThemeCustomizer::instance()->reset('footer', 'custom_footer_code');");
        T::same('', $found('/tot-theme'), 'Theme-Einstellung zurückgesetzt');
    }
});

T::run('Hub-Sites duplizieren und Glossar im Papierkorb', static function () use ($run, $found, $insert, $value, $sources): void {
    $hub = $insert('site_tables', ['table_name' => 'H', 'table_slug' => 'h', 'columns_json' => '[]', 'rows_json' => '[{"title":"K","url":"/tot-hub"}]', 'settings_json' => '{"content_mode":"hub","hub_slug":"h"}']);
    $run("require_once ABSPATH . 'admin/modules/hub/HubTemplateProfileManager.php'; require_once ABSPATH . 'admin/modules/hub/HubSitesModule.php'; (new HubSitesModule())->duplicate({$hub});");
    T::same('hub_site ' . $value('SELECT MAX(id) FROM cms_site_tables') . ' broken', $found('/tot-hub'), 'Kopie erfasst');
    if (isset($sources['hub_template'])) {
        $template = static fn (string $url): string => "require_once ABSPATH . 'admin/modules/hub/HubTemplateProfileManager.php'; \$t = new HubTemplateProfileManager(\\CMS\\Database::instance(), 'cms_'); \$p = \$t->getProfiles()['general-it']; \$p['links'] = [['label' => 'L', 'url' => '{$url}']]; (new ReflectionMethod(\$t, 'saveTemplateProfiles'))->invoke(\$t, ['general-it' => \$p]);";
        $run($template('/tot-vorlage'));
        T::check(str_contains($found('/tot-vorlage'), 'hub_template') && str_contains($found('/tot-vorlage'), 'broken'), 'Hub-Vorlage gespeichert', $found('/tot-vorlage'));
        $run($template('/tot-vorlage-zwei'));
        T::same('', $found('/tot-vorlage'), 'Hub-Vorlage geändert');
    }
    $entry = $insert('kb_entries', ['title' => 'B', 'keyword' => 'B', 'slug' => 'b', 'content' => '<p><a href="/tot-glossar">x</a></p>', 'is_active' => 1]);
    $run("\\CMS\\Hooks::doAction('cms_knowledgebase_entry_saved', {$entry});");
    T::same("kb_entry {$entry} broken", $found('/tot-glossar'), 'Glossar gespeichert');
    $pdoCode = "\\CMS\\Database::instance()->execute('UPDATE cms_kb_entries SET trashed_at = NOW() WHERE id = {$entry}'); \\CMS\\Hooks::doAction('cms_knowledgebase_entry_trashed', {$entry});";
    $run($pdoCode);
    T::same('', $found('/tot-glossar'), 'Glossar im Papierkorb');
});

T::run('Ziel verschwindet: der nächste stündliche Lauf merkt es', static function () use ($run, $insert, $pdo, $value): void {
    $content = static fn (string $html): array => ['content' => '<p>' . $html . '</p>', 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-02 10:00:00'];
    $target = $insert('pages', ['title' => 'Ziel', 'slug' => 'ziel-seite'] + $content('x'));
    $source = $insert('pages', ['title' => 'Quelle', 'slug' => 'quelle'] + $content('<a href="/ziel-seite">x</a>'));
    $run("\\CMS\\Hooks::doAction('cms_after_page_save', {$source}, [], []);");
    $cron = '\CMS\Services\Links\LinkCheckService::getInstance()->runScheduled();';
    $run($cron);
    $status = static fn (): string => (string) $value("SELECT CONCAT(status, IF(next_check_at IS NULL, ' fällig', '')) FROM cms_link_targets WHERE url = '/ziel-seite'");
    T::same('ok', $status(), 'Ziel da');
    $pdo->exec("UPDATE cms_pages SET status = 'trash' WHERE id = {$target}");
    $run("\\CMS\\Hooks::doAction('cms_after_page_save', {$target}, [], []);");
    T::same('ok fällig', $status(), 'nach dem Papierkorb zur Prüfung vorgemerkt');
    $run($cron);
    T::same('broken', $status(), 'nächste Stunde: defekt');
    $run("\\CMS\\Hooks::doAction('cms_redirects_changed', []);");
    T::same('broken fällig', $status(), 'auch geänderte Weiterleitungen merken vor');
    $run($cron);
    $run("\\CMS\\Hooks::doAction('cms_landing_changed');");
    T::same('broken', $status(), 'die Startseite ist kein Ziel');
});

T::run('Stündlicher Cron: vor den Medienaufgaben', static function () use ($run, $pdo): void {
    $pdo->exec("DELETE FROM cms_settings WHERE option_name LIKE '%seo_broken_links%state%'");
    $output = $run("\\CMS\\Hooks::addAction('cms_cron_hourly', static function (): void { echo '@@', \\CMS\\Services\\Links\\LinkCheckService::getInstance()->state()['finished_at'] !== '' ? 'geprüft' : 'offen', '@@'; exit; }, 60); \\CMS\\Hooks::doAction('cms_cron_hourly');");
    T::check(str_contains($output, '@@geprüft@@'), 'ein Abbruch ab Priorität 60 trifft die Link-Prüfung nicht', $output);
});

T::run('Protokoll nennt Art und Nummer', static function () use ($run, $pdo, $site): void {
    $pdo->exec('RENAME TABLE cms_link_usages TO cms_link_usages_weg');
    $output = $run("\\CMS\\Hooks::doAction('cms_after_page_save', 4711, [], []); echo '@@weiter@@';");
    $pdo->exec('RENAME TABLE cms_link_usages_weg TO cms_link_usages');
    T::check(str_contains($output, '@@weiter@@'), 'Speichern läuft weiter', $output);
    $lines = array_filter(explode("\n", $site->logs() . $output), static fn (string $line): bool => str_contains($line, 'Link-Prüfung übersprungen') && str_contains($line, '"type":"page"') && str_contains($line, '4711'));
    T::check($lines !== [], 'Warnung mit Inhalt');
});

T::run('Glossar: fehlende Papierkorb-Spalten werden nachgetragen', static function () use ($run, $pdo): void {
    $columns = static fn (): array => array_values(array_intersect($pdo->query('SHOW COLUMNS FROM cms_kb_entries')->fetchAll(\PDO::FETCH_COLUMN), ['trashed_at', 'trashed_by']));
    $install = "(new ReflectionMethod(\\CMS\\Services\\Knowledgebase\\Database\\Installer::class, 'ensureTrashColumns'))->invoke(\\CMS\\Services\\Knowledgebase\\Database\\Installer::instance());";
    $pdo->exec('ALTER TABLE cms_kb_entries DROP COLUMN trashed_at, DROP COLUMN trashed_by, DROP COLUMN max_links_per_page');
    $output = $run($install);
    T::same(['trashed_at', 'trashed_by'], $columns(), 'auch ohne die Nachbarspalte', $output);
    T::check($pdo->query("SHOW INDEX FROM cms_kb_entries WHERE Column_name = 'trashed_at'")->fetch() !== false, 'mit Index');
    $pdo->exec('ALTER TABLE cms_kb_entries DROP COLUMN trashed_by');
    $output = $run($install . $install);
    T::same(['trashed_at', 'trashed_by'], $columns(), 'nur eine Spalte fehlt', $output);
});

$log = array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/Folgeaktion nach dem Speichern|Link-Prüfung übersprungen|Fatal|Uncaught/', $line) === 1 && !str_contains($line, 'cms_link_usages'));
T::same([], array_values($log), 'keine Fehler im Protokoll');
$site->stop();
T::finish('link-checker-hooks');
