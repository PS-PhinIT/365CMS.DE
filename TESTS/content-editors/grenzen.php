<?php
/** Was Administratoren vorbehalten bleibt, lehnt auch der direkte Aufruf ab. */

declare(strict_types=1);

T::run('Alle übrigen Seiten der Verwaltung bleiben zu', static function () use ($r): void {
    $offen = ['posts', 'pages', 'editorial-calendar', 'translations', 'trash', 'accessibility-report', 'accessibility-check', 'content-notes-api', 'editorial-calendar-api', 'index', 'link-suggestions', 'list-views', 'post-editor-api'];
    $zu = [];
    foreach (glob(dirname(__DIR__, 2) . '/CMS/admin/*.php') ?: [] as $datei) {
        $name = basename($datei, '.php');
        if (in_array($name, $offen, true)) {
            continue;
        }
        $antwort = $r->holen('rita', '/admin/' . $name);
        $zu[$name] = $antwort['status'] === 302 && parse_url($antwort['location'], PHP_URL_PATH) === '/member/dashboard';
    }
    T::check(count($zu) > 90, 'Seiten geprüft', (string) count($zu));
    T::same([], array_keys(array_filter($zu, static fn (bool $ja): bool => !$ja)), 'jede andere Seite leitet um');
});

T::run('Vorbehaltene Aktionen auf offenen Seiten', static function () use ($r, $news): void {
    $token = LiveSite::pageToken($r->holen('rita', '/admin/posts')['body']);
    $kategorien = $r->wert('SELECT COUNT(*) FROM cms_post_categories');
    T::check($token !== '', 'Token der Liste');
    $r->holen('rita', '/admin/posts', ['csrf_token' => $token, 'action' => 'save_category', 'name' => 'Untergeschoben', 'slug' => 'untergeschoben', 'cat_name' => 'Untergeschoben', 'cat_slug' => 'untergeschoben']);
    $r->holen('rita', '/admin/posts', ['csrf_token' => LiveSite::pageToken($r->holen('rita', '/admin/posts')['body']), 'action' => 'delete_category', 'cat_id' => (string) $news, 'id' => (string) $news]);
    T::same($kategorien, $r->wert('SELECT COUNT(*) FROM cms_post_categories'), 'Kategorien unverändert');

    $papierkorb = $r->holen('rita', '/admin/trash')['body'];
    T::check(!str_contains($papierkorb, 'save_retention'), 'Papierkorb ohne Formular für die Frist');
    $vorher = $r->wert("SELECT GROUP_CONCAT(option_name, option_value) FROM cms_settings WHERE option_name LIKE '%trash%'");
    $antwort = $r->holen('rita', '/admin/trash', ['csrf_token' => LiveSite::pageToken($papierkorb) ?: $token, 'action' => 'save_retention', 'retention_days' => '1', 'trash_retention_days' => '1']);
    T::check(in_array($antwort['status'], [302, 303], true), 'Antwort auf die Frist', (string) $antwort['status']);
    T::same($vorher, $r->wert("SELECT GROUP_CONCAT(option_name, option_value) FROM cms_settings WHERE option_name LIKE '%trash%'"), 'Frist unverändert');

    $uebersetzungen = $r->holen('rita', '/admin/translations')['body'];
    foreach (['view=terms', 'view=hub', 'view=glossary', 'save_locales', 'save_service'] as $teil) {
        T::check(!str_contains($uebersetzungen, $teil), 'Übersetzungen ohne ' . $teil);
    }
    $vorher = $r->wert("SELECT GROUP_CONCAT(option_name, option_value) FROM cms_settings WHERE option_name LIKE '%local%' OR option_name LIKE '%transl%'");
    foreach (['save_locales', 'save_terms', 'save_hub', 'save_service', 'save_glossary', 'import_glossary', 'translate_batch', 'suggest_terms'] as $aktion) {
        $r->holen('rita', '/admin/translations', ['csrf_token' => LiveSite::pageToken($r->holen('rita', '/admin/translations')['body']), 'action' => $aktion, 'locales' => 'fr']);
        $seite = $r->holen('rita', '/admin/translations')['body'];
        T::check(str_contains($seite, 'Administrator') || str_contains($seite, 'nicht erlaubt'), 'Übersetzungen: ' . $aktion . ' abgelehnt');
    }
    T::same($vorher, $r->wert("SELECT GROUP_CONCAT(option_name, option_value) FROM cms_settings WHERE option_name LIKE '%local%' OR option_name LIKE '%transl%'"), 'Einstellungen unverändert');
});

T::run('Ohne Token schreibt keine Schnittstelle', static function () use ($r, $beitrag): void {
    foreach (['/admin/post-editor-api' => ['action' => 'lock_ping', 'content_type' => 'post', 'content_id' => (string) $beitrag['news']], '/admin/content-notes-api' => ['action' => 'create', 'content_type' => 'post', 'content_id' => (string) $beitrag['news'], 'locale' => 'de', 'body' => 'x'],
        '/admin/editorial-calendar-api' => ['action' => 'move', 'type' => 'post', 'id' => (string) $beitrag['news']], '/admin/link-suggestions' => ['content_type' => 'post', 'locale' => 'de', 'segments' => '[]', 'links' => '[]'],
        '/api/media' => ['action' => 'upload_image', 'content_type' => 'post']] as $weg => $werte) {
        T::same(403, $r->holen('rita', $weg, $werte, ['Accept: application/json'])['status'], $weg);
    }
});

T::run('„Als Benutzer ansehen“ lässt Konten mit content.editors nicht zu', static function () use ($r): void {
    $r->konto('nur', 'nur_editoren', ['content.editors', 'read']);
    $r->konto('leserin', 'leser', ['read']);
    $r->pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('view_as_enabled', '1', 1) ON DUPLICATE KEY UPDATE option_value = '1'");
    foreach (['rita' => '/admin/users', 'nur' => '/admin/users', 'leserin' => '/'] as $konto => $ziel) {
        $jar = (string) $r->site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
        $weg = '/admin/users?action=edit&id=' . $r->id[$konto];
        $token = LiveSite::csrfToken($r->site->request($weg, $jar)['body'], 'name="username"');
        $start = $r->site->request($weg, $jar, ['csrf_token' => $token, 'action' => 'view_as', 'id' => (string) $r->id[$konto], 'view_as_reason' => 'Prüfung der Ansicht', 'view_as_password' => LiveSite::ADMIN_PASSWORD]);
        T::same([303, $ziel], [$start['status'], (string) parse_url($start['location'], PHP_URL_PATH)], $konto);
    }
    $r->pdo->exec("UPDATE cms_settings SET option_value = '0' WHERE option_name = 'view_as_enabled'");
});
