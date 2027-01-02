<?php
/** Seite /admin/view-as-log: Zugang, Liste, Filter, Einzelansicht, gelöschte Konten, fehlende Tabellen (S452-24, S452-25). */

declare(strict_types=1);

/** @var Ansicht $a */

T::run('Protokollseite: nur für Administratoren, lesend, mit Aufbewahrung', static function () use ($a): void {
    foreach (['Gast' => null, 'Mitglied' => (string) $a->site->login('erika', Ansicht::PASSWORT)] as $wer => $jar) {
        T::check($a->site->request('/admin/view-as-log', $jar)['status'] === 302, $wer . ': kein Zugang');
    }
    $seite = $a->holen('/admin/view-as-log');
    T::same(200, $seite['status'], 'Administrator');
    T::check(str_contains($seite['body'], 'Einträge werden nach 180 Tagen gelöscht.') && str_contains($seite['body'], '/admin/security-audit#log-retention'), 'nennt die Frist und wo sie steht');
    T::check(preg_match('#href="[^"]*/admin/view-as-log"#', $a->holen('/admin/configuration?group=health')['body']) === 1, 'steht unter Website-Zustand');
    $a->option('view_as_enabled', '0');
    T::check(str_contains($a->holen('/admin/view-as-log')['body'], 'data-view-as-state="off"'), 'ausgeschaltet: Protokoll bleibt lesbar');
    $a->option('view_as_enabled', '1');
});

T::run('Filter und Seiten', static function () use ($a): void {
    $a->pdo->exec('DELETE FROM cms_view_as_sessions');
    T::check(str_contains($a->holen('/admin/view-as-log')['body'], 'Noch hat niemand'), 'leer');
    $anton = $a->site->createUser('anton_100', Ansicht::PASSWORT);
    $zeile = static fn (array $werte): int => $a->einfuegen('view_as_sessions', $werte + ['admin_id' => 1, 'admin_name' => 'Chefin <i>', 'target_id' => $a->mitglied, 'reason' => 'Grund <script>x</script>', 'started_at' => '2026-03-10 10:00:00', 'expires_at' => '2026-03-10 10:15:00', 'ended_at' => '2026-03-10 10:05:00', 'end_reason' => 'ended']);
    [$jetzt, $gleich] = $a->php('melde([date("Y-m-d H:i:s"), date("Y-m-d H:i:s", time() + 600)]);');
    $ids = [
        'knopf' => $zeile([]),
        'gesperrt' => $zeile(['started_at' => '2026-03-11 23:59:30', 'target_id' => $anton]),
        'verlassen' => $zeile(['started_at' => '2026-03-12 10:00:00', 'ended_at' => null, 'end_reason' => '']),
        'laeuft' => $zeile(['started_at' => $jetzt, 'expires_at' => $gleich, 'ended_at' => null, 'end_reason' => '', 'admin_id' => 2, 'admin_name' => 'Zweite']),
        'geloescht' => $zeile(['started_at' => '2026-03-13 10:00:00', 'target_id' => null, 'admin_id' => null, 'admin_name' => 'Gelöschtes Konto', 'reason' => '', 'end_reason' => 'session']),
    ];
    foreach (['allowed', 'blocked', 'blocked'] as $i => $ergebnis) {
        $a->einfuegen('view_as_requests', ['view_id' => $ids['gesperrt'], 'requested_at' => '2026-03-12 00:00:0' . $i, 'method' => 'GET', 'path' => $ergebnis === 'allowed' ? '/blog' : '/admin/…', 'result' => $ergebnis]);
    }
    $finden = static function (string $abfrage) use ($a, $ids): array {
        preg_match_all('/<tr data-view="(\d+)"/', $a->holen('/admin/view-as-log' . $abfrage)['body'], $m);

        return array_map(static fn (string $id): string => (string) array_search((int) $id, $ids, true), $m[1]);
    };
    foreach ([
        '' => ['laeuft', 'geloescht', 'verlassen', 'gesperrt', 'knopf'],
        '?admin=2' => ['laeuft'],
        '?target=erika' => ['laeuft', 'verlassen', 'knopf'],
        '?target=anton_' => ['gesperrt'],
        '?target=%25' => [],
        '?from=2026-03-11&to=2026-03-11' => ['gesperrt'],
        '?from=2026-03-12&to=2026-03-13' => ['geloescht', 'verlassen'],
        '?state=running' => ['laeuft'],
        '?state=expired' => ['verlassen'],
        '?state=ended' => ['gesperrt', 'knopf'],
        '?state=session' => ['geloescht'],
        '?blocked=1' => ['gesperrt'],
        '?state=ended&target=erika&from=2026-03-01' => ['knopf'],
        '?state=quatsch&from=2026-02-31&admin=x&page=99999999999999999999' => ['laeuft', 'geloescht', 'verlassen', 'gesperrt', 'knopf'],
        '?state[]=ended&target[]=x&from[]=1&blocked[]=1' => ['laeuft', 'geloescht', 'verlassen', 'gesperrt', 'knopf'],
    ] as $abfrage => $erwartet) {
        T::same($erwartet, $finden($abfrage), 'Filter „' . $abfrage . '“');
    }
    $liste = $a->holen('/admin/view-as-log')['body'];
    T::check(!str_contains($liste, '<script>x') && !str_contains($liste, 'Chefin <i>') && str_contains($liste, 'Grund &lt;script&gt;'), 'Name und Grund maskiert');
    T::check(str_contains($liste, 'Gelöschtes Konto') && str_contains($liste, 'Nicht mehr gespeichert'), 'gelöschtes Konto ohne Namen und Grund');

    $einzeln = $a->holen('/admin/view-as-log?id=' . $ids['gesperrt'])['body'];
    T::same([3, 2, 1], [substr_count($einzeln, '<tr data-result='), substr_count($einzeln, '<tr data-result="blocked"'), substr_count($einzeln, '/blog</td>')], 'Aufrufe einer Ansicht');
    T::same(2, substr_count($a->holen('/admin/view-as-log?id=' . $ids['gesperrt'] . '&result=blocked')['body'], '<tr data-result='), 'nur gesperrte');
    foreach (['999999', 'x', '0'] as $id) {
        T::same(303, $a->holen('/admin/view-as-log?id=' . $id)['status'], 'unbekannte Ansicht ' . $id . ': zurück zur Liste');
    }
    $a->holen('/admin/view-as-log');
    for ($i = 0; $i < 30; $i++) {
        $zeile(['started_at' => sprintf('2026-02-01 10:%02d:00', $i)]);
    }
    $zweite = $a->holen('/admin/view-as-log?state=ended&page=2')['body'];
    T::check(substr_count($zweite, '<tr data-view=') === 7 && str_contains($zweite, 'state=ended'), 'zweite Seite behält den Filter', (string) substr_count($zweite, '<tr data-view='));
    $a->pdo->exec('DELETE FROM cms_view_as_sessions');
});

T::run('Vor dem Datenbank-Update: Hinweis statt Fehler', static function () use ($a): void {
    $a->pdo->exec('RENAME TABLE cms_view_as_requests TO cms_x_requests, cms_view_as_sessions TO cms_x_sessions');
    $vergessen = static fn () => array_map(unlink(...), glob($a->site->dir . '/cache/db_runtime_exists_*') ?: []);
    $vergessen();
    $a->option('view_as_enabled', '0');
    foreach (['/admin/view-as-log', '/admin/view-as-log?id=1', '/admin/users', '/admin/users?action=edit&id=' . $a->mitglied] as $weg) {
        T::same(200, $a->holen($weg)['status'], $weg);
    }
    $seite = $a->holen('/admin/user-settings')['body'];
    T::check(str_contains($seite, 'Führe zuerst das Datenbank-Update aus'), 'Schalter nennt das fehlende Update');
    $a->site->request('/admin/user-settings', $a->admin, ['csrf_token' => LiveSite::csrfToken($seite, 'data-view-as-setting'), 'action' => 'save_view_as', 'view_as_enabled' => '1']);
    T::same('0', $a->wert("SELECT option_value FROM cms_settings WHERE option_name = 'view_as_enabled'"), 'Einschalten abgelehnt');
    $a->pdo->exec('RENAME TABLE cms_x_requests TO cms_view_as_requests, cms_x_sessions TO cms_view_as_sessions');
    $vergessen();
    $a->option('view_as_enabled', '1');
});
