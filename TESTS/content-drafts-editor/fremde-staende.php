<?php
/**
 * Teil von content-drafts-editor: Ein Fenster ändert nur, was darin geändert wurde, und eine Antwort gilt nur für die gezeigten Werte.
 * Dazu der Vergleich mit dem direkten Speichern. Läuft im Rahmen von run.php und nutzt dessen Helfer.
 */

declare(strict_types=1);

$fragen = static function (Fenster $fenster): array {
    preg_match_all('/<legend class="cms-draft-choice__legend">([^<]+)/', $fenster->html, $felder);

    return $felder[1];
};

T::run('Beitrag live geändert, ohne dass es eine Arbeitsfassung gab', static function () use ($neu, $anna, $bernd, $json, $zeile, $fassung, $frei): void {
    $id = $neu();
    $a = new Fenster($id, $anna);
    $frei();
    (new Fenster($id, $bernd))->druecke('Aktualisieren', ['title' => 'Bernds Titel', 'content' => $json('Bernds Text')]);
    $frei();
    $a->druecke('Als Arbeitsfassung speichern', ['excerpt' => 'Annas Auszug']);
    T::check(!str_contains($a->html, 'Wähle, was gelten soll') && !str_contains($a->html, 'data-draft-question'), 'keine Meldung über eine Arbeitsfassung, die es nie gab');
    T::same('Annas Auszug', $fassung($id)['felder']['excerpt'] ?? null, 'die eigene Änderung ist gespeichert');
    T::same(['Bernds Titel', true], [$fassung($id)['felder']['title'], str_contains($fassung($id)['felder']['content'], 'Bernds Text')], 'Bernds Stand steht in der Arbeitsfassung');
    $a->druecke('Änderungen veröffentlichen');
    T::same(['Bernds Titel', true, 'Annas Auszug'], [$zeile($id)['title'], str_contains($zeile($id)['content'], 'Bernds Text'), $zeile($id)['excerpt']], 'und bleibt nach dem Veröffentlichen');

    // Beide haben dasselbe Feld geändert: Rückfrage, die vom Beitrag spricht.
    $id = $neu();
    $a = new Fenster($id, $anna);
    $frei();
    (new Fenster($id, $bernd))->druecke('Aktualisieren', ['title' => 'Bernds Titel']);
    $frei();
    $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug']);
    T::check($fassung($id) === null && str_contains($a->html, 'draft_input_choice[title]') && !str_contains($a->html, 'draft_input_choice[excerpt]') && !str_contains($a->html, 'Wähle, was gelten soll'), 'Rückfrage nur zum doppelt geänderten Feld');
    $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'theirs']);
    T::same([null, 'Annas Auszug'], [($fassung($id)['felder']['title'] ?? '') === 'Bernds Titel' ? null : $fassung($id), $fassung($id)['felder']['excerpt'] ?? ''], 'Antwort gilt je Feld');
});

T::run('Arbeitsfassung von einer anderen Person veröffentlicht oder verworfen', static function () use ($neu, $anna, $bernd, $zeile, $fassung, $frei, $fragen): void {
    $id = $neu();
    $a = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug']);
    $frei();
    (new Fenster($id, $bernd))->druecke('Änderungen veröffentlichen', ['title' => 'Bernds Titel']);
    $frei();
    foreach ([1 => 'Arbeitsfassung speichern', 2 => 'Als Arbeitsfassung speichern'] as $klick => $knopf) {
        $a->druecke($knopf, ['keywords' => 'neu']);
        T::check($fassung($id) === null && str_contains($a->html, 'Wähle, was gelten soll: Titel.') && $fragen($a) === ['Titel'], "Klick {$klick}: Rückfrage zum Titel, nichts gespeichert", implode(', ', $fragen($a)));
    }
    // Eine Antwort auf einen Wert, den es so nicht mehr gibt
    $frei();
    (new Fenster($id, $bernd))->druecke('Aktualisieren', ['title' => 'Bernds zweiter Titel']);
    $frei();
    $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine']);
    T::check($fassung($id) === null && str_contains($a->html, 'zweiter'), 'neuer Wert: die Rückfrage kommt noch einmal');
    $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'theirs']);
    T::same(['Bernds zweiter Titel', 'neu'], [$fassung($id)['felder']['title'] ?? null, $fassung($id)['felder']['keywords'] ?? null], 'Antwort übernommen');

    // Ohne die neuen Felder zum gelesenen Stand
    foreach (['fehlt' => null, 'unlesbar' => '%%%'] as $art => $gelesen) {
        $id = $neu();
        $a = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Titel']);
        $kopie = clone $a;
        $a->druecke('Ja, verwerfen');
        $titel = $zeile($id)['title'];
        foreach (['Änderungen veröffentlichen', 'Arbeitsfassung speichern'] as $knopf) {
            (clone $kopie)->druecke($knopf, $gelesen === null ? [] : ['draft_read' => $gelesen], ['draft_read']);
            T::same([$titel, null], [$zeile($id)['title'], $fassung($id)], "draft_read {$art}, „{$knopf}“: nichts überschrieben");
        }
    }
});

T::run('Auswahl gilt nur für die gezeigten Werte', static function () use ($neu, $anna, $bernd, $pdo, $zeile, $fassung, $frei): void {
    $id = $neu();
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
    $pdo->exec("UPDATE cms_posts SET title = 'Live eins' WHERE id = {$id}");
    $a = new Fenster($id, $anna);
    $pdo->exec("UPDATE cms_posts SET title = 'Live ZWEI' WHERE id = {$id}");
    $a->druecke('Änderungen veröffentlichen', ['draft_choice[title]' => 'draft']);
    T::check($zeile($id)['title'] === 'Live ZWEI' && str_contains($a->html, 'draft_choice[title]') && str_contains($a->text(), 'ZWEI'), 'veröffentlichter Wert ist ein anderer: neue Rückfrage', $zeile($id)['title']);
    $a->druecke('Änderungen veröffentlichen', ['draft_choice[title]' => 'draft']);
    T::same(['Fassung', null], [$zeile($id)['title'], $fassung($id)], 'zweite Antwort gilt');

    $id = $neu();
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
    $pdo->exec("UPDATE cms_posts SET title = 'Live eins' WHERE id = {$id}");
    $a = new Fenster($id, $anna);
    $frei();
    (new Fenster($id, $bernd))->druecke('Arbeitsfassung speichern', ['title' => 'Bernds D2']);
    $frei();
    $a->druecke('Auswahl speichern', ['draft_choice[title]' => 'published']);
    T::check(($fassung($id)['felder']['title'] ?? '') === 'Bernds D2' && str_contains($a->html, 'draft_choice[title]'), 'Wert der Arbeitsfassung ist ein anderer: neue Rückfrage', json_encode($fassung($id)['felder']['title'] ?? null));
    $a->druecke('Auswahl speichern', ['draft_choice[title]' => 'published']);
    T::same([null, 'Live eins'], [$fassung($id), $zeile($id)['title']], 'zweite Antwort gilt');
});

T::run('Dieselbe Zeile wie beim direkten Speichern', static function () use ($neu, $anna, $zeile, $fassung, $site): void {
    $block = static fn (string $id, string $typ, array $daten): array => ['id' => $id, 'type' => $typ, 'data' => $daten];
    $inhalt = static fn (string $text): string => (string) json_encode(['time' => 1712345678901, 'blocks' => [
        $block('absatz0001', 'paragraph', ['text' => $text]), $block('html000001', 'raw', ['html' => '<div class="kasten" id="k1">HTML</div>']),
        $block('fremd00001', 'pluginblock', ['wert' => ['a' => 1], 'html' => '<script>alert(1)</script>']),
    ], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $neuerText = 'Neu <script>alert(2)</script><img src=x onerror=alert(3)>';
    $direkt = $neu(['content' => $inhalt('Alt')]);
    (new Fenster($direkt, $anna))->druecke('Aktualisieren', ['content' => $inhalt($neuerText)]);
    $ueber = $neu(['content' => $inhalt('Alt')]);
    $f = new Fenster($ueber, $anna);
    $f->uebernimm($f->autosave(['content' => $inhalt($neuerText)])['data']);
    T::check(str_contains((string) ($fassung($ueber)['felder']['content'] ?? ''), 'pluginblock'), 'unbekannter Block steht in der Arbeitsfassung');
    $f->druecke('Aktualisieren', ['content' => $inhalt($neuerText)]);
    T::same([$zeile($direkt)['content'], null], [$zeile($ueber)['content'], $fassung($ueber)], 'Kennungen, Zeit, Version und unbekannte Blöcke bleiben');
    T::same($inhalt($neuerText), $zeile($direkt)['content'], 'direkt gespeichert wird der gesendete Text');
    $seite = $site->request('/blog/' . $zeile($ueber)['slug'])['body'];
    T::check(str_contains($seite, '<p>Neu</p>') && preg_match('/<script[^>]*>alert\(|onerror=|pluginblock/', $seite) === 0, 'die Ausgabe ist bereinigt');
});

T::run('Eigene Felder, die eine andere Rolle verwaltet', static function () use ($neu, $anna, $pdo, $zeile, $fassung, $site): void {
    $pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json, settings_json) VALUES (1001, 'Nur Redaktion', 'nur-redaktion', '[\"post\"]', '{\"locations\":{\"categories\":[],\"templates\":[],\"roles\":[\"editor\"]}}')");
    $pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type, options_json) VALUES (1001, 'Geheimwahl', 'geheimwahl', 'select', '{\"rot\":\"Rot\",\"blau\":\"Blau\"}'), (1001, 'Vertraulich', 'vertraulich', 'text', NULL)");
    $felder = static fn (array $werte): string => (string) json_encode(['v' => 1, 'fields' => $werte]);
    $gespeichert = static function (int $id) use ($zeile): array {
        $werte = json_decode((string) $zeile($id)['custom_fields_json'], true)['fields'] ?? [];
        ksort($werte);

        return $werte;
    };
    try {
        $werte = ['geheimwahl' => 'gruen', 'hinweis' => 'alt', 'vertraulich' => 'Streng geheim'];
        $id = $neu(['custom_fields_json' => $felder($werte)]);
        $f = new Fenster($id, $anna);
        T::check(!str_contains($f->html, 'Geheimwahl') && !str_contains($f->html, 'Streng geheim'), 'Ausgangslage: Felder nicht im Editor');
        $auto = $f->autosave(['title' => 'Mit Zwischenstand']);
        $f->uebernimm($auto['data']);
        $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Mit Zwischenstand', 'custom_fields[hinweis]' => 'neu']);
        T::check(($fassung($id)['felder']['custom_fields']['hinweis'] ?? '') === 'neu' && !str_contains($f->html, 'Geheimwahl'), 'ungültiger Wert im verborgenen Feld hält das Speichern nicht auf', mb_substr($f->text(), 0, 400));
        T::check(!str_contains($f->html, 'Streng geheim') && str_contains($f->text(), 'Hinweis: '), 'der Vergleich zeigt nur die eigenen Felder');
        $f->druecke('Änderungen veröffentlichen');
        T::same(['Mit Zwischenstand', ['geheimwahl' => 'gruen', 'hinweis' => 'neu', 'vertraulich' => 'Streng geheim'], null], [$zeile($id)['title'], $gespeichert($id), $fassung($id)], 'veröffentlicht, fremde Werte unverändert');

        // Die andere Rolle hat ihren Wert in der Fassung geändert: genannt wird, dass es so ist, nicht der Wert.
        $id = $neu(['custom_fields_json' => $felder(['hinweis' => 'alt', 'vertraulich' => 'Alter Geheimtext'])]);
        (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Mit Feld']);
        $stand = $fassung($id)['felder'];
        $stand['custom_fields']['vertraulich'] = 'Neuer Geheimtext';
        $pdo->prepare('UPDATE cms_content_drafts SET fields_json = ? WHERE entity_id = ?')->execute([json_encode($stand), $id]);
        $f = new Fenster($id, $anna);
        $api = $site->request('/admin/post-editor-api?action=draft_compare&post_id=' . $id, $anna)['body'];
        T::check(!str_contains($f->html . $api, 'Geheimtext') && str_contains($f->text(), 'Weitere Felder geändert'), 'Änderung am verborgenen Feld ohne den Wert', mb_substr($f->text(), 0, 600));
        $f->druecke('Änderungen veröffentlichen');
        T::same('Neuer Geheimtext', $gespeichert($id)['vertraulich'] ?? null, 'sie wird mit veröffentlicht');
        $version = (int) $pdo->query("SELECT MAX(id) FROM cms_post_revisions WHERE post_id = {$id}")->fetchColumn();
        $vergleich = $site->request("/admin/post-editor-api?action=compare&post_id={$id}&revision_id={$version}", $anna);
        T::check($vergleich['status'] === 200 && !str_contains($vergleich['body'], 'Geheimtext'), 'auch der Versionsvergleich nennt den Wert nicht');
    } finally {
        $pdo->exec('DELETE FROM cms_custom_fields WHERE group_id = 1001');
        $pdo->exec('DELETE FROM cms_custom_field_groups WHERE id = 1001');
    }
});

T::run('Status und Termine: unlesbare Angaben und doppelte Rückfrage', static function () use ($neu, $anna, $bernd, $pdo, $zeile, $fassung, $frei): void {
    foreach (['fehlen' => null, 'sind unlesbar' => '{kaputt', 'sind leer' => '{}'] as $art => $wert) {
        $id = $neu();
        $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Text neu']);
        $pdo->exec("UPDATE cms_posts SET status = 'private' WHERE id = {$id}");
        $f->druecke('Änderungen veröffentlichen', $wert === null ? [] : ['draft_controls' => $wert], ['draft_controls']);
        T::check($zeile($id)['status'] === 'private' && str_contains($f->html, 'data-edit-conflict'), "Angaben {$art}: der private Beitrag wird nicht wieder öffentlich", $zeile($id)['status']);
    }

    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Text neu']);
    $pdo->exec("UPDATE cms_posts SET published_at = '2023-01-02 03:04:00' WHERE id = {$id}");
    $frei();
    new Fenster($id, $bernd);
    $f->druecke('Änderungen veröffentlichen', ['publish_date' => '2022-01-01', 'publish_time' => '10:00']);
    $frage = explode('</section>', explode('data-edit-conflict', $f->html)[1] ?? '')[0];
    T::check(str_contains($frage, 'Bernd bearbeitet diesen Beitrag gerade.') && str_contains($frage, 'Veröffentlichungsdatum') && $zeile($id)['published_at'] === '2023-01-02 03:04:00', 'Sperre und Termin stehen in einer Rückfrage', trim(strip_tags($frage)));
    $f->druecke('Meine Fassung speichern');
    T::same(['Text neu', '2022-01-01 10:00:00'], [$zeile($id)['title'], $zeile($id)['published_at']], 'nach der Antwort gilt die Eingabe');

    // Erst nur die Sperre genannt, danach selbst den Termin geändert, den inzwischen auch jemand anders verschoben hat
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Text neu']);
    $pdo->exec("UPDATE cms_posts SET published_at = '2023-01-02 03:04:00' WHERE id = {$id}");
    $frei();
    new Fenster($id, $bernd);
    $f->druecke('Änderungen veröffentlichen');
    $f->druecke('Übernehmen und meine Fassung speichern', ['publish_date' => '2022-01-01', 'publish_time' => '10:00']);
    T::check($zeile($id)['published_at'] === '2023-01-02 03:04:00' && str_contains($f->html, 'Veröffentlichungsdatum'), 'die Antwort auf die Sperre bestätigt keinen Termin', $zeile($id)['published_at']);

    // Bestätigt ist nur die genannte Angabe, nicht eine zweite, die danach auch noch strittig wird.
    $id = $neu(['planned_at' => '2031-05-06 07:08:00']);
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Text neu']);
    $pdo->exec("UPDATE cms_posts SET published_at = '2023-01-02 03:04:00', planned_at = '2032-01-01 01:00:00' WHERE id = {$id}");
    $f->druecke('Änderungen veröffentlichen', ['publish_date' => '2022-01-01', 'publish_time' => '10:00']);
    $f->druecke('Meine Fassung speichern', ['planned_date' => '2033-01-01', 'planned_time' => '02:00']);
    T::check($zeile($id)['planned_at'] === '2032-01-01 01:00:00' && str_contains(explode('data-edit-conflict', $f->html)[1] ?? '', 'Geplantes Datum'), 'eine weitere strittige Angabe wird neu gefragt', (string) $zeile($id)['planned_at']);

    // Datum geleert, Uhrzeit vergessen: dieselbe Meldung wie beim direkten Speichern
    $id = $neu(['planned_at' => '2031-05-06 07:08:00']);
    $direkt = (new Fenster($id, $anna))->druecke('Aktualisieren', ['planned_date' => '']);
    preg_match('/[^<>]*auch ein Datum[^<>]*/', $direkt->html, $meldung);
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Text neu']);
    $f->druecke('Änderungen veröffentlichen', ['planned_date' => '']);
    T::check($zeile($id)['planned_at'] === '2031-05-06 07:08:00' && ($meldung[0] ?? '') !== '' && str_contains($f->html, trim($meldung[0])), 'geplantes Datum ohne Tag: Meldung statt stillem Leeren', (string) $zeile($id)['planned_at']);
    $f->druecke('Änderungen veröffentlichen', ['planned_date' => '', 'planned_time' => '']);
    T::same(['Text neu', null], [$zeile($id)['title'], $zeile($id)['planned_at']], 'beides geleert: Termin weg');
});

T::run('Kennzeichen „nicht bearbeitet“ passt nicht zum Text', static function () use ($neu, $anna, $json, $fassung): void {
    $id = $neu(['content' => '<p>Alt <b>importiert</b> &amp; gut</p><ul><li>Eins</li></ul><img src="/a.png" alt="Bild">']);
    $f = new Fenster($id, $anna);
    $umgeschrieben = (string) json_encode(['time' => 1, 'blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'Alt <b>importiert</b> &amp; gut']], ['type' => 'list', 'data' => ['style' => 'unordered', 'items' => [['content' => 'Eins', 'items' => []]]]],
        ['type' => 'image', 'data' => ['file' => ['url' => '/a.png'], 'caption' => 'Bild']],
    ], 'version' => '2.31.0']);
    $f->uebernimm($f->autosave(['content' => $umgeschrieben, 'content_untouched' => '1', 'title' => 'Nur Titel'])['data']);
    T::check(str_starts_with($fassung($id)['felder']['content'] ?? '', '<p>Alt'), 'nur umgeschriebener Text bleibt, wie er ist');
    $f->druecke('Als Arbeitsfassung speichern', ['content' => $json('Ganz neuer Text'), 'content_untouched' => '1']);
    T::check(str_contains($fassung($id)['felder']['content'] ?? '', 'Ganz neuer Text'), 'geänderter Text wird trotz Kennzeichen gespeichert');
    $f->druecke('Arbeitsfassung speichern', ['title' => '', 'title_en' => '', 'content' => $json('Noch neuer'), 'content_untouched' => '1']);
    T::check(str_contains($f->wert('content'), 'Noch neuer'), 'und bleibt nach einem Fehler im Editor');
});

T::run('Autosave: verlorene und verspätete Anfragen', static function () use ($neu, $anna, $fassung, $zeile): void {
    $id = $neu();
    $f = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Erster']);
    $f->autosave(['title' => 'Antwort ging verloren']);
    $f->druecke('Ja, verwerfen');
    T::same(null, $fassung($id), 'Verwerfen gelingt, obwohl die Antwort des letzten Autosaves fehlt');

    foreach (['Aktualisieren', 'Als Arbeitsfassung speichern'] as $knopf) {
        $id = $neu();
        $f = new Fenster($id, $anna);
        $verspaetet = clone $f;
        $f->druecke($knopf, ['excerpt' => 'Fertig']);
        $auto = $verspaetet->autosave(['title' => 'Zurückgenommen']);
        T::same([409, false], [$auto['status'], ($fassung($id)['felder']['title'] ?? '') === 'Zurückgenommen'], "verspäteter Autosave nach „{$knopf}“ bringt Zurückgenommenes nicht wieder");
    }
    $auto = $f->autosave(['title' => 'Weiter']);
    T::same([200, 'Weiter'], [$auto['status'], $fassung($id)['felder']['title'] ?? ''], 'das neu geladene Fenster speichert weiter');
    $f->uebernimm($auto['data']);
    $f->druecke('Änderungen veröffentlichen', ['title' => '', 'title_en' => '', 'slug' => '']);
    T::same(200, $f->autosave(['title' => 'Nach dem Fehler'])['status'], 'nach einer Ablehnung ebenso');

    // Autosave, dann ein Veröffentlichen, das erst nach dem Sichern in der Arbeitsfassung scheitert: Danach gilt der neu gezeigte Stand.
    $id = $neu();
    $f = new Fenster($id, $anna);
    $f->uebernimm($f->autosave(['title' => 'Aus dem Autosave'])['data']);
    $f->druecke('Aktualisieren', ['title' => 'Mit Knopf', 'planned_date' => '', 'planned_time' => '07:00']);
    T::check(($fassung($id)['felder']['title'] ?? '') === 'Mit Knopf' && $f->wert('title') === 'Mit Knopf', 'abgelehnt, Eingaben in der Arbeitsfassung', mb_substr($f->text(), 0, 300));
    $f->druecke('Arbeitsfassung speichern', ['title' => 'Noch einmal']);
    T::same(['Noch einmal', false], [$fassung($id)['felder']['title'] ?? '', str_contains($f->html, 'data-draft-question')], 'keine Rückfrage zur eigenen Eingabe');
});

T::run('Version laden: gelesener Stand', static function () use ($neu, $anna, $bernd, $pdo, $zeile, $fassung, $json, $frei): void {
    $id = $neu();
    (new Fenster($id, $anna))->druecke('Aktualisieren', ['title' => 'Zweiter Stand', 'content' => $json('Zweiter Text')]);
    $version = (string) $pdo->query("SELECT MIN(id) FROM cms_post_revisions WHERE post_id = {$id}")->fetchColumn();
    $a = new Fenster($id, $anna);
    $frei();
    (new Fenster($id, $bernd))->druecke('Als Arbeitsfassung speichern', ['title' => 'Bernds Fassung']);
    $frei();
    $gelesen = static fn (Fenster $f): array => ['draft_version' => $f->wert('draft_version'), 'draft_read' => $f->wert('draft_read'), 'edit_session' => $f->wert('edit_session')];
    foreach (['ohne Angabe' => [], 'mit unlesbarer Angabe' => ['draft_version' => 'x', 'draft_read' => 'x'], 'mit überholtem Stand' => $gelesen($a)] as $art => $felder) {
        $antwort = $a->api('restore', ['revision_id' => $version, 'target' => 'draft'] + $felder);
        T::check($antwort['status'] === 409 && ($antwort['data']['code'] ?? '') === 'draft_changed' && str_contains((string) ($antwort['data']['error'] ?? ''), 'Titel') && ($fassung($id)['felder']['title'] ?? '') === 'Bernds Fassung', "{$art}: Bernds Fassung bleibt", json_encode($antwort, JSON_UNESCAPED_UNICODE));
        T::check(!isset($antwort['data']['draft']), "{$art}: Antwort enthält die Fassung nicht");
    }
    $auto = $a->autosave(['excerpt' => 'Annas Auszug']);
    $a->uebernimm($auto['data']);
    T::same(409, $a->api('restore', ['revision_id' => $version, 'target' => 'draft'] + $gelesen($a))['status'], 'ein Autosave dazwischen macht Bernds Titel nicht zum gelesenen');
    $a = new Fenster($id, $anna);
    $a->autosave(['excerpt' => 'Antwort verloren']);
    $antwort = $a->api('restore', ['revision_id' => $version, 'target' => 'draft'] + $gelesen($a));
    T::check($antwort['status'] === 200 && $fassung($id)['felder']['title'] !== 'Bernds Fassung', 'mit dem gezeigten Stand gelingt es', json_encode($antwort['data'], JSON_UNESCAPED_UNICODE));

    // Ohne JavaScript: Rückfrage vor dem Laden, und auch hier zählt der gelesene Stand.
    $a = new Fenster($id, $anna);
    T::check(preg_match('/<noscript><details class="cms-draft-discard">(?:(?!<\/details>).)*Ungespeicherte Änderungen(?:(?!<\/details>).)*value="draft_revision:' . $version . '"/s', $a->html) === 1, 'Rückfrage nennt ungespeicherte Änderungen');
    $frei();
    (new Fenster($id, $bernd))->druecke('Arbeitsfassung speichern', ['title' => 'Bernds D2']);
    $frei();
    $a->druecke('Ja, laden');
    T::check(($fassung($id)['felder']['title'] ?? '') === 'Bernds D2' && str_contains($a->html, 'Lade den Editor neu'), 'überholtes Fenster überschreibt nichts');

    // DE nach EN kopieren ersetzt keine englischen Texte, die das Fenster nicht gezeigt hat.
    $id = $neu();
    $en = (new Fenster($id, $anna, 'en'))->druecke('Als Arbeitsfassung speichern', ['meta_title' => 'Fassung']);
    $frei();
    (new Fenster($id, $bernd, 'en'))->druecke('Arbeitsfassung speichern', ['title_en' => 'Written by Bernd']);
    $frei();
    $kopieren = array_values(array_filter($en->knoepfe, static fn (array $knopf): bool => $knopf['wert'] === 'copy_de_to_en'))[0]['text'] ?? '';
    $en->druecke($kopieren);
    T::same('Written by Bernd', $fassung($id)['felder']['title_en'] ?? '', 'kopieren überschreibt Bernds Englisch nicht');
});
