<?php
/** Teil von content-notes: Karte „Notizen“ in den vier Editoren ohne JavaScript, Endpunkt, Website und Vorschau. */

declare(strict_types=1);

$inhalte = json_decode((string) $site->runPhp('require ' . var_export(__DIR__ . '/inhalte.php', true) . ';'), true);
T::check(is_array($inhalte), 'Inhalte angelegt', (string) json_encode($inhalte));
$pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'content_note'");
$adminJar = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$adressen = [
    'Beitrag' => ["/admin/posts?action=edit&id={$inhalte['beitrag']}", 'post', $inhalte['beitrag'], 'de', '#editorjs_wrap'],
    'Beitrag, englisch' => ["/admin/posts?action=edit&id={$inhalte['beitrag']}&lang=en", 'post', $inhalte['beitrag'], 'en', '#editorjsEn_wrap'],
    'Seite' => ["/admin/pages?action=edit&id={$inhalte['seite']}", 'page', $inhalte['seite'], 'de', '#editorjs_wrap'],
    'Eintrag' => ["/admin/content-entries?action=edit&id={$inhalte['eintrag']}", 'notiz', $inhalte['eintrag'], 'de', '#entryContent'],
    'Übersetzung' => ["/admin/translations?action=edit&type=post&locale=fr&id={$inhalte['beitrag']}", 'post', $inhalte['beitrag'], 'fr', '#trContent'],
];
$holen = static function (string $adresse, ?string $jar) use ($site): \Dom\HTMLDocument {
    return \Dom\HTMLDocument::createFromString($site->request(explode('#', $adresse)[0], $jar)['body'] ?: '<p></p>', LIBXML_NOERROR);
};
/** Felder eines Formulars, wie ein Browser ohne JavaScript sie schickt, mit der Schaltfläche `$knopf` */
$felder = static function (\Dom\Element $form, string $knopf = ''): array {
    $werte = [];
    foreach ($form->querySelectorAll('input, select, textarea, button') as $feld) {
        $art = (string) $feld->getAttribute('type');
        $name = (string) $feld->getAttribute('name');
        if ($name === '' || $feld->hasAttribute('disabled') || (in_array($art, ['checkbox', 'radio'], true) && !$feld->hasAttribute('checked')) || ($feld->tagName === 'BUTTON' && $feld->getAttribute('value') !== $knopf)) {
            continue;
        }
        $wert = $feld->tagName === 'TEXTAREA' ? $feld->textContent : ($feld->tagName === 'SELECT' ? (string) $feld->querySelector('option[selected]')?->getAttribute('value') : (string) $feld->getAttribute('value'));
        if (str_ends_with($name, '[]')) {
            $werte[substr($name, 0, -2)][] = $wert;
        } else {
            $werte[$name] = $wert;
        }
    }

    return $werte;
};
$sende = static fn (array $werte, ?string $jar, array $kopf = []): array => $site->request('/admin/content-notes-api', $jar, $werte, $kopf);
$json = static function (array $werte, ?string $jar) use ($sende): array {
    $antwort = $sende($werte, $jar, ['Accept: application/json']);

    return ['status' => $antwort['status'], 'data' => json_decode($antwort['body'], true) ?? []];
};
$zeile = static fn (int $id): array => $pdo->query('SELECT * FROM cms_content_notes WHERE id = ' . $id)->fetch() ?: [];
$text = static fn (?\Dom\Element $element): string => trim((string) preg_replace('/\s+/u', ' ', (string) $element?->textContent));

T::run('T451-13 und T451-17: Karte in allen Editoren ohne JavaScript', static function () use ($adressen, $holen, $adminJar, $felder, $sende, $zeile, $text, $pdo, $inhalte): void {
    $bernd = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'bernd'")->fetchColumn();
    foreach ($adressen as $name => [$adresse, $typ, $id, $sprache, $editor]) {
        $seite = $holen($adresse, $adminJar);
        $karte = $seite->getElementById('contentNotes-' . $sprache);
        if (!T::check($karte !== null && $karte->getAttribute('data-editor') === $editor && $seite->querySelector($editor . ' .editorjs-holder') !== null, "{$name}: Karte zum Editor", $adresse)) {
            continue;
        }
        T::check(str_contains($text($karte), 'Noch keine Notizen. Markiere einen Block und wähle im Blockmenü „Notiz“.'), "{$name}: leer");
        T::check($karte->closest('form') === null && $seite->querySelector('link[href*="admin-content-notes"]') !== null && $seite->querySelector('script[src*="admin-content-notes"]') !== null, "{$name}: außerhalb des Editor-Formulars, mit Stil und Skript");
        $form = $karte->querySelector('[data-notes-composer]');
        $auswahl = array_map(static fn (\Dom\Element $option): string => $text($option), iterator_to_array($form->querySelectorAll('select[name="block"] option')));
        T::check(count($auswahl) >= 3 && $auswahl[0] === 'Ganzer Inhalt' && str_starts_with($auswahl[1], '1. Absatz: '), "{$name}: Blöcke wählbar", implode(' | ', $auswahl));
        T::check(!$form->querySelector('[name="notify"]')->hasAttribute('checked') && str_contains($text($form), 'Benachrichtigen (Mail mit Text der Notiz)'), "{$name}: „Benachrichtigen“ ist aus");

        // Person suchen, danach anlegen: Eingaben bleiben stehen.
        $werte = ['body' => '<script>alert(1)</script> prüfen', 'people_q' => 'bern', 'block' => $form->querySelectorAll('select[name="block"] option')->item(2)->getAttribute('value')] + $felder($form, 'people');
        $antwort = $sende($werte, $adminJar);
        $karte = $holen($antwort['location'], $adminJar)->getElementById('contentNotes-' . $sprache);
        $form = $karte->querySelector('[data-notes-composer]');
        $treffer = $form->querySelector('[data-person="' . $bernd . '"]');
        T::check($antwort['status'] === 303 && $treffer !== null && $felder($form)['body'] === $werte['body'] && $felder($form)['block'] === $werte['block'], "{$name}: Suche zeigt Personen und behält die Eingaben", $antwort['location']);
        T::check(!str_contains($text($form), '@'), "{$name}: ohne Mailadressen");
        $antwort = $sende(['assignee' => (string) $bernd, 'due_on' => '2020-01-02'] + $felder($form, 'create'), $adminJar);
        $nummer = (int) $pdo->query('SELECT MAX(id) FROM cms_content_notes')->fetchColumn();
        $seite = $holen($antwort['location'], $adminJar);
        $eintrag = $seite->getElementById('contentNote-' . $nummer);
        T::check(str_ends_with($antwort['location'], '#contentNote-' . $nummer) && $eintrag !== null && str_starts_with($text($eintrag->querySelector('[data-f="body"]')), '<script>alert(1)</script>'), "{$name}: angelegt, Skript steht als Text da", $antwort['location']);
        T::check(str_contains($text($eintrag->querySelector('[data-f="block"]')), '2. ') && str_contains($text($eintrag->querySelector('[data-f="task"]')), '02.01.2020überfällig'), "{$name}: mit Block, Person und überfälliger Frist", $text($eintrag));
        T::same([$typ, $id, $sprache], [$zeile($nummer)['content_type'], (int) $zeile($nummer)['content_id'], $zeile($nummer)['locale']], "{$name}: Typ, Nummer und Sprache");

        // Antworten und bearbeiten über Verweise.
        $seite = $holen($eintrag->querySelector('[data-note-open="reply"]')->getAttribute('href'), $adminJar);
        $form = $seite->querySelector('#contentNotes-' . $sprache . ' [data-notes-composer]');
        T::check(str_starts_with($text($form->querySelector('h3')), 'Antwort auf die Notiz von') && !isset($felder($form)['due_on']), "{$name}: Antwortformular ohne Aufgabe", $text($form->querySelector('h3')));
        $antwort = $sende(['body' => 'Ist erledigt'] + $felder($form, 'reply'), $adminJar);
        $seite = $holen($antwort['location'], $adminJar);
        T::same('Ist erledigt', $text($seite->querySelector("#contentNote-{$nummer} .cms-note--reply [data-f=\"body\"]")), "{$name}: Antwort steht unter der Notiz");
        $seite = $holen($seite->querySelector("#contentNote-{$nummer} > .cms-note__actions [data-note-open=\"edit\"]")->getAttribute('href'), $adminJar);
        $form = $seite->querySelector('#contentNotes-' . $sprache . ' [data-notes-composer]');
        T::check($felder($form)['assignee'] === (string) $bernd && $felder($form)['due_on'] === '2020-01-02' && $felder($form)['block'] === $werte['block'], "{$name}: Bearbeiten mit den gespeicherten Werten", json_encode($felder($form)));
        $antwort = $sende(['body' => ''] + $felder($form, 'update'), $adminJar);
        $karte = $holen($antwort['location'], $adminJar)->getElementById('contentNotes-' . $sprache);
        T::check(str_contains($text($karte->querySelector('[data-notes-status]')), 'Schreib zuerst einen Text.') && $felder($karte->querySelector('[data-notes-composer]'))['note_id'] === (string) $nummer, "{$name}: abgelehnt mit Meldung, Formular bleibt offen");
        $sende(['body' => 'Neuer Text'] + $felder($form, 'update'), $adminJar);
        T::check($zeile($nummer)['body'] === 'Neuer Text' && $zeile($nummer)['edited_at'] !== null, "{$name}: geändert");

        // Erledigen, öffnen, löschen.
        foreach (['resolve' => 'done', 'reopen' => 'open'] as $aktion => $stand) {
            $form = $holen($adresse, $adminJar)->querySelector("#contentNote-{$nummer} [data-note-form=\"{$aktion}\"]");
            T::check(!$form->hasAttribute('hidden'), "{$name}: {$aktion} ist zu sehen");
            $sende($felder($form), $adminJar);
            T::same($stand, $zeile($nummer)['status'], "{$name}: {$aktion}");
        }
        $sende($felder($holen($adresse, $adminJar)->querySelector("#contentNote-{$nummer} > .cms-note__actions [data-note-form=\"delete\"]")), $adminJar);
        T::same([[], 0], [$zeile($nummer), (int) $pdo->query("SELECT COUNT(*) FROM cms_content_notes WHERE parent_id = {$nummer}")->fetchColumn()], "{$name}: gelöscht mit Antwort");
    }
    foreach (['/admin/posts?action=edit', '/admin/pages?action=edit', '/admin/content-entries?type=notiz&action=edit'] as $adresse) {
        T::check(str_contains($text($holen($adresse, $adminJar)->querySelector('.cms-notes')), 'Speichere den Entwurf, dann kannst du Notizen anlegen.'), $adresse . ': erst speichern');
    }
    T::same(null, $holen("/admin/translations?action=edit&type=post&locale=en&id={$inhalte['beitrag']}", $adminJar)->querySelector('[data-content-notes]'), 'Englische SEO-Angaben: keine Karte');
    T::same(null, $holen('/admin/knowledgebase?section=edit', $adminJar)->querySelector('.cms-notes'), 'Wissensdatenbank: keine Karte');
});

T::run('Endpunkt: Zugriff, Methoden, fremde Nummern (T451-17, S451-02, S451-03)', static function () use ($site, $inhalte, $adressen, $adminJar, $holen, $felder, $json, $sende, $pdo, $zeile): void {
    $basis = $felder($holen($adressen['Beitrag'][0], $adminJar)->querySelector('[data-notes-composer]'));
    $gut = $json(['action' => 'create', 'body' => 'Über JSON', 'block' => 'nicht_gespeichert', 'block_json' => '{"id":"nicht_gespeichert","type":"paragraph","data":{"text":"Neu"}}'] + $basis, $adminJar);
    $nummer = (int) ($gut['data']['note_id'] ?? 0);
    T::check($gut['status'] === 200 && $gut['data']['success'] === true && $nummer > 0 && array_column($gut['data']['notes'], 'id') === [$nummer], 'JSON mit allen Notizen', json_encode($gut));
    T::check(!str_contains(json_encode($gut['data']), '@'), 'Antwort ohne Mailadressen');

    $andere = ['content_id' => (string) $inhalte['anderer']] + $basis;
    foreach ([
        'fremde Notiz ändern' => ['action' => 'update', 'note_id' => $nummer, 'body' => 'x'] + $andere, 'erledigen' => ['action' => 'resolve', 'note_id' => $nummer] + $andere, 'löschen' => ['action' => 'delete', 'note_id' => $nummer] + $andere,
        'beantworten' => ['action' => 'reply', 'parent_id' => $nummer, 'body' => 'x'] + $andere, 'Antwort ohne Notiz' => ['action' => 'reply', 'parent_id' => '0', 'body' => 'x'] + $basis, 'unbekannte Notiz' => ['action' => 'resolve', 'note_id' => '999999'] + $basis,
        'unbekannter Inhalt' => ['action' => 'create', 'content_id' => '999999', 'body' => 'x'] + $basis, 'unbekannter Typ' => ['action' => 'create', 'content_type' => 'kb_entry', 'body' => 'x'] + $basis, 'unbekannte Sprache' => ['action' => 'people', 'locale' => '../x', 'people_q' => 'bernd'] + $basis,
    ] as $name => $werte) {
        $antwort = $json(array_map(strval(...), $werte), $adminJar);
        T::same([404, ['success' => false, 'message' => 'Nicht gefunden.']], [$antwort['status'], $antwort['data']], $name . ': 404 ohne Grund');
    }
    T::same(403, $json(['csrf_token' => 'falsch', 'action' => 'delete', 'note_id' => (string) $nummer] + $basis, $adminJar)['status'], 'ohne gültiges Token: 403');
    T::same([405, 422], [$site->request('/admin/content-notes-api?action=delete&note_id=' . $nummer, $adminJar)['status'], $json(['action' => 'alles'] + $basis, $adminJar)['status']], 'GET ändert nichts, unbekannte Aktion abgelehnt');

    // Konten ohne Admin-Rolle: nur über das Recht an Einträgen.
    $mitglied = $site->login('mitglied', 'Mitglied-Live-2026!x');
    $antwort = $json(['action' => 'create', 'body' => 'x'] + $basis, $mitglied);
    T::check(!in_array($antwort['status'], [200, 422], true), 'Mitglied kommt nicht an den Endpunkt', (string) $antwort['status']);
    T::check(!in_array($json(['action' => 'create', 'body' => 'x'] + $basis, null)['status'], [200, 422], true), 'ohne Anmeldung auch nicht');
    $autor = $site->login('autor', 'Autor-Live-2026!x');
    $karte = $holen("/admin/content-entries?action=edit&id={$inhalte['eintrag_autor']}", $autor)->querySelector('#contentNotes-de [data-notes-composer]');
    if (T::check($karte !== null, 'Autor sieht die Karte an seinem Eintrag')) {
        $eigen = $felder($karte);
        T::same([200, 404, 404], [$json(['action' => 'create', 'body' => 'Von mir'] + $eigen, $autor)['status'], $json(['action' => 'create', 'content_id' => (string) $inhalte['eintrag'], 'body' => 'x'] + $eigen, $autor)['status'], $json(['action' => 'people', 'content_type' => 'post', 'content_id' => (string) $inhalte['beitrag'], 'people_q' => 'bernd'] + $eigen, $autor)['status']], 'Autor: eigener Eintrag ja, fremder Eintrag und fremder Beitrag 404');
        $pdo->exec("UPDATE cms_content_entries SET author_id = 1 WHERE id = {$inhalte['eintrag_autor']}");
        T::same(404, $json(['action' => 'create', 'body' => 'x'] + $eigen, $autor)['status'], 'entzogenes Recht gilt sofort');
        $pdo->exec("UPDATE cms_content_entries SET author_id = (SELECT id FROM cms_users WHERE username = 'autor') WHERE id = {$inhalte['eintrag_autor']}");
    }
    $pdo->exec("UPDATE cms_posts SET previous_status = status, status = 'trash' WHERE id = {$inhalte['beitrag']}");
    T::same([404, 'Über JSON'], [$json(['action' => 'resolve', 'note_id' => (string) $nummer] + $basis, $adminJar)['status'], $zeile($nummer)['body']], 'Papierkorb: nicht erreichbar, aber gespeichert');
    $pdo->exec("UPDATE cms_posts SET status = previous_status WHERE id = {$inhalte['beitrag']}");
});

T::run('S451-01: Notizen sind nirgends öffentlich', static function () use ($site, $inhalte, $adressen, $adminJar, $holen, $felder, $json, $pdo): void {
    $geheim = 'Nur-intern-7Q9';
    foreach ($adressen as [$adresse, , , $sprache]) {
        $basis = $felder($holen($adresse, $adminJar)->querySelector('#contentNotes-' . $sprache . ' [data-notes-composer]'));
        $json(['action' => 'create', 'body' => $geheim] + $basis, $adminJar);
    }
    $entwurf = $felder($holen("/admin/posts?action=edit&id={$inhalte['entwurf']}", $adminJar)->querySelector('[data-notes-composer]'));
    T::same(200, $json(['action' => 'create', 'body' => $geheim] + $entwurf, $adminJar)['status'], 'Notiz am Entwurf');
    $slugs = $inhalte['slugs'];
    $status = $funde = [];
    foreach ($slugs as $pfad) {
        foreach ([null, $adminJar] as $jar) {
            $antwort = $site->request($pfad, $jar);
            $status[$pfad . ($jar !== null ? ' (Admin)' : '')] = $antwort['status'];
            if (str_contains($antwort['body'], $geheim) || str_contains($antwort['body'], 'content-notes')) {
                $funde[] = $pfad;
            }
        }
    }
    T::check(array_unique(array_values($status)) === [200], 'Seiten erreichbar', json_encode($status, JSON_UNESCAPED_SLASHES));
    T::same([], $funde, 'weder auf der Website noch in Feed und Sitemap, auch nicht für Admins');
    $vorschau = (string) $site->runPhp("require_once ABSPATH . 'admin/modules/posts/PostsModule.php'; \$link = \\CMS\\Services\\Content\\ContentWorkflow::instance()->createPreviewLink('post', {$inhalte['entwurf']}, 1); echo json_encode(\$link);");
    preg_match('~preview\\\\?/([a-f0-9]{64})~', $vorschau . ' ' . preg_replace('/"token":"([a-f0-9]{64})"/', 'preview/$1', $vorschau), $treffer);
    if (T::check(isset($treffer[1]), 'Vorschau-Link', $vorschau)) {
        $antwort = $site->request('/preview/' . $treffer[1]);
        T::check($antwort['status'] === 200 && str_contains($antwort['body'], 'Zweiter Absatz') && !str_contains($antwort['body'], $geheim), 'Vorschau ohne Notizen', (string) $antwort['status']);
    }
    $pdo->exec('DELETE FROM cms_content_notes');
});

T::run('Speichern im Editor ordnet neu zu; ohne Tabelle fehlt nur die Karte', static function () use ($site, $inhalte, $adressen, $adminJar, $holen, $felder, $json, $zeile): void {
    $basis = $felder($holen($adressen['Beitrag'][0], $adminJar)->querySelector('[data-notes-composer]'));
    $nummer = (int) $json(['action' => 'create', 'body' => 'Zum zweiten Absatz', 'block' => 'absatz_zwei'] + $basis, $adminJar)['data']['note_id'];
    $fenster = new Fenster($inhalte['entwurf'], $adminJar);
    $inhalt = json_decode($fenster->wert('content'), true);
    $entwurf = $felder($holen("/admin/posts?action=edit&id={$inhalte['entwurf']}", $adminJar)->querySelector('[data-notes-composer]'));
    $eigene = (int) $json(['action' => 'create', 'body' => 'Im Entwurf', 'block' => 'absatz_zwei'] + $entwurf, $adminJar)['data']['note_id'];
    $inhalt['blocks'] = [['id' => 'neue_kennung1'] + $inhalt['blocks'][1], $inhalt['blocks'][0]];
    $fenster->druecke('Speichern', ['content' => (string) json_encode($inhalt)]);
    T::same(['neue_kennung1', 'absatz_zwei'], [$zeile($eigene)['block_id'], $zeile($nummer)['block_id']], 'über den Text wiedergefunden, andere Inhalte unberührt');

    $umbenennen = static fn (string $von, string $nach): string => $site->runPhp("\\CMS\\Database::instance()->query('RENAME TABLE {$von} TO {$nach}');");
    $umbenennen('cms_content_notes', 'cms_content_notes_weg');
    $seite = $holen($adressen['Beitrag'][0], $adminJar);
    T::check($seite->getElementById('postForm') !== null && $seite->querySelector('.cms-notes') === null, 'Editor öffnet ohne die Tabelle');
    T::same(404, $json(['action' => 'create', 'body' => 'x'] + $basis, $adminJar)['status'], 'Endpunkt antwortet 404');
    $umbenennen('cms_content_notes_weg', 'cms_content_notes');
});
