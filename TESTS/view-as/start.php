<?php
/** Start: wer, mit welchem Grund, welches Konto (T454-50, T454-51, S452-20 bis S452-24). */

declare(strict_types=1);

/** @var Ansicht $a */

T::run('T454-50: Kein Start ohne Schalter, Recht, Grund, Passwort und POST', static function () use ($a): void {
    $anzahl = static fn (): int => (int) $a->wert('SELECT COUNT(*) FROM cms_view_as_sessions');
    $vorher = $anzahl();
    $kein = static function (array $antwort, string $text, string $was) use ($a, $anzahl, $vorher): void {
        $folge = $antwort['location'] !== '' ? $a->holen((string) preg_replace('#^https?://[^/]+#', '', $antwort['location']))['body'] : $antwort['body'];
        T::check($antwort['location'] !== '/' && $anzahl() === $vorher, $was . ': nichts gestartet');
        T::check(str_contains(html_entity_decode($folge, ENT_QUOTES), $text), $was . ': Meldung', $text);
        T::same(200, $a->holen('/admin/users')['status'], $was . ': weiter mit dem eigenen Konto');
    };
    $kein($a->starten(['view_as_reason' => '']), 'Nenne einen Grund mit 10 bis 500 Zeichen.', 'ohne Grund');
    $kein($a->starten(['view_as_reason' => "  \t zu kurz   \n"]), 'Nenne einen Grund mit 10 bis 500 Zeichen.', 'Grund zu kurz');
    $kein($a->starten(['view_as_reason' => str_repeat('ä', 501)]), 'Nenne einen Grund mit 10 bis 500 Zeichen.', 'Grund zu lang');
    $kein($a->starten(['view_as_password' => '']), 'Passwort', 'ohne Passwort');
    $kein($a->starten(['view_as_password' => 'Falsch-2026!x']), 'Passwort', 'falsches Passwort');
    $kein($a->starten(['view_as_password' => Ansicht::PASSWORT]), 'Passwort', 'Passwort des Mitglieds');
    $kein($a->starten(['csrf_token' => 'falsch']), 'Sicherheitstoken', 'ohne gültiges Token');
    $a->holen('/admin/users?action=view_as&id=' . $a->mitglied . '&view_as_reason=' . rawurlencode(Ansicht::GRUND));
    T::same($vorher, $anzahl(), 'GET startet nichts');

    $a->option('view_as_enabled', '0');
    $kein($a->starten(), 'ausgeschaltet', 'Funktion ausgeschaltet');
    $a->option('view_as_enabled', '1');
});

T::run('Redaktion mit Recht, aber ohne Rolle „admin“, kann nicht starten', static function () use ($a): void {
    $a->site->createUser('redaktion', Ansicht::PASSWORT, 'editor');
    $a->site->grant('editor', 'users.view_as');
    $a->site->grant('editor', 'manage_users');
    $jar = (string) $a->site->login('redaktion', Ansicht::PASSWORT);
    $vorher = (int) $a->wert('SELECT COUNT(*) FROM cms_view_as_sessions');
    $a->starten(['view_as_password' => Ansicht::PASSWORT], $jar);
    T::same($vorher, (int) $a->wert('SELECT COUNT(*) FROM cms_view_as_sessions'), 'nichts gestartet');
    $a->site->grant('editor', 'users.view_as', false);
});

T::run('Start: Protokoll mit Name, Grund und 15 Minuten, danach das fremde Konto', static function () use ($a): void {
    $antwort = $a->starten(['view_as_reason' => "  Mitglied   meldet\nleere Seite \u{200B} "]);
    T::same(303, $antwort['status'], 'Weiterleitung mit 303');
    $zeile = $a->pdo->query('SELECT * FROM cms_view_as_sessions ORDER BY id DESC LIMIT 1')->fetch();
    T::same([1, $a->mitglied, 'Mitglied meldet leere Seite', null, ''], [(int) $zeile['admin_id'], (int) $zeile['target_id'], $zeile['reason'], $zeile['ended_at'], $zeile['end_reason']], 'Zeile im Protokoll');
    T::check($zeile['admin_name'] !== '', 'Name des Admins festgehalten');
    T::same(900, strtotime($zeile['expires_at']) - strtotime($zeile['started_at']), '15 Minuten');
    T::same(1, (int) $a->wert("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'view_as_started' AND metadata LIKE ?", ['%"view_id":' . $zeile['id'] . ',%']), 'Start im Audit-Log');
    $seite = $a->holen('/member/dashboard');
    T::check($seite['status'] === 200 && str_contains($seite['body'], 'Erika') && !str_contains($seite['body'], 'href="/admin'), 'Dashboard des Mitglieds, kein Weg in die Verwaltung');
    T::same([], $seite['headers']['set-cookie'] ?? [], 'kein Cookie gesetzt');
    T::check(str_contains(implode(' ', $seite['headers']['cache-control'] ?? []), 'no-store'), 'nirgends speichern');
    T::same('no-referrer', $seite['headers']['referrer-policy'][0] ?? '', 'Adresse geht nicht weiter');
    T::check((int) $a->wert('SELECT COUNT(*) FROM cms_sessions WHERE user_id = ?', [$a->mitglied]) === 0, 'kein Eintrag im Sitzungsregister des Mitglieds');
    $a->beenden();
});

T::run('T454-51: Konto mit mehr Rechten, unbekanntem Recht oder anderem Zustand lässt sich nicht ansehen', static function () use ($a): void {
    $grund = static fn (int $id): string => (string) $a->php('melde(CMS\Services\ViewAs\ViewAsPolicy::targetRefusal(' . $id . ', 1));');
    T::same('', $grund($a->mitglied), 'einfaches Mitglied');
    T::same('missing', $grund(999999), 'unbekannt');
    T::same('self', $a->php('melde(CMS\Services\ViewAs\ViewAsPolicy::targetRefusal(' . $a->mitglied . ', ' . $a->mitglied . '));'), 'eigenes Konto');
    foreach (['editor', 'author', 'moderator'] as $rolle) {
        T::same('rights', $grund($a->site->createUser('konto' . $rolle, Ansicht::PASSWORT, $rolle)), $rolle);
    }
    T::same('admin', $grund($a->site->createUser('zweiter', LiveSite::ADMIN_PASSWORD, 'admin')), 'anderer Administrator');
    foreach (['comments.moderate', 'plugin.geheim'] as $recht) {
        $a->site->grant('member', $recht);
        T::same('rights', $grund($a->mitglied), 'zusätzliches Recht ' . $recht);
        $a->site->grant('member', $recht, false);
    }
    T::same('', $grund($a->mitglied), 'entzogene Rechte stören nicht');
    $a->pdo->exec("UPDATE cms_users SET status = 'inactive' WHERE id = " . $a->mitglied);
    T::same('inactive', $grund($a->mitglied), 'gesperrt');
    $a->pdo->exec("UPDATE cms_users SET status = 'active' WHERE id = " . $a->mitglied);
    $forum = $a->einfuegen('community_forum_moderators', ['forum_id' => 1, 'subject_type' => 'user', 'subject_id' => $a->mitglied, 'include_children' => 1]);
    T::same('rights', $grund($a->mitglied), 'moderiert ein Forum');
    $a->pdo->exec("DELETE FROM cms_community_forum_moderators WHERE subject_id = " . $a->mitglied);
});

T::run('T454-51: Das Konto ändert sich während der Ansicht', static function () use ($a): void {
    foreach ([
        'neues Recht' => [static fn () => $a->site->grant('member', 'plugin.geheim'), static fn () => $a->site->grant('member', 'plugin.geheim', false)],
        'gesperrt' => [static fn () => $a->pdo->exec("UPDATE cms_users SET status = 'inactive' WHERE id = " . $a->mitglied), static fn () => $a->pdo->exec("UPDATE cms_users SET status = 'active' WHERE id = " . $a->mitglied)],
        'zum Admin befördert' => [static fn () => $a->pdo->exec("UPDATE cms_users SET role = 'admin' WHERE id = " . $a->mitglied), static fn () => $a->pdo->exec("UPDATE cms_users SET role = 'member' WHERE id = " . $a->mitglied)],
    ] as $was => [$aendern, $zurueck]) {
        $id = $a->laufend();
        $aendern();
        T::same(200, $a->holen('/admin/users')['status'], $was . ': sofort wieder das eigene Konto');
        T::same('target', $a->ansicht($id)['end_reason'] ?? null, $was . ': Ende mit Grund');
        $zurueck();
    }
});

T::run('Eine Ansicht je Admin: der zweite Start löst den ersten ab', static function () use ($a): void {
    $andere = (string) $a->site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $erste = $a->laufend();
    $zweite = $a->laufend($andere);
    T::same(['replaced', ''], [$a->ansicht($erste)['end_reason'], $a->ansicht($zweite)['end_reason']], 'erste beendet, zweite läuft');
    T::same(200, $a->holen('/admin/users')['status'], 'erster Browser: wieder das eigene Konto');
    T::same(403, $a->holen('/admin/users', $andere)['status'], 'zweiter Browser: weiter in der Ansicht');
    T::same(1, (int) $a->wert('SELECT COUNT(*) FROM cms_view_as_sessions WHERE admin_id = 1 AND ended_at IS NULL'), 'nur eine offen');
    $a->beenden($andere);
});
