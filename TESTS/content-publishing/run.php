<?php
/**
 * Veröffentlichen im Zusammenspiel (HTTP, echte Installation): Inhalte unter früher umbenannten Adressen und Profiltexte von
 * Mitgliedern.
 *
 * Braucht `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER` (LiveSite).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/content-publishing/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('publish');
$pdo = $site->pdo();
$admin = (string) $site->login('admin', LiveSite::ADMIN_PASSWORD);

// Vorlage für die Pflichtangaben der Veröffentlichungs-Checkliste
$pdo->exec("INSERT INTO cms_post_categories (id, name, slug) VALUES (77, 'Test', 'test')");
$complete = ['category_id' => '77', 'featured_image' => '/assets/images/365CMS.DE-LOGO.png', 'meta_description' => str_repeat('Beschreibung mit genug Text. ', 5)];

$save = static function (string $jar, string $kind, array $fields) use ($site): array {
    $url = '/admin/' . $kind . 's?action=edit' . (isset($fields['id']) ? '&id=' . $fields['id'] : '');
    $token = LiveSite::csrfToken($site->request($url, $jar)['body'], 'id="' . $kind . 'Form"');

    return $site->request($url, $jar, ['csrf_token' => $token, 'action' => 'save', 'editor_locale' => 'de', 'content' => ''] + $fields);
};

T::run('Neuer Inhalt unter einer früher umbenannten Adresse ist erreichbar', static function () use ($site, $pdo, $admin, $save, $complete): void {
    $rule = static fn (string $path): array => $pdo->query("SELECT is_active FROM cms_redirect_rules WHERE source_path = '{$path}'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['page' => ['alt-seite', ''], 'post' => ['alt-beitrag', '/blog']] as $kind => [$slug, $base]) {
        $save($admin, $kind, ['title' => 'Alt', 'slug' => $slug, 'status' => 'published'] + $complete);
        $id = (string) $pdo->query("SELECT id FROM cms_{$kind}s WHERE slug = '{$slug}'")->fetchColumn();
        $before = $site->request($base . '/' . $slug);
        $save($admin, $kind, ['id' => $id, 'title' => 'Alt', 'slug' => $slug . '-neu', 'status' => 'published'] + $complete);
        $moved = $site->request($base . '/' . $slug);
        T::check($before['status'] === 200 && $moved['status'] === 301, $kind . ': nach dem Umbenennen leitet die alte Adresse um', $before['status'] . '/' . $moved['status']);

        $save($admin, $kind, ['title' => 'Entwurf', 'slug' => $slug, 'status' => 'draft']);
        T::same(301, $site->request($base . '/' . $slug)['status'], $kind . ': ein Entwurf ändert daran nichts');
        $id = (string) $pdo->query("SELECT id FROM cms_{$kind}s WHERE slug = '{$slug}'")->fetchColumn();
        $save($admin, $kind, ['id' => $id, 'title' => 'Wieder da', 'slug' => $slug, 'status' => 'published'] + $complete);
        $now = $site->request($base . '/' . $slug);
        T::check($now['status'] === 200 && str_contains($now['body'], 'Wieder da'), $kind . ': der veröffentlichte Inhalt erscheint', (string) $now['status']);
        T::same(200, $site->request($base . '/' . $slug . '-neu')['status'], $kind . ': der umbenannte bleibt erreichbar');
    }
    $pdo->exec("INSERT INTO cms_redirect_rules (source_path, site_scope, target_url, redirect_type, is_active, notes) VALUES ('/von-hand', '', '/ziel', 301, 1, 'Kampagne')");
    $save($admin, 'page', ['title' => 'Von Hand', 'slug' => 'von-hand', 'status' => 'published']);
    T::same(['1'], array_map('strval', $rule('/von-hand')), 'eine von Hand eingerichtete Weiterleitung bleibt aktiv');
});

T::run('Profil: interne Block-Vorlagen bleiben verborgen, Fehler speichert nichts', static function () use ($site, $pdo): void {
    $pdo->exec("INSERT INTO cms_reusable_blocks (id, title, content, content_en, created_at, updated_at) VALUES (1, 'Intern', '{\"blocks\":[{\"type\":\"paragraph\",\"data\":{\"text\":\"INTERNER-TEXT\"}}]}', '', NOW(), NOW())");
    $id = $site->createUser('mitglied', 'Mitglied-Passwort-1!');
    $jar = (string) $site->login('mitglied', 'Mitglied-Passwort-1!');
    $bio = '{"blocks":[{"type":"paragraph","data":{"text":"Über mich"}},{"type":"reusableBlock","data":{"id":1}}]}';
    $send = static function (array $fields) use ($site, $jar, $id): string {
        $html = $site->request('/member/profile', $jar)['body'];
        preg_match('/value="profile_save"/', $html, $match, PREG_OFFSET_CAPTURE);
        $form = substr($html, (int) strrpos(substr($html, 0, $match[0][1] ?? 0), '<form'));
        $site->request('/member/profile', $jar, $fields + ['csrf_token' => LiveSite::csrfToken($form), 'action' => 'profile_save', 'username' => 'mitglied', 'email' => 'mitglied@example.test']);

        return $site->request('/author/user-' . $id, $jar)['body'];
    };
    $meta = static fn (string $key): string => (string) $pdo->query("SELECT meta_value FROM cms_user_meta WHERE user_id = {$id} AND meta_key = '{$key}'")->fetchColumn();
    $page = $send(['bio' => $bio, 'location' => 'Ulm']);
    T::check(str_contains($page, 'Über mich') && !str_contains($page, 'INTERNER-TEXT'), 'eigener Text erscheint, die Vorlage nicht');
    T::check(!str_contains($meta('bio'), 'reusableBlock'), 'der Block wird nicht gespeichert', $meta('bio'));
    $pdo->prepare("UPDATE cms_user_meta SET meta_value = ? WHERE user_id = ? AND meta_key = 'bio'")->execute([$bio, $id]);
    T::check(!str_contains($site->request('/author/user-' . $id, $jar)['body'], 'INTERNER-TEXT'), 'auch früher gespeicherte Blöcke bleiben ohne Wirkung');
    $send(['username' => 'admin', 'location' => 'Bonn']);
    T::same('Ulm', $meta('location'), 'vergebener Benutzername: auch der Ort bleibt unverändert');
});

T::finish();
