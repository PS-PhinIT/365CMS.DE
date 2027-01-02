<?php
/** Die Ansicht hinterlässt nur ihr Protokoll: Datenbank und Dateien vor und nach einer Runde (T454-43, T454-44). */

declare(strict_types=1);

/** @var Ansicht $a */

$autor = ['author_id' => 1, 'status' => 'published'];
$a->einfuegen('posts', ['title' => 'Zählprobe', 'slug' => 'zaehlprobe', 'content' => '<p>Text</p>', 'published_at' => '2026-01-02 10:00:00'] + $autor);
$a->einfuegen('pages', ['title' => 'Spurenseite', 'slug' => 'spurenseite', 'content' => '<p>Text</p>'] + $autor);
$a->einfuegen('redirect_rules', ['source_path' => '/alte-adresse', 'target_url' => '/spurenseite', 'redirect_type' => 301, 'is_active' => 1]);
$a->einfuegen('downloads_items', ['title' => 'Spurendatei', 'slug' => 'spurendatei', 'status' => 'published', 'access_level' => 'public', 'published_at' => '2026-01-02 10:00:00', 'created_by' => 1]);
$a->einfuegen('messages', ['sender_id' => 1, 'recipient_id' => $a->mitglied, 'subject' => 'Vertraulicher Betreff', 'body' => 'Vertraulicher Text']);
$a->einfuegen('notifications', ['user_id' => $a->mitglied, 'type' => 'system', 'title' => 'Vertraulicher Hinweis', 'message' => 'Vertraulich']);
$spurForum = $a->einfuegen('community_forums', ['title' => 'Spurenforum', 'slug' => 'spurenforum', 'path' => '/9/']);
$spurThema = $a->einfuegen('community_topics', ['forum_id' => $spurForum, 'user_id' => 1, 'title' => 'Spurenthema', 'slug' => 'spurenthema', 'last_post_at' => '2026-01-02 10:00:00']);
$spurBeitrag = $a->einfuegen('community_posts', ['topic_id' => $spurThema, 'forum_id' => $spurForum, 'user_id' => 1, 'is_first_post' => 1, 'body' => 'Spurentext', 'body_html' => '']);
$a->pdo->exec("UPDATE cms_community_topics SET first_post_id = {$spurBeitrag}, last_post_id = {$spurBeitrag} WHERE id = {$spurThema}");
mkdir($a->site->dir . '/uploads/spuren');
file_put_contents($a->site->dir . '/uploads/spuren/bild.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
chmod($a->site->dir . '/uploads/spuren/bild.png', 0600);

$runde = [
    '/', '/blog', '/blog/zaehlprobe', '/spurenseite', '/alte-adresse', '/gibt-es-nicht-' . bin2hex(random_bytes(3)), '/feed', '/feed?lang=en', '/sitemap.xml', '/posts.xml', '/search?q=Spurenseite', '/search?q=Spurenseite&type=page', '/downloads', '/downloads/spurendatei',
    '/media-file?path=spuren/bild.png', '/forum', '/forum/spurenforum', '/forum/thema/' . $spurThema . '-spurenthema', '/forum/thema/' . $spurThema . '/ungelesen', '/forum/suche?q=Spurentext', '/forum/mitglieder/1', '/kb', '/newsletter', '/kontakt', '/cookies', '/author/admin', '/llms.txt', '/robots.txt',
    '/member', '/member/dashboard', '/member/contents', '/member/favorites', '/member/subscription', '/en/', '/en/blog', '/en/spurenseite', '/member/messages', '/member/profile', '/logout', '/admin',
];

T::run('T454-43, T454-44: Eine Runde durch die Website ändert nur das Protokoll', static function () use ($a, $runde): void {
    // Kalte Zwischenspeicher, damit auffällt, was eine Seite sonst ablegt; ohne die Merker des Starts wäre jede Anfrage eine Installation.
    foreach (glob($a->site->dir . '/cache/{*.cache,feed,assets,lang,critical-css,sitemap*}', GLOB_BRACE) ?: [] as $weg) {
        exec('rm -rf ' . escapeshellarg($weg));
    }
    $a->option('perf_browser_cache', '1');
    $a->laufend();
    $a->holen('/admin');
    $dateien = $a->dateien();
    $tabellen = $a->tabellen();
    $netz = $a->sitzungsnummer();
    $inhalt = '';
    foreach ($runde as $weg) {
        $antwort = $a->holen($weg);
        T::check($antwort['status'] < 500, $weg . ': ' . $antwort['status']);
        $inhalt .= $antwort['body'];
    }
    $geaendert = Ansicht::unterschiede($dateien, $a->dateien());
    T::same([], $geaendert, 'keine Datei geschrieben, gelöscht oder umgestellt');
    T::same(['view_as_requests'], Ansicht::unterschiede($tabellen, $a->tabellen()), 'nur die Liste der Aufrufe wächst');
    T::same($netz, $a->sitzungsnummer(), 'Sitzung des Admins unverändert');
    T::check(!str_contains($inhalt, 'Vertraulich'), 'kein Betreff, Text oder Hinweis des Mitglieds zu sehen');
    T::check(str_contains($inhalt, 'Spurentext') && str_contains($inhalt, 'Spurenseite'), 'die Seiten selbst waren da');
    $a->beenden();
    $jar = (string) $a->site->login('erika', Ansicht::PASSWORT);
    T::check($jar !== '' && str_contains($a->holen('/member/messages', $jar)['body'], 'Vertraulicher Betreff'), 'das Mitglied sieht seine Nachricht weiter, ungelesen');
    T::same(0, (int) $a->wert('SELECT is_read FROM cms_messages WHERE recipient_id = ?', [$a->mitglied]), 'nicht als gelesen markiert');
});

T::run('T454-44: Leerer Zwischenspeicher: kein Fehler 500, und die Ansicht legt nichts an', static function () use ($a, $runde): void {
    $a->laufend();
    foreach ([...$runde, '/order', '/site-table/export/1/csv'] as $weg) {
        foreach (glob($a->site->dir . '/cache/*') ?: [] as $datei) {
            exec('rm -rf ' . escapeshellarg($datei));
        }
        $status = $a->holen($weg)['status'];
        T::check($status < 500, $weg . ': ' . $status);
        // Merker der Datenbankklasse und der Start der Anwendung entstehen vor der Sperre, wie bei jeder Anfrage des Admins.
        $neu = array_filter(array_map(basename(...), glob($a->site->dir . '/cache/*') ?: []), static fn (string $name): bool => preg_match('/^(?:db_(?:runtime|schema)_(?!subscriptions).+|locks|platform_ok_.+|session_gc_lifetime\.cache|[0-9a-f]{64,}\.cache)$/D', $name) !== 1);
        T::same([], array_values($neu), $weg . ': nichts angelegt');
    }
    $a->beenden();
});

T::run('T454-43: Die ganze Reise vom Start bis zum Ende', static function () use ($a): void {
    // Das Formular einmal öffnen: Die Verwaltung merkt sich beim ersten Mal eigene Prüfergebnisse.
    $a->starten(['view_as_reason' => '']);
    $a->holen('/admin/users');
    $optionen = static fn (): array => $a->pdo->query('SELECT option_name, option_value FROM cms_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $einstellungen = $optionen();
    $tabellen = $a->tabellen();
    $a->laufend();
    foreach (['/', '/member/dashboard', '/blog/zaehlprobe', '/forum/spurenforum'] as $weg) {
        $a->holen($weg);
    }
    $a->beenden();
    // Der Start ist ein POST der Verwaltung; wie jeder andere hebt er den Stand für den Browser-Cache an.
    T::same([], array_values(array_diff(Ansicht::unterschiede($einstellungen, $optionen()), ['site_content_version'])), 'Einstellungen unverändert');
    T::same([], array_values(array_diff(Ansicht::unterschiede($tabellen, $a->tabellen()), ['settings', 'audit_log', 'sessions', 'view_as_requests', 'view_as_sessions'])), 'nur Protokolle und Sitzungsregister');
});

T::run('Öffentliche Seite: weder in einen Speicher noch daraus', static function () use ($a): void {
    $offen = $a->site->request('/spurenseite');
    $etag = $offen['headers']['etag'][0] ?? '';
    $a->laufend();
    foreach (['If-None-Match: ' . ($etag !== '' ? $etag : '"x"'), 'If-Modified-Since: ' . gmdate('D, d M Y H:i:s', time() + 60) . ' GMT', 'Range: bytes=0-10'] as $kopf) {
        $antwort = $a->site->request('/spurenseite', $a->admin, null, [$kopf]);
        T::same(200, $antwort['status'], 'volle Antwort trotz ' . explode(':', $kopf)[0]);
        T::check(strlen($antwort['body']) > 1000, 'mit Inhalt');
    }
    $a->beenden();
    $danach = $a->site->request('/spurenseite');
    T::check($danach['status'] === 200 && !str_contains($danach['body'], 'Erika') && !str_contains($danach['body'], 'Ansicht beenden'), 'Gäste sehen nichts aus der Ansicht');
});

T::run('Besuchsstatistik: In der Ansicht lädt kein Anbieter, auch nicht mit Einwilligung', static function () use ($a): void {
    foreach (['seo_analytics_matomo_enabled' => '1', 'seo_analytics_matomo_url' => 'https://statistik.test/', 'seo_analytics_matomo_site_id' => '1', 'seo_analytics_exclude_admins' => '0'] as $name => $wert) {
        $a->option($name, $wert);
    }
    $laden = static function () use ($a): array {
        $antwort = $a->holen('/blog');

        return [$antwort['status'], str_contains($antwort['body'], 'id="cms-analytics-config"'), str_contains(implode(' ', $antwort['headers']['content-security-policy'] ?? []), 'statistik.test')];
    };
    T::same([200, true, true], $laden(), 'vor der Ansicht ist der Anbieter eingebunden');
    $a->laufend();
    T::same([200, false, false], $laden(), 'in der Ansicht weder Skript noch Freigabe');
    $a->beenden();
    T::same([200, true, true], $laden(), 'danach wieder wie vorher');
    $a->option('seo_analytics_matomo_url', '');
});
