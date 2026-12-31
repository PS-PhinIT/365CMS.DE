<?php
declare(strict_types=1);

// Teil von release-4.4.6: Anmeldung, Passwörter, zweiter Faktor, abgelaufene und zu große Formulare, Sitzungs-Cookie, Profil.

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446anmeldung');
$pdo = $site->pdo();
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$own = ['Sec-Fetch-Site: same-origin', 'Sec-Fetch-Mode: navigate', 'Accept: text/html'];
$text = static fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('~<(script|style)\b.*?</\1>~is', ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
$unlock = static fn () => $pdo->exec('DELETE FROM cms_login_attempts');
$sessionFile = static function (string $jar): string {
    preg_match('/PHPSESSID\s+(\S+)/', (string) file_get_contents($jar), $m);
    $path = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . " -r 'echo session_save_path() ?: sys_get_temp_dir();'"));

    return $path . '/sess_' . ($m[1] ?? '');
};
// Zeitstempel aller Tokens der Sitzung zurücksetzen: Das Formular ist seit $seconds offen, die Anmeldung gilt weiter.
$age = static function (string $jar, int $seconds = 3700) use ($sessionFile): void {
    $file = $sessionFile($jar);
    file_put_contents($file, (string) preg_replace_callback('/(s:5:"token";s:64:"[a-f0-9]+";s:4:"time";i:)(\d+)/', static fn (array $m): string => $m[1] . ((int) $m[2] - $seconds), (string) file_get_contents($file), -1, $count));
    T::check($count > 0, 'Tokens in der Sitzung gealtert');
};
// Angemeldet heißt: Der Mitgliederbereich antwortet. `LiveSite::login()` liefert die Cookie-Datei auch nach einer Ablehnung.
$signIn = static function (string $user, string $password) use ($site): ?string {
    $jar = $site->login($user, $password);

    return $jar !== null && $site->request('/member/security', $jar)['status'] === 200 ? $jar : null;
};
$count = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
/** Felder der Zwischenseite. */
$resubmit = static function (string $html): array {
    if (preg_match('~<form method="post" action="([^"]*)" data-cms-resubmit>(.*?)</form>~s', $html, $form) !== 1) {
        return ['action' => '', 'fields' => []];
    }
    preg_match_all('/<input type="hidden" name="([^"]*)" value="([^"]*)">/', $form[2], $m, PREG_SET_ORDER);
    $query = implode('&', array_map(static fn (array $f): string => rawurlencode(html_entity_decode($f[1], ENT_QUOTES)) . '=' . rawurlencode(html_entity_decode($f[2], ENT_QUOTES)), $m));
    parse_str($query, $fields);

    return ['action' => html_entity_decode($form[1]), 'fields' => $fields];
};
$security = static function (string $jar, array $post, string $csrf) use ($site, $text): string {
    $page = $site->request('/member/security', $jar)['body'];
    $token = preg_match('/name="action" value="' . $post['action'] . '">\s*<input type="hidden" name="csrf_token" value="([^"]+)"/', $page, $m) === 1 ? $m[1] : '';
    $site->request('/member/security', $jar, $post + ['csrf_token' => $token]);

    return $text($site->request('/member/security', $jar)['body']);
};

T::run('Abgelaufenes Formular: Editortext bleibt, nichts wird ohne Klick ausgeführt', static function () use ($site, $admin, $own, $age, $resubmit, $pdo, $count): void {
    $body = json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Zwei Stunden „Arbeit“ & <b>mehr</b>']]]], JSON_UNESCAPED_UNICODE);
    $post = ['csrf_token' => LiveSite::csrfToken($site->request('/admin/pages?action=edit', $admin)['body'], 'id="pageForm"'), 'action' => 'save', 'title' => 'Lange offen', 'slug' => 'lange-offen', 'status' => 'draft', 'content' => $body, 'pruefliste' => ['a', 'b' => ['c' => 'tief']]];
    $age($admin);

    $foreign = $site->request('/admin/pages', $admin, $post, ['Sec-Fetch-Site: cross-site', 'Sec-Fetch-Mode: navigate', 'Accept: text/html']);
    T::same(303, $foreign['status'], 'fremde Herkunft: wie bisher abgewiesen, keine Eingaben angezeigt');
    T::same(303, $site->request('/admin/pages', $admin, $post)['status'], 'ohne Herkunftsangabe ebenso');
    T::same(303, $site->request('/admin/pages', $admin, ['csrf_token' => 'falsch'] + $post, $own)['status'], 'kein echtes Token: ebenso');

    $page = $site->request('/admin/pages', $admin, $post, $own);
    $form = $resubmit($page['body']);
    T::same([200, '/admin/pages'], [$page['status'], $form['action']], 'Zwischenseite statt Verlust');
    T::check(str_contains($page['body'], 'Deine Eingaben sind noch da.'), 'erklärt, was geschehen ist');
    T::same(0, $count("SELECT COUNT(*) FROM cms_pages WHERE slug = 'lange-offen'"), 'noch nichts gespeichert');
    T::same([$body, ['a', 'b' => ['c' => 'tief']]], [$form['fields']['content'] ?? null, $form['fields']['pruefliste'] ?? null], 'alle Felder unverändert, auch versteckte und verschachtelte');
    T::check(($form['fields']['csrf_token'] ?? '') !== $post['csrf_token'], 'neues Token');

    unset($form['fields']['pruefliste']);
    $site->request($form['action'], $admin, $form['fields'], $own);
    T::check(str_contains((string) $pdo->query("SELECT content FROM cms_pages WHERE slug = 'lange-offen'")->fetchColumn(), 'Zwei Stunden'), 'zweites Absenden speichert den Text');
});

T::run('Abgelaufenes Formular: auch Seiten mit eigener Tokenprüfung und nach 20 weiteren Aufrufen', static function () use ($site, $admin, $own, $age, $resubmit): void {
    $table = LiveSite::csrfToken($site->request('/admin/site-tables?action=edit', $admin)['body'], 'id="tableForm"');
    for ($i = 0; $i < 20; $i++) {
        $site->request('/admin/site-tables', $admin);
    }
    $form = $resubmit($site->request('/admin/site-tables', $admin, ['csrf_token' => $table, 'action' => 'save', 'table_name' => 'Preise', 'rows_json' => '[["1 & 2"]]'], $own)['body']);
    T::same('[["1 & 2"]]', $form['fields']['rows_json'] ?? null, 'Tabelle: Zeilen bleiben erhalten');

    foreach (['/admin/roles' => [], '/admin/settings' => ['tab' => 'general'], '/admin/post-categories' => [], '/admin/post-tags' => [], '/admin/redirect-manager' => [], '/admin/not-found-monitor' => [],
        '/admin/user-settings' => [], '/admin/subscription-settings' => [], '/admin/multisites' => [], '/admin/plugin-assignment' => [], '/admin/updates' => [], '/admin/security-audit' => [], '/admin/error-report' => [],
        '/admin/settings?tab=security' => ['form' => 'password_policy'], '/admin/settings?tab=sso' => ['form' => 'sso_settings'], '/admin/settings?tab=feeds&section=rss' => [], '/admin/settings?tab=admin-menu' => ['scope' => 'global']] as $path => $extra) {
        $answer = $site->request($path, $admin, ['csrf_token' => str_repeat('a', 64), 'action' => 'save', 'freitext' => 'bleibt'] + $extra, $own);
        $form = $resubmit($answer['body']);
        T::same(['bleibt', $path], [$form['fields']['freitext'] ?? null, $form['action']], $path . ' bietet die Eingaben wieder an (' . $answer['status'] . ' ' . $answer['location'] . ')');
    }
});

T::run('Schon abgesendetes Formular: Doppelklick und Zurück-Taste führen nichts unbemerkt doppelt aus', static function () use ($site, $admin, $own, $resubmit, $count): void {
    $post = ['csrf_token' => LiveSite::csrfToken($site->request('/admin/pages?action=edit', $admin)['body'], 'id="pageForm"'), 'action' => 'save', 'title' => 'Doppelt', 'slug' => 'doppelt', 'status' => 'draft', 'content' => '{"blocks":[]}'];
    T::same(303, $site->request('/admin/pages', $admin, $post, $own)['status'], 'erster Klick speichert');
    $page = $site->request('/admin/pages', $admin, $post, $own)['body'];
    T::same(1, $count("SELECT COUNT(*) FROM cms_pages WHERE title = 'Doppelt'"), 'zweiter Klick legt keine zweite Seite an');
    T::check(str_contains($page, 'Formular schon abgesendet') && str_contains($page, 'ein zweites Mal') && !str_contains($page, 'noch nichts ausgeführt'), 'Zwischenseite sagt, dass es schon ausgeführt wurde');
    T::same('Doppelt', $resubmit($page)['fields']['title'] ?? null, 'Eingaben trotzdem noch da (Zurück-Taste, weitergeschrieben)');
});

T::run('Zwischenseite sendet in derselben Kodierung wie das Formular', static function () use ($site, $admin, $own): void {
    $file = tempnam(sys_get_temp_dir(), 'csv');
    $post = ['csrf_token' => str_repeat('a', 64), 'action' => 'save', 'table_name' => 'Groß', 'import' => new \CURLFile($file, 'text/csv', 'werte.csv')];
    $page = $site->request('/admin/site-tables', $admin, $post, $own)['body'];
    unlink($file);
    T::check(preg_match('/<form[^>]* data-cms-resubmit enctype="multipart\/form-data">/', $page) === 1, 'multipart bleibt multipart, sonst wüchse der Text bis zum Dreifachen über post_max_size');
    T::check(str_contains($page, 'Wähle sie danach neu aus.'), 'Hinweis auf die Datei');
});

T::run('Offene Formulare verlängern ihr Token', static function () use ($site, $admin, $age, $signIn): void {
    // Delegierte Rolle (eigene Inhalte, Zahlungen …): dieselbe Verlängerung wie für Admins, sonst nichts von diesem Endpunkt.
    $site->createUser('delegiert', 'Start-Passwort-2026!', 'editor');
    $site->grant('editor', 'blocks.reusable');
    $editor = (string) $signIn('delegiert', 'Start-Passwort-2026!');
    $token = LiveSite::csrfToken($site->request('/admin/reusable-blocks?action=edit', $editor)['body']);
    T::check($token !== '', 'delegierte Rolle öffnet ihre Seite');
    T::same(['success' => true, 'renewed' => 1], json_decode($site->request('/admin/admin-ui', $editor, ['action' => 'renew_tokens', 'tokens' => [$token]])['body'], true), 'delegierte Rolle: Token verlängert');
    T::same([303, 303], [min(303, $site->request('/admin/admin-ui?action=token', $editor)['status'] + 1), min(303, $site->request('/admin/admin-ui', $editor, ['action' => 'cache_clear'])['status'] + 1)], 'übrige Aktionen bleiben ihr verschlossen');

    $token = LiveSite::csrfToken($site->request('/admin/pages?action=edit', $admin)['body'], 'id="pageForm"');
    $age($admin, 3000);
    $renewed = json_decode($site->request('/admin/admin-ui', $admin, ['action' => 'renew_tokens', 'tokens' => [$token, 'unbekannt']])['body'], true);
    T::same(['success' => true, 'renewed' => 1], $renewed, 'gültiges Token verlängert, unbekanntes nicht');
    $age($admin, 3000);
    $saved = $site->request('/admin/pages', $admin, ['csrf_token' => $token, 'action' => 'save', 'title' => 'Verlängert', 'slug' => 'verlaengert', 'status' => 'draft', 'content' => '{"blocks":[]}']);
    T::check(str_contains($saved['location'], 'id='), 'nach insgesamt 100 Minuten gespeichert: ' . $saved['location']);
    $age($admin, 3700);
    $late = json_decode($site->request('/admin/admin-ui', $admin, ['action' => 'renew_tokens', 'tokens' => [LiveSite::csrfToken($site->request('/member/security', $admin)['body']) . 'x', $token]])['body'], true);
    T::same(0, $late['renewed'] ?? null, 'verbrauchte und abgelaufene Tokens bleiben ungültig');
});

T::run('Übertragung über post_max_size: Meldung nennt die Grenze', static function () use ($site, $admin, $own, $text): void {
    $big = ['csrf_token' => 'x', 'action' => 'save', 'content' => str_repeat('a', 9 * 1048576)];
    foreach (['/admin/pages', '/admin/site-tables', '/admin/settings'] as $path) {
        $answer = $site->request($path, $admin, $big, $own);
        T::same(413, $answer['status'], $path . ': 413');
        T::check(str_contains($text($answer['body']), '9 MB zu groß; dieser Server nimmt höchstens 8 MB an') && !str_contains($answer['body'], 'Sicherheitstoken'), $path . ': Größe und Grenze statt Sicherheitstoken');
    }
    $json = $site->request('/admin/post-editor-api', $admin, $big, ['X-Requested-With: XMLHttpRequest']);
    T::same([413, 'too_large'], [$json['status'], json_decode($json['body'], true)['code'] ?? null], 'Skriptanfrage (Autosave) erhält JSON');
});

T::run('Cron-Runner: mehrere Tests mit demselben Token', static function () use ($site, $admin): void {
    $page = $site->request('/admin/monitor-cron-status', $admin)['body'];
    $token = preg_match('/data-cron-runner-token="([a-f0-9]{64})"/', $page, $m) === 1 ? $m[1] : '';
    T::check($token !== '', 'Token auf der Seite gefunden');
    foreach ([1, 2] as $round) {
        T::check($site->request('/admin/monitor-cron-runner', $admin, ['csrf_token' => $token, 'action' => 'unbekannt'])['status'] !== 403, 'Anfrage ' . $round . ' nicht am Token abgewiesen');
    }
    T::same(403, $site->request('/admin/monitor-cron-runner', $admin, ['csrf_token' => ['x']])['status'], 'Feld als Liste: 403 statt Fehler');
});

T::run('Passwort mit Leerzeichen am Rand: jeder Weg zum Setzen, Anmeldung und Passwortabfrage', static function () use ($site, $signIn, $pdo, $security, $unlock, $admin): void {
    $wrong = 'Das aktuelle Passwort ist nicht korrekt.';
    foreach (['vorn' => ' Mein Satz 2026!', 'hinten' => 'Mein Satz 2026! ', 'Tabulator' => "Mein Satz 2026!\t"] as $where => $password) {
        $unlock();
        $name = 'pw' . strtolower(substr($where, 0, 3));
        $site->createUser($name, 'Start-Passwort-2026!');
        $jar = (string) $signIn($name, 'Start-Passwort-2026!');
        T::check(str_contains($security($jar, ['action' => 'password_change', 'current_password' => 'Start-Passwort-2026!', 'new_password' => $password, 'confirm_password' => $password], ''), 'Passwort erfolgreich geändert'), $where . ': im Mitgliederbereich geändert');
        $again = $signIn($name, $password);
        T::check($again !== null, $where . ': Anmeldung mit derselben Eingabe');
        T::check($again !== null && !str_contains($security($again, ['action' => 'sessions_revoke_all', 'current_password' => $password], ''), $wrong), $where . ': Passwortabfrage mit derselben Eingabe');
        T::same(null, $signIn($name, trim($password)), $where . ': gekürzt ist es ein anderes Passwort');
    }

    $unlock();
    $jar = $site->newJar();
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('register_require_terms', '0') ON DUPLICATE KEY UPDATE option_value = '0'");
    $form = $site->request('/cms-register', $jar)['body'];
    $site->request('/cms-register', $jar, ['csrf_token' => LiveSite::csrfToken($form), 'username' => 'registriert', 'email' => 'registriert@example.test', 'password' => 'Neu hier 2026! ', 'password2' => 'Neu hier 2026! ', 'terms' => '1']);
    $hash = (string) $pdo->query("SELECT password FROM cms_users WHERE username = 'registriert'")->fetchColumn();
    T::check(password_verify('Neu hier 2026! ', $hash), 'Registrierung speichert die Eingabe unverändert');

    $id = $site->createUser('reset', 'Start-Passwort-2026!');
    $token = str_repeat('ab', 32);
    $pdo->prepare('INSERT INTO cms_password_resets (email, token, expires_at, created_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())')->execute(['reset@example.test', hash('sha256', $token)]);
    $jar = $site->newJar();
    $form = $site->request('/cms-password-forgot?step=reset&token=' . $token, $jar)['body'];
    $done = $site->request('/cms-password-forgot', $jar, ['csrf_token' => LiveSite::csrfToken($form), 'forgot_password_action' => 'reset_password', 'reset_token' => $token, 'new_password' => ' Zurück 2026!', 'new_password2' => ' Zurück 2026!']);
    T::check(str_contains($done['location'], 'step=done') && $signIn('reset', ' Zurück 2026!') !== null, 'Zurücksetzen und anmelden');

    // Bestand: Konten, deren Passwort bis 4.4.5 gekürzt gespeichert wurde, behalten ihre gewohnte Eingabe.
    $unlock();
    $site->createUser('altbestand', 'Alt gekürzt 2026!');
    $jar = $signIn('altbestand', 'Alt gekürzt 2026! ');
    T::check($jar !== null, 'Bestand: Eingabe mit Leerzeichen meldet weiter an');
    T::check($jar !== null && !str_contains($security($jar, ['action' => 'sessions_revoke_all', 'current_password' => 'Alt gekürzt 2026! '], ''), $wrong), 'Bestand: Passwortabfrage ebenso');
    $unlock();
    $signIn('altbestand', 'falsch ');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'login'")->fetchColumn(), 'zweite Schreibweise zählt nicht als weiterer Versuch');
    $unlock();
    $jar = $site->newJar();
    $form = $site->request('/cms-login', $jar)['body'];
    T::check(str_contains($site->request('/cms-login', $jar, ['csrf_token' => LiveSite::csrfToken($form), 'username' => 'altbestand', 'password' => "x\0y"])['location'], 'login_error'), 'Nullbyte: abgewiesen statt Fehler');
});

$totpSecret = static function (string $html): string {
    return preg_match('~class="cms-mfa-secret">([A-Z2-7]+)<~', $html, $m) === 1 ? $m[1] : '';
};
$totpCode = static function (string $secret): string {
    $bits = '';
    foreach (str_split($secret) as $char) {
        $bits .= str_pad(decbin((int) strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $char)), 5, '0', STR_PAD_LEFT);
    }
    $key = implode('', array_map(static fn (string $byte): string => chr((int) bindec($byte)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
    $hash = hash_hmac('sha1', pack('J', intdiv(time(), 30)), $key, true);

    return str_pad((string) ((unpack('N', $hash, ord($hash[19]) & 15)[1] & 0x7FFFFFFF) % 1000000), 6, '0', STR_PAD_LEFT);
};
$message = static function (string $html) use ($text): string {
    preg_match_all('~<div class="cms-mfa-alert[^>]*>(.*?)</div>~s', $html, $m);

    return $text(implode(' ', $m[1]));
};

T::run('2FA einrichten: vertipptes Passwort oder falscher Code lässt den QR-Code gültig', static function () use ($site, $signIn, $unlock, $totpSecret, $totpCode, $message, $sessionFile, $pdo): void {
    $unlock();
    $id = $site->createUser('zweifa', 'Start-Passwort-2026!');
    $jar = (string) $signIn('zweifa', 'Start-Passwort-2026!');
    $page = $site->request('/mfa-setup', $jar)['body'];
    $secret = $totpSecret($page);
    foreach ([['falsch', '000000', 'Das aktuelle Passwort ist nicht korrekt.'], ['Start-Passwort-2026!', '000000', 'Ungültiger Code. Gib den aktuellen Code aus deiner App ein.']] as [$password, $code, $expected]) {
        $site->request('/mfa-setup', $jar, ['csrf_token' => LiveSite::csrfToken($page), 'current_password' => $password, 'totp_code' => $code]);
        $page = $site->request('/mfa-setup', $jar)['body'];
        T::check(str_contains($message($page), $expected), 'Meldung: ' . $expected);
        T::same($secret, $totpSecret($page), 'derselbe Schlüssel danach');
    }
    T::check(str_contains($page, 'data:image/svg+xml;base64,'), 'QR-Code dazu wieder angezeigt');

    // Nach zehn Minuten ein neuer Schlüssel, und die Seite sagt es.
    file_put_contents($sessionFile($jar), (string) preg_replace_callback('/(mfa_setup_at\|i:)(\d+)/', static fn (array $m): string => $m[1] . ((int) $m[2] - 700), (string) file_get_contents($sessionFile($jar))));
    $site->request('/mfa-setup', $jar, ['csrf_token' => LiveSite::csrfToken($page), 'current_password' => 'falsch', 'totp_code' => '000000']);
    $page = $site->request('/mfa-setup', $jar)['body'];
    T::check($totpSecret($page) !== $secret && str_contains($message($page), 'Der QR-Code ist neu.'), 'nach zehn Minuten neu, mit Hinweis');
    $secret = $totpSecret($page);

    // Eine andere Einrichtung (Sicherheitsseite, anderes Gerät) hat das hinterlegte Secret ersetzt: nicht das alte zeigen.
    $pdo->exec("DELETE FROM cms_user_meta WHERE meta_key = 'mfa_pending_secret' AND user_id = " . $id);
    T::check($totpSecret($site->request('/mfa-setup', $jar)['body']) !== $secret, 'ersetztes Secret: neu erzeugt');
    $page = $site->request('/mfa-setup', $jar)['body'];
    $code = $totpCode($totpSecret($page));
    $done = $site->request('/mfa-setup', $jar, ['csrf_token' => LiveSite::csrfToken($page), 'current_password' => 'Start-Passwort-2026!', 'totp_code' => $code]);
    T::check(str_contains($done['location'], '/member/security') && $site->pdo()->query("SELECT COUNT(*) FROM cms_user_meta WHERE meta_key = 'mfa_enabled' AND meta_value = '1' AND user_id = " . $id)->fetchColumn() == 1, '2FA danach aktiv: ' . $code);
    preg_match_all('/\b[A-Z0-9]{8}\b/', strip_tags($site->request('/member/security', $jar)['body']), $codes);

    // Backup-Code: eigenes Feld, das acht Zeichen mit Buchstaben annimmt.
    $login = $site->newJar();
    $form = $site->request('/cms-login', $login)['body'];
    $site->request('/cms-login', $login, ['csrf_token' => LiveSite::csrfToken($form), 'username' => 'zweifa', 'password' => 'Start-Passwort-2026!']);
    $challenge = $site->request('/mfa-challenge', $login)['body'];
    T::check(preg_match('/<input[^>]*id="cms-mfa-backup-code"[^>]*>/', $challenge, $field) === 1 && str_contains($field[0], 'maxlength="12"') && !str_contains($field[0], 'pattern'), 'Feld für den Backup-Code');
    T::check(($codes[0] ?? []) !== [], 'Backup-Codes nach der Einrichtung angezeigt');
    $site->request('/mfa-challenge', $login, ['csrf_token' => LiveSite::csrfToken($challenge, 'cms-mfa-backup'), 'totp_code' => $codes[0][0] ?? '']);
    T::same(200, $site->request('/member/security', $login)['status'], 'Anmeldung mit Backup-Code');
    $pdo->exec("DELETE FROM cms_user_meta WHERE meta_key = 'mfa_backup_codes' AND user_id = " . $id);
});

T::run('Offene Reset-Links enden mit Passwortänderung und „Überall abmelden“', static function () use ($site, $signIn, $pdo, $security, $count): void {
    $id = $site->createUser('links', 'Start-Passwort-2026!');
    $offer = static fn () => $pdo->exec("INSERT INTO cms_password_resets (email, token, expires_at, created_at) VALUES ('links@example.test', SHA2(RAND(), 256), DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW()), ('andere@example.test', SHA2(RAND(), 256), DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())");
    $open = static fn (): int => $count("SELECT COUNT(*) FROM cms_password_resets WHERE email = 'links@example.test'");
    $jar = (string) $signIn('links', 'Start-Passwort-2026!');
    $offer();
    $security($jar, ['action' => 'sessions_revoke_all', 'current_password' => 'Start-Passwort-2026!'], '');
    T::same(0, $open(), '„Überall abmelden“ verwirft den Link');
    // Bestand: Die Tabelle kann eine andere Kollation haben als die Benutzertabelle (Umzug, ältere Installation).
    $pdo->exec('ALTER TABLE cms_password_resets CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
    $pdo->exec('ALTER TABLE cms_users MODIFY email VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
    $offer();
    $security($jar, ['action' => 'password_change', 'current_password' => 'Start-Passwort-2026!', 'new_password' => 'Zweites-Passwort-2026!', 'confirm_password' => 'Zweites-Passwort-2026!'], '');
    T::same(0, $open(), 'Passwortänderung im Mitgliederbereich ebenso');
    $offer();
    $site->runPhp('\CMS\Services\UserService::getInstance()->updateUser(' . $id . ', ["password" => "Drittes-Passwort-2026!"]);');
    T::same([0, 3], [$open(), $count("SELECT COUNT(*) FROM cms_password_resets WHERE email = 'andere@example.test'")], 'Verwaltung ebenso; Links anderer Konten bleiben');
});

T::run('„Angemeldet bleiben“ übersteht Passwortabfrage und Rollenwechsel', static function () use ($site, $pdo, $unlock): void {
    $unlock();
    $id = $site->createUser('bleibt', 'Start-Passwort-2026!');
    $lifetime = static function (array $answer): ?int {
        $cookies = preg_grep('/^PHPSESSID=/', $answer['headers']['set-cookie'] ?? []) ?: [];

        return $cookies === [] ? null : (preg_match('/Max-Age=(\d+)/i', (string) end($cookies), $m) === 1 ? (int) $m[1] : 0);
    };
    foreach (['1' => true, '' => false] as $remember => $expected) {
        $jar = $site->newJar();
        $form = $site->request('/cms-login', $jar)['body'];
        $site->request('/cms-login', $jar, ['csrf_token' => LiveSite::csrfToken($form), 'username' => 'bleibt', 'password' => 'Start-Passwort-2026!'] + ($expected ? ['remember' => '1'] : []));
        $page = $site->request('/member/security', $jar)['body'];
        $answer = $site->request('/member/security', $jar, ['csrf_token' => LiveSite::csrfToken($page, 'value="sessions_revoke_all"'), 'action' => 'sessions_revoke_all', 'current_password' => 'Start-Passwort-2026!']);
        $after = $lifetime($answer);
        T::check($expected ? $after > 2500000 && $after <= 2592000 : $after === 0, ($expected ? 'mit' : 'ohne') . ' Merken nach „Überall abmelden“: ' . T::export($after));
        if ($expected) {
            $pdo->exec("UPDATE cms_users SET role = 'admin' WHERE id = " . $id);
            $after = $lifetime($site->request('/member/security', $jar));
            T::check($after !== null && $after > 28000 && $after <= 28800, 'Rollenwechsel zum Admin: Dauer der neuen Rolle, ' . T::export($after));
            $pdo->exec("UPDATE cms_users SET role = 'member' WHERE id = " . $id);
        }
    }
});

T::run('Profil: Fehler heißt nichts geändert, abgelaufenes Token behält die Eingaben', static function () use ($site, $signIn, $pdo, $unlock, $age, $own, $resubmit): void {
    $unlock();
    $id = $site->createUser('greta', 'Start-Passwort-2026!');
    $jar = (string) $signIn('greta', 'Start-Passwort-2026!');
    $save = static function (array $post) use ($site, $jar): string {
        $token = LiveSite::csrfToken($site->request('/member/profile', $jar)['body'], 'value="profile_save"');
        $site->request('/member/profile', $jar, $post + ['csrf_token' => $token, 'action' => 'profile_save', 'current_password' => 'Start-Passwort-2026!']);

        return $site->request('/member/profile', $jar)['body'];
    };
    $page = '';
    for ($i = 1; $i <= 6; $i++) {
        $page = $save(['username' => 'greta_' . $i, 'email' => 'greta' . $i . '@example.test', 'display_name' => 'Anzeige ' . $i]);
    }
    T::check(str_contains($page, 'Zu viele Änderungsanfragen.'), 'sechste Adressänderung abgelehnt');
    T::same(['greta_5', 'Anzeige 5'], array_values($pdo->query('SELECT username, display_name FROM cms_users WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC)), 'Benutzername und Anzeigename unverändert');

    $token = LiveSite::csrfToken($site->request('/member/profile', $jar)['body'], 'value="profile_save"');
    $age($jar);
    $site->request('/member/profile', $jar, ['csrf_token' => $token, 'action' => 'profile_save', 'username' => 'greta_5', 'email' => 'greta@example.test', 'display_name' => 'Lange getippt'], $own);
    $page = $site->request('/member/profile', $jar)['body'];
    T::check(str_contains($page, 'value="Lange getippt"') && str_contains($page, 'Deine Eingaben stehen noch im Formular'), 'Eingaben stehen wieder im Formular');
    T::same('Anzeige 5', $pdo->query('SELECT display_name FROM cms_users WHERE id = ' . $id)->fetchColumn(), 'noch nicht gespeichert');
    // Eine andere Website darf das Formular nicht vorbelegen.
    foreach (['Sec-Fetch-Site: cross-site', 'Sec-Fetch-Site: same-site', 'Origin: https://fremd.example.test'] as $header) {
        $site->request('/member/profile', $jar, ['csrf_token' => str_repeat('a', 64), 'action' => 'profile_save', 'display_name' => 'Untergeschoben'], [$header]);
        T::check(!str_contains($site->request('/member/profile', $jar)['body'], 'Untergeschoben'), 'fremde Herkunft füllt nichts vor: ' . $header);
    }
    $save(['username' => 'greta_5', 'email' => 'greta@example.test', 'display_name' => 'Lange getippt']);
    T::same('Lange getippt', $pdo->query('SELECT display_name FROM cms_users WHERE id = ' . $id)->fetchColumn(), 'zweites Absenden speichert');

    $token = LiveSite::csrfToken($site->request('/member/messages', $jar)['body'], 'value="message_send"');
    $age($jar);
    $page = $site->request('/en/member/messages', $jar, ['csrf_token' => $token, 'action' => 'message_send', 'recipient' => 'admin', 'subject' => 'Frage', 'body' => "Erste Zeile\nzweite"], $own)['body'];
    $form = $resubmit($page);
    T::same("Erste Zeile\nzweite", $form['fields']['body'] ?? null, 'Nachricht: Text bleibt erhalten');
    T::check(str_contains($page, 'Your input is still here.'), 'Zwischenseite unter /en/ englisch');
    $site->request('/member/messages', $jar, $form['fields'], $own);
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_messages WHERE subject = 'Frage'")->fetchColumn(), 'zweites Absenden verschickt sie');
});

T::run('Forum: Ablehnung nennt ihren Grund (Browser)', static function () use ($site, $admin): void {
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    $probe = $node !== '' ? trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) : '';
    if ($probe !== 'ok') {
        T::info('Browser-Prüfung übersprungen: node und Playwright (mit Chromium) nötig');

        return;
    }
    $lines = [];
    exec(implode(' ', array_map('escapeshellarg', [$node, dirname(__DIR__) . '/anmeldung-browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD,
        dirname(__DIR__, 3) . '/CMS/assets/js/community/community.js', trim((string) shell_exec(escapeshellarg(PHP_BINARY) . " -r 'echo session_save_path() ?: sys_get_temp_dir();'"))])) . ' 2>&1', $lines, $code);
    foreach ($lines as $line) {
        if (preg_match('/^(ok|FEHLER) (.*)$/u', $line, $m) === 1) {
            T::check($m[1] === 'ok', 'Browser: ' . $m[2]);
        }
    }
    T::same(0, $code, 'Browserlauf beendet: ' . implode(' | ', array_slice($lines, -3)));
    T::same(1, (int) $site->pdo()->query("SELECT COUNT(*) FROM cms_posts WHERE title = 'Im Browser' AND content LIKE '%Getippter Absatz%'")->fetchColumn(), 'Browser: Beitrag samt Editortext gespeichert');
});

T::run('Konten mit Firmenanmeldung: kein lokales Passwort neben dem Verzeichnis', static function () use ($site, $signIn, $pdo, $security, $unlock, $count, $text): void {
    if (!extension_loaded('ldap')) {
        T::info('ohne PHP-Erweiterung ldap übersprungen');

        return;
    }
    $unlock();
    foreach (['firma' => 'editor', 'firmenchef' => 'admin'] as $name => $role) {
        $pdo->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (" . $site->createUser($name, 'Unbekannt-Zufall-2026!', $role) . ", 'ldap_dn', 'uid={$name},dc=example,dc=test')");
    }
    $request = static function (string $email) use ($site, $text): string {
        $jar = $site->newJar();
        $form = $site->request('/cms-password-forgot', $jar)['body'];
        $site->request('/cms-password-forgot', $jar, ['csrf_token' => LiveSite::csrfToken($form), 'email' => $email]);

        return preg_match('/Falls ein Konto[^.]*\./u', $text($site->request('/cms-password-forgot', $jar)['body']), $m) === 1 ? $m[0] : '';
    };
    $open = static fn (string $name): int => $count("SELECT COUNT(*) FROM cms_password_resets WHERE email = '{$name}@example.test'");
    $request('firma@example.test');
    T::same(1, $open('firma'), 'LDAP nicht eingerichtet: Reset wie bei jedem Konto');
    $pdo->exec('DELETE FROM cms_password_resets');

    // Halb eingerichtet (ohne LDAP_BASE_DN) kann sich niemand am Verzeichnis anmelden: Dann muss der lokale Weg offen bleiben.
    $config = $site->dir . '/config/app.php';
    $before = (string) file_get_contents($config);
    file_put_contents($config, (string) preg_replace('/^declare\(strict_types=1\);$/m', '$0' . "\ndefine('LDAP_HOST', '127.0.0.1'); define('LDAP_BASE_DN', '');", $before, 1));
    $firma = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'firma'")->fetchColumn();
    T::same('[true,false]', $site->runPhp('echo json_encode([\CMS\Auth\AuthManager::instance()->isLdapEnabled(), \CMS\Auth\AuthManager::instance()->isDirectoryManaged(' . $firma . ')]);'), 'ohne LDAP_BASE_DN: Passwort bleibt lokal');

    // Verzeichnis eingerichtet, aber nicht erreichbar (geschlossener Port).
    $constants = ['LDAP_HOST' => '127.0.0.1', 'LDAP_PORT' => 9, 'LDAP_BASE_DN' => 'dc=example,dc=test', 'LDAP_USERNAME' => 'cn=admin,dc=example,dc=test', 'LDAP_PASSWORD' => 'x', 'LDAP_USE_SSL' => false, 'LDAP_USE_TLS' => false, 'LDAP_TIMEOUT' => 1];
    file_put_contents($config, (string) preg_replace('/^declare\(strict_types=1\);$/m', '$0' . "
foreach (" . var_export($constants, true) . ' as $ldapName => $ldapValue) { define($ldapName, $ldapValue); }', $before, 1));
    sleep(3); // OPcache des Servers prüft Dateien alle zwei Sekunden

    $answer = $request('firma@example.test');
    T::same([$request('niemand@example.test'), 0], [$answer, $open('firma')], 'kein Reset-Link, dieselbe Antwort wie bei unbekannter Adresse');
    $request('firmenchef@example.test');
    T::same(1, $open('firmenchef'), 'Admin behält den lokalen Notfallzugang');

    $token = str_repeat('cd', 32);
    $pdo->exec("INSERT INTO cms_password_resets (email, token, expires_at, created_at) VALUES ('firma@example.test', '" . hash('sha256', $token) . "', DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())");
    $jar = $site->newJar();
    $form = $site->request('/cms-password-forgot?step=reset&token=' . $token, $jar)['body'];
    $answer = $site->request('/cms-password-forgot', $jar, ['csrf_token' => LiveSite::csrfToken($form), 'forgot_password_action' => 'reset_password', 'reset_token' => $token, 'new_password' => 'Lokal-Passwort-2026!', 'new_password2' => 'Lokal-Passwort-2026!']);
    $page = $text($site->request($answer['location'], $jar)['body']);
    // Die Seite steht im Bericht: Schlägt die Prüfung einmal fehl, soll die tatsächliche Meldung erkennbar sein.
    T::check(str_contains($page, 'verwaltet dein Unternehmen'), 'älterer Link: abgewiesen mit Grund', $answer['status'] . ' ' . $answer['location'] . ': ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($page))), 0, 1200));
    T::check(password_verify('Unbekannt-Zufall-2026!', (string) $pdo->query("SELECT password FROM cms_users WHERE username = 'firma'")->fetchColumn()), 'Passwort unverändert');

    $jar = (string) $signIn('firma', 'Unbekannt-Zufall-2026!');
    $page = $security($jar, ['action' => 'sessions_revoke_all', 'current_password' => 'Verzeichnis-Passwort'], '');
    T::check(str_contains($page, 'gerade nicht erreichbar'), 'Verzeichnis weg: eigene Meldung bei der Passwortabfrage');
    T::same(0, $count("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'reauth'"), 'und kein Fehlversuch');
    T::check(str_contains($page, 'Das Passwort dieses Kontos verwaltet dein Unternehmen.') && str_contains($page, 'Gib das Passwort deines Firmenkontos ein.'), 'Sicherheitsseite erklärt es');
    T::check(!str_contains($site->request('/member/security', $jar)['body'], 'value="password_change"'), 'kein Formular zum Ändern');
    $direct = $site->runPhp('echo json_encode(\CMS\Services\MemberService::getInstance()->changePassword(' . (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'firma'")->fetchColumn() . ', "Unbekannt-Zufall-2026!", "Lokal-Passwort-2026!", "Lokal-Passwort-2026!"), JSON_UNESCAPED_UNICODE);');
    T::check(str_contains($direct, 'verwaltet dein Unternehmen'), 'Passwortänderung auch direkt abgewiesen');

    $cli = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($site->dir . '/cli.php') . ' user:reset-password --user=firma --send-link --json --yes --allow-root 2>&1');
    T::check(str_contains($cli, 'directory_account'), 'Konsole lehnt --send-link ab: ' . substr($cli, 0, 600));

    // Höchstalter erreicht: abweisen statt in eine Passwortänderung führen, die es für das Konto nicht gibt.
    $pdo->exec("UPDATE cms_users SET password_changed_at = NOW() - INTERVAL 100 DAY WHERE username IN ('firma', 'firmenchef')");
    $site->runPhp('\CMS\Services\SettingsService::getInstance()->set("password_policy", "max_age_days", 90);');
    $jar = $site->newJar();
    $form = $site->request('/cms-login', $jar)['body'];
    $answer = $site->request('/cms-login', $jar, ['csrf_token' => LiveSite::csrfToken($form), 'username' => 'firma', 'password' => 'Unbekannt-Zufall-2026!']);
    T::check(str_contains($text($site->request($answer['location'], $jar)['body']), 'verwaltet dein Unternehmen'), 'abgelaufenes lokales Passwort: Hinweis auf das Firmenkonto');
    T::check(($site->request('/member/dashboard', $site->login('firmenchef', 'Unbekannt-Zufall-2026!')))['status'] === 303, 'Admin wird wie bisher zur Passwortänderung geführt');
    file_put_contents($config, $before);
});

// Der Größentest überschreitet die Grenze absichtlich, und die Konsole protokolliert ihren abgelehnten Befehl.
$errors = preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: [];
T::same('', trim(implode("\n", preg_grep('/POST Content-Length of \d+ bytes exceeds the limit|"code":"directory_account"/', $errors, PREG_GREP_INVERT) ?: [])), 'Protokolle ohne unerwartete Fehler');
