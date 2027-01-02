<?php
/** Teil von accessibility-check: Karte im Editor, Bericht, Lauf, Rechte und Menü über echtes HTTP ohne JavaScript, danach der Browser. */

declare(strict_types=1);

/** @var Closure $json @var Closure $block @var Closure $text @var Closure $head @var Closure $picture */
const BERICHT = '/admin/accessibility-report';
const KENNWORT = 'Konto-Live-2026!x';

$site = LiveSite::start('accessibilityui');
$pdo = $site->pdo();
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
foreach (['posts', 'pages', 'content_entries', 'kb_entries', 'reusable_blocks', 'downloads_items'] as $table) {
    $pdo->exec("DELETE FROM cms_{$table}");
}
$pdo->exec("INSERT INTO cms_content_types (id, slug, label, settings_json, route_prefix, is_active) VALUES (901, 'projekte', 'Projekte', '{\"content\":true}', 'projekte', 1)");
$admin = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'admin'")->fetchColumn();
$konten = ['admin' => $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD)];
foreach (['redaktion' => 'redaktion', 'fremd' => 'member'] as $name => $rolle) {
    $nummern[$name] = $site->createUser($name, KENNWORT, $rolle);
}
$site->grant('redaktion', 'edit_content_projekte');
foreach (array_keys($nummern) as $name) {
    $konten[$name] = $site->login($name, KENNWORT);
}
$neu = static function (string $tabelle, array $zeile) use ($pdo): int {
    $zeile += ['created_at' => '2026-01-02 10:00:00', 'updated_at' => '2026-01-02 10:00:00', 'published_at' => '2026-01-02 10:00:00', 'status' => 'published'];
    $pdo->prepare("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($zeile)) . ') VALUES (' . implode(', ', array_fill(0, count($zeile), '?')) . ')')->execute(array_values($zeile));

    return (int) $pdo->lastInsertId();
};
$sofa = ['id' => 'bild_sofa1'] + $picture('/uploads/sofa.jpg');
$hier = ['id' => 'absatz_hi1'] + $text('Preise findest du <a href="/preise">hier</a>.');
$tabelle = ['id' => 'tabelle_01'] + $block('table', ['withHeadings' => false, 'content' => [['a', 'b']]]);
$ids = [
    'post' => $neu('posts', ['title' => 'Sofa <b>kaufen</b>', 'slug' => 'sofa', 'author_id' => $admin, 'content' => $json([$hier, $sofa]), 'content_en' => $json([$text('<a href="/en">here</a>')]), 'custom_fields_json' => '{"v":1,"fields":{"zusatz":"<p><a href=\"/x\">mehr</a></p>"}}']),
    'page' => $neu('pages', ['title' => 'Sauber', 'slug' => 'sauber', 'author_id' => $admin, 'content' => $json([$text('Alles gut')])]),
    'entry' => $neu('content_entries', ['content_type_id' => 901, 'title' => 'Eigener Eintrag', 'slug' => 'eigen', 'author_id' => $nummern['redaktion'], 'content' => $json([$sofa])]),
    'fremd' => $neu('content_entries', ['content_type_id' => 901, 'title' => 'Fremder Eintrag', 'slug' => 'fremd', 'author_id' => $admin, 'content' => $json([$sofa, $tabelle])]),
];
$dom = static fn (array $antwort): \Dom\HTMLDocument => \Dom\HTMLDocument::createFromString($antwort['body'] ?: '<p></p>', LIBXML_NOERROR);
$hole = static function (string $adresse, string $konto = 'admin') use ($site, $konten, $dom): \Dom\HTMLDocument {
    $antwort = $site->request($adresse, $konten[$konto]);

    return $antwort['status'] === 200 ? $dom($antwort) : $dom(['body' => '<p>Status ' . $antwort['status'] . '</p>']);
};
$lies = static fn (?\Dom\Node $element): string => trim((string) preg_replace('/\s+/u', ' ', (string) $element?->textContent));
/** Formular wie ein Browser ohne JavaScript abschicken; folgt der Weiterleitung. `$form` als Element oder Auswahl. */
$sende = static function (\Dom\HTMLDocument $seite, string $auswahl, array $eingaben = [], string $konto = 'admin') use ($site, $konten, $dom): array {
    $knopf = $seite->querySelector($auswahl);
    if (!T::check($knopf !== null, "{$auswahl} ist da", mb_substr((string) $seite->querySelector('main')?->textContent, 0, 600))) {
        return ['status' => 0, 'seite' => $seite];
    }
    $form = $knopf->hasAttribute('form') ? $seite->getElementById($knopf->getAttribute('form')) : $knopf->closest('form');
    $werte = $knopf->hasAttribute('name') ? [$knopf->getAttribute('name') => (string) $knopf->getAttribute('value')] : [];
    foreach ($form->querySelectorAll('input, textarea, select') as $feld) {
        $name = (string) $feld->getAttribute('name');
        $art = $feld->getAttribute('type');
        if ($name === '' || $feld->hasAttribute('disabled') || str_contains($name, '[') || (in_array($art, ['checkbox', 'radio'], true) && !$feld->hasAttribute('checked'))) {
            continue;
        }
        $werte[$name] = $feld->tagName === 'TEXTAREA' ? $feld->textContent : ($feld->tagName === 'SELECT' ? (string) ($feld->querySelector('option[selected]') ?? $feld->querySelector('option'))?->getAttribute('value') : (string) $feld->getAttribute('value'));
    }
    $antwort = $site->request($knopf->getAttribute('formaction') ?? $form->getAttribute('action'), $konten[$konto], $eingaben + $werte);
    $status = $antwort['status'];
    if (in_array($status, [302, 303], true)) {
        $antwort = $site->request(str_replace($site->base, '', $antwort['location']), $konten[$konto]);
    }

    return ['status' => $status, 'seite' => $dom($antwort)];
};
$funde = static fn (\Dom\HTMLDocument $seite): array => array_map(static fn (\Dom\Element $fund): string => $fund->querySelector('strong')->textContent, iterator_to_array($seite->querySelectorAll('[data-accessibility-finding]')));
$meldung = static fn (\Dom\HTMLDocument $seite): string => $lies($seite->querySelector('#cms-main .alert:not([role="note"])'));
$zahl = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$editor = ['post' => '/admin/posts?action=edit&id=' . $ids['post'], 'page' => '/admin/pages?action=edit&id=' . $ids['page'], 'entry' => '/admin/content-entries?action=edit&id=' . $ids['entry']];

T::run('T454-29 Lauf aus dem Bericht ohne JavaScript', static function () use ($hole, $sende, $funde, $meldung, $zahl, $lies, $site, $konten, $pdo): void {
    $seite = $hole(BERICHT);
    T::check(str_contains($lies($seite->querySelector('[data-accessibility-notice]')), 'kein Nachweis, dass deine Website gesetzliche Vorgaben erfüllt'), 'fester Hinweis');
    T::check($seite->querySelector('[data-accessibility-empty]') !== null, 'noch nichts geprüft', $lies($seite->querySelector('main')));
    T::same(0, $zahl('SELECT COUNT(*) FROM cms_accessibility_checks'), 'Ansehen prüft nichts');
    $danach = $sende($seite, '[data-accessibility-run] button')['seite'];
    T::same('Alle veröffentlichten Inhalte sind geprüft.', $meldung($danach), 'Meldung');
    // Zwei Blöcke und ein eigenes Feld im Beitrag, Englisch, zwei Einträge.
    T::same(7, count($funde($danach)), 'Funde', implode(' | ', $funde($danach)));
    T::same(1, $zahl('SELECT COUNT(*) FROM cms_batch_jobs'), 'ein Auftrag');

    // Ein angefangener Durchgang wird fortgesetzt, nicht neu begonnen.
    $pdo->exec("UPDATE cms_batch_jobs SET status = 'running', processed = 1");
    $seite = $hole(BERICHT);
    T::check(str_contains($lies($seite->querySelector('[data-accessibility-running]')), 'Eine Prüfung ist unterwegs: 1 von 4'), 'Stand des Laufs', $lies($seite->querySelector('[data-accessibility-running]')));
    T::same('Weiter prüfen', $lies($seite->querySelector('[data-accessibility-run] button')), 'Knopf setzt fort');
    $sende($seite, '[data-accessibility-run] button');
    T::same(1, $zahl('SELECT COUNT(*) FROM cms_batch_jobs'), 'derselbe Auftrag');
    T::same(1, $zahl("SELECT COUNT(*) FROM cms_batch_jobs WHERE status = 'done'"), 'zu Ende geführt');

    // Nur ein Lauf zugleich: Solange ein anderer die Sperre hält, wartet der Schritt.
    $token = json_decode((string) $hole(BERICHT)->querySelector('[data-accessibility-run]')->getAttribute('data-accessibility-run'), true)['token'];
    $schritt = static fn (string $token, string $konto = 'admin'): array => $site->request(BERICHT, $konten[$konto], ['action' => 'step', 'job_id' => '1', 'csrf_token' => $token], ['Accept: application/json']);
    $sperre = substr('365cms_a11y_' . hash('sha256', $pdo->query('SELECT DATABASE()')->fetchColumn() . 'cms_'), 0, 60);
    $pdo->query("SELECT GET_LOCK('{$sperre}', 0)")->fetchColumn();
    $job = json_decode($schritt($token)['body'], true)['job'] ?? [];
    T::same(['running', true], [$job['status'] ?? '', $job['busy'] ?? false], 'anderer Lauf prüft gerade');
    T::check(str_contains($meldung($sende($hole(BERICHT), '[data-accessibility-run] button')['seite']), 'Es läuft schon eine Prüfung'), 'ohne JavaScript mit Meldung');
    $pdo->query("SELECT RELEASE_LOCK('{$sperre}')")->fetchColumn();
    T::same('done', json_decode($schritt($token)['body'], true)['job']['status'] ?? '', 'Schritt mit demselben Token');
    T::same(403, $schritt('falsch')['status'], 'ohne gültiges Token nicht');
    T::same(403, $schritt($token, 'redaktion')['status'], 'nicht ohne Adminrolle');
});

T::run('Bericht: Filter, alle Werte maskiert', static function () use ($hole, $funde, $lies, $ids, $site, $konten): void {
    $seite = $hole(BERICHT);
    T::check(str_contains($site->request(BERICHT, $konten['admin'])['body'], 'Sofa &lt;b&gt;kaufen&lt;/b&gt;'), 'Titel maskiert');
    $inhalte = static fn (string $abfrage): array => array_map($lies, iterator_to_array($hole(BERICHT . '?' . $abfrage)->querySelectorAll('[data-accessibility-content] h2')));
    T::same(['Sofa <b>kaufen</b>', 'Sofa <b>kaufen</b>'], $inhalte('type=post'), 'Art: beide Sprachen');
    T::same(['Sofa <b>kaufen</b>'], $inhalte('type=post&locale=en'), 'Sprache');
    T::same(['Fremder Eintrag'], $inhalte('rule=table-no-header'), 'Regel');
    T::same(['Tabelle ohne Kopfzeile'], $funde($hole(BERICHT . '?rule=table-no-header')), 'nur Funde dieser Regel');
    T::same(['Eigener Eintrag'], $inhalte('q=eigen'), 'Titel');
    T::same([], $inhalte('state=ignored'), 'nichts ausgeblendet');
    T::check(in_array('Sauber', $inhalte('state=all'), true), 'auch Inhalte ohne Fund');
    T::same($inhalte(''), $inhalte('type=quatsch&state[]=1&rule=%27&page=-3&check=x'), 'ungültige Werte zählen nicht');
    $ziele = array_map(static fn (\Dom\Element $link): string => $link->getAttribute('href'), iterator_to_array($seite->querySelectorAll('[data-accessibility-content] h2 a')));
    foreach (['/admin/posts?action=edit&id=' . $ids['post'] . '#accessibilityCheck', '/admin/posts?action=edit&id=' . $ids['post'] . '&lang=en#accessibilityCheck', '/admin/content-entries?action=edit&id=' . $ids['entry'] . '#accessibilityCheck'] as $ziel) {
        T::check(in_array($ziel, $ziele, true), 'Link zum Editor: ' . $ziel, implode(' ', $ziele));
    }
});

T::run('T454-26 Mehrere ausblenden und wieder anzeigen', static function () use ($hole, $sende, $funde, $meldung, $zahl, $lies, $pdo, $ids, $json, $sofa, $tabelle, $picture, $text, $site): void {
    $auswahl = static fn (string $abfrage): array => array_map(static fn (\Dom\Element $feld): string => $feld->getAttribute('value'), iterator_to_array($hole(BERICHT . '?' . $abfrage)->querySelectorAll('input[name="ids[]"]')));
    $nummern = $auswahl('q=Fremder');
    T::same(2, count($nummern), 'zwei Funde');
    $antwort = $sende($hole(BERICHT . '?q=Fremder'), '#accessibilityBulk button[type="submit"]', ['bulk_action' => 'decorative', 'ids' => $nummern]);
    T::same('2 Funde ausgeblendet.', $meldung($antwort['seite']), 'Meldung');
    T::same('Fremder', $antwort['seite']->getElementById('accessibility-q')?->getAttribute('value'), 'Filter bleibt');
    T::same([], $auswahl('q=Fremder'), 'nicht mehr unter den offenen');
    $seite = $hole(BERICHT . '?state=ignored');
    T::check(preg_match('/Ausgeblendet als „Schmuckbild“, \d\d\.\d\d\.\d{4} \d\d:\d\d von \S+/u', $lies($seite->querySelector('[data-accessibility-ignored]'))) === 1, 'Grund, Zeit und Konto', $lies($seite->querySelector('[data-accessibility-ignored]')));
    T::same('/admin/accessibility-report', $seite->querySelector('#accessibilityBulk')?->getAttribute('action'), 'Leiste');
    T::same(['', 'restore'], array_map(static fn (\Dom\Element $o): string => (string) $o->getAttribute('value'), iterator_to_array($seite->querySelectorAll('#accessibilityBulk option'))), 'nur wieder anzeigen');

    // Verschoben bleibt ausgeblendet, ein anderes Bild ist ein neuer Fund.
    $pruefe = static fn () => $site->runPhp('\\CMS\\Bootstrap::instance(); \\CMS\\Services\\Accessibility\\AccessibilityReportService::getInstance()->checkSource("content_entry", ' . $ids['fremd'] . ');');
    $setze = $pdo->prepare('UPDATE cms_content_entries SET content = ? WHERE id = ?');
    $setze->execute([$json([$text('Davor'), $tabelle, $sofa]), $ids['fremd']]);
    $pruefe();
    T::same([], $auswahl('q=Fremder'), 'nach dem Verschieben weiter ausgeblendet');
    $setze->execute([$json([$tabelle, $picture('/uploads/anderes.jpg')]), $ids['fremd']]);
    $pruefe();
    T::same(['Bild ohne Alternativtext'], $funde($hole(BERICHT . '?q=Fremder')), 'das neue Bild erscheint');

    $antwort = $sende($hole(BERICHT . '?state=ignored'), '#accessibilityBulk button[type="submit"]', ['bulk_action' => 'restore', 'ids' => $auswahl('state=ignored')]);
    T::same('Fund wird wieder angezeigt.', $meldung($antwort['seite']), 'wieder da');
    T::same(2, count($auswahl('q=Fremder')), 'beide offen');
    T::same(0, $zahl('SELECT COUNT(*) FROM cms_accessibility_findings WHERE ignored_at IS NOT NULL OR ignored_by IS NOT NULL OR ignore_reason <> \'\''), 'Angaben gelöscht');
    T::check(str_contains($meldung($sende($hole(BERICHT), '#accessibilityBulk button[type="submit"]', ['bulk_action' => 'decorative', 'ids' => ['999999']])['seite']), 'Diesen Fund gibt es nicht mehr'), 'unbekannter Fund');
});

T::run('T454-27 Karte in den Editoren ohne JavaScript', static function () use ($hole, $sende, $funde, $lies, $editor, $json, $text, $tabelle, $zahl, $pdo, $ids): void {
    foreach ($editor + ['en' => $editor['post'] . '&lang=en'] as $name => $adresse) {
        $seite = $hole($adresse);
        $karte = $seite->getElementById('accessibilityCheck');
        if (!T::check($karte !== null, "{$name}: Karte", $adresse)) {
            continue;
        }
        T::check($karte->closest('form') === null, "{$name}: außerhalb des Formulars, Eingabetaste speichert wie bisher");
        T::check(str_contains($lies($karte->querySelector('[data-accessibility-notice]')), 'kein Nachweis'), "{$name}: fester Hinweis");
        $knopf = $karte->querySelector('[data-accessibility-check]');
        T::check($seite->getElementById($knopf->getAttribute('form')) !== null && $knopf->getAttribute('formtarget') === '_blank', "{$name}: gehört zum Formular");
        T::check($seite->querySelector('script[src*="admin-accessibility"]') !== null, "{$name}: Skript");
    }
    $vorher = $zahl('SELECT COUNT(*) FROM cms_post_revisions') . $pdo->query('SELECT content FROM cms_posts WHERE id = ' . $ids['post'])->fetchColumn();
    $ergebnis = $sende($hole($editor['post']), '[data-accessibility-check]');
    T::same([200, ['Nichtssagender Linktext', 'Bild ohne Alternativtext', 'Nichtssagender Linktext']], [$ergebnis['status'], $funde($ergebnis['seite'])], 'Stand wie gespeichert, mit eigenem Feld');
    T::same('1 Fehler, 2 Hinweise.', $lies($ergebnis['seite']->querySelector('[data-accessibility-status]')), 'Zusammenfassung');
    T::check(str_contains($lies($ergebnis['seite']->querySelector('#cms-main')), 'Block 2') && str_contains($lies($ergebnis['seite']->querySelector('#cms-main')), 'Eigenes Feld'), 'Stelle genannt');
    $ergebnis = $sende($hole($editor['post']), '[data-accessibility-check]', ['content' => $json([$tabelle])]);
    T::same(['Tabelle ohne Kopfzeile', 'Nichtssagender Linktext'], $funde($ergebnis['seite']), 'ungespeicherter Text zählt');
    T::same($vorher, $zahl('SELECT COUNT(*) FROM cms_post_revisions') . $pdo->query('SELECT content FROM cms_posts WHERE id = ' . $ids['post'])->fetchColumn(), 'gespeichert wurde nichts');
    T::same(['Nichtssagender Linktext'], $funde($sende($hole($editor['post'] . '&lang=en'), '[data-accessibility-check]')['seite']), 'englische Ansicht prüft nur Englisch');
    T::same('Nichts gefunden.', $lies($sende($hole($editor['page']), '[data-accessibility-check]')['seite']->querySelector('[data-accessibility-status]')), 'Seite ohne Fund');
    T::same(['Bild ohne Alternativtext', 'Nichtssagender Linktext'], $funde($sende($hole($editor['entry']), '[data-accessibility-check]', ['content_en' => $json([$text('<a href="/en">here</a>')])])['seite']), 'Eintrag: beide Sprachen');
    T::same(['Nichtssagender Linktext'], $funde($sende($hole('/admin/posts?action=edit'), '[data-accessibility-check]', ['content' => $json([$text('<a href="/a">hier</a>')])])['seite']), 'neuer Beitrag');

    // Ausblenden von der Ergebnisseite
    $ergebnis = $sende($hole($editor['entry']), '[data-accessibility-check]');
    $danach = $sende($ergebnis['seite'], '[data-accessibility-finding] button', ['reason' => 'solved']);
    T::same('Fund ausgeblendet.', $lies($danach['seite']->querySelector('[data-accessibility-status]')), 'ausgeblendet');
    $ergebnis = $sende($hole($editor['entry']), '[data-accessibility-check]');
    T::same('Nichts gefunden. 1 Fund ist ausgeblendet.', $lies($ergebnis['seite']->querySelector('[data-accessibility-status]')), 'zählt nicht mehr');
    T::check(str_contains($lies($ergebnis['seite']->querySelector('#cms-main')), 'Ausgeblendet als „Anders gelöst“.'), 'mit Grund');
    T::same('Fund wird wieder angezeigt.', $lies($sende($ergebnis['seite'], '[data-accessibility-finding] button')['seite']->querySelector('[data-accessibility-status]')), 'wieder da');
});

T::run('T454-25, T454-27 Arbeitsfassung im Editor, Bericht bleibt bei der veröffentlichten', static function () use ($hole, $sende, $funde, $editor, $json, $tabelle, $pdo, $ids): void {
    $sende($hole($editor['post']), 'button[name="save_target"][value="draft"]:not([hidden])', ['content' => $json([$tabelle])]);
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_content_drafts WHERE entity_id = {$ids['post']}")->fetchColumn(), 'Arbeitsfassung angelegt');
    $ergebnis = $sende($hole($editor['post']), '[data-accessibility-check]')['seite'];
    T::same(['Tabelle ohne Kopfzeile', 'Nichtssagender Linktext'], $funde($ergebnis), 'Karte prüft die Arbeitsfassung');
    T::check($ergebnis->querySelectorAll('[data-accessibility-finding] form')->length === 1, 'nur der schon bekannte Fund lässt sich ausblenden');
    $bericht = $funde($hole(BERICHT . '?type=post&locale=de'));
    T::same([false, true], [in_array('Tabelle ohne Kopfzeile', $bericht, true), in_array('Bild ohne Alternativtext', $bericht, true)], 'Bericht zeigt die veröffentlichte Fassung');
});

T::run('Rechte, Schutz und Menü', static function () use ($site, $konten, $hole, $sende, $funde, $lies, $ids, $editor, $json, $tabelle, $zahl): void {
    T::same([302, 302], [$site->request(BERICHT, null)['status'], $site->request(BERICHT, $konten['fremd'])['status']], 'Bericht nur mit Recht an Inhalten');
    $seite = $hole(BERICHT, 'redaktion');
    T::same(['Eigener Eintrag'], array_map($lies, iterator_to_array($seite->querySelectorAll('[data-accessibility-content] h2'))), 'nur eigene Einträge');
    T::check($seite->querySelector('[data-accessibility-run]') === null && $seite->querySelector('[data-accessibility-settings]') === null, 'kein Lauf, keine Einstellung');
    $token = $seite->querySelector('#accessibilityBulk input[name="csrf_token"]')?->getAttribute('value') ?? '';
    T::check(str_contains($lies($sende($seite, '#accessibilityBulk button[type="submit"]', ['action' => 'settings'], 'redaktion')['seite']->querySelector('#cms-main .alert-danger')), 'Dafür fehlt dir das Recht.'), 'Einstellung abgelehnt');
    $fremd = $zahl("SELECT f.id FROM cms_accessibility_findings f INNER JOIN cms_accessibility_checks c ON c.id = f.check_id WHERE c.source_id = {$ids['fremd']} AND c.source_type = 'content_entry' LIMIT 1");
    $sende($hole(BERICHT, 'redaktion'), '#accessibilityBulk button[type="submit"]', ['bulk_action' => 'solved', 'ids' => [(string) $fremd]], 'redaktion');
    T::same(0, $zahl('SELECT COUNT(*) FROM cms_accessibility_findings WHERE ignored_at IS NOT NULL'), 'fremder Fund bleibt');

    T::same(['Bild ohne Alternativtext'], $funde($sende($hole($editor['entry'], 'redaktion'), '[data-accessibility-check]', [], 'redaktion')['seite']), 'Karte ohne Adminrolle');
    $token = (string) $hole($editor['entry'], 'redaktion')->querySelector('[data-accessibility-check]')?->getAttribute('value');
    $frage = static fn (string $abfrage, array $werte, ?string $jar): array => $site->request('/admin/accessibility-check?' . $abfrage, $jar, $werte, ['Accept: application/json']);
    $felder = ['accessibility_token' => $token, 'content' => $json([$tabelle])];
    $jar = $konten['redaktion'];
    $antwort = $frage('type=projekte&id=' . $ids['entry'] . '&locale=de', $felder, $jar);
    $daten = json_decode($antwort['body'], true);
    T::same([200, 1, 'table-no-header', 'tabelle_01', 0], [$antwort['status'], $daten['result']['errors'] ?? null, $daten['result']['findings'][0]['rule'] ?? '', $daten['result']['findings'][0]['block_id'] ?? '', $daten['result']['findings'][0]['block_index'] ?? null], 'JSON für das Skript');
    foreach (['projekte&id=' . $ids['fremd'] => 'fremder Eintrag', 'projekte&id=999999' => 'unbekannter Eintrag', 'post&id=' . $ids['post'] => 'Beitrag', 'quatsch&id=0' => 'unbekannte Art'] as $abfrage => $name) {
        T::same(404, $frage('type=' . $abfrage . '&locale=de', $felder, $jar)['status'], 'kein Zugriff: ' . $name);
    }
    T::same(404, $frage('type=projekte&id=' . $ids['entry'] . '&locale=xx', $felder, $jar)['status'], 'unbekannte Sprache');
    T::same(404, $frage('type=projekte&id=' . $ids['entry'] . '&locale=de', ['accessibility_action' => 'ignore', 'finding_id' => (string) $fremd, 'reason' => 'solved'] + $felder, $jar)['status'], 'fremder Fund über den eigenen Eintrag');
    T::same(403, $frage('type=projekte&id=' . $ids['entry'] . '&locale=de', ['accessibility_token' => 'x'] + $felder, $jar)['status'], 'Token nötig');
    T::same(405, $site->request('/admin/accessibility-check', $konten['admin'])['status'], 'nur POST');
    T::check(in_array($site->request('/admin/accessibility-check', $konten['fremd'], $felder)['status'], [302, 303, 403], true), 'ohne Recht zu');

    $eintrag = $hole(BERICHT)->querySelector('a[href$="/admin/accessibility-report"][aria-current="page"]');
    T::check(str_contains($lies($eintrag), 'Barrierefreiheit prüfen'), 'Menüeintrag aktiv', $lies($eintrag));
});

T::run('Schalter', static function () use ($hole, $sende, $meldung, $pdo, $site): void {
    // Ein Haken, den der Browser nicht mitschickt, schaltet aus.
    $wert = static fn (): string => (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'accessibility_check_enabled'")->fetchColumn();
    T::same('Inhalte werden nicht mehr selbsttätig geprüft.', $meldung($sende($hole(BERICHT), '[data-accessibility-settings] button', ['enabled' => ''])['seite']), 'ausgeschaltet');
    $seite = $hole(BERICHT);
    T::check($wert() === '0' && $seite->querySelector('[data-accessibility-off]') !== null && !$seite->querySelector('input[name="enabled"]')->hasAttribute('checked'), 'Hinweis im Bericht');
    T::same('Alle veröffentlichten Inhalte sind geprüft.', $meldung($sende($seite, '[data-accessibility-run] button')['seite']), '„Jetzt prüfen“ geht weiter');
    $sende($hole(BERICHT), '[data-accessibility-settings] button', ['enabled' => '1']);
    T::same('1', $wert(), 'wieder an');

    T::same([], array_values(preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|SQLSTATE|\[ERROR\]/', explode("\n", $site->logs())) ?: []), 'keine Meldung im Protokoll');
});

T::run('Bedienung im Browser bei 390 und 1280 Pixeln', static function () use ($site, $ids, $pdo): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $pdo->exec('DELETE FROM cms_content_drafts');
    putenv('CMS_A11Y_PASSWORD=' . LiveSite::ADMIN_PASSWORD);
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, (string) json_encode($ids), LiveSite::ADMIN_USER, (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
    $fertig = false;
    foreach ($zeilen as $zeile) {
        $ergebnis = json_decode($zeile, true);
        if (is_array($ergebnis) && isset($ergebnis['label'])) {
            T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) ($ergebnis['detail'] ?? ''));
        } else {
            $fertig = $fertig || $zeile === 'fertig';
            if (str_starts_with($zeile, 'axe-core fehlt')) {
                T::info($zeile);
            }
        }
    }
    T::check($code === 0 && $fertig, 'Ablauf vollständig', implode("\n", array_slice($zeilen, -30)));
});

T::run('Vor dem Datenbank-Update', static function () use ($hole, $sende, $pdo, $site, $editor, $lies): void {
    $pdo->exec('DROP TABLE cms_accessibility_findings, cms_accessibility_checks');
    // Der Merker der vorhandenen Tabellen gehört zu einer Website, auf der es sie schon gab.
    array_map(unlink(...), glob($site->dir . '/cache/db_runtime_exists_*') ?: []);
    $seite = $hole(BERICHT);
    T::check($seite->querySelector('[data-accessibility-not-ready] a[href="/admin/updates"]') !== null, 'Bericht nennt das Update', $lies($seite->querySelector('#cms-main')));
    T::same('1 Fehler.', $lies($sende($hole($editor['entry']), '[data-accessibility-check]')['seite']->querySelector('[data-accessibility-status]')), 'Karte prüft auch ohne Tabellen');
});
