<?php
/** Ende der Ansicht: Knopf, Ablauf, fremde Abmeldung, gesperrter Admin, Protokollfehler (T454-56, T454-58, T454-59, S452-25 bis S452-28). */

declare(strict_types=1);

/** @var Ansicht $a */

T::run('T454-58: Ende über den Knopf, mit neuer Sitzungsnummer und sauberem Register', static function () use ($a): void {
    $vorher = $a->sitzungsnummer();
    $register = (int) $a->wert('SELECT COUNT(*) FROM cms_sessions WHERE user_id = 1');
    $id = $a->laufend();
    T::same(403, $a->site->request('/view-as/end', $a->admin, ['view_as_token' => str_repeat('0', 64)])['status'], 'falsches Token beendet nichts');
    T::same(403, $a->holen('/view-as/end')['status'], 'GET beendet nichts');
    T::same(null, $a->ansicht($id)['ended_at'], 'Ansicht läuft noch');
    $token = $a->endToken();
    $antwort = $a->beenden();
    T::same([303, '/admin/users'], [$antwort['status'], (string) parse_url($antwort['location'], PHP_URL_PATH)], 'zurück in die Benutzerverwaltung');
    T::same('ended', $a->ansicht($id)['end_reason'], 'Ende im Protokoll');
    T::check($a->sitzungsnummer() !== '' && $a->sitzungsnummer() !== $vorher, 'neue Sitzungsnummer');
    T::same($register, (int) $a->wert('SELECT COUNT(*) FROM cms_sessions WHERE user_id = 1'), 'alte Nummer ist aus dem Register, neue steht drin');
    T::same(200, $a->holen('/admin/users')['status'], 'richtiges Konto');
    T::same(303, $a->site->request('/view-as/end', $a->admin, ['view_as_token' => $token])['status'], 'zweites Absenden schadet nicht');
    T::same(1, (int) $a->wert("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'view_as_ended' AND metadata LIKE ?", ['%"view_id":' . $id . ',%']), 'Ende im Audit-Log');
});

T::run('Nachzügler mit der alten Sitzungsnummer melden nicht ab und dürfen nichts', static function () use ($a): void {
    $a->laufend();
    $alt = 'Cookie: PHPSESSID=' . $a->sitzungsnummer();
    $a->beenden();
    $cookie = static fn (array $antwort): bool => str_contains(implode("\n", $antwort['headers']['set-cookie'] ?? []), 'PHPSESSID=');
    foreach ([['/media-file?path=x.png', null, []], ['/uploads/fehlt.png', null, ['Sec-Fetch-Dest: image']], ['/admin/admin-ui', ['action' => 'renew_tokens'], ['Sec-Fetch-Dest: empty']],
        ['/admin/users', null, ['X-Requested-With: XMLHttpRequest']], ['/member/messages', null, ['Sec-Fetch-Dest: empty']]] as [$weg, $felder, $kopf]) {
        $antwort = $a->site->request($weg, null, $felder, [$alt, ...$kopf]);
        T::same([false, true], [$cookie($antwort), in_array($antwort['status'], [302, 404], true)], "{$weg}: kein neues Cookie, kein Zugriff");
    }
    foreach (['/admin/users', '/cms-login'] as $weg) {
        T::check($cookie($a->site->request($weg, null, null, [$alt, 'Sec-Fetch-Dest: document'])), "{$weg} als Seite: neue Sitzung wie bisher");
    }
    T::same(200, $a->holen('/admin/users')['status'], 'Admin bleibt angemeldet');
});

T::run('T454-59: Nach 15 Minuten ist Schluss, und ein altes Formular löst nichts aus', static function () use ($a): void {
    // Fremde Uhr: Ablauf in der Sitzung und in der Datenbank zurückstellen.
    $ablaufen = static function () use ($a): void {
        $datei = (string) ini_get('session.save_path');
        $datei = ($datei !== '' ? rtrim(substr((string) strrchr(';' . $datei, ';'), 1), '/') : sys_get_temp_dir()) . '/sess_' . $a->sitzungsnummer();
        $inhalt = (string) file_get_contents($datei);
        $neu = (string) preg_replace_callback('/(s:5:"until";i:)(\d+)/', static fn (array $m): string => $m[1] . ((int) $m[2] - 901), $inhalt);
        T::check($neu !== $inhalt, 'Ablauf zurückgestellt');
        file_put_contents($datei, $neu);
    };
    $id = $a->laufend();
    $token = $a->endToken();
    $ablaufen();
    $antwort = $a->holen('/admin/users');
    T::same([200, 'expired'], [$antwort['status'], $a->ansicht($id)['end_reason']], 'GET: weiter mit dem eigenen Konto');

    $seiten = (int) $a->wert('SELECT COUNT(*) FROM cms_users');
    $id = $a->laufend();
    $ablaufen();
    $antwort = $a->site->request('/admin/users', $a->admin, ['action' => 'delete', 'id' => (string) $a->mitglied, 'csrf_token' => 'x']);
    T::same(403, $antwort['status'], 'POST nach dem Ablauf abgelehnt');
    T::check(str_contains($antwort['body'], 'nach 15 Minuten beendet'), 'Seite nennt den Grund');
    T::same([$seiten, 'expired'], [(int) $a->wert('SELECT COUNT(*) FROM cms_users'), $a->ansicht($id)['end_reason']], 'nichts ausgeführt');

    $id = $a->laufend();
    $token = $a->endToken();
    $ablaufen();
    T::same(303, $a->site->request('/view-as/end', $a->admin, ['view_as_token' => $token])['status'], 'Knopf nach dem Ablauf führt trotzdem zurück');
});

T::run('Verlassene Ansicht: der tägliche Cron schließt sie', static function () use ($a): void {
    $id = $a->einfuegen('view_as_sessions', ['admin_id' => 1, 'admin_name' => 'Admin', 'target_id' => $a->mitglied, 'reason' => 'verlassen', 'started_at' => '2026-01-01 10:00:00', 'expires_at' => '2026-01-01 10:15:00']);
    $a->php('CMS\Services\FeatureHooks\PrivacyHooks::register(); CMS\Hooks::doAction("cms_cron_daily"); melde(true);');
    T::same(['2026-01-01 10:15:00', 'expired'], [$a->ansicht($id)['ended_at'], $a->ansicht($id)['end_reason']], 'mit dem Ablauf als Ende');
});

T::run('T454-58: Abgemeldet oder gesperrt in einem anderen Tab', static function () use ($a): void {
    $id = $a->laufend();
    $a->php('melde(CMS\Auth::instance()->revokeAllSessions(1));');
    $antwort = $a->holen('/member/dashboard');
    T::check($antwort['status'] === 302 && str_contains($antwort['location'], 'login'), 'beendete Sitzung: Anmeldung verlangt', $antwort['status'] . ' ' . $antwort['location']);
    T::same('session', $a->ansicht($id)['end_reason'], 'Ansicht endet mit');
    $a->anmelden();

    $zweiter = (int) $a->wert("SELECT id FROM cms_users WHERE username = 'sperre'") ?: $a->site->createUser('sperre', LiveSite::ADMIN_PASSWORD, 'admin');
    $jar = (string) $a->site->login('sperre', LiveSite::ADMIN_PASSWORD);
    $id = $a->laufend($jar);
    T::same($zweiter, (int) $a->ansicht($id)['admin_id'], 'Ansicht des zweiten Admins');
    $a->pdo->exec("UPDATE cms_users SET status = 'inactive' WHERE id = " . $zweiter);
    $antwort = $a->holen('/member/dashboard', $jar);
    T::check($antwort['status'] === 302 && str_contains($antwort['location'], 'login'), 'gesperrter Admin: Anmeldung verlangt', $antwort['status'] . ' ' . $antwort['location']);
    T::same('session', $a->ansicht($id)['end_reason'], 'seine Ansicht endet');
});

T::run('Funktion oder Recht während der Ansicht entzogen', static function () use ($a): void {
    $id = $a->laufend();
    $a->option('view_as_enabled', '0');
    T::same([200, 'disabled'], [$a->holen('/admin/users')['status'], $a->ansicht($id)['end_reason']], 'ausgeschaltet');
    $a->option('view_as_enabled', '1');
    // Administratoren haben immer alle Rechte; entziehen lässt sich nur die Rolle.
    $a->pdo->exec("UPDATE cms_users SET status = 'active' WHERE username = 'sperre'");
    $jar = (string) $a->site->login('sperre', LiveSite::ADMIN_PASSWORD);
    $id = $a->laufend($jar);
    $a->pdo->exec("UPDATE cms_users SET role = 'editor' WHERE username = 'sperre'");
    T::check($a->holen('/admin/users', $jar)['status'] !== 200, 'Rolle entzogen: keine Verwaltung');
    T::check(in_array($a->ansicht($id)['end_reason'], ['rights', 'session'], true), 'Rolle entzogen: Ansicht beendet', (string) $a->ansicht($id)['end_reason']);
});

T::run('T454-56: Ohne Protokoll keine Seite', static function () use ($a): void {
    $id = $a->laufend();
    $token = $a->endToken();
    $a->pdo->exec('RENAME TABLE cms_view_as_requests TO cms_view_as_requests_weg');
    foreach (['/', '/member/dashboard', '/admin/users', '/search?q=test'] as $weg) {
        $antwort = $a->holen($weg);
        T::same(503, $antwort['status'], $weg . ': 503');
        // Der Balken mit „Ansicht beenden“ nennt das Konto, das der Admin selbst gewählt hat; sonst steht dort nichts.
        $ohneBalken = (string) preg_replace('#<body>\K<style.+?</style><section id="cms-view-as".+?</section><script.+?</script>#s', '', $antwort['body']);
        T::check(!str_contains($ohneBalken, 'Erika') && str_contains($ohneBalken, 'nicht protokollieren') && strlen($ohneBalken) < 3000, $weg . ': nichts von der Seite');
    }
    T::same(303, $a->site->request('/view-as/end', $a->admin, ['view_as_token' => $token])['status'], 'Beenden geht trotzdem');
    $a->pdo->exec('RENAME TABLE cms_view_as_requests_weg TO cms_view_as_requests');
    T::same([200, 'ended'], [$a->holen('/admin/users')['status'], $a->ansicht($id)['end_reason']], 'richtiges Konto');
});

T::run('Vor dem Datenbank-Update bleibt die Website erreichbar', static function () use ($a): void {
    $a->pdo->exec('RENAME TABLE cms_view_as_requests TO cms_x_requests, cms_view_as_sessions TO cms_x_sessions');
    // Was es an Tabellen gibt, merkt sich der Core in einer Datei; ein Update leert sie.
    $vergessen = static fn () => array_map(unlink(...), glob($a->site->dir . '/cache/db_runtime_exists_*') ?: []);
    $vergessen();
    foreach (['/', '/admin/users', '/member/dashboard'] as $weg) {
        T::same(200, $a->holen($weg)['status'], $weg);
    }
    T::check($a->starten()['status'] < 500, 'Start ohne Tabellen: kein Fehler 500');
    T::same(303, $a->site->request('/view-as/end', $a->admin, ['view_as_token' => 'x'])['status'], 'Beenden ohne Ansicht: nur der Weg zurück');
    $a->pdo->exec('RENAME TABLE cms_x_requests TO cms_view_as_requests, cms_x_sessions TO cms_view_as_sessions');
    $vergessen();
});
