<?php
/**
 * Funde der Audit-Läufe zu 4.4.4: Mailversand, KI-Einstellungen, Updates, Sammelaktionen, Mediathek, Bestellungen, Webhooks.
 *
 * Teil 1 ohne Datenbank, Teil 2 mit `CMS_TEST_DB_*` gegen eine installierte Website.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
$repo = dirname(__DIR__, 2);
define('ABSPATH', $repo . '/CMS/');
spl_autoload_register(static function (string $class) use ($repo): void {
    $file = $repo . '/CMS/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'CMS\\') && is_file($file)) {
        require_once $file;
    }
});

use CMS\Services\AI\AiErrorText;
use CMS\Services\AI\AiSettingsService;
use CMS\Auth\SSO\EntraSettings;
use CMS\Http\RejectedInput;
use CMS\Services\FixedTextTranslator;
use CMS\Services\MarketplaceEndpoints;
use CMS\Services\PermalinkService;

T::run('Einstellungen: Unbrauchbares ersetzt nichts Gültiges', static function (): void {
    if (!function_exists('__')) {
        function __(string $key): string
        {
            return 'Nicht übernommen: {fields}.';
        }
    }
    $rejected = new RejectedInput();
    T::same('', $rejected->keep('A', '', '', 'alt'), 'bewusst geleert bleibt leer');
    T::same('neu', $rejected->keep('A', 'neu', 'neu', 'alt'), 'gültig wird übernommen');
    T::check($rejected->isEmpty() && $rejected->note() === '', 'ohne Ablehnung kein Hinweis');
    T::same('alt', $rejected->keep('Logo', 'javascript:x', '', 'alt'), 'ungültig: alter Wert');
    T::same(['success' => true, 'type' => 'warning', 'message' => 'Gespeichert. Nicht übernommen: Logo.'], $rejected->result('Gespeichert.'), 'Meldung nennt das Feld');

    $sso = static function (array $input): array {
        $rejected = new RejectedInput();
        $current = ['tenant_id' => '11111111-1111-1111-1111-111111111111', 'allowed_domains' => ['firma.example'], 'allowed_tenants' => []];

        return [EntraSettings::keepRejected($input, $current, $rejected), $rejected->isEmpty()];
    };
    T::same([['allowed_domains' => ['firma.example']], false], $sso(['allowed_domains' => 'firma example/']), 'SSO: Tippfehler hebt die Domain-Beschränkung nicht auf');
    T::same([['allowed_domains' => ''], true], $sso(['allowed_domains' => '']), 'SSO: bewusst geleert');
    T::same('11111111-1111-1111-1111-111111111111', $sso(['tenant_id' => 'kein-guid'])[0]['tenant_id'], 'SSO: ungültige Tenant-ID');

    T::same(['%category%', '{id}'], PermalinkService::unknownPlaceholders('/%category%/%year%/{id}/{slug}/%post_name%'), 'unbekannte Platzhalter');
    T::same([], PermalinkService::unknownPlaceholders('/wissen/%monthnum%/%postname%'), 'bekannte Platzhalter');

    $stored = ['plugin_marketplace_base_url' => 'https://a.example/p', 'plugin_registry_url' => 'https://a.example/p/index.json'];
    $resolve = static fn (array $post): string => MarketplaceEndpoints::resolve(MarketplaceEndpoints::resetDerivedPairs($post, $stored))['plugin_registry_url'];
    T::same(MarketplaceEndpoints::DEFAULTS['plugin_registry_url'], $resolve(['plugin_marketplace_base_url' => 'https://a.example/p', 'plugin_registry_url' => '']), 'Marketplace: Zurücksetzen gilt für das Paar');
    T::same('https://b.example/index.json', $resolve(['plugin_marketplace_base_url' => 'https://b.example', 'plugin_registry_url' => '']), 'Marketplace: neue Basis leitet weiter ab');
});

T::run('Feste Texte auf Englisch', static function (): void {
    T::same('Too many failed sign-in attempts. Please try again in 42 second(s).', FixedTextTranslator::translate('Zu viele fehlgeschlagene Anmeldeversuche. Bitte versuchen Sie es in 42 Sekunde(n) erneut.'), 'Muster mit Zahl');
    T::same('Unbekannter Text', FixedTextTranslator::translate('Unbekannter Text'), 'unbekannt bleibt');
});

T::run('KI: Ursache im Klartext, Mock nie als Ersatz', static function (): void {
    T::check(str_contains(AiErrorText::describe(new RuntimeException('x', 0, new RuntimeException('Provider: HTTP-Status 401'))), 'API-Schlüssel'), '401 nennt den Schlüssel');
    T::check(str_contains(AiErrorText::describe(new RuntimeException('HTTP-Status 429 key=geheim')), 'Limit'), '429 nennt das Limit');
    T::check(!str_contains(AiErrorText::describe(new RuntimeException('HTTP-Status 429 key=geheim')), 'geheim'), 'Anbietertext bleibt im Log');

    $settings = (new ReflectionClass(AiSettingsService::class))->newInstanceWithoutConstructor();
    $fallback = static fn (string $id): string => (string) (new ReflectionMethod($settings, 'normalizeFallbackProviderId'))->invoke($settings, $id, [
        ['id' => 'haupt', 'type' => 'openai'], ['id' => 'zweit', 'type' => 'openai'], ['id' => 'mock', 'type' => 'mock'],
    ], 'haupt');
    T::same(['', '', '', 'zweit'], array_map($fallback, ['', 'mock', 'haupt', 'zweit']), 'leer bleibt leer, Mock und aktiver Provider zählen nicht');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('audit444');
$pdo = $site->pdo();
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$value = static function (string $sql, array $params = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
};
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare('INSERT INTO cms_' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
/** Formular einer Adminseite absenden; liefert [Antwort, Folgeseite]. */
$act = static function (string $path, array $post, string $from = '') use ($site, $jar): array {
    // Ohne die Leiste „Ansichten“ über einer Liste (4.5.4): Sie hat ein eigenes Token.
    $html = (string) preg_replace('~<form method="post" action="/admin/list-views".*?</form>~s', '', $site->request($from !== '' ? $from : $path, $jar)['body']);
    preg_match_all('/<input[^>]*name="csrf_token"[^>]*value="([^"]+)"/', $html, $tokens);
    $answer = $site->request($path, $jar, $post + ['csrf_token' => (string) end($tokens[1])]);
    $next = $answer['location'] !== '' ? $site->request((string) preg_replace('~^https?://[^/]+~', '', $answer['location']), $jar) : $answer;

    return [$answer, html_entity_decode($next['body'])];
};

T::run('Mediathek: Verschieben überschreibt nichts und behält Alternativtexte', static function () use ($site, $act, $value, $insert): void {
    $uploads = $site->dir . '/uploads';
    foreach (['quelle', 'ziel'] as $folder) {
        mkdir($uploads . '/' . $folder);
    }
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    foreach (['quelle/a.png' => 'neu', 'quelle/b.png' => 'neu', 'quelle/c.png' => 'neu', 'ziel/a.png' => 'alt'] as $file => $mark) {
        file_put_contents($uploads . '/' . $file, $png . $mark);
    }
    $act('/admin/media?path=quelle', ['action' => 'bulk_items', 'bulk_action' => 'alt_text_update', 'item_paths_json' => '["quelle/b.png"]', 'alt_texts_json' => '{"quelle/b.png":"Ein Punkt"}']);
    T::same('Ein Punkt', $value("SELECT alt_text FROM cms_media WHERE filepath LIKE '%quelle/b.png'"), 'Alternativtext aus dem JSON-Feld gespeichert');

    [, $page] = $act('/admin/media?path=quelle', ['action' => 'move_item', 'old_path' => 'quelle/a.png', 'target_parent_path' => 'ziel']);
    T::same($png . 'alt', file_get_contents($uploads . '/ziel/a.png'), 'einzeln: vorhandene Datei unverändert');
    T::check(is_file($uploads . '/quelle/a.png') && str_contains($page, 'gibt es bereits'), 'Quelle bleibt, Meldung nennt den Grund');

    $act('/admin/media?path=quelle', ['action' => 'bulk_items', 'bulk_action' => 'move', 'item_paths_json' => '["quelle/a.png","quelle/b.png"]', 'target_parent_path' => 'ziel']);
    T::same([$png . 'alt', true, true], [file_get_contents($uploads . '/ziel/a.png'), is_file($uploads . '/quelle/a.png'), is_file($uploads . '/ziel/b.png')], 'Sammelaktion: gleicher Name übersprungen, Rest verschoben');
    T::same('Ein Punkt', $value("SELECT alt_text FROM cms_media WHERE filepath LIKE '%ziel/b.png'"), 'Alternativtext wandert mit');
    $act('/admin/media?path=quelle', ['action' => 'bulk_items', 'bulk_action' => 'move', 'item_paths' => ['quelle/c.png'], 'target_parent_path' => 'ziel']);
    T::check(is_file($uploads . '/ziel/c.png'), 'einzelne Felder ohne JavaScript gehen weiterhin');
});

T::run('Sammel-Veröffentlichen prüft Pflichtfelder', static function () use ($site, $act, $value, $insert): void {
    $group = $insert('custom_field_groups', ['name' => 'Quelle', 'slug' => 'quelle', 'target_types_json' => '["post","page"]']);
    $insert('custom_fields', ['group_id' => $group, 'name' => 'Quellenangabe', 'field_key' => 'quelle', 'type' => 'text', 'rules_json' => '{"required":true}']);
    foreach (glob($site->dir . '/cache/*.cache') ?: [] as $file) {
        unlink($file);
    }
    $category = $insert('post_categories', ['name' => 'Kategorie', 'slug' => 'kategorie-444']);
    $post = static fn (string $slug, array $extra = []): int => $insert('posts', $extra + ['title' => $slug, 'slug' => $slug, 'content' => '<p>x</p>', 'status' => 'draft', 'author_id' => 1,
        'category_id' => $category, 'featured_image' => '/uploads/x.png', 'meta_description' => str_repeat('Beschreibung ', 10) . '0123456789']);
    $page = static fn (string $slug, array $extra = []): int => $insert('pages', $extra + ['title' => $slug, 'slug' => $slug, 'content' => '<p>x</p>', 'status' => 'draft', 'author_id' => 1]);
    $filled = \CMS\Services\Content\CustomFields\CustomFieldValueBag::fromJson(null);
    $filled->set('quelle', 'Archiv');
    $fields = ['custom_fields_json' => $filled->toJson()];
    foreach (['posts' => $post, 'pages' => $page] as $type => $make) {
        $ids = [$make('leer-' . $type), $make('voll-' . $type, $fields)];
        [, $body] = $act('/admin/' . $type, ['action' => 'bulk', 'bulk_action' => 'publish', 'ids' => $ids]);
        T::same(['draft', 'published'], [$value('SELECT status FROM cms_' . $type . ' WHERE id = ?', [$ids[0]]), $value('SELECT status FROM cms_' . $type . ' WHERE id = ?', [$ids[1]])], $type . ': nur mit ausgefülltem Pflichtfeld');
        T::check(str_contains($body, 'leer-' . $type), $type . ': Meldung nennt den übersprungenen Inhalt');
    }
    $planned = $post('geplant', $fields + ['published_at' => date('Y-m-d H:i:s', time() + 864000)]);
    [, $body] = $act('/admin/posts', ['action' => 'bulk', 'bulk_action' => 'publish', 'ids' => [$planned]]);
    T::check(str_contains($body, '1 geplant'), 'geplanter Beitrag zählt als geplant');

    [$answer] = $act('/admin/posts', ['action' => 'bulk', 'bulk_action' => 'draft', 'ids' => [$planned], 'list_query' => '?status=draft&q=geplant&page=2&action=edit&id=1']);
    parse_str((string) parse_url($answer['location'], PHP_URL_QUERY), $query);
    T::same(['geplant', '2', null, null], [$query['q'] ?? null, $query['page'] ?? null, $query['action'] ?? null, $query['id'] ?? null], 'Suche und Seite bleiben, der Editor öffnet nicht');
});

T::run('Kommentare: mehr als 100 auf einmal, nie still gekürzt', static function () use ($act, $value, $insert, $pdo): void {
    $post = (int) $value('SELECT MIN(id) FROM cms_posts');
    $ids = [];
    for ($i = 0; $i < 201; $i++) {
        $ids[] = $insert('comments', ['post_id' => $post, 'author' => 'A', 'author_email' => 'a@example.test', 'content' => 'Text ' . $i, 'status' => 'pending']);
    }
    $act('/admin/comments', ['action' => 'bulk', 'bulk_action' => 'approve', 'ids' => $ids]);
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_comments WHERE status = 'approved'"), '201: abgelehnt statt gekürzt');
    $act('/admin/comments', ['action' => 'bulk', 'bulk_action' => 'approve', 'ids' => array_slice($ids, 0, 200)]);
    T::same(200, (int) $value("SELECT COUNT(*) FROM cms_comments WHERE status = 'approved'"), '200: alle');
    T::check(str_contains((string) $value("SELECT metadata FROM cms_audit_log WHERE action LIKE 'comments.bulk%' ORDER BY id DESC LIMIT 1"), '"ids"'), 'Protokoll nennt die Kommentare');
});

T::run('Pakete und Bestellungen: nichts Zugehöriges löschen', static function () use ($act, $value, $insert): void {
    $plan = $insert('subscription_plans', ['name' => 'Plus', 'slug' => 'plus-444', 'price_monthly' => 10, 'price_yearly' => 0]);
    $order = $insert('orders', ['order_number' => 'B-444', 'plan_id' => $plan, 'total_amount' => 10]);
    [, $body] = $act('/admin/packages', ['action' => 'delete', 'id' => $plan]);
    T::check(str_contains($body, 'deaktivieren statt löschen'), 'Paket mit Bestellung: Hinweis');
    T::same(1, (int) $value('SELECT COUNT(*) FROM cms_subscription_plans WHERE id = ?', [$plan]), 'Paket bleibt');

    $insert('invoices', ['invoice_number' => 'RE-444', 'sequence_key' => 't', 'sequence_number' => 1, 'order_id' => $order, 'issued_at' => '2026-01-01 00:00:00', 'currency' => 'EUR',
        'net_total' => 10, 'tax_total' => 0, 'gross_total' => 10, 'snapshot_json' => '{}', 'pdf_path' => 'x', 'pdf_sha256' => str_repeat('0', 64), 'created_at' => '2026-01-01 00:00:00']);
    [, $body] = $act('/admin/orders', ['action' => 'delete', 'id' => $order]);
    T::check(str_contains($body, 'RE-444') && (int) $value('SELECT COUNT(*) FROM cms_orders WHERE id = ?', [$order]) === 1, 'Bestellung mit gültiger Rechnung bleibt');
});

T::run('Webhooks und Updates: Eingaben und Ausfall sichtbar', static function () use ($act, $site, $jar): void {
    [, $body] = $act('/admin/webhooks', ['action' => 'create', 'name' => 'Mein Empfänger', 'url' => 'ftp://hooks.example.test/x', 'events' => ['content.published']]);
    T::check(str_contains($body, 'value="Mein Empfänger"') && str_contains($body, 'value="ftp://hooks.example.test/x"'), 'abgelehnter Empfänger bleibt im Formular');
    $code = 'putenv("HTTPS_PROXY=http://127.0.0.1:9"); $r = CMS\Services\UpdateService::getInstance()->checkCoreUpdates(); echo json_encode([$r["update_available"] ?? null, !empty($r["check_failed"]) === !empty($r["error"])]);';
    T::check(str_contains($site->runPhp($code), '[false,true]'), 'Update-Prüfung: Ausfall trägt immer eine Meldung', $site->runPhp($code));
});

T::run('Warteschlange: Einrichtung falsch, Greylisting, erneut senden', static function () use ($site, $act, $value, $insert, $pdo): void {
    $mode = $site->dir . '/private/smtp-antwort';
    file_put_contents($mode, '535 5.7.8 Authentication failed');
    $server = proc_open([PHP_BINARY, __DIR__ . '/smtp-reject.php', $mode], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $port = (int) fgets($pipes[1]);
    try {
        $config = $site->dir . '/config/app.php';
        $code = (string) preg_replace("/^(?:defined\('SMTP_[A-Z_]+'\) \|\| )?define\('SMTP_[A-Z_]+',.*\);\R/m", '', (string) file_get_contents($config));
        file_put_contents($config, (string) preg_replace('/declare\(strict_types=1\);\R/', "$0\ndefine('SMTP_HOST', '127.0.0.1');\ndefine('SMTP_PORT', " . $port . ");\ndefine('SMTP_USER', '');\ndefine('SMTP_PASS', '');\n"
            . "define('SMTP_ENCRYPTION', '');\ndefine('SMTP_FROM_EMAIL', 'cms@example.test');\ndefine('SMTP_FROM_NAME', 'Test');\n", $code, 1));
        $pdo->exec('DELETE FROM cms_mail_queue');
        for ($i = 1; $i <= 3; $i++) {
            $insert('mail_queue', ['recipient' => 'm' . $i . '@example.test', 'subject' => 'S', 'body' => 'B', 'headers' => '[]', 'content_type' => 'text/plain', 'source' => 'test', 'status' => 'pending', 'available_at' => '2026-01-01 00:00:00', 'created_at' => date('Y-m-d H:i:s')]);
        }
        $run = 'require_once ABSPATH . "assets/autoload.php"; echo json_encode(CMS\Services\MailQueueService::getInstance()->processDueJobs(10, "test", true));';
        $output = $site->runPhp($run);
        T::same([3, 0, 0], [(int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'pending'"), (int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'failed'"), (int) $value('SELECT SUM(attempts) FROM cms_mail_queue')], 'Zugangsdaten abgelehnt: alle Mails bleiben ohne gezählten Versuch: ' . $output);
        T::same(1, substr_count((string) file_get_contents($mode . '.log'), 'RCPT'), 'Lauf endet nach der ersten Ablehnung');

        file_put_contents($mode, '450 4.2.0 Recipient address rejected: Greylisted');
        $pdo->exec("UPDATE cms_mail_queue SET available_at = '2026-01-01 00:00:00'");
        $site->runPhp($run);
        T::same(3, (int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'pending' AND attempts = 1"), 'Greylisting: weitere Versuche');

        file_put_contents($mode, '550 5.1.1 User unknown');
        $pdo->exec("UPDATE cms_mail_queue SET available_at = '2026-01-01 00:00:00'");
        $site->runPhp($run);
        T::same(3, (int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'failed'"), 'unbekannter Empfänger: endgültig');

        $page = $site->request('/admin/mail-settings?tab=queue', (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD))['body'];
        T::same(3, substr_count($page, 'name="job_id"'), 'je fehlgeschlagener Mail Knöpfe in der Liste');
        $first = (int) $value('SELECT MIN(id) FROM cms_mail_queue');
        $act('/admin/mail-settings?tab=queue', ['action' => 'retry_failed', 'tab' => 'queue', 'job_id' => $first]);
        T::same(['pending', 0, 2], [$value('SELECT status FROM cms_mail_queue WHERE id = ?', [$first]), (int) $value('SELECT attempts FROM cms_mail_queue WHERE id = ?', [$first]), (int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'failed'")], 'eine Mail erneut eingereiht');
        $act('/admin/mail-settings?tab=queue', ['action' => 'delete_failed', 'tab' => 'queue']);
        T::same(1, (int) $value("SELECT COUNT(*) FROM cms_mail_queue WHERE source = 'test'"), 'übrige fehlgeschlagene gelöscht');
    } finally {
        proc_terminate($server);
    }
});

T::run('Mailversand: Der SMTP-Antwortcode entscheidet', static function () use ($site): void {
    $code = 'require_once ABSPATH . "assets/autoload.php"; $m = CMS\Services\MailService::getInstance(); $c = new ReflectionMethod($m, "classifyDeliveryFailure"); $o = [];'
        . 'foreach (["450 4.2.0 Greylisted", "550 5.1.1 User unknown", "535 5.7.8 Authentication failed", "451 4.7.0 Too many messages"] as $a) {'
        . '$r = $c->invoke($m, sprintf(\'Expected response code "250/251/252" but got code "%d", with message "%s".\', (int) $a, $a), []); $o[] = [$r["category"], $r["retryable"]]; } echo json_encode($o);';
    $output = $site->runPhp($code);
    T::check(str_contains($output, '[["temporary",true],["recipient",false],["configuration",false],["throttle",true]]'), 'Greylisting, Empfänger, Einrichtung, Drosselung', $output);
});

T::run('Englische Anmelde-, Mitglieder- und Downloadseiten', static function () use ($site, $pdo, $value): void {
    $login = $site->request('/en/cms-login')['body'];
    T::check(str_contains($login, 'Sign in') && !preg_match('/Passwort|Anmelden|Benutzername/u', strip_tags($login)), '/en/cms-login ohne deutsche Texte');
    T::check(str_contains($site->request('/cms-login')['body'], 'Anmelden'), '/login bleibt deutsch');
    $site->createUser('englisch444', 'Sehr-Langes-Kennwort-1!', 'member', 'englisch444@example.test');
    $jar = (string) $site->login('englisch444', 'Sehr-Langes-Kennwort-1!');
    foreach (['/en/member/dashboard', '/en/member/profile', '/en/member/security', '/en/member/privacy', '/en/member/notifications'] as $path) {
        $page = $site->request($path, $jar);
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('~<(script|style)\b.*?</\1>~s', '', $page['body']))));
        preg_match('/\b(und|oder|nicht|Deine|Dein|Speichern|Öffnen|Passwort)\b.{0,60}/u', $text, $german);
        T::same([200, ''], [$page['status'], (string) ($german[0] ?? '')], $path . ' erreichbar und englisch');
        T::check(!preg_match('~href="/member~', $page['body']), $path . ': Links behalten die Sprache');
    }
    $page = $site->request('/member/profile', $jar);
    T::check($page['status'] === 200 && !str_contains($page['body'], 'href="/en/member'), 'ohne Präfix unverändert');
});

T::run('Löschantrag bleibt ohne Angaben zur Person als Nachweis', static function () use ($site, $act, $value): void {
    $site->createUser('weg444', 'Sehr-Langes-Kennwort-1!', 'member', 'weg444@example.test');
    $post = ['scope' => 'privacy', 'action' => 'create', 'request_type' => 'deletion', 'email' => 'weg444@example.test', 'name' => 'Weg', 'received_at' => date('Y-m-d', time() - 5 * 86400)];
    $act('/admin/data-requests', ['received_at' => '2999-01-01'] + $post);
    T::same(0, (int) $value('SELECT COUNT(*) FROM cms_privacy_requests'), 'Eingang in der Zukunft: abgelehnt');
    [, $body] = $act('/admin/data-requests', $post);
    T::check(str_contains($body, 'Löschantrag erfasst'), 'Antrag per Post erfasst');
    $id = (int) $value("SELECT id FROM cms_privacy_requests WHERE type = 'deletion' AND user_id > 0");
    T::check($id > 0 && $value('SELECT DATE(created_at) FROM cms_privacy_requests WHERE id = ?', [$id]) === $post['received_at'], 'mit Konto verknüpft, Frist ab Eingang');
    $act('/admin/data-requests', $post);
    T::same(1, (int) $value('SELECT COUNT(*) FROM cms_privacy_requests'), 'kein zweiter offener Antrag');
    $act('/admin/data-requests', ['scope' => 'deletion', 'action' => 'process', 'id' => $id]);
    [, $body] = $act('/admin/data-requests', ['scope' => 'deletion', 'action' => 'execute', 'id' => $id]);
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_users WHERE username = 'weg444'"), 'Konto gelöscht');
    T::same('completed||||1', $value("SELECT CONCAT_WS('|', status, email, COALESCE(name, ''), COALESCE(user_id, ''), completed_at IS NOT NULL) FROM cms_privacy_requests WHERE id = ?", [$id]), 'Antrag bleibt erledigt und ohne Personenbezug');
    T::check(str_contains($body, 'Angaben zur Person entfernt'), 'Übersicht zeigt den Nachweis');

    $site->pdo()->exec("INSERT INTO cms_privacy_requests (type, email, name, status, completed_at) VALUES ('export', 'alt@example.test', 'Alt', 'completed', '2020-01-01'), ('export', 'neu@example.test', 'Neu', 'completed', NOW())");
    $output = $site->runPhp('echo CMS\Services\Retention\PrivacyRequestRetention::countDue(), "/", CMS\Services\Retention\PrivacyRequestRetention::anonymizeDue();');
    T::check(str_contains($output, '1/1') && (int) $value("SELECT COUNT(*) FROM cms_privacy_requests WHERE email = 'neu@example.test'") === 1, 'nach drei Jahren anonymisiert', $output);
});

T::run('Abo beenden, Kacheln bearbeiten, Plugin-Kachel ausblenden', static function () use ($site, $act, $value, $insert, $jar): void {
    $plan = $insert('subscription_plans', ['name' => 'Ende', 'slug' => 'ende444', 'description' => '']);
    $user = (int) $value("SELECT id FROM cms_users WHERE username = 'englisch444'");
    $abo = $insert('user_subscriptions', ['user_id' => $user, 'plan_id' => $plan, 'status' => 'active', 'billing_cycle' => 'monthly', 'start_date' => date('Y-m-d H:i:s')]);
    [, $body] = $act('/admin/orders', ['action' => 'end_subscription', 'id' => $abo]);
    T::same('cancelled', $value('SELECT status FROM cms_user_subscriptions WHERE id = ?', [$abo]), 'Abo beendet');
    T::check(str_contains($body, 'Das Abo ist beendet'), 'Meldung');

    $act('/admin/landing-page?tab=content', ['action' => 'save_feature', 'active_tab' => 'content', 'title' => 'Kachel 444']);
    $feature = (int) $value("SELECT MIN(id) FROM cms_landing_sections WHERE type = 'feature'");
    $count = (int) $value("SELECT COUNT(*) FROM cms_landing_sections WHERE type = 'feature'");
    $act('/admin/landing-page?tab=content', ['action' => 'save_feature', 'active_tab' => 'content', 'feature_id' => $feature, 'title' => 'Geändert 444', 'icon' => 'X', 'sort_order' => 3, 'description' => 'Neu']);
    T::same([$count, true], [(int) $value("SELECT COUNT(*) FROM cms_landing_sections WHERE type = 'feature'"), str_contains((string) $value('SELECT data FROM cms_landing_sections WHERE id = ?', [$feature]), 'ndert 444')], 'Kachel geändert statt neu angelegt');
    T::check(str_contains($site->request('/admin/landing-page?tab=content', $jar)['body'], 'name="feature_id" value="' . $feature . '"'), 'Formular zum Bearbeiten');
});

T::run('Downloads: Tippfehler hebt die Domain-Beschränkung nicht auf', static function () use ($site, $act): void {
    $read = static fn (): string => $site->runPhp('echo json_encode(CMS\Services\Downloads\DownloadSettings::getInstance()->string("external_allowed_domains"));');
    $act('/admin/downloads?tab=settings', ['action' => 'save_settings', 'settings' => ['external_allowed_domains' => 'dl.example.test']]);
    T::check(str_contains($read(), 'dl.example.test'), 'gespeichert', $read());
    [, $body] = $act('/admin/downloads?tab=settings', ['action' => 'save_settings', 'settings' => ['external_allowed_domains' => 'dl example/test']]);
    T::check(str_contains($read(), 'dl.example.test') && str_contains($body, 'Nicht übernommen'), 'Tippfehler: Liste bleibt, Hinweis erscheint', $read());
});

T::same('', trim(implode("\n", preg_grep('/PHP (Warning|Fatal|Deprecated)/', explode("\n", $site->logs())) ?: [])), 'keine PHP-Meldungen im Log');
T::finish();
