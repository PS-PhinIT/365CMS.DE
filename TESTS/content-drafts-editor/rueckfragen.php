<?php
/**
 * Teil von content-drafts-editor: Eine Rückfrage bleibt offen, bis sie für die gezeigten Werte beantwortet ist, und eine Ablehnung macht
 * nichts Ungesehenes zu Gesehenem. Dazu Werte, die nur eine andere Rolle sehen darf. Läuft im Rahmen von run.php und nutzt dessen Helfer.
 */

declare(strict_types=1);

$offen = static fn (Fenster $f, string $feld): bool => str_contains($f->html, 'name="' . $feld . '"');

T::run('Ablehnung durch die Bearbeitungssperre zeigt nichts Neues', static function () use ($neu, $anna, $bernd, $zeile, $fassung, $frei): void {
    foreach (['de' => ['title_en' => "BERNDS TITEL"], 'en' => ['title' => 'BERNDS TITEL']] as $sprache => $eingabe) {
        $feld = array_key_first($eingabe);
        foreach (['Ja, verwerfen', 'Änderungen veröffentlichen'] as $knopf) {
            $id = $neu();
            $alt = $zeile($id)[$feld];
            $a = (new Fenster($id, $anna, $sprache))->druecke('Als Arbeitsfassung speichern', ['excerpt' . ($sprache === 'en' ? '_en' : '') => 'Annas Auszug']);
            $frei();
            (new Fenster($id, $bernd, $sprache === 'en' ? 'de' : 'en'))->druecke('Arbeitsfassung speichern', $eingabe);
            $a->druecke('Ja, verwerfen');
            T::check(str_contains($a->html, 'Nicht gespeichert') && $fassung($id) !== null, "{$sprache}: abgelehnt, solange Bernd bearbeitet");
            $frei();
            $a->druecke($knopf);
            T::same(['BERNDS TITEL', $alt], [$fassung($id)['felder'][$feld] ?? null, $zeile($id)[$feld]], "{$sprache}, „{$knopf}“: Bernds Titel weder gelöscht noch veröffentlicht");
            T::check(str_contains($a->html, $knopf === 'Ja, verwerfen' ? 'Nicht verworfen' : 'Noch nicht veröffentlicht') && str_contains($a->text(), 'BERNDS') && preg_match('/<details[^>]* data-draft-compare open/', $a->html) === 1, "{$sprache}, „{$knopf}“: Meldung und Wert stehen da");
            $a->druecke($knopf);
            T::same([null, $knopf === 'Ja, verwerfen' ? $alt : 'BERNDS TITEL'], [$fassung($id), $zeile($id)[$feld]], "{$sprache}, „{$knopf}“: gesehen, dann gilt es");
        }
    }
});

T::run('Die Frage bleibt, wenn der fremde Wert wieder ein anderer ist', static function () use ($neu, $anna, $bernd, $zeile, $fassung, $frei, $offen): void {
    foreach (['Auswahl speichern' => 'mine', 'Aktualisieren' => 'mine', 'Als Arbeitsfassung speichern' => ''] as $knopf => $antwort) {
        $id = $neu();
        $a = new Fenster($id, $anna);
        $a->uebernimm($a->autosave(['title' => 'Annas Titel'])['data']);
        $frei();
        (new Fenster($id, $bernd))->druecke('Ja, verwerfen');
        $frei();
        $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Titel']);
        $frei();
        (new Fenster($id, $bernd))->druecke('Als Arbeitsfassung speichern', ['title' => 'Bernds Titel']);
        $frei();
        $a->druecke($knopf, $antwort !== '' ? ['draft_input_choice[title]' => $antwort] : []);
        T::check($offen($a, 'draft_input_choice[title]') && $a->wert('title') === 'Annas Titel' && str_contains($a->text(), 'Bernds') && ($fassung($id)['felder']['title'] ?? '') === 'Bernds Titel', "„{$knopf}“, Antwort „{$antwort}“: neue Frage, Annas Titel steht noch da", $a->wert('title'));
        $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'mine']);
        T::same('Annas Titel', $fassung($id)['felder']['title'] ?? '', 'die zweite Antwort gilt');
    }

    // Die Auswahl „veröffentlichte Fassung“ galt einem Wert, den es nicht mehr gibt; die Arbeitsfassung geht dann nicht ungefragt hinaus.
    $id = $neu();
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
    $alt = $zeile($id)['title'];
    Fenster::$site->pdo()->exec("UPDATE cms_posts SET title = 'Live' WHERE id = {$id}");
    $a = new Fenster($id, $anna);
    Fenster::$site->pdo()->prepare('UPDATE cms_posts SET title = ? WHERE id = ?')->execute([$alt, $id]);
    $a->druecke('Änderungen veröffentlichen', ['draft_choice[title]' => 'published']);
    T::same([$alt, 'Fassung'], [$zeile($id)['title'], $fassung($id)['felder']['title'] ?? ''], 'überholte Auswahl veröffentlicht die Arbeitsfassung nicht');
    $a->druecke('Änderungen veröffentlichen');
    T::same('Fassung', $zeile($id)['title'], 'danach geht es');
});

T::run('Eine Auswahl verwirft keinen später getippten Text', static function () use ($neu, $anna, $bernd, $pdo, $fassung, $frei, $offen): void {
    $fragen = static function () use ($neu, $anna, $bernd, $frei): array {
        $id = $neu();
        $a = new Fenster($id, $anna);
        $frei();
        (new Fenster($id, $bernd))->druecke('Als Arbeitsfassung speichern', ['title' => 'Bernds Titel', 'excerpt' => 'Bernds Auszug']);
        $frei();

        return [$id, $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug'])];
    };
    foreach (['Auswahl speichern', 'Arbeitsfassung speichern'] as $knopf) {
        [$id, $a] = $fragen();
        $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'theirs']);
        T::check(preg_match('/name="draft_input_choice\[title\]" value="theirs" checked/', $a->html) === 1, 'Ausgangslage: Antwort steht noch da');
        $a->druecke($knopf, ['title' => 'Annas neuer Titel', 'draft_input_choice[excerpt]' => 'mine']);
        T::check($offen($a, 'draft_input_choice[title]') && $a->wert('title') === 'Annas neuer Titel' && !str_contains($a->html, 'value="theirs" checked'), "„{$knopf}“: neuer Text, neue Frage ohne Vorauswahl", $a->wert('title'));
        $a->druecke('Auswahl speichern', ['draft_input_choice[title]' => 'theirs']);
        T::same(['Bernds Titel', 'Annas Auszug'], [$fassung($id)['felder']['title'], $fassung($id)['felder']['excerpt']], 'beide Antworten gelten');
    }
    [$id, $a] = $fragen();
    $a->druecke('Auswahl speichern', ['title' => 'In derselben Runde getippt', 'draft_input_choice[title]' => 'theirs', 'draft_input_choice[excerpt]' => 'theirs']);
    T::same(['In derselben Runde getippt', true], [$a->wert('title'), $offen($a, 'draft_input_choice[title]')], 'auch in der Runde der ersten Antwort');
    T::same('Annas Auszug', $a->wert('excerpt'), 'die andere Eingabe steht bis dahin unverändert da');

    $id = $neu();
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
    $pdo->exec("UPDATE cms_posts SET title = 'Live' WHERE id = {$id}");
    $a = new Fenster($id, $anna);
    $a->druecke('Auswahl speichern', ['title' => 'Dritter Titel', 'draft_choice[title]' => 'published']);
    T::check(($fassung($id)['felder']['title'] ?? '') === 'Dritter Titel' && $offen($a, 'draft_choice[title]'), '„Veröffentlichte Fassung“ verwirft keinen neu getippten Text');
    $a->druecke('Auswahl speichern', ['draft_choice[title]' => 'published']);
    T::same(null, $fassung($id), 'ohne neuen Text gilt die Auswahl');
});

T::run('Terminkonflikt und Feldfrage zugleich', static function () use ($neu, $anna, $bernd, $pdo, $zeile, $fassung, $frei, $offen): void {
    foreach (['ohne Sperre' => false, 'mit Sperre' => true] as $art => $gesperrt) {
        $id = $neu();
        $a = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['excerpt' => 'Annas Auszug']);
        $frei();
        (new Fenster($id, $bernd))->druecke('Arbeitsfassung speichern', ['title' => 'Bernds Titel']);
        if (!$gesperrt) {
            $frei();
        }
        $pdo->exec("UPDATE cms_posts SET published_at = '2023-01-01 10:00:00' WHERE id = {$id}");
        $a->druecke('Änderungen veröffentlichen', ['title' => 'Annas Titel', 'publish_date' => '2022-05-05', 'publish_time' => '10:00']);
        T::check(str_contains($a->html, 'data-edit-conflict'), "{$art}: zuerst der Termin");
        $a->druecke('Meine Fassung speichern');
        T::check($offen($a, 'draft_input_choice[title]') && !str_contains($a->html, 'data-edit-conflict'), "{$art}: dann der Titel");
        $a->druecke('Änderungen veröffentlichen', ['draft_input_choice[title]' => 'mine']);
        T::same(['Annas Titel', '2022-05-05 10:00:00', null], [$zeile($id)['title'], $zeile($id)['published_at'], $fassung($id)], "{$art}: beide Antworten gelten, veröffentlicht");
    }

    // Dieselbe Reihenfolge mit der Frage zur veröffentlichten Fassung
    $id = $neu();
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
    $pdo->exec("UPDATE cms_posts SET title = 'Live' WHERE id = {$id}");
    $a = new Fenster($id, $anna);
    $pdo->exec("UPDATE cms_posts SET published_at = '2023-01-01 10:00:00' WHERE id = {$id}");
    $a->druecke('Änderungen veröffentlichen', ['publish_date' => '2022-05-05', 'publish_time' => '10:00']);
    $a->druecke('Meine Fassung speichern');
    $a->druecke('Änderungen veröffentlichen', ['draft_choice[title]' => 'draft']);
    T::same(['Fassung', '2022-05-05 10:00:00'], [$zeile($id)['title'], $zeile($id)['published_at']], 'Frage zur veröffentlichten Fassung: ebenso');

    // Kommt der Termin erst nach der Antwort dazu, bleibt sie stehen. Eine neue Sperre ist damit nicht bestätigt.
    $id = $neu();
    $a = new Fenster($id, $anna);
    $frei();
    (new Fenster($id, $bernd))->druecke('Als Arbeitsfassung speichern', ['title' => 'Bernds Titel', 'excerpt' => 'Bernds Auszug']);
    $frei();
    $a->druecke('Aktualisieren', ['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug', 'publish_date' => '2022-05-05', 'publish_time' => '10:00']);
    $pdo->exec("UPDATE cms_posts SET published_at = '2023-01-01 10:00:00' WHERE id = {$id}");
    $a->druecke('Änderungen veröffentlichen', ['draft_input_choice[title]' => 'mine']);
    T::check(str_contains($a->html, 'data-edit-conflict') && preg_match('/name="draft_input_choice\[title\]" value="mine" checked/', $a->html) === 1 && $offen($a, 'draft_input_choice[excerpt]'), 'beide Arten Rückfrage zusammen, die Antwort steht noch da');
    $a->druecke('Meine Fassung speichern');
    T::check($offen($a, 'draft_input_choice[excerpt]') && !str_contains($a->html, 'data-edit-conflict'), 'es fehlt noch der Auszug');
    new Fenster($id, $bernd);
    $frei();
    new Fenster($id, $bernd);
    $a->druecke('Änderungen veröffentlichen', ['draft_input_choice[excerpt]' => 'theirs']);
    T::check(str_contains($a->html, 'data-edit-conflict') && $zeile($id)['published_at'] === '2023-01-01 10:00:00', 'Bernd bearbeitet inzwischen: wieder eine Rückfrage');
    $a->druecke('Meine Fassung speichern');
    T::same(['Annas Titel', 'Bernds Auszug', '2022-05-05 10:00:00'], [$zeile($id)['title'], $zeile($id)['excerpt'], $zeile($id)['published_at']], 'danach gilt alles Beantwortete');
});

T::run('Bestätigte Sperre bestätigt keine Änderung am Beitrag', static function () use ($neu, $anna, $bernd, $pdo, $zeile, $frei): void {
    $id = $neu();
    $a = (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['excerpt' => 'Annas Auszug']);
    $pdo->exec("UPDATE cms_posts SET title = 'Fremder Titel' WHERE id = {$id}");
    $frei();
    new Fenster($id, $bernd);
    $a->druecke('Änderungen veröffentlichen', ['excerpt' => 'Annas Auszug']);
    T::check(str_contains($a->html, 'data-edit-conflict') && !str_contains($a->text(), 'Fremder'), 'Ausgangslage: genannt ist nur, dass Bernd den Beitrag bearbeitet');
    (new Fenster($id, $bernd))->druecke('Ja, verwerfen');
    $a->druecke('Übernehmen und meine Fassung speichern');
    T::check($zeile($id)['title'] === 'Fremder Titel' && str_contains($a->html, 'data-edit-conflict') && str_contains($a->text(), 'Fremder'), 'ohne Fassung steht jetzt der geänderte Titel zur Frage', $zeile($id)['title']);
});

T::run('Direktes Speichern ohne Arbeitsfassung', static function () use ($site, $neu): void {
    // Gezählt werden die Abfragen derselben Sitzung, mit und ohne die Angaben zur Arbeitsfassung. Es zählt der kleinste Wert: Leere
    // Zwischenspeicher und ein Sekundenwechsel kosten einzelne Läufe mehr.
    $zahlen = json_decode($site->runPhp('require ' . var_export(dirname(__DIR__) . '/content-drafts/helfer.php', true) . ';
        $_SERVER["REQUEST_METHOD"] = "POST";
        $nutzer = Fassung::als("admin");
        $modul = new PostsModule();
        $editor = new \CMS\Services\Content\Drafts\DraftEditor();
        $key = new \CMS\Services\Content\Drafts\DraftKey("post", ' . $neu() . ');
        $sperre = \CMS\Services\Content\EditLockService::getInstance();
        $fragen = static fn (): int => (int) \CMS\Database::instance()->getPdo()->query("SHOW SESSION STATUS LIKE \'Questions\'")->fetchColumn(1);
        $zahlen = [];
        foreach (array_merge(...array_fill(0, 6, [0, 1])) as $nummer => $mit) {
            $stand = $editor->state($key, $nutzer);
            $post = ["id" => (string) $key->id, "editor_locale" => "de", "edit_session" => bin2hex(random_bytes(16)), "edit_base_version" => $sperre->version("post", $key->id), "title" => "Titel " . $nummer]
                + \CMS\Services\Content\Drafts\ContentDraftService::getInstance()->provider("post")->currentFields($key) + (array) json_decode($stand["controls"], true);
            $post = array_diff_key($post, array_flip(PostsModule::FIELDS["en"]));
            $post += $mit ? ["save_target" => "publish", "draft_version" => $stand["version"], "draft_read" => $stand["read"], "draft_controls" => $stand["controls"]] : [];
            $vorher = $fragen();
            $antwort = $modul->saveFromEditor($post, $nutzer);
            $zahlen[$mit][] = $antwort["success"] ? $fragen() - $vorher : json_encode($antwort);
        }
        echo json_encode($zahlen);'), true);
    T::check(is_array($zahlen) && array_filter(array_merge(...$zahlen), is_string(...)) === [] && min($zahlen[1]) - min($zahlen[0]) <= 7, 'die Prüfung auf eine Arbeitsfassung kostet höchstens sieben Abfragen', json_encode($zahlen, JSON_UNESCAPED_UNICODE));
});

T::run('Zurück auf den alten Wert, während der veröffentlichte ein anderer ist', static function () use ($neu, $anna, $pdo, $zeile, $fassung, $offen): void {
    $felder = static fn (array $werte): string => (string) json_encode(['v' => 1, 'fields' => $werte]);
    foreach (['Änderungen veröffentlichen', 'Arbeitsfassung speichern'] as $knopf) {
        $id = $neu();
        (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['excerpt' => 'Fassung']);
        $pdo->exec("UPDATE cms_posts SET excerpt = 'LIVE NEU' WHERE id = {$id}");
        $a = (new Fenster($id, $anna))->druecke($knopf, ['excerpt' => 'Alter Auszug']);
        T::check($offen($a, 'draft_choice[excerpt]') && $a->wert('excerpt') === 'Alter Auszug' && $zeile($id)['excerpt'] === 'LIVE NEU', "„{$knopf}“: die Eingabe bleibt, die Frage auch", $a->wert('excerpt'));
        $a->druecke('Änderungen veröffentlichen', ['draft_choice[excerpt]' => 'draft']);
        T::same(['Alter Auszug', null], [$zeile($id)['excerpt'], $fassung($id)], 'mit der Antwort gilt sie');
    }

    // Eigene Felder: ein Feld zurückgesetzt, ein anderes bleibt geändert.
    $id = $neu(['custom_fields_json' => $felder(['hinweis' => 'Alt', 'zahl' => 1])]);
    (new Fenster($id, $anna))->druecke('Als Arbeitsfassung speichern', ['custom_fields[hinweis]' => 'Fassung', 'custom_fields[zahl]' => '5']);
    $pdo->prepare('UPDATE cms_posts SET custom_fields_json = ? WHERE id = ?')->execute([$felder(['hinweis' => 'LIVE NEU', 'zahl' => 1]), $id]);
    $a = (new Fenster($id, $anna))->druecke('Änderungen veröffentlichen', ['custom_fields[hinweis]' => 'Alt']);
    T::check($offen($a, 'draft_choice[custom_fields]') && $a->wert('custom_fields[hinweis]') === 'Alt' && $a->wert('custom_fields[zahl]') === '5', 'eigenes Feld: ebenso', $a->wert('custom_fields[hinweis]'));
    $a->druecke('Änderungen veröffentlichen', ['draft_choice[custom_fields]' => 'draft']);
    $werte = json_decode((string) $zeile($id)['custom_fields_json'], true)['fields'];
    T::same(['Alt', '5'], [$werte['hinweis'], (string) $werte['zahl']], 'eigene Felder: mit der Antwort gelten beide');
});

T::run('Zurückgenommenes eigenes Feld neben einem fremd geänderten', static function () use ($neu, $anna, $bernd, $fassung, $frei, $offen): void {
    $id = $neu(['custom_fields_json' => '{"v":1,"fields":{"hinweis":"Alt","zahl":1}}']);
    $a = new Fenster($id, $anna);
    $a->uebernimm($a->autosave(['custom_fields[hinweis]' => 'Annas Hinweis'])['data']);
    $frei();
    (new Fenster($id, $bernd))->druecke('Ja, verwerfen');
    $frei();
    (new Fenster($id, $bernd))->druecke('Als Arbeitsfassung speichern', ['custom_fields[zahl]' => '7']);
    $frei();
    $auto = $a->autosave(['custom_fields[hinweis]' => 'Annas Hinweis', 'excerpt' => 'Annas Auszug']);
    T::same([409, 'draft_conflict'], [$auto['status'], $auto['data']['code'] ?? ''], 'Autosave meldet nicht „gespeichert“');
    $a->druecke('Als Arbeitsfassung speichern', ['custom_fields[hinweis]' => 'Annas Hinweis']);
    T::check($offen($a, 'draft_input_choice[custom_fields]') && $a->wert('custom_fields[hinweis]') === 'Annas Hinweis', 'die Schaltfläche fragt');
    $a->druecke('Auswahl speichern', ['draft_input_choice[custom_fields]' => 'mine']);
    T::same('Annas Hinweis', $fassung($id)['felder']['custom_fields']['hinweis'] ?? '', 'die Antwort gilt');
});

T::run('Werte einer anderen Rolle lassen sich nicht erschließen', static function () use ($neu, $anna, $pdo, $site, $zeile): void {
    $pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json, settings_json) VALUES (1002, 'Nur Redaktion', 'nur-redaktion', '[\"post\"]', '{\"locations\":{\"categories\":[],\"templates\":[],\"roles\":[\"editor\"]}}')");
    $pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1002, 'Gehalt', 'gehalt', 'text')");
    $felder = static fn (string $gehalt, string $hinweis = 'offen'): string => (string) json_encode(['v' => 1, 'fields' => ['gehalt' => $gehalt, 'hinweis' => $hinweis]]);
    $forget = 'require ' . var_export(dirname(__DIR__) . '/content-drafts/helfer.php', true) . ';';
    try {
        // Prüfsummen: Zwei Beiträge mit demselben Wert unterscheiden sich, und ohne den Schlüssel lässt sich keine nachrechnen.
        $gelesen = static function (Fenster $f): string {
            preg_match('/custom_fields:([0-9a-f]{12})/', $f->wert('draft_read'), $treffer);

            return $treffer[1] ?? '';
        };
        $id = $neu(['custom_fields_json' => $felder('4711')]);
        $f = new Fenster($id, $anna);
        $raten = [];
        foreach (range(4000, 5000) as $wert) {
            $werte = ['custom_fields_present' => '', 'custom_fields' => ['gehalt' => (string) $wert, 'hinweis' => 'offen']];
            $raten[] = substr(hash('sha256', (string) json_encode($werte, JSON_UNESCAPED_UNICODE)), 0, 12);
        }
        T::check($gelesen($f) !== '' && !in_array($gelesen($f), $raten, true), 'Prüfsumme je Feld verrät den Wert nicht');
        T::check($gelesen($f) !== $gelesen(new Fenster($neu(['custom_fields_json' => $felder('4711')]), $anna)), 'gleicher Wert an einem anderen Beitrag: andere Prüfsumme');
        $berechnet = json_decode($site->runPhp($forget . '$key = new \CMS\Services\Content\Drafts\DraftKey("post", ' . $id . ');
            $felder = \CMS\Services\Content\Drafts\ContentDraftService::getInstance()->provider("post")->currentFields($key);
            $provider = \CMS\Services\Content\Drafts\ContentDraftService::getInstance()->provider("post");
            echo json_encode(array_map(static function (array $namen) use ($provider, $felder): string {
                $werte = [];
                foreach ($namen as $name) { $werte[$name] = $provider->comparable($name, $felder[$name] ?? null); }
                return \CMS\Services\Content\EditVersionGuard::fingerprint($werte);
            }, array_values($provider->fields())));'), true);
        T::same([], array_values(array_intersect((array) $berechnet, explode('.', $f->wert('draft_version')))), 'auch die Version der Fassung nicht');

        // Schon vor dem Update geöffnet: Formular mit dem alten Fingerabdruck der Zeile
        $alt = static function (int $id) use ($site): string {
            return $site->runPhp('$dienst = \CMS\Services\Content\EditLockService::getInstance();
                $zeile = (new ReflectionMethod($dienst, "storedRow"))->invoke($dienst, "post", ' . $id . ');
                echo implode(".", array_map(static fn (array $werte): string => substr(hash("sha256", (string) json_encode($werte, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16), (new ReflectionMethod($dienst, "versionParts"))->invoke($dienst, "post", $zeile)));');
        };
        $ohne = ['draft_version', 'draft_read', 'draft_controls', 'save_target'];
        $offenerBeitrag = $neu(['custom_fields_json' => '{"v":1,"fields":{"hinweis":"offen"}}']);
        $g = new Fenster($offenerBeitrag, $anna);
        $stand = $alt($offenerBeitrag);
        T::check($stand !== $g->wert('edit_base_version') && $g->api('lock_ping', ['content_type' => 'post', 'content_id' => (string) $offenerBeitrag, 'edit_base_version' => $stand, 'edit_session' => $g->wert('edit_session'), 'editor_locale' => 'de'])['data']['changed'] === false, 'altes Fenster: keine Meldung über eine Änderung');
        $g->druecke('Aktualisieren', ['title' => 'Aus altem Fenster', 'edit_base_version' => $stand], $ohne);
        T::same('Aus altem Fenster', $zeile($offenerBeitrag)['title'], 'und es speichert');
        $g = new Fenster($offenerBeitrag, $anna);
        $stand = $alt($offenerBeitrag);
        $pdo->exec("UPDATE cms_posts SET title = 'Inzwischen geändert' WHERE id = {$offenerBeitrag}");
        $g->druecke('Aktualisieren', ['title' => 'Überholt', 'edit_base_version' => $stand], $ohne);
        T::check($zeile($offenerBeitrag)['title'] === 'Inzwischen geändert' && str_contains($g->html, 'data-edit-conflict'), 'eine fremde Änderung fällt ihm trotzdem auf');
        $g = new Fenster($id, $anna);
        $g->druecke('Aktualisieren', ['title' => 'Geraten', 'edit_base_version' => $alt($id)], $ohne);
        T::check($zeile($id)['title'] !== 'Geraten' && str_contains($g->html, 'data-edit-conflict') && $g->wert('title') === 'Geraten', 'mit verborgenen Werten fragt es nach, statt sie zu bestätigen');

        // Versionsvergleich: Das Feld ist da, abgeschaltet, seine Gruppe ist abgeschaltet, es ist gelöscht.
        $id = $neu(['custom_fields_json' => $felder('4711', 'Hinweis eins')]);
        (new Fenster($id, $anna))->druecke('Aktualisieren', ['title' => 'Zweiter Stand']);
        $pdo->prepare('UPDATE cms_posts SET custom_fields_json = ? WHERE id = ?')->execute([$felder('8822', 'Hinweis zwei'), $id]);
        (new Fenster($id, $anna))->druecke('Aktualisieren', ['title' => 'Dritter Stand']);
        $version = (int) $pdo->query("SELECT MIN(id) FROM cms_post_revisions WHERE post_id = {$id}")->fetchColumn();
        foreach ([
            'aktiv' => '', 'Feld abgeschaltet' => "UPDATE cms_custom_fields SET is_active = 0 WHERE field_key = 'gehalt'",
            'Gruppe abgeschaltet' => 'UPDATE cms_custom_field_groups SET is_active = 0 WHERE id = 1002', 'Feld gelöscht' => "DELETE FROM cms_custom_fields WHERE field_key = 'gehalt'",
        ] as $art => $sql) {
            if ($sql !== '') {
                $pdo->exec($sql);
            }
            $antwort = $site->request("/admin/post-editor-api?action=compare&post_id={$id}&revision_id={$version}", $anna);
            T::check($antwort['status'] === 200 && preg_match('/4711|8822/', $antwort['body']) === 0 && str_contains((string) json_encode(json_decode($antwort['body'], true), JSON_UNESCAPED_UNICODE), 'Weitere Felder geändert'), "Versionsvergleich, {$art}: genannt wird nur, dass sich etwas geändert hat", mb_substr($antwort['body'], 0, 600));
        }
        $pdo->exec("UPDATE cms_custom_fields SET is_active = 0 WHERE field_key = 'hinweis'");
        T::check(str_contains($site->request("/admin/post-editor-api?action=compare&post_id={$id}&revision_id={$version}", $anna)['body'], 'Feld: Hinweis'), 'ein abgeschaltetes Feld der eigenen Rolle zeigt seinen Wert');
    } finally {
        $pdo->exec("UPDATE cms_custom_fields SET is_active = 1 WHERE field_key = 'hinweis'");
        $pdo->exec('DELETE FROM cms_custom_fields WHERE group_id = 1002');
        $pdo->exec('DELETE FROM cms_custom_field_groups WHERE id = 1002');
    }
});

T::run('Temporäre Datei eines anderen Bereichs in jeder Schreibweise', static function () use ($neu, $anna, $fassung): void {
    $block = static fn (string $adresse): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'bild000001', 'type' => 'image', 'data' => ['file' => ['url' => $adresse], 'caption' => '']]], 'version' => '2.31.0'], JSON_UNESCAPED_SLASHES);
    $id = $neu();
    $f = new Fenster($id, $anna);
    foreach (['/uploads/pages/temp/k/x.png', '/uploads/pages/temp/k/x.png?v=1', '/uploads/pages/temp/k/x.png#a', '/uploads/articles/../pages/temp/k/x.png', '/uploads/./pages//temp/k/x.png?v=1', '/uploads/pages/%74emp/k/x.png',
        '/uploads/pages%2Ftemp/k/x.png', '/uploads/articles/%2e%2e/pages/temp/k/mit%20Leerzeichen.png', '/%75ploads/pages/temp/k/x.png', '\\uploads\\pages\\temp\\k\\x.png', '/media-file?path=pages%2Ftemp%2Fk%2Fx.png&v=1', Fenster::$site->base . '/uploads/pages/temp/k/x.png?v=1'] as $adresse) {
        $antwort = $f->autosave(['content' => $block($adresse)]);
        T::check($antwort['data']['success'] === false && str_contains((string) ($antwort['data']['error'] ?? ''), 'temporäre Datei') && $fassung($id) === null, "abgelehnt: {$adresse}", json_encode($antwort['data'], JSON_UNESCAPED_UNICODE));
    }
    foreach (['/uploads/articles/temp/k/x.png?v=1', '/uploads/2024/temp/x.png?v=1', '/uploads/pages/temp/../bild.png', 'https://beispiel.example/uploads/pages/temp/k/x.png?v=1', '/seite?bild=/uploads'] as $adresse) {
        $antwort = $f->autosave(['content' => $block($adresse)]);
        T::check($antwort['data']['success'] === true, "erlaubt: {$adresse}", json_encode($antwort['data'], JSON_UNESCAPED_UNICODE));
        $f->uebernimm($antwort['data']);
    }
});

T::run('Altes Entwurfsfenster, Beitrag inzwischen öffentlich', static function () use ($neu, $anna, $zeile, $pdo): void {
    $oeffentlich = static fn (int $id) => $pdo->exec("UPDATE cms_posts SET status = 'published', published_at = '2024-02-03 04:05:06', title = 'Fremder Titel' WHERE id = {$id}");
    // „Veröffentlichen“ bleibt „Veröffentlichen“, auch wenn die Antwort auf die Rückfrage es nicht wiederholt.
    $id = $neu(['status' => 'draft', 'published_at' => null]);
    $a = new Fenster($id, $anna);
    $oeffentlich($id);
    $a->druecke('Veröffentlichen', ['title' => 'Annas Titel']);
    T::same(['published', 'Fremder Titel', 'publish'], [$zeile($id)['status'], $zeile($id)['title'], $a->wert('publish_intent_pending')], 'Rückfrage, die Absicht steht im Formular');
    T::check(!str_contains($a->text(), 'Der Inhalt ist gerade öffentlich.'), 'keine Warnung, denn es bleibt online');
    $a->druecke('Meine Fassung speichern');
    T::same(['published', 'Annas Titel'], [$zeile($id)['status'], $zeile($id)['title']], 'bestätigt: weiter öffentlich');
    // „Speichern“ mit Status „Entwurf“ nimmt den Beitrag offline; die Rückfrage sagt es.
    $id = $neu(['status' => 'draft', 'published_at' => null]);
    $a = new Fenster($id, $anna);
    $oeffentlich($id);
    $a->druecke('Speichern', ['title' => 'Annas Titel']);
    T::check($zeile($id)['status'] === 'published' && str_contains($a->text(), 'Der Inhalt ist gerade öffentlich. Speicherst du deine Fassung, bekommt er den Status „Entwurf“ und Besucher sehen ihn nicht mehr.'), 'Rückfrage sagt, dass der Beitrag offline geht');
    T::same('', $a->wert('publish_intent_pending'), 'keine Absicht erfunden');
    $a->druecke('Meine Fassung speichern');
    T::same(['draft', 'Annas Titel'], [$zeile($id)['status'], $zeile($id)['title']], 'wer das liest und bestätigt, bekommt es');
});
