<?php
/**
 * Teil von content-drafts-editor: Zwei Personen am selben Beitrag. Kopieren, Version laden und Freigeben wirken nie auf etwas, das der
 * Editor nicht zeigt oder nennt, und eine Ablehnung lässt die Eingaben stehen. Läuft im Rahmen von run.php und nutzt dessen Helfer.
 */

declare(strict_types=1);

$sichtbar = static function (Fenster $fenster): string {
    $hinweis = \Dom\HTMLDocument::createFromString($fenster->html, LIBXML_NOERROR)->getElementById('contentDraftPanel');
    foreach ($hinweis?->querySelectorAll('details') ?? [] as $zugeklappt) {
        $zugeklappt->remove();
    }

    return trim((string) preg_replace('/\s+/', ' ', $hinweis->textContent ?? ''));
};

T::run('DE nach EN kopieren: Arbeitsfassung oder englischer Text inzwischen weg', static function () use ($neu, $anna, $bernd, $zeile, $fassung, $frei, $json): void {
    foreach (['Ja, verwerfen' => [], 'Änderungen veröffentlichen' => ['title_en' => 'New by Bernd', 'content_en' => $json('Text by Bernd')]] as $knopf => $eingaben) {
        $id = $neu();
        $a = (new Fenster($id, $anna, 'en'))->druecke('Als Arbeitsfassung speichern', ['title_en' => 'Draft by Anna']);
        $frei();
        (new Fenster($id, $bernd, 'en'))->druecke($knopf, $eingaben);
        $frei();
        $vorher = $zeile($id);
        $a->druecke('DE nach EN kopieren', ['keywords' => 'Annas Keywords']);
        T::same([$vorher, null], [$zeile($id), $fassung($id)], "Bernd: „{$knopf}“, der Beitrag bleibt unverändert");
        T::check(str_contains($a->html, 'inzwischen verworfen oder veröffentlicht') && $a->wert('keywords') === 'Annas Keywords' && $a->wert('title_en') === 'Draft by Anna', 'Meldung, Eingaben im Editor', mb_substr($a->text(), 0, 300));
    }

    // Ohne Arbeitsfassung zählt genauso, welchen englischen Text das Fenster gelesen hat.
    $id = $neu();
    $a = new Fenster($id, $anna, 'en');
    $frei();
    (new Fenster($id, $bernd, 'en'))->druecke('Aktualisieren', ['title_en' => 'New by Bernd']);
    $frei();
    $a->druecke('DE nach EN kopieren');
    T::check($zeile($id)['title_en'] === 'New by Bernd' && str_contains($a->html, 'an anderer Stelle geändert: Titel (Englisch)'), 'direkt gespeichertes Englisch bleibt', (string) $zeile($id)['title_en']);
    $a = (new Fenster($id, $anna, 'en'))->druecke('DE nach EN kopieren');
    T::same([$zeile($id)['title'], null], [$zeile($id)['title_en'], $fassung($id)], 'neu geöffnet: kopiert wie bisher direkt in den Beitrag');
    $leer = $neu(['title' => '', 'content' => '', 'excerpt' => '']);
    $a = (new Fenster($leer, $anna, 'en'))->druecke('DE nach EN kopieren');
    T::check(str_contains($a->html, 'keinen kopierbaren Inhalt') && $zeile($leer)['title_en'] !== '', 'ohne deutschen Text: Meldung');
});

T::run('DE nach EN kopieren: Ablehnung lässt den Editor offen', static function () use ($neu, $anna, $bernd, $fassung, $frei): void {
    $id = $neu();
    $a = new Fenster($id, $anna, 'en');
    $frei();
    (new Fenster($id, $bernd, 'en'))->druecke('Als Arbeitsfassung speichern', ['title_en' => 'Written by Bernd']);
    $eingaben = ['keywords' => 'Annas Keywords', 'custom_fields[hinweis]' => 'Annas Hinweis', 'excerpt_en' => 'Typed by Anna'];
    foreach (['Bernd bearbeitet diesen Beitrag gerade' => false, 'an anderer Stelle geändert: Titel (Englisch)' => true] as $meldung => $freigegeben) {
        if ($freigegeben) {
            $frei();
        }
        $a->druecke('DE nach EN kopieren', $eingaben);
        T::check(str_contains($a->html, $meldung), "Meldung „{$meldung}“");
        T::same(array_values($eingaben), array_map($a->wert(...), array_keys($eingaben)), 'alle Eingaben stehen im Editor');
        T::same('Written by Bernd', $fassung($id)['felder']['title_en'] ?? '', 'Bernds Text bleibt');
    }
});

T::run('Kopieren und Version laden gehen vom gezeigten Stand aus', static function () use ($neu, $anna, $pdo, $fassung, $kategorie): void {
    $id = $neu(['title' => 'Deutsch alt']);
    (new Fenster($id, $anna, 'en'))->druecke('Als Arbeitsfassung speichern', ['keywords' => 'x']);
    $pdo->exec("UPDATE cms_posts SET title = 'Deutsch neu' WHERE id = {$id}");
    $f = new Fenster($id, $anna, 'en');
    T::same('Deutsch neu', $f->wert('title'), 'der Editor zeigt den neuen deutschen Titel');
    $f->druecke('DE nach EN kopieren');
    T::same('Deutsch neu', $fassung($id)['felder']['title_en'] ?? '', 'kopiert wird er, nicht der von damals');

    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Aktualisieren', ['title' => 'Zweiter Stand']);
    $f->druecke('Als Arbeitsfassung speichern', ['keywords' => 'x']);
    $weitere = (int) $pdo->query("SELECT id FROM cms_post_categories WHERE id <> {$kategorie} ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->exec("INSERT INTO cms_post_category_rel (post_id, category_id) VALUES ({$id}, {$weitere})");
    $f = new Fenster($id, $anna);
    $version = (string) $pdo->query("SELECT MIN(id) FROM cms_post_revisions WHERE post_id = {$id}")->fetchColumn();
    $antwort = $f->api('restore', ['revision_id' => $version, 'target' => 'draft', 'draft_version' => $f->wert('draft_version'), 'draft_read' => $f->wert('draft_read')]);
    T::same([200, [$weitere]], [$antwort['status'], array_map(intval(...), $fassung($id)['felder']['additional_category_ids'] ?? [])], 'neu hinzugekommene weitere Kategorie bleibt beim Laden einer Version');
});

T::run('Änderungen an der anderen Sprache stehen offen im Hinweis', static function () use ($neu, $anna, $bernd, $frei, $sichtbar): void {
    $id = $neu();
    $en = (new Fenster($id, $bernd, 'en'))->druecke('Als Arbeitsfassung speichern', ['title_en' => 'Half done', 'excerpt_en' => 'Not ready']);
    $frei();
    $de = new Fenster($id, $anna);
    T::check(str_contains($sichtbar($de), 'Änderungen an der englischen Fassung: Titel (Englisch), Auszug (Englisch). Veröffentlichen und Verwerfen gelten auch dafür.'), 'deutsche Ansicht nennt sie', $sichtbar($de));
    T::check(!str_contains($sichtbar($en), 'Änderungen an der'), 'die englische zeigt sie selbst', $sichtbar($en));
    $auto = $de->autosave(['title' => 'Deutsch neu']);
    T::check(str_contains((string) ($auto['data']['draft']['info'] ?? ''), 'Auszug (Englisch)'), 'auch nach dem automatischen Speichern', json_encode($auto['data'], JSON_UNESCAPED_UNICODE));
    $frei();
    T::check(str_contains($sichtbar(new Fenster($id, $bernd, 'en')), 'Änderungen an der deutschen Fassung: Titel.'), 'umgekehrt ebenso');
});

T::run('Version laden ersetzt gesicherten Text einer anderen Person', static function () use ($neu, $anna, $bernd, $pdo, $fassung, $frei, $json): void {
    foreach (['autosave', 'Schaltfläche'] as $weg) {
        $id = $neu(['content_en' => $json('Text one')]);
        (new Fenster($id, $anna, 'en'))->druecke('Aktualisieren', ['content_en' => $json('Text two')]);
        $version = (string) $pdo->query("SELECT MIN(id) FROM cms_post_revisions WHERE post_id = {$id}")->fetchColumn();
        $a = new Fenster($id, $anna, 'en');
        $text = $json('Long text by Anna');
        if ($weg === 'autosave') {
            $auto = $a->autosave(['content_en' => $text]);
            T::check(str_contains((string) ($auto['data']['revision_question'] ?? ''), 'Inhalt (Englisch)'), 'Rückfrage folgt dem automatischen Speichern');
            $a->uebernimm($auto['data']);
        } else {
            $a->druecke('Als Arbeitsfassung speichern', ['content_en' => $text]);
        }
        $frei();
        $b = new Fenster($id, $bernd);
        $warnung = 'können diese Änderungen der Arbeitsfassung verloren gehen: Inhalt (Englisch).';
        T::check(preg_match('/id="postRevisionDraftButton" data-draft-revision data-confirm-text="[^"]*' . preg_quote($warnung, '/') . '"/', $b->html) === 1, 'Rückfrage nennt das Feld');
        T::check(str_contains($b->html, $warnung . ' Ungespeicherte'), 'auch ohne JavaScript');
        $antwort = $b->api('restore', ['revision_id' => $version, 'target' => 'draft', 'draft_version' => $b->wert('draft_version'), 'draft_read' => $b->wert('draft_read')]);
        T::same(200, $antwort['status'], 'Bernd lädt die Version');
        $frei();
        $weiter = ['content_en' => $text, 'excerpt_en' => 'Anna types on'];
        $auto = $a->autosave($weiter);
        T::same([409, 'draft_conflict'], [$auto['status'], $auto['data']['code'] ?? ''], "{$weg}: Annas Fenster meldet nicht weiter „gespeichert“");
        // Ohne JavaScript folgt die Beschriftung dem automatischen Speichern nicht.
        $a->druecke($weg === 'autosave' ? 'Als Arbeitsfassung speichern' : 'Arbeitsfassung speichern', $weiter);
        T::check(str_contains($a->html, 'draft_input_choice[content_en]') && str_contains($a->wert('content_en'), 'Long text by Anna'), 'sie wird gefragt, ihr Text steht im Editor');
        $a->druecke('Auswahl speichern', ['draft_input_choice[content_en]' => 'mine']);
        T::same([true, 'Anna types on'], [str_contains($fassung($id)['felder']['content_en'] ?? '', 'Long text by Anna'), $fassung($id)['felder']['excerpt_en'] ?? ''], 'mit ihrer Antwort gilt er wieder');
    }
});

T::run('Freigeben mit vorhandener Arbeitsfassung', static function () use ($neu, $anna, $bernd, $pdo, $zeile, $fassung, $frei, $site): void {
    $id = $neu();
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Aus der Fassung']);
    $pdo->exec("UPDATE cms_posts SET status = 'pending' WHERE id = {$id}");
    $frei();
    $freigeben = static function () use ($id, $bernd, $site): string {
        $html = $site->request("/admin/posts?action=edit&id={$id}", $bernd)['body'];
        $formular = explode('</form>', explode('data-workflow-form', $html)[1] ?? '')[0];
        preg_match_all('/name="([^"]+)" value="([^"]*)"/', $formular, $felder);
        $site->request('/admin/posts', $bernd, ['workflow_action' => 'approve'] + array_combine($felder[1], array_map(html_entity_decode(...), $felder[2])));

        return $site->request("/admin/posts?action=edit&id={$id}", $bernd)['body'];
    };
    $antwort = $freigeben();
    T::check($zeile($id)['status'] === 'pending' && $fassung($id) !== null && str_contains($antwort, 'Übernimm oder verwirf die Arbeitsfassung zuerst.'), 'abgelehnt mit Hinweis', (string) $zeile($id)['status']);
    (new Fenster($id, $bernd))->druecke('Änderungen übernehmen');
    T::same(['pending', 'Aus der Fassung', null], [$zeile($id)['status'], $zeile($id)['title'], $fassung($id)], 'übernommen, weiter zur Prüfung');
    $freigeben();
    T::same(['published', 'Aus der Fassung'], [$zeile($id)['status'], $zeile($id)['title']], 'danach geht das gezeigte live');
});

T::run('Direktes Speichern: Rückfrage nennt fremden Termin und Keywords', static function () use ($neu, $anna, $bernd, $zeile, $frei): void {
    $id = $neu(['published_at' => '2097-01-01 08:00:00']);
    $a = new Fenster($id, $anna);
    $frei();
    (new Fenster($id, $bernd))->druecke('Aktualisieren', ['publish_date' => '2097-02-01', 'keywords' => 'von Bernd']);
    $frei();
    $a->druecke('Aktualisieren', ['title' => 'Tippfehler behoben']);
    preg_match_all('/<dt class="cms-revision-fields__label">([^<]+)/', explode('</section>', explode('data-edit-conflict', $a->html)[1] ?? '')[0], $felder);
    T::same(['Titel', 'Veröffentlichungsdatum', 'Keywords'], $felder[1], 'genau die abweichenden Angaben');
    T::check(str_contains($a->text(), '01.02.2097') && str_contains($a->text(), '01.01.2097') && $zeile($id)['published_at'] === '2097-02-01 08:00:00', 'beide Termine, noch nichts geändert');
});

T::run('Arbeitsfassung setzt Veröffentlichtes auf einen früheren Wert zurück', static function () use ($neu, $anna, $bernd, $zeile, $fassung, $frei): void {
    $id = $neu();
    $alt = $zeile($id)['title_en'];
    $de = new Fenster($id, $anna);
    $frei();
    $en = new Fenster($id, $anna, 'en');
    $frei();
    $ohne = new Fenster($id, $anna);
    $frei();
    $b = (new Fenster($id, $bernd, 'en'))->druecke('Aktualisieren', ['title_en' => 'New by Bernd']);
    $b->druecke('Als Arbeitsfassung speichern', ['title_en' => $alt]);
    $frei();

    $de->druecke('Aktualisieren', ['title' => 'Titel von Anna']);
    T::same(['New by Bernd', $alt, 'Titel von Anna'], [$zeile($id)['title_en'], $fassung($id)['felder']['title_en'] ?? '', $fassung($id)['felder']['title'] ?? ''], 'nichts veröffentlicht, Annas Titel steht in der Fassung');
    T::check(str_contains($de->html, 'bisher nicht gezeigt hat: Titel (Englisch).'), 'Meldung nennt das englische Feld', mb_substr($de->text(), 0, 300));

    $auto = $en->autosave(['title_en' => 'New by Anna']);
    T::same([409, 'draft_conflict'], [$auto['status'], $auto['data']['code'] ?? ''], 'dieselbe Angabe: Autosave fragt nach');
    $en->druecke('Als Arbeitsfassung speichern', ['title_en' => 'New by Anna']);
    T::check(str_contains($en->html, 'draft_input_choice[title_en]') && $fassung($id)['felder']['title_en'] === $alt, 'Speichern ebenso');
    $en->druecke('Auswahl speichern', ['draft_input_choice[title_en]' => 'theirs']);
    T::same($alt, $fassung($id)['felder']['title_en'] ?? '', 'mit der Antwort gilt die Arbeitsfassung');

    $frei();
    $ohne->druecke('Aktualisieren');
    T::check($zeile($id)['title_en'] === 'New by Bernd' && str_contains($ohne->html, 'bisher nicht gezeigt hat'), 'auch ohne eigene Eingabe wird nichts ungesehen veröffentlicht');
    $ohne->druecke('Änderungen veröffentlichen');
    T::same([$alt, null], [$zeile($id)['title_en'], $fassung($id)], 'nach dem Zeigen schon');
});

T::run('Eigene ersetzte Eingabe neben einer Auswahl zu einem anderen Feld', static function () use ($neu, $anna, $bernd, $pdo, $zeile, $fassung, $frei): void {
    foreach (['Arbeitsfassung speichern', 'Änderungen veröffentlichen'] as $knopf) {
        $id = $neu();
        (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Annatitel', 'excerpt' => 'Annaauszug']);
        $pdo->exec("UPDATE cms_posts SET excerpt = 'Importauszug' WHERE id = {$id}");
        $a = new Fenster($id, $anna);
        $frei();
        (new Fenster($id, $bernd))->druecke('Arbeitsfassung speichern', ['title' => 'Berndtitel']);
        $frei();
        $vorher = $zeile($id);
        $a->druecke($knopf, ['draft_choice[excerpt]' => 'draft']);
        T::check(str_contains($a->html, 'draft_input_choice[title]') && $a->wert('title') === 'Annatitel', "{$knopf}: Rückfrage zum Titel, die Eingabe steht im Editor", mb_substr($a->text(), 0, 300));
        T::same(['Berndtitel', $vorher], [$fassung($id)['felder']['title'], $zeile($id)], "{$knopf}: nichts ersetzt, nichts veröffentlicht");
    }
});

T::run('Offene Rückfrage übersteht andere Aktionen', static function () use ($neu, $anna, $bernd, $zeile, $fassung, $frei): void {
    $aktionen = [
        'DE nach EN kopieren' => ['DE nach EN kopieren'],
        'Verwerfen' => ['Ja, verwerfen'],
        'Version laden' => ['Ja, laden'],
        'Bearbeitung übernehmen' => ['DE nach EN kopieren', 'Bearbeitung übernehmen'],
    ];
    foreach ($aktionen as $art => $knoepfe) {
        $id = $neu();
        $alt = $zeile($id)['title_en'];
        (new Fenster($id, $anna, 'en'))->druecke('Aktualisieren', ['meta_title' => 'Zweiter Stand']);
        $a = new Fenster($id, $anna, 'en');
        $frei();
        (new Fenster($id, $bernd, 'en'))->druecke('Als Arbeitsfassung speichern', ['title_en' => 'By Bernd', 'keywords' => 'von Bernd']);
        $frei();
        $a->druecke('Als Arbeitsfassung speichern', ['title_en' => 'By Anna']);
        T::check(str_contains($a->html, 'draft_input_choice[title_en]'), "{$art}: Rückfrage zum Titel");
        if (count($knoepfe) > 1) {
            $frei();
            new Fenster($id, $bernd);
        }
        foreach ($knoepfe as $knopf) {
            $a->druecke($knopf);
        }
        T::check($fassung($id)['felder']['title_en'] === 'By Bernd', "{$art}: nichts geändert");
        T::check(str_contains($a->html, 'draft_input_choice[title_en]') && $a->wert('title_en') === 'By Anna', "{$art}: Rückfrage und Eingabe bleiben", mb_substr($a->text(), 0, 300));
        $a->druecke('Als Arbeitsfassung speichern' === ($a->kopf()[1] ?? '') ? 'Als Arbeitsfassung speichern' : 'Arbeitsfassung speichern', ['title_en' => $alt]);
        T::check(str_contains($a->html, 'draft_input_choice[title_en]') && $a->wert('title_en') === $alt, "{$art}: der zurückgetippte Wert gilt nicht still als unverändert", mb_substr($a->text(), 0, 300));
        $a->druecke('Auswahl speichern', ['draft_input_choice[title_en]' => 'mine']);
        T::same($alt, $fassung($id)['felder']['title_en'] ?? $zeile($id)['title_en'], "{$art}: mit der Antwort gilt er");
    }

    // Sprachwechsel: Gemeinsame Angaben bleiben als Eingabe stehen, also auch die Frage dazu.
    $id = $neu();
    $a = new Fenster($id, $anna, 'en');
    $frei();
    (new Fenster($id, $bernd))->druecke('Als Arbeitsfassung speichern', ['keywords' => 'von Bernd', 'title_en' => 'x']);
    $frei();
    $a->druecke('Als Arbeitsfassung speichern', ['keywords' => 'von Anna']);
    $a->druecke('Auswahl speichern', ['_action' => 'switch_locale:de']);
    T::check($a->wert('editor_locale') === 'de' && str_contains($a->html, 'draft_input_choice[keywords]') && $a->wert('keywords') === 'von Anna', 'Sprachwechsel: Frage zu den Keywords bleibt', mb_substr($a->text(), 0, 300));
    $a->druecke('Arbeitsfassung speichern', ['keywords' => '']);
    T::check($fassung($id)['felder']['keywords'] === 'von Bernd' && str_contains($a->html, 'draft_input_choice[keywords]'), 'und gilt weiter');
});

T::run('Direkt wiederherstellen, während es eine Arbeitsfassung gibt', static function () use ($neu, $anna, $pdo, $zeile, $fassung): void {
    $hinweis = 'Die Arbeitsfassung bleibt bestehen und steht weiter im Editor.';
    $notiz = static fn (Fenster $f): string => preg_match('/<p[^>]*id="postRevisionRestoreDraftNote"[^>]*>[^<]*/', $f->html, $treffer) === 1 ? $treffer[0] : '';
    $id = $neu();
    $titel = $zeile($id)['title'];
    $f = (new Fenster($id, $anna))->druecke('Aktualisieren', ['title' => 'Zweiter Stand']);
    $version = (string) $pdo->query("SELECT MIN(id) FROM cms_post_revisions WHERE post_id = {$id}")->fetchColumn();
    T::check(str_contains($notiz($f), ' hidden'), 'ohne Arbeitsfassung steht der Hinweis nicht in der Rückfrage');
    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Titel der Fassung']);
    T::check(str_contains($notiz($f), $hinweis) && !str_contains($notiz($f), ' hidden'), 'mit Arbeitsfassung nennt ihn die Rückfrage', $notiz($f));
    $antwort = $f->api('restore', ['revision_id' => $version]);
    T::check(str_contains((string) ($antwort['data']['message'] ?? ''), $hinweis), 'und die Meldung', (string) ($antwort['data']['message'] ?? ''));
    T::same([$titel, 'Titel der Fassung'], [$zeile($id)['title'], $fassung($id)['felder']['title'] ?? ''], 'wiederhergestellt, die Fassung bleibt');
    $f = (new Fenster($id, $anna))->druecke('Ja, verwerfen');
    $neueste = (string) $pdo->query("SELECT id FROM cms_post_revisions WHERE post_id = {$id} AND title = 'Zweiter Stand' LIMIT 1")->fetchColumn();
    $antwort = $f->api('restore', ['revision_id' => $neueste]);
    T::check(str_contains((string) ($antwort['data']['message'] ?? ''), 'wiederhergestellt') && !str_contains((string) $antwort['data']['message'], 'Arbeitsfassung'), 'ohne Arbeitsfassung kein Hinweis', (string) ($antwort['data']['message'] ?? ''));
});

T::run('Aktionen, während eine andere Person bearbeitet', static function () use ($neu, $anna, $bernd, $pdo, $zeile, $fassung, $frei, $site, $adminId): void {
    foreach (['Ja, verwerfen', 'DE nach EN kopieren', 'Ja, laden'] as $knopf) {
        $id = $neu();
        (new Fenster($id, $anna, 'en'))->druecke('Aktualisieren', ['meta_title' => 'Zweiter Stand']);
        (new Fenster($id, $anna, 'en'))->druecke('Als Arbeitsfassung speichern', ['title_en' => 'Draft by Anna']);
        $b = new Fenster($id, $bernd, 'en');
        $vorher = [$zeile($id), $fassung($id)];
        $b->druecke($knopf, ['keywords' => 'Bernds Keywords']);
        T::check(str_contains($b->html, 'Nicht ausgeführt: Anna Beispiel bearbeitet diesen Beitrag gerade.') && !str_contains($b->html, 'Nicht gespeichert:'), "{$knopf}: Meldung");
        T::same($vorher, [$zeile($id), $fassung($id)], "{$knopf}: nichts ausgeführt");
        $b->druecke('Bearbeitung übernehmen');
        T::check(str_contains($b->html, 'Du bearbeitest diesen Beitrag jetzt.') && $b->wert('keywords') === 'Bernds Keywords' && str_contains($b->html, 'data-lock-state="own"'), "{$knopf}: übernommen, Eingaben stehen im Editor");
        T::same($vorher, [$zeile($id), $fassung($id)], "{$knopf}: die Übernahme speichert nichts");
        $b->druecke($knopf);
        T::check($fassung($id) != $vorher[1], "{$knopf}: danach geht es");
        $frei();
    }

    $id = $neu();
    new Fenster($id, $anna);
    $site->request('/admin/posts', $bernd, ['_action' => 'edit_takeover', 'id' => (string) $id]);
    T::same($adminId, (int) $pdo->query("SELECT user_id FROM cms_content_edit_locks WHERE content_type = 'post' AND content_id = {$id}")->fetchColumn(), 'Übernehmen nur mit Token');
});
