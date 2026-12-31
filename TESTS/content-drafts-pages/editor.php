<?php
/** Teil von content-drafts-pages: der Seiteneditor über echte Anfragen, zwei Konten, ohne JavaScript. */

declare(strict_types=1);

$site->request('/');
$anna = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$berndId = $site->createUser('bernd', 'Pruef-Kennwort-2!', 'admin');
$bernd = (string) $site->login('bernd', 'Pruef-Kennwort-2!');
$site->request('/admin/pages', $anna);
$annaId = (int) $pdo->query("SELECT id FROM cms_users WHERE username = '" . LiveSite::ADMIN_USER . "'")->fetchColumn();
$pdo->exec("UPDATE cms_users SET display_name = 'Anna Beispiel' WHERE id = {$annaId}");
$json = static fn (string ...$absaetze): string => (string) json_encode(['time' => 1, 'blocks' => array_map(static fn (string $text): array => ['id' => 'b' . substr(md5($text), 0, 9), 'type' => 'paragraph', 'data' => ['text' => $text]], $absaetze), 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$neu = static function (array $anders = []) use ($pdo, $json, $annaId): int {
    static $nummer = 0;
    $n = ++$nummer;
    $werte = $anders + ['title' => "Seite {$n}", 'title_en' => "Page {$n}", 'slug' => "netz-{$n}", 'slug_en' => "web-{$n}", 'content' => $json("Alter Text {$n}"), 'content_en' => $json("Old text {$n}"), 'status' => 'published', 'author_id' => $annaId,
        'meta_title' => 'Alter Metatitel', 'page_template' => 'default', 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05'];
    $pdo->prepare('INSERT INTO cms_pages (' . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

    return (int) $pdo->lastInsertId();
};
$zeile = static fn (int $id): array => $pdo->query("SELECT * FROM cms_pages WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC) ?: [];
$fassung = static function (int $id) use ($pdo): ?array {
    $json = $pdo->query("SELECT fields_json FROM cms_content_drafts WHERE entity_type = 'page' AND entity_id = {$id}")->fetchColumn();

    return $json !== false ? json_decode((string) $json, true) : null;
};
$frei = static fn () => $pdo->exec('UPDATE cms_content_edit_locks SET user_id = 0');
$oeffne = static fn (int $id, string $jar, string $sprache = 'de'): Fenster => new Fenster($id, $jar, $sprache, 'page');

T::run('Schaltflächen je Zustand', static function () use ($neu, $anna, $oeffne): void {
    $offen = $oeffne($neu(), $anna);
    T::same(['Aktualisieren', 'Als Arbeitsfassung speichern'], $offen->kopf(), 'veröffentlicht ohne Fassung');
    T::check(str_contains($offen->html, 'id="contentDraftPanel" aria-labelledby="contentDraftTitle" hidden') && str_contains($offen->html, 'Vorschau DE'), 'Hinweis verborgen, Vorschau da');
    $entwurf = $oeffne($neu(['status' => 'draft']), $anna);
    T::same(['Speichern'], $entwurf->kopf(), 'Entwurf wie bisher');
    T::check(!str_contains($entwurf->html, 'draft_version') && !str_contains($entwurf->html, 'contentDraftPanel'), 'Entwurf: nichts von Arbeitsfassungen');
    $privat = $oeffne($neu(['status' => 'private']), $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Intern']);
    T::same(['Änderungen übernehmen', 'Arbeitsfassung speichern'], $privat->kopf(), 'privat mit Fassung');
    T::check(!str_contains($privat->text(), 'Besucher sehen'), 'privat: kein Satz über Besucher');
    $neueSeite = Fenster::$site->request('/admin/pages?action=edit', $anna)['body'];
    T::check(str_contains($neueSeite, 'Seite erstellen') && !str_contains($neueSeite, 'contentDraftPanel'), 'neue Seite wie bisher');
});

T::run('Speichern, vergleichen, veröffentlichen', static function () use ($neu, $anna, $oeffne, $zeile, $fassung, $site, $json, $pdo): void {
    $id = $neu(['page_template' => 'test', 'page_meta_json' => '{"untertitel":"Alt"}']);
    $slug = $zeile($id)['slug'];
    $vorher = $zeile($id);
    $f = $oeffne($id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Neuer Titel', 'slug' => 'netz-umbenannt', 'content' => $json('Neuer Text'), 'page_meta[untertitel]' => 'Neuer Untertitel', 'og_title' => 'Neuer OG', 'custom_fields[hinweis]' => 'Neuer Hinweis', 'expires_date' => '2098-01-01', 'expires_time' => '10:00', 'review_due_date' => '2097-01-01']);
    T::same($vorher, $zeile($id), 'veröffentlichte Seite bleibt, wie sie war');
    T::same(['Neuer Titel', 'netz-umbenannt', 'Neuer Untertitel', 'Neuer OG', 'Neuer Hinweis', '2098-01-01', '10:00', '2097-01-01'], array_map($f->wert(...), ['title', 'slug', 'page_meta[untertitel]', 'og_title', 'custom_fields[hinweis]', 'expires_date', 'expires_time', 'review_due_date']), 'Editor zeigt die Fassung');
    T::same(['Änderungen veröffentlichen', 'Arbeitsfassung speichern'], $f->kopf(), 'Schaltflächen mit Fassung');
    foreach (['Neuer', 'Slug', 'netz-umbenannt', 'Vorlage', 'Untertitel', 'Hinweis', '2098'] as $text) {
        T::check(str_contains($f->text(), $text), 'Vergleich nennt ' . $text);
    }
    T::check(!str_contains($f->html, 'Vorschau DE') && str_contains($f->html, 'href="/' . $slug . '"'), 'statt der Vorschau der Weg zur veröffentlichten Fassung');
    T::check(str_contains($site->request('/' . $slug)['body'], 'Alter Text') && !str_contains($site->request('/' . $slug)['body'], 'Neuer'), 'Besucher sehen die veröffentlichte Fassung');
    T::same(404, $site->request('/netz-umbenannt')['status'], 'neue Adresse gibt es noch nicht');
    $liste = $site->request('/admin/pages', $anna)['body'];
    T::check(preg_match('/bg-purple-lt text-purple[^>]*>Arbeitsfassung</', $liste) === 1, 'Kennzeichen in der Seitenliste');

    $f->druecke('Änderungen veröffentlichen');
    $z = $zeile($id);
    T::same(['Neuer Titel', 'netz-umbenannt', '{"untertitel":"Neuer Untertitel"}', '2098-01-01 10:00:00', null], [$z['title'], $z['slug'], $z['page_meta_json'], $z['expires_at'], $fassung($id)], 'veröffentlicht, Fassung weg');
    T::same('Neuer OG', $pdo->query("SELECT og_title FROM cms_seo_meta WHERE content_type = 'page' AND content_id = {$id}")->fetchColumn(), 'SEO-Angaben auch');
    T::check(str_contains($site->request('/netz-umbenannt')['body'], 'Neuer Text'), 'Besucher sehen die neue Fassung');
    $alt = $site->request('/' . $slug);
    T::check(in_array($alt['status'], [301, 302], true) && str_contains($alt['location'], 'netz-umbenannt'), 'alte Adresse leitet weiter', $alt['status'] . ' ' . $alt['location']);
    $liste = $site->request('/admin/pages', $anna)['body'];
    T::same(['Aktualisieren', 'Als Arbeitsfassung speichern'], $oeffne($id, $anna)->kopf(), 'danach wieder ohne Fassung');
});

T::run('Eingabetaste mit Fassung veröffentlicht nichts', static function () use ($neu, $anna, $oeffne): void {
    $id = $neu();
    $f = $oeffne($id, $anna);
    $erster = static function (string $html): string {
        $dokument = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        foreach ($dokument->getElementById('pageForm')->querySelectorAll('button') as $knopf) {
            if (strtolower((string) $knopf->getAttribute('type')) === 'submit' && !$knopf->hasAttribute('disabled')) {
                return $knopf->getAttribute('name') . '=' . $knopf->getAttribute('value');
            }
        }

        return '';
    };
    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Nur Fassung']);
    T::same('save_target=draft', $erster($f->html), 'erste Schaltfläche speichert die Fassung');
});

T::run('Ablehnung lässt alle Eingaben stehen', static function () use ($neu, $anna, $oeffne, $zeile, $fassung): void {
    $id = $neu(['page_template' => 'test']);
    $eingaben = ['title' => '', 'title_en' => '', 'page_template' => 'test', 'page_meta[untertitel]' => 'Getippt', 'page_meta[quelle]' => 'keine adresse', 'custom_fields[preis]' => 'viel', 'custom_fields[hinweis]' => 'Getippter Hinweis', 'expires_date' => '2098-05-05', 'expires_time' => '08:15', 'review_due_date' => '2097-04-04', 'content_updated_date' => '2025-02-03', 'og_title' => 'Getippter OG', 'planned_date' => '2030-01-01', 'planned_time' => '09:00', 'canonical_url' => 'https://example.test/x'];
    foreach (['Als Arbeitsfassung speichern', 'Aktualisieren'] as $knopf) {
        $f = $oeffne($id, $anna);
        $vorher = $zeile($id);
        $f->druecke($knopf, $eingaben);
        T::same([$vorher, null], [$zeile($id), $fassung($id)], "{$knopf}: nichts gespeichert");
        foreach (array_diff_key($eingaben, ['title_en' => 1]) as $feld => $wert) {
            T::same($wert, $f->wert($feld), "{$knopf}: {$feld} steht noch da");
        }
        // Aus derselben Ablehnung heraus korrigiert
        $f->druecke($knopf, ['title' => 'Korrigiert', 'custom_fields[preis]' => '7', 'page_meta[quelle]' => 'https://example.test/']);
        T::same('Korrigiert', ($fassung($id) ?? $zeile($id))['title'], "{$knopf}: korrigiert gespeichert");
        if ($fassung($id) !== null) {
            $f->druecke('Ja, verwerfen');
            T::same([null, $vorher['title']], [$fassung($id), $f->wert('title')], 'verworfen');
        }
    }
});

T::run('Zwei Personen: gleiches Feld', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung, $frei): void {
    $id = $neu();
    $a = $oeffne($id, $anna);
    $frei();
    $b = $oeffne($id, $bernd);
    $b->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Bernd', 'meta_title' => 'Bernds Metatitel']);
    $frei();
    $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Anna', 'og_title' => 'Annas OG']);
    T::same('Von Bernd', $fassung($id)['title'], 'Bernds Titel steht noch');
    T::same(['Von Anna', 'Annas OG'], [$a->wert('title'), $a->wert('og_title')], 'Annas Eingaben auch');
    T::check(str_contains($a->text(), 'Bernd') && str_contains($a->html, 'draft_input_choice[title]'), 'Rückfrage zeigt beide Werte');
    // Andere Aktionen lassen die Frage offen.
    $frei();
    $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine']);
    T::same(['Von Anna', 'Annas OG', 'Bernds Metatitel'], [$fassung($id)['title'], $fassung($id)['og_title'], $fassung($id)['meta_title']], 'eine Antwort genügt, Bernds anderes Feld bleibt');
    T::same('Alter Metatitel', $zeile($id)['meta_title'], 'nichts davon ist öffentlich');
});

T::run('Direktes Speichern verwirft keine fremde Fassung', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung, $frei): void {
    $id = $neu();
    $a = $oeffne($id, $anna);
    $frei();
    $oeffne($id, $bernd)->druecke('Als Arbeitsfassung speichern', ['meta_title' => 'Bernds Fassung']);
    $frei();
    $a->druecke('Aktualisieren', ['title' => 'Annas Titel']);
    T::same(['Alter Metatitel', 'Bernds Fassung'], [$zeile($id)['meta_title'], $fassung($id)['meta_title'] ?? null], 'Bernds Stand wird weder verworfen noch ungesehen veröffentlicht');
    T::check(str_contains($a->text(), 'Bernds Fassung') && $a->wert('title') === 'Annas Titel', 'Anna sieht ihn vor dem Veröffentlichen');
    $a->druecke('Änderungen veröffentlichen');
    T::same(['Annas Titel', 'Bernds Fassung', null], [$zeile($id)['title'], $zeile($id)['meta_title'], $fassung($id)], 'danach geht beides online');
});

T::run('Ungesehene Fassung verwerfen', static function () use ($neu, $anna, $bernd, $oeffne, $fassung, $frei): void {
    $id = $neu();
    $a = $oeffne($id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Von Anna']);
    $frei();
    $oeffne($id, $bernd)->druecke('Arbeitsfassung speichern', ['meta_title' => 'Von Bernd']);
    $frei();
    $a->druecke('Ja, verwerfen', ['og_title' => 'Noch nicht gesichert']);
    T::check($fassung($id) !== null && str_contains($a->text(), 'Bernd') && $a->wert('og_title') === 'Noch nicht gesichert', 'erst zeigen, Eingaben bleiben');
    $a->druecke('Ja, verwerfen');
    T::same(null, $fassung($id), 'dann verwerfen');
});

T::run('Bearbeitung übernehmen ohne JavaScript', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $pdo, $berndId): void {
    $id = $neu();
    $oeffne($id, $anna);
    $b = $oeffne($id, $bernd);
    T::check(str_contains($b->text(), 'Anna Beispiel'), 'Bernd sieht, wer bearbeitet');
    $b->druecke('Bearbeitung übernehmen', ['title' => 'Schon getippt', 'custom_fields[preis]' => 'viel', 'page_template' => 'test', 'page_meta[untertitel]' => 'Auch getippt']);
    T::same($berndId, (int) $pdo->query("SELECT user_id FROM cms_content_edit_locks WHERE content_type = 'page' AND content_id = {$id}")->fetchColumn(), 'Sperre gehört Bernd');
    T::same(['Schon getippt', 'viel', 'Auch getippt'], [$b->wert('title'), $b->wert('custom_fields[preis]'), $b->wert('page_meta[untertitel]')], 'Eingaben stehen noch da');
    T::check($zeile($id)['title'] !== 'Schon getippt' && str_contains($b->html, 'noch nicht gespeichert'), 'gespeichert ist nichts, und das steht da');
    $b->druecke('Aktualisieren', ['custom_fields[preis]' => '3']);
    T::same('Schon getippt', $zeile($id)['title'], 'danach speichert Bernd ohne Rückfrage');
});

T::run('DE nach EN kopieren', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung, $frei, $pdo): void {
    // Ohne Fassung direkt, aber nicht über einen ungesehenen Stand hinweg
    $id = $neu();
    $a = $oeffne($id, $anna, 'en');
    $pdo->exec("UPDATE cms_pages SET title_en = 'Foreign title' WHERE id = {$id}");
    $a->druecke('DE nach EN kopieren', ['title_en' => 'Annas typing']);
    T::same('Foreign title', $zeile($id)['title_en'], 'fremde englische Fassung bleibt');
    T::same('Annas typing', $a->wert('title_en'), 'Eingabe steht noch da');
    $id = $neu();
    $a = $oeffne($id, $anna, 'en');
    $b = $oeffne($id, $bernd, 'en');
    $b->druecke('DE nach EN kopieren');
    T::check(str_starts_with($zeile($id)['title_en'], 'Page'), 'solange Anna bearbeitet, kopiert Bernd nicht');
    $a->druecke('DE nach EN kopieren');
    T::same($zeile($id)['title'], $zeile($id)['title_en'], 'Anna schon');
    T::same('en', $a->wert('editor_locale'), 'und sieht die englische Ansicht');
    // Mit Fassung landet die Kopie in ihr.
    $id = $neu();
    $a = $oeffne($id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Neuer Titel']);
    $frei();
    $a = $oeffne($id, $anna, 'en')->druecke('DE nach EN kopieren');
    T::same(['Neuer Titel', true], [$fassung($id)['title_en'], str_starts_with($zeile($id)['title_en'], 'Page')], 'Kopie der Fassung bleibt in der Fassung');
});

T::run('Version in die Arbeitsfassung laden', static function () use ($neu, $anna, $oeffne, $zeile, $fassung): void {
    $id = $neu();
    $alt = $zeile($id);
    $f = $oeffne($id, $anna)->druecke('Aktualisieren', ['title' => 'Zweiter Titel']);
    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Dritter Titel', 'og_title' => 'Bleibt']);
    T::check(str_contains($f->text(), 'In die Arbeitsfassung laden') && str_contains($f->text(), 'Titel'), 'Schaltfläche mit Rückfrage');
    $laden = array_values(array_filter($f->knoepfe, static fn (array $knopf): bool => str_starts_with($knopf['wert'], 'draft_revision:')));
    T::check($laden !== [], 'je Version eine Bestätigung');
    $f->druecke($laden[0]['text']);
    T::same([$alt['title'], 'Bleibt', 'Zweiter Titel'], [$fassung($id)['title'], $fassung($id)['og_title'], $zeile($id)['title']], 'Titel der Version in der Fassung, der Rest bleibt');
    T::same($alt['title'], $f->wert('title'), 'Editor zeigt sie');
});

T::run('Abgelehnte Aktionen lassen ungespeicherte Eingaben stehen', static function () use ($neu, $anna, $bernd, $oeffne, $fassung, $frei): void {
    $id = $neu();
    $oeffne($id, $anna)->druecke('Aktualisieren', ['title' => 'Zweiter']);
    $a = $oeffne($id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Dritter']);
    $frei();
    $oeffne($id, $bernd)->druecke('Arbeitsfassung speichern', ['title' => 'Bernds Titel']);
    $frei();
    $laden = array_values(array_filter($a->knoepfe, static fn (array $knopf): bool => str_starts_with($knopf['wert'], 'draft_revision:')))[0];
    $a->druecke($laden['text'], ['og_title' => 'Getippt', 'custom_fields[preis]' => 'viel']);
    T::same(['Bernds Titel', 'Getippt', 'viel'], [$fassung($id)['title'], $a->wert('og_title'), $a->wert('custom_fields[preis]')], 'Bernds Titel wird nicht ungesehen ersetzt, Eingaben bleiben');
    T::check(str_contains($a->text(), 'Bernds Titel'), 'und er wird gezeigt');
});

T::run('Altes Fenster nimmt nichts still offline', static function () use ($neu, $anna, $oeffne, $zeile, $pdo): void {
    // Status „Entwurf“ aus einem Fenster, das die Seite nur als Entwurf kennt.
    $id = $neu(['status' => 'draft']);
    $a = $oeffne($id, $anna);
    $pdo->exec("UPDATE cms_pages SET status = 'published', title = 'Fremder Titel' WHERE id = {$id}");
    $a->druecke('Speichern', ['title' => 'Annas Titel']);
    T::same(['published', 'Fremder Titel'], [$zeile($id)['status'], $zeile($id)['title']], 'nichts gespeichert');
    T::check(str_contains($a->text(), 'Der Inhalt ist gerade öffentlich.') && str_contains($a->text(), 'Entwurf'), 'Rückfrage nennt den Status', $a->text());
    T::same('Annas Titel', $a->wert('title'), 'Eingabe steht noch da');
});

T::run('Sprachwechsel', static function () use ($neu, $anna, $oeffne, $fassung, $site): void {
    $id = $neu();
    $f = $oeffne($id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Deutsch neu']);
    $f->druecke('Arbeitsfassung speichern', ['_action' => 'switch_locale:en', 'title' => 'Noch nicht gesichert', 'custom_fields[preis]' => 'viel']);
    T::same('en', $f->wert('editor_locale'), 'englische Ansicht');
    T::check(($fassung($id)['title'] ?? '') === 'Deutsch neu', 'gespeichert ist dabei nichts');
    T::same('viel', $f->wert('custom_fields[preis]'), 'gemeinsame Eingaben bleiben, auch ungültige');
});

T::run('Offene Rückfrage übersteht andere Aktionen', static function () use ($neu, $anna, $bernd, $oeffne, $fassung, $frei): void {
    foreach (['copy_de_to_en', 'draft_discard', 'draft_revision', 'switch_locale:de'] as $aktion) {
        // Beim Sprachwechsel bleibt stehen, was beide Ansichten zeigen; sonst geht es um den Text, den die Aktion ersetzen würde.
        $feld = $aktion === 'switch_locale:de' ? 'og_title' : 'title_en';
        $id = $neu();
        $oeffne($id, $anna, 'en')->druecke('Aktualisieren', ['title_en' => 'Second title']);
        $a = $oeffne($id, $anna, 'en');
        $frei();
        $oeffne($id, $bernd, 'en')->druecke('Als Arbeitsfassung speichern', [$feld => 'By Bernd', 'meta_description' => 'Von Bernd']);
        $frei();
        $a->druecke('Als Arbeitsfassung speichern', [$feld => 'By Anna']);
        $wert = $aktion === 'draft_revision' ? array_values(array_filter($a->knoepfe, static fn (array $knopf): bool => str_starts_with($knopf['wert'], 'draft_revision:')))[0]['wert'] : $aktion;
        $a->druecke('Auswahl speichern', ['_action' => $wert]);
        T::same(['By Bernd', 'By Anna'], [$fassung($id)[$feld] ?? null, $a->wert($feld)], "{$aktion}: nichts ersetzt, Eingabe da");
        T::check(str_contains($a->html, "draft_input_choice[{$feld}]"), "{$aktion}: Frage noch offen");
        $frei();
        $a->druecke('Auswahl speichern', ["draft_input_choice[{$feld}]" => 'mine']);
        T::same('By Anna', $fassung($id)[$feld] ?? null, "{$aktion}: eine Antwort genügt");
    }
});

T::run('Übersetzung anlegen', static function () use ($neu, $bernd, $zeile, $fassung, $oeffne, $anna, $pdo, $frei, $site, $json, $annaId): void {
    $anlegen = static function (string $typ, int $id) use ($site, $bernd): void {
        preg_match('/name="csrf_token" value="([^"]+)"/', $site->request('/admin/translations', $bernd)['body'], $treffer);
        $site->request('/admin/translations', $bernd, ['csrf_token' => $treffer[1] ?? '', 'action' => 'create', 'type' => $typ, 'id' => (string) $id, 'locale' => 'en', 'return' => '/admin/translations']);
    };
    $sperren = static fn (string $typ, int $id): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_content_edit_locks WHERE content_type = '{$typ}' AND content_id = {$id} AND user_id > 0")->fetchColumn();

    $id = $neu(['title_en' => '', 'content_en' => '', 'slug_en' => '']);
    $anlegen('page', $id);
    T::same([$zeile($id)['title'], 0], [$zeile($id)['title_en'], $sperren('page', $id)], 'Seite: angelegt, niemand gilt als Bearbeiter');
    $id = $neu(['title_en' => '', 'content_en' => '', 'slug_en' => '']);
    $oeffne($id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Deutsch neu']);
    $frei();
    $anlegen('page', $id);
    T::same(['Deutsch neu', '', 0], [$fassung($id)['title_en'], (string) $zeile($id)['title_en'], $sperren('page', $id)], 'Seite mit Fassung: Kopie in der Fassung');

    $pdo->prepare("INSERT INTO cms_posts (title, slug, content, excerpt, excerpt_en, status, author_id, published_at) VALUES ('Beitrag', 'auszug-bleibt', ?, 'Deutscher Auszug', 'My own excerpt', 'published', {$annaId}, '2024-01-02 03:04:05')")->execute([$json('Text')]);
    $id = (int) $pdo->lastInsertId();
    $anlegen('post', $id);
    $z = $pdo->query("SELECT title_en, excerpt_en FROM cms_posts WHERE id = {$id}")->fetch(PDO::FETCH_NUM);
    T::same(['Beitrag', 'My own excerpt', 0], [...$z, $sperren('post', $id)], 'Beitrag: vorhandener englischer Auszug bleibt, keine Sperre');
});

T::run('Rechte', static function () use ($neu, $anna, $oeffne, $site, $fassung): void {
    $id = $neu();
    $oeffne($id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Streng geheim']);
    $autor = (string) $site->login('autor', 'Autor-Live-2026!x');
    foreach (["/admin/pages?action=edit&id={$id}", "/admin/post-editor-api?action=draft_compare&content_type=page&content_id={$id}"] as $adresse) {
        T::check(!str_contains($site->request($adresse, $autor)['body'], 'geheim'), 'nichts für fremde Konten: ' . strtok($adresse, '?'));
    }
    $antwort = json_decode($site->request("/admin/post-editor-api?action=draft_compare&content_type=page&content_id={$id}", $anna)['body'], true);
    T::check(($antwort['success'] ?? false) && str_contains((string) json_encode($antwort['comparison']), 'geheim'), 'Vergleich über die Editor-API für Berechtigte');
    T::same(400, $site->request('/admin/post-editor-api?action=draft_compare&content_type=unfug&content_id=1', $anna)['status'], 'unbekannter Typ');
});

T::run('Ohne die Tabelle wie in 4.4', static function () use ($neu, $anna, $oeffne, $zeile, $pdo, $site): void {
    $id = $neu();
    // Über die Anwendung, damit auch der gemerkte Stand des Schemas stimmt.
    $umbenennen = static fn (string $von, string $nach): string => $site->runPhp("\\CMS\\Database::instance()->query('RENAME TABLE {$von} TO {$nach}');");
    $umbenennen('cms_content_drafts', 'cms_content_drafts_weg');
    try {
        $f = $oeffne($id, $anna);
        T::same(['Speichern'], $f->kopf(), 'Schaltflächen wie bisher');
        $f->druecke('Speichern', ['title' => 'Direkt gespeichert']);
        T::same('Direkt gespeichert', $zeile($id)['title'], 'Speichern geht');
        T::same(200, $site->request('/admin/pages', $anna)['status'], 'Liste auch');
    } finally {
        $umbenennen('cms_content_drafts_weg', 'cms_content_drafts');
    }
});

T::run('Englische Verwaltung', static function () use ($neu, $anna, $oeffne, $pdo, $site): void {
    $sprache = static function (string $wert) use ($pdo, $site): void {
        $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('language', '{$wert}', 1) ON DUPLICATE KEY UPDATE option_value = '{$wert}'");
        array_map(unlink(...), glob($site->dir . '/cache/*.cache') ?: []);
    };
    $id = $neu();
    $sprache('en');
    try {
        $f = $oeffne($id, $anna);
        T::same(['Update', 'Save as working copy'], array_values(array_map(static fn (array $knopf): string => $knopf['text'], array_filter($f->knoepfe, static fn (array $knopf): bool => $knopf['name'] === 'save_target'))), 'Schaltflächen');
        $f->druecke('Update', ['title' => 'Second']);
        $f->druecke('Save as working copy', ['title' => 'English admin', 'category_id' => '1', 'hide_title' => '1', 'show_title_toc' => '1', 'featured_image' => '/uploads/x.png']);
        T::check(str_contains($f->text(), 'Category') && str_contains($f->text(), 'Hide title') && str_contains($f->text(), 'Page header image'), 'Feldnamen übersetzt');
        T::check(!str_contains($f->html, 'content_drafts.') && !str_contains(explode('</section>', explode('id="contentDraftPanel"', $f->html)[1] ?? '')[0], 'Arbeitsfassung'), 'keine Textschlüssel und keine deutschen Reste im Hinweis');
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
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, (string) $neu(), (string) $neu(['content' => '<p>Alt <b>importiert</b></p><h2>Kapitel</h2>', 'title_en' => null, 'content_en' => null]), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
    foreach ($zeilen as $zeile) {
        $ergebnis = json_decode($zeile, true);
        if (isset($ergebnis['label'])) {
            T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) $ergebnis['detail']);
        }
    }
    T::check($code === 0 && in_array('fertig', $zeilen, true), 'Ablauf vollständig', implode("\n", array_slice($zeilen, -8)));
});

T::check(preg_match('/PHP (Fatal|Warning|Notice|Deprecated)|Uncaught/', $site->logs(), $treffer) !== 1, 'keine PHP-Meldung in den Protokollen', $treffer[0] ?? '');
