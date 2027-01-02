<?php
/** Positivliste der Wege: jede Route, andere Schreibweisen, Dateien und Token im Protokoll (T454-52 bis T454-54, T454-57, T454-60, S452-29 bis S452-32). */

declare(strict_types=1);

/** @var Ansicht $a */

$a->einfuegen('posts', ['title' => 'Offener Beitrag', 'slug' => 'offener-beitrag', 'content' => 'Text', 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-02 10:00:00']);
$a->einfuegen('downloads_items', ['title' => 'Handbuch', 'slug' => 'handbuch', 'status' => 'published', 'access_level' => 'public', 'published_at' => '2026-01-02 10:00:00', 'created_by' => 1]);
$forum = $a->einfuegen('community_forums', ['title' => 'Technik', 'slug' => 'technik', 'path' => '/1/']);
$thema = $a->einfuegen('community_topics', ['forum_id' => $forum, 'user_id' => 1, 'title' => 'Drucker meldet Fehler', 'slug' => 'drucker', 'last_post_at' => '2026-01-02 10:00:00']);
$beitrag = $a->einfuegen('community_posts', ['topic_id' => $thema, 'forum_id' => $forum, 'user_id' => 1, 'is_first_post' => 1, 'body' => 'Papierstau', 'body_html' => '']);
$a->pdo->exec("UPDATE cms_community_topics SET first_post_id = {$beitrag}, last_post_id = {$beitrag} WHERE id = {$thema}");

T::run('T454-52: Jede Route des Kerns gegen die Positivliste', static function () use ($a): void {
    // Die Testseite schreibt die angemeldeten Routen heraus, wie der Router sie wirklich hat.
    $a->plugin('wegeliste', <<<'PHP_'
        CMS\Hooks::addAction('register_routes', static function (CMS\Router $router): void {
            $router->addRoute('GET', '/neue-seite', static function (): void { echo 'offen'; });
            $router->addRoute('GET', '/neue-seite/:id', static function (): void { echo 'offen'; });
            file_put_contents(ABSPATH . 'private/wege.json', json_encode(array_keys((new ReflectionProperty(CMS\Router::class, 'routes'))->getValue($router)['GET'] ?? [])));
        }, 9999);
        PHP_);
    foreach (['/', '/admin/users', '/member/dashboard', '/en/'] as $weg) {
        $a->holen($weg);
        foreach (json_decode((string) file_get_contents($a->site->dir . '/private/wege.json'), true) as $route) {
            $routen[$route] = true;
        }
    }
    $routen = array_keys($routen);
    T::check(count($routen) > 60, 'Routen gefunden: ' . count($routen));
    // Was offen sein darf, steht hier noch einmal von Hand.
    $offen = '~^/(?:|sitemap|search|contact|kontakt|(?:contact|kontakt)/:slug|autoren|authors|author/:identifier|blog(?:/:slug)?|feed(?:/:catSlug)?|robots\.txt|llms\.txt|(?:\.well-known/)?security\.txt|media-file'
        . '|[a-z_-]+(?:-:part)?\.xml|downloads(?:/category)?(?:/:slug)?|kb(?:/:slug)?|glossar|cookies|cookie-einstellungen|cookie-settings|newsletter|newsletter/issue/:id|(?:category|kategorie|tag|schlagwort)(?:/:slug)?'
        . '|member|dashboard|member/:page|member/plugin/.*|:year/:month/:day/:slug|forum(?:/.*)?)$~';
    $a->laufend();
    $gesperrt = $frei = 0;
    foreach ($routen as $route) {
        $ohne = (string) preg_replace('#^/en(?=/|$)#', '', $route);
        $weg = strtr($route, [':year' => '2026', ':month' => '01', ':day' => '02', ':page' => 'dashboard', ':part' => '1', ':id' => '1', ':ref' => '1']);
        $antwort = $a->holen((string) preg_replace('/:[a-zA-Z_]+/', 'probe', $weg));
        $letzter = $a->letzterAufruf();
        T::check($antwort['status'] !== 500, $route . ': kein Fehler', substr(strip_tags($antwort['body']), 0, 200));
        if ($antwort['status'] === 403) {
            $gesperrt++;
            T::same('blocked', $letzter['result'] ?? null, $route . ': als gesperrt im Protokoll');
        } else {
            $frei++;
            T::check(preg_match($offen, $ohne ?: '/') === 1, $route . ': offen', 'Status ' . $antwort['status']);
        }
    }
    T::check($gesperrt > 30 && $frei > 20, 'gesperrt ' . $gesperrt . ', offen ' . $frei);
    T::same([403, 403], [$a->holen('/neue-seite')['status'], $a->holen('/neue-seite/7')['status']], 'neue Route eines Plugins ist gesperrt');
    T::same(['method' => 'GET', 'path' => '/neue-seite/…', 'result' => 'blocked'], $a->letzterAufruf(), 'ihr Aufruf steht ohne Kennung im Protokoll');
    $a->beenden();
    $a->option('active_plugins', '[]');
});

T::run('Offene Seiten zeigen ihren Inhalt', static function () use ($a, $thema): void {
    $a->laufend();
    foreach ([
        '/' => '', '/blog' => 'Offener Beitrag', '/blog/offener-beitrag' => 'Offener Beitrag', '/search?q=Beitrag' => 'Suche', '/downloads' => 'Downloads', '/downloads/handbuch' => 'Handbuch', '/cookies' => 'Cookies', '/feed' => '<rss',
        '/sitemap.xml' => '<sitemap', '/posts.xml' => '<urlset', '/forum' => 'Technik', '/forum/technik' => 'Drucker meldet Fehler', '/forum/thema/' . $thema . '-drucker' => 'Papierstau', '/member/dashboard' => 'Erika', '/member/contents' => '', '/member/favorites' => '', '/member/subscription' => '', '/en/' => '', '/en/cookies' => '',
    ] as $weg => $inhalt) {
        $antwort = $a->holen($weg);
        T::same(200, $antwort['status'], $weg);
        T::check($inhalt === '' || str_contains($antwort['body'], $inhalt), $weg . ': Inhalt', $inhalt);
        T::check(str_contains(implode(' ', $antwort['headers']['cache-control'] ?? []), 'private, no-store') && !isset($antwort['headers']['etag']) && !isset($antwort['headers']['set-cookie']), $weg . ': nicht zwischenspeicherbar, kein Cookie');
    }
    T::same(404, $a->holen('/gibt-es-nicht')['status'], 'unbekannte Seite: 404');
    $a->option('member_dashboard_enabled', '0');
    $ziel = (string) parse_url($a->holen('/member')['location'], PHP_URL_PATH);
    T::check(in_array($ziel, ['/member/favorites', '/member/dashboard'], true), 'Startseite des Mitgliederbereichs führt nie auf eine gesperrte Seite', $ziel);
    $a->option('member_dashboard_enabled', '1');
    $a->beenden();
});

T::run('T454-53: Sprache, Groß- und Kleinschreibung, Schrägstriche, Kodierung, HEAD und andere Methoden', static function () use ($a): void {
    $a->laufend();
    foreach ([
        '/admin', '/admin/', '/Admin', '/ADMIN/users', '/en/admin', '/EN/Admin/users', '//admin', '/admin//users', '/./admin', '/x/../admin', '/%61dmin/users', '/%2561dmin', '/admin%2Fusers', '/en//admin', '/en/en/admin', '/member/profile', '/Member/Profile', '/member//messages', '/member/%6dessages',
        '/en/member/security', '/member/notifications', '/member/media', '/member/privacy', '/member/invoices', '/api/v1/pages', '/API/v1/pages', '/en/api/v1/pages', '/login', '/en/login', '/cms-login', '/logout', '/order', '/orders.php', '/orders.php?plan=1', '/download/handbuch/1', '/downloads/file/x', '/downloads?pdf=1', '/preview/abc', '/upload', '/en/upload/abc', '/newsletter/confirm/abc', '/forgot-password', '/health',
    ] as $weg) {
        T::same(403, $a->holen($weg)['status'], $weg);
    }
    foreach (['HEAD' => [200, 403], 'PUT' => [403, 403], 'DELETE' => [403, 403], 'PATCH' => [403, 403], 'OPTIONS' => [403, 403]] as $methode => $erwartet) {
        $status = [];
        foreach (['/blog', '/admin/users'] as $weg) {
            $ch = curl_init($a->site->base . $weg);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $methode, CURLOPT_NOBODY => $methode === 'HEAD', CURLOPT_COOKIEFILE => $a->admin]);
            curl_exec($ch);
            $status[] = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        }
        T::same($erwartet, $status, $methode . ' auf /blog und /admin/users');
        T::same(['method' => $methode, 'path' => '/admin/…', 'result' => 'blocked'], $a->letzterAufruf(), $methode . ' protokolliert');
    }
    foreach (['/contact', '/member/profile', '/search', '/forum/thema/1/antworten', '/'] as $weg) {
        T::same(403, $a->site->request($weg, $a->admin, ['name' => 'x', '_method' => 'GET'])['status'], 'POST auf ' . $weg);
    }
    $api = $a->site->request('/api/v1/pages', $a->admin, null, ['Accept: application/json']);
    T::check(json_decode($api['body'], true)['success'] === false, 'Schnittstelle antwortet mit JSON');
    $a->beenden();
});

T::run('update.php läuft ohne Router und ist in der Ansicht trotzdem gesperrt', static function () use ($a): void {
    $token = LiveSite::csrfToken($a->holen('/update.php')['body']);
    T::check($token !== '', 'ohne Ansicht offen');
    $id = $a->laufend();
    $vorher = $a->tabellen();
    foreach ([null, ['csrf_token' => $token]] as $felder) {
        $antwort = $a->site->request('/update.php', $a->admin, $felder);
        T::check($antwort['status'] === 403 && str_contains($antwort['body'], 'In der Ansicht nicht möglich'), $felder === null ? 'GET gesperrt' : 'POST mit gültigem Token gesperrt', (string) $antwort['status']);
        T::same(['method' => $felder === null ? 'GET' : 'POST', 'path' => '/update.php', 'result' => 'blocked'], $a->letzterAufruf(), 'steht im Protokoll');
    }
    T::same(['view_as_requests'], Ansicht::unterschiede($vorher, $a->tabellen()), 'nichts ausgeführt');
    T::same(null, $a->ansicht($id)['ended_at'], 'Ansicht läuft weiter');
    $a->beenden();
    T::same(200, $a->holen('/update.php')['status'], 'danach wieder offen');
});

T::run('T454-54: Dateien', static function () use ($a): void {
    $ordner = $a->site->dir . '/uploads';
    foreach (['member/user-1', 'member/user-' . $a->mitglied, 'import', 'bilder'] as $unter) {
        mkdir($ordner . '/' . $unter, 0755, true);
        file_put_contents($ordner . '/' . $unter . '/datei.txt', 'Inhalt aus ' . $unter);
    }
    chmod($ordner . '/bilder/datei.txt', 0600);
    $jar = (string) $a->site->login('erika', Ansicht::PASSWORT);
    T::check(str_contains($a->holen('/media-file?path=member/user-' . $a->mitglied . '/datei.txt', $jar)['body'], 'Inhalt aus'), 'das Mitglied selbst bekommt seine Datei');
    $a->laufend();
    foreach (['member/user-1/datei.txt' => 'Datei des Admins', 'member/user-' . $a->mitglied . '/datei.txt' => 'eigene Datei des Mitglieds', 'Member/User-' . $a->mitglied . '/datei.txt' => 'andere Schreibweise', 'import/datei.txt' => 'Importdatei', 'member/../member/user-1/datei.txt' => 'Ordnerwechsel'] as $pfad => $was) {
        $antwort = $a->holen('/media-file?path=' . rawurlencode($pfad));
        T::check(in_array($antwort['status'], [400, 403, 404], true) && !str_contains($antwort['body'], 'Inhalt aus'), $was . ': gesperrt', (string) $antwort['status']);
    }
    clearstatcache();
    $antwort = $a->holen('/media-file?path=bilder/datei.txt');
    T::check(str_contains($antwort['body'], 'Inhalt aus bilder') || $antwort['status'] === 302, 'öffentliche Datei kommt an', (string) $antwort['status']);
    T::same('600', decoct(fileperms($ordner . '/bilder/datei.txt') & 0777), 'Dateirechte unverändert');
    T::check(str_contains(implode(' ', $antwort['headers']['cache-control'] ?? []), 'no-store'), 'nirgends speichern');
    T::same('/media-file', $a->letzterAufruf()['path'] ?? null, 'Protokoll ohne Dateinamen');
    $a->beenden();
});

T::run('T454-57: Adressen mit Token stehen ohne Token im Protokoll', static function () use ($a): void {
    $id = $a->laufend();
    $token = 'geheim' . bin2hex(random_bytes(12));
    foreach (['/preview/' . $token, '/newsletter/confirm/' . $token, '/newsletter/unsubscribe/' . $token, '/upload/' . $token, '/en/upload/' . $token, '/forgot-password?token=' . $token, '/reset/' . $token, '/verify-email/' . $token . '/x', '/download/' . $token, '/search?q=' . $token, '/member/plugin/x/' . $token, '/a/b/' . $token, '/%70review/' . $token] as $weg) {
        $a->holen($weg);
    }
    $wege = implode(' ', array_column($a->aufrufe($id), 'path'));
    T::check(!str_contains($wege, 'geheim') && !str_contains($wege, '?'), 'kein Token, keine Abfragezeichenkette', $wege);
    T::check(str_contains($wege, '/preview/…') && str_contains($wege, '/newsletter/…') && str_contains($wege, '/en/upload/…'), 'der Bereich bleibt erkennbar');
    $a->beenden();
});

T::run('T454-60: Vorschau, Notizen, Pakete, Posteingang, Upload und GitHub-Abgleich sind gesperrt', static function () use ($a): void {
    $a->laufend();
    $vorher = $a->tabellen();
    foreach (['/preview/abc', '/upload', '/upload/abc', '/admin/uploads', '/admin/upload-inbox', '/admin/downloads', '/admin/downloads?action=github', '/admin/content-releases', '/admin/content-notes', '/admin/view-as-log'] as $weg) {
        T::same([403, 403], [$a->holen($weg)['status'], $a->site->request($weg, $a->admin, ['action' => 'sync'])['status']], $weg . ': GET und POST');
    }
    T::same(['view_as_requests'], Ansicht::unterschiede($vorher, $a->tabellen()), 'nur das Protokoll wächst');
    $a->beenden();
});
