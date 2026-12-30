<?php
/**
 * Teil von content-drafts-editor: Mehrere Fenster und Personen an derselben Arbeitsfassung. Verworfen und ersetzt wird nur, was das Fenster
 * gezeigt hat, und keine Rückfrage endet in einer Schleife. Läuft im Rahmen von run.php und nutzt dessen Helfer.
 */

declare(strict_types=1);

$gelesen = static fn (Fenster $f): array => ['draft_version' => $f->wert('draft_version'), 'draft_read' => $f->wert('draft_read'), 'edit_session' => $f->wert('edit_session')];

T::run('Verwerfen trifft nur, was das Fenster gezeigt hat', static function () use ($neu, $anna, $bernd, $fassung, $frei): void {
    foreach (['zweites Fenster desselben Kontos' => $anna, 'anderes Konto' => $bernd] as $art => $konto) {
        $id = $neu();
        (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Titel der Fassung']);
        $frei();
        $b = new Fenster($id, $konto);
        $frei();
        (new Fenster($id, $anna))->druecke('Arbeitsfassung speichern', ['excerpt' => 'Neuer Auszug von Anna']);
        $frei();
        $auto = $b->autosave(['keywords' => 'nebenbei']);
        $b->uebernimm($auto['data']);
        T::same(200, $auto['status'], "{$art}: Autosave eines anderen Felds gelingt");
        $b->druecke('Ja, verwerfen', ['keywords' => 'nebenbei']);
        T::same('Neuer Auszug von Anna', $fassung($id)['felder']['excerpt'] ?? null, "{$art}: Annas Auszug bleibt");
        T::check(str_contains($b->text(), 'Nicht verworfen.') || str_contains($b->html, 'Nicht verworfen.'), "{$art}: Meldung", mb_substr($b->text(), 0, 300));
        T::check(preg_match('/Nicht verworfen\.[^<]*Auszug/', $b->html) === 1 && !preg_match('/Nicht verworfen\.[^<]*Titel/', $b->html), "{$art}: genannt wird nur das ungesehene Feld");
        T::check(preg_match('/data-draft-compare open/', $b->html) === 1 && str_contains($b->text(), 'von Anna'), "{$art}: der Vergleich ist offen und zeigt den Auszug");
        T::same('nebenbei', $b->wert('keywords'), "{$art}: Eingaben bleiben im Editor");

        // Zwischen Anzeige und zweitem Klick kommt noch eine Änderung dazu: Auch die ist erst zu zeigen.
        $frei();
        (new Fenster($id, $anna))->druecke('Arbeitsfassung speichern', ['meta_title' => 'Noch ein Metatitel']);
        $frei();
        $b->druecke('Ja, verwerfen');
        T::check($fassung($id) !== null && preg_match('/Nicht verworfen\.[^<]*: Meta-Titel\./', $b->html) === 1, "{$art}: spätere Änderung wird neu gezeigt");
        $b->druecke('Ja, verwerfen');
        T::same(null, $fassung($id), "{$art}: danach lässt sie sich verwerfen");
    }
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Ohne Angabe']);
    $f->druecke('Ja, verwerfen', [], ['draft_read']);
    T::check($fassung($id) !== null, 'ohne Angabe zum gelesenen Stand wird nichts verworfen');
});

T::run('Version laden, die dem veröffentlichten Stand entspricht', static function () use ($neu, $anna, $pdo, $fassung, $gelesen): void {
    $id = $neu();
    (new Fenster($id, $anna))->druecke('Aktualisieren', ['title' => 'Veröffentlicht']);
    $version = (string) $pdo->query("SELECT MAX(id) FROM cms_post_revisions WHERE post_id = {$id}")->fetchColumn();
    $f = new Fenster($id, $anna);
    $antwort = $f->api('restore', ['target' => 'draft', 'revision_id' => $version] + $gelesen($f));
    T::same([200, true, null], [$antwort['status'], $antwort['data']['unchanged'] ?? null, $fassung($id)], 'ohne Fassung: nichts geändert, der Editor bleibt stehen');
    $auto = $f->autosave(['title' => 'Weitergetippt']);
    T::same([200, 'Weitergetippt'], [$auto['status'], $fassung($id)['felder']['title'] ?? null], 'und speichert weiter');

    $f = (new Fenster($id, $anna))->druecke('Arbeitsfassung speichern', ['title' => 'Titel der Fassung']);
    $alt = clone $f;
    $antwort = $f->api('restore', ['target' => 'draft', 'revision_id' => $version] + $gelesen($f));
    T::same([200, false, null], [$antwort['status'], $antwort['data']['unchanged'] ?? null, $fassung($id)], 'mit Fassung: sie entfällt, der Editor lädt neu');
    T::check(str_contains((string) ($antwort['data']['message'] ?? ''), 'entfällt'), 'die Meldung sagt es', (string) ($antwort['data']['message'] ?? ''));
    T::check($alt->autosave(['title' => 'Verspätet'])['status'] === 409 && $fassung($id) === null, 'ein verspäteter Autosave bringt sie nicht zurück');
});

T::run('Rückfragen einzeln beantworten', static function () use ($neu, $anna, $bernd, $zeile, $fassung, $frei): void {
    $id = $neu();
    $a = new Fenster($id, $anna);
    $frei();
    (new Fenster($id, $bernd))->druecke('Als Arbeitsfassung speichern', ['title' => 'Bernds Titel', 'excerpt' => 'Bernds Auszug', 'meta_title' => 'Bernds Meta']);
    $frei();
    $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug', 'meta_title' => 'Annas Meta']);
    $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine']);
    T::same(['mine', 'Bernds Titel'], [$a->wert('draft_input_choice[title]'), $fassung($id)['felder']['title']], 'erste Antwort bleibt gewählt, gespeichert ist noch nichts');
    T::check(str_contains($a->html, 'geändert: Auszug, Meta-Titel.'), 'die Meldung nennt nur die offenen Felder');
    $a->druecke('Auswahl speichern', ['draft_input_choice[excerpt]' => 'theirs']);
    T::same(['mine', 'theirs', ''], [$a->wert('draft_input_choice[title]'), $a->wert('draft_input_choice[excerpt]'), $a->wert('draft_input_choice[meta_title]')], 'zwei Antworten');
    T::check(preg_match('/<legend[^>]*>Auszug<\/legend>.*?Annas.*?<\/fieldset>/s', $a->html) === 1, 'auch die beantwortete Frage zeigt noch beide Werte');

    // Ändert Bernd ein schon beantwortetes Feld, gilt die Antwort dazu nicht mehr.
    $frei();
    (new Fenster($id, $bernd))->druecke('Arbeitsfassung speichern', ['title' => 'Bernds zweiter Titel']);
    $frei();
    $a->druecke('Auswahl speichern', ['draft_input_choice[meta_title]' => 'mine']);
    T::same(['', 'theirs', 'mine', 'Bernds zweiter Titel'], [$a->wert('draft_input_choice[title]'), $a->wert('draft_input_choice[excerpt]'), $a->wert('draft_input_choice[meta_title]'), $fassung($id)['felder']['title']], 'neuer Wert: Frage ohne Vorauswahl');
    $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine']);
    $felder = $fassung($id)['felder'];
    T::same(['Annas Titel', 'Bernds Auszug', 'Annas Meta', false], [$felder['title'], $felder['excerpt'], $felder['meta_title'], str_contains($a->html, 'data-draft-question')], 'alle Antworten gelten');

    // Dasselbe ohne Arbeitsfassung, wenn sie inzwischen verworfen wurde, und mit einem Fehler dazwischen.
    $id = $neu();
    $a = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug']);
    $frei();
    (new Fenster($id, $bernd))->druecke('Ja, verwerfen');
    $frei();
    $a->druecke('Änderungen veröffentlichen');
    $a->druecke('Aktualisieren', ['draft_input_choice[title]' => 'mine']);
    T::check($zeile($id)['title'] !== 'Annas Titel' && $a->wert('draft_input_choice[title]') === 'mine', 'direktes Speichern merkt sich die Antwort ebenso');
    $a->druecke('Als Arbeitsfassung speichern', ['draft_input_choice[excerpt]' => 'mine', 'expires_date' => '2020-13-45']);
    T::same([null, 'mine', 'mine'], [$fassung($id), $a->wert('draft_input_choice[title]'), $a->wert('draft_input_choice[excerpt]')], 'nach einer anderen Ablehnung stehen die Antworten noch da');
    $a->druecke('Aktualisieren', ['expires_date' => '']);
    T::same(['Annas Titel', 'Annas Auszug'], [$zeile($id)['title'], $zeile($id)['excerpt']], 'beides gespeichert');
});

T::run('Eigener Wert der Arbeitsfassung wurde zurückgenommen', static function () use ($neu, $anna, $bernd, $zeile, $fassung, $frei): void {
    $id = $neu();
    $titel = $zeile($id)['title'];
    $a = new Fenster($id, $anna);
    $a->uebernimm($a->autosave(['title' => 'Annas Titel'])['data']);
    $frei();
    (new Fenster($id, $bernd))->druecke('Ja, verwerfen');
    $frei();
    (new Fenster($id, $bernd))->druecke('Als Arbeitsfassung speichern', ['keywords' => 'bernd']);
    $frei();
    $auto = $a->autosave(['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug']);
    T::same([409, 'draft_conflict'], [$auto['status'], $auto['data']['code'] ?? ''], 'Autosave meldet kein „gesichert“, wenn der gezeigte Titel nirgends steht');
    $a->druecke('Aktualisieren', ['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug']);
    T::check($zeile($id)['title'] === $titel && $a->wert('title') === 'Annas Titel' && str_contains($a->html, 'draft_input_choice[title]') && !str_contains($a->html, 'draft_input_choice[excerpt]'), 'Rückfrage nur zum Titel');
    $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine']);
    T::same(['Annas Titel', 'Annas Auszug', 'bernd'], [$fassung($id)['felder']['title'], $fassung($id)['felder']['excerpt'], $fassung($id)['felder']['keywords']], 'mit Antwort steht alles in der Fassung');

    // Bernd setzt nur das Feld zurück.
    $id = $neu();
    $titel = $zeile($id)['title'];
    $a = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug']);
    $frei();
    (new Fenster($id, $bernd))->druecke('Arbeitsfassung speichern', ['title' => $titel]);
    $frei();
    $a->druecke('Änderungen veröffentlichen');
    T::check($zeile($id)['excerpt'] === 'Alter Auszug' && $a->wert('title') === 'Annas Titel' && str_contains($a->html, 'draft_input_choice[title]'), 'nicht veröffentlicht, Rückfrage zum Titel', $zeile($id)['excerpt']);
    $a->druecke('Änderungen veröffentlichen', ['draft_input_choice[title]' => 'theirs']);
    T::same([$titel, 'Annas Auszug', null], [$zeile($id)['title'], $zeile($id)['excerpt'], $fassung($id)], 'mit Antwort veröffentlicht');

    // Wer den Wert selbst zurücknimmt, wird nicht gefragt.
    $id = $neu();
    $titel = $zeile($id)['title'];
    $a = new Fenster($id, $anna);
    $a->uebernimm($a->autosave(['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug'])['data']);
    $auto = $a->autosave(['title' => $titel, 'excerpt' => 'Annas Auszug']);
    $a->uebernimm($auto['data']);
    T::same([200, 200], [$auto['status'], $a->autosave(['title' => $titel, 'excerpt' => 'Annas zweiter'])['status']], 'selbst zurückgenommen: keine Rückfrage');
});

T::run('Ordner „temp“ in der Mediathek', static function () use ($neu, $anna, $zeile, $fassung): void {
    $block = static fn (string $typ, array $daten): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'block00001', 'type' => $typ, 'data' => $daten]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $faelle = [
        'Titelbild' => ['featured_image' => '/uploads/temp/bild.png'], 'Unterordner' => ['featured_image' => '/uploads/2024/temp/bild.png'], 'Bildblock' => ['content' => $block('image', ['file' => ['url' => '/uploads/temp/bild.png']])],
        'Codeblock' => ['content' => $block('code', ['code' => 'var/temp/protokoll.log'])], 'Pfad wie ein Systemordner' => ['content' => $block('code', ['code' => 'pages/temp/seite.log'])],
        'Absatz' => ['content' => $block('paragraph', ['text' => 'Lege Dateien unter /uploads/2024/temp/log.txt ab'])], 'Titel' => ['title' => 'src/temp/hinweis'], 'Titel mit Adresse' => ['title' => '/uploads/pages/temp/x'],
    ];
    foreach ($faelle as $art => $eingabe) {
        $id = $neu();
        $f = new Fenster($id, $anna);
        $auto = $f->autosave($eingabe);
        $feld = array_key_first($eingabe);
        T::same([200, true], [$auto['status'], $fassung($id) !== null], "{$art}: Autosave");
        $f->uebernimm($auto['data']);
        $f->druecke('Aktualisieren', $eingabe);
        T::check($fassung($id) === null && str_contains(str_replace('\/', '/', $zeile($id)[$feld]), 'temp/'), "{$art}: veröffentlicht", mb_substr($zeile($id)[$feld], 0, 200));
    }
    foreach (['pages/temp', 'hub-sites/temp', 'events/temp'] as $ordner) {
        $id = $neu();
        $auto = (new Fenster($id, $anna))->autosave(['featured_image' => "/uploads/{$ordner}/x.png"]);
        T::check($auto['status'] === 422 && $fassung($id) === null, "Ablage für Uploads bleibt gesperrt: {$ordner}", (string) $auto['status']);
    }
});

T::run('Verborgenes Feld in der veröffentlichten Fassung geändert', static function () use ($neu, $anna, $pdo, $zeile, $fassung): void {
    $pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json, settings_json) VALUES (1001, 'Nur Redaktion', 'nur-redaktion', '[\"post\"]', '{\"locations\":{\"categories\":[],\"templates\":[],\"roles\":[\"editor\"]}}')");
    $pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1001, 'Intern', 'intern', 'text')");
    $werte = static fn (string $hinweis, ?string $intern): string => (string) json_encode(['v' => 1, 'fields' => array_filter(['hinweis' => $hinweis, 'intern' => $intern], static fn (?string $wert): bool => $wert !== null)]);
    $gespeichert = static fn (int $id): array => array_intersect_key(json_decode((string) $zeile($id)['custom_fields_json'], true)['fields'] ?? [], ['hinweis' => 1, 'intern' => 1]) + ['intern' => null];
    try {
        foreach (['neuer Wert' => 'NEU', 'geleert' => null] as $art => $intern) {
            $id = $neu(['custom_fields_json' => $werte('eins', 'alt')]);
            (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['custom_fields[hinweis]' => 'zwei']);
            $pdo->prepare('UPDATE cms_posts SET custom_fields_json = ? WHERE id = ?')->execute([$werte('eins', $intern), $id]);
            $f = new Fenster($id, $anna);
            T::check(!str_contains($f->html, 'data-draft-question') && !str_contains($f->text(), 'Weitere Felder geändert'), "{$art}: keine Rückfrage, keine falsche Zuordnung");
            $f->druecke('Änderungen veröffentlichen');
            T::same([['hinweis' => 'zwei', 'intern' => $intern], null], [$gespeichert($id), $fassung($id)], "{$art}: beide Änderungen gelten");
        }
        foreach (['draft' => 'zwei', 'published' => 'drei'] as $wahl => $soll) {
            $id = $neu(['custom_fields_json' => $werte('eins', 'alt')]);
            (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['custom_fields[hinweis]' => 'zwei', 'title' => 'Neu']);
            $pdo->prepare('UPDATE cms_posts SET custom_fields_json = ? WHERE id = ?')->execute([$werte('drei', 'NEU'), $id]);
            $f = new Fenster($id, $anna);
            T::check(str_contains($f->html, 'draft_choice[custom_fields]') && !str_contains($f->text(), 'Weitere Felder geändert'), "Auswahl {$wahl}: gefragt wird nur nach dem sichtbaren Feld");
            $f->druecke('Arbeitsfassung speichern', ['excerpt' => 'Zwischenstand']);
            $f->druecke('Änderungen veröffentlichen', ['draft_choice[custom_fields]' => $wahl]);
            T::same(['hinweis' => $soll, 'intern' => 'NEU'], $gespeichert($id), "Auswahl {$wahl}: der verborgene Wert bleibt der veröffentlichte");
        }
    } finally {
        $pdo->exec('DELETE FROM cms_custom_fields WHERE group_id = 1001');
        $pdo->exec('DELETE FROM cms_custom_field_groups WHERE id = 1001');
    }
});
