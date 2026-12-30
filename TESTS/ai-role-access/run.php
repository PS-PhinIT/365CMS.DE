<?php
/**
 * KI-Funktionen für Rollen ohne Admin-Status (4.4.3, F8-8) in einer Wegwerf-Installation, Anbieter `mock` (lokal, ohne Netz).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('airoles');
$pdo = $site->pdo();
$site->request('/');
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$pdo->exec("INSERT INTO cms_content_types (slug, label, route_prefix, settings_json, is_active) VALUES ('referenz', 'Referenzen', 'referenzen', '{\"content\":true,\"excerpt\":true}', 1), ('termin', 'Termine', 'termine', '{\"content\":true,\"excerpt\":true}', 1)");
$site->grant('author', 'edit_content_referenz');
foreach (['autor' => 'author', 'redaktion' => 'editor', 'gast' => 'member'] as $name => $role) {
    $site->createUser($name, 'Konto-2026!xyz', $role, $name . '@example.test');
}
$editUrl = '/admin/content-entries?type=referenz&action=edit';
$blocks = static fn (string ...$texts): string => (string) json_encode(['blocks' => array_map(static fn (string $text): array => ['type' => 'paragraph', 'data' => ['text' => $text]], $texts)], JSON_UNESCAPED_UNICODE);
$token = static fn (string $jar): string => preg_match('/data-ai-assist[^>]*data-token="([^"]+)"/', $site->request($editUrl, $jar)['body'], $m) === 1 ? $m[1] : '';
$ask = static function (string $jar, string $token, array $post) use ($site): array {
    $response = $site->request('/admin/ai-assist', $jar, $post + ['csrf_token' => $token, 'type' => 'referenz', 'locale' => 'de', 'title' => 'Titel', 'excerpt' => '', 'editor_data' => '']);

    return ['status' => $response['status']] + (json_decode($response['body'], true) ?: []);
};
$saveQuotas = static function (array $roles) use ($site, $admin): array {
    $page = $site->request('/admin/ai-settings', $admin)['body'];

    return $site->request('/admin/ai-settings', $admin, ['csrf_token' => LiveSite::csrfToken($page, 'name="csrf_token"'), 'action' => 'save_quotas', 'role_quotas' => $roles]);
};
$autor = (string) $site->login('autor', 'Konto-2026!xyz');

T::run('Ab Werk: Funktion aus, keine Schaltfläche, Endpunkt zu', static function () use ($site, $admin, $autor, $editUrl, $ask, $token): void {
    $page = $site->request($editUrl, $admin);
    T::check($page['status'] === 200 && !str_contains($page['body'], 'data-ai-task="summary"') && str_contains($page['body'], 'data-ai-task="translate"'), 'Admin: nur die eingeschaltete Übersetzung', (string) $page['status']);
    $page = $site->request($editUrl, $autor);
    T::check($page['status'] === 200 && !str_contains($page['body'], 'data-ai-'), 'Autor: keine Schaltfläche', (string) $page['status']);
    T::check($ask($autor, $token($admin), ['task' => 'translate'])['status'] !== 200, 'Autor: Endpunkt zu');
});

$site->runPhp('CMS\Services\AI\AiSettingsService::getInstance()->saveFeatures(array_replace(CMS\Services\AI\AiSettingsService::getInstance()->getFeatures(), ["ai_summary_enabled" => true, "ai_rewrite_enabled" => true])); echo "ok";');

T::run('Admin: vorschlagen, überarbeiten, übersetzen', static function () use ($admin, $token, $ask, $blocks): void {
    $csrf = $token($admin);
    T::check($csrf !== '', 'Token im Editor');
    $data = $ask($admin, $csrf, ['task' => 'summary', 'editor_data' => $blocks('Die neue <b>Halle</b> steht. Sie ist groß.', 'Zweiter Absatz.')]);
    T::same([200, 'Die neue Halle steht.'], [$data['status'], $data['text'] ?? null], 'Vorschlag aus dem Inhalt, ohne HTML', T::export($data));
    T::same('Alter Text.', $ask($admin, $csrf, ['task' => 'rewrite', 'excerpt' => 'Alter Text.'])['text'] ?? null, 'überarbeitet (Attrappe gibt den Text zurück)');
    T::same([422, 'Der Kurztext ist noch leer.'], array_values(array_intersect_key($ask($admin, $csrf, ['task' => 'rewrite']), ['status' => 1, 'error' => 1])), 'leerer Kurztext');
    T::same(422, $ask($admin, $csrf, ['task' => 'summary', 'editor_data' => '{kaputt'])['status'], 'beschädigter Inhalt');
    $first = $ask($admin, $csrf, ['task' => 'translate', 'title' => 'Die Halle', 'editor_data' => '{"blocks":[]}', 'chunk_total' => '2']);
    T::check($first['status'] === 200 && ($first['translation']['title'] ?? '') !== '' && ($first['chunk']['session'] ?? '') !== '', 'Übersetzung beginnt', T::export($first));
    $second = $ask($admin, $csrf, ['task' => 'translate', 'title' => '', 'editor_data' => $blocks('Ein Absatz.'), 'chunk_session' => $first['chunk']['session'] ?? '']);
    T::check($second['status'] === 200 && count($second['translation']['content_data']['blocks'] ?? []) === 1, 'nächster Block', T::export($second));
    T::same(403, $ask($admin, 'falsch', ['task' => 'summary'])['status'], 'falsches Token');
    T::same(403, $ask($admin, $csrf, ['task' => 'outline'])['status'], 'unbekannte Aufgabe');
});

T::run('Kontingent je Rolle öffnet die Funktion', static function () use ($site, $pdo, $autor, $admin, $saveQuotas, $editUrl, $token, $ask, $blocks): void {
    $settings = $site->request('/admin/ai-settings', $admin)['body'];
    T::check(str_contains($settings, 'role_quotas[author][requests]') && !str_contains($settings, 'role_quotas[admin]'), 'Kontingente in den KI-Einstellungen, ohne Admin');
    T::check($saveQuotas(['author' => ['requests' => '2', 'chars' => '600'], 'editor' => ['requests' => '', 'chars' => '900'], 'admin' => ['requests' => '1'], 'x"y' => ['requests' => '1']])['status'] < 400, 'gespeichert');
    $roles = json_decode($site->runPhp('echo json_encode(CMS\Services\AI\AiSettingsService::getInstance()->getQuotas()["roles"]);'), true);
    T::same(['author' => ['requests' => 2, 'chars' => 600]], $roles, 'nur Rollen mit Anfragen, ohne Admin und ungültige Namen');
    T::check(!str_contains($site->request($editUrl, $autor)['body'], 'data-ai-'), 'Kontingent ohne Recht genügt nicht');
    $site->grant('author', 'use_ai_summary');
    $autor = (string) $site->login('autor', 'Konto-2026!xyz');
    $body = $site->request($editUrl, $autor)['body'];
    T::check(str_contains($body, 'data-ai-task="summary"') && !str_contains($body, 'data-ai-task="rewrite"') && !str_contains($body, 'data-ai-task="translate"'), 'nur die erlaubte Aufgabe');
    $csrf = $token($autor);
    $text = $blocks('Kurzer Text.');
    T::same(200, $ask($autor, $csrf, ['task' => 'summary', 'editor_data' => $text])['status'], 'Autor: Vorschlag');
    T::same(403, $ask($autor, $csrf, ['task' => 'rewrite', 'excerpt' => 'x'])['status'], 'Autor: andere Aufgabe zu');
    T::same(403, $ask($autor, $csrf, ['task' => 'summary', 'type' => 'termin', 'editor_data' => $text])['status'], 'Autor: fremder Inhaltstyp zu');
    $long = $ask($autor, $csrf, ['task' => 'summary', 'editor_data' => $blocks(str_repeat('Langer Text. ', 60))]);
    T::check($long['status'] === 422 && str_contains((string) ($long['error'] ?? ''), 'Zeichenkontingent'), 'Zeichen der Rolle begrenzt, mit Meldung', T::export($long));
    T::same(200, $ask($autor, $csrf, ['task' => 'summary', 'editor_data' => $text])['status'], 'zweite Anfrage');
    $third = $ask($autor, $csrf, ['task' => 'summary', 'editor_data' => $text]);
    T::check($third['status'] === 422 && str_contains((string) ($third['error'] ?? ''), 'Kontingent'), 'dritte Anfrage über dem Kontingent der Rolle', T::export($third));
    T::same(200, $ask($admin, $token($admin), ['task' => 'summary', 'editor_data' => $text])['status'], 'Admin behält das allgemeine Kontingent');
    T::same(2, (int) $pdo->query("SELECT request_count FROM cms_ai_quota_usage q JOIN cms_users u ON u.id = q.user_id WHERE u.username = 'autor' AND scope_name = 'user_daily_requests'")->fetchColumn(), 'gezählt sind nur ausgeführte Anfragen');
});

T::run('Lange Übersetzung zählt je 40 Blöcke eine Anfrage', static function () use ($site, $pdo, $saveQuotas, $token, $ask, $blocks): void {
    $saveQuotas(['author' => ['requests' => '3', 'chars' => '2000000']]);
    $site->grant('author', 'use_ai_translation');
    $pdo->exec("DELETE FROM cms_ai_quota_usage");
    $autor = (string) $site->login('autor', 'Konto-2026!xyz');
    $csrf = $token($autor);
    $session = $ask($autor, $csrf, ['task' => 'translate', 'editor_data' => '{"blocks":[]}', 'chunk_total' => '121'])['chunk']['session'] ?? '';
    $done = 0;
    $last = [];
    while ($done < 121 && ($last = $ask($autor, $csrf, ['task' => 'translate', 'title' => '', 'editor_data' => $blocks('x'), 'chunk_session' => $session]))['status'] === 200) {
        $done++;
    }
    T::same(119, $done, 'nach drei Anfragen ist Schluss');
    T::check(str_contains((string) ($last['error'] ?? ''), 'Kontingent'), 'mit Meldung', T::export($last));
});

T::run('Übrige KI-Bereiche bleiben zu', static function () use ($site, $ask, $token, $admin, $blocks): void {
    $autor = (string) $site->login('autor', 'Konto-2026!xyz');
    foreach (['ai-settings', 'ai-services', 'ai-content-creator', 'ai-translate-editorjs', 'ai-generate-seo-metadata'] as $page) {
        T::check(in_array($site->request('/admin/' . $page, $autor)['status'], [302, 303, 403], true), $page);
    }
    $redaktion = (string) $site->login('redaktion', 'Konto-2026!xyz');
    T::check($ask($redaktion, $token($admin), ['task' => 'summary', 'editor_data' => $blocks('x')])['status'] !== 200, 'Redaktion: Recht aus der Standardrolle, aber kein Kontingent');
    T::check($ask((string) $site->login('gast', 'Konto-2026!xyz'), '', ['task' => 'summary'])['status'] !== 200, 'Mitglied');
    T::check(in_array($site->request('/admin/ai-assist', null, ['task' => 'summary'])['status'], [302, 303, 401, 403], true), 'ohne Anmeldung');
    T::check(str_contains($site->request('/admin/roles', $admin)['body'], 'braucht KI-Kontingent'), 'Kennzeichnung in der Rollenmatrix');
});

T::finish();
