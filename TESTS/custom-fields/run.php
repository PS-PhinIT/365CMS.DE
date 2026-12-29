<?php
/**
 * Eigene Felder für Beiträge und Seiten (4.4.0, V44-01): Typen, Prüfung, Speicherformat, Definitionen und die Abnahme von Welle 1
 * „ein Page-/Post-Feld bleibt bei Speichern, Revision, Export, Import, Suche, Trash und Restore erhalten“.
 *
 * Teil 1 (immer): CustomFieldTypes, CustomFieldValidator (Angriffs- und Grenzwerte), CustomFieldValueBag.
 * Dazu `conditions.php` (V44-09): bedingte Anzeige mit denselben Fällen in PHP und im Browser-Skript (Node.js).
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation (`lib/LiveSite`). Bedienung per HTTP (Admin-Seite,
 * Editor, Autosave, Wiederherstellen, Ausgabe, Suche, Papierkorb), Export und Import über die Provider in diesem Prozess.
 * `field-types.php` (V44-09): alle 32 Typen durch Speichern, Revision, Export, Import und Suche, dazu Orte, Bedingungen und Verweise.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/custom-fields/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$site = LiveSite::configured() ? LiveSite::start('cfields') : null;
define('ABSPATH', $site !== null ? $site->dir . '/' : dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://example.test');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
if ($site !== null) {
    define('DB_HOST', (string) getenv('CMS_TEST_DB_HOST'));
    define('DB_NAME', $site->dbName);
    define('DB_USER', (string) getenv('CMS_TEST_DB_USER'));
    define('DB_PASS', (string) getenv('CMS_TEST_DB_PASS'));
    define('DB_CHARSET', 'utf8mb4');
    define('DB_PREFIX', 'cms_');
}

spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});
require_once ABSPATH . 'assets/htmlpurifier/HTMLPurifier.auto.php';
require_once ABSPATH . 'includes/functions/translation.php';
require_once ABSPATH . 'includes/functions/sponsored-content.php';
require_once ABSPATH . 'includes/functions/escaping.php';
require_once ABSPATH . 'includes/functions/options-runtime.php';
require_once ABSPATH . 'includes/functions/custom-fields.php';

use CMS\Services\Content\CustomFields\CustomFieldDefinition;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\Content\CustomFields\CustomFieldValidator;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;

T::$verbose = in_array('-v', $argv ?? [], true);

$field = static fn (string $type, array $extra = []): CustomFieldDefinition => new CustomFieldDefinition(...($extra + ['id' => 1, 'groupId' => 1, 'key' => 'feld', 'name' => 'Feld', 'type' => $type]));
$value = static fn (CustomFieldDefinition $definition, mixed $raw): mixed => CustomFieldValidator::normalize($definition, $raw)['value'];
$rejected = static function (CustomFieldDefinition $definition, mixed $raw): bool {
    $result = CustomFieldValidator::normalize($definition, $raw);

    return $result['value'] === null && is_string($result['error']);
};

// ───────────────────────────── Teil 1 ─────────────────────────────

T::run('Typen: feste Liste im Code', static function () use ($field, $rejected): void {
    T::same([
        'text', 'textarea', 'richtext', 'email', 'phone', 'url', 'number', 'range', 'date', 'time', 'datetime', 'boolean', 'select', 'multiselect', 'radio', 'button_group',
        'color', 'icon', 'image', 'gallery', 'file', 'embed', 'content', 'page_link', 'relation', 'taxonomy', 'user', 'form', 'table', 'message', 'tab', 'accordion',
    ], CustomFieldTypes::all(), 'genau 32 Typen');
    T::check(!CustomFieldTypes::isValid('CMS\\Database') && !CustomFieldTypes::isValid('phpinfo'), 'Klassen- und Funktionsnamen sind keine Typen');
    T::check($rejected($field('system'), 'id'), 'unbekannter Typ aus der Datenbank: kein Wert');
});

T::run('Prüfung: Text und Zahl', static function () use ($field, $value, $rejected): void {
    T::same('a b', $value($field('text'), "  a\n\0b  "), 'einzeilig: Steuerzeichen und Umbrüche entfernt');
    T::same("a\nb", $value($field('textarea'), "a\r\nb"), 'mehrzeilig: Umbruch bleibt');
    T::same(null, $value($field('text'), '   '), 'nur Leerzeichen = leer');
    T::check($rejected($field('text', ['maxLength' => 3]), 'abcd') && $value($field('text', ['maxLength' => 3]), 'äöü') === 'äöü', 'Höchstlänge in Zeichen, nicht Bytes');
    T::check($rejected($field('text'), "\xC3\x28") && $rejected($field('text'), ['a']), 'ungültiges UTF-8 und Arrays abgelehnt');
    T::same([12, 1.5, -3, 0], [$value($field('number'), '12'), $value($field('number'), '1,5'), $value($field('number'), '-3.0'), $value($field('number'), '0')], 'Zahlen mit Komma oder Punkt, 0 ist ein Wert');
    foreach (['1e9', '0x1A', '1.000,5', 'NaN', '12abc'] as $bad) {
        T::check($rejected($field('number'), $bad), 'keine Zahl: ' . $bad);
    }
    T::check($rejected($field('number', ['min' => 1.0]), '0') && $rejected($field('number', ['max' => 5.0]), '6') && $value($field('number', ['min' => 1.0, 'max' => 5.0]), '5') === 5, 'Mindest- und Höchstwert');
    T::same([true, null, null], [$value($field('boolean'), '1'), $value($field('boolean'), '0'), $value($field('boolean'), 'nein')], 'Ja/Nein');
});

T::run('Prüfung: Datum, Adressen, Auswahl', static function () use ($field, $value, $rejected): void {
    T::same('2028-02-29', $value($field('date'), '2028-02-29'), 'Schalttag');
    T::check($rejected($field('date'), '2027-02-29') && $rejected($field('date'), '01.02.2027') && $rejected($field('date'), "2027-01-01\n<b>"), 'ungültige Datumswerte');
    foreach (['javascript:alert(1)', 'JaVaScRiPt://x.de/%0aalert(1)', 'data:text/html,x', '//evil.test/x', 'ftp://a.de/x', '/lokal', 'https://a.de/"onmouseover=', 'https://a.de/<b>'] as $bad) {
        T::check($rejected($field('url'), $bad), 'Webadresse abgelehnt: ' . $bad);
    }
    T::same('https://a.de/x?y=1&z=2#t', $value($field('url'), 'https://a.de/x?y=1&z=2#t'), 'gültige Webadresse');
    foreach (['javascript:alert(1)', '//evil.test/x.png', '/uploads/../config.php', '/a b.png', '/x"onerror=alert(1)', '/\\evil.test/x', 'data:image/svg+xml,x'] as $bad) {
        T::check($rejected($field('image'), $bad), 'Bildadresse abgelehnt: ' . $bad);
    }
    T::same(['/uploads/a/b.jpg', '/uploads/a.jpg', 'https://cdn.test/x.png'], [$value($field('image'), 'uploads/a/b.jpg'), $value($field('image'), '/uploads/a.jpg'), $value($field('image'), 'https://cdn.test/x.png')], 'gültige Bildadressen');
    T::check($rejected($field('email'), 'a@b') && $rejected($field('email'), "a@b.de\nBcc: x@y.de") && $value($field('email'), 'a@b.de') === 'a@b.de', 'E-Mail-Adresse');
    $options = ['options' => ['1' => 'Eins', 'b' => 'B', 'c' => 'C']];
    T::check($value($field('select', $options), '1') === '1' && $rejected($field('select', $options), 'Eins') && $rejected($field('select', $options), 'x'), 'Auswahl nur mit hinterlegtem Wert');
    T::same(['1', 'c'], $value($field('multiselect', $options), ['c', '', '1', 'c']), 'Mehrfachauswahl: ohne Doppelte, Reihenfolge der Definition, Werte als Text');
    T::check($rejected($field('multiselect', $options), ['1', 'x']) && $rejected($field('multiselect', $options), [['1']]) && $value($field('multiselect', $options), ['']) === null, 'Mehrfachauswahl: Fremdwerte abgelehnt, leer = kein Wert');
});

T::run('Prüfung: formatierter Text (XSS)', static function () use ($field, $value, $rejected): void {
    foreach (['<script>alert(1)</script>', '<img src=x onerror=alert(1)>', '<svg onload=alert(1)>', '<a href="javascript:alert(1)">x</a>', '<iframe src="https://evil.test"></iframe>', '<p style="background:url(javascript:alert(1))">x</p>', '<p onclick="alert(1)">x</p>'] as $attack) {
        $html = (string) $value($field('richtext'), '<p>ok</p>' . $attack);
        T::check(str_contains($html, 'ok') && preg_match('/<script|onerror|onload|onclick|javascript:|<iframe|<svg/i', $html) !== 1, 'bereinigt: ' . $attack, $html);
    }
    $limited = $field('richtext', ['maxLength' => 5]);
    $stored = $value($limited, '<p>a&b&c</p>');
    T::check(is_string($stored) && $value($limited, $stored) === $stored, 'Höchstlänge zählt ohne Tags und Entities: der bereinigte Wert bleibt beim Lesen gültig', var_export($stored, true));
    T::check($rejected($limited, '<p>abcdef</p>'), 'zu langer Text abgelehnt');
});

T::run('Speicherformat', static function (): void {
    $bag = CustomFieldValueBag::fromJson(null);
    T::same(null, $bag->toJson(), 'ohne Werte: NULL statt leerem Objekt');
    $bag->set('b', 'ü/"');
    $bag->set('a', ['x', 'y']);
    $bag->set('Ungültig', 'x');
    $bag->set('c', [['x']]);
    T::same('{"v":1,"fields":{"a":["x","y"],"b":"ü/\""}}', $bag->toJson(), 'kanonisch sortiert, ungültige Schlüssel und Strukturen verworfen');
    T::same(true, $bag->all() == CustomFieldValueBag::fromJson($bag->toJson())->all(), 'Rundreise');
    foreach (['{"v":2,"fields":{"a":"x"}}', '{kaputt', '[]', '"x"'] as $json) {
        $broken = CustomFieldValueBag::fromJson($json);
        T::check(!$broken->readable() && $broken->all() === [], 'nicht lesbar: ' . $json);
    }
});

require __DIR__ . '/conditions.php';

if ($site === null) {
    T::info('Teil 2 ' . LiveSite::skipNotice());
    T::finish();
}

// ───────────────────────────── Teil 2: Abnahme an einer Installation ─────────────────────────────

$pdo = $site->pdo();
$one = static fn (string $sql, array $params = []): mixed => (static function () use ($pdo, $sql, $params): mixed {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchColumn();
})();
$jar = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
T::check($jar !== null, 'Anmeldung als Administrator');
if ($jar === null) {
    T::finish();
}
$clearCache = static function () use ($site): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site->dir . '/cache', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && !str_starts_with($file->getFilename(), 'platform_ok_')) {
            @unlink($file->getPathname());
        }
    }
};
$admin = static function (array $post) use ($site, $jar): array {
    $form = $site->request('/admin/custom-fields?action=group', $jar);

    return $site->request('/admin/custom-fields', $jar, ['csrf_token' => LiveSite::csrfToken($form['body'], 'name="name"') ?: LiveSite::csrfToken($form['body'], 'admin-custom-fields-page')] + $post);
};
$content = static fn (string $text): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE);
$save = static function (string $type, int $id, array $post) use ($site, $jar, $content): array {
    $path = $type === 'post' ? '/admin/posts' : '/admin/pages';
    $url = $path . '?action=edit' . ($id > 0 ? '&id=' . $id : '');
    $form = $site->request($url, $jar);
    $action = $type === 'post' ? ['_action' => 'save'] : ['action' => 'save'];
    preg_match('/<form[^>]*id="' . $type . 'Form".*?name="csrf_token" value="([^"]+)"/s', $form['body'], $m);

    return $site->request($url, $jar, ['csrf_token' => $m[1] ?? LiveSite::csrfToken($form['body'])] + $action + $post + ['id' => (string) $id, 'editor_locale' => 'de', 'status' => 'draft', 'content' => $content('Inhalt')]);
};
$valuesOf = static fn (string $table, int $id): array => CustomFieldValueBag::fromJson($one("SELECT custom_fields_json FROM cms_{$table} WHERE id = ?", [$id]) ?: null)->all();
$state = [];

T::run('Admin: Feldgruppe und Felder anlegen', static function () use ($site, $jar, $admin, $pdo, $one, &$state): void {
    T::check(str_contains($site->request('/admin/custom-fields', $jar)['body'], 'Noch keine Feldgruppen'), 'leere Liste');
    $bad = $admin(['action' => 'save_group', 'id' => '0', 'name' => 'Ohne Ziel']);
    T::check($bad['status'] === 200 && str_contains($bad['body'], 'mindestens einen Inhaltstyp') && str_contains($bad['body'], 'value="Ohne Ziel"'), 'abgelehnt: Meldung und Eingaben bleiben');
    $result = $admin(['action' => 'save_group', 'id' => '0', 'name' => 'Produkt <b>', 'targets' => ['post', 'page', 'user'], 'display' => 'after_content', 'is_active' => '1']);
    T::same(303, $result['status'], 'Gruppe angelegt', substr(strip_tags($result['body']), 0, 400));
    $group = $pdo->query('SELECT * FROM cms_custom_field_groups')->fetch();
    $state['group'] = (int) ($group['id'] ?? 0);
    T::same('["post","page"]', $group['target_types_json'] ?? null, 'nur bekannte Inhaltstypen');

    $common = ['action' => 'save_field', 'id' => '0', 'group_id' => (string) $state['group'], 'is_public' => '1', 'is_exportable' => '1', 'is_active' => '1'];
    foreach ([
        ['name' => 'Version', 'key' => 'produkt_version', 'type' => 'text', 'required' => '1', 'is_searchable' => '1', 'max_length' => '40'],
        ['name' => 'Interne Notiz', 'key' => 'interne_notiz', 'type' => 'textarea', 'is_public' => '', 'is_searchable' => '1', 'is_exportable' => ''],
        ['name' => 'Plattform', 'key' => 'plattform', 'type' => 'multiselect', 'options' => "win|Windows\nlin|Linux\n1|Eins", 'is_searchable' => '1'],
        ['name' => 'Bild', 'key' => 'bild', 'type' => 'image'],
        ['name' => 'Geprüft', 'type' => 'boolean', 'required' => '1'],
        ['name' => 'Beschreibung', 'key' => 'beschreibung', 'type' => 'richtext'],
    ] as $definition) {
        $result = $admin($definition + $common);
        T::same(303, $result['status'], 'Feld angelegt: ' . $definition['name'], substr(strip_tags($result['body']), 0, 600));
    }
    T::same('geprueft', $one("SELECT field_key FROM cms_custom_fields WHERE name = 'Geprüft'"), 'Schlüssel aus der Bezeichnung');
    T::same(null, $one("SELECT rules_json FROM cms_custom_fields WHERE name = 'Geprüft'"), 'Ja/Nein kann kein Pflichtfeld sein');
    foreach (['title' => 'reserviert', 'title_en' => 'reserviert', 'produkt_version' => 'bereits vergeben', '1x' => 'Kleinbuchstaben'] as $key => $message) {
        $result = $admin(['name' => 'X', 'key' => $key, 'type' => 'text'] + $common);
        T::check($result['status'] === 200 && str_contains($result['body'], $message), "Schlüssel {$key} abgelehnt");
    }
    $fieldId = (int) $one("SELECT id FROM cms_custom_fields WHERE field_key = 'produkt_version'");
    $admin(['id' => (string) $fieldId, 'name' => 'Produktversion', 'key' => 'anders', 'type' => 'number', 'required' => '1', 'is_searchable' => '1'] + $common);
    T::same(['produkt_version', 'text', 'Produktversion'], array_values($pdo->query("SELECT field_key, type, name FROM cms_custom_fields WHERE id = {$fieldId}")->fetch()), 'Schlüssel und Typ bleiben, Bezeichnung änderbar');
    $list = $site->request('/admin/custom-fields?action=group&id=' . $state['group'], $jar);
    T::check(str_contains($list['body'], 'Produkt &lt;b&gt;') && !str_contains($list['body'], 'Produkt <b>'), 'Namen escaped');
    T::same(200, $site->request('/admin/custom-fields?action=field&id=' . $fieldId, $jar)['status'], 'Feldansicht lädt');
    T::check((int) $one("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'custom_field.create'") === 6, 'Audit-Einträge');
    $denied = $site->request('/admin/custom-fields', $jar, ['csrf_token' => 'falsch', 'action' => 'delete_group', 'id' => (string) $state['group']]);
    T::check((int) $one('SELECT COUNT(*) FROM cms_custom_field_groups') === 1, 'ohne gültiges CSRF-Token keine Änderung', (string) $denied['status']);
    $site->createUser('redaktion', 'Redaktion-2026!x', 'editor');
    $editor = $site->login('redaktion', 'Redaktion-2026!x');
    $page = $site->request('/admin/custom-fields', $editor);
    T::check(in_array($page['status'], [302, 303, 403], true) && !str_contains($page['body'], 'Produkt'), 'ohne Administratorrolle kein Zugriff', (string) $page['status']);
});

foreach (['post' => 'posts', 'page' => 'pages'] as $type => $table) {
    T::run("Abnahme {$type}: Speichern, Revision, Ausgabe, Suche, Papierkorb", static function () use ($type, $table, $site, $jar, $save, $valuesOf, $one, $pdo, $content, $clearCache, &$state): void {
        $form = $site->request("/admin/{$table}?action=edit", $jar);
        T::check(str_contains($form['body'], 'name="custom_fields[produkt_version]"') && str_contains($form['body'], 'name="custom_fields[plattform][]"') && str_contains($form['body'], 'name="custom_fields_present"'), 'Karte im Editor');
        $base = ['title' => "Feldtest {$type}", 'slug' => "feldtest-{$type}", 'custom_fields_present' => '1'];
        $values = [
            'produkt_version' => 'Zirkonium 12.4 <script>', 'interne_notiz' => 'Geheimnotiz Quarzbrunnen', 'plattform' => ['', 'lin', '1'],
            'bild' => '/uploads/feldbild.jpg', 'geprueft' => '1', 'beschreibung' => '<p>Text <strong>fett</strong></p><script>alert(7)</script>',
        ];
        $result = $save($type, 0, $base + ['custom_fields' => $values]);
        $id = (int) $one("SELECT id FROM cms_{$table} WHERE slug = ?", ["feldtest-{$type}"]);
        $state[$type] = $id;
        T::check($id > 0, 'Inhalt angelegt', $result['status'] . ' ' . substr(strip_tags($result['body']), 0, 500));
        $stored = $valuesOf($table, $id);
        T::same(['1', 'lin'], array_values(array_intersect(['1', 'lin'], $stored['plattform'] ?? [])), 'Mehrfachauswahl gespeichert');
        T::same(['Zirkonium 12.4 <script>', 'Geheimnotiz Quarzbrunnen', '/uploads/feldbild.jpg', true], [$stored['produkt_version'] ?? null, $stored['interne_notiz'] ?? null, $stored['bild'] ?? null, $stored['geprueft'] ?? null], 'Werte gespeichert');
        T::check(!str_contains((string) ($stored['beschreibung'] ?? 'alert'), 'alert') && str_contains((string) $stored['beschreibung'], '<strong>fett</strong>'), 'formatierter Text bereinigt');
        $edit = $site->request("/admin/{$table}?action=edit&id={$id}", $jar);
        T::check(str_contains($edit['body'], 'value="Zirkonium 12.4 &lt;script&gt;"') && !str_contains($edit['body'], 'Zirkonium 12.4 <script>'), 'Editor zeigt den Wert escaped');

        // Ungültige Eingabe: nichts gespeichert, Rohwert bleibt im Formular.
        $bad = $save($type, $id, $base + ['custom_fields' => ['bild' => 'javascript:alert(1)', 'produkt_version' => 'Rohwert bleibt'] + $values]);
        T::same($stored, $valuesOf($table, $id), 'ungültige Bildadresse: gespeicherte Werte unverändert');
        T::check(str_contains($bad['body'], 'Rohwert bleibt'), 'abgelehnte Eingaben bleiben im Formular', $bad['status'] . ' ' . $bad['location']);

        // Ohne Kennzeichen (alte Formulare, Plugins) bleiben die Werte.
        $save($type, $id, ['title' => "Feldtest {$type}", 'slug' => "feldtest-{$type}"]);
        T::same($stored, $valuesOf($table, $id), 'Speichern ohne die Karte lässt die Werte unberührt');

        // Pflichtfeld: Entwurf ja, Veröffentlichen nein.
        $save($type, $id, $base + ['custom_fields' => ['produkt_version' => ''] + $values]);
        T::check(!isset($valuesOf($table, $id)['produkt_version']), 'Entwurf ohne Pflichtwert möglich');
        $publish = $save($type, $id, ['status' => $type === 'post' ? 'pending' : 'published'] + $base + ['custom_fields' => ['produkt_version' => ''] + $values]);
        T::same('draft', $one("SELECT status FROM cms_{$table} WHERE id = ?", [$id]), 'Einreichen bzw. Veröffentlichen ohne Pflichtwert abgelehnt');
        T::check(str_contains($publish['body'], 'Bitte das Pflichtfeld „Produktversion“ ausfüllen.'), 'Meldung nennt das Feld', $publish['status'] . ' ' . $publish['location']);

        // Revision: der vollständige Stand liegt vor und lässt sich wiederherstellen.
        $revisionTable = "{$type}_revisions";
        $revision = $pdo->query("SELECT id, custom_fields_json FROM cms_{$revisionTable} WHERE {$type}_id = {$id} AND custom_fields_json LIKE '%Zirkonium%' ORDER BY id DESC LIMIT 1")->fetch();
        T::same($stored, CustomFieldValueBag::fromJson($revision['custom_fields_json'] ?? null)->all(), 'Revision enthält alle Werte');
        if ($type === 'post') {
            $token = json_decode($site->request('/admin/post-editor-api?action=token', $jar)['body'], true)['token'] ?? '';
            $restore = $site->request('/admin/post-editor-api', $jar, ['action' => 'restore', 'csrf_token' => $token, 'post_id' => (string) $id, 'revision_id' => (string) ($revision['id'] ?? 0)]);
            T::same($stored, $valuesOf($table, $id), 'Wiederherstellen setzt die Werte zurück', $restore['status'] . ' ' . substr($restore['body'], 0, 300));
            $count = (int) $one("SELECT COUNT(*) FROM cms_post_revisions WHERE post_id = ?", [$id]);
            $token = json_decode($site->request('/admin/post-editor-api?action=token', $jar)['body'], true)['token'] ?? '';
            $auto = $site->request('/admin/post-editor-api', $jar, ['action' => 'autosave', 'csrf_token' => $token, 'post_id' => (string) $id, 'editor_locale' => 'de', 'status' => 'draft', 'content' => $content('Inhalt')] + $base + ['custom_fields' => ['bild' => 'javas', 'produkt_version' => 'Zirkonium Auto'] + $values]);
            T::same(['Zirkonium Auto', '/uploads/feldbild.jpg'], [$valuesOf($table, $id)['produkt_version'] ?? null, $valuesOf($table, $id)['bild'] ?? null], 'Autosave: Gültiges übernommen, halb Getipptes übersprungen', $auto['status'] . ' ' . substr($auto['body'], 0, 300));
            T::check((int) $one("SELECT COUNT(*) FROM cms_post_revisions WHERE post_id = ?", [$id]) >= $count, 'Revisionen bleiben');
        }
        $save($type, $id, $base + ['custom_fields' => $values]);
        T::same($stored, $valuesOf($table, $id), 'erneut gespeichert');

        // Öffentliche Ausgabe (die Veröffentlichungs-Checkliste ist nicht Gegenstand dieser Suite).
        $pdo->exec("UPDATE cms_{$table} SET status = 'published', published_at = NOW() - INTERVAL 1 HOUR WHERE id = {$id}");
        $clearCache();
        $url = $type === 'page' ? '/feldtest-page' : '';
        if ($url === '') {
            preg_match('#href="([^"]*feldtest-post[^"]*)"#', $site->request('/blog')['body'], $m);
            $url = (string) parse_url((string) ($m[1] ?? ''), PHP_URL_PATH);
        }
        $page = $site->request($url);
        T::same(200, $page['status'], 'Seite lädt: ' . $url);
        T::check(str_contains($page['body'], '<dl class="cms-custom-fields">') && str_contains($page['body'], '<dd>Zirkonium 12.4 &lt;script&gt;</dd>') && str_contains($page['body'], 'Linux, Eins'), 'Ausgabe unter dem Inhalt, escaped, mit Bezeichnungen');
        T::check(!str_contains($page['body'], 'Quarzbrunnen') && !str_contains($page['body'], 'Interne Notiz'), 'internes Feld nie öffentlich');
        T::check(!str_contains($page['body'], 'custom_fields_json') && !str_contains($page['body'], 'alert(7)'), 'kein Rohformat, kein Skript');

        // Suche ohne Index.
        $hit = $site->request('/search?q=Zirkonium');
        T::check(str_contains($hit['body'], "feldtest-{$type}"), 'Suche findet das öffentliche Feld', (string) $hit['status']);
        T::check(!str_contains($site->request('/search?q=Quarzbrunnen')['body'], "feldtest-{$type}"), 'Suche findet das interne Feld nicht');
        T::check(!str_contains($site->request('/search?q=interne_notiz')['body'], "feldtest-{$type}"), 'Suche findet keine Feldschlüssel');

        // Papierkorb und zurück.
        $list = $site->request("/admin/{$table}", $jar);
        $key = $type === 'post' ? '_action' : 'action';
        $trash = $site->request("/admin/{$table}", $jar, ['csrf_token' => LiveSite::csrfToken($list['body'], 'page-body') ?: LiveSite::csrfToken($list['body']), $key => 'trash', 'action' => 'trash', 'id' => (string) $id]);
        T::same('trash', $one("SELECT status FROM cms_{$table} WHERE id = ?", [$id]), 'im Papierkorb', $trash['status'] . ' ' . $trash['location']);
        T::same($stored, $valuesOf($table, $id), 'Werte im Papierkorb erhalten');
        T::check(!str_contains($site->request('/search?q=Zirkonium')['body'], "feldtest-{$type}"), 'Suche zeigt nichts aus dem Papierkorb');
        $list = $site->request("/admin/{$table}?status=trash", $jar);
        $site->request("/admin/{$table}", $jar, ['csrf_token' => LiveSite::csrfToken($list['body'], 'page-body') ?: LiveSite::csrfToken($list['body']), $key => 'restore', 'action' => 'restore', 'id' => (string) $id]);
        T::check($one("SELECT status FROM cms_{$table} WHERE id = ?", [$id]) !== 'trash' && $valuesOf($table, $id) === $stored, 'wiederhergestellt mit allen Werten');
        $state["{$type}_values"] = $stored;
    });
}

T::run('Suchindex und Medienverwendung', static function () use ($pdo, &$state): void {
    CustomFieldDefinitionRepository::getInstance()->forget();
    foreach (['post' => \CMS\Services\Search\PostSearchProvider::class, 'page' => \CMS\Services\Search\PageSearchProvider::class] as $type => $class) {
        $pdo->exec("UPDATE cms_{$type}s SET status = 'published', published_at = NOW() - INTERVAL 1 HOUR WHERE id = " . (int) $state[$type]);
        $document = (new $class())->document((int) $state[$type], 'de');
        $text = $document !== null ? (string) json_encode($document, JSON_UNESCAPED_UNICODE) : '';
        T::check(str_contains($text, 'Zirkonium') && str_contains($text, 'Linux, Eins') && !str_contains($text, 'Quarzbrunnen'), "{$type}: öffentliche Felder im Index, interne nicht", substr($text, 0, 400));
    }
    $ref = new ReflectionClass(\CMS\Services\Media\MediaReferenceRewriter::class);
    foreach (['posts', 'pages', 'post_revisions', 'page_revisions'] as $table) {
        T::check(in_array('custom_fields_json', $ref->getConstant('TARGETS')[$table]['columns'] ?? [], true), "Umbenennen von Medien schreibt {$table} um");
    }
});

T::run('Export und Import', static function () use ($pdo, $valuesOf, $one, &$state): void {
    $filter = CMS\Services\ContentTypes\ExchangeFilter::fromArray([]);
    $context = static fn (string $strategy): CMS\Services\ContentTypes\ImportContext => new CMS\Services\ContentTypes\ImportContext($strategy, 1, false, [], '', ['upload_url' => '/uploads']);
    $groups = new CMS\Services\Exchange\CustomFieldGroupExchangeProvider();
    $record = json_decode((string) json_encode($groups->exportBatch($filter, 0, 50)->records[0] ?? null), true);
    T::same(6, count($record['fields'] ?? []), 'Definitionen exportiert');
    $rows = [];
    foreach (['post', 'page'] as $type) {
        foreach ((new CMS\Services\Exchange\ContentRowExchangeProvider($type))->exportBatch($filter, 0, 100)->records as $row) {
            if (($row['slug'] ?? '') === "feldtest-{$type}") {
                $rows[$type] = $row;
            }
        }
        T::check(str_contains((string) ($rows[$type]['custom_fields_json'] ?? ''), 'Zirkonium') && !str_contains((string) $rows[$type]['custom_fields_json'], 'Quarzbrunnen'), "{$type}: exportierbare Werte im Paket, andere nicht");
    }

    $repository = CustomFieldDefinitionRepository::getInstance();
    T::same('skipped', $groups->import($record, $context('skip'))->status, 'vorhandene Gruppe: überspringen');
    $record['name'] = 'Produktdaten';
    T::same('updated', $groups->import($record, $context('overwrite'))->status, 'überschreiben');
    T::same(['Produktdaten', 6], [$repository->group((int) $state['group'])['name'], count($repository->fields())], 'Gruppe aktualisiert, keine doppelten Felder');
    $hostile = ['name' => 'Fremd', 'slug' => 'fremd', 'targets' => ['post'], 'is_active' => true, 'fields' => [
        ['key' => 'produkt_version', 'name' => 'Übernahme', 'type' => 'text'], ['key' => 'title', 'name' => 'T', 'type' => 'text'], ['key' => 'x1', 'name' => 'X', 'type' => 'phpinfo'],
        'kaputt', ['key' => 'gut', 'name' => 'Gut', 'type' => 'select', 'options' => [['value' => 'a', 'label' => 'A']], 'is_active' => true, 'is_public' => true],
    ]];
    $result = $groups->import($hostile, $context('skip'));
    T::same(['created', 'Produktversion'], [$result->status, $repository->fields()['produkt_version']->name], 'fremdes Paket übernimmt keine vergebenen Schlüssel');
    T::check(isset($repository->fields()['gut']) && !isset($repository->fields()['title']) && !isset($repository->fields()['x1']), 'nur gültige Felder angelegt');

    foreach ($rows as $type => $row) {
        $provider = new CMS\Services\Exchange\ContentRowExchangeProvider($type);
        $expected = array_diff_key($state["{$type}_values"], ['interne_notiz' => 1]);
        $pdo->exec("UPDATE cms_{$type}s SET custom_fields_json = '{\"v\":1,\"fields\":{\"interne_notiz\":\"bleibt\",\"verwaist\":\"auch\"}}' WHERE id = " . (int) $state[$type]);
        $provider->import($row, $context('overwrite'));
        T::same(true, $valuesOf("{$type}s", (int) $state[$type]) == $expected + ['interne_notiz' => 'bleibt', 'verwaist' => 'auch'], "{$type}: überschreiben setzt die Werte, Felder außerhalb des Pakets bleiben");
        $row['custom_fields_json'] = '{"v":1,"fields":{"bild":"javascript:alert(1)","beschreibung":"<p>x</p><script>alert(1)</script>","produkt_version":"Import"}}';
        $created = $provider->import($row, $context('rename'));
        $new = $valuesOf("{$type}s", (int) $created->newId);
        T::same(['beschreibung' => '<p>x</p>', 'produkt_version' => 'Import'], $new, "{$type}: importierte Werte geprüft und bereinigt");
    }
});

T::run('Theme-Helfer', static function () use ($one, &$state): void {
    $row = ['custom_fields_json' => '{"v":1,"fields":{"produkt_version":"<b>1</b>","interne_notiz":"geheim","plattform":["lin"],"gut":"a","unbekannt":"x"}}'];
    T::same(['<b>1</b>', null, 'Standard', null], [cms_custom_field($row, 'produkt_version'), cms_custom_field($row, 'interne_notiz'), cms_custom_field($row, 'bild', 'Standard'), cms_custom_field($row, 'unbekannt')], 'cms_custom_field(): nur öffentliche Werte');
    T::same('&lt;b&gt;1&lt;/b&gt;', cms_custom_field_html((object) $row, 'produkt_version'), 'cms_custom_field_html(): escaped');
    T::same(['gut', 'produkt_version', 'plattform'], array_keys(cms_custom_fields($row)), 'cms_custom_fields(): Reihenfolge der Gruppen (Name bei gleicher Sortierung) und Felder');
    T::check(!str_contains(cms_custom_fields_html($row), 'data-field="gut"'), 'automatische Ausgabe nur für Gruppen mit dieser Einstellung');
    T::same(['', []], [cms_custom_fields_html(['id' => 1]), cms_custom_fields(['custom_fields_json' => '{"v":9}'])], 'ohne Spalte oder mit fremdem Format: nichts');
});

require __DIR__ . '/field-types.php';

T::run('Geänderte Definition: gespeicherte Werte bleiben lesbar', static function () use ($site, $pdo, $one): void {
    $repository = CustomFieldDefinitionRepository::getInstance();
    $repository->forget();
    $service = CustomFieldService::getInstance();
    $group = $repository->saveGroup(0, ['name' => 'Umbau', 'targets' => ['post', 'page'], 'is_active' => 1]);
    $define = static fn (array $extra): array => $extra + ['is_public' => 1, 'is_searchable' => 1, 'is_exportable' => 1, 'is_active' => 1];
    $ids = [];
    foreach ([
        ['name' => 'Klein', 'key' => 'um_klein', 'type' => 'number'],
        ['name' => 'Mehrere', 'key' => 'um_mehrere', 'type' => 'multiselect', 'options' => "a\nb"],
        ['name' => 'Text', 'key' => 'um_text', 'type' => 'text'],
    ] as $input) {
        $ids[$input['key']] = (int) ($repository->saveField(0, (int) $group['id'], $define($input))['id'] ?? 0);
    }
    $post = ['custom_fields_present' => '1', 'custom_fields' => ['um_klein' => '0,00005', 'um_mehrere' => ['a', 'b'], 'um_text' => 'zwanzig Zeichen lang']];
    $json = $service->applyInput('post', $post, null)['json'];
    T::same(0.00005, $service->publicValue($json, 'um_klein'), 'kleine Dezimalzahl bleibt beim Lesen erhalten');
    T::check(str_contains($service->searchText($json), '0,00005'), 'und erscheint nicht in Exponentialschreibweise', $service->searchText($json));

    $repository->saveField($ids['um_mehrere'], (int) $group['id'], $define(['name' => 'Mehrere', 'options' => 'b']));
    T::same(['b'], $service->publicValue($json, 'um_mehrere'), 'entfernte Auswahlmöglichkeit blendet nur diesen Wert aus');
    $repository->saveField($ids['um_text'], (int) $group['id'], $define(['name' => 'Text', 'max_length' => 5]));
    $repository->saveField($ids['um_klein'], (int) $group['id'], $define(['name' => 'Klein', 'min' => '1']));
    T::same(['zwanzig Zeichen lang', 0.00005], [$service->publicValue($json, 'um_text'), $service->publicValue($json, 'um_klein')], 'strengere Grenzen gelten für neue Eingaben, nicht für vorhandene Werte');
    T::check($service->applyInput('post', $post, $json)['error'] !== null, 'beim nächsten Speichern greifen sie');

    $repository->saveGroup((int) $group['id'], ['name' => 'Umbau', 'targets' => ['page'], 'display' => 'after_content', 'is_active' => 1]);
    $row = ['post_template' => '', 'custom_fields_json' => $json];
    T::same([null, [], ''], [cms_custom_field($row, 'um_text'), cms_custom_fields($row), cms_custom_fields_html($row)], 'Gruppe gilt nicht mehr für Beiträge: keine Ausgabe am Beitrag');
    T::check(cms_custom_field(['page_template' => '', 'custom_fields_json' => $json], 'um_text') === 'zwanzig Zeichen lang', 'an Seiten weiter');
    T::same(['', true], [$service->searchText($json, 'de', 'post'), $service->searchText($json, 'de', 'page') !== ''], 'Suche ebenso');
    T::same(['um_klein', 'um_mehrere', 'um_text'], $service->unknownKeys($json, 'post'), 'Editor nennt die nicht mehr zugeordneten Werte');

    $big = ['custom_fields_present' => '1', 'custom_fields' => ['um_a' => '', 'um_b' => '', 'um_c' => '']];
    foreach (array_keys($big['custom_fields']) as $key) {
        $repository->saveField(0, (int) $group['id'], $define(['name' => $key, 'key' => $key, 'type' => 'richtext']));
        $big['custom_fields'][$key] = '<p>' . str_repeat('&amp;', 49000) . str_repeat('<b>x</b>', 900) . '</p>';
    }
    for ($i = 0; $i < 3; $i++) {
        $repository->saveField(0, (int) $group['id'], $define(['name' => 'g' . $i, 'key' => 'um_g' . $i, 'type' => 'richtext']));
        $big['custom_fields']['um_g' . $i] = $big['custom_fields']['um_a'];
    }
    $result = $service->applyInput('page', $big, null);
    T::check($result['json'] === null && $result['error'] !== null, 'Werte über der Gesamtgröße abgelehnt statt unlesbar gespeichert', strlen((string) $result['json']) . ' ' . (string) $result['error']);
    $repository->deleteGroup((int) $group['id']);
});

T::run('Löschen der Definition lässt Werte stehen', static function () use ($site, $jar, $admin, $valuesOf, $save, $one, &$state): void {
    $before = $valuesOf('posts', (int) $state['post']);
    $admin(['action' => 'delete_group', 'id' => (string) $state['group']]);
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_custom_fields WHERE group_id = ?', [$state['group']]), 'Felder der Gruppe gelöscht');
    T::same($before, $valuesOf('posts', (int) $state['post']), 'Werte unverändert');
    $edit = $site->request('/admin/posts?action=edit&id=' . $state['post'], $jar);
    T::check(str_contains($edit['body'], 'Werte ohne Felddefinition') && str_contains($edit['body'], 'produkt_version'), 'Hinweis im Editor');
    $save('post', (int) $state['post'], ['title' => 'Feldtest post', 'slug' => 'feldtest-post', 'custom_fields_present' => '1', 'custom_fields' => ['produkt_version' => 'Einschleusen', 'gut' => 'a']]);
    $after = $valuesOf('posts', (int) $state['post']);
    ksort($before);
    T::same(true, $after == $before + ['gut' => 'a'], 'Speichern erhält verwaiste Werte und nimmt keine undefinierten an', (string) json_encode($after));
});

T::run('Fehlerprotokoll', static function () use ($site): void {
    preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|custom_field).*$/mi', $site->logs(), $lines);
    T::same([], array_slice(array_values(array_filter($lines[0], static fn (string $line): bool => !str_contains($line, ' [2') && !str_contains($line, ' [3'))), 0, 5), 'keine PHP- oder Datenbankfehler');
});

T::finish();
