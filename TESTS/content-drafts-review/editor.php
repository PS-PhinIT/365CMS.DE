<?php
/** Teil von content-drafts-review: Freigabe und Vorschau in den Editoren über echte Anfragen, mehrere Konten, ohne JavaScript. */

declare(strict_types=1);

$site->request('/');
$konten = [];
foreach (['anna' => [LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD], 'bernd' => ['bernd', 'Pruef-Kennwort-2!'], 'clara' => ['clara', 'Pruef-Kennwort-3!'], 'redakteur' => ['redakteur', 'Redakteur-Live-2026!x'], 'autor' => ['autor', 'Autor-Live-2026!x']] as $name => [$konto, $kennwort]) {
    $konten[$name] = (string) $site->login($konto, $kennwort);
}
['anna' => $anna, 'bernd' => $bernd, 'clara' => $clara, 'redakteur' => $redakteur, 'autor' => $autor] = $konten;
$site->request('/admin/posts', $anna);
$nutzer = static fn (string $name): int => (int) $pdo->query("SELECT id FROM cms_users WHERE username = '{$name}'")->fetchColumn();
$notiz = (int) $pdo->query("SELECT id FROM cms_content_types WHERE slug = 'notiz'")->fetchColumn();
$json = static fn (string ...$absaetze): string => (string) json_encode(['time' => 1, 'blocks' => array_map(static fn (string $text): array => ['id' => 'b' . substr(md5($text), 0, 9), 'type' => 'paragraph', 'data' => ['text' => $text]], $absaetze), 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$einfuegen = static function (string $tabelle, array $werte) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

    return (int) $pdo->lastInsertId();
};
/** Veröffentlichter Inhalt; bei „post/fr“ mit französischer Fassung. */
$neu = static function (string $art = 'post', array $anders = []) use ($einfuegen, $json, $nutzer, $notiz): int {
    static $nummer = 500;
    $n = ++$nummer;
    [$typ, $sprache] = explode('/', $art . '/');
    $werte = $anders + ['title' => "Netz {$n}", 'title_en' => "Net {$n}", 'slug' => "netz-{$n}", 'slug_en' => "net-{$n}", 'content' => $json("Alter Text {$n}"), 'content_en' => $json("Old text {$n}"),
        'status' => 'published', 'author_id' => $nutzer(LiveSite::ADMIN_USER), 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05'];
    $id = match ($typ) {
        'post' => $einfuegen('posts', $werte + ['published_at' => '2024-02-03 04:05:06']),
        'page' => $einfuegen('pages', $werte),
        'content_entry' => $einfuegen('content_entries', $werte + ['content_type_id' => $notiz, 'published_at' => '2024-02-03 04:05:06']),
        'kb_entry' => $einfuegen('kb_entries', ['title' => "Wort {$n}", 'keyword' => "Wort{$n}", 'slug' => "wort-{$n}", 'is_active' => 1, 'content' => $json("Allgemein {$n}")]),
    };
    if ($sprache !== '') {
        $einfuegen('content_translations', ['site_id' => 1, 'entity_type' => $typ, 'entity_id' => $id, 'locale' => $sprache, 'slug' => "reseau-{$n}", 'title' => "Reseau {$n}", 'content_json' => $json("Ancien texte {$n}"), 'excerpt' => 'Ancien extrait', 'status' => 'published', 'method' => 'edit',
            'published_at' => '2024-02-03 04:05:06', 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05'] + ($typ === 'content_entry' ? ['scope_id' => $notiz] : []));
    }

    return $id;
};
$oeffne = static fn (string $art, int $id, string $jar): Fenster => new Fenster($id, $jar, 'de', $art);
$fassung = static function (string $art, int $id) use ($pdo): ?array {
    [$typ, $sprache] = explode('/', $art . '/');
    $zeile = $pdo->query("SELECT * FROM cms_content_drafts WHERE entity_type = '{$typ}' AND locale = '{$sprache}' AND entity_id = {$id}")->fetch(PDO::FETCH_ASSOC);

    return $zeile !== false ? ['felder' => json_decode((string) $zeile['fields_json'], true)] + $zeile : null;
};
$titel = static function (string $art, int $id) use ($pdo): string {
    [$typ, $sprache] = explode('/', $art . '/');

    return (string) $pdo->query($sprache !== '' ? "SELECT title FROM cms_content_translations WHERE entity_type = '{$typ}' AND locale = '{$sprache}' AND entity_id = {$id}" : 'SELECT title FROM cms_' . ['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries', 'kb_entry' => 'kb_entries'][$typ] . " WHERE id = {$id}")->fetchColumn();
};
$knoepfe = static fn (Fenster $f): array => array_column($f->knoepfe, 'text');
// Nur eine Person bearbeitet; die Sperre ist hier nicht das Thema.
$frei = static fn () => $pdo->exec('UPDATE cms_content_edit_locks SET user_id = 0');
$link = static fn (Fenster $f): string => preg_match('~(/(?:[a-z]{2}/)?preview/[A-Za-z0-9_-]+)~', $f->html, $treffer) === 1 ? $treffer[1] : '';

T::run('Einreichen, zurückgeben und freigeben', static function () use ($neu, $oeffne, $autor, $redakteur, $clara, $bernd, $nutzer, $fassung, $titel, $knoepfe, $frei, $pdo, $site): void {
    // Beiträge und Seiten bearbeitet in der Verwaltung nur die Administration, eigene Einträge auch der Autor ohne Freigaberecht.
    foreach (['post' => ['/admin/posts', '/blog/', $clara, $bernd, 'Bernd'], 'page' => ['/admin/pages', '/', $clara, $bernd, 'Bernd'], 'content_entry' => ['/admin/content-entries?type=notiz', '/notizen/', $autor, $redakteur, 'Redakteur']] as $art => [$liste, $pfad, $schreibt, $prueft, $name]) {
        $id = $neu($art, $schreibt === $autor ? ['author_id' => $nutzer('autor')] : []);
        $adresse = $pfad . $pdo->query('SELECT slug FROM cms_' . ['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries'][$art] . " WHERE id = {$id}")->fetchColumn();
        $a = $oeffne($art, $id, $schreibt);
        // Der verborgene Hinweis enthält die Schaltfläche immer, ohne Freigaberecht steht sie zusätzlich bei den Aktionen.
        T::same($schreibt === $autor ? 2 : 1, count(array_keys($knoepfe($a), 'Zur Prüfung einreichen', true)), "{$art}: „Zur Prüfung einreichen“ ohne Freigaberecht gleich bei den Aktionen");
        $schreibt === $autor || $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Entwurf davon']);
        $a->druecke('Zur Prüfung einreichen', ['title' => 'Vorschlag', 'draft_comment' => 'Bitte <script>alert(1)</script> ansehen']);
        T::check($a->erledigt && str_contains($a->html, 'Änderung zur Prüfung eingereicht.'), "{$art}: eingereicht", $a->text());
        T::same(['pending', 'Vorschlag', false], [$fassung($art, $id)['status'] ?? null, $fassung($art, $id)['felder']['title'] ?? null, $titel($art, $id) === 'Vorschlag'], "{$art}: Eingaben gespeichert, öffentlich unverändert");
        T::check(!str_contains($site->request($adresse)['body'], 'Vorschlag'), "{$art}: Besucher sehen nichts davon");
        T::check(in_array('Einreichung zurückziehen', $knoepfe($a), true) && !in_array('Freigeben und veröffentlichen', $knoepfe($a), true), "{$art}: einreichende Person zieht zurück, gibt nicht frei", implode(' | ', $knoepfe($a)));
        $frei();
        $r = $oeffne($art, $id, $prueft);
        T::check(str_contains($r->text(), 'Eingereicht am') && str_contains($r->html, 'Bitte &lt;script&gt;alert(1)&lt;/script&gt; ansehen') && !str_contains($r->html, '<script>alert(1)'), "{$art}: Kommentar maskiert");
        T::check(array_intersect(['Änderungen veröffentlichen', 'Einreichung zurückziehen', 'Zur Prüfung einreichen'], $knoepfe($r)) === [] && in_array('Zurückgeben', $knoepfe($r), true), "{$art}: prüfende Person gibt frei oder zurück", implode(' | ', $knoepfe($r)));
        $uebersicht = $site->request($liste, $prueft)['body'];
        T::check(str_contains($uebersicht, 'Änderung in Prüfung'), "{$art}: Kennzeichen in der Liste");
        $gefiltert = $site->request($liste . (str_contains($liste, '?') ? '&' : '?') . 'status=pending', $prueft)['body'];
        T::check(preg_match('/action=edit(?:&amp;|&)id=' . $id . '\b/', $gefiltert) === 1, "{$art}: im Filter „Zur Prüfung“");

        $r->druecke('Zurückgeben');
        T::check(!$r->erledigt && str_contains($r->html, 'Schreib kurz dazu') && $fassung($art, $id)['status'] === 'pending', "{$art}: Zurückgeben ohne Kommentar fragt nach");
        $r->druecke('Zurückgeben', ['draft_comment' => 'Quelle fehlt']);
        T::check($r->erledigt && str_contains($r->html, 'Änderung zurückgegeben.') && $fassung($art, $id)['status'] === 'draft', "{$art}: zurückgegeben", $r->text());
        $frei();
        $a = $oeffne($art, $id, $schreibt);
        T::check(preg_match('/Zurückgegeben am \d\d\.\d\d\.\d{4} \d\d:\d\d von ' . $name . '\./', $a->text()) === 1 && str_contains($a->text(), 'Quelle fehlt'), "{$art}: Autor liest den Grund", $a->text());
        $a->druecke('Zur Prüfung einreichen', ['title' => 'Vorschlag mit Quelle']);
        $frei();
        $r = $oeffne($art, $id, $prueft);
        $zweites = $oeffne($art, $id, $prueft);
        $r->druecke('Freigeben und veröffentlichen', ['draft_comment' => 'Passt']);
        T::check($r->erledigt && $titel($art, $id) === 'Vorschlag mit Quelle' && $fassung($art, $id) === null, "{$art}: freigegeben und veröffentlicht", $r->text());
        T::check(str_contains($site->request($adresse)['body'], 'Vorschlag mit Quelle'), "{$art}: jetzt öffentlich");
        $zweites->druecke('Freigeben und veröffentlichen');
        T::check(str_contains($zweites->html, 'Es gibt keine Arbeitsfassung mehr.'), "{$art}: zweites Fenster erfährt, dass es nichts mehr freizugeben gibt", $zweites->text());
        T::check($titel($art, $id) === 'Vorschlag mit Quelle' && (int) $pdo->query("SELECT COUNT(*) FROM cms_content_workflow_events WHERE content_type = '" . ($art === 'content_entry' ? 'notiz' : $art) . "' AND content_id = {$id} AND action = 'draft_approved'")->fetchColumn() === 1, "{$art}: doppelte Freigabe wirkt einmal");
    }
});

T::run('Französische Fassung in Prüfung', static function () use ($neu, $oeffne, $clara, $bernd, $fassung, $titel, $knoepfe, $site): void {
    $id = $neu('post/fr');
    $f = $oeffne('post/fr', $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Zwischenstand'])->druecke('Zur Prüfung einreichen', ['title' => 'Nouveau titre', 'draft_comment' => 'Nur Titel']);
    T::same(['pending', null], [$fassung('post/fr', $id)['status'] ?? null, $fassung('post', $id)], 'nur die Sprachfassung wartet');
    T::check(str_contains($f->text(), 'Verlauf') && str_contains($f->text(), 'Änderung eingereicht'), 'Verlauf der Sprachfassung', $f->text());
    T::check(str_contains($site->request('/admin/translations?type=post', $bernd)['body'], 'Änderung in Prüfung'), 'Kennzeichen in „Übersetzungen“');
    T::check(!str_contains($oeffne('post', $id, $bernd)->text(), 'In Prüfung'), 'deutscher Editor zeigt keine Prüfung');
    $dashboard = $site->request('/admin', $bernd)['body'];
    T::check(str_contains($dashboard, 'dashboard-pending-reviews') && str_contains($dashboard, 'Änderung in Prüfung') && str_contains($dashboard, 'locale=fr'), 'Dashboard nennt die Änderung und führt zur Sprachfassung');
    $b = $oeffne('post/fr', $id, $bernd);
    T::check(in_array('Freigeben und veröffentlichen', $knoepfe($b), true), 'andere Person darf freigeben', implode(' | ', $knoepfe($b)));
    $b->druecke('Freigeben und veröffentlichen');
    T::same(['Nouveau titre', null, true], [$titel('post/fr', $id), $fassung('post/fr', $id), $b->erledigt], 'freigegeben');
    T::check(str_contains($b->text(), 'Änderung freigegeben') || str_contains($site->request('/fr/blog/' . $b->wert('slug'))['body'], 'Nouveau titre'), 'öffentlich');
});

T::run('Freigabe nur für den gezeigten Stand', static function () use ($neu, $oeffne, $clara, $bernd, $fassung, $titel, $frei, $json): void {
    foreach (['post', 'page', 'content_entry', 'post/fr'] as $art) {
        $id = $neu($art);
        $alt = $titel($art, $id);
        $c = $oeffne($art, $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Zwischenstand'])->druecke('Zur Prüfung einreichen', ['title' => 'Harmlos']);
        $frei();
        $b = $oeffne($art, $id, $bernd);
        $frei();
        $c->druecke('Arbeitsfassung speichern', ['title' => 'Untergeschoben']);
        if ($fassung($art, $id)['status'] !== 'pending') {
            $frei();
            $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen');
        }
        $frei();
        $b->druecke('Freigeben und veröffentlichen');
        T::check(!$b->erledigt && $titel($art, $id) === $alt && str_contains($b->html, 'Die Arbeitsfassung wurde inzwischen geändert.'), "{$art}: geänderter Stand wird nicht freigegeben", $b->text());
        T::same('Untergeschoben', $b->wert('title'), "{$art}: der jetzige Stand steht zum Prüfen da");
        $b->druecke('Freigeben und veröffentlichen');
        T::same([true, 'Untergeschoben'], [$b->erledigt, $titel($art, $id)], "{$art}: nach dem Ansehen geht es");

        $id = $neu($art);
        $oeffne($art, $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Zwischenstand'])->druecke('Zur Prüfung einreichen', ['title' => 'Zu prüfen']);
        $frei();
        $b = $oeffne($art, $id, $bernd)->druecke('Freigeben und veröffentlichen', ['title' => 'Noch schnell geändert']);
        T::check(!$b->erledigt && $b->wert('title') === 'Noch schnell geändert' && $fassung($art, $id)['felder']['title'] === 'Zu prüfen' && $titel($art, $id) !== 'Noch schnell geändert', "{$art}: eigene Eingaben werden nicht ungeprüft veröffentlicht und bleiben stehen", $b->text());
    }
});

T::run('Veröffentlichter Text wurde während der Prüfung geändert', static function () use ($neu, $oeffne, $clara, $bernd, $anna, $titel, $frei, $pdo, $knoepfe): void {
    $id = $neu();
    $oeffne('post', $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Zwischenstand'])->druecke('Zur Prüfung einreichen', ['title' => 'Aus der Fassung', 'meta_title' => 'Neuer Metatitel']);
    $pdo->exec("UPDATE cms_posts SET title = 'Zwischendurch geändert', updated_at = '2024-05-05 05:05:05' WHERE id = {$id}");
    $frei();
    $b = $oeffne('post', $id, $bernd);
    for ($schritt = 1; $schritt <= 3 && !$b->erledigt; $schritt++) {
        preg_match_all('/name="(draft_choice\[[^"]+\])"/', $b->html, $treffer);
        $b->druecke('Freigeben und veröffentlichen', array_fill_keys(array_map(html_entity_decode(...), $treffer[1]), 'draft'));
    }
    T::same([true, 'Aus der Fassung'], [$b->erledigt, $titel('post', $id)], 'Rückfrage beantwortet, in höchstens drei Schritten freigegeben');
    T::check($schritt <= 4, 'Schritte: ' . ($schritt - 1), implode(' | ', $knoepfe($b)));
});

T::run('Speichern während der Prüfung', static function () use ($neu, $oeffne, $autor, $clara, $nutzer, $fassung, $frei): void {
    $id = $neu('content_entry', ['author_id' => $nutzer('autor')]);
    $a = $oeffne('content_entry', $id, $autor)->druecke('Zur Prüfung einreichen', ['title' => 'Erster Vorschlag']);
    $beitrag = $neu();
    $oeffne('post', $beitrag, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Vorschlag'])->druecke('Zur Prüfung einreichen')->autosave(['title' => 'Automatisch gespeichert']);
    T::same(['pending', 'Automatisch gespeichert'], [$fassung('post', $beitrag)['status'], $fassung('post', $beitrag)['felder']['title']], 'automatisches Speichern lässt die Einreichung stehen');
    $a->druecke('Arbeitsfassung speichern', ['title' => 'Zweiter Vorschlag']);
    T::check($a->erledigt && str_contains($a->html, 'Die Einreichung ist damit zurückgezogen') && $fassung('content_entry', $id)['status'] === 'draft', 'Speichern über die Schaltfläche zieht sie zurück und sagt es', $a->text());
    $a->druecke('Zur Prüfung einreichen')->druecke('Einreichung zurückziehen', ['title' => 'Beim Zurückziehen getippt']);
    T::same([true, 'draft', 'Beim Zurückziehen getippt'], [$a->erledigt, $fassung('content_entry', $id)['status'], $fassung('content_entry', $id)['felder']['title']], 'Zurückziehen behält Eingaben');
    $leer = $neu('content_entry', ['author_id' => $nutzer('autor')]);
    $frei();
    $f = $oeffne('content_entry', $leer, $autor)->druecke('Zur Prüfung einreichen');
    T::check(!$f->erledigt && str_contains($f->html, 'Nicht eingereicht.') && $fassung('content_entry', $leer) === null, 'ohne Änderung nichts einzureichen', $f->text());
});

T::run('Zurückziehen, nachdem schon entschieden ist', static function () use ($neu, $oeffne, $clara, $bernd, $fassung, $titel, $frei): void {
    foreach (['post', 'page', 'content_entry', 'post/fr'] as $art) {
        $id = $neu($art);
        $a = $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen', ['title' => 'Vorschlag']);
        $frei();
        $r = $oeffne($art, $id, $bernd)->druecke('Zurückgeben', ['draft_comment' => 'Bitte kürzen']);
        T::check($r->erledigt, "{$art}: zurückgegeben", $r->text());
        $frei();
        $davor = $fassung($art, $id);
        $a->druecke('Einreichung zurückziehen', ['title' => 'Noch getippt']);
        T::check(!$a->erledigt && str_contains($a->html, 'nicht zur Prüfung eingereicht'), "{$art}: abgelehnt mit Grund", $a->text());
        T::same('Noch getippt', $a->wert('title'), "{$art}: Eingabe steht noch im Editor");
        T::same([$davor, false], [$fassung($art, $id), $titel($art, $id) === 'Noch getippt'], "{$art}: die Ablehnung ändert nichts");
        $a->druecke('Arbeitsfassung speichern');
        T::same('Noch getippt', $fassung($art, $id)['felder']['title'] ?? null, "{$art}: danach lässt sie sich speichern");
    }
});

T::run('Vorschau-Links', static function () use ($neu, $oeffne, $clara, $bernd, $fassung, $titel, $link, $site, $pdo, $frei, $json, $knoepfe): void {
    $aufrufe = static fn (int $id): int => (int) $pdo->query("SELECT views FROM cms_posts WHERE id = {$id}")->fetchColumn();
    foreach (['post' => ['Vorschau-Link anlegen'], 'page' => ['Vorschau-Link anlegen'], 'content_entry' => ['Vorschau-Link anlegen (Deutsch)', 'Vorschau-Link anlegen (English)'], 'post/fr' => ['Vorschau-Link anlegen'], 'page/fr' => ['Vorschau-Link anlegen'], 'content_entry/fr' => ['Vorschau-Link anlegen']] as $art => $texte) {
        $id = $neu($art);
        $sprache = explode('/', $art . '/')[1];
        // Ein Link aus der Zeit vor der Arbeitsfassung zeigt weiter die gespeicherte Fassung.
        $typ = ['post' => 'post', 'page' => 'page', 'content_entry' => 'notiz'][explode('/', $art)[0]];
        $haupt = 'cms_' . ['post' => 'posts', 'page' => 'pages', 'notiz' => 'content_entries'][$typ] . " SET status = '%s' WHERE id = {$id}";
        $pdo->exec('UPDATE ' . sprintf($haupt, 'draft'));
        $token = trim(explode('@@', $site->runPhp("\\CMS\\Bootstrap::instance(); echo '@@' . \\CMS\\Services\\Content\\ContentWorkflow::instance()->createPreviewLink('{$typ}', {$id}, 1)['url'] . '@@';"))[1] ?? '');
        $pdo->exec('UPDATE ' . sprintf($haupt, 'published'));
        $alt = (string) parse_url($token, PHP_URL_PATH);
        $neuerTitel = 'Vorschau ' . strtr($art, '/_', '  ');
        $f = $oeffne($art, $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => $neuerTitel] + ($art === 'content_entry' ? ['title_en' => 'Preview new'] : []));
        foreach ($texte as $text) {
            $f->druecke($text);
            $adresse = $link($f);
            $erwartet = str_contains($text, 'English') ? 'Preview new' : $neuerTitel;
            $antwort = $site->request($adresse);
            T::check($adresse !== '' && $antwort['status'] === 200 && str_contains($antwort['body'], $erwartet), "{$art}: {$text} zeigt die Arbeitsfassung ohne Anmeldung", $adresse . ' ' . $antwort['status']);
            T::check(str_starts_with($adresse, str_contains($text, 'English') ? '/en/preview/' : ($sprache !== '' ? "/{$sprache}/preview/" : '/preview/')) && preg_match('/<html[^>]*lang="' . ($sprache !== '' ? $sprache : (str_contains($text, 'English') ? 'en' : 'de')) . '/', $antwort['body']) === 1, "{$art}: richtige Sprache", $adresse);
            $kopf = array_map(static fn (array $werte): string => implode(', ', $werte), $antwort['headers']);
            T::check(str_contains($kopf['x-robots-tag'] ?? '', 'noindex') && preg_match('/no-store|private/', $kopf['cache-control'] ?? '') === 1 && !str_contains($kopf['cache-control'] ?? '', 'public'), "{$art}: noindex und nicht zwischengespeichert", ($kopf['x-robots-tag'] ?? '-') . ' / ' . ($kopf['cache-control'] ?? '-'));
        }
        $alteAntwort = $site->request($alt);
        T::check($alt !== '' && $alteAntwort['status'] === 200 && !str_contains($alteAntwort['body'], $neuerTitel), "{$art}: alter Link zeigt die Arbeitsfassung nie", $alt . ' ' . $alteAntwort['status']);
        $falsch = $site->request(substr($adresse, 0, -1) . (str_ends_with($adresse, '0') ? '1' : '0'));
        T::check($falsch['status'] === 404 && !str_contains($falsch['body'], $neuerTitel), "{$art}: falsches Token 404", $adresse . ' ' . $falsch['status'] . ' ' . $falsch['location']);
        if ($art === 'post') {
            T::same(0, $aufrufe($id), 'kein Aufruf gezählt');
            $gespeichert = (string) json_encode($pdo->query('SELECT * FROM cms_content_preview_links')->fetchAll(PDO::FETCH_ASSOC));
            T::check(!str_contains($gespeichert, basename($adresse)), 'Token steht nur als Prüfsumme in der Datenbank');
            $en = new Fenster($id, $clara, 'en', 'post');
            $en->druecke('Arbeitsfassung speichern', ['title_en' => 'English preview']);
            $en->druecke('Vorschau-Link anlegen');
            $englisch = $site->request($link($en));
            T::check(str_starts_with($link($en), '/en/preview/') && str_contains($englisch['body'], 'English preview'), 'englischer Editor: Link in Englisch', $link($en) . ' ' . $englisch['status']);
            $um = $site->request('/preview/' . basename($link($en)));
            T::same([302, $link($en)], [$um['status'], (string) parse_url($um['location'], PHP_URL_PATH)], 'andere Sprachadresse leitet auf die des Links um');
        }
        // Ende je nach Art auf einem anderen Weg
        if ($art === 'post' || $art === 'post/fr') {
            $f = $oeffne($art, $id, $clara)->druecke('Änderungen veröffentlichen');
            T::same($neuerTitel, $titel($art, $id), "{$art}: veröffentlicht");
        } elseif ($art === 'page') {
            $pdo->exec("UPDATE cms_content_preview_links SET expires_at = '2024-01-01 00:00:00' WHERE draft = 1 AND content_type = 'page' AND content_id = {$id}");
        } elseif ($art === 'content_entry') {
            $anzahl = array_values(array_filter($knoepfe($f), static fn (string $text): bool => str_starts_with($text, 'Vorschau-Links widerrufen')))[0] ?? '';
            T::same('Vorschau-Links widerrufen (2)', $anzahl, 'beide Links gezählt');
            $f->druecke($anzahl);
        } else {
            $ziel = $oeffne($art, $id, $clara);
            $ziel->druecke('Ja, verwerfen');
            T::same(null, $fassung($art, $id), "{$art}: verworfen");
        }
        T::same(404, $site->request($adresse)['status'], "{$art}: danach 404");
        T::same(200, $site->request($alt)['status'], "{$art}: alter Link gilt weiter");
        if ($art === 'post') {
            $frei();
            $oeffne('post', $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Nächste Fassung']);
            T::same(404, $site->request($adresse)['status'], 'auch für die nächste Arbeitsfassung');
        }
    }
});

T::run('Schaltfläche „Vorschau“', static function () use ($neu, $oeffne, $clara, $autor, $site, $fassung): void {
    foreach (['post' => 'de', 'page' => 'de', 'content_entry' => 'en', 'post/fr' => 'fr'] as $art => $sprache) {
        $id = $neu($art);
        $f = $oeffne($art, $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Im Fenster'] + ($art === 'content_entry' ? ['title_en' => 'In the window'] : []));
        $dokument = \Dom\HTMLDocument::createFromString($f->html, LIBXML_NOERROR);
        $formular = $dokument->getElementById('draftPreviewForm');
        T::check($formular !== null && $formular->getAttribute('target') === '_blank' && $dokument->querySelector('form form') === null && $dokument->querySelector('button[form="draftPreviewForm"][value="' . $sprache . '"]') !== null, "{$art}: eigenes Formular und Schaltfläche");
        $post = ['locale' => $sprache];
        foreach ($formular?->querySelectorAll('input') ?? [] as $feld) {
            $post[(string) $feld->getAttribute('name')] = (string) $feld->getAttribute('value');
        }
        $antwort = $site->request('/admin/post-editor-api', $clara, $post);
        $ansicht = $site->request((string) parse_url($antwort['location'], PHP_URL_PATH));
        T::check($antwort['status'] === 303 && str_contains($ansicht['body'], $sprache === 'en' ? 'In the window' : 'Im Fenster'), "{$art}: zeigt die Arbeitsfassung", $antwort['status'] . ' ' . $antwort['location'] . ' ' . $ansicht['status']);
        $ohne = $site->request('/admin/post-editor-api', $clara, ['csrf_token' => 'falsch'] + $post);
        T::check(!in_array($ohne['status'], [200, 303], true) && $ohne['location'] === '', "{$art}: ohne gültiges Token nichts", (string) $ohne['status']);
        T::check(!in_array($site->request('/admin/post-editor-api?' . http_build_query($post), $clara)['status'], [303], true), "{$art}: nicht über GET");
        if ($art === 'post') {
            $fremd = $oeffne('post', $neu('post', ['author_id' => (int) Fenster::$site->pdo()->query("SELECT id FROM cms_users WHERE username = 'autor'")->fetchColumn()]), $autor);
            preg_match('/data-api-token="([^"]+)"/', $fremd->html, $treffer);
            $antwort = $site->request('/admin/post-editor-api', $autor, ['csrf_token' => $treffer[1] ?? ''] + $post);
            T::check(preg_match('/^(4\d\d|302)$/', (string) $antwort['status']) === 1 && !str_contains($antwort['body'], 'Im Fenster') && !str_contains($antwort['location'], 'preview'), 'fremder Beitrag: keine Vorschau für den Autor', $antwort['status'] . ' ' . $antwort['body']);
        }
    }
});

T::run('Rechte, CSRF und selbst gebaute Anfragen', static function () use ($neu, $oeffne, $clara, $bernd, $autor, $nutzer, $fassung, $titel, $frei, $site): void {
    $ziele = ['post' => '/admin/posts', 'page' => '/admin/pages', 'content_entry' => '/admin/content-entries?type=notiz', 'post/fr' => '/admin/translations'];
    foreach ($ziele as $art => $ziel) {
        $id = $neu($art, ['author_id' => $nutzer('autor')]);
        $alt = $titel($art, $id);
        $oeffne($art, $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Zwischenstand'])->druecke('Zur Prüfung einreichen', ['title' => 'Wartet']);
        foreach (['approve', 'return', 'withdraw', 'submit', 'preview_link:de'] as $schritt) {
            $post = ['id' => (string) $id, 'draft_workflow' => $schritt, '_action' => 'save', 'type' => 'post', 'locale' => 'fr', 'draft_comment' => 'x', 'csrf_token' => 'falsch'];
            $site->request($ziel, $bernd, $post);
        }
        T::same(['pending', $alt], [$fassung($art, $id)['status'], $titel($art, $id)], "{$art}: ohne CSRF-Token passiert nichts");
        $frei();
        $a = $oeffne($art, $id, $autor);
        if ($a->status === 200 && $a->knoepfe !== []) {
            foreach (['approve', 'return'] as $schritt) {
                $a->druecke('Arbeitsfassung speichern', ['draft_workflow' => $schritt, 'draft_comment' => 'x']);
                T::same([false, 'pending', $alt], [$a->erledigt, $fassung($art, $id)['status'], $titel($art, $id)], "{$art}: Autor kann „{$schritt}“ nicht unterschieben");
            }
            $a->druecke('Arbeitsfassung speichern', ['save_target' => 'publish']);
            T::same($alt, $titel($art, $id), "{$art}: auch Veröffentlichen nicht");
        }
        $unbekannt = $oeffne($art, $neu($art), $clara);
        $unbekannt->druecke('Als Arbeitsfassung speichern', ['draft_workflow' => 'kaputt', 'title' => 'Bleibt stehen']);
        T::check(!$unbekannt->erledigt && $titel($art, $unbekannt->id) !== 'Bleibt stehen', "{$art}: unbekannter Schritt veröffentlicht nichts", $unbekannt->text());
    }
    $id = $neu('kb_entry');
    $f = $oeffne('kb_entry', $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Ohne Prüfung']);
    T::check(!str_contains($f->html, 'data-draft-review') && !str_contains($f->html, 'draftPreviewForm') && !str_contains($f->html, 'content_drafts.'), 'Wissensdatenbank: weder Freigabe noch Vorschau');
    $f->druecke('Arbeitsfassung speichern', ['draft_workflow' => 'submit']);
    T::same('draft', $fassung('kb_entry', $id)['status'], 'Wissensdatenbank: Einreichen auch von Hand nicht');
});

T::run('Vergleich maskiert', static function () use ($neu, $oeffne, $clara, $bernd, $frei): void {
    $id = $neu();
    $oeffne('post', $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Zwischenstand'])->druecke('Zur Prüfung einreichen', ['title' => '"><img src=x onerror=alert(2)>', 'excerpt' => '<script>alert(3)</script>']);
    $frei();
    $b = $oeffne('post', $id, $bernd);
    T::check(!str_contains($b->html, '<img src=x') && !str_contains($b->html, '<script>alert(3)'), 'kein eingeschleustes HTML');
});

T::run('Kalender und Mitteilung', static function () use ($site, $bernd, $pdo, $neu, $oeffne, $clara): void {
    $id = $neu('post', ['planned_at' => date('Y-m-d 12:00:00', time() + 86400)]);
    $oeffne('post', $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Zwischenstand'])->druecke('Zur Prüfung einreichen', ['title' => 'Im Kalender']);
    $seite = $site->request('/admin/editorial-calendar', $bernd)['body'];
    T::check(str_contains($seite, 'Änderung in Prüfung'), 'Text für den Kalender', mb_substr(strip_tags($seite), 0, 200));
    $zeile = $pdo->query('SELECT n.* FROM cms_notifications n JOIN cms_users u ON u.id = n.user_id WHERE u.username = \'bernd\' ORDER BY n.id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
    T::check(str_contains((string) json_encode($zeile, JSON_UNESCAPED_UNICODE), 'Änderung zur Prüfung: Beitrag'), 'Mitteilung an prüfende Person', (string) json_encode($zeile));
});

T::run('Im Browser', static function () use ($neu, $site): void {
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    if ($node === '' || trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) !== 'ok') {
        T::info('Browserteil übersprungen: node mit playwright nicht verfügbar');

        return;
    }
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, 'Pruef-Kennwort-3!', 'Pruef-Kennwort-2!', (string) $neu(), (string) $neu('page'), (string) $neu('content_entry'), (string) $neu('post/fr'), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
    foreach ($zeilen as $zeile) {
        $ergebnis = json_decode($zeile, true);
        if (isset($ergebnis['label'])) {
            T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) $ergebnis['detail']);
        }
    }
    T::check($code === 0 && in_array('fertig', $zeilen, true), 'Ablauf vollständig', implode("\n", array_slice($zeilen, -8)));
});

T::run('Keine PHP-Meldungen', static function () use ($site): void {
    $meldungen = array_values(array_filter(explode("\n", $site->logs()), static fn (string $zeile): bool => preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', $zeile) === 1));
    T::same([], array_slice($meldungen, 0, 5), 'Protokoll sauber');
});
