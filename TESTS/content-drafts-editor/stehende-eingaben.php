<?php
/**
 * Teil von content-drafts-editor: Eingaben, die nach einer Ablehnung oder Übernahme stehen bleiben, gelten nicht als gelesener Stand, und
 * „DE nach EN kopieren“ ersetzt keinen englischen Text, den niemand gesehen hat, weder im Editor noch aus der Übersetzungsübersicht.
 * Läuft im Rahmen von run.php und nutzt dessen Helfer.
 */

declare(strict_types=1);

$dialog = static fn (Fenster $fenster): string => html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags(explode('</section>', explode('data-edit-conflict', $fenster->html)[1] ?? '')[0])));

T::run('Status und Termin aus einem Fenster, das sie nie gelesen hat', static function () use ($neu, $anna, $bernd, $zeile, $fassung, $frei, $dialog): void {
    $obererKnopf = static function (Fenster $f, array $eingaben = []): void {
        $antworten = preg_match_all('/name="draft_input_choice\[([\w.-]+)\]"/', $f->html, $felder) > 0 ? array_fill_keys(array_map(static fn (string $feld): string => "draft_input_choice[{$feld}]", array_unique($felder[1])), 'theirs') : [];
        $f->druecke($f->kopf()[0], $eingaben + $antworten);
    };

    // Als Entwurf geöffnet, inzwischen veröffentlicht und mit Arbeitsfassung
    foreach (['nach der Ablehnung' => false, 'nach „Bearbeitung übernehmen“' => true] as $art => $uebernahme) {
        $id = $neu(['status' => 'draft']);
        $a = new Fenster($id, $anna);
        $frei();
        $b = new Fenster($id, $bernd);
        if ($uebernahme) {
            // Den Knopf zur Übernahme zeigt nur ein Fenster, das während Bernds Bearbeitung entstand.
            $a = new Fenster($id, $anna);
        }
        $b->druecke('Veröffentlichen')->autosave(['excerpt' => 'Bernd ist noch nicht fertig']);
        T::check($zeile($id)['status'] === 'published' && $fassung($id) !== null, 'veröffentlicht, mit Arbeitsfassung');
        if ($uebernahme) {
            $a->druecke('Bearbeitung übernehmen', ['title' => 'Annas Titel']);
        } else {
            $frei();
            $a->druecke('Speichern', ['title' => 'Annas Titel']);
            T::check(str_contains($dialog($a), 'Status'), 'die erste Rückfrage nennt den Status', $dialog($a));
        }
        T::same('draft', $a->wert('status'), "{$art}: das Formular zeigt weiter den alten Status");
        $genannt = false;
        for ($klick = 1; $klick <= 4; $klick++) {
            $obererKnopf($a);
            T::same('published', $zeile($id)['status'], "{$art}, Klick {$klick}: der Beitrag bleibt online");
            $genannt = $genannt || str_contains($dialog($a), 'Status');
        }
        T::check($genannt, "{$art}: die Rückfrage nennt den Status", $dialog($a));
        for ($klick = 1; $klick <= 4 && $fassung($id) !== null; $klick++) {
            $dialog($a) !== '' ? $a->druecke('Meine Fassung speichern') : $obererKnopf($a);
        }
        T::same(['draft', null], [$zeile($id)['status'], $fassung($id)], "{$art}: mit der Antwort gilt der eigene Status");
    }

    // Fenster von vor dem Update
    $id = $neu();
    $a = new Fenster($id, $anna);
    $frei();
    $b = (new Fenster($id, $bernd))->druecke('Aktualisieren', ['status' => 'private', 'publish_date' => '2020-05-05', 'planned_date' => '2031-06-07', 'planned_time' => '08:09']);
    $b->autosave(['excerpt' => 'Bernd ist noch nicht fertig']);
    $frei();
    $a->druecke('Aktualisieren', ['title' => 'Annas Titel'], ['draft_version', 'draft_read', 'draft_controls', 'save_target']);
    for ($klick = 1; $klick <= 4; $klick++) {
        $obererKnopf($a);
        T::same(['private', '2020-05-05', '2031-06-07 08:09:00', 'Alter Auszug'], [$zeile($id)['status'], substr((string) $zeile($id)['published_at'], 0, 10), $zeile($id)['planned_at'], $zeile($id)['excerpt']], "altes Fenster, Klick {$klick}: privat, mit Bernds Terminen und ohne seinen unfertigen Auszug");
    }
    T::check(str_contains($dialog($a), 'Status') && str_contains($dialog($a), 'Veröffentlichungsdatum') && str_contains($dialog($a), '07.06.2031'), 'die Rückfrage nennt Status und beide Termine', $dialog($a));
    for ($klick = 1; $klick <= 3 && $fassung($id) !== null; $klick++) {
        $obererKnopf($a, ['draft_input_choice[title]' => 'mine', 'status' => 'private', 'publish_date' => '2020-05-05', 'planned_date' => '2031-06-07', 'planned_time' => '08:09']);
        T::same('', $dialog($a), 'der gespeicherte Stand im Formular: keine Frage nach Status und Terminen');
    }
    T::same(['private', 'Annas Titel', '2031-06-07 08:09:00'], [$zeile($id)['status'], $zeile($id)['title'], $zeile($id)['planned_at']], 'danach veröffentlicht sie nur ihren Titel in den privaten Beitrag');
});

T::run('DE nach EN kopieren: Beitrag ohne Arbeitsfassung', static function () use ($neu, $anna, $bernd, $pdo, $zeile, $frei): void {
    $id = $neu(['status' => 'draft']);
    $a = new Fenster($id, $anna, 'en');
    $frei();
    $b = new Fenster($id, $bernd, 'en');
    foreach (['Bernd eins', 'Bernd zwei'] as $titel) {
        $auto = $b->autosave(['title_en' => $titel, 'keywords' => 'x'], $titel === 'Bernd eins' ? [] : ['edit_base_version']);
        T::same('saved', $auto['data']['mode'] ?? '', "Autosave „{$titel}“", json_encode($auto['data'], JSON_UNESCAPED_UNICODE));
    }
    $a->druecke('DE nach EN kopieren', ['excerpt_en' => 'Typed by Anna']);
    T::check($zeile($id)['title_en'] === 'Bernd zwei' && str_contains($a->html, 'Bernd bearbeitet diesen Beitrag gerade'), 'während Bernd schreibt', $a->text());
    $frei();
    $a->druecke('DE nach EN kopieren');
    T::check($zeile($id)['title_en'] === 'Bernd zwei' && $a->wert('excerpt_en') === 'Typed by Anna' && str_contains($a->html, 'Die englische Fassung wurde inzwischen an anderer Stelle geändert'), 'Text, den das Fenster nie gezeigt hat, bleibt; die Eingaben auch', mb_substr($a->text(), 0, 300));

    // Neu geöffnet gilt der Text als gesehen, und der ersetzte steht in einer Revision, auch wenn ihn nur der Autosave kannte.
    (new Fenster($id, $anna, 'en'))->druecke('DE nach EN kopieren');
    T::same($zeile($id)['title'], $zeile($id)['title_en'], 'neu geöffnet: kopiert');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_post_revisions WHERE post_id = {$id} AND title_en = 'Bernd zwei'")->fetchColumn(), 'der ersetzte Text steht in einer Revision');

    // Nur die deutsche Fassung ist anders: Das ist der Text, den die Kopie holen soll.
    $id = $neu(['status' => 'draft']);
    $a = new Fenster($id, $anna, 'en');
    $frei();
    (new Fenster($id, $bernd))->druecke('Speichern', ['title' => 'Neuer deutscher Titel']);
    $frei();
    $a->druecke('DE nach EN kopieren');
    T::same('Neuer deutscher Titel', $zeile($id)['title_en'], 'neuer deutscher Text hindert die Kopie nicht');
});

T::run('Ungültige Zahl in einem eigenen Feld bleibt stehen', static function () use ($neu, $anna, $zeile): void {
    foreach (['published' => ['Aktualisieren', 'Als Arbeitsfassung speichern'], 'draft' => ['Speichern']] as $status => $knoepfe) {
        foreach ($knoepfe as $knopf) {
            $id = $neu(['status' => $status, 'custom_fields_json' => '{"v":1,"fields":{"zahl":5}}']);
            $f = (new Fenster($id, $anna))->druecke($knopf, ['title' => 'Neuer Titel', 'custom_fields[zahl]' => '1.234,50']);
            T::check(str_contains($f->html, 'bitte eine Zahl ohne Tausendertrennzeichen') && $f->wert('title') === 'Neuer Titel', "{$status}, „{$knopf}“: abgelehnt");
            T::same('1.234,50', $f->wert('custom_fields[zahl]'), "{$status}, „{$knopf}“: die Eingabe steht im Feld");
        }
    }
    // Dasselbe galt für die Kennzeichnung „Anzeige“.
    $f = (new Fenster($neu(), $anna))->druecke('Aktualisieren', ['sponsored_enabled' => '1', 'sponsor_name' => 'Muster GmbH', 'sponsor_url' => 'keine adresse']);
    T::same(['Muster GmbH', 'keine adresse'], [$f->wert('sponsor_name'), $f->wert('sponsor_url')], 'ungültige Sponsor-Adresse bleibt stehen');
    $f = (new Fenster($id = $neu(['custom_fields_json' => '{"v":1,"fields":{"zahl":5}}']), $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
    $f->druecke('Änderungen veröffentlichen', ['custom_fields[zahl]' => '1.234,50']);
    T::same(['1.234,50', 'published'], [$f->wert('custom_fields[zahl]'), $zeile($id)['status']], 'mit Arbeitsfassung ebenso');
});

T::run('Übersetzungsübersicht und Arbeitsfassung', static function () use ($neu, $anna, $bernd, $pdo, $zeile, $fassung, $frei, $json, $site): void {
    $ohneEnglisch = ['title_en' => '', 'content_en' => '', 'excerpt_en' => '', 'slug_en' => ''];
    $zelle = static function (int $id) use ($site, $bernd, $zeile): string {
        $html = $site->request('/admin/translations?type=post&q=' . rawurlencode((string) $zeile($id)['title']), $bernd)['body'];
        foreach (explode('<tr>', $html) as $reihe) {
            if (str_contains($reihe, "/admin/posts?action=edit&amp;id={$id}\"")) {
                return explode('</tr>', $reihe)[0];
            }
        }

        return '';
    };
    $anlegen = static function (int $id) use ($site, $bernd): string {
        preg_match('/name="csrf_token" value="([^"]+)"/', $site->request('/admin/translations', $bernd)['body'], $treffer);
        $antwort = $site->request('/admin/translations', $bernd, ['csrf_token' => $treffer[1] ?? '', 'action' => 'create', 'type' => 'post', 'id' => (string) $id, 'locale' => 'en', 'return' => '/admin/translations']);
        $html = $site->request($antwort['location'], $bernd)['body'];

        return html_entity_decode(preg_match('/<div class="alert cms-admin-alert[^>]*>\s*<div class="d-flex">\s*<div class="w-100">\s*<div>([^<]*)/', $html, $treffer) === 1 ? $treffer[1] : 'keine Meldung', ENT_QUOTES);
    };

    // Übersetzung begonnen, noch nicht veröffentlicht
    $id = $neu($ohneEnglisch);
    (new Fenster($id, $anna, 'en'))->druecke('Als Arbeitsfassung speichern', ['title_en' => 'My careful translation', 'content_en' => $json('Careful text'), 'excerpt_en' => 'Careful excerpt']);
    $frei();
    T::check(str_contains($zelle($id), 'In Arbeitsfassung') && !str_contains($zelle($id), 'Übersetzung anlegen') && str_contains($zelle($id), "action=edit&amp;id={$id}&amp;lang=en"), 'Übersicht: Arbeitsfassung mit „Bearbeiten“', $zelle($id));
    $meldung = $anlegen($id);
    $felder = $fassung($id)['felder'] ?? [];
    T::same(['My careful translation', 'Careful excerpt', true], [$felder['title_en'] ?? '', $felder['excerpt_en'] ?? '', str_contains($felder['content_en'] ?? '', 'Careful text')], 'ein alter Klick auf „Übersetzung anlegen“ ersetzt sie nicht');
    T::check(str_contains($meldung, 'In der Arbeitsfassung steht schon eigener Text: Titel (Englisch)') && str_contains($meldung, 'im Editor'), 'die Meldung nennt den Grund', $meldung);

    // Nur Deutsch in der Arbeitsfassung: Kopiert wird dorthin, und die Meldung sagt es.
    $id = $neu($ohneEnglisch);
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Deutsch neu']);
    $frei();
    T::check(!str_contains($zelle($id), 'In Arbeitsfassung') && str_contains($zelle($id), 'Übersetzung anlegen'), 'ohne englischen Text bleibt „Übersetzung anlegen“', $zelle($id));
    $meldung = $anlegen($id);
    T::same(['Deutsch neu', ''], [$fassung($id)['felder']['title_en'] ?? '', $zeile($id)['title_en']], 'kopiert in die Arbeitsfassung');
    T::check(str_contains($meldung, 'In die Arbeitsfassung kopiert, noch nicht veröffentlicht') && !str_contains($meldung, 'Übersetzung angelegt'), 'Meldung', $meldung);
    T::check(str_contains($zelle($id), 'In Arbeitsfassung') && !str_contains($zelle($id), 'Übersetzung anlegen'), 'danach führt die Übersicht in den Editor', $zelle($id));

    // Ohne Arbeitsfassung wie bisher
    $id = $neu($ohneEnglisch);
    $meldung = $anlegen($id);
    T::same([$zeile($id)['title'], null], [$zeile($id)['title_en'], $fassung($id)], 'ohne Arbeitsfassung direkt in den Beitrag');
    T::check(str_contains($meldung, 'Übersetzung angelegt (Kopie des deutschen Inhalts).'), 'Meldung wie bisher', $meldung);

    $pdo->exec("UPDATE cms_posts SET title_en = 'Written meanwhile' WHERE id = {$id}");
    $meldung = $anlegen($id);
    T::same(['Written meanwhile', 'Es gibt inzwischen eine englische Fassung. „Bearbeiten“ öffnet sie im Editor.'], [$zeile($id)['title_en'], $meldung], 'veraltete Übersicht ersetzt keinen vorhandenen Text');

    // Fremde Sperre: In der Übersicht gibt es keinen Editor mit Eingaben.
    $id = $neu($ohneEnglisch);
    (new Fenster($id, $anna))->autosave(['title' => 'Anna schreibt']);
    $meldung = $anlegen($id);
    T::check(str_contains($meldung, 'Nicht ausgeführt: Anna Beispiel bearbeitet diesen Beitrag gerade.') && !str_contains($meldung, 'Eingaben'), 'Meldung bei fremder Sperre', $meldung);
    $frei();
    $a = new Fenster($id, $anna, 'en');
    $frei();
    new Fenster($id, $bernd);
    $a->druecke('DE nach EN kopieren');
    T::check(str_contains($a->html, 'Deine Eingaben stehen unverändert im Editor.'), 'aus dem Editor weiter mit dem Satz zu den Eingaben');
});
