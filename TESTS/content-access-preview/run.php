<?php
/**
 * Vorschau als Redaktion, Gast und Person mit Zugang (Release 4.6.1, K461-39): Live-Vorschau, gespeicherte Vorschau, Vorschau-Link und
 * Auswahl im Editor (`browser.cjs`).
 *
 * Aufruf: php TESTS/content-access-preview/run.php [-v]   (braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER; Browser: NODE_PATH mit playwright,
 * CMS_TEST_AXE = Pfad zu axe.min.js)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('accesspreview');
$site->request('/');
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp('require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . ";\nCMS\\Bootstrap::instance();\n" . $code);
    $data = json_decode(explode('@@', $output)[1] ?? '', true);
    T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 1500));

    return $data;
};
$ids = $run(<<<'PHP'
Zugriff::leeren();
CMS\Services\Content\Types\ContentTypeRepository::getInstance()->save(0, ['key' => 'projekt', 'label' => 'Projekte', 'singular' => 'Projekt', 'route_prefix' => 'projekte', 'content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'is_active' => '1']);
$p = Zugriff::einfuegen('subscription_plans', ['name' => 'Premium', 'slug' => 'premium']);
$block = static fn (string $text, ?array $tune = null): array => ['type' => 'paragraph', 'data' => ['text' => $text]] + ($tune !== null ? ['tunes' => ['cmsAccess' => $tune]] : []);
$text = static fn (int $rule): string => json_encode(['blocks' => [$block('Haupttext'), $block('Nurfuer', ['rule' => $rule, 'mode' => 'only']), $block('Nichtfuer', ['rule' => $rule, 'mode' => 'except']), $block('Kaputt', ['rule' => 99999, 'mode' => 'only'])]]);
$type = (int) CMS\Database::instance()->get_var("SELECT id FROM cms_content_types WHERE slug = 'projekt'");
$make = static function (?int $own, int $rule) use ($text, $type): array {
    return [
        'post' => Zugriff::inhalt(['content' => $text($rule), 'content_en' => $text($rule), 'title' => 'Beitrag', 'title_en' => 'Post', 'status' => 'draft', 'access_rule_id' => $own]),
        'page' => Zugriff::inhalt(['content' => $text($rule), 'content_en' => $text($rule), 'title' => 'Seite', 'title_en' => 'Page', 'status' => 'draft', 'access_rule_id' => $own], 'pages'),
        'projekt' => Zugriff::inhalt(['content' => $text($rule), 'content_en' => $text($rule), 'title' => 'Projekt', 'title_en' => 'Project', 'status' => 'draft', 'access_rule_id' => $own, 'content_type_id' => $type], 'content_entries'),
    ];
};
$rule = Zugriff::regel(['plan' => $p], 'Nur Premium');
$ids = ['regel' => $rule, 'zu' => $make($rule, $rule), 'offen' => $make(null, $rule)];
foreach (['zu', 'offen'] as $name) {
    foreach ($ids[$name] as $kind => $id) {
        $ids['link'][$name][$kind] = basename((string) parse_url((string) (CMS\Services\Content\ContentWorkflow::instance()->createPreviewLink($kind, $id, 1)['url'] ?? ''), PHP_URL_PATH));
    }
}
Zugriff::antworte($ids);
PHP);
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);

/** Welche Teile des Textes zeigt die Seite? H Haupttext, N nur für, X nicht für, K Regel fehlt, ! Hinweis an der Stelle des Textes */
$parts = static function (string $html): string {
    $found = '';
    foreach (['H' => 'Haupttext', 'N' => 'Nurfuer', 'X' => 'Nichtfuer', 'K' => 'Kaputt', '!' => 'cms-access-notice__actions'] as $mark => $word) {
        $found .= str_contains($html, $word) ? $mark : '';
    }

    return $found;
};
$expected = ['zu' => ['editor' => 'HNXK', 'guest' => '!', 'member' => 'HN'], 'offen' => ['editor' => 'HNXK', 'guest' => 'HX', 'member' => 'HN']];

T::run('Vorschau-Link: drei Ansichten für Beitrag, Seite und Eintrag', static function () use ($site, $ids, $parts, $expected): void {
    foreach ($expected as $name => $views) {
        foreach (['post', 'page', 'projekt'] as $kind) {
            foreach ($views as $view => $content) {
                foreach (['', '/en'] as $locale) {
                    $answer = $site->request("{$locale}/preview/{$ids['link'][$name][$kind]}?access_view={$view}");
                    T::same([200, $content], [$answer['status'], $parts($answer['body'])], trim("{$kind} {$name}, {$view} {$locale}"));
                }
            }
        }
    }
    $html = $site->request('/preview/' . $ids['link']['zu']['post'])['body'];
    T::same('HNXK', $parts($html), 'ohne Auswahl die Ansicht der Redaktion');
    T::check(str_contains($html, '?access_view=guest"') && str_contains($html, '<strong aria-current="true">Redaktion</strong>') && str_contains($html, 'durch eine Zugriffsregel gesperrt'), 'Auswahl ohne JavaScript über dem Text');
    $html = $site->request('/preview/' . $ids['link']['zu']['post'] . '?access_view=guest')['body'];
    T::check(str_contains($html, 'Vorschau als Gast') && str_contains($html, 'Dieser Inhalt gehört zum Paket Premium.'), 'Gast: Zeile über dem Text und Hinweis der Regel');
    T::same('HNXK', $parts($site->request('/preview/' . $ids['link']['zu']['post'] . '?access_view=admin%22%3E')['body']), 'unbekannter Wert: Redaktion');
    T::same('HNXK', $parts($site->request('/preview/' . $ids['link']['zu']['post'] . '?access_view[]=guest')['body']), 'Liste statt Wert: Redaktion');
});

T::run('Gespeicherte Vorschau aus der Verwaltung', static function () use ($site, $ids, $admin, $parts, $expected): void {
    foreach ($expected['zu'] as $view => $content) {
        T::same($content, $parts($site->request("/preview/review?type=post&id={$ids['zu']['post']}&access_view={$view}", $admin)['body']), $view);
    }
    T::check(preg_match_all('/<a target="_self" href="\/preview\/review\?[^"]*access_view=(guest|member)[^"]*"/', $site->request("/preview/review?type=post&id={$ids['zu']['post']}", $admin)['body']) === 2, 'Links bleiben im iframe der Freigaben');
    T::same(404, $site->request("/preview/review?type=post&id={$ids['zu']['post']}&access_view=member")['status'], 'die Auswahl ersetzt kein Recht');
});

T::run('Live-Vorschau: Auswahl und ungespeicherte Regel', static function () use ($site, $ids, $admin, $parts, $expected): void {
    foreach (['post' => 'posts', 'page' => 'pages'] as $kind => $path) {
        $body = $site->request("/admin/{$path}?action=edit&id={$ids['offen'][$kind]}", $admin)['body'];
        T::check(preg_match('/<select[^>]*data-live-preview-access>(.*?)<\/select>/s', $body, $select) === 1 && preg_match_all('/<option value="(editor|guest|member)">/', $select[1]) === 3, "{$path}: Auswahl im Vorschaubereich");
        preg_match('/data-api-token="([^"]+)"/', $body, $token);
        $text = json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Haupttext']], ['type' => 'paragraph', 'data' => ['text' => 'Nurfuer'], 'tunes' => ['cmsAccess' => ['rule' => $ids['regel'], 'mode' => 'only']]], ['type' => 'paragraph', 'data' => ['text' => 'Nichtfuer'], 'tunes' => ['cmsAccess' => ['rule' => $ids['regel'], 'mode' => 'except']]]]]);
        $live = static fn (array $more, int $id): string => $parts($site->request('/preview/live', $admin, $more + ['content_type' => $kind, 'id' => (string) $id, 'editor_locale' => 'de', 'title' => 'Neu', 'slug' => 'neu-' . $kind, 'content' => $text, 'status' => 'draft', 'csrf_token' => html_entity_decode($token[1] ?? '')])['body']);
        T::same(['HNX', 'HX', 'HN'], [$live(['access_view' => 'editor'], $ids['offen'][$kind]), $live(['access_view' => 'guest'], $ids['offen'][$kind]), $live(['access_view' => 'member'], $ids['offen'][$kind])], "{$kind}: drei Ansichten");
        T::same('!', $live(['access_view' => 'guest', 'access_rule' => (string) $ids['regel']], $ids['offen'][$kind]), "{$kind}: gewählte Regel gilt vor dem Speichern");
        T::same('HX', $live(['access_view' => 'guest', 'access_rule' => '0'], $ids['zu'][$kind]), "{$kind}: gewählte Ausnahme ebenso");
        T::same(['HX', '!'], [$live(['access_view' => 'guest', 'access_rule' => ''], 0), $live(['access_view' => 'guest', 'access_rule' => (string) $ids['regel']], 0)], "{$kind}: neuer Inhalt");
    }
});

T::run('Auswahl im Browser', static function () use ($site, $ids): void {
    exec('node -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $output, $missing);
    if ($missing !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $lines = [];
    exec(implode(' ', array_map(escapeshellarg(...), ['node', __DIR__ . '/browser.cjs', $site->base, (string) json_encode([LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD]), (string) json_encode($ids), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $lines, $code);
    foreach ($lines as $line) {
        $result = json_decode($line, true);
        if (is_array($result)) {
            T::check($result['ok'] === true, $result['label'], (string) $result['detail']);
        }
    }
    T::check($code === 0 && in_array('fertig', $lines, true), 'Ablauf vollständig', implode("\n", array_slice($lines, -20)));
});

T::run('Ohne Zugriffsregel keine Auswahl', static function () use ($site, $run, $admin, $parts): void {
    $ids = $run('Zugriff::leeren(); $id = Zugriff::inhalt(["status" => "draft"]); Zugriff::antworte([$id, basename((string) parse_url((string) CMS\Services\Content\ContentWorkflow::instance()->createPreviewLink("post", $id, 1)["url"], PHP_URL_PATH))]);');
    T::check(!str_contains($site->request('/admin/posts?action=edit&id=' . $ids[0], $admin)['body'], 'data-live-preview-access'), 'Editor');
    $html = $site->request('/preview/' . $ids[1] . '?access_view=guest')['body'];
    T::check(str_contains($html, 'Geheimwort') && !str_contains($html, 'cms-access-notice'), 'Vorschau-Link wie bisher');
});

T::run('Protokolle ohne Fehler', static function () use ($site): void {
    T::same([], array_values(preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: []), 'keine PHP-Meldung');
});

T::finish();
