<?php
/**
 * HTTP-Teil der Suite `publication-window`: frische Installation, echte Anfragen. Eingebunden von run.php.
 */

declare(strict_types=1);

const PW_MARK = 'Zukunftsmarke';

if (!LiveSite::configured() || !extension_loaded('curl')) {
    T::info(LiveSite::skipNotice());

    return;
}

$pwSite = LiveSite::start('publicationwindow');
$pwPdo = $pwSite->pdo();
// Das mitgelieferte Theme hat eine eigene Kontaktvorlage ohne Seiteninhalt. Ohne sie zeigt die Route die Seite „contact“.
unlink($pwSite->dir . '/themes');
mkdir($pwSite->dir . '/themes/cms-default', 0755, true);
foreach (array_diff(scandir(dirname(__DIR__, 2) . '/CMS/themes/cms-default') ?: [], ['.', '..', 'contact.php']) as $pwEntry) {
    symlink(dirname(__DIR__, 2) . '/CMS/themes/cms-default/' . $pwEntry, $pwSite->dir . '/themes/cms-default/' . $pwEntry);
}

/** PHP in der Installation, mit den Funktionen der Website. */
function pwPhp(LiveSite $site, string $code): string
{
    return trim($site->runPhp("require_once ABSPATH . 'includes/functions.php';\n\\CMS\\Services\\SiteTimeZone::apply(\\CMS\\Database::instance());\n" . $code));
}

function pwOption(PDO $pdo, string $name, string $value): void
{
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 1')->execute([$name, $value]);
}

/** @param array<string, mixed> $values */
function pwInsert(PDO $pdo, string $table, array $values): int
{
    $pdo->prepare('INSERT INTO cms_' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
}

/** Ortszeit der Website, `$offset` Sekunden ab jetzt. */
function pwTime(LiveSite $site, int $offset): string
{
    static $zone = null;
    $zone ??= new DateTimeZone(pwPhp($site, 'echo date_default_timezone_get();'));

    return (new DateTimeImmutable('@' . (time() + $offset)))->setTimezone($zone)->format('Y-m-d H:i:s');
}

function pwBlocks(string $text): string
{
    return (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => $text]]]]);
}

$pwPdo->exec("DELETE FROM cms_pages WHERE slug IN ('contact', 'kontakt', 'cookies', 'impressum', 'datenschutz')");
$pwLater = pwTime($pwSite, 86400);
$pwPages = [];
foreach (['allgemein' => 'plan-seite', 'imprint' => 'impressum', 'terms' => 'agb', 'accessibility' => 'plan-barrierefrei', 'contact' => 'contact'] as $key => $slug) {
    $pwPages[$key] = pwInsert($pwPdo, 'pages', ['title' => PW_MARK . ' ' . $key, 'slug' => $slug, 'content' => pwBlocks(PW_MARK . ' Text ' . $key), 'title_en' => PW_MARK . ' en ' . $key,
        'slug_en' => $slug . '-en', 'content_en' => pwBlocks(PW_MARK . ' English ' . $key), 'status' => 'published', 'author_id' => 1, 'category_id' => 1, 'published_at' => $pwLater]);
}
foreach (['imprint_page_id' => 'imprint', 'terms_page_id' => 'terms', 'accessibility_page_id' => 'accessibility', 'cms_loginpage_terms_page_id' => 'terms', 'cms_loginpage_imprint_page_id' => 'imprint'] as $option => $key) {
    pwOption($pwPdo, $option, (string) $pwPages[$key]);
}
pwOption($pwPdo, 'seo_llms_txt_enabled', '1');

$pwSite->createUser('leser', 'Leser-Test-2026!x');
$pwReader = $pwSite->login('leser', 'Leser-Test-2026!x');

/** Ausgaben, die eine Seite zeigen oder verlinken. Die API antwortet nur Angemeldeten. */
$pwPaths = [
    'Seite' => '/plan-seite',
    'Seite englisch' => '/en/plan-seite-en',
    'Kontaktseite' => '/contact',
    'Kontaktseite, zweite Adresse' => '/kontakt',
    'Impressum' => '/impressum',
    'Suche' => '/search?q=' . PW_MARK,
    'Sitemap' => '/pages.xml',
    'llms.txt' => '/llms.txt',
    'API, Liste' => '/api/v1/pages?q=' . PW_MARK,
    'API, einzeln' => '/api/v1/pages/plan-seite',
    'Startseite mit Rechtslinks' => '/',
    'Registrierung' => '/cms-register',
];
$pwNeedle = static fn (string $body): bool => preg_match('~' . PW_MARK . ' (?!\|)|/plan-|/impressum"|/agb"~', $body) === 1;
/** @var array<string, string> $pwInternal Auskünfte ohne eigene Adresse */
$pwInternalCode = <<<'PHP'
$db = \CMS\Database::instance();
$ids = array_map('intval', $db->get_col("SELECT id FROM cms_pages WHERE title LIKE 'Zukunftsmarke%' ORDER BY id"));
$has = static fn (mixed $value): bool => preg_match('/Zukunftsmarke|plan-|impressum|agb/', (string) json_encode($value, JSON_UNESCAPED_SLASHES)) === 1;
$out = [];
$out['Rechtslinks'] = count(\CMS\Services\Legal\LegalPageLinks::published());
$out['Datenschutz-Adresse'] = \CMS\Services\Legal\LegalPageLinks::privacyUrl('/plan-seite') !== '';
$out['Anmeldeseite'] = $has((new ReflectionMethod(\CMS\Services\CmsAuthPageService::class, 'resolvePageLink'))->invoke(\CMS\Services\CmsAuthPageService::getInstance(), $ids[2], 'x'));
$out['Ziele der Weiterleitungen'] = $has((new ReflectionMethod(\CMS\Services\RedirectService::class, 'getPageTargetUrl'))->invoke(\CMS\Services\RedirectService::getInstance(), $ids[0]));
$out['Linkprüfung'] = (new \CMS\Services\Links\InternalLinkResolver())->problem(\CMS\Services\Links\LinkTarget::parse('/plan-seite')) === '';
$out['IndexNow'] = $has((new ReflectionMethod(\CMS\Services\IndexingService::class, 'buildContentIndexNowUrls'))->invoke(\CMS\Services\IndexingService::getInstance(), 'page', $ids[0]));
$out['Suche der Seiten'] = $has(\CMS\PageManager::instance()->search('Zukunftsmarke'));
$out['Cookie-Seite erkennt die Adresse'] = (new ReflectionMethod(\CMS\Services\Cookies\CookiePage::class, 'detect'))->invoke(null, '/plan-seite') !== null;
$source = \CMS\Services\SiteTable\SiteTableContentSource::class;
foreach (['de', 'en'] as $locale) {
    $out['Inhaltstabelle, alle Seiten ' . $locale] = count((new ReflectionMethod($source, 'loadPages'))->invoke(null, $db, 'cms_', 50, $locale)) === count($ids);
    $out['Inhaltstabelle, gewählte Seiten ' . $locale] = count((new ReflectionMethod($source, 'loadPagesByIds'))->invoke(null, $db, 'cms_', $ids, $locale)) === count($ids);
    $out['Inhaltstabelle, Kategorie ' . $locale] = count((new ReflectionMethod($source, 'loadPagesByCategory'))->invoke(null, $db, 'cms_', 1, $locale)) === count($ids);
}
$out['Übersetzte Menüadresse'] = str_contains((string) json_encode((new ReflectionMethod(\CMS\Services\Content\Translation\MenuLocalizer::class, 'resolve'))->invoke(null, ['/agb'], 'en')), 'agb-en');
// Die Funktion aus orders.php allein: Die Datei selbst zeichnet die ganze Kasse.
preg_match('/^function cms_checkout_resolve_page_link.*?^}/ms', (string) file_get_contents(ABSPATH . 'orders.php'), $function);
eval('use CMS\Database; ' . $function[0]);
$out['Kasse'] = cms_checkout_resolve_page_link($db, $ids[2], 'AGB')['url'] !== '';
echo json_encode($out, JSON_UNESCAPED_UNICODE);
PHP;

$pwAssert = static function (bool $live) use ($pwSite, $pwPaths, $pwReader, $pwNeedle, $pwInternalCode): void {
    $when = $live ? 'nach dem Termin' : 'vor dem Termin';
    foreach ($pwPaths as $name => $path) {
        $response = $pwSite->request($path, str_starts_with($path, '/api/') ? $pwReader : null);
        T::same($live, $pwNeedle($response['body'] . $response['location']), $name . ' ' . $when . ($live ? ': sichtbar' : ': nicht sichtbar'));
        T::check($response['status'] < 500, $name . ' ' . $when . ': Status ' . $response['status']);
    }
    $raw = pwPhp($pwSite, $pwInternalCode);
    $internal = json_decode($raw, true);
    if (!T::check(is_array($internal), 'Auskünfte ohne eigene Adresse lesbar', $raw)) {
        return;
    }
    foreach ($internal as $name => $value) {
        T::same($name === 'Rechtslinks' ? ($live ? 2 : 0) : $live, $value, $name . ' ' . $when);
    }
};

T::run('T461-90: geplante Seite vor dem Termin auf keinem Weg sichtbar', static function () use ($pwSite, $pwAssert): void {
    $pwAssert(false);
    T::same([404, 404, 404], array_map(static fn (string $path): int => $pwSite->request($path)['status'], ['/plan-seite', '/en/plan-seite-en', '/impressum']), 'Gast: 404 wie bei einer unbekannten Adresse');
    $admin = $pwSite->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $preview = $pwSite->request('/plan-seite', $admin);
    T::same(200, $preview['status'], 'Verwaltung: Vorschau');
    T::check(str_contains(implode(' ', $preview['headers']['x-robots-tag'] ?? []) . $preview['body'], 'noindex'), 'Vorschau mit noindex');
    T::check(str_contains(implode(' ', $preview['headers']['cache-control'] ?? []), 'no-store'), 'Vorschau wird nirgends zwischengespeichert');
    $list = $pwSite->request('/admin/pages', $admin)['body'];
    T::check(str_contains($list, 'Erscheint am '), 'Seitenliste nennt den Termin');
});

T::run('T461-90: erster Aufruf nach dem Termin zeigt die Seite, ohne Cron', static function () use ($pwSite, $pwPdo, $pwAssert): void {
    $pwSite->request('/sitemap.xml'); // gespeicherter Stand vor dem Termin
    $before = $pwSite->request('/')['headers']['etag'][0] ?? '';
    $pwPdo->prepare("UPDATE cms_pages SET published_at = ? WHERE title LIKE '" . PW_MARK . "%'")->execute([pwTime($pwSite, 3)]);
    pwPhp($pwSite, '\\CMS\\Services\\Content\\PublicationClock::refresh();');
    $next = (int) $pwPdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'publication_next_at'")->fetchColumn();
    T::check($next > time() && $next <= time() + 4, 'nächster Termin gemerkt');
    T::same(404, $pwSite->request('/plan-seite')['status'], 'kurz vorher: 404');
    sleep(5);
    $headers = $before !== '' ? ['If-None-Match: ' . $before] : [];
    T::same(200, $pwSite->request('/', null, null, $headers)['status'], 'Startseite: alter Stand gilt nicht mehr (kein 304)');
    $pwAssert(true);
    T::same([200, 200, 200], array_map(static fn (string $path): int => $pwSite->request($path)['status'], ['/plan-seite', '/en/plan-seite-en', '/impressum']), 'Gast: 200');
    T::same('0', (string) $pwPdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'publication_next_at'")->fetchColumn(), 'danach kein Termin mehr gemerkt');
});

T::run('B46-05: Prüfung des Termins ohne zusätzliche Abfrage, gleichzeitige Anfragen räumen einmal auf', static function () use ($pwSite, $pwPdo): void {
    $code = <<<'PHP'
$db = \CMS\Database::instance();
\CMS\Services\OptionStore::getInstance()->get('site_name');
$count = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
$count();
$a = $count();
$result = \CMS\Services\Content\PublicationClock::tick();
$b = $count();
$c = $count();
echo json_encode([$result, ($b - $a) - ($c - $b)]);
PHP;
    T::same('[false,0]', pwPhp($pwSite, $code), 'ohne fälligen Termin: keine Abfrage');
    pwOption($pwPdo, 'publication_next_at', (string) (time() + 3600));
    T::same('[false,0]', pwPhp($pwSite, $code), 'Termin in der Zukunft: keine Abfrage');
    pwOption($pwPdo, 'publication_next_at', (string) (time() - 5));
    T::same('[true,false]', pwPhp($pwSite, 'echo json_encode([\\CMS\\Services\\Content\\PublicationClock::tick(), \\CMS\\Services\\Content\\PublicationClock::tick()]);'), 'fällig: einmal aufräumen');
});

T::run('B46-05: Seite aus dem Entwurf veröffentlichen heißt „jetzt“', static function () use ($pwSite, $pwPdo): void {
    $admin = (string) $pwSite->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $id = pwInsert($pwPdo, 'pages', ['title' => 'Später', 'slug' => 'spaeter', 'content' => pwBlocks('x'), 'status' => 'draft', 'author_id' => 1, 'published_at' => pwTime($pwSite, 86400)]);
    $kept = pwInsert($pwPdo, 'pages', ['title' => 'Bleibt geplant', 'slug' => 'bleibt-geplant', 'content' => pwBlocks('x'), 'status' => 'published', 'author_id' => 1, 'published_at' => pwTime($pwSite, 86400)]);
    $token = LiveSite::pageToken($pwSite->request('/admin/pages', $admin)['body']);
    $response = $pwSite->request('/admin/pages', $admin, ['csrf_token' => $token, 'action' => 'bulk', 'bulk_action' => 'publish', 'ids' => [$id, $kept]]);
    T::same(303, $response['status'], 'Sammelaktion angenommen');
    T::same([200, 404], [$pwSite->request('/spaeter')['status'], $pwSite->request('/bleibt-geplant')['status']], 'Entwurf erscheint sofort, die schon geplante Seite behält ihren Termin');
});

T::run('T461-90, B46-06: Kommentar vor dem Termin abgelehnt', static function () use ($pwSite, $pwPdo): void {
    $ids = [];
    foreach (['spaet' => 86400, 'frueh' => -60] as $key => $offset) {
        $ids[$key] = pwInsert($pwPdo, 'posts', ['title' => 'Beitrag ' . $key, 'slug' => 'beitrag-' . $key, 'content' => pwBlocks('x'), 'status' => 'published', 'author_id' => 1, 'allow_comments' => 1, 'published_at' => pwTime($pwSite, $offset)]);
    }
    $code = static fn (int $id): string => '$ok = (new ReflectionMethod(\\CMS\\Services\\CommentService::class, "isCommentablePost"))->invoke(\\CMS\\Services\\CommentService::getInstance(), ' . $id . '); echo json_encode($ok);';
    T::same(['false', 'true'], [pwPhp($pwSite, $code($ids['spaet'])), pwPhp($pwSite, $code($ids['frueh']))], 'geplanter Beitrag nimmt keinen Kommentar an, veröffentlichter schon');
    foreach ($ids as $key => $id) {
        $pwSite->request('/comments/post', null, ['post_id' => (string) $id, 'author' => 'Gast', 'email' => 'gast@example.test', 'comment' => 'Kommentar zu ' . $key]);
    }
    T::same(0, (int) $pwPdo->query('SELECT COUNT(*) FROM cms_comments WHERE post_id = ' . $ids['spaet'])->fetchColumn(), 'nichts gespeichert');
});

T::run('T461-100, B46-09: Weiterleitung auf private und geplante Inhalte', static function () use ($pwSite, $pwPdo, $pwReader): void {
    $private = ['status' => 'private', 'author_id' => 1, 'published_at' => pwTime($pwSite, -60), 'content' => pwBlocks('x'), 'content_en' => pwBlocks('x')];
    pwInsert($pwPdo, 'posts', ['title' => 'Intern', 'slug' => 'geheim-beitrag', 'title_en' => 'Internal', 'slug_en' => 'secret-post'] + $private);
    pwInsert($pwPdo, 'pages', ['title' => 'Intern', 'slug' => 'geheim-seite', 'title_en' => 'Internal', 'slug_en' => 'secret-page'] + $private);
    pwInsert($pwPdo, 'pages', ['title' => 'Plan', 'slug' => 'geheim-plan', 'content' => pwBlocks('x'), 'status' => 'published', 'author_id' => 1, 'published_at' => pwTime($pwSite, 86400)]);
    pwInsert($pwPdo, 'pages', ['title' => 'Offen', 'slug' => 'offen-seite', 'content' => pwBlocks('x'), 'status' => 'published', 'author_id' => 1]);
    $type = pwInsert($pwPdo, 'content_types', ['slug' => 'akten', 'label' => 'Akten', 'route_prefix' => 'akten', 'is_active' => 1, 'settings_json' => '{}']);
    pwInsert($pwPdo, 'content_entries', ['content_type_id' => $type, 'title' => 'Intern', 'slug' => 'geheim-akte'] + $private);
    foreach (['alt-beitrag' => '/blog/geheim-beitrag', 'alt-seite' => '/geheim-seite', 'alt-seite-en' => '/en/secret-page', 'alt-akte' => '/akten/geheim-akte', 'alt-plan' => '/geheim-plan', 'alt-offen' => '/offen-seite',
        'alt-fremd' => 'https://example.org/ziel', 'alt-unbekannt' => '/gibt-es-nicht'] as $source => $target) {
        pwInsert($pwPdo, 'redirect_rules', ['source_path' => '/' . $source, 'target_url' => $target, 'redirect_type' => 301, 'is_active' => 1]);
    }
    foreach (glob($pwSite->dir . '/cache/*.cache') ?: [] as $file) {
        unlink($file);
    }
    $secret = static fn (array $response): bool => preg_match('/geheim-|secret-/', $response['location'] . $response['body']) === 1;
    $private = ['alter Beitrag' => '/alt-beitrag', 'alte Seite' => '/alt-seite', 'alte englische Seite' => '/alt-seite-en', 'alter Eintrag' => '/alt-akte', 'deutsche Adresse mit englischem Slug' => '/blog/secret-post'];
    foreach ($private as $label => $path) {
        $response = $pwSite->request($path);
        T::same(302, $response['status'], $label . ': Gast zur Anmeldung');
        T::check(str_contains($response['location'], 'login') && preg_match('/geheim-|secret-p(?!ost$)/', $response['location']) === 0, $label . ': Adresse nicht genannt', $response['location']);
    }
    $plan = $pwSite->request('/alt-plan');
    T::same([404, false], [$plan['status'], $secret($plan)], 'geplante Seite: 404 ohne neue Adresse');
    foreach (['alt-offen' => '/offen-seite', 'alt-fremd' => 'https://example.org/ziel', 'alt-unbekannt' => '/gibt-es-nicht'] as $source => $target) {
        $response = $pwSite->request('/' . $source);
        T::check($response['status'] === 301 && str_ends_with($response['location'], $target), $source . ': leitet weiter wie bisher', $response['status'] . ' ' . $response['location']);
    }
    foreach (['/alt-beitrag' => 'geheim-beitrag', '/alt-seite' => 'geheim-seite', '/alt-akte' => 'geheim-akte'] as $path => $slug) {
        $response = $pwSite->request($path, $pwReader);
        T::check($response['status'] === 301 && str_contains($response['location'], $slug), $path . ': angemeldet weiter mit 301 (ohne Bereichsregel wie bisher)', $response['status'] . ' ' . $response['location']);
    }
});

T::run('B46-05: Nach dem Tausch der Dateien nennt „Updates“ die Seiten, obwohl der erste Aufruf das Schema schon angehoben hat', static function () use ($pwSite, $pwPdo): void {
    $admin = (string) $pwSite->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $shown = static fn (): bool => str_contains($pwSite->request('/admin/updates', $admin)['body'], 'Seiten mit Termin in der Zukunft');
    $page = pwInsert($pwPdo, 'pages', ['title' => 'Wartet noch', 'slug' => 'wartet-noch', 'content' => pwBlocks('x'), 'status' => 'published', 'author_id' => 1, 'published_at' => pwTime($pwSite, 86400)]);
    T::same(false, $shown(), 'ohne Update kein Hinweis');
    foreach (['sitemap.xml', 'pages.xml'] as $file) {
        file_put_contents($pwSite->dir . '/' . $file, '<urlset><url><loc>/wartet-noch</loc></url></urlset>');
    }
    $pwPdo->exec("DELETE FROM cms_settings WHERE option_name = 'publication_next_at'");
    $pwPdo->exec("UPDATE cms_settings SET option_value = 'v36' WHERE option_name IN ('db_schema_version', 'installed_cms_schema_version')");
    $pwSite->request('/');
    T::check(!str_contains($pwSite->request('/pages.xml')['body'], 'wartet-noch'), 'die gespeicherte Sitemap von vorher nennt die Seite nicht weiter');
    T::same(\CMS\SchemaManager::SCHEMA_VERSION, $pwPdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'db_schema_version'")->fetchColumn(), 'der erste Aufruf hebt das Schema an');
    T::same(true, $shown(), 'der Hinweis steht trotzdem da');
    $pwPdo->exec("UPDATE cms_pages SET published_at = '2026-01-01 10:00:00' WHERE published_at > NOW()");
    T::same(false, $shown(), 'sind alle erschienen, entfällt er');
    $pwPdo->exec("DELETE FROM cms_pages WHERE id = {$page}");
});

T::run('Website vor dem Datenbank-Update ohne Fehler 500', static function () use ($pwSite, $pwPdo): void {
    $pwPdo->exec("DELETE FROM cms_settings WHERE option_name = 'publication_next_at'");
    $pwPdo->exec('RENAME TABLE cms_content_entries TO cms_content_entries_weg');
    foreach (['/', '/plan-seite', '/alt-seite', '/alt-akte', '/sitemap.xml'] as $path) {
        $status = $pwSite->request($path)['status'];
        T::check($status < 500, $path . ': ' . $status);
    }
    $pwPdo->exec('RENAME TABLE cms_content_entries_weg TO cms_content_entries');
    preg_match_all('/^.*PHP (?:Fatal|Warning|Deprecated|Notice).*$/m', $pwSite->logs(), $found);
    T::same([], array_slice($found[0], 0, 3), 'Protokoll ohne Fehler und Warnungen');
});
