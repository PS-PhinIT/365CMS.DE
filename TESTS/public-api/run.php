<?php
/**
 * Verwaltete API (Release 4.4.0, V44-04). Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER über HTTP und ohne Browser-Sitzung: Scopes,
 * Widerruf, Ablauf, Limits, Umgang mit Geheimnissen, Sprachen, nur öffentliche Inhalte. Jede Antwort wird gegen das Schema
 * aus der ausgelieferten OpenAPI-Beschreibung geprüft.
 *
 * Aufruf: php TESTS/public-api/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$repo = dirname(__DIR__, 2);
define('ABSPATH', $repo . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\PublicApi\ApiClient;
use CMS\Services\PublicApi\ApiClientService;
use CMS\Services\PublicApi\ApiException;
use CMS\Services\PublicApi\ApiParameter;
use CMS\Services\PublicApi\ApiRegistry;
use CMS\Services\PublicApi\ApiScopes;

T::$verbose = in_array('-v', $argv ?? [], true);
$source = static fn (string $file): string => (string) file_get_contents(ABSPATH . $file);

T::run('Scopes', static function (): void {
    T::same(['content:read', 'posts:write'], ApiScopes::clean(['posts:write', 'content:read', 'users:admin', ['x']], ApiClient::KIND_CLIENT), 'nur bekannte Scopes');
    T::same(['content:read'], ApiScopes::clean(['posts:write', 'content:read'], ApiClient::KIND_KEY), 'feste Schlüssel nur lesend');
    T::same(['content:read'], ApiScopes::effective(['posts:write', 'content:read', 'api:token:rotate']), 'vorgemerkte Scopes wirken nicht');
    foreach (ApiRegistry::endpoints() as $endpoint) {
        T::check($endpoint->scope === null ? $endpoint->id === 'getClient' : isset(ApiScopes::READ[$endpoint->scope]), "{$endpoint->id}: lesender Scope");
    }
});

T::run('IP-Regeln', static function (): void {
    foreach ([['203.0.113.7', '203.0.113.7', true], ['203.0.113.8', '203.0.113.7', false], ['203.0.113.200', '203.0.113.128/25', true], ['203.0.113.100', '203.0.113.128/25', false],
        ['2001:db8:1::5', '2001:db8::/32', true], ['2001:db9::5', '2001:db8::/32', false], ['203.0.113.7', '::/0', false], ['10.0.0.1', '0.0.0.0/0', true], ['quatsch', '0.0.0.0/0', false]] as [$ip, $rule, $expected]) {
        T::same($expected, ApiClientService::ipMatches($ip, $rule), "{$ip} in {$rule}");
    }
});

T::run('Parameter', static function (): void {
    $fails = static function (ApiParameter $parameter, mixed $value): bool {
        try {
            $parameter->parse($value);
        } catch (ApiException $e) {
            return $e->status === 400;
        }

        return false;
    };
    $page = new ApiParameter('page', 'integer', '', default: 1, max: 50);
    T::same([1, 50], [$page->parse(null), $page->parse('50')], 'Zahl und Vorgabe');
    foreach (['0', '51', '-1', '1.5', ' 1', "1\n", '99999999999', ['1']] as $value) {
        T::check($fails($page, $value), 'abgewiesen: ' . json_encode($value));
    }
    $since = new ApiParameter('since', 'datetime', '');
    T::same([1767225600, 1767222000], [$since->parse('2026-01-01T00:00:00Z'), $since->parse('2026-01-01T00:00:00 01:00')], 'Zeitpunkt, auch mit nicht kodiertem Plus');
    foreach (['gestern', '2026-13-01', '+1 day', '2026-01-01T00:00:00Z; x'] as $value) {
        T::check($fails($since, $value), "abgewiesen: {$value}");
    }
    $order = new ApiParameter('order', 'string', '', enum: ['newest']);
    T::check($order->parse('newest') === 'newest' && $fails($order, 'id;drop') && $fails(new ApiParameter('q', 'string', ''), "\xff"), 'Auswahl und Zeichensatz');
});

T::run('Verträge', static function () use ($source): void {
    $service = $source('core/Services/PublicApi/ApiClientService.php');
    preg_match("/DUMMY_HASH = '([^']+)'/", $service, $dummy);
    preg_match("/HASH_OPTIONS = \['cost' => (\d+)\]/", $service, $cost);
    $info = password_get_info($dummy[1] ?? '');
    T::same(['bcrypt', (int) ($cost[1] ?? 0)], [$info['algoName'], $info['options']['cost'] ?? null], 'unbekannte Clients: gültiger Vergleichs-Hash mit gleichem Aufwand');
    T::check((int) ($cost[1] ?? 0) >= 10 && !str_contains($service, 'secret_hash AS'), 'Passwort-Hash mit ausreichendem Aufwand');
    T::check(!str_contains($source('core/Services/PublicApi/ApiClient.php'), 'secretHash'), 'das Client-Objekt trägt keinen Hash');
    T::check(!preg_match('/\$_SESSION\b(?! = \[\])/', $source('core/Services/PublicApi/ApiController.php')), 'keine Sitzung');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('publicapi');
$pdo = $site->pdo();
// Die Konto-Tokens der bisherigen API gibt es nur mit JWT_SECRET.
$config = $site->dir . '/config/app.php';
file_put_contents($config, preg_replace("/define\('JWT_SECRET',\s*''\)/", "define('JWT_SECRET', '" . bin2hex(random_bytes(24)) . "')", (string) file_get_contents($config), -1, $replaced));
T::same(1, $replaced, 'JWT_SECRET gesetzt');
$site->request('/');
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$adminId = (int) $pdo->query("SELECT id FROM cms_users WHERE username = '" . LiveSite::ADMIN_USER . "'")->fetchColumn();
T::check($admin !== '', 'Administration angemeldet');

$clearCache = static function () use ($site): void {
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
};
$option = static function (string $name, string $value) use ($pdo, $clearCache): void {
    $pdo->prepare('DELETE FROM cms_settings WHERE option_name = ?')->execute([$name]);
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?)')->execute([$name, $value]);
    $clearCache();
};
$one = static function (string $sql, array $params = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
};
/** Fehlversuche und Kontingente vergessen, damit ein Abschnitt den nächsten nicht sperrt. */
$forget = static function () use ($pdo): void {
    foreach ($pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('cms_login_attempts', 'cms_rate_limits')")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->exec("DELETE FROM {$table}");
    }
    $pdo->exec('UPDATE cms_api_clients SET window_count = 0');
};
$adminPost = static function (array $fields, ?string $jar = null) use ($site, $admin): string {
    $jar ??= $admin;
    $form = $site->request('/admin/api-integrations', $jar)['body'];
    $result = $site->request('/admin/api-integrations', $jar, ['csrf_token' => LiveSite::csrfToken($form, 'page-body')] + $fields);
    T::same(303, $result['status'], 'Formular ' . ($fields['action'] ?? '') . ' verarbeitet');

    return html_entity_decode((string) $site->request('/admin/api-integrations', $jar)['body']);
};
/** @return array{id: int, client: string, secret: string} */
$create = static function (array $fields) use ($adminPost, $one): array {
    $html = $adminPost(['action' => 'create'] + $fields + ['kind' => 'client', 'scopes' => ['content:read', 'media:read', 'search:read']]);
    preg_match('/Client-ID: ([a-f0-9]{20})/', $html, $client);
    preg_match('/Geheimnis \(wird nur jetzt angezeigt\): (cms_[a-z0-9_]+)/', $html, $secret);

    return ['id' => (int) $one('SELECT id FROM cms_api_clients WHERE client_id = ?', [$client[1] ?? '']), 'client' => $client[1] ?? '', 'secret' => $secret[1] ?? ''];
};
/** Anfrage ohne Cookies; Status, JSON und Kopfzeilen. */
$call = static function (string $path, string $token = '', ?array $post = null, array $headers = [], ?string $jar = null) use ($site): array {
    $response = $site->request($path, $jar, $post, [...($token !== '' ? ['Authorization: Bearer ' . $token] : []), ...$headers]);

    return ['json' => json_decode($response['body'], true)] + $response;
};
$token = static fn (array $client, array $fields = []): array => $call('/api/v1/oauth/token', '', $fields + ['grant_type' => 'client_credentials', 'client_id' => $client['client'], 'client_secret' => $client['secret']]);

// ── Inhalte ──────────────────────────────────────────────────────────────
$insert = static function (string $table, array $values) use ($pdo): int {
    $values += ['status' => 'published', 'author_id' => 1, 'published_at' => '2026-03-01 08:00:00', 'created_at' => '2026-03-01 08:00:00', 'updated_at' => '2026-03-01 08:00:00'];
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$text = static fn (string $text, array $blocks = []): string => (string) json_encode(['time' => 1, 'version' => '2.30', 'blocks' => [['id' => substr(md5($text), 0, 10), 'type' => 'paragraph', 'data' => ['text' => $text]], ...$blocks]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$image = static fn (string $path): array => ['id' => substr(md5($path), 0, 10), 'type' => 'image', 'data' => ['file' => ['url' => '/uploads/' . $path], 'caption' => 'Bild']];

$pdo->exec("INSERT INTO cms_post_categories (name, slug, slug_en) VALUES ('Technik', 'technik', 'technology'), ('Netze', 'netze', NULL), ('Geheimprojekt', 'geheimprojekt', NULL)");
$catTech = (int) $one("SELECT id FROM cms_post_categories WHERE slug = 'technik'");
$catNet = (int) $one("SELECT id FROM cms_post_categories WHERE slug = 'netze'");
$catSecret = (int) $one("SELECT id FROM cms_post_categories WHERE slug = 'geheimprojekt'");
$pdo->exec("UPDATE cms_post_categories SET parent_id = {$catTech} WHERE id = {$catNet}");
$pdo->exec("INSERT INTO cms_post_tags (name, slug) VALUES ('Offen', 'offen'), ('Intern', 'intern')");
$tagOpen = (int) $one("SELECT id FROM cms_post_tags WHERE slug = 'offen'");
$tagIntern = (int) $one("SELECT id FROM cms_post_tags WHERE slug = 'intern'");

foreach (['2026/titel.png', '2026/im-text.png', '2026/feld.png', '2026/entwurf.png', '2026/franz.png', '2026/franz-entwurf.png'] as $file) {
    @mkdir(dirname($site->dir . '/uploads/' . $file), 0755, true);
    file_put_contents($site->dir . '/uploads/' . $file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
}

$post = $insert('posts', ['title' => 'Offener Beitrag', 'slug' => 'offener-beitrag', 'excerpt' => 'Deutscher Kurztext', 'content' => $text('Zebrafink mit <a href="/firma">Verweis</a>', [$image('2026/im-text.png')]),
    'title_en' => 'Open post', 'slug_en' => 'open-post', 'content_en' => $text('English zebra text'), 'category_id' => $catNet, 'featured_image' => '/uploads/2026/titel.png', 'meta_title' => 'Metatitel']);
$german = $insert('posts', ['title' => 'Nur auf Deutsch', 'slug' => 'nur-deutsch', 'content' => $text('Zebrafink allein'), 'published_at' => '2026-02-01 08:00:00', 'created_at' => '2026-02-01 08:00:00', 'updated_at' => '2026-02-01 08:00:00']);
$hidden = [
    'Entwurf' => $insert('posts', ['title' => 'Entwurf Zebrafink', 'slug' => 'entwurf', 'content' => $text('Zebrafink', [$image('2026/entwurf.png')]), 'status' => 'draft', 'category_id' => $catSecret]),
    'geplant' => $insert('posts', ['title' => 'Geplant Zebrafink', 'slug' => 'geplant', 'content' => $text('Zebrafink'), 'published_at' => date('Y-m-d H:i:s', time() + 86400 * 5)]),
    'privat' => $insert('posts', ['title' => 'Privat Zebrafink', 'slug' => 'privat', 'content' => $text('Zebrafink'), 'status' => 'private']),
    'Papierkorb' => $insert('posts', ['title' => 'Papierkorb Zebrafink', 'slug' => 'papierkorb', 'content' => $text('Zebrafink'), 'status' => 'trash']),
];
$pdo->exec("INSERT INTO cms_post_tag_rel (post_id, tag_id) VALUES ({$post}, {$tagOpen}), ({$hidden['Entwurf']}, {$tagIntern})");
$page = $insert('pages', ['title' => 'Firma', 'slug' => 'firma', 'content' => $text('Zebrafink der Firma')]);
$draftPage = $insert('pages', ['title' => 'Interne Seite', 'slug' => 'intern', 'content' => $text('Zebrafink intern'), 'status' => 'draft']);
$pdo->exec("INSERT INTO cms_content_types (slug, label, settings_json, route_prefix) VALUES ('rezepte', 'Rezepte', '{}', 'rezepte'), ('akten', 'Akten', '{}', 'akten')");
$pdo->exec("UPDATE cms_content_types SET is_active = 0 WHERE slug = 'akten'");
$recipes = (int) $one("SELECT id FROM cms_content_types WHERE slug = 'rezepte'");
$files = (int) $one("SELECT id FROM cms_content_types WHERE slug = 'akten'");
$pdo->prepare("INSERT INTO cms_custom_field_groups (name, slug, target_types_json) VALUES ('Angaben', 'angaben', ?)")->execute([json_encode(['rezepte', 'post'])]);
$group = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type, is_public) VALUES ({$group}, 'Portionen', 'portionen', 'number', 1), ({$group}, 'Einkaufspreis', 'einkaufspreis', 'text', 0)");
$recipe = $insert('content_entries', ['content_type_id' => $recipes, 'title' => 'Zebrafinkfutter', 'slug' => 'futter', 'content' => $text('Körner', [$image('2026/feld.png')]), 'custom_fields_json' => '{"v":1,"fields":{"portionen":4,"einkaufspreis":"geheimpreis"}}']);
$file = $insert('content_entries', ['content_type_id' => $files, 'title' => 'Akte Zebrafink', 'slug' => 'akte', 'content' => $text('Zebrafink')]);
$option('content_additional_locales', '["fr"]');
$translate = static function (int $id, string $status, string $slug, string $title, string $content) use ($pdo): void {
    $pdo->prepare("INSERT INTO cms_content_translations (entity_type, entity_id, locale, slug, title, content_json, excerpt, status, meta_json, created_at, updated_at, published_at) VALUES ('post', ?, 'fr', ?, ?, ?, '', ?, '{\"meta_title\":\"Titre\"}', '2026-04-01 08:00:00', '2026-04-01 08:00:00', '2026-04-01 08:00:00')")
        ->execute([$id, $slug, $title, $content, $status]);
};
$translate($post, 'published', 'article-ouvert', 'Article ouvert', $text('Texte français', [$image('2026/franz.png')]));
$translate($german, 'draft', 'brouillon', 'Brouillon secret', $text('Brouillon', [$image('2026/franz-entwurf.png')]));
echo $site->runPhp('CMS\\Bootstrap::instance(); $index = CMS\\Services\\Media\\MediaUsageIndex::getInstance(); $state = []; do { $state = $index->rebuildStep($state, 200); } while (empty($state["done"]) && ($n = ($n ?? 0) + 1) < 50); if (!$index->isBuilt()) { echo "Medienindex nicht aufgebaut"; }');
// Datei, die nur in einem nicht öffentlichen Feld steckt: Der Index kennt sie, die API nicht.
$pdo->exec("INSERT IGNORE INTO cms_media_usage (media_path, content_type, content_id, context, updated_at) VALUES ('2026/vertraulich.pdf', 'post', {$post}, 'content', NOW()), ('member/7/im-text.png', 'post', {$post}, 'content', NOW()), ('privat/im-text.png', 'post', {$post}, 'content', NOW()), ('im-text.png', 'post', {$post}, 'content', NOW()), ('2026/im-text.pn', 'post', {$post}, 'content', NOW())");

T::run('Ausgeschaltet gibt es die API nicht', static function () use ($call, $adminPost, $one): void {
    foreach (['/api/v1/openapi.json', '/api/v1/content/posts', '/api/v1/client'] as $path) {
        T::same(404, $call($path)['status'], $path);
    }
    T::same(404, $call('/api/v1/oauth/token', '', ['grant_type' => 'client_credentials'])['status'], 'Token-Adresse');
    T::check(str_contains($adminPost(['action' => 'settings', 'enabled' => '1']), 'Die API ist eingeschaltet.'), 'im Adminbereich eingeschaltet');
    T::same('1', $one('SELECT option_value FROM cms_settings WHERE option_name = ?', [ApiClientService::OPTION_ENABLED]), 'gespeichert');
});

$openApi = $call('/api/v1/openapi.json');
/** @var callable(mixed, array, string): list<string> $violations Abweichungen eines Werts von einem Schema */
$violations = static function (mixed $value, array $schema, string $path = '$') use (&$violations, $openApi): array {
    if (isset($schema['$ref'])) {
        $schema = $openApi['json']['components']['schemas'][basename($schema['$ref'])] ?? ['type' => 'fehlt'];
    }
    if (!isset($schema['type'])) {
        return [];
    }
    $type = match (true) {
        $value === null => 'null',
        is_bool($value) => 'boolean',
        is_int($value) => 'integer',
        is_string($value) => 'string',
        is_array($value) && array_is_list($value) && !in_array('object', (array) $schema['type'], true) => 'array',
        default => 'object',
    };
    if (!in_array($type, (array) $schema['type'], true)) {
        return ["{$path}: {$type} statt " . implode('|', (array) $schema['type'])];
    }
    $found = [];
    if ($type === 'object') {
        foreach (array_diff($schema['required'] ?? [], array_keys($value)) as $missing) {
            $found[] = "{$path}.{$missing} fehlt";
        }
        foreach ($value as $key => $item) {
            $found = [...$found, ...(isset($schema['properties'][$key]) ? $violations($item, $schema['properties'][$key], "{$path}.{$key}") : ["{$path}.{$key} nicht beschrieben"])];
        }
    } elseif ($type === 'array') {
        foreach ($value as $index => $item) {
            $found = [...$found, ...$violations($item, $schema['items'], "{$path}[{$index}]")];
        }
    } elseif ($type === 'string' && ($schema['format'] ?? '') === 'uri' && preg_match('#^https?://[^\s]+$#', $value) !== 1) {
        $found[] = "{$path}: keine Adresse ({$value})";
    } elseif ($type === 'string' && ($schema['format'] ?? '') === 'date-time' && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $value) !== 1) {
        $found[] = "{$path}: kein Zeitpunkt ({$value})";
    }

    return $found;
};
/** Erfolgreiche Anfrage, deren Antwort zur Beschreibung passt; liefert das JSON. */
$get = static function (string $path, string $token) use ($call, $violations, $openApi): array {
    $response = $call($path, $token);
    T::same(200, $response['status'], "GET {$path}", $response['body']);
    $route = strtok($path, '?');
    $template = isset($openApi['json']['paths'][$route]) ? $route : (string) preg_replace(['#^/api/v1/content/[a-z_]+$#', '#^/api/v1/content/[a-z_]+/\d+$#'], ['/api/v1/content/{type}', '/api/v1/content/{type}/{id}'], $route);
    $schema = $openApi['json']['paths'][$template]['get']['responses']['200']['content']['application/json']['schema'] ?? ['type' => 'fehlt'];
    T::same([], $violations($response['json'], $schema), "{$path}: Antwort entspricht der Beschreibung");

    return (array) $response['json'];
};

T::run('OpenAPI', static function () use ($openApi, $call): void {
    $doc = $openApi['json'];
    T::same([200, '3.1.0'], [$openApi['status'], $doc['openapi'] ?? null], 'ohne Anmeldung lesbar');
    T::same(1 + count(ApiRegistry::endpoints()), count($doc['paths'] ?? []), 'alle Endpunkte');
    foreach ($doc['paths'] as $path => $operations) {
        T::same($path === ApiRegistry::TOKEN_PATH ? ['post'] : ['get'], array_keys($operations), "{$path}: nur lesend");
        foreach ($operations as $operation) {
            T::check(($operation['security'] ?? []) !== [] && isset($operation['responses']['401'], $operation['responses']['429']), "{$path}: Anmeldung und Fehler beschrieben");
        }
    }
    preg_match_all('~"\$ref":"#/components/(\w+)/([^"]+)"~', $openApi['body'], $refs, PREG_SET_ORDER);
    T::same([], array_values(array_filter($refs, static fn (array $ref): bool => !isset($doc['components'][$ref[1]][$ref[2]]))), 'alle Verweise haben ein Ziel');
    T::same([], array_values(array_filter(['cms_api', 'secret_hash', 'api_clients', 'CMS\\\\', 'JWT_SECRET', 'AUTH_KEY', 'posts:write'], static fn (string $word): bool => str_contains($openApi['body'], $word))), 'keine internen Namen');
    $etag = $openApi['headers']['etag'][0] ?? '';
    T::check($etag !== '' && str_contains($openApi['headers']['cache-control'][0] ?? '', 'max-age=300'), 'zwischenspeicherbar');
    $again = $call('/api/v1/openapi.json', '', null, ['If-None-Match: ' . $etag]);
    T::same([304, ''], [$again['status'], $again['body']], 'unverändert: 304 ohne Inhalt');
});

$full = $create(['name' => 'Vollzugriff']);
$key = $create(['name' => 'Schlüssel', 'kind' => 'key', 'scopes' => ['content:read', 'posts:write']]);
$narrow = $create(['name' => 'Nur englische Beiträge', 'scopes' => ['content:read', 'media:read', 'search:read'], 'types' => ['posts'], 'locales' => ['en']]);
$fullToken = (string) ($token($full)['json']['access_token'] ?? '');

T::run('Geheimnisse', static function () use ($full, $key, $token, $call, $site, $admin, $pdo, $one, $fullToken): void {
    T::same([1, 1], [preg_match('/^cms_secret_[a-f0-9]{64}$/', $full['secret']), preg_match('/^cms_key_' . $key['client'] . '_[a-f0-9]{64}$/', $key['secret'])], '256 Bit Zufall mit Kennzeichen');
    T::check(!str_contains($site->request('/admin/api-integrations', $admin)['body'], substr($full['secret'], -64)), 'nur einmal angezeigt');
    $hash = (string) $one('SELECT secret_hash FROM cms_api_clients WHERE id = ?', [$full['id']]);
    T::check(password_verify(substr($full['secret'], -64), $hash) && !str_contains($hash, substr($full['secret'], -20)), 'nur als Hash gespeichert');
    $response = $token($full);
    T::same([200, 'Bearer', 900, 'content:read media:read search:read', ['no-store']], [$response['status'], $response['json']['token_type'] ?? null, $response['json']['expires_in'] ?? null, $response['json']['scope'] ?? null, $response['headers']['cache-control'] ?? null], 'Token nach RFC 6749');
    $claims = json_decode((string) base64_decode(strtr(explode('.', $fullToken)[1] ?? '', '-_', '+/')), true);
    T::same(['iss', 'aud', 'sub', 'scope', 'ver', 'iat', 'nbf', 'exp', 'jti'], array_keys($claims ?? []), 'Angaben im Token');
    T::same([$full['client'], $site->base . '/api/v1', 900], [$claims['sub'] ?? null, $claims['aud'] ?? null, ($claims['exp'] ?? 0) - ($claims['iat'] ?? 0)], 'Client, Empfänger und Dauer');
    $basic = $call('/api/v1/oauth/token', '', ['grant_type' => 'client_credentials', 'scope' => 'search:read'], ['Authorization: Basic ' . base64_encode($full['client'] . ':' . $full['secret'])]);
    T::same([200, 'search:read'], [$basic['status'], $basic['json']['scope'] ?? null], 'HTTP Basic, engerer Scope');
    foreach (['access_token', 'client_secret', 'api_key'] as $name) {
        $response = $call('/api/v1/client?' . $name . '=' . $fullToken, $fullToken);
        T::same([400, 'invalid_request'], [$response['status'], $response['json']['error'] ?? null], "Zugangsdaten in der Adresse ({$name}) abgelehnt");
        T::check(!str_contains($response['body'], $fullToken), 'nicht im Fehlertext');
    }
    foreach ([['grant_type' => 'password', 'error' => 'unsupported_grant_type'], ['grant_type' => '', 'error' => 'invalid_request'], ['scope' => 'posts:write', 'error' => 'invalid_scope'], ['scope' => 'users:admin', 'error' => 'invalid_scope']] as $case) {
        $response = $token($full, array_diff_key($case, ['error' => 1]));
        T::same([400, $case['error']], [$response['status'], $response['json']['error'] ?? null], 'Fehler ' . json_encode($case));
    }
    $stored = '';
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (!in_array($table, ['cms_sessions'], true)) {
            $stored .= json_encode($pdo->query("SELECT * FROM `{$table}`")->fetchAll(), JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }
    foreach (['Geheimnis' => substr($full['secret'], -64), 'Schlüssel' => substr($key['secret'], -64), 'Token' => $fullToken] as $label => $value) {
        T::check(!str_contains($stored, $value), "{$label} steht in keiner Tabelle, auch nicht im Audit-Protokoll");
        T::check(!str_contains($site->logs(), $value), "{$label} steht in keinem Protokoll");
    }
    T::same(3, (int) $one("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'api.client.created'"), 'Anlegen steht im Audit-Protokoll');
});

T::run('Gleiche Antwort für unbekannt, falsch und gesperrt', static function () use ($full, $key, $create, $token, $adminPost, $forget, $call, $site): void {
    $revoked = $create(['name' => 'Gesperrt']);
    $adminPost(['action' => 'revoke', 'client' => $revoked['id']]);
    $ip = $create(['name' => 'Fremdes Netz', 'allowed_ips' => '203.0.113.0/24']);
    $paused = $create(['name' => 'Pause']);
    $adminPost(['action' => 'update', 'client' => $paused['id'], 'name' => 'Pause', 'scopes' => ['content:read']]);
    $wrong = 'cms_secret_' . str_repeat('ab', 32);
    $answers = [];
    foreach (['unbekannt' => ['client' => str_repeat('a', 20), 'secret' => $wrong], 'keine Kennung' => ['client' => "' OR 1=1", 'secret' => $wrong], 'falsches Geheimnis' => ['client' => $full['client'], 'secret' => $wrong],
        'widerrufen' => $revoked, 'abgeschaltet' => $paused, 'falsche IP' => $ip, 'fester Schlüssel' => $key, 'leer' => ['client' => $full['client'], 'secret' => '']] as $case => $credentials) {
        $response = $token($credentials);
        $answers[] = [$response['status'], $response['body'], $response['headers']['www-authenticate'] ?? null];
        T::same([401, 'invalid_client'], [$response['status'], $response['json']['error'] ?? null], $case);
    }
    T::same(1, count(array_unique(array_map('json_encode', $answers))), 'Antworten nicht unterscheidbar');
    $page = html_entity_decode($site->request('/admin/api-integrations', $GLOBALS['admin'])['body']);
    T::check(str_contains($page, 'falsches Geheimnis') && str_contains($page, 'IP-Adresse nicht erlaubt') && str_contains($page, 'nach dem Widerruf benutzt'), 'die Verwaltung nennt den Grund');
    $forget();
    foreach (['', 'quatsch', 'a.b.c', 'cms_key_', $key['secret'] . 'x', 'cms_key_' . $key['client'] . '_' . str_repeat('0', 64)] as $bearer) {
        $response = $call('/api/v1/content/posts', $bearer);
        T::same([401, 'invalid_token'], [$response['status'], $response['json']['error'] ?? null], 'Token „' . substr($bearer, 0, 12) . '…“ abgelehnt');
    }
    $forget();
});

T::run('Scope-Matrix', static function () use ($create, $token, $call, $key, $post): void {
    $paths = ['/api/v1/client' => null, '/api/v1/locales' => 'content:read', '/api/v1/content/types' => 'content:read', '/api/v1/content/posts' => 'content:read', '/api/v1/content/posts/' . $post => 'content:read',
        '/api/v1/taxonomies/categories' => 'content:read', '/api/v1/taxonomies/tags' => 'content:read', '/api/v1/sitemap' => 'content:read', '/api/v1/media' => 'media:read', '/api/v1/search?q=zebrafink' => 'search:read'];
    T::same(count(ApiRegistry::endpoints()), count($paths), 'alle Endpunkte in der Matrix');
    foreach (['content:read', 'media:read', 'search:read'] as $scope) {
        $client = $create(['name' => 'Scope ' . $scope, 'scopes' => [$scope, 'posts:write', 'api:token:rotate']]);
        $issued = $token($client)['json'];
        T::same($scope, $issued['scope'] ?? null, "{$scope}: Token ohne die vorgemerkten Scopes");
        foreach ($paths as $path => $needed) {
            $response = $call($path, (string) $issued['access_token']);
            T::same($needed === null || $needed === $scope ? [200, null] : [403, 'insufficient_scope'], [$response['status'], $response['json']['error'] ?? null], "{$scope}: {$path}");
        }
    }
    T::same([200, 403], [$call('/api/v1/content/posts', $key['secret'])['status'], $call('/api/v1/media', $key['secret'])['status']], 'fester Schlüssel: nur sein Scope');
    foreach (['/api/v1/content/posts', '/api/v1/client'] as $path) {
        T::same(405, $call($path, $key['secret'], ['title' => 'x'])['status'], "POST {$path}: keine schreibenden Endpunkte");
    }
});

T::run('Kein CMS-Konto', static function () use ($call, $fullToken, $key, $admin, $site, $pdo): void {
    foreach ([$fullToken, $key['secret']] as $bearer) {
        T::check(in_array($call('/api/v1/admin/users', $bearer)['status'], [401, 403, 404], true), 'kein Zugriff auf Admin-Endpunkte');
        T::check(in_array($call('/admin', $bearer)['status'], [302, 401, 403], true), 'kein Adminbereich');
    }
    T::same(401, $call('/api/v1/content/posts', '', null, [], $admin)['status'], 'Browser-Sitzung der Administration öffnet die API nicht');
    T::same(200, $site->request('/admin/api-integrations', $admin)['status'], 'und bleibt danach bestehen');
    $before = (int) $pdo->query('SELECT COUNT(*) FROM cms_sessions')->fetchColumn();
    $response = $call('/api/v1/client', $fullToken);
    T::same($before, (int) $pdo->query('SELECT COUNT(*) FROM cms_sessions')->fetchColumn(), 'keine Sitzung angelegt');
    T::same(200, $response['status'], 'Token allein genügt');
    // Das Token eines Kontos öffnet die verwaltete API nicht.
    $jwt = (string) ($call('/api/v1/auth/token', '', ['x' => '1'], ['Origin: ' . $site->base], $admin)['json']['access_token'] ?? '');
    T::check(substr_count($jwt, '.') === 2, 'Browser-Sitzung gegen Konto-Token wie bisher', $jwt);
    T::same(401, $call('/api/v1/content/posts', $jwt)['status'], 'Konto-Token abgelehnt');
    T::same(200, $call('/api/v1/admin/users', $jwt)['status'], 'bisherige Endpunkte nehmen es weiter an');
    T::same(200, $call('/api/v1/status')['status'], 'bisherige Statusabfrage unverändert');
});

T::run('Nur Öffentliches', static function () use ($get, $call, $fullToken, $post, $german, $hidden, $page, $draftPage, $recipe, $file, $catTech, $catNet, $tagOpen, $tagIntern): void {
    $list = $get('/api/v1/content/posts', $fullToken);
    T::check(array_diff([$post, $german], array_column($list['data'], 'id')) === [] && array_intersect($hidden, array_column($list['data'], 'id')) === [], 'Beiträge: nur veröffentlichte', json_encode(array_column($list['data'], 'title')));
    T::same($list['pagination']['total'], count($list['data']), 'Gesamtzahl verrät nichts Verborgenes');
    foreach ($hidden as $state => $id) {
        T::same([404, 'not_found'], [$call("/api/v1/content/posts/{$id}", $fullToken)['status'], $call("/api/v1/content/posts/{$id}", $fullToken)['json']['error'] ?? null], "Beitrag ({$state}): 404");
    }
    T::same([404, 404], [$call("/api/v1/content/pages/{$draftPage}", $fullToken)['status'], $call('/api/v1/content/posts/999999', $fullToken)['status']], 'Seitenentwurf und Unbekanntes gleich');
    T::same($page, $get("/api/v1/content/pages/{$page}", $fullToken)['data']['id'], 'veröffentlichte Seite');
    T::same(403, $call('/api/v1/content/akten', $fullToken)['status'], 'abgeschalteter Inhaltstyp');
    T::same($call('/api/v1/content/akten', $fullToken)['body'], $call('/api/v1/content/gibtsnicht', $fullToken)['body'], 'unbekannter Typ antwortet gleich');
    T::same(404, $call("/api/v1/content/rezepte/{$file}", $fullToken)['status'], 'Eintrag eines anderen Typs');
    $entry = $get("/api/v1/content/rezepte/{$recipe}", $fullToken);
    T::same([['portionen', 4]], array_map(static fn (array $field): array => [$field['key'], $field['value'] + 0], $entry['data']['fields']), 'nur öffentliche Felder', json_encode($entry));
    T::check(!str_contains(json_encode($entry), 'geheimpreis') && !str_contains(json_encode($entry), 'inkaufspreis'), 'nicht öffentliches Feld fehlt ganz');
    $categories = array_column($get('/api/v1/taxonomies/categories', $fullToken)['data'], 'slug');
    T::check(in_array('netze', $categories, true) && !in_array('geheimprojekt', $categories, true), 'Kategorie nur mit veröffentlichten Beiträgen', json_encode($categories));
    T::same([$tagOpen], array_column($get('/api/v1/taxonomies/tags', $fullToken)['data'], 'id'), 'Schlagwort ebenso');
    T::same([], $get("/api/v1/content/posts?tag={$tagIntern}", $fullToken)['data'], 'Schlagwort eines Entwurfs findet nichts');
    T::same([$post], array_column($get("/api/v1/content/posts?category={$catTech}", $fullToken)['data'], 'id'), 'Kategorie samt Unterkategorie');
    $search = $get('/api/v1/search?q=zebrafink', $fullToken);
    $found = array_map(static fn (array $item): string => $item['type'] . ':' . $item['id'], $search['data']);
    sort($found);
    $expected = ["pages:{$page}", "posts:{$post}", "posts:{$german}", "rezepte:{$recipe}"];
    sort($expected);
    T::check(array_diff($found, $expected) === [] && array_diff(["pages:{$page}", "posts:{$post}", "posts:{$german}"], $found) === [], 'Suche: nur veröffentlichte Treffer', json_encode($found));
    $urls = array_column($get('/api/v1/sitemap?type=posts', $fullToken)['data'], 'id');
    T::check(in_array($post, $urls, true) && array_intersect($hidden, $urls) === [], 'Sitemap ebenso');
});

T::run('Noindex', static function () use ($pdo, $get, $fullToken, $german): void {
    $pdo->exec("INSERT INTO cms_seo_meta (content_type, content_id, robots_index) VALUES ('post', {$german}, 0) ON DUPLICATE KEY UPDATE robots_index = 0");
    T::check(!in_array($german, array_column($get('/api/v1/sitemap', $fullToken)['data'], 'id'), true), 'Sitemap ohne „noindex“');
    $pdo->exec("DELETE FROM cms_seo_meta WHERE content_id = {$german}");
});

T::run('Lücken in Sprachfassungen', static function () use ($get, $token, $narrow, $fullToken, $insert, $text, $pdo): void {
    $id = $insert('posts', ['title' => 'Lueckentitel', 'slug' => 'luecke', 'content' => $text('Lueckentext'), 'title_en' => 'Gap title']);
    $other = $insert('posts', ['title' => 'Lueckentitel zwei', 'slug' => 'luecke-zwei', 'content' => $text('Lueckentext'), 'content_en' => $text('Gap text')]);
    foreach ([$fullToken, (string) ($token($narrow)['json']['access_token'] ?? '')] as $accessToken) {
        $item = $get("/api/v1/content/posts/{$id}?locale=en", $accessToken)['data'];
        T::same(['en', 'Gap title', ''], [$item['locale'], $item['title'], $item['content']], 'kein deutscher Text in der englischen Fassung');
        T::same('', $get("/api/v1/content/posts/{$other}?locale=en", $accessToken)['data']['title'], 'kein deutscher Titel');
        T::check(!str_contains((string) json_encode($get('/api/v1/content/posts?locale=en&per_page=50', $accessToken)), 'Lueckentitel'), 'auch nicht in der Liste');
    }
    $pdo->exec("DELETE FROM cms_posts WHERE id IN ({$id}, {$other})");
});

T::run('Verweise in Feldern', static function () use ($get, $create, $token, $fullToken, $pdo, $group, $post, $page, $insert, $text): void {
    $pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type, is_public) VALUES ({$group}, 'Siehe auch', 'siehe_auch', 'relation', 1), ({$group}, 'Mehr dazu', 'mehr_dazu', 'page_link', 1)");
    $id = $insert('posts', ['title' => 'Mit Verweisen', 'slug' => 'mit-verweisen', 'content' => $text('Text'), 'custom_fields_json' => json_encode(['v' => 1, 'fields' => ['siehe_auch' => ["post:{$post}", "page:{$page}"], 'mehr_dazu' => "page:{$page}"]])]);
    $fields = array_column($get("/api/v1/content/posts/{$id}", $fullToken)['data']['fields'], null, 'key');
    T::same([2, 2], [count($fields['siehe_auch']['links'] ?? []), count($fields['siehe_auch']['value'] ?? [])], 'beide Ziele');
    T::check(str_starts_with((string) ($fields['mehr_dazu']['value'] ?? ''), 'http') && $fields['mehr_dazu']['value'] === $fields['mehr_dazu']['links'][0]['url'], 'Seitenverweis mit vollständiger Adresse');
    $limited = (string) ($token($create(['name' => 'Nur Beiträge', 'types' => ['posts']]))['json']['access_token'] ?? '');
    $fields = array_column($get("/api/v1/content/posts/{$id}", $limited)['data']['fields'], null, 'key');
    T::same([["post:{$post}"], 1, false], [$fields['siehe_auch']['value'] ?? null, count($fields['siehe_auch']['links'] ?? []), isset($fields['mehr_dazu'])], 'Ziele gesperrter Typen fehlen');
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$id}");
});

T::run('Gleiche Antwort bei gleichen Blöcken', static function () use ($call, $fullToken, $insert, $text, $pdo): void {
    $id = $insert('posts', ['title' => 'Diagramm', 'slug' => 'diagramm', 'content' => $text('Text', [['id' => 'a1', 'type' => 'mermaid', 'data' => ['code' => 'graph TD; A-->B']], ['id' => 'a2', 'type' => 'mermaid', 'data' => ['code' => 'graph TD; A-->B']]])]);
    $first = $call("/api/v1/content/posts/{$id}", $fullToken);
    preg_match_all('/id="(editorjs-mermaid-[^"]+)"/', (string) ($first['json']['data']['content'] ?? ''), $ids);
    T::same([2, 2], [count($ids[1]), count(array_unique($ids[1]))], 'Kennungen eindeutig');
    T::same(304, $call("/api/v1/content/posts/{$id}", $fullToken, null, ['If-None-Match: ' . ($first['headers']['etag'][0] ?? '')])['status'], 'unverändert: 304');
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$id}");
});

T::run('Medien', static function () use ($get, $call, $fullToken, $post, $hidden): void {
    $paths = array_column($get('/api/v1/media?per_page=50', $fullToken)['data'], 'path');
    foreach (['2026/titel.png', '2026/im-text.png', '2026/feld.png', '2026/franz.png'] as $path) {
        T::check(in_array($path, $paths, true), "{$path} genannt", json_encode($paths));
    }
    foreach (['2026/entwurf.png', '2026/franz-entwurf.png', '2026/vertraulich.pdf', 'member/7/im-text.png', 'privat/im-text.png', 'im-text.png', '2026/im-text.pn'] as $path) {
        T::check(!in_array($path, $paths, true), "{$path} verborgen");
    }
    $own = $get("/api/v1/media?type=posts&content_id={$post}", $fullToken)['data'];
    T::same([3, 'image/png', 1], [count($own), $own[0]['mime_type'] ?? null, $own[0]['width'] ?? null], 'Dateien eines Inhalts mit Angaben');
    T::same([], $get("/api/v1/media?type=posts&content_id={$hidden['Entwurf']}", $fullToken)['data'], 'Dateien eines Entwurfs verborgen');
    T::same(400, $call("/api/v1/media?content_id={$post}", $fullToken)['status'], 'ID ohne Typ');
});

T::run('Sprachen', static function () use ($get, $call, $token, $narrow, $fullToken, $post, $german, $site): void {
    T::same(['de', 'en', 'fr'], array_column($get('/api/v1/locales', $fullToken)['data'], 'code'), 'alle Sprachen');
    $en = $get("/api/v1/content/posts/{$post}?locale=en", $fullToken)['data'];
    T::same(['en', 'Open post', 'open-post', ''], [$en['locale'], $en['title'], $en['slug'], $en['excerpt']], 'englische Fassung; fehlender Auszug bleibt leer');
    T::check(str_contains($en['content'], 'English zebra text') && str_contains($en['url'], '/en/'), 'Text und Adresse englisch', $en['url']);
    $fr = $get("/api/v1/content/posts/{$post}?locale=fr", $fullToken)['data'];
    T::same(['fr', 'Article ouvert', 'Titre', ['de', 'en', 'fr']], [$fr['locale'], $fr['title'], $fr['meta_title'], $fr['available_locales']], 'französische Fassung');
    T::same(404, $call("/api/v1/content/posts/{$german}?locale=fr", $fullToken)['status'], 'Entwurf einer Übersetzung: 404');
    $list = $get('/api/v1/content/posts?locale=fr', $fullToken);
    T::same([$post], array_column($list['data'], 'id'), 'Liste nur mit vorhandenen Fassungen');
    $fallback = $get("/api/v1/content/posts/{$german}?locale=fr&fallback=true", $fullToken)['data'];
    T::same(['de', 'Nur auf Deutsch', ['de']], [$fallback['locale'], $fallback['title'], $fallback['available_locales']], 'Rückfall nennt die gelieferte Sprache');
    T::check(!str_contains(json_encode($fallback), 'rouillon'), 'nichts aus dem Entwurf der Übersetzung');
    T::same([$post], array_column($get('/api/v1/content/posts?locale=fr&slug=article-ouvert', $fullToken)['data'], 'id'), 'übersetzter Slug');
    T::same(200, $site->request((string) parse_url($fr['url'], PHP_URL_PATH))['status'], 'Adresse der Fassung funktioniert');

    $narrowToken = (string) ($token($narrow)['json']['access_token'] ?? '');
    $me = $get('/api/v1/client', $narrowToken)['data'];
    T::same([['posts'], ['en']], [$me['types'], $me['locales']], 'eingeschränkter Client');
    $items = $get('/api/v1/content/posts', $narrowToken)['data'];
    T::same([[$post], ['en']], [array_column($items, 'id'), array_column($items, 'locale')], 'ohne Angabe gilt seine Sprache');
    T::same(['en'], $get("/api/v1/content/posts/{$post}", $narrowToken)['data']['available_locales'], 'andere Fassungen bleiben ungenannt');
    foreach (['/api/v1/content/posts?locale=de' => 'locale_not_allowed', '/api/v1/content/posts?locale=xx' => 'locale_not_allowed', '/api/v1/content/posts?fallback=1' => 'locale_not_allowed', '/api/v1/content/pages' => 'type_not_allowed', '/api/v1/search?q=zebra&type=pages' => 'type_not_allowed'] as $path => $error) {
        T::same([403, $error], [$call($path, $narrowToken)['status'], $call($path, $narrowToken)['json']['error'] ?? null], $path);
    }
    T::same(['2026/titel.png'], array_column($get('/api/v1/media', $narrowToken)['data'], 'path'), 'Medien nur aus der erlaubten Sprache');
});

T::run('Inhalt, Seiten und Zwischenspeicher', static function () use ($get, $call, $fullToken, $post, $german, $pdo, $site): void {
    $detail = $get("/api/v1/content/posts/{$post}", $fullToken)['data'];
    T::check(str_contains($detail['content'], 'href="' . $site->base . '/firma"') && !str_contains($detail['content'], '<script'), 'Text mit vollständigen Adressen, ohne Skripte', $detail['content']);
    T::same([$site->base . '/uploads/2026/titel.png', 'Metatitel', ['netze'], ['offen']], [$detail['featured_image'], $detail['meta_title'], array_column($detail['categories'], 'slug'), array_column($detail['tags'], 'slug')], 'Angaben zum Beitrag');
    $first = $get('/api/v1/content/posts?per_page=1', $fullToken);
    $second = $get('/api/v1/content/posts?per_page=1&page=2', $fullToken);
    T::check($first['pagination']['total_pages'] === $first['pagination']['total'] && $first['data'][0]['id'] !== $second['data'][0]['id'], 'Seiten überschneiden sich nicht');
    T::same([], $get('/api/v1/content/posts?page=9999', $fullToken)['data'], 'hinter der letzten Seite');
    T::same([$post], array_column(array_filter($get('/api/v1/content/posts?updated_since=2026-02-15T00:00:00Z&order=updated', $fullToken)['data'], static fn (array $item): bool => in_array($item['id'], [$post, $german], true)), 'id'), 'geändert seit');
    T::same([$post], array_column($get('/api/v1/content/posts?locale=fr&updated_since=2026-03-20', $fullToken)['data'], 'id'), 'auch geänderte Übersetzung zählt');
    $response = $call('/api/v1/content/posts', $fullToken);
    T::same([['private, no-cache'], ['Authorization']], [$response['headers']['cache-control'] ?? null, $response['headers']['vary'] ?? null], 'nur privat zwischenspeichern');
    T::check(!isset($response['headers']['access-control-allow-origin'], $response['headers']['set-cookie']), 'keine Freigabe für fremde Websites, kein Cookie');
    T::same(304, $call('/api/v1/content/posts', $fullToken, null, ['If-None-Match: ' . ($response['headers']['etag'][0] ?? '')])['status'], 'unverändert: 304');
    foreach (['per_page=51', 'page=0', 'page[]=1', 'order=id', 'updated_since=gestern', 'locale=de%27', 'category=x'] as $query) {
        $response = $call('/api/v1/content/posts?' . $query, $fullToken);
        T::same([400, 'invalid_request'], [$response['status'], $response['json']['error'] ?? null], "ungültig: {$query}");
    }
    T::same(400, $call('/api/v1/search', $fullToken)['status'], 'Suche ohne Begriff');
});

T::run('Limit je Client', static function () use ($create, $call, $forget): void {
    $client = $create(['name' => 'Limit', 'kind' => 'key', 'scopes' => ['content:read'], 'rate_limit' => '10']);
    while ((int) date('s') > 52) {
        sleep(1); // Fenster nicht mitten in der Messung wechseln
    }
    $statuses = [];
    for ($i = 0; $i < 12; $i++) {
        $statuses[] = ($last = $call('/api/v1/client', $client['secret']))['status'];
    }
    T::same([...array_fill(0, 10, 200), 429, 429], $statuses, 'zehn erlaubt, danach 429');
    T::same(['10', '0', 'rate_limited'], [$last['headers']['ratelimit-limit'][0] ?? null, $last['headers']['ratelimit-remaining'][0] ?? null, $last['json']['error'] ?? null], 'Kopfzeilen');
    T::check((int) ($last['headers']['retry-after'][0] ?? 0) > 0, 'Wartezeit genannt');
    T::same(10, (int) $GLOBALS['one']('SELECT request_count FROM cms_api_client_usage WHERE api_client_id = ?', [$client['id']]), 'Nutzung gezählt');
    $forget();
});

T::run('Widerruf, Ablauf und neues Geheimnis', static function () use ($create, $token, $call, $adminPost, $pdo, $one, $forget): void {
    $client = $create(['name' => 'Wechsel']);
    $first = (string) $token($client)['json']['access_token'];
    T::same(200, $call('/api/v1/client', $first)['status'], 'Token gilt');
    $adminPost(['action' => 'update', 'client' => $client['id'], 'name' => 'Wechsel', 'scopes' => ['media:read'], 'is_active' => '1']);
    T::same([403, 200], [$call('/api/v1/content/posts', $first)['status'], $call('/api/v1/media', $first)['status']], 'entzogener Scope wirkt auf laufende Tokens');
    $html = $adminPost(['action' => 'rotate', 'client' => $client['id']]);
    preg_match('/angezeigt\): (cms_secret_[a-f0-9]+)/', $html, $new);
    T::check(($new[1] ?? '') !== '' && $new[1] !== $client['secret'], 'neues Geheimnis');
    T::same([401, 401, 200], [$call('/api/v1/client', $first)['status'], $token($client)['status'], $token(['secret' => $new[1]] + $client)['status']], 'altes Geheimnis und altes Token gelten sofort nicht mehr');
    $client['secret'] = $new[1];
    $second = (string) $token($client)['json']['access_token'];
    $pdo->exec('UPDATE cms_api_clients SET expires_at = ' . (time() + 100) . " WHERE id = {$client['id']}");
    T::check(($short = $token($client)['json']['expires_in'] ?? 900) <= 100, 'Token endet spätestens mit dem Client', (string) $short);
    $pdo->exec('UPDATE cms_api_clients SET expires_at = ' . (time() - 1) . " WHERE id = {$client['id']}");
    T::same([401, 401], [$call('/api/v1/client', $second)['status'], $token($client)['status']], 'abgelaufen');
    $pdo->exec("UPDATE cms_api_clients SET expires_at = 0 WHERE id = {$client['id']}");
    T::same(200, $call('/api/v1/client', $second)['status'], 'verlängert');
    T::check(str_contains($adminPost(['action' => 'delete', 'client' => $client['id']]), 'erst nach dem Widerruf'), 'Löschen nur nach dem Widerruf');
    $adminPost(['action' => 'revoke', 'client' => $client['id']]);
    T::same([401, 401], [$call('/api/v1/client', $second)['status'], $token($client)['status']], 'widerrufen');
    T::same('revoked', $one('SELECT last_failure FROM cms_api_clients WHERE id = ?', [$client['id']]), 'spätere Verwendung ist vermerkt');
    $audit = (int) $one("SELECT COUNT(*) FROM cms_audit_log WHERE action LIKE 'api.client.%' AND entity_id = ?", [$client['id']]);
    $adminPost(['action' => 'delete', 'client' => $client['id']]);
    T::same([0, 0, $audit + 1], [(int) $one('SELECT COUNT(*) FROM cms_api_clients WHERE id = ?', [$client['id']]), (int) $one('SELECT COUNT(*) FROM cms_api_client_usage WHERE api_client_id = ?', [$client['id']]),
        (int) $one("SELECT COUNT(*) FROM cms_audit_log WHERE action LIKE 'api.client.%' AND entity_id = ?", [$client['id']])], 'gelöscht, Audit-Einträge bleiben');
    $forget();
});

T::run('Veränderte Tokens', static function () use ($fullToken, $call, $site): void {
    [$head, $body, $signature] = explode('.', $fullToken);
    $encode = static fn (array $data): string => rtrim(strtr(base64_encode((string) json_encode($data, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    $claims = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
    foreach (['andere Scopes' => $head . '.' . $encode(['scope' => 'content:read posts:write'] + $claims) . '.' . $signature, 'ohne Unterschrift' => $encode(['typ' => 'JWT', 'alg' => 'none']) . '.' . $body . '.'] as $case => $forged) {
        T::same(401, $call('/api/v1/client', $forged)['status'], $case);
    }
    foreach (['abgelaufen' => ['exp' => time() - 10], 'anderer Empfänger' => ['aud' => 'https://anderswo.example/api/v1'], 'ohne Ablauf' => ['exp' => null], 'ohne Kennung' => ['jti' => null]] as $case => $change) {
        $changed = array_filter($change + $claims, static fn (mixed $value): bool => $value !== null);
        $output = $site->runPhp('CMS\\Bootstrap::instance(); echo "TOKEN:" . Firebase\\JWT\\JWT::encode(' . var_export($changed, true) . ', CMS\\Services\\JwtService::getInstance()->deriveKey("api-client"), "HS256") . ":";');
        T::check(preg_match('/TOKEN:([^:]+):/', $output, $m) === 1, "{$case}: Token gebaut", $output);
        T::same(401, $call('/api/v1/client', $m[1] ?? '')['status'], $case);
    }
});

T::run('Durchprobieren', static function () use ($call, $token, $full, $one, $forget, $site): void {
    $forget();
    $statuses = [];
    for ($i = 0; $i <= ApiClientService::FAILURE_LIMIT; $i++) {
        $statuses[] = $call('/api/v1/client', 'cms_key_' . $full['client'] . '_' . bin2hex(random_bytes(32)))['status'];
    }
    T::same([...array_fill(0, ApiClientService::FAILURE_LIMIT, 401), 429], $statuses, 'nach 20 Fehlversuchen gesperrt');
    T::same(429, $token($full)['status'], 'auch das richtige Geheimnis wird von dort nicht mehr geprüft');
    T::same(200, $call('/api/v1/client', $GLOBALS['fullToken'])['status'], 'ausgestellte Tokens und damit der Betrieb anderer Clients laufen weiter');
    $forget();
    T::same(200, $token($full)['status'], 'nach der Frist wieder frei');
    $alerts = '';
    foreach ($GLOBALS['pdo']->query("SHOW TABLES LIKE 'cms_alert%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $alerts .= json_encode($GLOBALS['pdo']->query("SELECT * FROM {$table}")->fetchAll());
    }
    $alerts .= json_encode($GLOBALS['pdo']->query('SELECT * FROM cms_settings')->fetchAll());
    T::check(str_contains($alerts, 'api.client:' . $full['id']) && str_contains($alerts, 'api.login_failures'), 'Alarm für den Client und für die Adresse');
    T::check(!preg_match('/127\.0\.0\.1/', json_encode($GLOBALS['pdo']->query('SELECT * FROM cms_api_client_usage')->fetchAll()) . json_encode($GLOBALS['pdo']->query('SELECT * FROM cms_api_clients')->fetchAll())), 'keine IP-Adressen bei den Clients');
});

T::run('Gültige Anfragen sperren sich nicht', static function () use ($source): void {
    $code = $source('core/Services/PublicApi/ApiClientService.php');
    T::check(str_contains($code, 'Security::countDbIpAttempts(') && !str_contains($code, 'checkDbRateLimit('), 'Prüfung reserviert keinen Fehlversuch');
});

T::run('Eingrenzung bleibt bei abgeschalteten Typen und Sprachen', static function () use ($adminPost, $create, $one, $option, $pdo, $site, $admin): void {
    $client = $create(['name' => 'Eng', 'types' => ['rezepte'], 'locales' => ['fr']]);
    $pdo->exec("UPDATE cms_content_types SET is_active = 0 WHERE slug = 'rezepte'");
    $option('content_additional_locales', '[]');
    $html = $site->request('/admin/api-integrations', $admin)['body'];
    T::check(preg_match('/value="rezepte" checked/', $html) === 1 && preg_match('/value="fr" checked/', $html) === 1, 'im Formular weiter angehakt');
    $adminPost(['action' => 'update', 'client' => $client['id'], 'name' => 'Eng neu', 'scopes' => ['content:read'], 'types' => ['rezepte'], 'locales' => ['fr'], 'is_active' => '1']);
    T::same(['Eng neu', '["rezepte"]', '["fr"]'], [$one('SELECT name FROM cms_api_clients WHERE id = ?', [$client['id']]), $one('SELECT types_json FROM cms_api_clients WHERE id = ?', [$client['id']]), $one('SELECT locales_json FROM cms_api_clients WHERE id = ?', [$client['id']])], 'nach dem Speichern unverändert');
    $pdo->exec("UPDATE cms_content_types SET is_active = 1 WHERE slug = 'rezepte'");
    $option('content_additional_locales', '["fr"]');
});

T::run('Verwaltung', static function () use ($site, $adminPost, $admin, $one, $forget): void {
    foreach ([['name' => ''], ['name' => str_repeat('x', 101)], ['scopes' => ['users:admin']], ['allowed_ips' => '300.1.1.1'], ['allowed_ips' => '10.0.0.0/33'], ['rate_limit' => '9'], ['rate_limit' => '601'], ['expires_on' => '2020-01-01'], ['expires_on' => '2027-02-31'], ['types' => ['gibtsnicht']]] as $wrong) {
        $before = (int) $one('SELECT COUNT(*) FROM cms_api_clients');
        $adminPost($wrong + ['action' => 'create', 'name' => 'Falsch', 'scopes' => ['content:read']]);
        T::same($before, (int) $one('SELECT COUNT(*) FROM cms_api_clients'), 'abgewiesen: ' . mb_substr((string) json_encode($wrong), 0, 60));
    }
    $site->createUser('redaktion', 'Pruef-Kennwort-2!', 'editor');
    $editor = (string) $site->login('redaktion', 'Pruef-Kennwort-2!');
    T::same(302, $site->request('/admin/api-integrations', $editor)['status'], 'ohne Recht kein Zugriff');
    $site->grant('editor', 'api.manage');
    T::same(200, $site->request('/admin/api-integrations', $editor)['status'], 'mit Recht `api.manage`');
    $forget();
    $result = $site->request('/admin/api-integrations', $admin, ['action' => 'settings']);
    T::same('1', $one('SELECT option_value FROM cms_settings WHERE option_name = ?', [ApiClientService::OPTION_ENABLED]), 'ohne CSRF-Token keine Änderung (' . $result['status'] . ')');
});

T::run('Datenschutz und Löschfrist', static function () use ($site, $pdo, $one, $adminId, $full): void {
    $pdo->exec("INSERT INTO cms_api_client_usage (api_client_id, day, request_count) VALUES ({$full['id']}, '2020-01-01', 5)");
    $output = $site->runPhp('CMS\\Bootstrap::instance(); $s = CMS\\Services\\PublicApi\\ApiClientService::getInstance(); echo "PURGE:" . $s->countPurgeableUsage() . "/" . $s->purgeUsage() . "/" . $s->countPurgeableUsage();'
        . ' $e = CMS\\Services\\UserDataExporter::collect(CMS\\Database::instance()->getPdo(), "cms_", ' . $adminId . '); echo " EXPORT:" . json_encode($e["api_integrations"] ?? null);');
    T::check(str_contains($output, 'PURGE:1/1/0'), 'Nutzungszahlen nach 365 Tagen gelöscht', $output);
    T::check(preg_match('/EXPORT:(\[.*\])/', $output, $m) === 1 && str_contains($m[1], 'Vollzugriff') && !str_contains($m[1], '$2y$'), 'Datenauskunft nennt angelegte Integrationen ohne Geheimnis', $output);
    $site->runPhp('CMS\\Bootstrap::instance(); CMS\\Hooks::doAction("cms_user_deleted", ' . $adminId . ');');
    T::same(0, (int) $one("SELECT COUNT(*) FROM cms_api_clients WHERE created_by = {$adminId}"), 'gelöschtes Konto: Bezug entfernt');
    T::check((int) $one('SELECT COUNT(*) FROM cms_api_clients') > 3, 'Integrationen bleiben');
});

T::same([], array_values(array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/PHP (Warning|Notice|Deprecated|Fatal)|verwaltete API fehlgeschlagen/', $line) === 1)), 'keine PHP-Meldungen');
T::finish();
