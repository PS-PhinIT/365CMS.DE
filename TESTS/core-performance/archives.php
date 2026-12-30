<?php
/**
 * Blog, Archive und Schlagwörter: Seitenaufteilung, Sortierung, Abfrageform und Speicherbedarf (4.3.6, AP-436-04).
 *
 * Eingebunden von `run.php` nach den Budget- und Kategorie-Prüfungen, gegen dieselbe Testinstallation (`$dbName`, `$base`, `$stats`,
 * `$scale`, `$siteDir`, `$jars`). Prüfungen mit Laufzeitgrenzen sind ab Faktor 5 verbindlich (darunter Hinweis), alle übrigen
 * gelten bei jeder Datenmenge. Daten, die eine Prüfung ändert, stellt sie wieder her; die Caches der Übersichten und Feeds leert
 * sie nach jeder Änderung direkt in der Datenbank (sonst sähe der Server bis zu 10 Minuten den alten Stand).
 *
 * Befunde: CORE-01 (Blog liest ?page), CORE-07 (Gleichstand-Regel, Beiträge ohne Datum, 404 hinter der letzten Seite), PERF-20
 * (Deferred Join), PERF-19 (Schlagwort-Übersicht in SQL, Speicher), PERF-02 (unbekannter Schlagwort-Slug ohne Vollscan), PERF-21
 * (Autorenarchiv, auch die letzte Seite über den Index je Sprache), PERF-05 (Kategoriearchiv mit STRAIGHT_JOIN), PERF-18 (Tag-Archiv und
 * Tag-Feed über sort_at); dazu die Listenkennzahlen je Liste im Cache, der tägliche Abgleich von published_at und die
 * Theme-Listen (Landing-Page, neueste und ähnliche Beiträge) in derselben Reihenfolge.
 */

declare(strict_types=1);

/** Caches der Übersichten und Listenzahlen (ThemeArchiveRepository::OVERVIEW_CACHE_KEYS) und der RSS-Feeds leeren. */
function archiveCachesClear(string $siteDir): void
{
    foreach (['theme_archive_overview_category', 'theme_archive_overview_tag', 'theme_archive_overview_tag_limited', 'theme_archive_category_counts', 'theme_archive_list_counts', 'theme_archive_legacy_tag_misses'] as $key) {
        @unlink($siteDir . '/cache/' . hash('sha512', $key) . '.cache');
    }
    foreach (glob($siteDir . '/cache/feed/rss-*.xml') ?: [] as $file) {
        @unlink($file);
    }
}

/** Größe je Datei des CacheManager (Name => Byte; CacheManager::isOwnCacheFileName()). */
function archiveCacheSizes(string $siteDir): array
{
    $sizes = [];
    foreach (glob($siteDir . '/cache/*.cache') ?: [] as $file) {
        if (preg_match('/^[0-9a-f]{128}\.cache$/D', basename($file)) !== 1) {
            continue;
        }
        clearstatcache(true, $file);
        $sizes[basename($file)] = (int) @filesize($file);
    }

    return $sizes;
}

/** Cache-Datei eines Schlüssels (CacheManager::getCacheFile()). */
function archiveCacheFile(string $key): string
{
    return hash('sha512', $key) . '.cache';
}

/** Erwartete Reihenfolge öffentlicher Beiträge (Slugs): COALESCE(published_at, created_at) absteigend, bei Gleichstand id absteigend. */
function archiveReference(\PDO $pdo, string $where = '1=1', array $params = [], string $from = 'cms_posts p'): array
{
    $statement = $pdo->prepare("SELECT p.slug FROM {$from} WHERE p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= NOW())
        AND p.has_locale_de = 1 AND {$where} ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC");
    $statement->execute($params);

    return array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
}

/** Beitrags-Slugs einer Seite in der Reihenfolge des ersten Auftretens, nur die aus `$expected`. */
function archiveShown(string $body, array $expected): array
{
    preg_match_all('#/blog/(beitrag-[a-z0-9-]+)#', $body, $m);

    return array_values(array_intersect(array_values(array_unique($m[1])), $expected));
}

/** Erste protokollierte Anweisung, auf die `$match` zutrifft (oder ''). */
function archiveLogged(array $page, callable $match): string
{
    foreach ($page['log'] as $sql) {
        if ($match((string) $sql)) {
            return (string) $sql;
        }
    }

    return '';
}

/** Laufzeit einer Anweisung in Millisekunden (Median aus drei Läufen, nach einem Aufwärmlauf). */
function archiveMillis(\PDO $pdo, string $sql, array $params = []): float
{
    $run = static function () use ($pdo, $sql, $params): float {
        $statement = $pdo->prepare($sql);
        foreach (array_values($params) as $index => $value) {
            $statement->bindValue($index + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $started = microtime(true);
        $statement->execute();
        $statement->fetchAll();

        return (microtime(true) - $started) * 1000;
    };
    $run();
    $times = [$run(), $run(), $run()];
    sort($times);

    return $times[1];
}

$archivePdo = sitePdo($dbName);
$archivePerPage = (string) ($archivePdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'posts_per_page'")->fetchColumn() ?: '');
$archivePerPage = ctype_digit($archivePerPage) && (int) $archivePerPage > 0 ? min(100, (int) $archivePerPage) : 0;
$blogPerPage = $archivePerPage > 0 ? $archivePerPage : 9;
$listPerPage = $archivePerPage > 0 ? $archivePerPage : 10;

T::run('Blog: ?page=N und ?p=N, Seite hinter der letzten 404, Canonical ?page=N, Seitenlinks mit Sprachpräfix (CORE-01, CORE-07)', static function () use ($archivePdo, $base, $stats, $siteDir, $blogPerPage): void {
    archiveCachesClear($siteDir);
    $expected = archiveReference($archivePdo);
    $last = (int) ceil(count($expected) / $blogPerPage);
    T::check($last >= 50, 'Testdaten: mindestens 50 Blogseiten (' . $last . ')');
    $first = array_slice($expected, 0, $blogPerPage);
    foreach (['/blog?page=2' => 2, '/blog?p=2' => 2, '/blog?page=50' => 50, '/blog?page=' . $last => $last] as $path => $pageNo) {
        $slice = array_slice($expected, ($pageNo - 1) * $blogPerPage, $blogPerPage);
        $page = request($base, $path, null, '', null);
        T::same(200, $page['status'], $path . ': Status 200');
        $shown = archiveShown($page['body'], $slice);
        T::check($shown === $slice, $path . ': Beiträge ' . (($pageNo - 1) * $blogPerPage + 1) . '–' . (($pageNo - 1) * $blogPerPage + count($slice)) . ' (nicht Seite 1)', 'erwartet ' . implode(',', $slice) . "\nangezeigt " . implode(',', $shown) . "\nSeite 1 " . implode(',', $first));
    }
    T::check(in_array(end($expected), archiveShown(request($base, '/blog?page=' . $last, null, '', null)['body'], $expected), true), 'letzte Seite enthält den ältesten Beitrag');
    foreach (['/blog?page=' . ($last + 1), '/blog?p=' . ($last + 1), '/blog?p=' . ($last * 2), '/blog?p=99999', '/blog?page=99999999999999999999'] as $path) {
        T::same(404, request($base, $path, null, '', null)['status'], $path . ': 404 statt letzter Seite (vorher 200 mit Canonical auf die zu große Zahl)');
    }

    $page = request($base, '/blog?p=2', null, '', null);
    T::check(preg_match('#<link rel="canonical" href="[^"]*/blog\?page=2"#', $page['body']) === 1, '/blog?p=2: Canonical /blog?page=2 (Parameter der Seitenlinks)');
    $page = request($base, '/blog?page=2', null, '', null);
    T::check(preg_match('#<link rel="canonical" href="[^"]*/blog\?page=2"#', $page['body']) === 1, '/blog?page=2: Canonical auf sich selbst');
    T::check(str_contains($page['body'], '/blog?page=3"') && str_contains($page['body'], '/blog?page=1"'), '/blog?page=2: Seitenlinks ?page=1 und ?page=3');

    // Englische Liste: Seitenlinks unter /en (vorher /blog?page=2 ohne Präfix, also die deutsche Liste).
    $newest = array_map('intval', $archivePdo->query("SELECT id FROM cms_posts WHERE status = 'published' AND published_at <= NOW() ORDER BY published_at DESC, id DESC LIMIT 25")->fetchAll(\PDO::FETCH_COLUMN));
    $archivePdo->exec("UPDATE cms_posts SET title_en = CONCAT('Post ', id), content_en = content WHERE id IN (" . implode(',', $newest) . ')');
    archiveCachesClear($siteDir);
    try {
        $en = request($base, '/en/blog', null, '', null);
        T::same(200, $en['status'], '/en/blog: Status 200');
        T::check(preg_match('#href="[^"]*/en/blog\?page=2"#', $en['body']) === 1, '/en/blog: Seitenlinks /en/blog?page=N', (string) (preg_match('#<nav class="pagination".*?</nav>#s', $en['body'], $nav) === 1 ? $nav[0] : 'keine Seitennavigation'));
        T::check(preg_match('#href="[^"]*(?<!/en)/blog\?page=2"#', $en['body']) !== 1, '/en/blog: kein Seitenlink auf die deutsche Liste');
        T::same(200, request($base, '/en/blog?page=3', null, '', null)['status'], '/en/blog?page=3: Status 200 (25 englische Beiträge)');
        T::same(404, request($base, '/en/blog?page=' . ((int) ceil(25 / $blogPerPage) + 1), null, '', null)['status'], '/en/blog hinter der letzten Seite: 404');
    } finally {
        $archivePdo->exec('UPDATE cms_posts SET title_en = NULL, content_en = NULL WHERE id IN (' . implode(',', $newest) . ')');
        archiveCachesClear($siteDir);
    }
});

T::run('Blog: Deferred Join, Reihenfolge aus dem Index, letzte Seite schnell (PERF-20, CORE-07)', static function () use ($archivePdo, $base, $stats, $siteDir, $scale, $blogPerPage): void {
    archiveCachesClear($siteDir);
    $last = (int) ceil(count(archiveReference($archivePdo)) / $blogPerPage);
    request($base, '/blog?page=' . $last, null, $stats, null);
    $page = request($base, '/blog?page=' . $last, null, $stats, 'blast' . bin2hex(random_bytes(3)));
    T::same(200, $page['status'], 'letzte Seite: Status 200');
    $list = archiveLogged($page, static fn (string $sql): bool => str_contains($sql, 'FROM cms_posts p') && preg_match('/\bOFFSET\s+\d+/', $sql) === 1);
    if (!T::check($list !== '', 'Listenabfrage im Protokoll der Seite')) {
        return;
    }
    T::check(preg_match('/FROM \(\s*SELECT (\/\*\+ INDEX\(p idx_status_locale_de\) \*\/ )?p\.id, p\.published_at AS sort_at\s+FROM cms_posts p/', $list) === 1, 'Liste: erst nur IDs (Deferred Join), ganze Zeilen nur für die Seite', $list);
    T::check(preg_match('/ORDER BY p\.published_at DESC, p\.id DESC\s+LIMIT/', $list) === 1, 'Liste: nach published_at, bei Gleichstand nach id (ohne COALESCE, Index nutzbar)', $list);
    $plan = explainRows($archivePdo, $list, []);
    $detail = (string) json_encode($plan, JSON_UNESCAPED_UNICODE);
    $inner = array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === 'p' && !in_array($r['type'] ?? '', ['eq_ref', 'const'], true)));
    T::check(count($inner) === 1 && str_starts_with((string) ($inner[0]['key'] ?? ''), 'idx_status_locale_'), 'IDs über idx_status_locale_* (Status, Sprache, Datum)', $detail);
    T::check($inner !== [] && preg_match('/(^|;\s*)Using index($|;)/', (string) ($inner[0]['Extra'] ?? '')) === 1, 'IDs ganz aus dem Index, ohne Zeilenzugriff für die übersprungenen Beiträge', $detail);
    T::check(array_filter($plan, static fn (array $r): bool => str_contains((string) ($r['Extra'] ?? ''), 'filesort') && ($r['table'] ?? '') === 'p') === [], 'IDs ohne filesort', $detail);
    $ms = archiveMillis($archivePdo, $list);
    if ($scale >= 5) {
        T::check($ms < 50, sprintf('letzte Seite: SQL %.1f ms (Grenze 50 ms)', $ms));
    } else {
        T::info(sprintf('letzte Seite: SQL %.1f ms (Faktor %s, Grenze 50 ms erst ab Faktor 5)', $ms, (string) $scale));
    }
});

T::run('Sortierung: Beiträge ohne Datum, gleiche Zeitpunkte, Gleichstand nach id (CORE-07)', static function () use ($archivePdo, $base, $stats, $siteDir, $blogPerPage): void {
    // Beitrag ohne published_at (Schreiber ohne Datum, Übernahme von Schema v29 noch nicht gelaufen), zuletzt angelegt.
    $archivePdo->exec("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, created_at, published_at)
        VALUES ('Beitrag ohne Datum', 'beitrag-ohne-datum', '{\"blocks\":[{\"type\":\"paragraph\",\"data\":{\"text\":\"Ohne Datum\"}}]}', 'Ohne Datum', 'published', 1, NOW() - INTERVAL 5 SECOND, NULL)");
    $undatedId = (int) $archivePdo->lastInsertId();
    archiveCachesClear($siteDir);
    try {
        $blog = request($base, '/blog', null, $stats, 'bund' . bin2hex(random_bytes(3)));
        $expected = array_slice(archiveReference($archivePdo), 0, $blogPerPage);
        T::same('beitrag-ohne-datum', $expected[0] ?? '', 'Referenz: Beitrag ohne Datum ist der neueste (created_at)');
        T::check(archiveShown($blog['body'], $expected) === $expected, '/blog: Beitrag ohne Datum an erster Stelle (vorher am Ende der Liste)', implode(',', archiveShown($blog['body'], $expected)));
        $list = archiveLogged($blog, static fn (string $sql): bool => str_contains($sql, 'FROM cms_posts p') && preg_match('/\bOFFSET\s+\d+/', $sql) === 1);
        T::check(str_contains($list, 'ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC'), '/blog: solange es Beiträge ohne Datum gibt, Sortierschlüssel COALESCE(published_at, created_at)', $list);
        $home = request($base, '/', null, '', null);
        T::check(str_contains($home['body'], '/blog/beitrag-ohne-datum'), 'Startseite: Beitrag ohne Datum als neuester gezeigt (vorher gar nicht)');

        // Startseite im Landing-Modus mit „Neueste Artikel“ (partials/home-landing.php) und die Listen „Neueste Beiträge“ und
        // „Ähnliche Beiträge“ des Themes (meridian_get_recent_posts/related_posts): gleiche Reihenfolge wie der Blog. Vorher
        // ORDER BY p.published_at DESC (Beitrag ohne Datum zuletzt bzw. gar nicht, Gleichstand zufällig).
        $landingBefore = $archivePdo->query("SELECT id, data FROM cms_landing_sections WHERE type = 'content' ORDER BY id LIMIT 1")->fetch(\PDO::FETCH_ASSOC) ?: null;
        $archivePdo->exec("DELETE FROM cms_theme_customizations WHERE setting_category = 'homepage' AND setting_key = 'homepage_mode' AND user_id IS NULL");
        foreach (['cms-default', 'default'] as $themeSlug) {
            $archivePdo->prepare("INSERT INTO cms_theme_customizations (theme_slug, setting_category, setting_key, setting_value, user_id) VALUES (?, 'homepage', 'homepage_mode', 'landing', NULL)")->execute([$themeSlug]);
        }
        $landingData = json_encode(['content_type' => 'posts', 'content_text' => '', 'posts_count' => 6]);
        if ($landingBefore !== null) {
            $archivePdo->prepare('UPDATE cms_landing_sections SET data = ? WHERE id = ?')->execute([$landingData, $landingBefore['id']]);
        } else {
            $archivePdo->prepare("INSERT INTO cms_landing_sections (type, data, sort_order) VALUES ('content', ?, 0)")->execute([$landingData]);
        }
        try {
            $landing = request($base, '/', null, '', null);
            $top = array_slice(archiveReference($archivePdo), 0, 6);
            T::check(str_contains($landing['body'], 'lp-posts-section'), 'Landing-Modus: Abschnitt „Neueste Artikel“ gezeigt');
            T::same($top, archiveShown($landing['body'], $top), 'Landing-Modus: neueste Artikel in der Reihenfolge des Blogs (Beitrag ohne Datum zuerst)');
        } finally {
            $archivePdo->exec("DELETE FROM cms_theme_customizations WHERE setting_category = 'homepage' AND setting_key = 'homepage_mode' AND user_id IS NULL");
            if ($landingBefore !== null) {
                $archivePdo->prepare('UPDATE cms_landing_sections SET data = ? WHERE id = ?')->execute([$landingBefore['data'], $landingBefore['id']]);
            } else {
                $archivePdo->exec("DELETE FROM cms_landing_sections WHERE type = 'content'");
            }
        }
        $top3 = array_slice(archiveReference($archivePdo), 0, 3);
        $missing = request($base, '/gibt-es-nicht-' . bin2hex(random_bytes(3)), null, '', null);
        T::same(404, $missing['status'], 'Fehlerseite: 404');
        T::same($top3, archiveShown($missing['body'], $top3), 'Fehlerseite: neueste Beiträge (meridian_get_recent_posts) in der Reihenfolge des Blogs');
        $categoryId = (int) $archivePdo->query("SELECT category_id FROM cms_posts WHERE status = 'published' AND published_at <= NOW() AND category_id IS NOT NULL ORDER BY published_at DESC LIMIT 1")->fetchColumn();
        $archivePdo->exec("UPDATE cms_posts SET category_id = {$categoryId} WHERE id = {$undatedId}");
        $single = (string) $archivePdo->query("SELECT slug FROM cms_posts WHERE status = 'published' AND published_at <= NOW() AND category_id = {$categoryId} AND id <> {$undatedId} ORDER BY published_at ASC LIMIT 1")->fetchColumn();
        $singleId = (int) $archivePdo->query("SELECT id FROM cms_posts WHERE slug = " . $archivePdo->quote($single))->fetchColumn();
        $related = array_slice(archiveReference($archivePdo, 'p.category_id = ? AND p.id <> ?', [$categoryId, $singleId]), 0, 3);
        $page = request($base, '/blog/' . $single, null, '', null);
        T::same(200, $page['status'], 'Beitragsseite: Status 200');
        T::check(preg_match('#<(section|aside|div)[^>]*class="[^"]*related[^"]*".*#s', $page['body'], $relatedHtml) === 1, 'Beitragsseite: ähnliche Beiträge gezeigt');
        T::same($related, archiveShown($relatedHtml[0] ?? '', $related), 'Beitragsseite: ähnliche Beiträge (meridian_get_related_posts) in der Reihenfolge des Blogs, Beitrag ohne Datum zuerst');

        // Täglicher Cron (FeedHooks, cms_cron_daily): Beiträge ohne Datum erhalten created_at wie mit Schema v29. Vorher blieb die Seite
        // nach dem ersten solchen Beitrag (z. B. Inhaltsaustausch mit leerem Datum) dauerhaft bei COALESCE(…) ohne Index. Kein Leeren
        // der Caches: Der Abgleich schreibt über Database und verwirft damit selbst die Kennzahlen.
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/run.php') . ' --cron-daily ' . escapeshellarg($siteDir), $code);
        T::same(0, $code, 'Cron cms_cron_daily im Prozess der Testinstallation ausgeführt');
        // published_at ist seit v30 Ortszeit; created_at (TIMESTAMP) dafür mit dem Versatz der Installation lesen.
        $archivePdo->exec("SET time_zone = '" . (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('P') . "'");
        T::same(1, (int) $archivePdo->query("SELECT published_at <=> created_at FROM cms_posts WHERE id = {$undatedId}")->fetchColumn(), 'Cron: Beitrag ohne Datum hat published_at = created_at');
        $blog = request($base, '/blog', null, $stats, 'bdat' . bin2hex(random_bytes(3)));
        $list = archiveLogged($blog, static fn (string $sql): bool => str_contains($sql, 'FROM cms_posts p') && preg_match('/\bOFFSET\s+\d+/', $sql) === 1);
        T::check(str_contains($list, 'ORDER BY p.published_at DESC, p.id DESC'), '/blog: nach dem Cron wieder nach published_at (Index nutzbar)', $list);
        T::same('beitrag-ohne-datum', archiveShown($blog['body'], [$expected[0] ?? ''])[0] ?? '', '/blog: gleiche Reihenfolge');
    } finally {
        $archivePdo->exec("DELETE FROM cms_posts WHERE id = {$undatedId}");
        archiveCachesClear($siteDir);
    }

    // 25 Beiträge mit demselben Zeitpunkt (z. B. nach einem Import): jede Seite zeigt andere Beiträge, keiner doppelt oder fehlend.
    $rows = $archivePdo->query("SELECT id, published_at FROM cms_posts WHERE status = 'published' AND published_at <= NOW() ORDER BY published_at DESC, id DESC LIMIT 25")->fetchAll(\PDO::FETCH_KEY_PAIR);
    $same = (string) reset($rows);
    $archivePdo->exec("UPDATE cms_posts SET published_at = '{$same}' WHERE id IN (" . implode(',', array_keys($rows)) . ')');
    archiveCachesClear($siteDir);
    try {
        $expected = archiveReference($archivePdo);
        $seen = [];
        $pages = (int) ceil(25 / $blogPerPage);
        for ($pageNo = 1; $pageNo <= $pages; $pageNo++) {
            $slice = array_slice($expected, ($pageNo - 1) * $blogPerPage, $blogPerPage);
            $shown = archiveShown(request($base, '/blog?page=' . $pageNo, null, '', null)['body'], $slice);
            T::check($shown === $slice, '/blog?page=' . $pageNo . ' bei gleichem Zeitpunkt: Beiträge in der Reihenfolge id absteigend', 'erwartet ' . implode(',', $slice) . "\nangezeigt " . implode(',', $shown));
            $seen = array_merge($seen, $shown);
        }
        $tied = array_map(static fn (int $id): string => 'beitrag-' . $id, array_keys($rows));
        T::same([], array_values(array_diff($tied, $seen)), 'alle 25 Beiträge mit gleichem Zeitpunkt erscheinen');
        T::same(count($seen), count(array_unique($seen)), 'kein Beitrag doppelt');
    } finally {
        $update = $archivePdo->prepare('UPDATE cms_posts SET published_at = ? WHERE id = ?');
        foreach ($rows as $id => $publishedAt) {
            $update->execute([$publishedAt, $id]);
        }
        archiveCachesClear($siteDir);
    }

    // Alle öffentlichen Listen mit Gleichstand-Regel (Protokoll der Seiten).
    foreach (['/' => 'cms_posts p', '/blog' => 'cms_posts p', '/author/user-1' => 'cms_posts p', '/tag/schlagwort-5' => 'cms_post_tag_rel ptr', '/feed' => 'cms_posts p'] as $path => $from) {
        $page = request($base, $path, null, $stats, 'tie' . md5($path) . bin2hex(random_bytes(2)));
        $lists = array_values(array_filter($page['log'], static fn (string $sql): bool => str_contains($sql, 'FROM ' . $from) && preg_match('/ORDER BY (p\.published_at|ptr\.sort_at|COALESCE\(p\.published_at, p\.created_at\)) DESC/', $sql) === 1));
        T::check($lists !== [] && array_filter($lists, static fn (string $sql): bool => preg_match('/ORDER BY \S+ DESC, (p\.id|ptr\.post_id|pick\.id) DESC/', $sql) !== 1 && !str_contains($sql, ', p.id DESC')) === [], $path . ': Listen nach Datum mit Gleichstand-Regel id absteigend', implode("\n---\n", $lists));
    }
});

T::run('Schlagwort-Übersicht: Zählung in SQL, nur angezeigte Einträge, Speicher beim Neuaufbau (PERF-19)', static function () use ($archivePdo, $base, $stats, $siteDir): void {
    // Erwartung unabhängig vom Code: Zuordnungen veröffentlichter Beiträge je Schlagwort, meiste zuerst, bei Gleichstand natürlich.
    $counts = [];
    foreach ($archivePdo->query("SELECT t.name, t.slug, COUNT(DISTINCT r.post_id) FROM cms_post_tag_rel r JOIN cms_posts p ON p.id = r.post_id JOIN cms_post_tags t ON t.id = r.tag_id
        WHERE p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= NOW()) AND p.has_locale_de = 1 GROUP BY t.id, t.name, t.slug")->fetchAll(\PDO::FETCH_NUM) as [$name, $slug, $count]) {
        $counts[] = ['name' => (string) $name, 'slug' => (string) $slug, 'count' => (int) $count];
    }
    usort($counts, static fn (array $a, array $b): int => ($b['count'] <=> $a['count']) ?: strnatcasecmp($a['name'], $b['name']));
    $top = array_column(array_slice($counts, 0, 20), 'slug');

    foreach (['/', '/blog', '/tag/schlagwort-5'] as $path) {
        archiveCachesClear($siteDir);
        $cold = request($base, $path, null, $stats, 'tc' . md5($path) . bin2hex(random_bytes(2)));
        $warm = request($base, $path, null, $stats, 'tw' . md5($path) . bin2hex(random_bytes(2)));
        T::same(200, $cold['status'], $path . ' (Übersichten neu aufgebaut): Status 200');
        $legacy = array_filter($cold['log'], static fn (string $sql): bool => preg_match('/\bp\.tags\b/', $sql) === 1);
        T::same([], array_values($legacy), $path . ': Neuaufbau liest die Freitextspalte posts.tags nicht');
        $perRelation = array_filter($cold['log'], static fn (string $sql): bool => str_contains($sql, 'cms_post_tag_rel') && str_contains($sql, 'cms_post_tags') && !str_contains($sql, 'GROUP BY'));
        T::same([], array_values($perRelation), $path . ': keine Abfrage aller Zuordnungen Beitrag × Schlagwort (Zählung per GROUP BY)');
        $grouped = archiveLogged($cold, static fn (string $sql): bool => str_contains($sql, 'GROUP BY ptr.tag_id') && str_contains($sql, 'LIMIT 20'));
        T::check($grouped !== '', $path . ': Schlagwortwolke lädt nur die angezeigten 20 Einträge (LIMIT 20)');
        $mb = ($cold['memory_peak'] - $warm['memory_peak']) / 1048576;
        T::check($cold['memory_peak'] > 0 && $mb < 2.0, sprintf('%s: Neuaufbau der Übersichten braucht %.2f MB mehr Speicher als der Aufruf aus dem Cache (Grenze 2 MB)', $path, $mb));
        T::check($cold['memory_peak'] < 32 * 1048576, sprintf('%s: Speicherspitze %.1f MB beim Neuaufbau (Grenze 32 MB)', $path, $cold['memory_peak'] / 1048576));
        if (preg_match('#<div class="tag-cloud".*?</div>#s', $cold['body'], $cloud) === 1) {
            preg_match_all('#/tag/(schlagwort-\d+)#', $cloud[0], $m);
            T::same($top, $m[1], $path . ': Schlagwortwolke zeigt die 20 meistverwendeten (Gleichstand natürlich nach Name)');
        } elseif ($path !== '/tag/schlagwort-5') {
            T::check(false, $path . ': Schlagwortwolke vorhanden');
        }
    }
    // Ganze Übersicht /tag: alle Schlagwörter mit Zahl.
    archiveCachesClear($siteDir);
    $overview = request($base, '/tag', null, '', null);
    T::same(200, $overview['status'], '/tag: Status 200');
    T::check(str_contains($overview['body'], '/tag/' . ($counts[0]['slug'] ?? 'x')), '/tag: meistverwendetes Schlagwort in der Übersicht');
});

T::run('Schlagwortwolke mit langem Schwanz: Gleichstand an der Grenze begrenzt geladen (PERF-19)', static function () use ($archivePdo, $base, $stats, $siteDir): void {
    // Ein Beitrag mit englischem Inhalt und 5.000 nur dort verwendeten Schlagwörtern: In der englischen Wolke haben alle die Zahl 1,
    // die Grenze der ersten 20 liegt mitten in über 5.000 Schlagwörtern derselben Zahl (wie nach einem WordPress-Import). Vorher lud
    // der Neuaufbau alle mit dieser Zahl als PHP-Objekte und sortierte sie natürlich.
    $postId = (int) $archivePdo->query("SELECT id FROM cms_posts WHERE status = 'published' AND published_at <= NOW() ORDER BY published_at DESC, id DESC LIMIT 1")->fetchColumn();
    $archivePdo->exec("UPDATE cms_posts SET title_en = 'Long tail', content_en = content WHERE id = {$postId}");
    $firstTag = (int) $archivePdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM cms_post_tags')->fetchColumn();
    foreach (array_chunk(range(1, 5000), 1000) as $chunk) {
        $archivePdo->exec('INSERT INTO cms_post_tags (name, slug) VALUES ' . implode(', ', array_map(static fn (int $n): string => "('Massen {$n}', 'massen-{$n}')", $chunk)));
    }
    $archivePdo->exec("INSERT INTO cms_post_tag_rel (post_id, tag_id, sort_at) SELECT {$postId}, t.id, NOW() FROM cms_post_tags t WHERE t.id >= {$firstTag}");
    archiveCachesClear($siteDir);
    try {
        $cold = request($base, '/en/blog', null, $stats, 'lt' . bin2hex(random_bytes(3)));
        $warm = request($base, '/en/blog', null, $stats, 'lw' . bin2hex(random_bytes(3)));
        T::same(200, $cold['status'], '/en/blog (Wolke neu aufgebaut): Status 200');
        $tie = archiveLogged($cold, static fn (string $sql): bool => str_contains($sql, 'HAVING COUNT(DISTINCT ptr.post_id) = ?'));
        T::check($tie !== '', 'Grenze der Wolke über Schlagwörter derselben Zahl (Gleichstand-Abfrage im Protokoll)');
        T::check(preg_match('/ORDER BY t\.name ASC, t\.id ASC LIMIT \d+\s*$/', $tie) === 1, 'Gleichstand-Abfrage begrenzt (nach Name, LIMIT) statt aller Schlagwörter derselben Zahl', $tie);
        $mb = ($cold['memory_peak'] - $warm['memory_peak']) / 1048576;
        T::check($cold['memory_peak'] > 0 && $mb < 2.0, sprintf('Neuaufbau mit über 5.000 Schlagwörtern an der Grenze: %.2f MB mehr Speicher als aus dem Cache (Grenze 2 MB)', $mb));
        // Erwartung: Schlagwörter mit Zahl 1 (nur dieser Beitrag ist englisch), die ersten 200 nach Name in der Sortierfolge der
        // Datenbank, davon die ersten 20 in natürlicher Sortierung nach Name.
        $names = $archivePdo->query("SELECT t.name, t.slug FROM cms_post_tag_rel r JOIN cms_post_tags t ON t.id = r.tag_id WHERE r.post_id = {$postId} ORDER BY t.name ASC, t.id ASC LIMIT 200")->fetchAll(\PDO::FETCH_KEY_PAIR);
        uksort($names, 'strnatcasecmp');
        $expected = array_slice(array_values($names), 0, 20);
        preg_match('#<div class="tag-cloud".*?</div>#s', $cold['body'], $cloud);
        preg_match_all('#/tag/([a-z0-9-]+)#', $cloud[0] ?? '', $m);
        T::same($expected, $m[1], '/en/blog: Wolke zeigt 20 Schlagwörter, natürlich sortiert');
    } finally {
        $archivePdo->exec("DELETE FROM cms_post_tag_rel WHERE tag_id >= {$firstTag}");
        $archivePdo->exec("DELETE FROM cms_post_tags WHERE id >= {$firstTag}");
        $archivePdo->exec("UPDATE cms_posts SET title_en = NULL, content_en = NULL WHERE id = {$postId}");
        archiveCachesClear($siteDir);
    }
});

T::run('Unbekannter Schlagwort-Slug: 404 ohne Lesen aller Beiträge (PERF-02)', static function () use ($archivePdo, $base, $stats, $siteDir, $scale): void {
    archiveCachesClear($siteDir);
    $path = '/tag/gibt-es-nicht-' . bin2hex(random_bytes(3));
    request($base, '/tag/gibt-es-nicht-warm', null, $stats, null);
    $started = microtime(true);
    $page = request($base, $path, null, $stats, 'tu' . bin2hex(random_bytes(3)));
    $seconds = microtime(true) - $started;
    T::same(404, $page['status'], $path . ': 404');
    T::check(budgetQuestions($page) <= 25, $path . ': ' . budgetQuestions($page) . ' Abfragen (höchstens 25)', patternReport($page['log']));
    $scans = array_filter($page['log'], static fn (string $sql): bool => preg_match('/FROM\s+cms_posts\b/i', $sql) === 1 && preg_match('/\bLIMIT\b/i', $sql) !== 1);
    T::same([], array_values($scans), $path . ': keine Abfrage auf cms_posts ohne LIMIT (vorher alle veröffentlichten Beiträge mit Schlagwörtern)');
    if ($scale >= 5) {
        T::check($seconds < 0.1, sprintf('%s: %.3f s (Grenze 0,1 s)', $path, $seconds));
    } else {
        T::info(sprintf('%s: %.3f s (Faktor %s)', $path, $seconds, (string) $scale));
    }

    // Übernahme der Freitext-Schlagwörter noch offen (Marke fehlt): Suche im Freitext bleibt, Fehltreffer werden je Slug gemerkt.
    $marker = $archivePdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'schema_v29_legacy_tags'")->fetchColumn();
    T::check($marker !== false, 'Testinstallation: Übernahme der Freitext-Schlagwörter erledigt (Marke schema_v29_legacy_tags)');
    $archivePdo->exec("DELETE FROM cms_settings WHERE option_name = 'schema_v29_legacy_tags'");
    // Altbestand: ein Beitrag mit Schlagwort nur im Freitext.
    $legacyId = (int) $archivePdo->query("SELECT id FROM cms_posts WHERE status = 'published' AND published_at <= NOW() ORDER BY id LIMIT 1")->fetchColumn();
    $legacyTags = (string) $archivePdo->query("SELECT tags FROM cms_posts WHERE id = {$legacyId}")->fetchColumn();
    $archivePdo->exec("UPDATE cms_posts SET tags = CONCAT(tags, ', Nur Im Freitext') WHERE id = {$legacyId}");
    archiveCachesClear($siteDir);
    try {
        $miss = '/tag/fehlt-' . bin2hex(random_bytes(3));
        $first = request($base, $miss, null, $stats, 'tm1' . bin2hex(random_bytes(3)));
        $second = request($base, $miss, null, $stats, 'tm2' . bin2hex(random_bytes(3)));
        T::same([404, 404], [$first['status'], $second['status']], 'ohne Übernahme: unbekannter Slug 404');
        $legacyScan = static fn (array $page): int => count(array_filter($page['log'], static fn (string $sql): bool => preg_match('/SELECT p\.id, p\.tags FROM cms_posts p/', $sql) === 1));
        T::same(1, $legacyScan($first), 'ohne Übernahme: erster Aufruf sucht im Freitext');
        T::same(0, $legacyScan($second), 'ohne Übernahme: zweiter Aufruf desselben Slugs aus dem Merker (kein erneutes Lesen)');
        $found = request($base, '/tag/nur-im-freitext', null, '', null);
        T::same(200, $found['status'], 'ohne Übernahme: Schlagwort nur im Freitext weiter erreichbar');
        T::check(str_contains($found['body'], '/blog/beitrag-' . $legacyId), 'ohne Übernahme: Beitrag mit Schlagwort nur im Freitext gelistet');
    } finally {
        $archivePdo->prepare('UPDATE cms_posts SET tags = ? WHERE id = ?')->execute([$legacyTags, $legacyId]);
        $archivePdo->prepare("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('schema_v29_legacy_tags', ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)")->execute([$marker !== false ? (string) $marker : gmdate('Y-m-d H:i:s')]);
        archiveCachesClear($siteDir);
    }
    T::same(404, request($base, '/tag/nur-im-freitext', null, '', null)['status'], 'nach der Übernahme: Slug ohne Schlagwort-Eintrag ist 404 (keine Suche im Freitext mehr)');

    // Slugs über 200 Zeichen (aus einem Namen mit höchstens 100 Zeichen nicht möglich): 404 ohne Suche im Freitext und ohne Eintrag im
    // Fehltreffer-Merker (vorher je Slug bis zur Länge der Adresse, 500 Einträge à 8 KB: 4 MB, bei jedem unbekannten Slug gelesen).
    $archivePdo->exec("DELETE FROM cms_settings WHERE option_name = 'schema_v29_legacy_tags'");
    archiveCachesClear($siteDir);
    try {
        $long = '/tag/' . str_repeat('lang', 60) . bin2hex(random_bytes(3));
        $page = request($base, $long, null, $stats, 'tl' . bin2hex(random_bytes(3)));
        T::same(404, $page['status'], 'ohne Übernahme: Slug mit über 200 Zeichen 404');
        T::same([], array_values(array_filter($page['log'], static fn (string $sql): bool => str_contains($sql, 'cms_post_tags') || preg_match('/SELECT p\.id, p\.tags FROM cms_posts p/', $sql) === 1)), 'ohne Übernahme: über 200 Zeichen ohne Datenbankzugriff (keine Suche im Freitext)');
        T::check(!is_file($siteDir . '/cache/' . archiveCacheFile('theme_archive_legacy_tag_misses')), 'ohne Übernahme: über 200 Zeichen nicht im Fehltreffer-Merker');
    } finally {
        $archivePdo->prepare("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('schema_v29_legacy_tags', ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)")->execute([$marker !== false ? (string) $marker : gmdate('Y-m-d H:i:s')]);
        archiveCachesClear($siteDir);
    }
});

T::run('Listenkennzahlen: ein Cache-Eintrag je Liste, Startseite liest nicht mehr mit jedem besuchten Schlagwort (AP-436-04)', static function () use ($archivePdo, $base, $stats, $siteDir): void {
    archiveCachesClear($siteDir);
    $slugs = array_map('strval', $archivePdo->query("SELECT t.slug FROM cms_post_tags t WHERE EXISTS (SELECT 1 FROM cms_post_tag_rel r JOIN cms_posts p ON p.id = r.post_id
        WHERE r.tag_id = t.id AND p.status = 'published' AND p.published_at <= NOW() AND p.has_locale_de = 1) ORDER BY t.id LIMIT 40")->fetchAll(\PDO::FETCH_COLUMN));
    T::check(count($slugs) >= 20, 'Testdaten: mindestens 20 Schlagwörter mit Beiträgen (' . count($slugs) . ')');
    // Alle Einträge weg (auch Listenkennzahlen früherer Prüfungen unter alter Generation), damit jede Schlagwortseite neu schreibt.
    foreach (array_keys(archiveCacheSizes($siteDir)) as $file) {
        @unlink($siteDir . '/cache/' . $file);
    }
    foreach (['/', '/blog', '/author/user-1', '/', '/blog', '/author/user-1'] as $path) {
        request($base, $path, null, '', null);
    }
    $before = archiveCacheSizes($siteDir);
    $generationFile = archiveCacheFile('theme_archive_list_counts');
    T::check(isset($before[$generationFile]), 'Generation der Listenkennzahlen angelegt (theme_archive_list_counts)');
    $statuses = [];
    foreach ($slugs as $slug) {
        $statuses[] = request($base, '/tag/' . $slug, null, '', null)['status'];
    }
    T::same([200], array_values(array_unique($statuses)), count($slugs) . ' Schlagwortseiten: Status 200');
    $after = archiveCacheSizes($siteDir);
    $grown = [];
    foreach ($before as $file => $size) {
        if (($after[$file] ?? 0) > $size) {
            $grown[] = $file . ': ' . $size . ' -> ' . $after[$file] . ' Byte';
        }
    }
    T::same([], $grown, 'nach ' . count($slugs) . ' Schlagwortseiten ist kein Eintrag gewachsen, den Startseite, Blog und Autorenarchiv lesen (vorher theme_archive_list_counts mit allen Listen)');
    T::check(($after[$generationFile] ?? PHP_INT_MAX) < 512, sprintf('Generation bleibt klein (%d Byte)', $after[$generationFile] ?? -1));
    $added = array_diff_key($after, $before);
    T::check(count($added) >= count($slugs) && max($added ?: [0]) < 1024, sprintf('je Schlagwort ein eigener Eintrag (%d neue, größter %d Byte)', count($added), max($added ?: [0])));
    $page = request($base, '/', null, $stats, 'lsr' . bin2hex(random_bytes(3)));
    T::same(200, $page['status'], '/ nach den Schlagwortseiten: Status 200');

    // Verwerfen über die Generation allein (invalidateOverviewCache() löscht nur sie): Beitrag ohne Datum direkt in der Datenbank,
    // der Blog sieht ihn erst, wenn die Generation weg ist.
    $archivePdo->exec("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, created_at, published_at)
        VALUES ('Beitrag ohne Datum 2', 'beitrag-ohne-datum-2', '{}', 'Ohne Datum', 'published', 1, NOW() - INTERVAL 5 SECOND, NULL)");
    $undatedId = (int) $archivePdo->lastInsertId();
    try {
        $orderOf = static function () use ($base, $stats): string {
            $blog = request($base, '/blog', null, $stats, 'lsg' . bin2hex(random_bytes(3)));

            return archiveLogged($blog, static fn (string $sql): bool => str_contains($sql, 'FROM cms_posts p') && preg_match('/\bOFFSET\s+\d+/', $sql) === 1);
        };
        T::check(str_contains($orderOf(), 'ORDER BY p.published_at DESC'), 'vor dem Verwerfen: Kennzahl „ohne Datum“ aus dem Cache (0)');
        @unlink($siteDir . '/cache/' . $generationFile);
        T::check(str_contains($orderOf(), 'ORDER BY COALESCE(p.published_at, p.created_at) DESC'), 'nach dem Löschen nur der Generation: alle Listenkennzahlen neu gezählt');
    } finally {
        $archivePdo->exec("DELETE FROM cms_posts WHERE id = {$undatedId}");
        archiveCachesClear($siteDir);
    }
});

T::run('Autorenarchiv: Existenz per LIMIT 1, Liste aus dem Index, Reihenfolge (PERF-21)', static function () use ($archivePdo, $base, $stats, $siteDir, $scale, $listPerPage): void {
    // Ein-Autor-Blog wie im Befund: alle Beiträge vom Administrator (danach wieder wie in der Fixture verteilt).
    $archivePdo->exec('UPDATE cms_posts SET author_id = 1');
    archiveCachesClear($siteDir);
    try {
        $archivePdo->query('ANALYZE TABLE cms_posts')->fetchAll();
        $expected = archiveReference($archivePdo, 'p.author_id = 1');
        foreach ([1, 2, (int) ceil(count($expected) / $listPerPage)] as $pageNo) {
            $path = '/author/user-1' . ($pageNo > 1 ? '?page=' . $pageNo : '');
            request($base, $path, null, $stats, null);
            $page = request($base, $path, null, $stats, 'au' . $pageNo . bin2hex(random_bytes(2)));
            T::same(200, $page['status'], $path . ': Status 200');
            $slice = array_slice($expected, ($pageNo - 1) * $listPerPage, $listPerPage);
            T::same($slice, archiveShown($page['body'], $slice), $path . ': Beiträge in der Reihenfolge Datum, dann id absteigend');
            $counts = array_filter($page['log'], static fn (string $sql): bool => preg_match('/^\s*SELECT COUNT\(\*\)\s+FROM cms_posts\b/i', $sql) === 1);
            T::same([], array_values($counts), $path . ': keine Zählung über alle Beiträge des Autors im Dauerbetrieb (Existenz per LIMIT 1, Gesamtzahl aus dem Cache)', implode("\n", $counts));
            $list = archiveLogged($page, static fn (string $sql): bool => str_contains($sql, 'p.author_id = ?') && str_contains($sql, 'OFFSET'));
            if (!T::check($list !== '', $path . ': Listenabfrage im Protokoll')) {
                continue;
            }
            $plan = explainRows($archivePdo, $list, [1]);
            $detail = (string) json_encode($plan, JSON_UNESCAPED_UNICODE);
            $inner = array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === 'p' && !in_array($r['type'] ?? '', ['eq_ref', 'const'], true)));
            // Index je Sprache (author_id, status, has_locale_de, published_at; Schema v29): IDs ganz aus dem Index, auch auf der letzten
            // Seite. Über (author_id, status, published_at) las die Datenbank für jede übersprungene Zeile den Datensatz, um has_locale_de
            // zu prüfen (MariaDB, Faktor 12, ein Autor mit 54.000 Beiträgen, letzte Seite: 814 ms).
            T::check(count($inner) === 1 && ($inner[0]['key'] ?? '') === 'idx_posts_author_locale_de', $path . ': IDs über idx_posts_author_locale_de (Autor, Status, Sprache, Datum)', $detail);
            T::check($inner !== [] && preg_match('/(^|;\s*)Using index($|;)/', (string) ($inner[0]['Extra'] ?? '')) === 1, $path . ': IDs ganz aus dem Index, ohne Zeilenzugriff für die übersprungenen Beiträge', $detail);
            T::check(array_filter($plan, static fn (array $r): bool => str_contains((string) ($r['Extra'] ?? ''), 'filesort') && ($r['table'] ?? '') === 'p') === [], $path . ': ohne filesort über alle Beiträge des Autors', $detail);
            $ms = archiveMillis($archivePdo, $list, [1]);
            if ($scale >= 5) {
                T::check($ms < 50, sprintf('%s: Liste %.1f ms (Grenze 50 ms, %d Beiträge des Autors)', $path, $ms, count($expected)));
            } else {
                T::info(sprintf('%s: Liste %.1f ms (%d Beiträge des Autors, Grenze 50 ms erst ab Faktor 5)', $path, $ms, count($expected)));
            }
        }
        // Existenzprüfung: Konto ohne veröffentlichte Beiträge ist kein öffentlicher Autor.
        T::same(404, request($base, '/author/user-2', null, '', null)['status'], '/author/user-2 ohne Beiträge: 404');
    } finally {
        $archivePdo->exec('UPDATE cms_posts SET author_id = 1 + (id % 40)');
        archiveCachesClear($siteDir);
    }
    $archivePdo->query('ANALYZE TABLE cms_posts')->fetchAll();
    $page = request($base, '/author/user-1', null, $stats, 'aex' . bin2hex(random_bytes(3)));
    $expected = archiveReference($archivePdo, 'p.author_id = 1');
    $slice = array_slice($expected, 0, $listPerPage);
    T::same($slice, archiveShown($page['body'], $slice), '/author/user-1 (40 Autoren): Beiträge in der Reihenfolge Datum, dann id absteigend');
    $list = archiveLogged($page, static fn (string $sql): bool => str_contains($sql, 'p.author_id = ?') && str_contains($sql, 'OFFSET'));
    $plan = $list !== '' ? explainRows($archivePdo, $list, [1]) : [];
    $inner = array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === 'p' && !in_array($r['type'] ?? '', ['eq_ref', 'const'], true)));
    T::check(count($inner) === 1 && ($inner[0]['key'] ?? '') === 'idx_posts_author_locale_de', '/author/user-1 (40 Autoren): IDs über idx_posts_author_locale_de', (string) json_encode($plan, JSON_UNESCAPED_UNICODE));
    T::check($plan !== [] && array_filter($plan, static fn (array $r): bool => str_contains((string) ($r['Extra'] ?? ''), 'filesort') && ($r['table'] ?? '') === 'p') === [], '/author/user-1 (40 Autoren): ohne filesort', (string) json_encode($plan, JSON_UNESCAPED_UNICODE));
    // Zählung beim Neuaufbau der Kennzahlen (nach jeder Änderung an Beiträgen): ebenfalls ganz aus dem Index je Sprache.
    archiveCachesClear($siteDir);
    $cold = request($base, '/author/user-1', null, $stats, 'acn' . bin2hex(random_bytes(3)));
    $count = archiveLogged($cold, static fn (string $sql): bool => preg_match('/^\s*SELECT (\/\*\+[^*]*\*\/ )?COUNT\(\*\) FROM cms_posts p WHERE p\.author_id = \?/', $sql) === 1);
    $countPlan = $count !== '' ? explainRows($archivePdo, $count, [1]) : [];
    $countDetail = (string) json_encode($countPlan, JSON_UNESCAPED_UNICODE);
    T::check(($countPlan[0]['key'] ?? '') === 'idx_posts_author_locale_de' && preg_match('/(^|;\s*)Using index($|;)/', (string) ($countPlan[0]['Extra'] ?? '')) === 1, '/author/user-1: Gesamtzahl ganz aus idx_posts_author_locale_de (ohne Zeilenzugriff)', $count . "\n" . $countDetail);
    $exists = archiveLogged($page, static fn (string $sql): bool => preg_match('/SELECT 1\s+FROM cms_posts\s+WHERE author_id = \?/', $sql) === 1);
    if ($exists !== '') {
        T::check(preg_match('/LIMIT 1\s*$/', $exists) === 1, 'Existenzprüfung des Autors mit LIMIT 1', $exists);
    } else {
        T::info('Autorenprofil über das Mitgliederprofil aufgelöst (keine Existenzprüfung im Protokoll)');
    }
});

T::run('Kategoriearchiv: feste Reihenfolge auch ohne Suchbegriff (PERF-05)', static function () use ($base, $stats, $siteDir): void {
    foreach (['/kategorie/kategorie-3', '/kategorie/kategorie-3?page=20'] as $path) {
        archiveCachesClear($siteDir);
        $page = request($base, $path, null, $stats, 'kc' . md5($path) . bin2hex(random_bytes(2)));
        $count = archiveLogged($page, static fn (string $sql): bool => str_contains($sql, 'post_category_rel') && preg_match('/^\s*SELECT\s+(\/\*\+[^*]*\*\/\s*)?(STRAIGHT_JOIN\s+)?COUNT\(\*\)/', $sql) === 1);
        $list = archiveLogged($page, static fn (string $sql): bool => str_contains($sql, 'post_category_rel') && preg_match('/^\s*SELECT\s+p\.\*/', $sql) === 1);
        // Seit 4.3.10 je nach Umfang: über idx_status_locale_* in Sortierreihenfolge (Zählung, Listen ab 200 Beiträgen) oder über die
        // Beiträge der Kategorie. Immer mit STRAIGHT_JOIN; MySQL 8.0 wählte sonst idx_expires.
        $indexFirst = '/SELECT \/\*\+ INDEX\(p idx_status_locale_de\) \*\/ STRAIGHT_JOIN ';
        T::check(preg_match($indexFirst . 'COUNT\(\*\) FROM cms_posts p JOIN/', $count) === 1, $path . ': Zählung über idx_status_locale_de mit STRAIGHT_JOIN', $count);
        T::check(preg_match($indexFirst . 'p\.id/', $list) === 1 || substr_count($list, 'SELECT STRAIGHT_JOIN p.id') === 2, $path . ': Liste mit STRAIGHT_JOIN', $list);
    }
});

T::run('Tag-Archiv und Tag-Feed: Reihenfolge über post_tag_rel.sort_at, ohne filesort (PERF-18)', static function () use ($archivePdo, $base, $stats, $siteDir, $listPerPage, $dbName): void {
    archiveCachesClear($siteDir);
    $archivePdo->query('ANALYZE TABLE cms_posts, cms_post_tag_rel')->fetchAll();
    $tagId = (int) $archivePdo->query("SELECT id FROM cms_post_tags WHERE slug = 'schlagwort-5'")->fetchColumn();
    $from = 'cms_posts p JOIN cms_post_tag_rel r ON r.post_id = p.id';
    $expected = archiveReference($archivePdo, 'r.tag_id = ?', [$tagId], $from);
    T::check(count($expected) > $listPerPage, 'Testdaten: Schlagwort mit mehr als einer Seite (' . count($expected) . ' Beiträge)');
    foreach ([1, 2] as $pageNo) {
        $path = '/tag/schlagwort-5' . ($pageNo > 1 ? '?page=' . $pageNo : '');
        $page = request($base, $path, null, $stats, 'ts' . $pageNo . bin2hex(random_bytes(2)));
        $slice = array_slice($expected, ($pageNo - 1) * $listPerPage, $listPerPage);
        T::same($slice, archiveShown($page['body'], $slice), $path . ': Beiträge in der Reihenfolge Datum, dann id absteigend');
        $list = archiveLogged($page, static fn (string $sql): bool => str_contains($sql, 'cms_post_tag_rel ptr') && str_contains($sql, 'OFFSET'));
        T::check(str_contains($list, 'ORDER BY ptr.sort_at DESC, ptr.post_id DESC'), $path . ': Liste über sort_at', $list);
        if ($list === '') {
            continue;
        }
        $plan = explainRows($archivePdo, $list, [$tagId]);
        $detail = (string) json_encode($plan, JSON_UNESCAPED_UNICODE);
        $ptr = array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === 'ptr'));
        T::check(($ptr[0]['key'] ?? '') === 'idx_post_tag_rel_tag_sort', $path . ': Zuordnungen über idx_post_tag_rel_tag_sort', $detail);
        T::check(array_filter($plan, static fn (array $r): bool => preg_match('/filesort|temporary/', (string) ($r['Extra'] ?? '')) === 1 && in_array($r['table'] ?? '', ['ptr', 'p'], true)) === [], $path . ': ohne temporäre Tabelle und filesort', $detail);
    }

    $feed = request($base, '/feed?tag=schlagwort-5', null, $stats, 'tf' . bin2hex(random_bytes(3)));
    T::same(200, $feed['status'], 'Tag-Feed: Status 200');
    preg_match_all('#<link>[^<]*/blog/(beitrag-\d+)</link>#', $feed['body'], $m);
    $shown = array_values(array_unique($m[1]));
    $feedExpected = array_slice($expected, 0, max(1, count($shown)));
    T::check($shown !== [] && $shown === $feedExpected, 'Tag-Feed: ' . count($shown) . ' Beiträge in der Reihenfolge Datum, dann id absteigend', 'erwartet ' . implode(',', $feedExpected) . "\nangezeigt " . implode(',', $shown));
    $feedSql = archiveLogged($feed, static fn (string $sql): bool => str_contains($sql, 'cms_post_tag_rel ptr') && str_contains($sql, 'p.*'));
    T::check(str_contains($feedSql, 'ORDER BY ptr.sort_at DESC, ptr.post_id DESC') && !str_contains($feedSql, 'EXISTS'), 'Tag-Feed: über sort_at statt EXISTS je Beitrag', $feedSql);
    if ($feedSql !== '') {
        $plan = explainRows($archivePdo, $feedSql, [$tagId, 25]);
        $detail = (string) json_encode($plan, JSON_UNESCAPED_UNICODE);
        T::check(array_filter($plan, static fn (array $r): bool => preg_match('/filesort|temporary/', (string) ($r['Extra'] ?? '')) === 1 && in_array($r['table'] ?? '', ['ptr', 'p'], true)) === [], 'Tag-Feed: ohne temporäre Tabelle und filesort', $detail);
    }

    // Zuordnung ohne sort_at (Schreiber ohne Pflege): Archiv und Feed sortieren dann über die Beiträge, Reihenfolge bleibt richtig.
    $postId = (int) $archivePdo->query("SELECT r.post_id FROM cms_post_tag_rel r JOIN cms_posts p ON p.id = r.post_id WHERE r.tag_id = {$tagId} AND p.status = 'published' AND p.published_at <= NOW() ORDER BY p.published_at DESC LIMIT 1 OFFSET 3")->fetchColumn();
    $archivePdo->exec("UPDATE cms_post_tag_rel SET sort_at = NULL WHERE tag_id = {$tagId} AND post_id = {$postId}");
    archiveCachesClear($siteDir);
    $page = request($base, '/tag/schlagwort-5', null, $stats, 'tn' . bin2hex(random_bytes(3)));
    $slice = array_slice($expected, 0, $listPerPage);
    T::same($slice, archiveShown($page['body'], $slice), 'Zuordnung ohne sort_at: Tag-Archiv weiter in richtiger Reihenfolge');
    $feed = request($base, '/feed?tag=schlagwort-5', null, '', null);
    preg_match_all('#<link>[^<]*/blog/(beitrag-\d+)</link>#', $feed['body'], $m);
    T::same(array_slice($feedExpected, 0, count(array_unique($m[1]))), array_values(array_unique($m[1])), 'Zuordnung ohne sort_at: Tag-Feed weiter in richtiger Reihenfolge');

    // Pflege beim Speichern: Hook cms_after_post_save setzt sort_at des Beitrags (wie Beitragseditor, Massenaktionen, Kalender).
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/run.php') . ' --save-hook ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($dbName) . ' ' . $postId, $code);
    T::same(0, $code, 'Hook cms_after_post_save im Prozess der Testinstallation ausgeführt');
    $sortAt = $archivePdo->query("SELECT r.sort_at <=> COALESCE(p.published_at, p.created_at) FROM cms_post_tag_rel r JOIN cms_posts p ON p.id = r.post_id WHERE r.tag_id = {$tagId} AND r.post_id = {$postId}")->fetchColumn();
    T::same(1, (int) $sortAt, 'nach dem Speichern: sort_at = COALESCE(published_at, created_at) des Beitrags');
    archiveCachesClear($siteDir);
    $page = request($base, '/tag/schlagwort-5', null, $stats, 'th' . bin2hex(random_bytes(3)));
    T::check(str_contains(archiveLogged($page, static fn (string $sql): bool => str_contains($sql, 'cms_post_tag_rel ptr') && str_contains($sql, 'OFFSET')), 'ORDER BY ptr.sort_at DESC'), 'nach dem Speichern: Tag-Archiv wieder über sort_at');
});
