<?php
/** Oberfläche: Schalter, Start aus Liste und Konto, Balken, gesperrte Seiten, Meldung nach dem Ende (T454-50, T454-60, T454-61, S452-31, S452-32). */

declare(strict_types=1);

/** @var Ansicht $a */

$klartext = static fn (string $html): string => html_entity_decode((string) preg_replace('/\s+/u', ' ', strip_tags($html)), ENT_QUOTES);
if ((int) $a->wert("SELECT COUNT(*) FROM cms_downloads_items WHERE slug = 'handbuch'") === 0) {
    $a->einfuegen('downloads_items', ['title' => 'Handbuch', 'slug' => 'handbuch', 'status' => 'published', 'access_level' => 'public', 'published_at' => '2026-01-02 10:00:00', 'created_by' => 1]);
}
$schalten = static function (bool $an, ?string $token = null) use ($a): string {
    $seite = '/admin/user-settings';
    $token ??= LiveSite::csrfToken($a->holen($seite)['body'], 'data-view-as-setting');
    $a->site->request($seite, $a->admin, ['csrf_token' => $token, 'action' => 'save_view_as'] + ($an ? ['view_as_enabled' => '1'] : []));

    return $a->holen($seite)['body'];
};

T::run('Schalter: ab Werk aus, mit Hinweis zur Datenschutzerklärung, jede Änderung im Audit-Log', static function () use ($a, $klartext, $schalten): void {
    $a->option('view_as_enabled', '0');
    $a->pdo->exec("DELETE FROM cms_settings WHERE option_name = 'view_as_enabled'");
    $seite = $a->holen('/admin/user-settings')['body'];
    T::check(str_contains($seite, 'data-view-as-state="off"') && preg_match('/name="view_as_enabled"[^>]*checked/', $seite) !== 1, 'ohne Eintrag: ausgeschaltet');
    $text = $klartext($seite);
    foreach (['Vor dem Einschalten: Datenschutzerklärung ergänzen', 'steht aber in ihrer Selbstauskunft', 'das Protokoll löschen wir nach 180 Tagen', 'ersetzt keine rechtliche Prüfung'] as $satz) {
        T::check(str_contains($text, $satz), 'Hinweis: ' . $satz);
    }
    T::check(!str_contains($a->holen('/admin/users?action=edit&id=' . $a->mitglied)['body'], 'id="view-as"'), 'ausgeschaltet: kein Formular am Konto');
    T::check(!str_contains($a->holen('/admin/users')['body'], 'data-view-as'), 'ausgeschaltet: kein Knopf in der Liste');

    $schalten(true, 'falsch');
    T::same(false, $a->wert("SELECT option_value FROM cms_settings WHERE option_name = 'view_as_enabled'"), 'ohne gültiges Token bleibt es aus');
    $grund = $a->pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'registration_enabled'")->fetchColumn();
    $seite = $schalten(true);
    T::check(str_contains($seite, 'data-view-as-state="on"') && str_contains($klartext($seite), '„Als Benutzer ansehen“ ist eingeschaltet.'), 'eingeschaltet, mit Meldung');
    T::same($grund, $a->pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'registration_enabled'")->fetchColumn(), 'die übrigen Einstellungen bleiben');
    $schalten(true);
    T::same(1, (int) $a->wert("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'view_as_enabled'"), 'einmal im Audit-Log, nicht bei gleichem Stand');
    $schalten(false);
    T::same(['0', 1], [$a->wert("SELECT option_value FROM cms_settings WHERE option_name = 'view_as_enabled'"), (int) $a->wert("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'view_as_disabled'")], 'ausgeschaltet, im Audit-Log');
    $schalten(true);
});

T::run('Start: Knopf in der Liste nur bei ansehbaren Konten, Formular am Konto', static function () use ($a, $klartext): void {
    $redaktion = (int) $a->wert("SELECT id FROM cms_users WHERE role = 'editor' LIMIT 1") ?: $a->site->createUser('redakteur', Ansicht::PASSWORT, 'editor');
    $stillgelegt = $a->site->createUser('stillgelegt', Ansicht::PASSWORT);
    $a->pdo->exec("UPDATE cms_users SET status = 'inactive' WHERE id = {$stillgelegt}");
    $liste = $a->holen('/admin/users')['body'];
    preg_match_all('/id=(\d+)#view-as" class="[^"]+" data-view-as aria-label="([^"]+)"/', $liste, $treffer);
    T::check(in_array((string) $a->mitglied, $treffer[1], true) && in_array('Website als erika ansehen', $treffer[2], true), 'Mitglied: Knopf mit Namen für Screenreader');
    T::same([], array_values(array_intersect($treffer[1], ['1', (string) $redaktion, (string) $stillgelegt])), 'kein Knopf bei Admin, Redaktion und stillgelegtem Konto');

    $konto = $a->holen('/admin/users?action=edit&id=' . $a->mitglied)['body'];
    T::check(str_contains($klartext($konto), 'Du siehst die Website 15 Minuten lang wie Erika. Du kannst nichts ändern. Jeder Aufruf wird mit Datum und Grund protokolliert.'), 'sagt vorher, was geschieht');
    T::check(preg_match('/<label[^>]+for="viewAsReason"/', $konto) === 1 && preg_match('/<label[^>]+for="viewAsPassword"/', $konto) === 1, 'Felder beschriftet');
    T::check(str_contains($a->holen('/admin/users?action=edit&id=' . $redaktion)['body'], 'data-view-as-refusal="rights"'), 'Redaktion: Grund statt Formular');
    T::check(!str_contains($a->holen('/admin/users?action=edit&id=1')['body'], 'id="view-as"'), 'eigenes Konto: nichts');

    $antwort = $a->starten(['view_as_reason' => 'Dieser Grund <b>bleibt</b> stehen', 'view_as_password' => 'falsch-falsch']);
    $folge = $a->holen((string) preg_replace('#^https?://[^/]+#', '', $antwort['location']))['body'];
    T::check(preg_match('#<textarea[^>]+id="viewAsReason"[^>]*>Dieser Grund &lt;b&gt;bleibt&lt;/b&gt; stehen</textarea>#', $folge) === 1, 'falsches Passwort: Grund bleibt ohne JavaScript stehen');
    T::check(!str_contains($folge, 'falsch-falsch'), 'das Passwort nicht');
});

T::run('Start nach frischer Microsoft-Anmeldung ohne Passwort', static function () use ($a): void {
    $namen = $a->php('$c = new ReflectionClass(CMS\Auth\SSO\EntraSsoService::class); melde([$c->getConstant("SESSION_SSO_AT"), $c->getConstant("SESSION_SSO_USER")]);');
    $setzen = static function (int $zeit) use ($a, $namen): void {
        // Am Ende der Ansicht wechselt die Sitzungsnummer, also jedes Mal neu nachsehen.
        $pfad = (string) ini_get('session.save_path');
        $datei = ($pfad !== '' ? rtrim(substr((string) strrchr(';' . $pfad, ';'), 1), '/') : sys_get_temp_dir()) . '/sess_' . $a->sitzungsnummer();
        $inhalt = (string) preg_replace('/(?:' . preg_quote($namen[0], '/') . '|' . preg_quote($namen[1], '/') . ')\|i:\d+;/', '', (string) file_get_contents($datei));
        file_put_contents($datei, $inhalt . $namen[0] . '|i:' . $zeit . ';' . $namen[1] . '|i:1;');
    };
    $setzen(time() - 3600);
    T::check(str_contains($a->holen('/admin/users?action=edit&id=' . $a->mitglied)['body'], 'id="viewAsPassword"'), 'Anmeldung eine Stunde her: Passwort nötig');
    $setzen(time() - 60);
    $seite = $a->holen('/admin/users?action=edit&id=' . $a->mitglied)['body'];
    T::check(str_contains($seite, 'data-view-as-fresh') && !str_contains($seite, 'id="viewAsPassword"'), 'gerade angemeldet: kein Passwortfeld');
    T::same(303, $a->starten(['view_as_password' => ''])['status'], 'Start ohne Passwort');
    T::same(403, $a->holen('/admin')['status'], 'Ansicht läuft');
    $a->beenden();
    $setzen(0);
});

T::run('T454-61: Balken auf jeder HTML-Seite, mit Name, Restzeit und Knopf', static function () use ($a, $klartext): void {
    $a->pdo->exec("UPDATE cms_users SET display_name = 'Erika <Muster> & Söhne' WHERE id = " . $a->mitglied);
    $a->laufend();
    foreach (['/', '/blog', '/cookies', '/downloads', '/forum', '/member/dashboard', '/member/favorites', '/gibt-es-nicht', '/en/', '/admin', '/member/messages', '/upload'] as $weg) {
        $html = $a->holen($weg)['body'];
        T::same([1, 1, 1], [substr_count($html, '<section id="cms-view-as"'), substr_count($html, '</body>'), substr_count($html, 'action="/view-as/end"')], $weg . ': genau ein Balken mit Knopf');
        T::check(preg_match('#<body[^>]*>\s*<style nonce="[^"]+">[^<]+</style><section id="cms-view-as"#', $html) === 1, $weg . ': erstes Element der Seite');
        T::check(str_contains($html, 'Erika &lt;Muster&gt; &amp; Söhne') && !str_contains($html, '<Muster>'), $weg . ': Name maskiert');
    }
    $text = $klartext($a->holen('/')['body']);
    T::check(preg_match('/Du siehst die Website als Erika <Muster> & Söhne\. Nur lesen\. Noch 1[45] Minuten \(bis \d\d:\d\d Uhr\) ?Ansicht beenden/', $text) === 1, 'Wortlaut auf Deutsch', mb_substr($text, 0, 300));
    $englisch = $a->holen('/en/')['body'];
    T::check(str_contains($englisch, 'You are viewing the website as') && str_contains($englisch, '<section id="cms-view-as" lang="en"'), 'unter /en auf Englisch');
    foreach (['/feed', '/sitemap.xml', '/robots.txt', '/llms.txt', '/media-file?path=bilder/datei.txt'] as $weg) {
        T::check(!str_contains($a->holen($weg)['body'], 'cms-view-as'), $weg . ': kein Balken in Dateien');
    }
    T::check(!str_contains($a->site->request('/')['body'], 'cms-view-as'), 'Gäste sehen keinen Balken');
    $a->beenden();
    $a->pdo->exec("UPDATE cms_users SET display_name = 'Erika' WHERE id = " . $a->mitglied);
});

T::run('Balken auch in Themes mit eigenem Kopf und auf Seiten von Plugins', static function () use ($a): void {
    $kopf = '<!doctype html><html lang="de"><head><title>x</title><script nonce="x">var s = "<body>";</script></head>';
    $a->plugin('koepfe', strtr(<<<'PHP_'
        CMS\Hooks::addFilter('cms_view_as_safe_routes', static fn (array $w): array => [...$w, '/kopf-eigen', '/kopf-laenge', '/kopf-stueck', '/kopf-gross', '/kopf-ohne', '/kopf-geleert', '/kopf-json']);
        CMS\Hooks::addAction('register_routes', static function (CMS\Router $router): void {
            $kopf = 'KOPF';
            $router->addRoute('GET', '/kopf-eigen', static function () use ($kopf): void { echo $kopf, "<body class=\"a>b\" data-x='1'><header>Theme</header></body></html>"; });
            $router->addRoute('GET', '/kopf-laenge', static function () use ($kopf): void { $s = $kopf . '<body><p>Ende</p></body></html>'; header('Content-Length: ' . strlen($s)); echo $s; });
            $router->addRoute('GET', '/kopf-stueck', static function (): void { echo '<p>nur ein Stück</p>'; });
            $router->addRoute('GET', '/kopf-gross', static function () use ($kopf): void { echo $kopf, '<body>', str_repeat('<p>' . str_repeat('x', 1000) . '</p>', 5000), '<p>Ende</p></body></html>'; });
            $router->addRoute('GET', '/kopf-ohne', static function () use ($kopf): void { echo $kopf, '<p>Ende</p>'; });
            $router->addRoute('GET', '/kopf-geleert', static function () use ($kopf): void { echo 'weg'; ob_clean(); echo $kopf, '<body><p>Ende</p></body></html>'; });
            $router->addRoute('GET', '/kopf-json', static function (): void { header('Content-Type: application/json'); echo json_encode(['html' => '<body>']); });
        });
        PHP_, ['KOPF' => $kopf]));
    $a->laufend();
    $eigen = $a->holen('/kopf-eigen')['body'];
    T::check(preg_match('#<body class="a&gt;b"|<body class="a>b" data-x=\'1\'><style#', $eigen) === 1 && strpos($eigen, 'cms-view-as') > strpos($eigen, '</head>') && str_ends_with($eigen, '</header></body></html>'), 'hinter dem echten <body>, nicht im Skript', mb_substr($eigen, 0, 400));
    foreach (['/kopf-laenge' => 'mit fester Länge', '/kopf-gross' => 'fünf Megabyte', '/kopf-ohne' => 'ohne <body>', '/kopf-geleert' => 'geleerte Ausgabe'] as $weg => $was) {
        $body = $a->holen($weg)['body'];
        T::check(substr_count($body, '<section id="cms-view-as"') === 1 && str_contains($body, '<p>Ende</p>') && !str_contains($body, 'weg<'), $was . ': Balken und ganze Seite', strlen($body) . ' Byte');
    }
    T::same(['<p>nur ein Stück</p>', '{"html":"<body>"}'], [$a->holen('/kopf-stueck')['body'], $a->holen('/kopf-json')['body']], 'Bruchstück und JSON unverändert');
    $a->beenden();
    $a->option('active_plugins', '[]');
});

T::run('Gesperrte Seiten sagen, warum, und führen weiter', static function () use ($a, $klartext): void {
    $a->laufend();
    foreach (['/member/messages', '/admin/users', '/downloads?pdf=1'] as $weg) {
        $antwort = $a->holen($weg);
        $text = $klartext((string) strstr($antwort['body'], '<main>'));
        T::same([403, 'In der Ansicht nicht möglich Dieser Bereich enthält private Daten oder ändert etwas. Zur Startseite Zum Mitgliederbereich'], [$antwort['status'], trim(str_replace(['möglichDieser', 'etwas.Zur', 'StartseiteZum'], ['möglich Dieser', 'etwas. Zur', 'Startseite Zum'], $text))], $weg);
    }
    T::check(str_contains($a->holen('/en/member/messages')['body'], 'href="/en/member"'), 'unter /en bleiben die Wege englisch');
    $a->beenden();
});

T::run('T454-52, T454-60: Alles aus 4.5.0 bis 4.5.4 gegen die Positivliste', static function () use ($a): void {
    $wurzel = dirname(__DIR__, 2);
    $wege = array_values(array_filter(file($wurzel . '/TESTS/security/get-routes.txt', FILE_IGNORE_NEW_LINES) ?: [], static fn (string $zeile): bool => str_starts_with($zeile, '/admin/')));
    T::check(count($wege) > 130 && in_array('/admin/view-as-log', $wege, true), 'Seiten der Verwaltung: ' . count($wege));
    $offen = $a->php('melde(array_values(array_filter(' . var_export($wege, true) . ', static fn (string $w): bool => CMS\Services\ViewAs\ViewAsPolicy::allowsRequest("GET", $w) || CMS\Services\ViewAs\ViewAsPolicy::allowsRequest("GET", "/en" . $w))));');
    T::same([], $offen, 'keine Seite der Verwaltung ist offen');
    $a->option('active_plugins', '[]');
    $a->laufend();
    $vorher = $a->tabellen();
    // Arbeitsfassung, Vorschau und Freigabe · Notizen, Aufgaben, Pakete, Mehrfachauswahl · Upload-Seite, Eingang · Downloads, GitHub, Bilder · 4.5.4
    foreach (['/preview/review', '/preview/review?type=post&id=1', '/preview/abc', '/admin/posts?action=edit&id=1', '/admin/content-reviews', '/admin/content-notes-api?type=post&id=1', '/admin/content-releases?id=1', '/admin/upload-page', '/admin/upload-inbox?file=1', '/admin/upload-inbox?preview=1',
        '/upload', '/upload/abc', '/en/upload', '/admin/downloads?action=edit&id=1', '/download/handbuch', '/downloads/file/handbuch', '/admin/list-views', '/admin/accessibility-check', '/admin/accessibility-report', '/admin/view-as-log'] as $weg) {
        T::same([403, 403], [$a->holen($weg)['status'], $a->site->request($weg, $a->admin, ['action' => 'bulk', 'ids[]' => '1'])['status']], $weg . ': GET und POST gesperrt');
    }
    foreach (['/cookies', '/en/cookies', '/downloads', '/downloads/handbuch'] as $weg) {
        T::same(200, $a->holen($weg)['status'], $weg . ': offen');
        T::same(403, $a->site->request($weg, $a->admin, ['x' => '1'])['status'], $weg . ': POST gesperrt');
    }
    T::same(['view_as_requests'], Ansicht::unterschiede($vorher, $a->tabellen()), 'nur das Protokoll wächst');
    $a->beenden();
});

T::run('Nach dem Ende: einmal sagen, warum', static function () use ($a, $klartext): void {
    $a->laufend();
    $ziel = (string) parse_url($a->beenden()['location'], PHP_URL_PATH);
    T::check(str_contains($klartext($a->holen($ziel)['body']), 'Die Ansicht ist beendet. Du bist wieder mit deinem Konto unterwegs.'), 'Knopf: Meldung in der Verwaltung');
    T::check(!str_contains($klartext($a->holen($ziel)['body']), 'Die Ansicht ist beendet.'), 'nur einmal');

    $ersetzen = static fn () => $a->pdo->exec("UPDATE cms_view_as_sessions SET ended_at = NOW(), end_reason = 'replaced' WHERE ended_at IS NULL");
    $a->laufend();
    $ersetzen();
    $seite = $a->holen('/blog');
    T::check(str_contains($seite['body'], '<section id="cms-view-as" lang="de" role="status"') && str_contains($seite['body'], 'eine andere Ansicht gestartet') && !str_contains($seite['body'], 'view_as_token'), 'auf der Website: Meldung im Balken, ohne Knopf');
    T::check(str_contains(implode(' ', $seite['headers']['cache-control'] ?? []), 'no-store'), 'Meldung landet in keinem Zwischenspeicher');
    T::check(!str_contains($a->holen('/blog')['body'], 'cms-view-as'), 'nur einmal');

    $a->laufend();
    $ersetzen();
    $a->holen('/feed');
    T::check(str_contains($a->holen('/blog')['body'], 'eine andere Ansicht gestartet'), 'nach einer Datei erst auf der nächsten Seite');
});
