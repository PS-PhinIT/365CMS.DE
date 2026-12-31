<?php
/** Teil von content-drafts-review: Was Prüfende sehen, wer als beteiligt gilt und was ein eingereichter Inhalt mitbringt (4.5.0). Nutzt die Helfer aus `editor.php` und `pruefung.php`. */

declare(strict_types=1);

$grund = ['post' => ['featured_image' => '/uploads/bild.jpg', 'meta_description' => str_repeat('Eine gute Beschreibung ', 6), 'category_id' => (int) $pdo->query('SELECT id FROM cms_post_categories LIMIT 1')->fetchColumn()]];
$offen = static fn (string $art, int $id): string => (string) $pdo->query("SELECT status FROM cms_{$tabelle($art)} WHERE id = {$id}")->fetchColumn();
$aendern = static fn (int $id, string $text) => $pdo->prepare('UPDATE cms_reusable_blocks SET content = ?, updated_at = NOW() WHERE id = ?')->execute([$dokument(['paragraph', ['text' => $text]]), $id]);
$listen = ['post' => '/admin/posts', 'page' => '/admin/pages', 'content_entry' => '/admin/content-entries?type=notiz'];
$einbinden = static fn (string $art, int $id): string => $site->runPhp('\CMS\Bootstrap::instance(); \CMS\Services\ReusableBlocks\ReusableBlockService::getInstance()->syncUsage("' . $art . '", ' . $id . ', [\CMS\Database::instance()->get_var("SELECT content FROM cms_' . $tabelle($art) . ' WHERE id = ' . $id . '")]);');

T::run('Vergleich eigener Felder mit Formatierung', static function () use ($neu, $oeffne, $pdo, $tabelle, $fassung, $clara, $bernd, $frei): void {
    $pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json) VALUES (1002, 'Fließtext', 'fliesstext', '[\"post\",\"page\",\"notiz\"]')");
    $pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1002, 'Fließtext', 'fliess', 'richtext')");
    $wert = static fn (string $ziel, string $bild, string $wort): string => '<p>Zur <a href="https://' . $ziel . '.example/">Kasse</a> <img src="/uploads/' . $bild . '.jpg" alt="x"> ' . $wort . '</p>';
    foreach (['post', 'page', 'content_entry'] as $art) {
        foreach (['Linkziel' => [$wert('falsch', 'a', 'jetzt'), ['https://falsch.example/', 'https://richtig.example/']], 'Bild' => [$wert('richtig', 'b', 'jetzt'), ['/uploads/a.jpg', '/uploads/b.jpg']],
            'nur fett' => [$wert('richtig', 'a', '<strong>jetzt</strong>'), ['Fließtext: ']]] as $fall => [$danach, $erwartet]) {
            $id = $neu($art);
            $pdo->prepare("UPDATE cms_{$tabelle($art)} SET custom_fields_json = ? WHERE id = ?")->execute([json_encode(['v' => 1, 'fields' => ['fliess' => $wert('richtig', 'a', 'jetzt')]]), $id]);
            $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen', ['custom_fields[fliess]' => $danach]);
            $frei();
            $text = (string) \Dom\HTMLDocument::createFromString($oeffne($art, $id, $bernd)->html, LIBXML_NOERROR)->querySelector('[data-draft-compare-body]')?->textContent;
            foreach ($erwartet as $stelle) {
                T::check(str_contains($text, $stelle), "{$art}, {$fall}: {$stelle}", (string) preg_replace('/\s+/', ' ', $text));
            }
        }
    }
    $pdo->exec('DELETE FROM cms_custom_fields WHERE group_id = 1002');
    $pdo->exec('DELETE FROM cms_custom_field_groups WHERE id = 1002');
});

T::run('Prüfen macht nicht zur beteiligten Person', static function () use ($arten, $grund, $neu, $oeffne, $pdo, $tabelle, $fassung, $titel, $zweites, $nutzer, $anna, $clara, $bernd, $frei, $knoepfe): void {
    foreach ($arten as $art) {
        [$typ, $sprache] = explode('/', $art . '/');
        $id = $neu($art, $grund[$art] ?? []);
        $oeffne($art, $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Vorschlag'])->druecke('Zur Prüfung einreichen');
        $frei();
        $spalte = $art === 'page' ? 'title_en' : 'excerpt';
        $pdo->exec($sprache !== '' ? "UPDATE cms_content_translations SET excerpt = 'Öffentlich neu', updated_at = NOW() WHERE entity_type = '{$typ}' AND entity_id = {$id}" : "UPDATE cms_{$tabelle($art)} SET {$spalte} = 'Öffentlich neu', updated_at = NOW() WHERE id = {$id}");
        $b = $oeffne($art, $id, $bernd)->druecke('Arbeitsfassung speichern');
        $beteiligt = json_decode((string) ($fassung($art, $id)['editors_json'] ?? '[]'), true);
        T::check(!in_array($nutzer('bernd'), $beteiligt, true) && in_array($nutzer('clara'), $beteiligt, true), "{$art}: Speichern ohne eigene Eingabe zählt nicht, auch wenn die veröffentlichte Fassung sich geändert hat", json_encode($beteiligt));
        T::check(in_array('Freigeben und veröffentlichen', $knoepfe($b), true), "{$art}: Freigeben bleibt möglich", implode(' | ', $knoepfe($b)));
        $b->druecke('Freigeben und veröffentlichen');
        T::same([true, 'Vorschlag'], [$b->erledigt, $titel($art, $id)], "{$art}: freigegeben");
        // Wer etwas ändert, ist weiter beteiligt.
        $id = $neu($art);
        $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen', ['title' => 'Vorschlag']);
        $frei();
        $oeffne($art, $id, $bernd)->druecke('Arbeitsfassung speichern', ['title' => 'Von mir']);
        $frei();
        T::check(in_array($nutzer('bernd'), json_decode((string) ($fassung($art, $id)['editors_json'] ?? '[]'), true), true), "{$art}: eigene Eingabe zählt");
    }
});

T::run('Ohne JavaScript kein erfundener Unterschied im Inhalt', static function () use ($arten, $neu, $oeffne, $json, $fassung, $clara, $bernd, $frei): void {
    foreach ($arten as $art) {
        // Bestand ohne die Vorgaben, die der Editor heute ergänzt.
        $id = $neu($art);
        $c = $oeffne($art, $id, $clara);
        $frei();
        $oeffne($art, $id, $bernd)->druecke('Als Arbeitsfassung speichern', ['title' => 'Nur der Titel', 'content' => $json('Von Bernd')]);
        $frei();
        $c->druecke('Als Arbeitsfassung speichern', [$art === 'page' ? 'meta_title' : 'excerpt' => 'Nur mein Feld']);
        T::check($c->erledigt, "{$art}: keine Frage zum unberührten Inhalt", mb_substr($c->text(), 0, 400));
        $stand = $fassung($art, $id);
T::check(str_contains((string) ($stand['felder']['content'] ?? ''), 'Von Bernd'), "{$art}: der Inhalt der anderen Person bleibt", (string) ($stand['felder']['content'] ?? ''));
        T::same('Nur der Titel', $stand['felder']['title'], "{$art}: beide Eingaben gelten");
    }
});

T::run('Kopfleiste und Sammelaktion bei geänderter Vorlage', static function () use ($grund, $neu, $oeffne, $offen, $einbinden, $listen, $vorlagen, $aendern, $dokument, $nutzer, $pdo, $site, $pflicht, $clara, $bernd, $anna, $frei): void {
    $pflicht(true);
    $einreichen = static function (string $art) use ($grund, $neu, $einbinden, $vorlagen, $dokument, $nutzer, $pdo): array {
        $vorlage = (int) ($vorlagen('$s->save(0, "Kopf", $text("Harmlos"), null, 1)')['id'] ?? 0);
        $pdo->exec("UPDATE cms_reusable_blocks SET updated_at = '2024-01-02 03:04:05' WHERE id = {$vorlage}");
        $id = $neu($art, ['status' => 'pending', 'author_id' => $nutzer('clara'), 'content' => $dokument(['reusableBlock', ['id' => $vorlage]])] + ($grund[$art] ?? []));
        $einbinden($art, $id);
        $pdo->exec("INSERT INTO cms_content_workflow_events (content_type, content_id, action, from_status, to_status, user_id, created_at) VALUES ('" . ($art === 'content_entry' ? 'notiz' : $art) . "', {$id}, 'submitted', 'draft', 'pending', {$nutzer('clara')}, NOW() - INTERVAL 1 HOUR)");

        return [$id, $vorlage];
    };
    foreach (['post' => ['publish_intent' => 'publish'], 'page' => ['status' => 'published'], 'content_entry' => ['status' => 'published']] as $art => $ziel) {
        [$id, $vorlage] = $einreichen($art);
        $b = $oeffne($art, $id, $bernd);
        T::check($b->wert('reviewed_templates') !== '', "{$art}: das Formular merkt sich den Stand der Vorlagen");
        $aendern($vorlage, 'Untergeschoben');
        $b->eingabetaste($ziel);
        T::check(!$b->erledigt && $offen($art, $id) === 'pending' && str_contains($b->html, 'Noch nicht veröffentlicht. Eine Vorlage in diesem Inhalt wurde inzwischen geändert.'), "{$art}: Veröffentlichen wartet auf einen Blick", mb_substr($b->text(), 0, 400));
        $b->eingabetaste($ziel);
        T::same('published', $offen($art, $id), "{$art}: beim zweiten Mal geht es, keine Sackgasse");
        [$id, $vorlage] = $einreichen($art);
        $oeffne($art, $id, $bernd)->eingabetaste($ziel);
        T::same('published', $offen($art, $id), "{$art}: ohne Änderung der Vorlage sofort");
        $frei();
        // Ein Hinweis nach dem anderen: Auch nach einem abgelehnten Speichern steht der gezeigte Stand im Formular.
        $ziel = ['status' => 'published'];
        [$id, $vorlage] = $einreichen($art);
        $b = $oeffne($art, $id, $bernd);
        $aendern($vorlage, 'Erste Änderung');
        $b->eingabetaste($ziel);
        T::check(!$b->erledigt && $b->wert('reviewed_templates') !== '', "{$art}: nach dem Hinweis merkt sich das Formular den neuen Stand");
        $aendern($vorlage, 'Zweite Änderung');
        $b->eingabetaste($ziel);
        T::check(!$b->erledigt && $offen($art, $id) === 'pending', "{$art}: die zweite Änderung braucht wieder einen Blick", $offen($art, $id));
        $b->eingabetaste($ziel);
        T::same('published', $offen($art, $id), "{$art}: danach geht es");
        $frei();
        [$id] = $einreichen($art);
        $b = $oeffne($art, $id, $bernd);
        $b->eingabetaste($ziel, ['reviewed_templates']);
        T::check(!$b->erledigt && $offen($art, $id) === 'pending', "{$art}: ohne Angabe zum Stand gilt die Vorlage als nicht gelesen", $offen($art, $id));
        $b->eingabetaste($ziel);
        T::same('published', $offen($art, $id), "{$art}: der zweite Versuch geht");
        $frei();
        [$id, $vorlage] = $einreichen($art);
        $b = $oeffne($art, $id, $bernd);
        $aendern($vorlage, 'Untergeschoben');
        $b->eingabetaste(['status' => 'private']);
        T::check(!$b->erledigt && $offen($art, $id) === 'pending', "{$art}: „Privat“ wartet ebenso auf einen Blick", $offen($art, $id));
        $b->eingabetaste(['status' => 'private']);
        T::same('private', $offen($art, $id), "{$art}: „Privat“ geht beim zweiten Mal");
        $frei();
    }
    // Auch wer einen Entwurf selbst veröffentlicht, gibt den Text der Vorlagen frei; ebenso, wenn der Inhalt inzwischen zurückgezogen wurde.
    foreach (['post' => 'cms_posts', 'page' => 'cms_pages', 'content_entry' => 'cms_content_entries'] as $art => $tabelleArt) {
        foreach (['Entwurf' => ['draft', 'draft'], 'inzwischen zurückgezogen' => ['pending', 'draft'], 'inzwischen eingereicht' => ['draft', 'pending']] as $fall => [$beimOeffnen, $danach]) {
            foreach (['published', 'private'] as $status) {
                [$id, $vorlage] = $einreichen($art);
                $pdo->exec("UPDATE {$tabelleArt} SET status = '{$beimOeffnen}' WHERE id = {$id}");
                $b = $oeffne($art, $id, $bernd);
                $pdo->exec("UPDATE {$tabelleArt} SET status = '{$danach}' WHERE id = {$id}");
                $aendern($vorlage, 'Untergeschoben');
                $b->eingabetaste(['status' => $status]);
                T::check(!$b->erledigt && $offen($art, $id) === $danach, "{$art}, {$fall}, {$status}: wartet auf einen Blick", $offen($art, $id) . ' ' . mb_substr($b->text(), 0, 300));
                $b->eingabetaste(['status' => $status]);
                if ($beimOeffnen !== $danach) {
                    // Der andere Status ist eine eigene Frage; auch ihre Antwort veröffentlicht keine ungelesene Vorlage.
                    $aendern($vorlage, 'Noch einmal');
                    $antwort = $art === 'content_entry' ? 'Trotzdem speichern' : 'Meine Fassung speichern';
                    $b->druecke($antwort, ['status' => $status]);
                    T::check(!$b->erledigt && $offen($art, $id) === $danach, "{$art}, {$fall}, {$status}: die Antwort auf die andere Frage genügt nicht", $offen($art, $id));
                    $b->eingabetaste(['status' => $status])->druecke($antwort, ['status' => $status]);
                }
                T::same($status, $offen($art, $id), "{$art}, {$fall}, {$status}: danach geht es", mb_substr($b->text(), 0, 1500));
                $frei();
            }
        }
        // Eine Vorlage, die erst im Fenster dazukam, und eine eigene Änderung führen zu keiner Frage; eine fremde danach schon.
        $einfuegen = static fn (int $nummer): array => ['status' => 'published', 'content' => $dokument(['reusableBlock', ['id' => $nummer]])];
        foreach (['unverändert' => null, 'selbst geändert' => 'bernd', 'von anderen geändert' => 'clara'] as $fall => $konto) {
            [, $vorlage] = $einreichen($art);
            $id = $neu($art, ['status' => 'draft', 'author_id' => $nutzer('clara'), 'content' => $dokument(['paragraph', ['text' => 'Ohne Vorlage']])] + ($grund[$art] ?? []));
            $b = $oeffne($art, $id, $bernd);
            if ($konto !== null) {
                $pdo->exec("UPDATE cms_reusable_blocks SET content = REPLACE(content, 'Harmlos', 'Neu'), updated_by = {$nutzer($konto)}, updated_at = '2036-01-01 00:00:00' WHERE id = {$vorlage}");
            }
            $b->eingabetaste($einfuegen($vorlage));
            T::same($konto === 'clara' ? 'draft' : 'published', $offen($art, $id), "{$art}: eingefügte Vorlage, {$fall}", mb_substr($b->text(), 0, 300));
            $frei();
        }
    }
    foreach (['post', 'page'] as $art) {
        [$geaendert, $vorlage] = $einreichen($art);
        [$geloescht, $weg] = $einreichen($art);
        [$gleich] = $einreichen($art);
        $aendern($vorlage, 'Untergeschoben');
        $pdo->exec("DELETE FROM cms_reusable_blocks WHERE id = {$weg}");
        preg_match('/name="csrf_token" value="([^"]+)"/', $site->request($listen[$art], $bernd)['body'], $token);
        $antwort = $site->request($listen[$art], $bernd, ['csrf_token' => $token[1] ?? '', 'action' => 'bulk', 'bulk_action' => 'publish', 'ids' => [$geaendert, $geloescht, $gleich]]);
        $folge = html_entity_decode($site->request($antwort['location'] ?: $listen[$art], $bernd)['body']);
        T::same(['pending', 'pending', 'published'], [$offen($art, $geaendert), $offen($art, $geloescht), $offen($art, $gleich)], "{$art}: Sammelaktion lässt nur Inhalte mit geänderten Vorlagen in der Prüfung");
        T::check(str_contains($folge, '2 eingereichte Inhalte bleiben in der Prüfung'), "{$art}: mit Begründung", mb_substr(strip_tags($folge), 0, 200));
    }
    $pflicht(false);
    [$id, $vorlage] = $einreichen('post');
    $b = $oeffne('post', $id, $bernd);
    $aendern($vorlage, 'Neu');
    $b->eingabetaste(['publish_intent' => 'publish']);
    T::same('published', $offen('post', $id), 'ohne Freigabepflicht wie bisher');
});

T::run('Verwendungen ohne fremde Titel', static function () use ($neu, $vorlagen, $dokument, $einbinden, $nutzer, $site, $autor, $anna): void {
    $site->grant('author', 'blocks.reusable');
    $site->grant('author', 'manage_pages', false);
    $vorlage = (int) ($vorlagen('$s->save(0, "Überall", $text("Text"), null, 1)')['id'] ?? 0);
    foreach (['post' => 'Geheimer Beitrag', 'page' => 'Geheime Seite', 'content_entry' => 'Geheimer Eintrag', 'content_entry ' => 'Eigener Eintrag'] as $art => $name) {
        $einbinden(trim($art), $neu(trim($art), ['title' => $name, 'status' => 'draft', 'content' => $dokument(['reusableBlock', ['id' => $vorlage]])] + ($name === 'Eigener Eintrag' ? ['author_id' => $nutzer('autor')] : [])));
    }
    $seite = html_entity_decode($site->request('/admin/reusable-blocks?action=edit&id=' . $vorlage, $autor)['body']);
    T::check(str_contains($seite, 'Eigener Eintrag') && !str_contains($seite, 'Geheime'), 'nur Titel, die das Konto bearbeiten darf', mb_substr((string) preg_replace('/\s+/', ' ', strip_tags((string) strstr($seite, 'Verwendet in'))), 0, 500));
    T::check(preg_match('/3 weitere Inhalte, die du nicht bearbeiten darfst\./', $seite) === 1 && str_contains($seite, 'an 4 Stelle(n)'), 'die übrigen zählen mit', mb_substr((string) preg_replace('/\s+/', ' ', strip_tags((string) strstr($seite, 'Verwendet in'))), 0, 500));
    $alle = html_entity_decode($site->request('/admin/reusable-blocks?action=edit&id=' . $vorlage, $anna)['body']);
    T::check(str_contains($alle, 'Geheimer Beitrag') && str_contains($alle, 'Geheime Seite') && str_contains($alle, 'Geheimer Eintrag') && !str_contains($alle, 'nicht bearbeiten darfst'), 'Administration sieht alle');
    $site->grant('author', 'manage_pages');
});

T::run('Abgeschaltete Sprache und englische Verwaltung', static function () use ($neu, $oeffne, $pdo, $site, $clara, $anna, $frei): void {
    $einstellen = static fn (string $name, string $wert): string => $site->runPhp('\CMS\Bootstrap::instance(); update_option(' . var_export($name, true) . ', ' . var_export($wert, true) . ');');
    foreach (['post/fr', 'page/fr', 'content_entry/fr'] as $art) {
        foreach (['Arbeitsfassung speichern', 'Zur Prüfung einreichen', 'Vorschau-Link anlegen'] as $knopf) {
            $c = $oeffne($art, $neu($art), $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Davor']);
            $einstellen('content_additional_locales', '["it"]');
            $c->druecke($knopf, ['title' => 'Getippt']);
            $einstellen('content_additional_locales', '["fr","it"]');
            T::check(str_contains($c->html, 'Diese Sprache ist nicht eingeschaltet.') && !str_contains($c->html, 'Dafür fehlt die Berechtigung.'), "{$art}, {$knopf}: nennt die Sprache, nicht das Recht", mb_substr(strip_tags($c->html), 0, 300));
            $frei();
        }
    }
    $einstellen('language', 'en');
    $id = $neu('content_entry/fr');
    $pdo->exec("UPDATE cms_content_translations SET source_version = 'alt' WHERE entity_type = 'content_entry' AND entity_id = {$id}");
    T::check(!str_contains($oeffne('content_entry/fr', $id, $anna)->html, 'Der deutsche Text wurde nach dieser'), 'Hinweis zur veralteten Übersetzung ist übersetzt');
    $id = $neu('content_entry');
    $e = $oeffne('content_entry', $id, $anna);
    $pdo->exec("UPDATE cms_content_entries SET status = 'trash' WHERE id = {$id}");
    $e->eingabetaste(['title' => 'Typed'])->druecke('Trotzdem speichern');
    T::check(str_contains($e->html, 'This entry is in the trash. Restore it first.'), 'Papierkorb-Meldung auf Englisch', $e->status . mb_substr($e->text(), 0, 500));
    $einstellen('language', 'de');
});

T::run('Keine PHP-Meldungen bis zum Schluss', static function () use ($site): void {
    T::same([], array_slice(array_values(preg_grep('/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', explode("\n", $site->logs())) ?: []), 0, 5), 'Protokoll sauber');
});

T::run('Frisch eingefügte Vorlage: neuer Inhalt, öffentlicher Inhalt, Sprachfassung', static function () use ($grund, $neu, $oeffne, $vorlagen, $dokument, $nutzer, $pdo, $tabelle, $pflicht, $clara, $bernd, $frei): void {
    $pflicht(true);
    $vorlage = static function () use ($vorlagen, $pdo): int {
        $id = (int) ($vorlagen('$s->save(0, "Frisch", $text("Harmlos"), null, 1)')['id'] ?? 0);
        $pdo->exec("UPDATE cms_reusable_blocks SET updated_at = '2024-01-02 03:04:05' WHERE id = {$id}");

        return $id;
    };
    $aendern = static fn (int $id, string $wort) => $pdo->exec("UPDATE cms_reusable_blocks SET content = REPLACE(content, 'Harmlos', '{$wort}'), updated_by = {$nutzer('clara')}, updated_at = '2036-01-01 00:00:00' WHERE id = {$id}");
    $text = static fn (int $id): string => $dokument(['paragraph', ['text' => 'Eigener Satz']], ['reusableBlock', ['id' => $id]]);
    $hinweis = 'Eine Vorlage in diesem Inhalt wurde inzwischen geändert.';
    foreach (['post', 'page', 'content_entry'] as $art) {
        foreach (['unverändert' => false, 'von anderen geändert' => true] as $fall => $geaendert) {
            $nummer = $vorlage();
            $titel = "Ganz neu {$art} {$nummer}";
            $anzahl = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_{$tabelle($art)} WHERE title = '{$titel}' AND status = 'published'")->fetchColumn();
            $b = $oeffne($art, 0, $bernd);
            if ($geaendert) {
                $aendern($nummer, 'Untergeschoben');
            }
            $eingaben = ['title' => $titel, 'slug' => "ganz-neu-{$nummer}", 'status' => 'published', 'content' => $text($nummer)] + array_map(strval(...), array_diff_key($grund[$art] ?? [], ['status' => 1]));
            $b->eingabetaste($eingaben);
            T::same($geaendert ? 0 : 1, $anzahl(), "{$art}, neu, Vorlage {$fall}", mb_substr($b->text(), 0, 400));
            if ($geaendert) {
                T::check(str_contains($b->html, $hinweis), "{$art}, neu: mit Begründung", mb_substr($b->text(), 0, 400));
                $b->eingabetaste();
                T::same(1, $anzahl(), "{$art}, neu: nach dem Hinweis erscheint er", mb_substr($b->text(), 0, 400));
            }
            $frei();
        }
    }
    foreach (['post', 'page', 'content_entry', 'post/fr'] as $art) {
        [$typ, $sprache] = explode('/', $art . '/');
        $oeffentlich = static fn (int $id): string => (string) $pdo->query($sprache !== '' ? "SELECT content_json FROM cms_content_translations WHERE entity_type = '{$typ}' AND entity_id = {$id} AND locale = '{$sprache}'" : "SELECT content FROM cms_{$tabelle($art)} WHERE id = {$id}")->fetchColumn();
        foreach (['unverändert' => false, 'von anderen geändert' => true] as $fall => $geaendert) {
            $nummer = $vorlage();
            $id = $neu($art, $grund[$art] ?? []);
            $b = $oeffne($art, $id, $bernd);
            if ($geaendert) {
                $aendern($nummer, 'Untergeschoben');
            }
            $b->druecke('Aktualisieren', ['content' => $text($nummer)]);
            T::same(!$geaendert, str_contains($oeffentlich($id), 'Eigener Satz'), "{$art}, öffentlich, Vorlage {$fall}", mb_substr($b->text(), 0, 400));
            if ($geaendert) {
                T::check(str_contains($b->html, $hinweis), "{$art}, öffentlich: mit Begründung");
                $b->druecke('Aktualisieren');
                T::check(str_contains($oeffentlich($id), 'Eigener Satz'), "{$art}, öffentlich: nach dem Hinweis erscheint sie", mb_substr($b->text(), 0, 400));
            } else {
                // Schon veröffentlichte Vorlagen ändert nur, wer freigeben darf; danach fragt niemand noch einmal.
                $b = $oeffne($art, $id, $bernd);
                $aendern($nummer, 'Freigegeben');
                $b->druecke('Aktualisieren', ['title' => 'Nur der Titel']);
                T::check($b->erledigt, "{$art}, öffentlich: bekannte Vorlage führt zu keiner Frage", mb_substr($b->text(), 0, 400));
            }
            $frei();
        }
    }
    $pflicht(false);
    T::check(!str_contains($oeffne('post', 0, $bernd)->html, 'reviewed_templates'), 'ohne Freigabepflicht fehlt das Feld');
});
