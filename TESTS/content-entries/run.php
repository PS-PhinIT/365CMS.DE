<?php
/**
 * Eigene Inhaltstypen (4.4.0, V44-01): Abnahme von Welle 2 „ein Testtyp läuft durch denselben Lebenszyklus wie ein Core-Typ, ohne
 * Sonderfälle in TrashService, ContentExchangeService oder SearchIndexService“.
 *
 * Teil 1 (immer): Definition und Quelltext der drei Dienste.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation (`lib/LiveSite`), Bedienung per HTTP; Suchindex,
 * Export und Import über die echten Dienste in diesem Prozess.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/content-entries/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$site = LiveSite::configured() ? LiveSite::start('centries') : null;
define('ABSPATH', $site !== null ? $site->dir . '/' : dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://example.test');
define('SITE_URL_PATH', '/');
define('CORE_PATH', ABSPATH . 'core/');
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
require_once ABSPATH . 'includes/functions.php';

use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\Exchange\ContentEntryExchangeProvider;
use CMS\Services\Exchange\ContentTypeExchangeProvider;

T::$verbose = in_array('-v', $argv ?? [], true);

// ───────────────────────────── Teil 1 ─────────────────────────────

T::run('Gate: keine Sonderfälle in den gemeinsamen Diensten', static function (): void {
    foreach (['Trash/TrashService', 'Exchange/ContentExchangeService', 'Search/SearchIndexService'] as $file) {
        $source = (string) file_get_contents(ABSPATH . "core/Services/{$file}.php");
        T::check($source !== '' && preg_match('/content_entr|content_types|ContentEntry|ContentTypeRepository|ContentTypeDefinition/', $source) !== 1, $file . ' kennt eigene Inhaltstypen nicht');
    }
});

T::run('Definition: beschädigte Einstellungen und Adressen', static function (): void {
    $type = ContentTypeDefinition::fromRow(['id' => 3, 'slug' => 'produkt', 'label' => 'Produkte', 'route_prefix' => 'produkte', 'settings_json' => '{kaputt', 'is_active' => 1]);
    T::same(['produkt', 'Produkte', 'box', 12], [$type?->key, $type?->singular, $type?->icon, $type?->perPage], 'Standardwerte statt Absturz');
    T::same(['edit_content_produkt', 'manage_content_produkt'], [$type?->editCapability(), $type?->manageCapability()], 'Rechte je Typ');
    foreach (['https://a.de/x.png' => true, '/uploads/a.jpg' => true, 'uploads/a.jpg' => true, 'javascript:alert(1)' => false, '//evil.test/x' => false, '/x"onerror=1' => false, 'data:image/svg+xml,x' => false] as $url => $ok) {
        T::same($ok, ContentEntryService::image((string) $url) !== '', 'Bildadresse ' . $url);
    }
});

if ($site === null) {
    T::info('Teil 2 ' . LiveSite::skipNotice());
    T::finish();
}

// ───────────────────────────── Teil 2 ─────────────────────────────

$pdo = $site->pdo();
$one = static function (string $sql, array $params = []) use ($pdo): mixed {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchColumn();
};
$jar = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
T::check($jar !== null, 'Anmeldung als Administrator');
if ($jar === null) {
    T::finish();
}
$text = static fn (array $response): string => $response['status'] . ' ' . $response['location'] . ' ' . substr((string) preg_replace('/\s+/', ' ', strip_tags(strstr($response['body'], 'page-body') ?: $response['body'])), 0, 500);
$editor = static fn (string $value): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => $value]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE);
$typePost = static function (array $post, mixed $as = null) use ($site, $jar): array {
    $form = $site->request('/admin/content-types?action=type', $as ?? $jar);

    return $site->request('/admin/content-types', $as ?? $jar, ['csrf_token' => LiveSite::csrfToken($form['body'], 'admin-content-types-page')] + $post);
};
/** Token stammt aus dem Editor desselben Kontos; `$post` gewinnt gegen die Vorgaben. */
$entryPost = static function (array $post, mixed $as = null, string $type = 'referenz') use ($site, $jar): array {
    $form = $site->request("/admin/content-entries?type={$type}&action=edit", $as ?? $jar);

    return $site->request('/admin/content-entries', $as ?? $jar, ['csrf_token' => LiveSite::csrfToken($form['body'], 'admin-content-entries-page')] + $post + ['type' => $type, 'action' => 'save', 'id' => '0']);
};
$status = static fn (int $id): string => (string) $one('SELECT status FROM cms_content_entries WHERE id = ?', [$id]);
$allFlags = ['content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'search' => '1', 'sitemap' => '1', 'is_active' => '1'];
$state = [];

T::run('Typ anlegen: Prüfung, Schlüssel, Kollisionen', static function () use ($site, $jar, $typePost, $one, $text, $pdo, $allFlags): void {
    T::check(str_contains($site->request('/admin/content-types', $jar)['body'], 'Noch keine Inhaltstypen'), 'leere Liste');
    T::same(404, $site->request('/referenzen')['status'], 'Adresse vorher frei');
    $pdo->exec("INSERT INTO cms_pages (title, slug, content, status, author_id) VALUES ('Vorhandene Seite', 'vorhanden', '', 'published', 1)");
    foreach ([
        [['label' => ''], 'Bezeichnung'], [['label' => 'X', 'key' => 'post'], 'reserviert'], [['label' => 'X', 'key' => 'Übel key'], 'Kleinbuchstaben'],
        [['label' => 'X', 'key' => 'ok_a', 'route_prefix' => 'admin'], 'belegt'], [['label' => 'X', 'key' => 'ok_a', 'route_prefix' => 'en'], 'belegt'],
        [['label' => 'X', 'key' => 'ok_a', 'route_prefix' => 'uploads'], 'belegt'], [['label' => 'X', 'key' => 'ok_a', 'route_prefix' => 'a/../b'], 'Kleinbuchstaben'],
        [['label' => 'X', 'key' => 'ok_a', 'route_prefix' => 'kb'], 'belegt'], [['label' => 'X', 'key' => 'ok_a', 'route_prefix' => 'vorhanden'], 'Vorhandene Seite'],
    ] as [$input, $message]) {
        $result = $typePost(['action' => 'save', 'id' => '0'] + $input + $allFlags);
        T::check($result['status'] === 200 && str_contains($result['body'], $message), 'abgelehnt: ' . json_encode($input), $text($result));
    }
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_content_types'), 'nichts angelegt');
    $result = $typePost(['action' => 'save', 'id' => '0', 'label' => 'Referenzen <b>', 'singular' => 'Referenz', 'label_en' => 'References', 'key' => 'referenz', 'route_prefix' => 'referenzen', 'description' => 'Unsere Projekte', 'per_page' => '2', 'icon' => 'star'] + $allFlags);
    T::same(303, $result['status'], 'Typ angelegt', $text($result));
    $id = (int) $one("SELECT id FROM cms_content_types WHERE slug = 'referenz'");
    $typePost(['action' => 'save', 'id' => (string) $id, 'key' => 'anders', 'label' => 'Referenzen', 'singular' => 'Referenz', 'label_en' => 'References', 'route_prefix' => 'referenzen', 'description' => 'Unsere Projekte', 'per_page' => '2', 'icon' => 'star'] + $allFlags);
    T::same('referenz', $one('SELECT slug FROM cms_content_types WHERE id = ?', [$id]), 'Schlüssel steht nach dem Anlegen fest');
    $typePost(['action' => 'save', 'id' => '0', 'label' => 'Termine', 'key' => 'termin', 'route_prefix' => 'termine'] + $allFlags);
    $again = $typePost(['action' => 'save', 'id' => '0', 'label' => 'Y', 'key' => 'zweit', 'route_prefix' => 'referenzen'] + $allFlags);
    T::check(str_contains($again['body'], 'nutzt schon der Inhaltstyp'), 'Adressanfang nur einmal', $text($again));
    $menu = $site->request('/admin', $jar)['body'];
    T::check(str_contains($menu, '/admin/content-entries?type=referenz') && str_contains($menu, '/admin/content-types'), 'Menüpunkte für Typen und Einträge');
    T::same(200, $site->request('/admin/content-entries?type=referenz', $jar)['status'], 'Liste lädt');
    T::same(200, $site->request('/referenzen')['status'], 'leere Übersicht öffentlich');
    T::check(in_array($site->request('/admin/content-entries?type=gibtsnicht', $jar)['status'], [302, 303], true), 'unbekannter Typ: Umleitung');
});

T::run('Eintrag: Speichern, XSS, Slug, Sprachen, öffentliche Ansicht', static function () use ($site, $jar, $entryPost, $editor, $one, $pdo, $text, &$state): void {
    $form = $site->request('/admin/content-entries?type=referenz&action=edit', $jar);
    foreach (['name="title"', 'name="title_en"', 'name="content"', 'name="content_en"', 'name="featured_image"', 'name="status"'] as $needle) {
        T::check(str_contains($form['body'], $needle), 'Editor: ' . $needle);
    }
    T::check(str_contains($entryPost(['title' => ''])['body'], 'Bitte einen Titel'), 'ohne Titel abgelehnt');
    $result = $entryPost([
        'title' => 'Turbinenhalle <script>alert(1)</script>Süd', 'title_en' => 'Turbine Hall', 'slug_en' => 'turbine-hall', 'excerpt' => 'Kurz <img src=x onerror=alert(2)>',
        'content' => $editor('Zirkoniumträger <img src=x onerror=alert(3)><script>alert(4)</script>'), 'content_en' => $editor('Zirconium beams'), 'excerpt_en' => 'Short',
        'featured_image' => 'javascript:alert(5)', 'status' => 'published',
    ]);
    $row = $pdo->query('SELECT * FROM cms_content_entries')->fetch(PDO::FETCH_ASSOC) ?: [];
    $state['id'] = $id = (int) ($row['id'] ?? 0);
    T::check($id > 0 && $result['status'] === 303, 'angelegt', $text($result));
    T::same(['published', null], [$row['status'] ?? null, $row['featured_image'] ?? null], 'veröffentlicht, gefährliche Bildadresse verworfen');
    $state['slug'] = (string) $row['slug'];
    $de = $site->request('/referenzen/' . $row['slug']);
    $en = $site->request('/en/referenzen/turbine-hall');
    T::check($de['status'] === 200 && str_contains($de['body'], 'Zirkoniumträger') && !str_contains($de['body'], 'Zirconium'), 'deutsche Ansicht', $text($de));
    T::check($en['status'] === 200 && str_contains($en['body'], 'Zirconium beams') && !str_contains($en['body'], 'Zirkoniumträger'), 'englische Ansicht', $text($en));
    T::check(preg_match('/<script>alert|onerror=alert/', $de['body']) !== 1, 'kein eingeschleustes Skript');
    foreach ([$de, $en] as $page) {
        T::check(preg_match('/hreflang="de"[^>]*referenzen\/' . preg_quote($row['slug'], '/') . '"/', $page['body']) === 1 && preg_match('/hreflang="en"[^>]*\/en\/referenzen\/turbine-hall"/', $page['body']) === 1, 'hreflang in beide Richtungen');
    }
    T::check(preg_match('/rel="canonical"[^>]*\/en\/referenzen\/turbine-hall"/', $en['body']) === 1, 'canonical der englischen Fassung');
    $moved = $site->request('/en/referenzen/' . $row['slug']);
    T::check($moved['status'] === 301 && str_ends_with($moved['location'], '/en/referenzen/turbine-hall'), 'deutscher Slug unter /en leitet weiter', $text($moved));
    T::same(404, $site->request('/referenzen/gibt-es-nicht')['status'], 'unbekannter Slug: 404');

    $same = $entryPost(['title' => 'Zweiter', 'slug' => $row['slug']]);
    T::check(str_contains($same['body'], 'schon') && str_contains($same['body'], 'value="Zweiter"'), 'Slug-Konflikt gemeldet, Eingaben bleiben', $text($same));
    $entryPost(['title' => 'Nur Deutsch', 'status' => 'published', 'content' => $editor('Nur deutscher Text')]);
    $entryPost(['title' => 'Dritter', 'status' => 'published']);
    $entryPost(['title' => 'Geplant', 'status' => 'published', 'published_date' => date('Y-m-d', time() + 172800), 'published_time' => '10:00']);
    $entryPost(['title' => 'Entwurfstext', 'status' => 'draft']);
    $entryPost(['title' => 'Geheim', 'status' => 'private']);
    $entryPost(['title' => 'Sommerfest', 'status' => 'published'], null, 'termin');
    $fallback = $site->request('/en/referenzen/nur-deutsch');
    T::check($fallback['status'] === 200 && preg_match('/rel="canonical" href="[^"]*(?<!\/en)\/referenzen\/nur-deutsch"/', $fallback['body']) === 1 && preg_match('/hreflang="en"[^>]*referenzen/', $fallback['body']) !== 1, 'ohne Übersetzung: deutscher Text, canonical auf die deutsche Adresse', $fallback['status'] . (string) json_encode(preg_match_all('/<link[^>]*(?:canonical|hreflang)[^>]*>/', $fallback['body'], $m) ? $m[0] : []));
    T::same([404, 404], [$site->request('/referenzen/geplant')['status'], $site->request('/referenzen/entwurfstext')['status']], 'geplant und Entwurf: 404 für Gäste');
    T::check(in_array($site->request('/referenzen/geheim')['status'], [302, 303], true), 'privat: Gäste zur Anmeldung');
    $preview = $site->request('/referenzen/entwurfstext', $jar);
    T::check($preview['status'] === 200 && str_contains((string) json_encode($preview['headers']) . $preview['body'], 'noindex'), 'Entwurf für Berechtigte sichtbar, noindex', (string) $preview['status']);
    T::same(404, $site->request('/termine/nur-deutsch')['status'], 'Einträge nur unter ihrem Typ');

    $archive = $site->request('/referenzen');
    T::check($archive['status'] === 200 && str_contains($archive['body'], 'Unsere Projekte') && !str_contains($archive['body'], 'Entwurfstext') && !str_contains($archive['body'], 'Geheim') && !str_contains($archive['body'], 'Geplant') && !str_contains($archive['body'], 'Sommerfest'), 'Übersicht nur mit öffentlichen Einträgen des Typs');
    T::same([200, 404, 404], [$site->request('/referenzen?page=2')['status'], $site->request('/referenzen?page=3')['status'], $site->request('/referenzen?page=x')['status']], 'Seitenwechsel bei zwei je Seite');
    T::check(str_contains($site->request('/en/referenzen')['body'], 'References'), 'englische Übersicht mit englischer Bezeichnung');
});

T::run('Fassungen, Weiterleitung und Wiederherstellen', static function () use ($site, $jar, $entryPost, $editor, $one, $pdo, $text, &$state): void {
    $id = $state['id'];
    $entryPost(['id' => (string) $id, 'title' => 'Turbinenhalle Neu', 'title_en' => 'Turbine Hall', 'slug' => 'halle-neu', 'slug_en' => 'turbine-hall', 'content' => $editor('Wolframträger'), 'status' => 'published']);
    T::check(str_contains($site->request('/referenzen/halle-neu')['body'], 'Wolframträger'), 'neuer Stand öffentlich');
    $old = $site->request('/referenzen/' . $state['slug']);
    T::check($old['status'] === 301 && str_ends_with($old['location'], '/referenzen/halle-neu'), 'alte Adresse leitet weiter', $text($old));
    $before = (int) $one('SELECT COUNT(*) FROM cms_content_entry_revisions WHERE entry_id = ?', [$id]);
    $entryPost(['id' => (string) $id, 'title' => 'Turbinenhalle Neu', 'title_en' => 'Turbine Hall', 'slug' => 'halle-neu', 'slug_en' => 'turbine-hall', 'content' => $editor('Wolframträger'), 'status' => 'published']);
    T::same($before, (int) $one('SELECT COUNT(*) FROM cms_content_entry_revisions WHERE entry_id = ?', [$id]), 'unverändertes Speichern legt keine Fassung an');
    $first = (int) $one('SELECT MIN(id) FROM cms_content_entry_revisions WHERE entry_id = ?', [$id]);
    $result = $entryPost(['action' => 'restore_revision', 'id' => (string) $id, 'revision_id' => (string) $first]);
    T::check(str_contains((string) $one('SELECT content FROM cms_content_entries WHERE id = ?', [$id]), 'Zirkonium'), 'frühere Fassung wiederhergestellt', $text($result));
    T::same(['published', $state['slug']], array_values($pdo->query("SELECT status, slug FROM cms_content_entries WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC)), 'Status bleibt, Slug kommt zurück');
    T::same(200, $site->request('/referenzen/' . $state['slug'])['status'], 'alte Adresse wieder direkt erreichbar');
    $foreign = (int) $one("SELECT id FROM cms_content_entries WHERE slug = 'dritter'");
    T::check(str_contains($site->request('/admin/content-entries?type=referenz&action=edit&id=' . $foreign, $jar)['body'], 'id="entryRevisions"'), 'Editor zeigt Fassungen');
    $entryPost(['action' => 'restore_revision', 'id' => (string) $foreign, 'revision_id' => (string) $first]);
    T::same('Dritter', $one('SELECT title FROM cms_content_entries WHERE id = ?', [$foreign]), 'Fassung eines anderen Eintrags abgelehnt');
});

T::run('Eigene Felder am Typ', static function () use ($site, $jar, $entryPost, $one, $pdo, &$state): void {
    $form = $site->request('/admin/custom-fields?action=group', $jar);
    T::check(str_contains($form['body'], 'value="referenz"') && str_contains($form['body'], 'value="termin"'), 'Typen als Ziel wählbar');
    $token = LiveSite::csrfToken($form['body'], 'admin-custom-fields-page');
    $site->request('/admin/custom-fields', $jar, ['csrf_token' => $token, 'action' => 'save_group', 'id' => '0', 'name' => 'Projekt', 'targets' => ['referenz'], 'display' => 'after_content', 'is_active' => '1']);
    $group = (string) $one('SELECT id FROM cms_custom_field_groups');
    $form = $site->request('/admin/custom-fields?action=group', $jar);
    $site->request('/admin/custom-fields', $jar, ['csrf_token' => LiveSite::csrfToken($form['body'], 'admin-custom-fields-page'), 'action' => 'save_field', 'id' => '0', 'group_id' => $group, 'name' => 'Baujahr', 'key' => 'baujahr', 'type' => 'text', 'is_public' => '1', 'is_searchable' => '1', 'is_exportable' => '1', 'is_active' => '1']);
    $id = (string) $state['id'];
    $row = $pdo->query("SELECT title, title_en, slug, slug_en, content, content_en, excerpt, excerpt_en FROM cms_content_entries WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
    $entryPost(['id' => $id, 'status' => 'published', 'custom_fields_present' => '1', 'custom_fields' => ['baujahr' => 'Molybdän 1987 <i>']] + array_map('strval', $row));
    $page = $site->request('/referenzen/' . $state['slug'])['body'];
    T::check(str_contains($page, 'Baujahr') && str_contains($page, 'Molybdän 1987 &lt;i&gt;'), 'Feld wird ausgegeben und escaped');
    T::check(!str_contains($site->request('/admin/content-entries?type=termin&action=edit', $jar)['body'], 'custom_fields[baujahr]'), 'nicht beim anderen Typ');
});

T::run('Rechte: eigene Einträge, Freigabe, Vorschau-Link', static function () use ($site, $jar, $entryPost, $typePost, $one, $status, $text, $editor, &$state): void {
    $site->createUser('autor', 'Autor-2026!xyz', 'author', 'autor@example.test');
    $author = $site->login('autor', 'Autor-2026!xyz');
    T::check(in_array($site->request('/admin/content-entries?type=referenz', $author)['status'], [302, 303, 403], true), 'ohne Recht kein Zugriff');
    $site->grant('author', 'edit_content_referenz');
    $author = $site->login('autor', 'Autor-2026!xyz');
    $list = $site->request('/admin/content-entries?type=referenz', $author);
    T::check($list['status'] === 200 && !str_contains($list['body'], 'Dritter'), 'mit Recht: Liste ohne fremde Einträge', $text($list));
    T::check(in_array($site->request('/admin/content-entries?type=termin', $author)['status'], [302, 303, 403], true), 'anderer Typ bleibt zu');
    T::check(in_array($site->request('/admin/content-types', $author)['status'], [302, 303, 403], true), 'Typverwaltung bleibt zu');
    T::check(in_array($site->request('/admin/content-entries?type=referenz&action=edit&id=' . $state['id'], $author)['status'], [302, 303], true), 'fremder Eintrag nicht zu öffnen');
    $entryPost(['id' => (string) $state['id'], 'title' => 'Übernommen'], $author);
    T::check($one('SELECT title FROM cms_content_entries WHERE id = ?', [$state['id']]) !== 'Übernommen', 'fremder Eintrag nicht zu speichern');
    $entryPost(['action' => 'bulk', 'bulk_action' => 'trash', 'ids' => [(string) $state['id']]], $author);
    T::same('published', $status($state['id']), 'fremder Eintrag nicht zu löschen');

    $result = $entryPost(['title' => 'Autorentext', 'status' => 'published', 'content' => $editor('Vom Autor')], $author);
    $id = $state['authorId'] = (int) $one("SELECT id FROM cms_content_entries WHERE slug = 'autorentext'");
    T::same('pending', $status($id), 'Veröffentlichen wird zur Einreichung', $text($result));
    T::same(404, $site->request('/referenzen/autorentext')['status'], 'wartend nicht öffentlich');
    $entryPost(['_action' => 'workflow', 'workflow_action' => 'approve', 'id' => (string) $id], $author);
    T::same('pending', $status($id), 'Autor kann nicht selbst freigeben');
    T::check(str_contains($site->request('/admin', $jar)['body'], 'Autorentext') || (new ReflectionClass(\CMS\Services\Content\ContentWorkflow::class))->hasMethod('pendingItems'), 'wartende Einträge im Dashboard oder über pendingItems');

    $link = $entryPost(['_action' => 'workflow', 'workflow_action' => 'preview_link', 'id' => (string) $id]);
    $shown = $site->request('/admin/content-entries?type=referenz&action=edit&id=' . $id, $jar)['body'];
    preg_match('#(/preview/[A-Za-z0-9_-]{20,}|/vorschau/[A-Za-z0-9_-]{20,})#', $shown, $m);
    $preview = isset($m[1]) ? $site->request($m[1]) : ['status' => 0, 'body' => $shown, 'location' => ''];
    T::check($preview['status'] === 200 && str_contains($preview['body'], 'Vom Autor'), 'Vorschau-Link zeigt den wartenden Eintrag', $text($preview) . $text($link));
    $approved = $entryPost(['_action' => 'workflow', 'workflow_action' => 'approve', 'id' => (string) $id]);
    T::same(['published', 200], [$status($id), $site->request('/referenzen/autorentext')['status']], 'nach Freigabe öffentlich', $text($approved));
    T::check(str_contains($site->request('/admin/roles', $jar)['body'], 'manage_content_referenz'), 'Rechte in der Rollenverwaltung');
});

T::run('Suche und Sitemap', static function () use ($site, $entryPost, $editor, $one, $text, &$state): void {
    $found = $site->request('/search?q=Zirkoniumtr%C3%A4ger');
    T::check(str_contains($found['body'], '/referenzen/' . $state['slug']), 'Eintrag in der Suche', $text($found));
    T::check(str_contains($site->request('/search?q=Molybd%C3%A4n')['body'], $state['slug']), 'eigenes Feld in der Suche');
    T::check(!str_contains($site->request('/search?q=Entwurfstext')['body'], '/referenzen/entwurfstext'), 'Entwurf nicht in der Suche');
    $entryPost(['title' => 'Nachtrag Rhodium', 'status' => 'published', 'content' => $editor('Rhodium')]);
    T::check(str_contains($site->request('/search?q=Rhodium')['body'], '/referenzen/nachtrag-rhodium'), 'neuer Eintrag sofort in der Suche');
    $urls = '';
    $queue = ['/sitemap.xml'];
    for ($n = 0; $queue !== [] && $n < 20; $n++) {
        $body = $site->request(array_shift($queue))['body'];
        $urls .= $body;
        if (str_contains($body, '<sitemapindex')) {
            preg_match_all('#<loc>https?://[^/<]+(/[^<]+)</loc>#', $body, $m);
            array_push($queue, ...$m[1]);
        }
    }
    foreach (['/referenzen<', '/referenzen/' . $state['slug'] . '<', '/en/referenzen/turbine-hall<', '/termine/sommerfest<'] as $needle) {
        T::check(str_contains($urls, $needle), 'Sitemap enthält ' . rtrim($needle, '<'));
    }
    foreach (['/entwurfstext<', '/geheim<', '/geplant<', '/en/referenzen/nur-deutsch<'] as $needle) {
        T::check(!str_contains($urls, $needle), 'Sitemap ohne ' . rtrim($needle, '<'));
    }
});

T::run('Papierkorb', static function () use ($site, $jar, $entryPost, $one, $status, $text, $typePost, &$state): void {
    $id = $state['id'];
    $trashed = $entryPost(['action' => 'bulk', 'bulk_action' => 'trash', 'ids' => [(string) $id]]);
    T::same('trash', $status($id), 'verschoben', $text($trashed));
    T::same(404, $site->request('/referenzen/' . $state['slug'])['status'], 'nicht mehr öffentlich');
    T::check(!str_contains($site->request('/search?q=Zirkoniumtr%C3%A4ger')['body'], '/referenzen/' . $state['slug']), 'nicht mehr in der Suche');
    T::check(str_contains($site->request('/admin/trash?type=referenz', $jar)['body'], 'Referenzen'), 'zentraler Papierkorb kennt den Typ');
    $entryPost(['title' => 'Platzhalter', 'slug' => $state['slug'], 'status' => 'draft']);
    $other = (int) $one('SELECT id FROM cms_content_entries WHERE slug = ?', [$state['slug']]);
    T::check($other > 0, 'Slug im Papierkorb ist frei');
    $entryPost(['action' => 'bulk', 'bulk_action' => 'trash', 'ids' => [(string) $other]]);
    $entryPost(['action' => 'bulk', 'bulk_action' => 'restore', 'ids' => [(string) $id]]);
    T::same(['published', $state['slug']], [$status($id), $one('SELECT slug FROM cms_content_entries WHERE id = ?', [$id])], 'wiederhergestellt mit Status und Slug');
    T::same(200, $site->request('/referenzen/' . $state['slug'])['status'], 'wieder öffentlich');
    $deleted = $entryPost(['action' => 'bulk', 'bulk_action' => 'delete_permanently', 'ids' => [(string) $other], 'confirmed' => '1']);
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_content_entries WHERE id = ?', [$other]), 'endgültig gelöscht', $text($deleted));
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_content_entry_revisions WHERE entry_id = ?', [$other]), 'Fassungen mit gelöscht');
    $typeId = (string) $one("SELECT id FROM cms_content_types WHERE slug = 'referenz'");
    $kept = $typePost(['action' => 'delete', 'id' => $typeId, 'confirmed' => '1']);
    T::same(1, (int) $one("SELECT COUNT(*) FROM cms_content_types WHERE slug = 'referenz'"), 'Typ mit Einträgen nicht löschbar', $text($kept));
});

T::run('Export und Import', static function () use ($pdo, $one, &$state): void {
    $repository = ContentTypeRepository::getInstance();
    $repository->forget();
    $filter = ExchangeFilter::fromArray([]);
    $context = static fn (string $strategy, array $types = ['content_type' => 1]): ImportContext => new ImportContext($strategy, 1, false, [], '', ['upload_url' => '/uploads', 'types' => $types]);
    $types = new ContentTypeExchangeProvider();
    $entries = new ContentEntryExchangeProvider();
    $typeRecords = json_decode((string) json_encode($types->exportBatch($filter, 0, 50)->records), true);
    $records = json_decode((string) json_encode($entries->exportBatch($filter, 0, 200)->records), true);
    T::same([2, (int) $one("SELECT COUNT(*) FROM cms_content_entries WHERE status <> 'trash'")], [count($typeRecords), count($records)], 'Typen und Einträge im Paket');
    T::same(count($records), $entries->countExport($filter), 'Anzahl stimmt mit dem Paket überein');
    $paged = [];
    for ($cursor = 0, $done = false; !$done;) {
        $batch = $entries->exportBatch($filter, $cursor, 2);
        [$cursor, $done] = [$batch->nextCursor ?? $batch->cursor ?? 0, $batch->done];
        array_push($paged, ...array_column($batch->records, 'id'));
        if (count($paged) > 100) {
            break;
        }
    }
    T::same(array_column($records, 'id'), $paged, 'seitenweise ohne Lücke und Doppelte');

    // Leere Zielinstallation: Typen und Einträge entfernen, dann aus dem Paket aufbauen.
    foreach (['content_entries', 'content_entry_revisions', 'content_types'] as $table) {
        $pdo->exec("DELETE FROM cms_{$table}");
    }
    $repository->forget();
    T::same('failed', $entries->import($records[0], $context('skip', []))->status, 'Eintrag ohne Typ abgelehnt');
    T::check($types->importPriority() < $entries->importPriority(), 'Typen kommen vor den Einträgen');
    foreach ($typeRecords as $record) {
        T::same('created', $types->import($record, $context('skip'))->status, 'Typ ' . $record['key']);
    }
    $import = $context('skip');
    foreach ($records as $record) {
        T::same('created', $entries->import($record, $import)->status, 'Eintrag ' . $record['slug']);
    }
    $type = $repository->byKey('referenz');
    $row = $type !== null ? ContentEntryRepository::getInstance()->findBySlug($type, $state['slug'], 'de') : null;
    T::check($row !== null && str_contains((string) $row['content'], 'Zirkonium') && str_contains((string) $row['custom_fields_json'], 'Molybdän') && $row['title_en'] === 'Turbine Hall' && $row['status'] === 'published', 'Inhalt, Übersetzung, Felder und Status erhalten', (string) json_encode($row, JSON_UNESCAPED_UNICODE));
    $source = array_values(array_filter($records, static fn (array $record): bool => $record['slug'] === $state['slug']))[0];
    T::same('skipped', $entries->import($source, $context('skip'))->status, 'zweiter Import überspringt');
    T::same('renamed', $entries->import($source, $context('rename'))->status, 'umbenennen');
    $changed = ['label' => 'Projekte', 'route_prefix' => 'projekte'] + array_values(array_filter($typeRecords, static fn (array $record): bool => $record['key'] === 'referenz'))[0];
    T::same('updated', $types->import($changed, $context('overwrite'))->status, 'Typ überschreiben');
    $repository->forget();
    T::same(['Projekte', 'referenzen'], [$repository->byKey('referenz')?->label, $repository->byKey('referenz')?->routePrefix], 'Bezeichnung übernommen, Adresse bleibt');
    $hostile = ['title' => '<script>x</script>Fremd', 'slug' => '../../admin', 'status' => 'trash', 'featured_image' => 'javascript:alert(1)', 'content' => '{"blocks":[{"type":"paragraph","data":{"text":"<img src=x onerror=alert(1)>ok"}}]}', 'content_type' => 'referenz'];
    $result = $entries->import($hostile, $context('skip'));
    $stored = $pdo->query('SELECT * FROM cms_content_entries WHERE id = ' . (int) $result->newId)->fetch(PDO::FETCH_ASSOC) ?: [];
    T::check(preg_match('/^[a-z0-9-]+$/', (string) ($stored['slug'] ?? '')) === 1 && ($stored['status'] ?? '') === 'draft' && array_key_exists('featured_image', $stored) && $stored['featured_image'] === null && !str_contains((string) ($stored['content'] ?? 'onerror'), 'onerror'), 'fremdes Paket bereinigt', (string) json_encode($stored));
    foreach ([['key' => 'post', 'label' => 'X'], ['key' => 'neu_a', 'label' => 'X', 'route_prefix' => 'admin']] as $bad) {
        T::same('failed', $types->import($bad, $context('overwrite'))->status, 'Typ abgelehnt: ' . json_encode($bad));
    }
});

T::run('Prüfung Welle 2: Adressen, Weiterleitungen und Slugs beider Sprachen', static function () use ($site, $jar, $entryPost, $typePost, $one, $pdo, $text, $allFlags, $status): void {
    foreach (['route_prefix' => ['blog', 'kontakt', 'contact', 'cms-login', 'cms-register', 'mfa-setup', 'order', 'comments', 'payments', 'cms-verify-email', '2026', 'hub-vorhanden']] as $prefixes) {
        $pdo->exec("INSERT INTO cms_site_tables (table_name, table_slug, settings_json) VALUES ('Bestehender Hub', 'hub-vorhanden', '{\"content_mode\":\"hub\",\"hub_slug\":\"hub-vorhanden\"}')");
        foreach ($prefixes as $prefix) {
            $result = $typePost(['action' => 'save', 'id' => '0', 'label' => 'X', 'key' => 'ok_b', 'route_prefix' => (string) $prefix] + $allFlags);
            T::check($result['status'] === 200 && (int) $one("SELECT COUNT(*) FROM cms_content_types WHERE slug = 'ok_b'") === 0, 'Adressanfang abgelehnt: ' . $prefix, $text($result));
            $pdo->exec("DELETE FROM cms_content_types WHERE slug = 'ok_b'");
        }
    }
    $result = $typePost(['action' => 'save', 'id' => '0', 'label' => 'X', 'key' => 'referenz_', 'route_prefix' => 'unterstrich'] + $allFlags);
    T::same(0, (int) $one("SELECT COUNT(*) FROM cms_content_types WHERE slug = 'referenz_'"), 'Schlüssel mit Unterstrich am Ende abgelehnt: teilte sich die Rechte mit „referenz“', $text($result));
    $pdo->exec("DELETE FROM cms_content_types WHERE slug = 'referenz_'");
    $savePage = static fn (string $slug): array => $site->request('/admin/pages?action=edit', $jar, ['csrf_token' => LiveSite::csrfToken($site->request('/admin/pages?action=edit', $jar)['body'], 'id="pageForm"'), 'action' => 'save', 'id' => '0', 'editor_locale' => 'de', 'title' => 'Verdeckte Seite', 'slug' => $slug, 'status' => 'published', 'content' => '']);
    $page = $savePage('referenzen');
    T::same(0, (int) $one("SELECT COUNT(*) FROM cms_pages WHERE slug = 'referenzen'"), 'Seite unter der Adresse einer Übersicht abgelehnt', $text($page));
    T::check(str_contains($page['body'], 'Übersicht des Inhaltstyps'), 'Meldung nennt den Inhaltstyp', $text($page));
    $savePage('freie-seite');
    T::same(1, (int) $one("SELECT COUNT(*) FROM cms_pages WHERE slug = 'freie-seite'"), 'Gegenprobe: Seite unter freier Adresse gespeichert');
    $repository = ContentTypeRepository::getInstance();
    $repository->forget();
    require_once ABSPATH . 'admin/modules/hub/HubSitesModule.php';
    $hubSlug = new ReflectionMethod(HubSitesModule::class, 'buildUniqueHubSlug');
    T::same(['referenzen-2', 'freier-hub'], [$hubSlug->invoke(new HubSitesModule(), 'Referenzen'), $hubSlug->invoke(new HubSitesModule(), 'Freier Hub')], 'Hub-Site weicht der Übersicht aus');

    $id = static fn (string $title): int => (int) $one('SELECT id FROM cms_content_entries WHERE title = ? ORDER BY id DESC LIMIT 1', [$title]);
    $entryPost(['title' => 'Alpha', 'title_en' => 'Alpha', 'slug' => 'alpha', 'slug_en' => 'bar-en', 'status' => 'published']);
    $entryPost(['title' => 'Beta', 'slug' => 'bar-en', 'status' => 'published']);
    T::same(0, $id('Beta'), 'deutscher Slug darf nicht der englische eines anderen Eintrags sein');

    $entryPost(['title' => 'Umbenannt', 'slug' => 'frei', 'status' => 'published']);
    $entryPost(['id' => (string) $id('Umbenannt'), 'title' => 'Umbenannt', 'slug' => 'frei-neu', 'status' => 'published']);
    T::same(301, $site->request('/referenzen/frei')['status'], 'Umbenennen leitet weiter');
    $entryPost(['title' => 'Nachfolger', 'slug' => 'frei', 'status' => 'draft']);
    T::same(301, $site->request('/referenzen/frei')['status'], 'Entwurf lässt die Weiterleitung bestehen');
    $entryPost(['id' => (string) $id('Nachfolger'), 'title' => 'Nachfolger', 'slug' => 'frei', 'status' => 'published']);
    T::same(200, $site->request('/referenzen/frei')['status'], 'neuer Eintrag gewinnt gegen die automatische Weiterleitung');

    $entryPost(['title' => 'Papier A', 'slug' => 'papier', 'status' => 'published']);
    $entryPost(['action' => 'bulk', 'bulk_action' => 'trash', 'ids' => [(string) $id('Papier A')]]);
    $entryPost(['title' => 'Papier B', 'slug' => 'papier', 'status' => 'published']);
    $entryPost(['id' => (string) $id('Papier B'), 'title' => 'Papier B', 'slug' => 'papier-b', 'status' => 'published']);
    $entryPost(['action' => 'bulk', 'bulk_action' => 'restore', 'ids' => [(string) $id('Papier A')]]);
    T::same(200, $site->request('/referenzen/papier')['status'], 'wiederhergestellter Eintrag gewinnt gegen die automatische Weiterleitung');

    $pdo->exec("INSERT INTO cms_redirect_rules (source_path, site_scope, target_url, redirect_type, is_active, notes) VALUES ('/referenzen/kampagne', '', '/blog', 302, 1, 'Kampagne')");
    $result = $entryPost(['title' => 'Kampagne', 'slug' => 'kampagne', 'status' => 'published']);
    T::check($id('Kampagne') === 0 && str_contains($result['body'], 'Weiterleitung'), 'Slug mit eingerichteter Weiterleitung abgelehnt', $text($result));
    $entryPost(['id' => (string) $id('Nachfolger'), 'title' => 'Nachfolger', 'slug' => 'kampagne', 'status' => 'published']);
    T::same(1, (int) $one("SELECT is_active FROM cms_redirect_rules WHERE source_path = '/referenzen/kampagne'"), 'eingerichtete Weiterleitung bleibt aktiv');
});

T::run('Prüfung Welle 2: Freigabe und Papierkorb eigener Einträge', static function () use ($site, $entryPost, $one, $pdo, $text, $editor, $status): void {
    $author = $site->login('autor', 'Autor-2026!xyz');
    $entryPost(['title' => 'Terminiert', 'status' => 'published'], $author);
    $id = (int) $one("SELECT id FROM cms_content_entries WHERE title = 'Terminiert'");
    $pdo->exec("UPDATE cms_content_entries SET status = 'published', published_at = '" . date('Y-m-d H:i:s', time() + 172800) . "' WHERE id = {$id}");
    $moveUp = static fn () => $entryPost(['id' => (string) $id, 'title' => 'Terminiert', 'slug' => 'terminiert', 'status' => 'published', 'published_date' => date('Y-m-d', time() - 86400), 'published_time' => '10:00', 'content' => $editor('Ungeprüft')], $author);
    $moveUp();
    T::check($status($id) === 'published' && (int) $one("SELECT published_at > NOW() FROM cms_content_entries WHERE id = {$id}") === 1 && !str_contains((string) $one("SELECT content FROM cms_content_entries WHERE id = {$id}"), 'Ungeprüft'), 'mit Freigabepflicht (4.5.0) bleiben Termin und Text, die Änderung wartet in der Arbeitsfassung');
    // Wie nach einem Update: ohne die Freigabepflicht der Neuinstallationen.
    $pdo->exec("DELETE FROM cms_content_drafts");
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
    $moveUp();
    T::same(['pending', 404], [$status($id), $site->request('/referenzen/terminiert')['status']], 'geplanter Eintrag: vorziehen braucht eine Freigabe');
    $pdo->exec("UPDATE cms_content_entries SET status = 'published', published_at = '" . date('Y-m-d H:i:s', time() + 172800) . "' WHERE id = {$id}");
    $revision = (int) $one('SELECT MIN(id) FROM cms_content_entry_revisions WHERE entry_id = ?', [$id]);
    $before = $one('SELECT content FROM cms_content_entries WHERE id = ?', [$id]);
    $entryPost(['action' => 'restore_revision', 'id' => (string) $id, 'revision_id' => (string) $revision], $author);
    T::same($before, $one('SELECT content FROM cms_content_entries WHERE id = ?', [$id]), 'geplanter Eintrag: Fassung nur mit Freigaberecht zurücksetzen');

    $pdo->exec("UPDATE cms_content_entries SET published_at = NOW() - INTERVAL 1 DAY WHERE id = {$id}");
    $entryPost(['id' => (string) $id, 'title' => 'Terminiert', 'slug' => 'terminiert', 'status' => 'published', 'content' => $editor('Nachtrag')], $author);
    T::same('published', $status($id), 'veröffentlichter eigener Eintrag bleibt ohne neue Freigabe änderbar');
    $entryPost(['action' => 'bulk', 'bulk_action' => 'trash', 'ids' => [(string) $id]]);
    $result = $entryPost(['action' => 'bulk', 'bulk_action' => 'restore', 'ids' => [(string) $id]], $author);
    T::same('trash', $status($id), 'von der Verwaltung gelöscht: Autor holt den Eintrag nicht zurück', $text($result));
    $entryPost(['action' => 'bulk', 'bulk_action' => 'restore', 'ids' => [(string) $id]]);
    $entryPost(['action' => 'bulk', 'bulk_action' => 'trash', 'ids' => [(string) $id]], $author);
    $entryPost(['action' => 'bulk', 'bulk_action' => 'restore', 'ids' => [(string) $id]], $author);
    T::same('published', $status($id), 'selbst gelöscht: Autor stellt wieder her');
});

T::run('Prüfung Welle 2: Werte, Import und fehlende Tabellen', static function () use ($site, $jar, $entryPost, $one, $pdo, $text, $editor): void {
    $entryPost(['title' => 'Bereiche', 'slug' => 'bereiche', 'excerpt' => 'K', 'content' => $editor('Bleibt'), 'featured_image' => '/uploads/a.jpg']);
    $id = (int) $one("SELECT id FROM cms_content_entries WHERE slug = 'bereiche'");
    $entryPost(['id' => (string) $id, 'title' => 'Bereiche', 'slug' => 'bereiche']);
    $row = $pdo->query("SELECT content, excerpt, featured_image FROM cms_content_entries WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
    T::check(str_contains((string) $row['content'], 'Bleibt') && $row['excerpt'] === 'K' && $row['featured_image'] === '/uploads/a.jpg', 'nicht gesendete Bereiche behalten ihren Wert', (string) json_encode($row));
    $entryPost(['id' => (string) $id, 'title' => 'Bereiche', 'slug' => 'bereiche', 'content' => '', 'excerpt' => '', 'featured_image' => '']);
    T::same([null, '', null], array_values($pdo->query("SELECT content, COALESCE(excerpt, '') AS excerpt, featured_image FROM cms_content_entries WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC)), 'leer gesendete Bereiche werden geleert');

    $repository = ContentTypeRepository::getInstance();
    $repository->forget();
    $context = static fn (string $strategy, array $types = []): ImportContext => new ImportContext($strategy, 1, false, [], '', ['upload_url' => '/uploads', 'types' => $types]);
    $entries = new ContentEntryExchangeProvider();
    $long = str_repeat('a', 180) . 'bcdefg';
    $entryPost(['title' => 'Lang', 'slug' => $long]);
    T::same(1, (int) $one('SELECT COUNT(*) FROM cms_content_entries WHERE slug = ?', [$long]), 'Slug mit 186 Zeichen gespeichert');
    T::same('updated', $entries->import(['id' => 901, 'content_type' => 'referenz', 'title' => 'Lang', 'slug' => $long], $context('overwrite'))->status, 'langer Slug beim Import wiedererkannt');
    T::same('renamed', $entries->import(['id' => 902, 'content_type' => 'referenz', 'title' => 'Kreuz', 'slug' => 'bar-en'], $context('overwrite'))->status, 'Import: Slug, der englisch vergeben ist, weicht aus');

    $groups = new \CMS\Services\Exchange\CustomFieldGroupExchangeProvider();
    $group = ['id' => 1, 'name' => 'Nur neuer Typ', 'slug' => 'nur-neuer-typ', 'targets' => ['kommt_noch'], 'fields' => []];
    T::same(['create', 'invalid'], [$groups->preview($group, $context('skip', ['content_type' => 1]))->action, $groups->preview($group, $context('skip'))->action], 'Vorschau: Feldgruppe eines Typs aus demselben Paket ist gültig');
    T::same('failed', $groups->import($group, $context('skip', ['content_type' => 1]))->status, 'Import lehnt die Gruppe ohne den Typ ab');

    // Der Registry-Stand dieses Prozesses entspricht dem während eines Imports.
    \CMS\Services\FeatureHooks\ContentTypeHooks::register();
    $registry = \CMS\Services\ContentTypes\ContentTypeRegistry::getInstance();
    $record = ['key' => 'termin', 'label' => 'Termine', 'route_prefix' => 'termine', 'search' => false, 'sitemap' => false, 'is_active' => true] + array_fill_keys(['content', 'excerpt', 'image', 'archive'], true);
    $types = new ContentTypeExchangeProvider();
    $types->import($record, $context('overwrite'));
    $off = $registry->searchProvider('termin');
    $types->import(['search' => true, 'sitemap' => true] + $record, $context('overwrite'));
    T::same([true, true, true], [$off === null, $registry->searchProvider('termin') !== null, isset($registry->sitemapProviders()['termin'])], 'Überschreiben meldet Suche und Sitemap ab und wieder an');
    T::check($registry->trashProvider('termin') !== null, 'Papierkorb bleibt angemeldet');

    $targets = (string) file_get_contents(ABSPATH . 'admin/modules/settings/SettingsModule.php');
    foreach (['content', 'content_en', 'excerpt', 'excerpt_en', 'featured_image', 'custom_fields_json'] as $column) {
        T::check(str_contains($targets, "['table' => 'content_entries', 'column' => '{$column}']"), 'Domainwechsel erfasst content_entries.' . $column);
    }

    $pdo->exec("UPDATE cms_content_entries SET status = 'pending' WHERE id = {$id}");
    $dashboard = $site->request('/admin', $jar)['body'];
    T::check(preg_match('/Bereiche<\/span>\s*<span[^>]*>\s*(?:Referenz|Projekte?)/u', $dashboard) === 1, 'Dashboard nennt den Typ des wartenden Eintrags', substr((string) strstr($dashboard, 'Bereiche'), 0, 200));

    $registry->register($entries);
    $pdo->exec('RENAME TABLE cms_content_entries TO cms_content_entries_weg');
    try {
        T::same(200, $site->request('/admin/content-types', $jar)['status'], 'Typliste lädt auch ohne Eintragstabelle');
        $method = new ReflectionMethod(\CMS\Services\Exchange\ContentExchangeService::class, 'authors');
        T::check($method->invoke(new \CMS\Services\Exchange\ContentExchangeService()) !== [], 'Autoren der Seiten bleiben im Manifest');
    } finally {
        $pdo->exec('RENAME TABLE cms_content_entries_weg TO cms_content_entries');
    }
});

T::run('Abschalten und Löschen eines Typs', static function () use ($site, $jar, $typePost, $entryPost, $one, $pdo, $allFlags, $text, &$state): void {
    $typePost(['action' => 'save', 'id' => (string) $one("SELECT id FROM cms_content_types WHERE slug = 'termin'"), 'label' => 'Termine', 'route_prefix' => 'termine'] + array_diff_key($allFlags, ['is_active' => 1]));
    T::same([404, 404], [$site->request('/termine')['status'], $site->request('/termine/sommerfest')['status']], 'abgeschaltet: keine öffentlichen Adressen');
    T::same(200, $site->request('/admin/content-entries?type=termin', $jar)['status'], 'Einträge bleiben im Admin erreichbar');
    T::check(!str_contains($site->request('/search?q=Sommerfest')['body'], '/termine/sommerfest'), 'nicht mehr in der Suche');
    $typePost(['action' => 'save', 'id' => (string) $one("SELECT id FROM cms_content_types WHERE slug = 'termin'"), 'label' => 'Termine', 'route_prefix' => 'termine'] + $allFlags);
    T::check(str_contains($site->request('/search?q=Sommerfest')['body'], '/termine/sommerfest'), 'wieder aktiv: Suche ohne Neuaufbau');
    $event = (string) $one("SELECT id FROM cms_content_entries WHERE slug = 'sommerfest'");
    $entryPost(['action' => 'bulk', 'bulk_action' => 'trash', 'ids' => [$event]], null, 'termin');
    $entryPost(['action' => 'bulk', 'bulk_action' => 'delete_permanently', 'ids' => [$event], 'confirmed' => '1'], null, 'termin');
    $site->grant('author', 'edit_content_termin');
    $deleted = $typePost(['action' => 'delete', 'id' => (string) $one("SELECT id FROM cms_content_types WHERE slug = 'termin'"), 'confirmed' => '1']);
    T::same([0, 0], [(int) $one("SELECT COUNT(*) FROM cms_content_types WHERE slug = 'termin'"), (int) $one("SELECT COUNT(*) FROM cms_role_permissions WHERE capability = 'edit_content_termin'")], 'leerer Typ samt Rechten gelöscht', $text($deleted));
    T::same(404, $site->request('/termine')['status'], 'Adresse wieder frei');
});

T::run('Theme-Vorlage gewinnt gegen die Kernvorlage', static function () use ($site, $one, &$state): void {
    // `themes` ist ein Verweis auf das Repository: in der Wegwerf-Installation durch eine Kopie ersetzen.
    $themes = $site->dir . '/themes';
    $source = (string) realpath($themes);
    if (is_link($themes)) {
        unlink($themes);
        mkdir($themes);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
            $target = $themes . substr($file->getPathname(), strlen($source));
            $file->isDir() ? mkdir($target) : copy($file->getPathname(), $target);
        }
    }
    $theme = $themes . '/cms-default/content-types/referenz';
    if (!str_starts_with((string) realpath($themes . '/cms-default'), (string) realpath($site->dir))) {
        T::check(false, 'Theme-Kopie liegt außerhalb der Wegwerf-Installation');

        return;
    }
    mkdir($theme, 0777, true);
    file_put_contents($theme . '/single.php', '<?php echo \'<main id="eigene-vorlage">\' . htmlspecialchars($entry[\'title\']) . \'</main>\';');
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            @unlink($file);
        }
    }
    T::check(str_contains($site->request('/referenzen/' . $state['slug'])['body'], 'id="eigene-vorlage"'), 'content-types/<schlüssel>/single.php');
});

if (T::$verbose) {
    echo implode("\n", preg_grep('/Accepted|Closing|poll event|\[(200|30\d|404)\]/', explode("\n", $site->logs()), PREG_GREP_INVERT));
}
T::run('Protokolle', static function () use ($site): void {
    $logs = $site->logs();
    $bad = array_values(array_filter(explode("\n", is_array($logs) ? implode("\n", $logs) : (string) $logs), static fn (string $line): bool => preg_match('/PHP (Fatal|Warning|Deprecated|Notice)|Uncaught|content\.types|\[ERROR\]/i', $line) === 1
        // Der Test „fehlende Tabellen“ entfernt die Tabelle absichtlich.
        && !(str_contains($line, 'Einträge eigener Inhaltstypen nicht lesbar') && str_contains($line, '42S02'))));
    T::same([], array_slice($bad, 0, 5), 'keine PHP-Meldungen und keine Warnungen des Kanals content.types');
});

T::finish();
