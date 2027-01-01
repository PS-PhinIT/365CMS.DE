<?php
/** Teil von cookie-page: Banner, Widerruf und Seite im Browser (T452-83, T452-84, T452-88). Startet `browser.cjs`. */

declare(strict_types=1);

T::run('T452-83, T452-84, T452-88: im Browser', static function () use ($site, $option, $modules, $pdo): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $output, $missing);
    if ($node === '' || $missing !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $modules('array_fill_keys($m->getKnownModuleSlugs(), 1)');
    $option('cookie_consent_enabled', '1');
    $option('cookie_matomo_self_hosted_url', null);
    $pdo->exec("DELETE FROM cms_cookie_services WHERE slug = 'matomo'");
    $option('seo_analytics_ga4_id', 'G-ABCDE12345');
    $option('seo_analytics_ga4_enabled', '1');
    $pdo->exec("INSERT INTO cms_cookie_services (name, slug, provider, category_slug, description, cookie_names, is_essential, is_active) VALUES ('Google Analytics', 'google_analytics', 'Google', 'analytics', 'Zählt Besuche.', '_ga, _ga_*', 0, 1)");
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at) VALUES ('Mit Video', 'mit-video', '<p>Text</p>', 'published', 1, '2026-01-01 00:00:00')");
    $pdo->exec("INSERT INTO cms_cookie_categories (name, slug, description, is_required, is_active, sort_order) VALUES ('Sicherheit', 'sicherheit', 'Schützt die Website.', 1, 1, 5)");
    $pdo->exec("INSERT INTO cms_cookie_services (name, slug, provider, category_slug, description, cookie_names, is_essential, is_active) VALUES ('Schutzdienst', 'schutzdienst', 'Muster AG', 'sicherheit', 'Wehrt Angriffe ab.', 'schutz_id', 0, 1)");
    putenv('CP_ADMIN=' . LiveSite::ADMIN_USER);
    putenv('CP_PASSWORD=' . LiveSite::ADMIN_PASSWORD);
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base])) . ' 2>&1', $lines, $code);
    $finished = false;
    foreach ($lines as $line) {
        $result = json_decode($line, true);
        if (is_array($result) && isset($result['label'])) {
            T::check($result['ok'] === true, $result['label'], (string) ($result['detail'] ?? ''));
        } else {
            $finished = $finished || $line === 'fertig';
            if (str_starts_with($line, 'axe-core fehlt')) {
                T::info($line);
            }
        }
    }
    T::check($code === 0 && $finished, 'Ablauf vollständig', implode("\n", array_slice($lines, -20)));
});
