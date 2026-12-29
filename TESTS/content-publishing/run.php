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

T::run('Kategorie- und Schlagwortarchiv: große Listen vollständig, ohne Doppelte und in Reihenfolge', static function () use ($site, $pdo): void {
    // Hauptkategorie, Unterkategorie und Zusatzkategorie; je drei Beiträge teilen sich ein Datum. Jeder zehnte ist Entwurf, geplant
    // oder ein Altbeitrag nur mit englischer Adresse und darf nirgends erscheinen.
    $pdo->exec("INSERT INTO cms_post_categories (id, name, slug, parent_id) VALUES (9080, 'Archiv', 'archiv', NULL), (9081, 'Unter', 'archiv-unter', 9080), (9082, 'Fremd', 'archiv-fremd', NULL)");
    $pdo->exec("INSERT INTO cms_post_tags (id, name, slug) VALUES (9080, 'Archiv', 'archiv')");
    $visible = [];
    for ($n = 1; $n <= 330; $n++) {
        $id = 5000 + $n;
        $kind = $n % 10 === 0 ? ['draft', 'planned', 'english'][intdiv($n, 10) % 3] : 'visible';
        $date = $kind === 'planned' ? 'NOW() + INTERVAL 9 DAY' : "'2025-01-01' + INTERVAL " . intdiv($n, 3) . ' HOUR';
        $category = [9080, 9081, 9082][$n % 3];
        $pdo->exec("INSERT INTO cms_posts (id, title, slug, slug_en, content, author_id, category_id, status, published_at, created_at) VALUES ({$id}, 'Archivbeitrag {$n}', 'archivbeitrag-{$n}', '"
            . ($kind === 'english' ? 'archive-post-' . $n : '') . "', '<p>Text</p>', 1, {$category}, '" . ($kind === 'draft' ? 'draft' : 'published') . "', {$date}, NOW())");
        $pdo->exec("INSERT INTO cms_post_tag_rel (post_id, tag_id, sort_at) SELECT id, 9080, published_at FROM cms_posts WHERE id = {$id}");
        if ($category === 9082) {
            $pdo->exec("INSERT INTO cms_post_category_rel (post_id, category_id) VALUES ({$id}, 9080), ({$id}, 9081)");
        }
        if ($kind === 'visible') {
            $visible[$id] = intdiv($n, 3);
        }
    }
    uksort($visible, static fn (int $a, int $b): int => [$visible[$b], $b] <=> [$visible[$a], $a]);
    $expected = array_map(static fn (int $id): string => (string) ($id - 5000), array_keys($visible));

    $read = static function (string $path) use ($site): array {
        $found = [];
        for ($page = 1; $page <= 60; $page++) {
            $response = $site->request($path . '?page=' . $page);
            if ($response['status'] !== 200) {
                break;
            }
            // nur die Liste, nicht „Neueste Beiträge“ in der Seitenleiste
            preg_match('~class="content-main".*?class="pagination"~s', $response['body'], $main);
            preg_match_all('~/archivbeitrag-(\d+)["/?]~', $main[0] ?? '', $hits);
            $found = array_merge($found, array_values(array_unique($hits[1])));
        }

        return $found;
    };
    foreach (['/category/archiv', '/tag/archiv'] as $path) {
        T::same($expected, $read($path), $path . ': alle ' . count($expected) . ' sichtbaren Beiträge genau einmal, neueste zuerst');
    }
    T::check(count($expected) > 200, 'die Liste ist groß genug für den Weg über den Index');
});

T::finish();
