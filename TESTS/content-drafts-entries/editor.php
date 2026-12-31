<?php
/** Teil von content-drafts-entries: beide Editoren über echte Anfragen, mehrere Konten, ohne JavaScript. */

declare(strict_types=1);

$site->request('/');
$anna = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$bernd = (string) $site->login('bernd', 'Pruef-Kennwort-2!');
$pdo->exec("UPDATE cms_users SET display_name = 'Bernd Beispiel' WHERE username = 'bernd'");
$pdo->exec("UPDATE cms_users SET role = 'editor' WHERE username = 'redakteur'");
$nutzer = static fn (string $name): int => (int) $pdo->query("SELECT id FROM cms_users WHERE username = '{$name}'")->fetchColumn();
$notiz = (int) $pdo->query("SELECT id FROM cms_content_types WHERE slug = 'notiz'")->fetchColumn();
$tabellen = ['content_entry' => 'cms_content_entries', 'kb_entry' => 'cms_kb_entries'];
$json = static fn (string ...$absaetze): string => (string) json_encode(['time' => 1, 'blocks' => array_map(static fn (string $text): array => ['id' => 'b' . substr(md5($text), 0, 9), 'type' => 'paragraph', 'data' => ['text' => $text]], $absaetze), 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$neu = static function (string $art, array $anders = []) use ($pdo, $json, $nutzer, $notiz, $tabellen): int {
    static $nummer = 0;
    $n = ++$nummer;
    $werte = $anders + ['title' => "Netz {$n}", 'slug' => "netz-{$n}", 'excerpt' => 'Alter Auszug', 'content' => $json("Alter Text {$n}"), 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05'] + ($art === 'kb_entry'
        ? ['keyword' => "Netzwort{$n}", 'is_active' => 1]
        : ['content_type_id' => $notiz, 'title_en' => "Web {$n}", 'slug_en' => "web-{$n}", 'content_en' => $json("Old text {$n}"), 'status' => 'published', 'author_id' => $nutzer(LiveSite::ADMIN_USER), 'published_at' => '2024-02-03 04:05:06']);
    $pdo->prepare("INSERT INTO {$tabellen[$art]} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

    return (int) $pdo->lastInsertId();
};
$zeile = static fn (string $art, int $id): array => $pdo->query("SELECT * FROM {$tabellen[$art]} WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC) ?: [];
$fassung = static function (string $art, int $id) use ($pdo): ?array {
    $json = $pdo->query("SELECT fields_json FROM cms_content_drafts WHERE entity_type = '{$art}' AND entity_id = {$id}")->fetchColumn();

    return $json !== false ? json_decode((string) $json, true) : null;
};
$oeffne = static fn (string $art, int $id, string $jar): Fenster => new Fenster($id, $jar, 'de', $art);
$liste = ['content_entry' => '/admin/content-entries?type=notiz', 'kb_entry' => '/admin/knowledgebase?section=entries'];
$adresse = ['content_entry' => '/notizen/', 'kb_entry' => '/kb/'];
/** Jede Prüfung mit beiden Editoren */
$beide = static function (string $titel, Closure $pruefung): void {
    foreach (['content_entry' => 'Eintrag', 'kb_entry' => 'Wissensdatenbank'] as $art => $name) {
        T::run($titel . ': ' . $name, static fn () => $pruefung($art));
    }
};

$beide('Schaltflächen je Zustand', static function (string $art) use ($neu, $anna, $oeffne, $site): void {
    $offen = $oeffne($art, $neu($art), $anna);
    T::same(['Aktualisieren', 'Als Arbeitsfassung speichern'], $art === 'kb_entry' ? array_reverse($offen->kopf()) : $offen->kopf(), 'veröffentlicht ohne Fassung');
    T::check(str_contains($offen->html, 'id="contentDraftPanel" aria-labelledby="contentDraftTitle" hidden') && str_contains($offen->html, 'css/admin-editor-tools'), 'Hinweis verborgen, Stildatei geladen');
    $entwurf = $oeffne($art, $neu($art, $art === 'kb_entry' ? ['is_active' => 0] : ['status' => 'draft']), $anna);
    T::same(['Speichern'], $entwurf->kopf(), 'nicht öffentlich: wie bisher');
    T::check(!str_contains($entwurf->html, 'draft_version') && !str_contains($entwurf->html, 'contentDraftPanel'), 'nichts von Arbeitsfassungen');
    $leer = $site->request($art === 'kb_entry' ? '/admin/knowledgebase?section=edit' : '/admin/content-entries?type=notiz&action=edit', $anna)['body'];
    T::check(str_contains($leer, 'name="title"') && !str_contains($leer, 'contentDraftPanel') && !str_contains($leer, 'save_target'), 'neuer Eintrag wie bisher');
});

$beide('Speichern, vergleichen, veröffentlichen', static function (string $art) use ($neu, $anna, $oeffne, $zeile, $fassung, $site, $json, $liste, $adresse): void {
    $id = $neu($art);
    $vorher = $zeile($art, $id);
    $slug = $vorher['slug'];
    $eingaben = ['title' => 'Neuer Titel ' . $art, 'slug' => 'netz-umbenannt', 'content' => $json('Neuer Text'), 'excerpt' => 'Neuer Auszug', 'custom_fields[hinweis]' => 'Neuer Hinweis']
        + ($art === 'kb_entry' ? ['synonyms' => 'Neues Synonym', 'priority' => '7', 'expires_date' => '2098-01-01', 'expires_time' => '10:00', 'review_due_date' => '2097-01-01'] : ['title_en' => 'New title', 'excerpt_en' => 'New excerpt']);
    $f = $oeffne($art, $id, $anna)->druecke('Als Arbeitsfassung speichern', $eingaben);
    T::same($vorher, $zeile($art, $id), 'veröffentlicht bleibt, was war');
    foreach (array_diff_key($eingaben, ['content' => 1]) as $feld => $wert) {
        T::same($wert, $f->wert($feld), "Editor zeigt die Fassung: {$feld}");
    }
    T::check(str_contains($f->wert('content_original'), 'Neuer Text'), 'auch den Text');
    T::same(['Arbeitsfassung speichern', 'Änderungen veröffentlichen'], (static function (array $namen): array {
        sort($namen);

        return $namen;
    })($f->kopf()), 'Schaltflächen mit Fassung');
    foreach (['Titel', 'Slug', 'netz-umbenannt', 'Neuer Hinweis', 'Inhalt', ...($art === 'kb_entry' ? ['Synonyme', 'Priorität', '2098'] : ['Titel (Englisch)', 'New excerpt'])] as $text) {
        T::check(str_contains($f->text(), $text), 'Vergleich nennt ' . $text, $f->text());
    }
    T::check(str_contains($f->html, 'href="' . $adresse[$art] . $slug . '"') && !str_contains($f->html, 'href="' . $adresse[$art] . 'netz-umbenannt"'), 'Ansehen führt zur veröffentlichten Fassung');
    $seite = $site->request($adresse[$art] . $slug)['body'];
    T::check(str_contains($seite, 'Alter Text') && !str_contains($seite, 'Neuer'), 'Besucher sehen die veröffentlichte Fassung');
    T::same(404, $site->request($adresse[$art] . 'netz-umbenannt')['status'], 'neue Adresse gibt es noch nicht');
    foreach (['/search?q=' . $art, '/sitemap.xml', rtrim($adresse[$art], '/')] as $weg) {
        T::check(!str_contains($site->request($weg)['body'], $eingaben['title']) && !str_contains($site->request($weg)['body'], 'netz-umbenannt'), 'nichts aus der Fassung: ' . $weg);
    }
    $gekennzeichnet = static fn (string $titel): bool => preg_match('/>' . preg_quote($titel, '/') . '<\/a>\s*<span class="badge bg-purple-lt text-purple ms-2">Arbeitsfassung</', $site->request($liste[$art] . '&q=' . rawurlencode($titel), $anna)['body']) === 1;
    T::check($gekennzeichnet($vorher['title']), 'Kennzeichen in der Liste');

    $f->druecke('Änderungen veröffentlichen');
    $z = $zeile($art, $id);
    T::same([$eingaben['title'], 'netz-umbenannt', 'Neuer Auszug', null], [$z['title'], $z['slug'], $z['excerpt'], $fassung($art, $id)], 'veröffentlicht, Fassung weg');
    if ($art === 'kb_entry') {
        T::same(['7', '2098-01-01 10:00:00', '1'], [(string) $z['priority'], $z['expires_at'], (string) $z['is_active']], 'Regeln und Ablauf auch');
    } else {
        T::same(['New title', 'published', '2024-02-03 04:05:00'], [$z['title_en'], $z['status'], substr($z['published_at'], 0, 17) . '00'], 'englische Fassung auch, Status und Termin bleiben');
    }
    T::check(str_contains($site->request($adresse[$art] . 'netz-umbenannt')['body'], 'Neuer Text'), 'Besucher sehen die neue Fassung');
    T::check(!$gekennzeichnet($eingaben['title']), 'Kennzeichen weg');
});

$beide('Eingabetaste mit Fassung veröffentlicht nichts', static function (string $art) use ($neu, $anna, $oeffne): void {
    $f = $oeffne($art, $neu($art), $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Nur Fassung']);
    $dokument = \Dom\HTMLDocument::createFromString($f->html, LIBXML_NOERROR);
    $erster = '';
    foreach ($dokument->getElementById($art === 'kb_entry' ? 'kbEntryForm' : 'entryForm')->querySelectorAll('button') as $knopf) {
        if (strtolower((string) $knopf->getAttribute('type')) === 'submit' && !$knopf->hasAttribute('disabled')) {
            $erster = $knopf->getAttribute('name') . '=' . $knopf->getAttribute('value');
            break;
        }
    }
    T::same('save_target=draft', $erster, 'erste Schaltfläche speichert die Fassung');
});

$beide('Ablehnung lässt alle Eingaben stehen', static function (string $art) use ($neu, $anna, $oeffne, $zeile, $fassung, $json): void {
    $eingaben = ['title' => '', 'slug' => 'getippter-slug', 'excerpt' => 'Getippt', 'content' => $json('Getippter Text'), 'custom_fields[preis]' => 'viel', 'custom_fields[hinweis]' => 'Getippter Hinweis']
        + ($art === 'kb_entry' ? ['synonyms' => 'Getippt', 'tooltip_text' => 'Getippt', 'priority' => '9', 'max_links_per_page' => '4', 'expires_date' => '2098-05-05', 'expires_time' => '08:15', 'review_due_date' => '2097-04-04']
            : ['title_en' => 'Typed', 'excerpt_en' => 'Typed', 'published_date' => '2025-03-04', 'published_time' => '05:06', 'featured_image' => '/uploads/getippt.png']);
    foreach (['Als Arbeitsfassung speichern', 'Aktualisieren'] as $knopf) {
        $id = $neu($art);
        $vorher = $zeile($art, $id);
        $f = $oeffne($art, $id, $anna)->druecke($knopf, $eingaben);
        T::same([$vorher, null], [$zeile($art, $id), $fassung($art, $id)], "{$knopf}: nichts gespeichert");
        foreach (array_diff_key($eingaben, ['content' => 1]) as $feld => $wert) {
            T::same($wert, $f->wert($feld), "{$knopf}: {$feld} steht noch da");
        }
        T::check(str_contains($f->html, 'Getippter Text'), "{$knopf}: Text auch");
        $f->druecke($knopf, ['title' => 'Korrigiert', 'custom_fields[preis]' => '7']);
        $stand = $fassung($art, $id) ?? $zeile($art, $id);
        T::same(['Korrigiert', 'Getippt', 'getippter-slug'], [$stand['title'], $stand['excerpt'], $stand['slug']], "{$knopf}: korrigiert gespeichert, der Rest auch");
        if ($fassung($art, $id) !== null) {
            $f->druecke('Ja, verwerfen');
            T::same([null, $vorher['title']], [$fassung($art, $id), $f->wert('title')], 'verworfen');
        } elseif ($art === 'kb_entry') {
            T::same('2098-05-05 08:15:00', $stand['expires_at'], 'Ablauf auch');
        }
    }
});

$beide('Unveränderter älterer Text gilt nicht als geändert', static function (string $art) use ($neu, $anna, $oeffne, $fassung, $zeile, $json): void {
    $id = $neu($art, ['content' => '<p>Alt <b>importiert</b></p><h2>Kapitel</h2>']);
    $f = $oeffne($art, $id, $anna);
    // Mit JavaScript schickt der Editor den umgeschriebenen Text und die Angabe, dass ihn niemand bearbeitet hat.
    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Nur der Titel', 'content' => $json('Alt importiert', 'Kapitel'), 'content_untouched' => '1']);
    T::same(['Nur der Titel', '<p>Alt <b>importiert</b></p><h2>Kapitel</h2>'], [$fassung($art, $id)['title'], $fassung($art, $id)['content'] ?? $zeile($art, $id)['content']], 'nur der Titel ist geändert');
});

$beide('Zwei Personen: gleiches Feld', static function (string $art) use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung): void {
    $id = $neu($art);
    [$a, $b] = [$oeffne($art, $id, $anna), $oeffne($art, $id, $bernd)];
    $b->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Bernd', 'excerpt' => 'Bernds Auszug']);
    $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Anna', 'custom_fields[hinweis]' => 'Annas Hinweis']);
    T::same('Von Bernd', $fassung($art, $id)['title'], 'Bernds Titel steht noch');
    T::same(['Von Anna', 'Annas Hinweis'], [$a->wert('title'), $a->wert('custom_fields[hinweis]')], 'Annas Eingaben auch');
    T::check(str_contains($a->text(), 'Bernd') && str_contains($a->html, 'draft_input_choice[title]'), 'Rückfrage zeigt beide Werte');
    $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine']);
    $stand = $fassung($art, $id);
    T::same(['Von Anna', 'Annas Hinweis', 'Bernds Auszug'], [$stand['title'], $stand['custom_fields']['hinweis'], $stand['excerpt']], 'eine Antwort genügt, Bernds anderes Feld bleibt');
    T::same('Alter Auszug', $zeile($art, $id)['excerpt'], 'nichts davon ist öffentlich');
});

$beide('Direktes Speichern verwirft keine fremde Fassung', static function (string $art) use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung): void {
    $id = $neu($art);
    [$a, $b] = [$oeffne($art, $id, $anna), $oeffne($art, $id, $bernd)];
    $b->druecke('Als Arbeitsfassung speichern', ['excerpt' => 'Bernds Fassung']);
    $a->druecke('Aktualisieren', ['title' => 'Annas Titel']);
    T::same(['Alter Auszug', 'Bernds Fassung'], [$zeile($art, $id)['excerpt'], $fassung($art, $id)['excerpt'] ?? null], 'weder verworfen noch ungesehen veröffentlicht');
    T::check(str_contains($a->text(), 'Bernds Fassung') && $a->wert('title') === 'Annas Titel', 'Anna sieht sie vor dem Veröffentlichen');
    $a->druecke('Änderungen veröffentlichen');
    T::same(['Annas Titel', 'Bernds Fassung', null], [$zeile($art, $id)['title'], $zeile($art, $id)['excerpt'], $fassung($art, $id)], 'danach geht beides online');
});

$beide('Gleichzeitiges direktes Speichern', static function (string $art) use ($neu, $anna, $bernd, $oeffne, $zeile): void {
    $id = $neu($art);
    [$a, $b] = [$oeffne($art, $id, $anna), $oeffne($art, $id, $bernd)];
    $b->druecke('Aktualisieren', ['title' => 'Von Bernd']);
    $a->druecke('Aktualisieren', ['title' => 'Von Anna', 'excerpt' => 'Annas Auszug']);
    T::same('Von Bernd', $zeile($art, $id)['title'], 'nichts still überschrieben');
    T::same(['Von Anna', 'Annas Auszug'], [$a->wert('title'), $a->wert('excerpt')], 'Eingaben stehen noch da');
    T::check(str_contains($a->html, 'inzwischen an anderer Stelle geändert'), 'Meldung wie bisher');
});

$beide('Ungesehene Fassung verwerfen', static function (string $art) use ($neu, $anna, $bernd, $oeffne, $fassung): void {
    $id = $neu($art);
    $a = $oeffne($art, $id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Anna']);
    $oeffne($art, $id, $bernd)->druecke('Arbeitsfassung speichern', ['excerpt' => 'Von Bernd']);
    $a->druecke('Ja, verwerfen', ['custom_fields[hinweis]' => 'Noch nicht gesichert', 'custom_fields[preis]' => 'viel']);
    T::check($fassung($art, $id) !== null && str_contains($a->text(), 'Bernd'), 'erst zeigen');
    T::same(['Noch nicht gesichert', 'viel'], [$a->wert('custom_fields[hinweis]'), $a->wert('custom_fields[preis]')], 'Eingaben bleiben, auch ungültige');
    $a->druecke('Ja, verwerfen');
    T::same(null, $fassung($art, $id), 'dann verwerfen');
});

$beide('Zwei Änderungen: Fassung und veröffentlichter Eintrag', static function (string $art) use ($neu, $anna, $oeffne, $zeile, $fassung, $pdo, $tabellen): void {
    $id = $neu($art);
    $a = $oeffne($art, $id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Titel der Fassung']);
    $pdo->exec("UPDATE {$tabellen[$art]} SET title = 'Direkt geändert' WHERE id = {$id}");
    $a->druecke('Änderungen veröffentlichen');
    T::same('Direkt geändert', $zeile($art, $id)['title'], 'nicht still ersetzt');
    T::check(str_contains($a->html, 'draft_choice[title]') && str_contains($a->text(), 'Direkt'), 'Rückfrage mit beiden Werten');
    $a->druecke('Auswahl speichern', ['draft_choice[title]' => 'draft']);
    $a->druecke('Änderungen veröffentlichen');
    T::same(['Titel der Fassung', null], [$zeile($art, $id)['title'], $fassung($art, $id)], 'nach der Antwort veröffentlicht');
});

T::run('Einträge: Version in die Arbeitsfassung laden', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung): void {
    $id = $neu('content_entry');
    $alt = $zeile('content_entry', $id);
    $f = $oeffne('content_entry', $id, $anna)->druecke('Aktualisieren', ['title' => 'Zweiter Titel']);
    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Dritter Titel', 'slug' => 'bleibt-stehen']);
    T::check(str_contains($f->html, 'In die Arbeitsfassung laden') && !str_contains($f->html, '>Wiederherstellen</button>'), 'Laden statt Wiederherstellen');
    $laden = static fn (Fenster $fenster): string => array_values(array_filter($fenster->knoepfe, static fn (array $knopf): bool => str_starts_with($knopf['wert'], 'draft_revision:')))[0]['text'] ?? '';
    $f->druecke($laden($f));
    T::same([$alt['title'], 'bleibt-stehen', 'Zweiter Titel'], [$fassung('content_entry', $id)['title'] ?? null, $fassung('content_entry', $id)['slug'] ?? null, $zeile('content_entry', $id)['title']], 'Titel der Version in der Fassung, der Rest bleibt');
    T::same($alt['title'], $f->wert('title'), 'Editor zeigt sie');
    // Nicht über einen ungesehenen Stand hinweg
    $oeffne('content_entry', $id, $bernd)->druecke('Arbeitsfassung speichern', ['title' => 'Bernds Titel']);
    $f->druecke($laden($f), ['excerpt' => 'Getippt', 'custom_fields[preis]' => 'viel']);
    T::same(['Bernds Titel', 'Getippt', 'viel'], [$fassung('content_entry', $id)['title'], $f->wert('excerpt'), $f->wert('custom_fields[preis]')], 'Bernds Titel wird nicht ungesehen ersetzt, Eingaben bleiben');
    T::check(str_contains($f->text(), '[Hinzugefügt: Bernds ]'), 'und er wird gezeigt');
});

$beide('Offene Rückfrage übersteht andere Aktionen', static function (string $art) use ($neu, $anna, $bernd, $oeffne, $fassung): void {
    foreach (['draft_discard', ...($art === 'content_entry' ? ['draft_revision'] : [])] as $aktion) {
        $id = $neu($art);
        $oeffne($art, $id, $anna)->druecke('Aktualisieren', ['title' => 'Zweiter']);
        [$a, $b] = [$oeffne($art, $id, $anna), $oeffne($art, $id, $bernd)];
        $b->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Bernd', 'excerpt' => 'Bernds Auszug']);
        $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Anna']);
        $wert = $aktion === 'draft_revision' ? array_values(array_filter($a->knoepfe, static fn (array $knopf): bool => str_starts_with($knopf['wert'], 'draft_revision:')))[0]['wert'] : $aktion;
        $a->druecke('Auswahl speichern', ['_action' => $wert]);
        T::same(['Von Bernd', 'Von Anna'], [$fassung($art, $id)['title'] ?? null, $a->wert('title')], "{$aktion}: nichts ersetzt, Eingabe da");
        T::check(str_contains($a->html, 'draft_input_choice[title]'), "{$aktion}: Frage noch offen");
        $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine']);
        T::same('Von Anna', $fassung($art, $id)['title'] ?? null, "{$aktion}: eine Antwort genügt");
    }
});

$beide('Fenster von vor dem Update', static function (string $art) use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung): void {
    $alt = ['draft_version', 'draft_read', 'draft_controls', 'content_original', 'content_untouched', 'content_en_original', 'content_en_untouched'];
    $id = $neu($art);
    $oeffne($art, $id, $anna)->druecke('Aktualisieren', ['title' => 'Altes Fenster', '_action' => $art === 'kb_entry' ? 'save_entry' : 'save'], [...$alt, 'save_target']);
    T::same(['Altes Fenster', null], [$zeile($art, $id)['title'], $fassung($art, $id)], 'ohne Fassung speichert es wie bisher');
    $a = $oeffne($art, $id, $anna);
    $oeffne($art, $id, $bernd)->druecke('Als Arbeitsfassung speichern', ['title' => 'Bernds Fassung']);
    $a->druecke('Aktualisieren', ['excerpt' => 'Aus dem alten Fenster'], [...$alt, 'save_target']);
    T::same('Bernds Fassung', $fassung($art, $id)['title'] ?? null, 'eine Fassung geht dabei nicht verloren');
    T::check($zeile($art, $id)['excerpt'] === 'Aus dem alten Fenster' || $a->wert('excerpt') === 'Aus dem alten Fenster', 'die Eingabe auch nicht', $zeile($art, $id)['excerpt'] . ' | ' . $a->wert('excerpt'));
});

T::run('Status offline nehmen fragt nach', static function () use ($neu, $anna, $oeffne, $zeile, $fassung): void {
    foreach (['content_entry' => ['status', 'draft'], 'kb_entry' => ['is_active', '0']] as $art => [$feld, $wert]) {
        $id = $neu($art);
        $a = $oeffne($art, $id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Nur Fassung']);
        $a->druecke('Arbeitsfassung speichern', [$feld => $wert]);
        T::same($art === 'kb_entry' ? '1' : 'published', (string) $zeile($art, $id)[$feld], "{$art}: Speichern der Fassung ändert den Status nicht");
        T::check(str_contains($a->html, 'Deine Änderung daran ist nicht gespeichert'), "{$art}: und das steht da");
        T::same('Nur Fassung', $fassung($art, $id)['title'] ?? null, "{$art}: Fassung bleibt");
        $a->druecke('Änderungen veröffentlichen', [$feld => $wert]);
        T::same($wert, (string) $zeile($art, $id)[$feld], "{$art}: Übernehmen setzt den Status");
    }
});

T::run('Rechte', static function () use ($neu, $anna, $oeffne, $site, $fassung, $zeile, $nutzer): void {
    $id = $neu('content_entry');
    $begriff = $neu('kb_entry');
    $oeffne('content_entry', $id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Streng geheim']);
    $oeffne('kb_entry', $begriff, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Streng geheim']);
    $autor = (string) $site->login('autor', 'Autor-Live-2026!x');
    $redakteur = (string) $site->login('redakteur', 'Redakteur-Live-2026!x');
    foreach ([[$autor, "/admin/content-entries?type=notiz&action=edit&id={$id}"], [$autor, '/admin/content-entries?type=notiz'], [$autor, "/admin/post-editor-api?action=draft_compare&content_type=content_entry&content_id={$id}"], [$redakteur, "/admin/knowledgebase?section=edit&id={$begriff}"], [$redakteur, "/admin/post-editor-api?action=draft_compare&content_type=kb_entry&content_id={$begriff}"]] as [$jar, $weg]) {
        T::check(!str_contains($site->request($weg, $jar)['body'], 'geheim'), 'nichts für fremde Konten: ' . $weg);
    }
    $f = $oeffne('content_entry', $id, $redakteur);
    T::same('Streng geheim', $f->wert('title'), 'delegierte Rolle sieht die Fassung ihres Typs');
    // Autor am eigenen Eintrag
    $id = $neu('content_entry', ['author_id' => $nutzer('autor')]);
    $f = $oeffne('content_entry', $id, $autor)->druecke('Als Arbeitsfassung speichern', ['title' => 'Vom Autor']);
    T::same(['Vom Autor', true], [$fassung('content_entry', $id)['title'], $zeile('content_entry', $id)['title'] !== 'Vom Autor'], 'Autor am eigenen Eintrag');
    $id = $neu('content_entry', ['author_id' => $nutzer('autor'), 'published_at' => '2098-01-01 00:00:00']);
    $f = $oeffne('content_entry', $id, $autor)->druecke('Als Arbeitsfassung speichern', ['title' => 'Geplant neu']);
    T::same(['Arbeitsfassung speichern'], $f->kopf(), 'freigegeben, noch nicht erschienen: nur die Fassung');
    $f->druecke('Arbeitsfassung speichern', ['save_target' => 'publish']);
    T::same(['Geplant neu', 'published', true], [$fassung('content_entry', $id)['title'] ?? null, $zeile('content_entry', $id)['status'], $zeile('content_entry', $id)['title'] !== 'Geplant neu'], 'auch ein selbst gebautes Formular veröffentlicht nichts');
});

T::run('Ohne die Tabelle wie in 4.4', static function () use ($neu, $anna, $oeffne, $zeile, $site, $liste): void {
    // Über die Anwendung, damit auch der gemerkte Stand des Schemas stimmt.
    $umbenennen = static fn (string $von, string $nach): string => $site->runPhp("\\CMS\\Database::instance()->query('RENAME TABLE {$von} TO {$nach}');");
    $umbenennen('cms_content_drafts', 'cms_content_drafts_weg');
    try {
        foreach (['content_entry', 'kb_entry'] as $art) {
            $id = $neu($art);
            $f = $oeffne($art, $id, $anna);
            T::same(['Speichern'], $f->kopf(), "{$art}: Schaltflächen wie bisher");
            $f->druecke('Speichern', ['title' => 'Direkt gespeichert']);
            T::same('Direkt gespeichert', $zeile($art, $id)['title'], "{$art}: Speichern geht");
            T::same(200, $site->request($liste[$art], $anna)['status'], "{$art}: Liste auch");
        }
        $f = $oeffne('content_entry', $neu('content_entry'), $anna)->druecke('Speichern', ['title' => 'Zweite']);
        T::check(str_contains($f->html, '>Wiederherstellen</button>'), 'Fassungen lassen sich wie bisher wiederherstellen');
    } finally {
        $umbenennen('cms_content_drafts_weg', 'cms_content_drafts');
    }
});

T::run('Englische Verwaltung', static function () use ($neu, $anna, $oeffne, $pdo, $site, $json): void {
    $sprache = static function (string $wert) use ($pdo, $site): void {
        $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('language', '{$wert}', 1) ON DUPLICATE KEY UPDATE option_value = '{$wert}'");
        array_map(unlink(...), glob($site->dir . '/cache/*.cache') ?: []);
    };
    $sprache('en');
    try {
        $namen = ['content_entry' => ['Excerpt', 'Title'], 'kb_entry' => ['Focus term', 'Synonyms', 'Tooltip text', 'Priority', 'Max. links per page', 'Match case', 'How it works', 'Licensing']];
        foreach (['content_entry' => ['excerpt' => 'x'], 'kb_entry' => ['keyword' => 'x', 'synonyms' => 'x', 'tooltip_text' => 'x', 'priority' => '3', 'max_links_per_page' => '4', 'is_case_sensitive' => '1', 'content_details' => $json('x'), 'content_license' => $json('x')]] as $art => $felder) {
            $f = $oeffne($art, $neu($art), $anna);
            T::check(in_array('Update', $f->kopf(), true) && in_array('Save as working copy', $f->kopf(), true), "{$art}: Schaltflächen", implode(', ', $f->kopf()));
            $f->druecke('Save as working copy', ['title' => 'English admin'] + $felder);
            $panel = explode('</section>', explode('id="contentDraftPanel"', $f->html)[1] ?? '')[0];
            foreach ($namen[$art] as $text) {
                T::check(str_contains($panel, $text), "{$art}: Vergleich nennt {$text}", strip_tags($panel));
            }
            T::check(!str_contains($f->html, 'content_drafts.') && !str_contains($panel, 'Arbeitsfassung'), "{$art}: keine Textschlüssel und keine deutschen Reste im Hinweis");
        }
    } finally {
        $sprache('de');
    }
});

T::run('Bedienung im Browser', static function () use ($neu, $site): void {
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    if ($node === '' || trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) !== 'ok') {
        T::info('Browserteil übersprungen: node mit playwright nicht verfügbar');

        return;
    }
    $alt = ['content' => '<p>Alt <b>importiert</b></p><h2>Kapitel</h2>'];
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, (string) $neu('content_entry'), (string) $neu('content_entry', $alt), (string) $neu('kb_entry'), (string) $neu('kb_entry', $alt), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
    foreach ($zeilen as $zeile) {
        $ergebnis = json_decode($zeile, true);
        if (isset($ergebnis['label'])) {
            T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) $ergebnis['detail']);
        }
    }
    T::check($code === 0 && in_array('fertig', $zeilen, true), 'Ablauf vollständig', implode("\n", array_slice($zeilen, -8)));
});

T::check(preg_match('/PHP (Fatal|Warning|Notice|Deprecated)|Uncaught/', $site->logs(), $treffer) !== 1, 'keine PHP-Meldung in den Protokollen', $treffer[0] ?? '');
