<?php
/**
 * Teil 2b der Suite `custom-fields` (V44-09): Jeder der 32 Typen übersteht Speichern, Revision, Export, Import und Suche. Dazu
 * Orte, bedingte Anzeige beim Speichern, Verweise auf nicht öffentliche Ziele und die Suche im Editor.
 *
 * Eingebunden aus `run.php`; nutzt dessen Installation und Helfer ($site, $jar, $admin, $save, $one, $pdo, $valuesOf, $clearCache).
 */

declare(strict_types=1);

use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\CustomFields\CustomFieldReferences;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\Exchange\ContentRowExchangeProvider;
use CMS\Services\Exchange\CustomFieldGroupExchangeProvider;

$types = [];

T::run('32 Typen: anlegen', static function () use ($site, $jar, $admin, $pdo, $one, &$types): void {
    $insert = static function (string $sql, array $params) use ($pdo): int {
        $pdo->prepare($sql)->execute($params);

        return (int) $pdo->lastInsertId();
    };
    $published = date('Y-m-d H:i:s', time() - 3600);
    $types['ziel'] = $insert("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at) VALUES ('Zielbeitrag Nordstern', 'zielbeitrag', 'x', 'published', 1, ?)", [$published]);
    $types['entwurf'] = $insert("INSERT INTO cms_posts (title, slug, content, status, author_id) VALUES ('Entwurf Südkreuz', 'zielentwurf', 'x', 'draft', 1)", []);
    $types['seite'] = $insert("INSERT INTO cms_pages (title, slug, content, status, author_id, published_at) VALUES ('Zielseite Westwind', 'zielseite', 'x', 'published', 1, ?)", [$published]);
    $types['kategorie'] = $insert("INSERT INTO cms_post_categories (name, slug) VALUES ('Zielkategorie', 'zielkategorie')", []);
    $types['tag'] = $insert("INSERT INTO cms_post_tags (name, slug) VALUES ('Zieltag', 'zieltag')", []);
    $types['tabelle'] = $insert("INSERT INTO cms_site_tables (table_name, table_slug, columns_json, rows_json, settings_json) VALUES ('Zieltabelle', 'zieltabelle', ?, ?, '{}')", ['[{"label":"Spalte","type":"text"}]', '[{"Spalte":"Zellwert Ostsee"}]']);
    $types['konto'] = $insert("INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES ('geheimer-login', 'konto@privat.test', 'x', 'Mara Muster', 'member', 'active')", []);
    $formKey = 'zielformular';
    $insert("INSERT INTO cms_form_forms (form_key, title, status, fields_json, settings_json) VALUES ('zielformular', 'Zielformular', 'active', ?, '{}')", ['[{"id":"f1","type":"text","label":{"de":"Name"}}]']);

    $admin(['action' => 'save_group', 'id' => '0', 'name' => 'Alle Typen', 'targets' => ['post', 'page'], 'display' => 'after_content', 'is_active' => '1', 'sort_order' => '5']);
    $types['group'] = (int) $one("SELECT id FROM cms_custom_field_groups WHERE name = 'Alle Typen'");
    $common = ['action' => 'save_field', 'id' => '0', 'group_id' => (string) $types['group'], 'is_public' => '1', 'is_searchable' => '1', 'is_exportable' => '1', 'is_active' => '1'];
    $options = ['options' => "rot|Rubinrot\nblau|Azurblau"];
    // Typ => [Angaben am Feld, Eingabe, gespeicherter Wert, Text in der öffentlichen Ausgabe, Suchwort oder null]
    $types['cases'] = [
        'text' => [['prefix' => 'Vorsatz', 'suffix' => 'kg'], 'Textwertalpha', 'Textwertalpha', '<dd>Vorsatz Textwertalpha kg</dd>', 'Textwertalpha'],
        'textarea' => [['default' => "eins\nzwei"], "Langtextbeta\nzwei", "Langtextbeta\nzwei", 'Langtextbeta<br>', 'Langtextbeta'],
        'richtext' => [[], '<p>Formatgamma <em>x</em></p>', '<p>Formatgamma <em>x</em></p>', '<em>x</em>', 'Formatgamma'],
        'email' => [[], 'info@feldtest.test', 'info@feldtest.test', 'href="mailto:info@feldtest.test"', 'feldtest.test'],
        'phone' => [[], '+49 (0)7721 123-45', '+49 (0)7721 123-45', 'href="tel:+49772112345"', '7721'],
        'url' => [[], 'https://adressdelta.test/x', 'https://adressdelta.test/x', 'href="https://adressdelta.test/x"', 'adressdelta'],
        'number' => [['min' => '0', 'max' => '100', 'step' => '0,5'], '12,5', 12.5, '<dd>12,5</dd>', '12,5'],
        'range' => [['min' => '10', 'max' => '20'], '15', 15, '<dd>15</dd>', null],
        'date' => [[], '2026-03-04', '2026-03-04', '<time datetime="2026-03-04">04.03.2026</time>', '04.03.2026'],
        'time' => [[], '14:30', '14:30', '14:30 Uhr', '14:30'],
        'datetime' => [[], '2026-05-06T07:08', '2026-05-06T07:08', '06.05.2026, 07:08 Uhr', '06.05.2026'],
        'boolean' => [['default' => '1'], '1', true, '<dd>Ja</dd>', null],
        'select' => [$options + ['default' => 'blau'], 'rot', 'rot', 'Rubinrot', 'Rubinrot'],
        'multiselect' => [$options, ['', 'blau', 'rot'], ['rot', 'blau'], 'Rubinrot, Azurblau', 'Azurblau'],
        'radio' => [$options, 'blau', 'blau', 'Azurblau', 'Azurblau'],
        'button_group' => [$options, 'rot', 'rot', 'Rubinrot', 'Rubinrot'],
        'color' => [['default' => '#0A0'], '#ABC', '#aabbcc', 'fill="#aabbcc"', null],
        'icon' => [[], 'star', 'star', 'cms-field-icon', null],
        'image' => [[], '/uploads/a.jpg', '/uploads/a.jpg', 'src="/uploads/a.jpg"', null],
        'gallery' => [[], "/uploads/b.jpg\n/uploads/c.jpg", ['/uploads/b.jpg', '/uploads/c.jpg'], 'cms-custom-fields__gallery', null],
        'file' => [[], '/uploads/preislisteepsilon.pdf', '/uploads/preislisteepsilon.pdf', '>preislisteepsilon.pdf</a>', 'preislisteepsilon'],
        'embed' => [[], 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'cms-embed', null],
        'content' => [['sources' => ['post']], 'post:' . $types['ziel'], 'post:' . $types['ziel'], '>Zielbeitrag Nordstern</a>', 'Nordstern'],
        'page_link' => [[], 'page:' . $types['seite'], 'page:' . $types['seite'], '>Zielseite Westwind</a>', 'Westwind'],
        'relation' => [[], ['', 'page:' . $types['seite'], 'post:' . $types['ziel'], 'post:' . $types['entwurf']], ['page:' . $types['seite'], 'post:' . $types['ziel'], 'post:' . $types['entwurf']], 'cms-custom-fields__links', 'Westwind'],
        'taxonomy' => [['multiple' => '1'], ['category:' . $types['kategorie'], 'tag:' . $types['tag']], ['category:' . $types['kategorie'], 'tag:' . $types['tag']], '>Zielkategorie</a>', 'Zieltag'],
        'user' => [[], ['user:' . $types['konto']], ['user:' . $types['konto']], 'Mara Muster', 'Mara'],
        'form' => [[], $formKey, $formKey, '<form', null],
        'table' => [[], 'table:' . $types['tabelle'], 'table:' . $types['tabelle'], 'Zellwert Ostsee', null],
        'message' => [['message' => 'Nur für die Redaktion'], 'x', null, null, null],
        'tab' => [[], 'x', null, null, null],
        'accordion' => [[], 'x', null, null, null],
    ];
    T::same(CustomFieldTypes::all(), array_keys($types['cases']), 'Fälle für alle Typen');
    $order = 0;
    foreach ($types['cases'] as $type => [$extra]) {
        $result = $admin($extra + ['name' => 'Typ ' . $type, 'key' => 't_' . $type, 'type' => $type, 'sort_order' => (string) ++$order] + $common);
        T::same(303, $result['status'], 'Feld angelegt: ' . $type, substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($result['body']))), 0, 700));
        $id = (int) $one('SELECT id FROM cms_custom_fields WHERE field_key = ?', ['t_' . $type]);
        T::check($site->request('/admin/custom-fields?action=field&id=' . $id, $jar)['status'] === 200, 'Feldansicht lädt: ' . $type);
        $again = $admin(['id' => (string) $id] + $extra + ['name' => 'Typ ' . $type, 'sort_order' => (string) $order] + $common);
        T::same(303, $again['status'], 'erneut gespeichert: ' . $type);
    }
    foreach ([
        ['type' => 'range', 'min' => '1', 'max' => ''], ['type' => 'message', 'message' => ''], ['type' => 'number', 'step' => '-1'],
        ['type' => 'select', 'default' => 'gelb'] + $options, ['type' => 'color', 'default' => 'rot'], ['type' => 'password'],
    ] as $bad) {
        $result = $admin($bad + ['name' => 'Falsch', 'key' => 'falsch'] + $common);
        T::check($result['status'] === 200 && (int) $one("SELECT COUNT(*) FROM cms_custom_fields WHERE field_key = 'falsch'") === 0, 'abgelehnt: ' . json_encode($bad), (string) $result['status']);
    }
    CustomFieldDefinitionRepository::getInstance()->forget();
    T::same(null, $one("SELECT parent_id FROM cms_custom_fields WHERE field_key = 't_text'"), 'parent_id bleibt leer');
});

foreach (['post' => 'posts', 'page' => 'pages'] as $kind => $table) {
    T::run("32 Typen am Inhalt ({$kind}): Speichern, Revision, Ausgabe, Suche", static function () use ($kind, $table, $site, $jar, $save, $one, $pdo, $valuesOf, $clearCache, &$types): void {
        $new = $site->request("/admin/{$table}?action=edit", $jar);
        T::check(str_contains($new['body'], '>eins' . "\n" . 'zwei</textarea>') && preg_match('/id="customField_t_color"[^>]*value="#00aa00"|id="customField_t_color"[^>]*value="#0A0"/', $new['body']) === 1, 'Standardwerte stehen im neuen Inhalt');
        T::check(str_contains($new['body'], 'Nur für die Redaktion') && str_contains($new['body'], 'admin-custom-fields'), 'Hinweis und Skript in der Karte');

        $base = ['title' => "Typentest {$kind}", 'slug' => "typentest-{$kind}", 'custom_fields_present' => '1'];
        $input = $expected = [];
        foreach ($types['cases'] as $type => [, $raw, $stored]) {
            $input['t_' . $type] = $raw;
            if ($stored !== null) {
                $expected['t_' . $type] = $stored;
            }
        }
        $result = $save($kind, 0, $base + ['custom_fields' => $input]);
        $id = (int) $one("SELECT id FROM cms_{$table} WHERE slug = ?", ["typentest-{$kind}"]);
        T::check($id > 0, 'angelegt', $result['status'] . ' ' . substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($result['body']))), 0, 600));
        $types[$kind] = $id;
        $stored = $valuesOf($table, $id);
        foreach ($expected as $key => $value) {
            T::same($value, $stored[$key] ?? null, 'gespeichert: ' . $key);
        }
        T::same([], array_values(array_diff(array_keys($stored), array_keys($expected))), 'Hinweis, Reiter und Akkordeon speichern nichts');
        $types['stored'] = $stored;

        $edit = $site->request("/admin/{$table}?action=edit&id={$id}", $jar)['body'];
        T::check(str_contains($edit, 'Zielbeitrag Nordstern') && str_contains($edit, 'Entwurf Südkreuz (Entwurf)') && str_contains($edit, 'Mara Muster'), 'Editor benennt die Ziele');
        T::check(!str_contains($edit, 'konto@privat.test') && !str_contains($edit, 'geheimer-login'), 'Editor zeigt weder E-Mail noch Anmeldenamen des Kontos');
        // Unverändert aus dem Formular gelesen und erneut gespeichert.
        $save($kind, $id, $base + ['custom_fields' => array_map(static fn (mixed $value): mixed => $value === true ? '1' : (is_float($value) ? str_replace('.', ',', (string) $value) : $value), $stored)]);
        T::same(true, $valuesOf($table, $id) == $stored, 'zweites Speichern ändert nichts');

        $save($kind, $id, $base + ['custom_fields' => ['t_text' => 'geändert'] + $input]);
        $revision = $one("SELECT custom_fields_json FROM cms_{$kind}_revisions WHERE {$kind}_id = ? AND custom_fields_json LIKE '%Textwertalpha%' ORDER BY id DESC LIMIT 1", [$id]);
        T::same(true, CustomFieldValueBag::fromJson($revision ?: null)->all() == $stored, 'Revision enthält alle Werte');
        $save($kind, $id, $base + ['custom_fields' => $input]);

        $pdo->exec("UPDATE cms_{$table} SET status = 'published', published_at = NOW() - INTERVAL 1 HOUR WHERE id = {$id}");
        $clearCache();
        $url = '/typentest-page';
        if ($kind === 'post') {
            preg_match('#href="([^"]*typentest-post[^"]*)"#', $site->request('/blog')['body'], $m);
            $url = (string) parse_url((string) ($m[1] ?? ''), PHP_URL_PATH);
        }
        $page = $site->request($url);
        T::same(200, $page['status'], 'Seite lädt: ' . $url);
        foreach ($types['cases'] as $type => [, , , $output]) {
            preg_match('/data-field="t_' . $type . '".*?(?=data-field="|<\/article>|<\/main>)/s', $page['body'], $m);
            if ($output !== null) {
                T::check(str_contains($m[0] ?? '', $output), 'Ausgabe: ' . $type, substr($m[0] ?? 'fehlt', 0, 500));
            } else {
                T::check(!isset($m[0]), 'keine Ausgabe: ' . $type);
            }
        }
        T::check(!str_contains($page['body'], 'Südkreuz') && !str_contains($page['body'], 'konto@privat.test') && !str_contains($page['body'], 'geheimer-login'), 'nicht öffentliches Ziel und Kontodaten erscheinen nicht');
        T::check(!str_contains($page['body'], 'youtube.com/embed') || str_contains($page['body'], 'cms-embed'), 'Einbettung wartet auf Zustimmung');
        T::check(preg_match('/data-field="[^"]*"[^>]*style=/', $page['body']) !== 1, 'keine Style-Attribute (CSP)');

        foreach ($types['cases'] as $type => [, , , , $word]) {
            if ($word !== null) {
                T::check(str_contains(CustomFieldService::getInstance()->searchText($one("SELECT custom_fields_json FROM cms_{$table} WHERE id = ?", [$id]), 'de', $kind), $word), 'Suchtext: ' . $type);
            }
        }
        T::check(str_contains($site->request('/search?q=Textwertalpha')['body'], "typentest-{$kind}"), 'Suche findet den Inhalt');
        T::check(!str_contains($site->request('/search?q=' . rawurlencode('Südkreuz'))['body'], "typentest-{$kind}"), 'Suche verrät keinen nicht öffentlichen Titel');
    });
}

T::run('32 Typen: Export und Import', static function () use ($pdo, $valuesOf, $one, &$types): void {
    CustomFieldDefinitionRepository::getInstance()->forget();
    $filter = ExchangeFilter::fromArray([]);
    $context = static fn (string $strategy, array $authors = []): ImportContext => new ImportContext($strategy, 1, false, $authors, '', ['upload_url' => '/uploads']);
    $groups = new CustomFieldGroupExchangeProvider();
    T::check(in_array($types['konto'], $groups->exchangeAuthorIds(), true), 'Konten aus Benutzerfeldern stehen für die Zuordnung bereit');
    $group = null;
    foreach ($groups->exportBatch($filter, 0, 50)->records as $record) {
        $record = json_decode((string) json_encode($record), true);
        $group = $record['name'] === 'Alle Typen' ? $record : $group;
    }
    T::same(32, count($group['fields'] ?? []), 'Definitionen exportiert');
    $before = $pdo->query("SELECT field_key, type, rules_json, options_json, settings_json FROM cms_custom_fields WHERE group_id = {$types['group']} ORDER BY sort_order, id")->fetchAll();
    CustomFieldDefinitionRepository::getInstance()->deleteGroup($types['group']);
    $created = $groups->import($group, $context('skip'));
    T::same('created', $created->status, 'Definitionen importiert', json_encode($created));
    $types['group'] = (int) $created->newId ?: (int) $one("SELECT id FROM cms_custom_field_groups WHERE name = 'Alle Typen'");
    T::same($before, $pdo->query("SELECT field_key, type, rules_json, options_json, settings_json FROM cms_custom_fields WHERE group_id = {$types['group']} ORDER BY sort_order, id")->fetchAll(), 'Definitionen unverändert, samt Angaben und Regeln');

    foreach (['post' => 'posts', 'page' => 'pages'] as $kind => $table) {
        $provider = new ContentRowExchangeProvider($kind);
        $row = null;
        foreach ($provider->exportBatch($filter, 0, 100)->records as $record) {
            $row = ($record['slug'] ?? '') === "typentest-{$kind}" ? $record : $row;
        }
        $exported = CustomFieldValueBag::fromJson($row['custom_fields_json'] ?? null)->all();
        T::same(['post:@zielbeitrag', 'table:@zieltabelle', ['category:@zielkategorie', 'tag:@zieltag'], ['user:' . $types['konto']]], [$exported['t_content'] ?? null, $exported['t_table'] ?? null, $exported['t_taxonomy'] ?? null, $exported['t_user'] ?? null], "{$kind}: Verweise im Paket über den Slug");
        $result = $provider->import($row, $context('rename', [$types['konto'] => 1]));
        $imported = $valuesOf($table, (int) $result->newId);
        T::same(array_diff_key($exported, ['t_user' => 1]), array_diff_key($imported, ['t_user' => 1]), "{$kind}: alle Werte importiert");
        T::same(['user:1'], $imported['t_user'] ?? null, "{$kind}: Benutzer zugeordnet");
        $links = CustomFieldReferences::getInstance()->links(['post:@zielbeitrag', 'post:@zielentwurf', 'post:@fehlt'], 'de');
        T::same([$types['ziel']], array_column($links, 'id'), 'importierte Verweise finden ihr Ziel');
        $result = $provider->import($row, $context('rename'));
        T::check(!isset($valuesOf($table, (int) $result->newId)['t_user']), "{$kind}: Benutzer ohne Zuordnung entfällt");
    }
});

T::run('Verweise: Suche im Editor', static function () use ($site, $jar, &$types): void {
    $edit = $site->request('/admin/posts?action=edit&id=' . $types['post'], $jar)['body'];
    preg_match('/id="customFieldsConfig">(.*?)<\/script>/s', $edit, $m);
    $config = json_decode($m[1] ?? '', true);
    $search = static fn (string $field, string $query, ?string $token = null, ?string $cookies = null): array => $site->request('/api/v1/admin/field-references?field=' . $field . '&q=' . rawurlencode($query), $cookies ?? $jar, null, ['X-CSRF-Token: ' . ($token ?? (string) ($config['referencesToken'] ?? ''))]);
    $hit = json_decode($search('t_content', 'nordst')['body'], true);
    T::same(['post:' . $types['ziel']], array_column($hit['items'] ?? [], 'ref'), 'Treffer nur aus den erlaubten Quellen');
    $draft = json_decode($search('t_relation', 'Südkreuz')['body'], true);
    T::same(['Entwurf Südkreuz (Entwurf)'], array_column($draft['items'] ?? [], 'label'), 'Entwürfe sind gekennzeichnet');
    $user = $search('t_user', 'Mara')['body'];
    T::check(str_contains($user, 'Mara Muster') && !str_contains($user, 'konto@') && !str_contains($user, 'geheimer-login'), 'Konten nur mit Anzeigenamen');
    T::same([], json_decode($search('t_user', 'konto@privat')['body'], true)['items'] ?? null, 'E-Mail-Adressen sind nicht durchsuchbar');
    T::same([403, 404], [$search('t_content', 'x', 'falsch')['status'], $search('t_text', 'x')['status']], 'ohne gültiges Token oder für andere Feldtypen keine Treffer');
    T::check(in_array($search('t_content', 'nordst', null, $site->dir . '/../kein-jar-' . bin2hex(random_bytes(3)))['status'], [401, 403], true), 'ohne Anmeldung kein Zugriff');
});

T::run('Orte und Bedingungen beim Speichern', static function () use ($site, $jar, $admin, $save, $one, $pdo, $valuesOf, $clearCache, &$types): void {
    $admin(['action' => 'save_group', 'id' => '0', 'name' => 'Nur Kategorie', 'targets' => ['post'], 'display' => 'after_content', 'is_active' => '1', 'locations' => ['categories' => ['category:' . $types['kategorie'], 'category:x; DROP'], 'roles' => []]]);
    $group = (int) $one("SELECT id FROM cms_custom_field_groups WHERE name = 'Nur Kategorie'");
    T::same('{"display":"after_content","locations":{"categories":["category:' . $types['kategorie'] . '"],"templates":[],"roles":[]}}', $one('SELECT settings_json FROM cms_custom_field_groups WHERE id = ?', [$group]), 'nur gültige Orte gespeichert');
    $common = ['action' => 'save_field', 'id' => '0', 'group_id' => (string) $group, 'type' => 'text', 'is_public' => '1', 'is_active' => '1'];
    $admin(['name' => 'Art', 'key' => 'o_art'] + $common);
    $admin(['name' => 'Detail', 'key' => 'o_detail', 'required' => '1', 'conditions' => ['match' => 'all', 'rules' => [['field' => 'o_art', 'op' => 'equals', 'value' => 'lang'], ['field' => '', 'op' => 'equals', 'value' => '']]]] + $common);
    $base = ['title' => 'Ortstest', 'slug' => 'ortstest', 'custom_fields_present' => '1', 'status' => 'pending'];
    $values = static fn (string $art, string $detail): array => ['custom_fields' => ['o_art' => $art, 'o_detail' => $detail, 'produkt_version' => 'Pflicht der anderen Gruppe']];

    $first = $save('post', 0, ['category_id' => (string) $types['kategorie']] + $base + $values('kurz', ''));
    $id = (int) $one("SELECT id FROM cms_posts WHERE slug = 'ortstest'");
    T::check($id > 0, 'ausgeblendetes Pflichtfeld verhindert das Einreichen nicht', (string) $first['status']);
    $rejected = $save('post', $id, ['category_id' => (string) $types['kategorie']] + $base + $values('lang', ''));
    T::check(str_contains($rejected['body'], 'Bitte das Pflichtfeld „Detail“ ausfüllen.'), 'eingeblendet ist es Pflicht');
    $save('post', $id, ['category_id' => (string) $types['kategorie']] + $base + $values('lang', 'Detailwert Heidekraut'));
    T::same(['o_art' => 'lang', 'o_detail' => 'Detailwert Heidekraut'], array_intersect_key($valuesOf('posts', $id), ['o_art' => 1, 'o_detail' => 1]), 'mit Wert gespeichert');
    $save('post', $id, ['category_id' => (string) $types['kategorie']] + $base + $values('kurz', 'untergeschoben'));
    T::same('Detailwert Heidekraut', $valuesOf('posts', $id)['o_detail'] ?? null, 'ausgeblendetes Feld behält seinen Wert, eine untergeschobene Eingabe zählt nicht');

    $show = static function () use ($site, $pdo, $id, $clearCache): string {
        $pdo->exec("UPDATE cms_posts SET status = 'published', published_at = NOW() - INTERVAL 1 HOUR WHERE id = {$id}");
        $clearCache();
        preg_match('#href="([^"]*/ortstest[^"]*)"#', $site->request('/blog')['body'], $m);

        return $site->request((string) parse_url((string) ($m[1] ?? '/fehlt'), PHP_URL_PATH))['body'];
    };
    $body = $show();
    T::check(str_contains($body, 'data-field="o_art"') && !str_contains($body, 'Heidekraut'), 'Website zeigt nur das sichtbare Feld');
    $pdo->exec("UPDATE cms_posts SET category_id = NULL WHERE id = {$id}");
    $pdo->exec("DELETE FROM cms_post_category_rel WHERE post_id = {$id}");
    T::check(!str_contains($show(), 'data-field="o_art"'), 'in anderer Kategorie keine Ausgabe');
    $save('post', $id, ['category_id' => '0'] + $base + $values('geändert', 'x'));
    T::same('kurz', $valuesOf('posts', $id)['o_art'] ?? null, 'Gruppe passt nicht: Werte bleiben unberührt');
    $pdo->exec("INSERT INTO cms_post_category_rel (post_id, category_id) VALUES ({$id}, {$types['kategorie']})");
    T::check(str_contains($show(), 'data-field="o_art"'), 'weitere Kategorie genügt');

    $admin(['action' => 'save_group', 'id' => (string) $group, 'name' => 'Nur Kategorie', 'targets' => ['post'], 'is_active' => '1', 'locations' => ['roles' => ['editor']]]);
    T::check(!str_contains($site->request('/admin/posts?action=edit&id=' . $id, $jar)['body'], 'customField_o_art'), 'andere Rolle: Gruppe fehlt im Editor');
    CustomFieldDefinitionRepository::getInstance()->forget();
    T::same([false, true], [in_array($group, array_column(CustomFieldService::getInstance()->editorGroups('post', 'admin'), 'id'), true), in_array($group, array_column(CustomFieldService::getInstance()->editorGroups('post', 'editor'), 'id'), true)], 'Rolle filtert die Gruppen');
    CustomFieldDefinitionRepository::getInstance()->deleteGroup($group);
    CustomFieldDefinitionRepository::getInstance()->deleteGroup($types['group']);
});
