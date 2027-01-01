<?php
/**
 * Teil von public-upload: die öffentliche Seite über echte Anfragen ohne JavaScript (T452-20, T452-21, T452-34; S453-02, S453-05, S453-09).
 */

declare(strict_types=1);

$stelle = static function (string $code) use ($site): mixed {
    $ausgabe = $site->runPhp('require ' . var_export(__DIR__ . '/helfer.php', true) . "; echo '@@' . json_encode((static function () { {$code} })()) . '@@';");
    $teile = explode('@@', $ausgabe);
    T::check(count($teile) === 3 && trim($teile[0]) === '', 'Vorbereitung ohne PHP-Meldung', mb_substr($ausgabe, 0, 1500));

    return json_decode($teile[1] ?? '', true);
};
$pdo = $site->pdo();
$zahl = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$dom = static fn (array $antwort): \Dom\HTMLDocument => \Dom\HTMLDocument::createFromString($antwort['body'] ?: '<p></p>', LIBXML_NOERROR);
$text = static fn (?\Dom\Element $element): string => trim((string) preg_replace('/\s+/u', ' ', (string) $element?->textContent));
$ansicht = static fn (array $antwort): string => (string) $dom($antwort)->querySelector('[data-upload-view]')?->getAttribute('data-upload-view');
/** Seite abrufen; Weiterleitungen auf dieser Website folgen. */
$hole = static function (string $pfad, ?string $jar) use ($site): array {
    $antwort = $site->request($pfad, $jar);
    for ($mal = 0; $mal < 4 && in_array($antwort['status'], [302, 303], true); $mal++) {
        $antwort = $site->request(str_replace($site->base, '', $antwort['location']), $jar);
    }

    return $antwort;
};
$tresor = sys_get_temp_dir() . '/upload-seite-' . getmypid();
mkdir($tresor);
$datei = static function (string $name, string $daten) use ($tresor): \CURLFile {
    file_put_contents($tresor . '/' . md5($name), $daten);

    return new \CURLFile($tresor . '/' . md5($name), 'application/octet-stream', $name);
};
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkM+M/HgAFTgJ/lR7+iQAAAABJRU5ErkJggg==');
$alt = (string) $stelle('return CMS\Services\Forms\FormSpamGuard::timestampToken(CMS\Services\PublicUpload\UploadIntake::FORM_KEY, time() - 20);');
/** Formular der Seite mit dem alten Zeitstempel abschicken, wie ein Browser ohne JavaScript. */
$absenden = static function (array $seite, string $jar, array $eingaben, array $dateien) use ($site, $dom, $alt): array {
    $form = $dom($seite)->querySelector('[data-upload-form]');
    $post = ['csrf_token' => '', 'website_url' => ''];
    foreach ($form?->querySelectorAll('input[type=hidden]') ?? [] as $feld) {
        $post[(string) $feld->getAttribute('name')] = (string) $feld->getAttribute('value');
    }
    $post = $eingaben + ['_ts' => $alt] + $post;
    foreach (array_values($dateien) as $nummer => $eine) {
        $post["files[{$nummer}]"] = $eine;
    }

    return $site->request((string) $form?->getAttribute('action'), $jar, $post);
};
$mona = $site->login('mona', 'Hochladen-Kennwort-7!mona');
$emil = $site->login('emil', 'Hochladen-Kennwort-7!emil');

T::run('T452-20 Ausgeschaltet gibt es die Seite nicht', static function () use ($site, $pdo, $stelle, $ansicht): void {
    $stelle("Hoch::leere(); CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(['enabled' => '0']); return 1;");
    foreach (['/upload', '/en/upload'] as $pfad) {
        T::same([404, ''], [($antwort = $site->request($pfad))['status'], $ansicht($antwort)], "GET {$pfad}");
        T::same(404, $site->request($pfad, null, ['action' => 'begin'])['status'], "POST {$pfad}");
    }
    $pdo->exec("INSERT INTO cms_pages (slug, title, content, status, published_at, created_at, updated_at) VALUES ('upload', 'Eigene Seite', '<p>Eigener Inhalt</p>', 'published', NOW(), NOW(), NOW())");
    $antwort = $site->request('/upload');
    T::check($antwort['status'] === 200 && str_contains($antwort['body'], 'Eigener Inhalt') && $ansicht($antwort) === '', 'eigene Seite /upload bleibt, wie sie war', (string) $antwort['status']);
});

T::run('T452-20 Belegte Adresse verhindert das Einschalten', static function () use ($pdo, $stelle, $site): void {
    $versuch = "\$konflikt = CMS\\Services\\PublicUpload\\UploadPage::conflict();
        \$antwort = CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(['enabled' => '1', 'access_login' => '1'], CMS\\Services\\PublicUpload\\UploadPage::conflictText(\$konflikt));
        CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(['enabled' => '0']);
        return [\$konflikt['type'] ?? '', \$antwort['success'], \$antwort['message']];";
    $ergebnis = $stelle($versuch);
    T::same(['page', false], array_slice($ergebnis, 0, 2), 'eigene Seite');
    T::check(str_contains((string) $ergebnis[2], 'Eigene Seite'), 'Meldung nennt die Seite', (string) $ergebnis[2]);
    $pdo->exec("UPDATE cms_pages SET status = 'draft' WHERE slug = 'upload'");
    T::same(['', true], array_slice($stelle($versuch), 0, 2), 'ein Entwurf belegt die Adresse nicht');
    $pdo->exec("DELETE FROM cms_pages WHERE slug = 'upload'");

    $pdo->exec("INSERT INTO cms_redirect_rules (source_path, target_url, redirect_type, is_active, created_at, updated_at) VALUES ('/en/upload', '/ziel', 301, 1, NOW(), NOW())");
    T::same(['redirect', false], array_slice($stelle($versuch), 0, 2), 'Weiterleitung, auch nur auf Englisch');
    $pdo->exec("DELETE FROM cms_redirect_rules WHERE source_path = '/en/upload'");

    $pdo->exec("INSERT INTO cms_site_tables (table_name, table_slug, columns_json, rows_json, settings_json, created_at, updated_at) VALUES ('Mein Hub', 'upload', '[]', '[]', '{\"content_mode\":\"hub\"}', NOW(), NOW())");
    $ergebnis = $stelle($versuch);
    T::same(['hub', false], array_slice($ergebnis, 0, 2), 'Hub-Site');
    $pdo->exec("DELETE FROM cms_site_tables WHERE table_slug = 'upload'");

    $pluginroute = "CMS\\Hooks::addAction('register_routes', static function (\$router): void { \$router->addRoute('GET', '/upload', static fn () => null); });";
    T::same(['route', false], array_slice($stelle($pluginroute . $versuch), 0, 2), 'Route eines Plugins');
    T::same(['', true], array_slice($stelle($versuch), 0, 2), 'danach ist die Adresse frei');
    T::same(404, $site->request('/upload')['status'], 'und die Seite wieder aus');
});

T::run('Ohne Captcha kein Zugang für alle', static function () use ($stelle): void {
    $ergebnis = $stelle("session_write_close();
        \$antwort = CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(['enabled' => '1', 'access_open' => '1', 'confirm_open' => '1']);
        return [\$antwort['success'], array_keys(\$antwort['errors']), \$antwort['message'], CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->bool('access_open')];");
    T::same([false, ['access_open'], false], [$ergebnis[0], $ergebnis[1], $ergebnis[3]], 'abgelehnt und nicht gespeichert');
    T::check(str_contains((string) $ergebnis[2], 'CAPTCHA'), 'mit Erklärung', (string) $ergebnis[2]);
});

T::run('T452-21 Zugang mit Konto', static function () use ($site, $stelle, $hole, $ansicht, $dom, $mona, $emil): void {
    $stelle("Hoch::stelle(['access_login' => '1']); return 1;");
    $gast = $hole('/upload', $site->newJar());
    $link = (string) $dom($gast)->querySelector('.cms-upload a[href*="cms-login"]')?->getAttribute('href');
    T::same(['access', true], [$ansicht($gast), str_contains($link, 'redirect=%2Fupload')], 'Gast sieht die Anmeldung mit Rückweg');
    T::check($dom($gast)->querySelector('.cms-upload input') === null, 'kein Passwortfeld, kein Formular');
    T::same('form', $ansicht($hole('/upload', $mona)), 'angemeldet: Formular');
    $stelle("Hoch::stelle(['access_login' => '1', 'login_roles' => ['editor']]); return 1;");
    $falsch = $hole('/upload', $mona);
    T::check($ansicht($falsch) === 'access' && str_contains($falsch['body'], 'Dein Konto darf hier keine Dateien hochladen.'), 'falsche Rolle: Hinweis');
    T::same('form', $ansicht($hole('/upload', $emil)), 'richtige Rolle: Formular');
});

T::run('T452-21 Zugang mit Passwort', static function () use ($site, $stelle, $hole, $ansicht, $dom, $text): void {
    $stelle("Hoch::ohneBegrenzung(); Hoch::stelle(['access_password' => '1', 'password' => 'Sesam öffne dich']); return 1;");
    $jar = $site->newJar();
    $seite = $hole('/upload', $jar);
    T::same('Passwort für diese Seite', $text($dom($seite)->querySelector('label[for="cms-upload-password"]')), 'Feld „Passwort für diese Seite“');
    $post = static fn (array $seite, string $passwort): array => ['action' => 'unlock', 'csrf_token' => (string) $dom($seite)->querySelector('.cms-upload input[name=csrf_token]')?->getAttribute('value'), 'upload_password' => $passwort];
    $falsch = $site->request('/upload', $jar, $post($seite, 'Sesam schließe dich'));
    T::same([403, 'access'], [$falsch['status'], $ansicht($falsch)], 'falsches Passwort');
    T::check(!str_contains($falsch['body'], 'Sesam'), 'Eingabe erscheint nicht wieder');
    T::same(403, $site->request('/upload', $jar, ['csrf_token' => 'x'] + $post($falsch, 'Sesam öffne dich'))['status'], 'ohne gültigen Prüfwert nicht');
    $richtig = $site->request('/upload', $jar, $post($falsch, 'Sesam öffne dich'));
    T::same([303, 'form'], [$richtig['status'], $ansicht($hole('/upload', $jar))], 'richtiges Passwort');
    T::same('access', $ansicht($hole('/upload', $site->newJar())), 'andere Sitzung weiter ohne Zugang');
    $stelle("CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(['password' => 'Ein ganz neues']); return 1;");
    T::same('access', $ansicht($hole('/upload', $jar)), 'neues Passwort beendet den alten Zugang');
});

T::run('T452-21 Zugang mit Einladung, Link nur beim Klick', static function () use ($site, $stelle, $hole, $ansicht, $dom, $pdo): void {
    $token = (string) $stelle("Hoch::leere(); Hoch::ohneBegrenzung(); Hoch::stelle(['access_invitation' => '1']); return CMS\\Services\\PublicUpload\\UploadInvitationService::getInstance()->create(['label' => 'Seite', 'max_submissions' => 3], 1)['token'];");
    $jar = $site->newJar();
    T::check(str_contains($hole('/upload', $jar)['body'], 'brauchst du einen Einladungslink'), 'ohne Link ein Hinweis');
    $jar = $site->newJar();
    $zwischen = $site->request('/upload?invitation=' . $token, $jar);
    $weiter = (string) $dom($zwischen)->querySelector('meta[http-equiv="refresh"]')?->getAttribute('content');
    T::check($zwischen['status'] === 200 && str_contains($weiter, 'hop=1') && !isset($zwischen['headers']['set-cookie']), 'ohne Sitzungs-Cookie: Zwischenseite, die keine Sitzung anlegt (SameSite)', json_encode($zwischen['headers']));
    T::same('no-referrer', $zwischen['headers']['referrer-policy'][0] ?? '', 'Zwischenseite ohne Verweisadresse');
    $ziel = $site->request(substr($weiter, strlen('0;url=')), $jar);
    T::same([303, true], [$ziel['status'], str_ends_with($ziel['location'], '/upload')], 'dann Umleitung auf die Adresse ohne Link');
    T::same('form', $ansicht($hole('/upload', $jar)), 'Formular offen');
    $englisch = $site->newJar();
    $hole('/en/upload', $englisch);
    T::same('/en/upload', str_replace($site->base, '', $site->request('/en/upload?hop=1&invitation=' . $token, $englisch)['location']), 'englischer Link bleibt englisch');
    T::check(str_contains($hole('/en/upload', $englisch)['body'], 'Upload files'), 'englische Seite');

    foreach (['falsch' => str_repeat('0', 64), 'abgeschnitten' => substr($token, 0, 40), 'sinnlos' => 'abc'] as $name => $wert) {
        $fremd = $site->newJar();
        $antwort = $hole('/upload?hop=1&invitation=' . $wert, $fremd);
        T::check($ansicht($antwort) === 'access' && str_contains($antwort['body'], 'Diese Einladung ist abgelaufen oder wurde schon verwendet.'), "{$name}: Meldung");
        T::check(!str_contains($hole('/upload', $fremd)['body'], 'abgelaufen oder wurde'), "{$name}: Meldung erscheint einmal");
    }
    $stelle('CMS\Services\PublicUpload\UploadInvitationService::getInstance()->revoke(1000000); $d = CMS\Services\PublicUpload\UploadInvitationService::getInstance(); $d->revoke((int) $d->list(1)[0]["id"]); return 1;');
    $antwort = $hole('/upload', $jar);
    T::check($ansicht($antwort) === 'access' && str_contains($antwort['body'], 'Diese Einladung ist abgelaufen'), 'widerrufen: Zugang weg');

    // Der Server-Mitschnitt des eingebauten Webservers nennt jede Adresse; alles andere gehört dem CMS.
    $funde = [];
    foreach (glob($site->dir . '/{logs,cache}/*', GLOB_BRACE) ?: [] as $protokoll) {
        if (is_file($protokoll) && basename($protokoll) !== 'server.log' && str_contains((string) file_get_contents($protokoll), substr($token, 0, 16))) {
            $funde[] = basename($protokoll);
        }
    }
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $tabelle) {
        foreach ($pdo->query("SELECT * FROM `{$tabelle}`")->fetchAll(PDO::FETCH_ASSOC) as $zeile) {
            if (str_contains(implode("\n", array_map(strval(...), $zeile)), substr($token, 0, 16))) {
                $funde[] = $tabelle;
            }
        }
    }
    T::same([], array_values(array_unique($funde)), 'der Link steht in keinem Protokoll, keiner Statistik und keiner Tabelle');
});

T::run('T452-21 Offen für alle, nur mit Captcha', static function () use ($site, $stelle, $hole, $ansicht, $dom, $absenden, $datei, $png, $zahl): void {
    $stelle("Hoch::leere(); Hoch::ohneBegrenzung(); Hoch::stelle(['access_open' => '1', 'max_files' => 10, 'open_max_files' => 2]); return 1;");
    $jar = $site->newJar();
    $seite = $hole('/upload', $jar);
    T::check($ansicht($seite) === 'form' && $dom($seite)->querySelector('[data-upload-captcha] [data-cms-captcha]') !== null, 'Formular mit Captcha für jeden');
    T::same('2', $dom($seite)->querySelector('[data-upload-form]')?->getAttribute('data-max-files'), 'kleinere Grenzen');
    T::check(preg_match('#css/captcha\.css.*captcha/captcha\.js#s', $seite['body']) === 1, 'Stil und Skript des Captchas');
    $neu = $dom($hole('/upload?check=1', $jar));
    $feld = 'input[name="cms_captcha_id"]';
    T::check($neu->querySelector('[data-upload-captcha] ' . $feld) !== null && $neu->querySelector($feld)->getAttribute('value') !== $dom($seite)->querySelector($feld)?->getAttribute('value') && $neu->querySelector('form, style, script') === null, 'neue Sicherheitsprüfung einzeln zu holen');
    $ohne = $absenden($seite, $jar, ['consent' => '1'], [$datei('bild.png', $png)]);
    T::check($ohne['status'] === 422 && str_contains($ohne['body'], 'Die Sicherheitsprüfung ist nicht gelöst.') && $zahl('SELECT COUNT(*) FROM cms_upload_submissions') === 0, 'ohne Lösung nichts angenommen', (string) $ohne['status']);
    // Die Rechenaufgabe steht als Text neben dem Feld.
    $frage = (string) $dom($ohne)->querySelector('[data-upload-captcha]')?->textContent;
    preg_match('/(\d+)\s*(\D+?)\s*(\d+)/u', $frage, $teile);
    [$a, $b] = [(int) ($teile[1] ?? 0), (int) ($teile[3] ?? 0)];
    $loesung = match (true) {
        str_contains($teile[2] ?? '', 'plus') => $a + $b,
        str_contains($teile[2] ?? '', 'minus') => $a - $b,
        default => $a * $b,
    };
    $mit = $absenden($ohne, $jar, ['consent' => '1', 'cms_captcha_answer' => (string) $loesung], [$datei('bild.png', $png)]);
    T::same([303, 1], [$mit['status'], $zahl('SELECT COUNT(*) FROM cms_upload_submissions')], 'mit gelöster Aufgabe angenommen, ohne JavaScript');
});

T::run('T452-21 Mehrere Zugänge zugleich', static function () use ($site, $stelle, $hole, $ansicht, $dom, $mona, $zahl, $absenden, $datei, $png, $pdo): void {
    $token = (string) $stelle("Hoch::leere(); Hoch::ohneBegrenzung(); Hoch::stelle(['access_login' => '1', 'access_password' => '1', 'password' => 'Gemeinsam stark', 'access_invitation' => '1']); return CMS\\Services\\PublicUpload\\UploadInvitationService::getInstance()->create(['label' => 'Beides', 'max_submissions' => 1], 1)['token'];");
    $gast = $site->newJar();
    $seite = $dom($hole('/upload', $gast));
    T::check($seite->querySelector('.cms-upload a[href*="cms-login"]') !== null && $seite->querySelector('#cms-upload-password') !== null && str_contains($seite->body->textContent, 'Du hast eine Einladung bekommen?'), 'Gast sieht alle drei Wege');
    T::same('form', $ansicht($hole('/upload', $mona)), 'Konto genügt');
    $hole('/upload?hop=1&invitation=' . $token, $gast);
    $offen = $hole('/upload', $gast);
    T::same('form', $ansicht($offen), 'Einladung genügt');
    $fertig = $absenden($offen, $gast, ['consent' => '1'], [$datei('bild.png', $png)]);
    T::same(['invitation', 303], [$pdo->query('SELECT access_mode FROM cms_upload_submissions')->fetchColumn(), $fertig['status']], 'gezählt als Einladung');
    $dank = $hole('/upload?done=1', $gast);
    T::check($ansicht($dank) === 'done' && $dom($dank)->querySelector('.cms-upload a') === null, 'Einladung verbraucht: Dank ohne „Weitere Dateien“');
    T::same('access', $ansicht($hole('/upload', $gast)), 'danach wieder der Zugang mit allen Wegen');
});

T::run('Einfacher Upload: Fehler, Angaben, Dank', static function () use ($site, $stelle, $hole, $ansicht, $dom, $text, $mona, $absenden, $datei, $png, $pdo, $zahl): void {
    $stelle("Hoch::leere(); Hoch::ohneBegrenzung(); Hoch::stelle(['access_login' => '1', 'field_name' => 'required', 'field_message' => 'optional', 'field_email' => 'off', 'intro_de' => \"Zeile <b>eins</b>\\nZeile zwei\", 'heading_de' => 'Schick uns <i>Fotos</i>', 'max_per_hour' => 100]); return 1;");
    $seite = $hole('/upload', $mona);
    $form = $dom($seite);
    T::check(str_contains($seite['body'], 'Zeile &lt;b&gt;eins&lt;/b&gt;<br') && str_contains($seite['body'], 'Schick uns &lt;i&gt;Fotos'), 'eigene Texte nur als Text');
    T::same([true, false, true, true], [$form->querySelector('#cms-upload-name')?->hasAttribute('required'), $form->querySelector('#cms-upload-message')?->hasAttribute('required'), $form->querySelector('#cms-upload-email') === null, $form->querySelector('#cms-upload-consent')?->hasAttribute('required')], 'Felder wie eingestellt');
    $regeln = $text($form->querySelector('#cms-upload-rules'));
    T::check(str_contains($regeln, 'Höchstens 10 Dateien, je Datei bis 50 MB, zusammen bis 200 MB.') && str_contains($regeln, 'Bilder:') && str_contains($regeln, 'pdf') && !str_contains($regeln, 'Videos'), 'Endungen und Grenzen sichtbar', $regeln);
    $boese = '"><script>alert(1)</script> [site-table id=1]';
    $fehler = $absenden($seite, $mona, ['name' => $boese, 'message' => "Zeile 1\nZeile 2", 'consent' => '1'], [$datei('bild.png', $png), $datei('boese.php', '<?php')]);
    $neu = $dom($fehler);
    T::same([422, 0], [$fehler['status'], $zahl('SELECT COUNT(*) FROM cms_upload_submissions')], 'falsche Endung: nichts gespeichert');
    T::check(str_contains($text($neu->querySelector('#cms-upload-error')), 'PHP-Dateien können auf dem Server ausgeführt werden') && str_contains($text($neu->querySelector('#cms-upload-error')), 'Die Dateien musst du noch einmal auswählen'), 'Grund steht da', $text($neu->querySelector('#cms-upload-error')));
    T::same([$boese, "Zeile 1\nZeile 2", true], [$neu->querySelector('#cms-upload-name')?->getAttribute('value'), $neu->querySelector('#cms-upload-message')?->textContent, $neu->querySelector('#cms-upload-consent')?->hasAttribute('checked')], 'Angaben bleiben erhalten');
    T::check(!str_contains($fehler['body'], '<script>alert(1)') && !str_contains($fehler['body'], '[site-table'), 'Eingaben maskiert, Shortcode bleibt Text');
    T::same('true', $neu->querySelector('#cms-upload-files')?->getAttribute('aria-invalid'), 'Feld markiert');

    $gut = $absenden($fehler, $mona, ['name' => $boese, 'consent' => '1'], [$datei('bild.png', $png), $datei('notiz.txt', 'Hallo')]);
    T::same([303, '/upload?done=1'], [$gut['status'], str_replace($site->base, '', $gut['location'])], 'angenommen, Umleitung zum Dank');
    $dank = $hole('/upload?done=1', $mona);
    $vorgang = (string) $pdo->query('SELECT reference FROM cms_upload_submissions')->fetchColumn();
    T::same(['done', $vorgang], [$ansicht($dank), $text($dom($dank)->querySelector('[data-upload-reference]'))], 'Dank mit Vorgangsnummer');
    $ordner = basename((string) (glob($site->dir . '/private/public-uploads/*', GLOB_ONLYDIR)[0] ?? 'fehlt'));
    $abgelegt = $pdo->query('SELECT stored_name FROM cms_upload_files')->fetchAll(PDO::FETCH_COLUMN);
    T::same([], array_values(array_filter([...$abgelegt, 'public-uploads', 'bild.png', $ordner . '/'], static fn (string $wert): bool => str_contains($dank['body'], $wert))), 'keine Adresse der Datei');
    T::same('access', $ansicht($hole('/upload?done=1', $site->newJar())), 'fremde Sitzung sieht keinen Dank');
    T::same('access', $ansicht($hole('/upload?done=' . $vorgang, $site->newJar())), 'auch nicht mit der Vorgangsnummer');
    T::same($vorgang, $text($dom($hole('/upload?done=ABCDEFGHJKLM', $mona))->querySelector('[data-upload-reference]')), 'eine fremde Nummer zeigt die Seite nicht an');
});

T::run('Kopfzeilen, Sitemap, Menü', static function () use ($site, $hole, $mona, $pdo, $dom, $stelle): void {
    $antwort = $hole('/upload', $mona);
    $kopf = static fn (string $name): string => implode(', ', $antwort['headers'][$name] ?? []);
    T::same(['no-referrer', 'noindex, nofollow'], [$kopf('referrer-policy'), $kopf('x-robots-tag')], 'no-referrer und noindex');
    T::check(str_contains($kopf('cache-control'), 'no-store') && str_contains($kopf('cache-control'), 'private'), 'nie im Seiten-Cache', $kopf('cache-control'));
    T::check(str_contains((string) $dom($antwort)->querySelector('meta[name=robots]')?->getAttribute('content'), 'noindex'), 'auch im HTML');
    T::same(rtrim($site->base, '/') . '/upload', $dom($antwort)->querySelector('link[rel=canonical]')?->getAttribute('href'), 'Canonical ohne Zusätze');
    foreach (['/sitemap.xml', '/pages.xml', '/plugins.xml', '/sitemap'] as $karte) {
        T::check(preg_match('#/upload(?:["<?]|$)#m', $site->request($karte)['body']) !== 1, "nicht in {$karte}");
    }
    T::check(str_contains($site->request('/cookies')['body'], 'cms-upload'), '„Cookies und Dienste“ nennt den Eintrag des Uploads');
    T::same(['/en/upload', '/downloads-x'], $stelle("return [CMS\\Services\\PublicUpload\\UploadPage::owns('/upload') ? CMS\\Services\\PublicUpload\\UploadPage::path('en') : '', CMS\\Services\\PublicUpload\\UploadPage::owns('/uploads') ? '' : '/downloads-x'];"), 'Menüpunkt /upload wird auf Englisch zu /en/upload');
});

T::run('Vorlagen im Theme', static function () use ($site, $stelle): void {
    $probe = "\$datei = CMS\\ThemeManager::instance()->getThemePath() . 'upload/form.php'; return [\$datei, (new ReflectionMethod(CMS\\Services\\PublicUpload\\UploadPageController::class, 'viewPath'))->invoke(null, 'form')];";
    [$datei, $ohne] = $stelle($probe);
    T::same('/views/upload/form.php', str_replace([$site->dir, dirname(__DIR__, 2) . '/CMS'], '', (string) $ohne), 'ohne eigene Datei gilt die des CMS');
    // Eigene Ordner statt der Verknüpfungen, damit nichts im Projekt entsteht.
    $quelle = (string) readlink($site->dir . '/themes');
    $theme = basename(dirname((string) $datei, 2));
    unlink($site->dir . '/themes');
    mkdir($site->dir . "/themes/{$theme}/upload", 0755, true);
    foreach ([...(glob($quelle . '/*') ?: []), ...(glob("{$quelle}/{$theme}/*") ?: [])] as $eintrag) {
        $ziel = $site->dir . '/themes' . substr($eintrag, strlen($quelle));
        if (!file_exists($ziel)) {
            symlink($eintrag, $ziel);
        }
    }
    file_put_contents($site->dir . "/themes/{$theme}/upload/form.php", '<?php');
    [$datei, $mit] = $stelle($probe);
    T::same($datei, $mit, 'upload/form.php im Theme ersetzt sie');
    unlink($site->dir . "/themes/{$theme}/upload/form.php");
});

T::run('Vor dem Datenbank-Update', static function () use ($site, $pdo, $hole, $mona, $stelle): void {
    foreach (['upload_submissions', 'upload_files', 'upload_invitations'] as $tabelle) {
        $pdo->exec("RENAME TABLE cms_{$tabelle} TO geparkt_{$tabelle}");
    }
    // Welche Tabellen es gibt, merkt sich das CMS über Anfragen hinweg.
    array_map(unlink(...), glob($site->dir . '/cache/db_runtime_exists_*') ?: []);
    $stelle("CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(['access_password' => '1', 'password' => 'Ein ganz neues', 'access_invitation' => '1']); return 1;");
    $antworten = [$hole('/upload', $mona)['status'], $hole('/upload?hop=1&invitation=' . str_repeat('a', 64), $site->newJar())['status'], $site->request('/upload', $mona, ['action' => 'begin'])['status'], $site->request('/')['status']];
    T::same([404, 404, 404, 200], $antworten, 'eingeschaltet, Tabellen fehlen: 404 statt Fehler');
    $stelle("CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(['enabled' => '0']); return 1;");
    T::same([404, 404], [$site->request('/upload')['status'], $site->request('/en/upload?invitation=' . str_repeat('a', 64))['status']], 'mit den Vorgaben: 404');
    foreach (['upload_submissions', 'upload_files', 'upload_invitations'] as $tabelle) {
        $pdo->exec("RENAME TABLE geparkt_{$tabelle} TO cms_{$tabelle}");
    }
    array_map(unlink(...), glob($site->dir . '/cache/db_runtime_exists_*') ?: []);
});

require __DIR__ . '/unterordner.php';

foreach (glob($tresor . '/*') ?: [] as $rest) {
    unlink($rest);
}
rmdir($tresor);
