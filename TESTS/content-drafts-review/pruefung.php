<?php
/**
 * Teil von content-drafts-review: Was eine Freigabe zeigen, prüfen und melden muss (4.5.0), je Inhaltstyp. Nutzt die Helfer aus `editor.php`.
 */

declare(strict_types=1);

$arten = ['post', 'page', 'content_entry', 'post/fr', 'page/fr', 'content_entry/fr'];
$tabelle = static fn (string $art): string => ['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries'][explode('/', $art)[0]];
$status = static fn (string $art, int $id): string => (string) ($fassung($art, $id)['status'] ?? '');
/** Zweiter Text je Editor neben dem Titel: Alle haben einen Auszug außer Seiten, dort steht dafür der SEO-Titel. */
$zweites = static fn (string $art): string => $art === 'page' ? 'meta_title' : 'excerpt';
$dokument = static fn (array ...$bloecke): string => (string) json_encode(['time' => 1, 'blocks' => array_map(static fn (array $block, int $i): array => ['id' => 'block00' . $i, 'type' => $block[0], 'data' => $block[1]], $bloecke, array_keys($bloecke)), 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$inhaltsfeld = static fn (string $art): string => str_contains($art, '/') ? 'content_json' : 'content';
$pflicht = static function (bool $an) use ($site): void {
    $site->runPhp('\CMS\Bootstrap::instance(); update_option("setting_content_draft_required", "' . ($an ? '1' : '0') . '");');
};
$vorlagen = static function (string $aufruf) use ($site): array {
    $ausgabe = $site->runPhp('\CMS\Bootstrap::instance(); $s = \CMS\Services\ReusableBlocks\ReusableBlockService::getInstance(); $text = static fn (string $t): string => json_encode(["blocks" => [["id" => "abcdef1", "type" => "paragraph", "data" => ["text" => $t]]]]); echo "@@", json_encode(' . $aufruf . ');');

    return (array) json_decode(explode('@@', $ausgabe)[1] ?? '', true);
};

T::run('Vergleich nennt Linkziele, Adressen und Vorlagen', static function () use ($arten, $neu, $oeffne, $pdo, $tabelle, $inhaltsfeld, $dokument, $einfuegen, $nutzer, $clara, $bernd, $frei): void {
    $vorlage = static fn (string $name): int => $einfuegen('reusable_blocks', ['title' => $name, 'content' => $dokument(['paragraph', ['text' => 'Aus ' . $name]]), 'status' => 'active', 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05']);
    [$eins, $zwei] = [$vorlage('Vorlage Eins'), $vorlage('Vorlage Zwei')];
    $film = static fn (string $name): array => ['embed', ['service' => 'youtube', 'source' => 'https://www.youtube.com/watch?v=' . $name, 'embed' => 'https://www.youtube.com/embed/' . $name, 'width' => 580, 'height' => 320, 'caption' => '']];
    $stand = static fn (string $ziel, string $film_, int $id, string $satz): string => $dokument(
        ['paragraph', ['text' => 'Zur <a href="https://' . $ziel . '.example/a?x=1&amp;y=2">Kasse</a>. ' . $satz]],
        ['table', ['withHeadings' => false, 'stretched' => false, 'content' => [['Zelle', '<a href="https://' . $ziel . '.example/tabelle">Preis</a>']]]],
        ['list', ['style' => 'unordered', 'meta' => [], 'items' => [['content' => '<a href="https://' . $ziel . '.example/liste">Punkt</a>', 'meta' => [], 'items' => []]]]],
        $film($film_),
        ['reusableBlock', ['id' => $id]],
        ['paragraph', ['text' => 'Unverändert']]
    );
    foreach ($arten as $art) {
        foreach (['nur Ziele' => 'Gleicher Satz.', 'neben sichtbarem Text' => 'Neuer Satz.'] as $fall => $satz) {
            $id = $neu($art, ['author_id' => $nutzer('clara')]);
            [$typ, $sprache] = explode('/', $art . '/');
            $pdo->prepare($sprache !== '' ? "UPDATE cms_content_translations SET content_json = ? WHERE entity_type = '{$typ}' AND entity_id = {$id}" : "UPDATE cms_{$tabelle($art)} SET content = ? WHERE id = {$id}")->execute([$stand('richtig', 'aaaaaaaaaaa', $eins, 'Gleicher Satz.')]);
            $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen', ['content' => $stand('falsch', 'bbbbbbbbbbb', $zwei, $satz)]);
            $frei();
            $text = (string) preg_replace('/\s+/', ' ', (string) \Dom\HTMLDocument::createFromString($oeffne($art, $id, $bernd)->html, LIBXML_NOERROR)->querySelector('[data-draft-compare-body]')?->textContent);
            foreach (['a?x=1&y=2', 'tabelle', 'liste'] as $pfad) {
                T::check(preg_match('~Linkziel: \[Entfernt: https://richtig\.example/' . preg_quote($pfad, '~') . '\] → \[Hinzugefügt: https://falsch\.example/' . preg_quote($pfad, '~') . '\]~', $text) === 1, "{$art}, {$fall}: altes und neues Linkziel ({$pfad})", mb_substr($text, 0, 1500));
            }
            T::check(str_contains($text, 'watch?v=aaaaaaaaaaa') && str_contains($text, 'watch?v=bbbbbbbbbbb'), "{$art}, {$fall}: beide Videos");
            T::check(str_contains($text, "Nr. {$eins} „Vorlage Eins“") && str_contains($text, "Nr. {$zwei} „Vorlage Zwei“"), "{$art}, {$fall}: beide Vorlagen");
            T::check(!str_contains($text, 'Formatierung oder') && str_contains($text, 'Neuer') === ($satz === 'Neuer Satz.') && !str_contains($text, 'Unverändert'), "{$art}, {$fall}: Text wie bisher, unveränderte Blöcke fehlen", $text);
        }
    }
});

T::run('Einreichen ohne eigene Änderung', static function () use ($arten, $neu, $oeffne, $pdo, $tabelle, $zweites, $fassung, $clara, $bernd, $anna, $frei, $knoepfe): void {
    foreach ($arten as $art) {
        $id = $neu($art);
        $c = $oeffne($art, $id, $clara);
        $frei();
        $oeffne($art, $id, $anna)->druecke('Aktualisieren', [$zweites($art) => 'Wichtige Korrektur']);
        $frei();
        $c->druecke('Zur Prüfung einreichen');
        T::check(!$c->erledigt && str_contains($c->html, 'Nicht eingereicht. Es gibt keine Änderungen') && $fassung($art, $id) === null, "{$art}: ohne Änderung abgelehnt", mb_substr($c->text(), 0, 300));
        $c->druecke('Als Arbeitsfassung speichern', ['title' => 'Nur der Titel']);
        $frei();
        $aenderungen = array_keys(array_filter($fassung($art, $id)['felder'] ?? [], static fn (mixed $wert, string $feld): bool => $wert !== (json_decode((string) $fassung($art, $id)['base_json'], true)[$feld] ?? null), ARRAY_FILTER_USE_BOTH));
        T::same(['title'], $aenderungen, "{$art}: die Arbeitsfassung enthält nur die eigene Änderung");
        $b = $oeffne($art, $id, $bernd);
        T::check(!str_contains($b->text(), 'Auch in der veröffentlichten Fassung geändert') && $b->wert($zweites($art)) === 'Wichtige Korrektur', "{$art}: fremde Korrektur bleibt", $b->wert($zweites($art)));
    }
});

T::run('Einreichen und beim Widerspruch den veröffentlichten Text behalten', static function () use ($arten, $neu, $oeffne, $pdo, $tabelle, $fassung, $clara, $frei): void {
    // `content_untouched` setzt im Browser der Editor, wenn niemand den Text bearbeitet hat.
    foreach ($arten as $art) {
        $id = $neu($art);
        $oeffne($art, $id, $clara)->druecke('Als Arbeitsfassung speichern', ['title' => 'Mein Titel', 'content_untouched' => '1']);
        [$typ, $sprache] = explode('/', $art . '/');
        $pdo->exec($sprache !== '' ? "UPDATE cms_content_translations SET title = 'Neuer Stand' WHERE entity_type = '{$typ}' AND entity_id = {$id}" : "UPDATE cms_{$tabelle($art)} SET title = 'Neuer Stand' WHERE id = {$id}");
        $frei();
        $c = $oeffne($art, $id, $clara);
        T::same('Mein Titel', $c->wert('title'), "{$art}: Der Editor zeigt den Widerspruch mit dem eigenen Titel");
        $c->druecke('Zur Prüfung einreichen', ['draft_choice[title]' => 'published', 'content_untouched' => '1']);
        T::check(!$c->erledigt && str_contains($c->html, 'Nicht eingereicht. Es gibt keine Änderungen') && $fassung($art, $id) === null, "{$art}: nichts einzureichen", mb_substr($c->text(), 0, 300));
        T::same('Neuer Stand', $c->wert('title'), "{$art}: Das Formular zeigt den gewählten Text");
        $c->druecke('Als Arbeitsfassung speichern', ['content_untouched' => '1']);
        T::check($fassung($art, $id) === null, "{$art}: Erneutes Speichern macht die Auswahl nicht rückgängig");
        $frei();
    }
});

T::run('Freigeben mit eigenen Eingaben', static function () use ($arten, $neu, $oeffne, $fassung, $clara, $bernd, $frei): void {
    foreach ($arten as $art) {
        $id = $neu($art);
        $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen', ['title' => 'Erster Vorschlag']);
        $frei();
        $b = $oeffne($art, $id, $bernd);
        $frei();
        $oeffne($art, $id, $clara)->druecke('Arbeitsfassung speichern', ['title' => 'Zweiter Vorschlag']);
        $frei();
        $b->druecke('Freigeben und veröffentlichen', ['title' => 'Eigene Idee']);
        T::check(!$b->erledigt && str_contains($b->html, 'Du hast im Editor etwas geändert. Speichere die Arbeitsfassung zuerst') && $b->wert('title') === 'Eigene Idee', "{$art}: Die Meldung nennt den Grund und den Ausweg", mb_substr($b->text(), 0, 300));
        T::same(['pending', 'Zweiter Vorschlag'], [$fassung($art, $id)['status'], $fassung($art, $id)['felder']['title']], "{$art}: nichts freigegeben");
    }
});

T::run('Gespeichert ohne Einreichung zieht sie zurück', static function () use ($neu, $oeffne, $nutzer, $fassung, $autor, $clara, $frei, $pdo): void {
    // Nur eigene Einträge bearbeitet in der Verwaltung ein Konto ohne Freigaberecht.
    $id = $neu('content_entry', ['author_id' => $nutzer('autor')]);
    $a = $oeffne('content_entry', $id, $autor)->druecke('Zur Prüfung einreichen', ['title' => 'Eingereicht']);
    $a->druecke('Vorschau-Link anlegen (Deutsch)', ['title' => 'Danach geändert']);
    T::same(['draft', 'Danach geändert'], [$fassung('content_entry', $id)['status'], $fassung('content_entry', $id)['felder']['title']], 'Vorschau-Link mit Eingaben: gespeichert und zurückgezogen');
    T::check(str_contains($a->html, 'Vorschau-Link angelegt') && str_contains($a->html, 'Deine Eingaben sind in der Arbeitsfassung gespeichert.') && str_contains($a->html, 'Die Einreichung ist damit zurückgezogen'), 'die Meldung sagt beides', $a->text());
    $a->druecke('Zur Prüfung einreichen');
    $a->druecke('Vorschau-Link anlegen (Deutsch)');
    T::check($fassung('content_entry', $id)['status'] === 'pending' && !str_contains($a->html, 'Die Einreichung ist damit zurückgezogen'), 'ohne Eingaben bleibt sie eingereicht');

    // Ein Feld, das dieses Fenster nie gezeigt hat, verhindert das erneute Einreichen.
    $frei();
    $a = $oeffne('content_entry', $id, $autor);
    $pdo->exec("UPDATE cms_content_drafts SET submitted_at = '2024-01-01 00:00:00' WHERE entity_type = 'content_entry' AND entity_id = {$id}");
    $a = $oeffne('content_entry', $id, $autor);
    $frei();
    $oeffne('content_entry', $id, $clara)->druecke('Arbeitsfassung speichern', ['excerpt' => 'Von Clara']);
    $frei();
    $a->druecke('Erneut einreichen', ['title' => 'Dritter Titel']);
    T::check(!$a->erledigt && str_contains($a->html, 'Noch nicht eingereicht.') && str_contains($a->html, 'Die Einreichung ist damit zurückgezogen'), 'abgelehntes erneutes Einreichen nennt das Zurückziehen', mb_substr($a->text(), 0, 300));
    T::same(['draft', 'Dritter Titel', 'Von Clara'], [$fassung('content_entry', $id)['status'], $fassung('content_entry', $id)['felder']['title'], $fassung('content_entry', $id)['felder']['excerpt']], 'Geändertes wartet nicht unbemerkt weiter auf die Prüfung');
});

T::run('Inhalt nicht mehr veröffentlicht, Änderung in Prüfung', static function () use ($arten, $neu, $oeffne, $pdo, $tabelle, $status, $titel, $clara, $bernd, $frei, $knoepfe): void {
    foreach ($arten as $art) {
        $id = $neu($art);
        $alt = $titel($art, $id);
        $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen', ['title' => 'Wartet']);
        [$typ, $sprache] = explode('/', $art . '/');
        $pdo->exec($sprache !== '' ? "UPDATE cms_content_translations SET status = 'draft' WHERE entity_type = '{$typ}' AND entity_id = {$id}" : "UPDATE cms_{$tabelle($art)} SET status = 'draft' WHERE id = {$id}");
        $frei();
        $c = $oeffne($art, $id, $clara);
        T::check(in_array('Einreichung zurückziehen', $knoepfe($c), true), "{$art}: Die einreichende Person kann zurückziehen", implode(' | ', $knoepfe($c)));
        $frei();
        $b = $oeffne($art, $id, $bernd);
        T::check(in_array('Zurückgeben', $knoepfe($b), true) && !in_array('Freigeben und übernehmen', $knoepfe($b), true) && !in_array('Freigeben und veröffentlichen', $knoepfe($b), true), "{$art}: prüfende Person gibt zurück", implode(' | ', $knoepfe($b)));
        T::check(str_contains($b->text(), 'Der Inhalt ist nicht mehr veröffentlicht, freigeben lässt sich die Änderung deshalb nicht.'), "{$art}: Der Grund steht dabei");
        $b->druecke('Zurückgeben', ['draft_comment' => 'Ist abgelaufen']);
        T::same([true, 'draft', $alt], [$b->erledigt, $status($art, $id), $titel($art, $id)], "{$art}: zurückgegeben, öffentlich nichts geändert");
    }
});

T::run('Fenster aus der Zeit im Papierkorb', static function () use ($arten, $neu, $oeffne, $pdo, $tabelle, $fassung, $titel, $clara, $anna, $frei, $knoepfe): void {
    foreach ($arten as $art) {
        $id = $neu($art);
        $alt = $titel($art, $id);
        $c = $oeffne($art, $id, $clara);
        $pdo->exec("UPDATE cms_{$tabelle($art)} SET status = 'trash' WHERE id = {$id}");
        $c->druecke('Als Arbeitsfassung speichern', ['title' => 'Nur Arbeitsstand']);
        T::check(!$c->erledigt && str_contains($c->html, 'Der Inhalt liegt im Papierkorb. Stelle ihn zuerst wieder her.') && !str_contains($c->html, 'Speichere den Entwurf direkt.'), "{$art}: Die Meldung nennt den Papierkorb", mb_substr($c->text(), 0, 300));
        T::same(['Nur Arbeitsstand', true, 'draft'], [$c->wert('title'), $c->wert('draft_version') !== '', $c->wert('save_target_pending')], "{$art}: Eingaben und Angaben zur Arbeitsfassung bleiben");
        // Inzwischen wiederhergestellt, und eine andere Person hat etwas eingereicht.
        $pdo->exec("UPDATE cms_{$tabelle($art)} SET status = 'published' WHERE id = {$id}");
        $frei();
        $oeffne($art, $id, $anna)->druecke('Zur Prüfung einreichen', ['title' => 'Eingereicht']);
        $frei();
        $c->eingabetaste();
        T::same($alt, $titel($art, $id), "{$art}: Speichern veröffentlicht danach nichts ungefragt");
        T::check(!$c->erledigt && $c->wert('title') === 'Nur Arbeitsstand' && ($fassung($art, $id)['felder']['title'] ?? '') === 'Eingereicht', "{$art}: Das Eingereichte bleibt, der Editor fragt nach", mb_substr($c->text(), 0, 300));
    }
});

T::run('Meldung nach der Freigabe', static function () use ($arten, $neu, $oeffne, $clara, $bernd, $frei): void {
    foreach ($arten as $art) {
        $id = $neu($art);
        $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen', ['title' => 'Vorschlag']);
        $frei();
        $b = $oeffne($art, $id, $bernd)->druecke('Freigeben und veröffentlichen');
        T::check($b->erledigt && str_contains($b->html, 'Änderung freigegeben und veröffentlicht.') && preg_match('/(?:Beitrag|Seite) aktualisiert\.|Eintrag gespeichert\.|Übersetzung gespeichert\./', $b->html) === 0, "{$art}: sagt, dass freigegeben ist", mb_substr($b->text(), 0, 200));
        if (!str_contains($art, '/')) {
            $id = $neu($art, ['status' => 'private']);
            $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen', ['title' => 'Vorschlag']);
            $frei();
            $b = $oeffne($art, $id, $bernd)->druecke('Freigeben und übernehmen');
            T::check($b->erledigt && str_contains($b->html, 'Änderung freigegeben und übernommen.'), "{$art}: Privates wird damit nicht öffentlich, die Meldung behauptet es nicht", mb_substr($b->text(), 0, 200));
        }
    }
    $id = $neu('post');
    $b = $oeffne('post', $id, $bernd)->druecke('Als Arbeitsfassung speichern', ['title' => 'Ohne Prüfung'])->druecke('Änderungen veröffentlichen');
    T::check(!str_contains($b->html, 'freigegeben und veröffentlicht') && str_contains($b->html, 'Beitrag aktualisiert.'), 'ohne Einreichung die bisherige Meldung');
});

T::run('Vorschau ohne Administrationsrechte', static function () use ($neu, $oeffne, $nutzer, $site, $autor, $redakteur, $frei): void {
    $senden = static function (Fenster $f, string $jar, array $anders = []) use ($site): array {
        $formular = \Dom\HTMLDocument::createFromString($f->html, LIBXML_NOERROR)->getElementById('draftPreviewForm');
        $post = ['locale' => 'de'];
        foreach ($formular->querySelectorAll('input') as $feld) {
            $post[$feld->getAttribute('name')] = $feld->getAttribute('value');
        }

        return $site->request((string) $formular->getAttribute('action'), $jar, $anders + $post);
    };
    $id = $neu('content_entry', ['author_id' => $nutzer('autor')]);
    $a = $oeffne('content_entry', $id, $autor)->druecke('Zur Prüfung einreichen', ['title' => 'Vorschau davon']);
    $frei();
    foreach (['autor' => $autor, 'redakteur' => $redakteur] as $name => $jar) {
        $antwort = $senden($oeffne('content_entry', $id, $jar), $jar);
        $frei();
        T::check($antwort['status'] === 303 && preg_match('~/preview/~', $antwort['location']) === 1 && str_contains($site->request((string) parse_url($antwort['location'], PHP_URL_PATH), $jar)['body'], 'Vorschau davon'), "{$name}: Die Schaltfläche öffnet die Vorschau", $antwort['status'] . ' ' . $antwort['location']);
    }
    $fremd = $neu('content_entry');
    $oeffne('content_entry', $fremd, $redakteur)->druecke('Als Arbeitsfassung speichern', ['title' => 'Geheim']);
    $frei();
    T::same(404, $senden($a, $autor, ['content_id' => (string) $fremd])['status'], 'fremder Eintrag: keine Vorschau');
    foreach ([['action' => 'autosave'], ['action' => 'token'], ['content_type' => 'post', 'content_id' => (string) $neu('post')]] as $anders) {
        T::check($senden($a, $autor, $anders)['status'] !== 200 && !str_contains($senden($a, $autor, $anders)['location'], '/preview/'), 'alles andere an der Schnittstelle bleibt gesperrt: ' . json_encode($anders));
    }
});

T::run('Abgeschaltete Sprache', static function () use ($neu, $oeffne, $pdo, $site, $clara, $anna, $frei): void {
    $marke = 'fr-Wartendes';
    foreach (['post/fr', 'page/fr', 'content_entry/fr'] as $art) {
        $id = $neu($art, ['title' => "{$marke} {$art}"]);
        $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen', ['title' => 'En attente']);
        $ids[$art] = $id;
    }
    $frei();
    $zaehle = static function () use ($site): array {
        $ausgabe = $site->runPhp('\CMS\Bootstrap::instance(); $d = \CMS\Services\Content\Drafts\ContentDraftService::getInstance(); $db = \CMS\Database::instance(); $w = \CMS\Services\Content\ContentWorkflow::instance(); echo "@@", json_encode([$d->pendingIds("post"), $d->pendingIds("page"), $d->pendingIds("content_entry"), array_map("intval", $db->get_col("SELECT p.id FROM cms_posts p WHERE " . $d->pendingCondition("post", "p.id"))), array_values(array_filter(array_column($w->pendingItems(100), "locale")))]);');

        return (array) json_decode(explode('@@', $ausgabe)[1] ?? '', true);
    };
    [$posts, $pages, $entries, $liste, $sprachen] = $zaehle();
    T::check(in_array($ids['post/fr'], $posts, true) && in_array($ids['page/fr'], $pages, true) && in_array($ids['content_entry/fr'], $entries, true) && in_array($ids['post/fr'], $liste, true) && in_array('fr', $sprachen, true), 'eingeschaltet: alle drei warten');
    $seite = $site->request('/admin/translations', $anna)['body'];
    $formular = array_values(array_filter(iterator_to_array(\Dom\HTMLDocument::createFromString($seite, LIBXML_NOERROR)->querySelectorAll('form')), static fn ($form): bool => $form->querySelector('[value="save_locales"]') !== null))[0] ?? null;
    $token = (string) $formular?->querySelector('[name="csrf_token"]')?->getAttribute('value');
    $antwort = $site->request('/admin/translations', $anna, ['csrf_token' => $token, 'action' => 'save_locales', 'locales' => ['it']]);
    $folge = html_entity_decode($site->request($antwort['location'] ?: '/admin/translations', $anna)['body']);
    T::check(str_contains($folge, 'Sprachen gespeichert.') && preg_match('/In abgeschalteten Sprachen warten noch \d+ Änderungen auf die Freigabe\./', $folge) === 1, 'Abschalten nennt, was noch wartet', $antwort['status'] . ' ' . $antwort['location']);
    [$posts, $pages, $entries, $liste, $sprachen] = $zaehle();
    T::same([false, false, false, false, false], [in_array($ids['post/fr'], $posts, true), in_array($ids['page/fr'], $pages, true), in_array($ids['content_entry/fr'], $entries, true), in_array($ids['post/fr'], $liste, true), in_array('fr', $sprachen, true)], 'abgeschaltet: Zähler, Listen und Dashboard nennen sie nicht');
    T::same(3, (int) $pdo->query("SELECT COUNT(*) FROM cms_content_drafts WHERE locale = 'fr' AND status = 'pending' AND (entity_type, entity_id) IN (('post', {$ids['post/fr']}), ('page', {$ids['page/fr']}), ('content_entry', {$ids['content_entry/fr']}))")->fetchColumn(), 'gespeichert bleiben sie');
    $site->runPhp('\CMS\Bootstrap::instance(); update_option("content_additional_locales", json_encode(["fr", "it"]));');
    T::check(in_array($ids['page/fr'], $zaehle()[1], true), 'wieder eingeschaltet: warten wieder');
});

T::run('Vorlagen gehören zum geprüften Stand', static function () use ($arten, $neu, $oeffne, $pdo, $tabelle, $status, $titel, $dokument, $nutzer, $vorlagen, $pflicht, $clara, $bernd, $frei, $knoepfe, $site): void {
    $pflicht(true);
    $aendern = static fn (int $id, string $text) => $pdo->prepare('UPDATE cms_reusable_blocks SET content = ?, updated_at = NOW() WHERE id = ?')->execute([$dokument(['paragraph', ['text' => $text]]), $id]);
    foreach ($arten as $art) {
        // Mittelbar: Der Inhalt bindet die äußere Vorlage ein, geändert wird die innere.
        $innen = (int) ($vorlagen('$s->save(0, "Innen", $text("Harmlos"), null, 1)')['id'] ?? 0);
        $aussen = (int) ($vorlagen('$s->save(0, "Außen", json_encode(["blocks" => [["type" => "reusableBlock", "data" => ["id" => ' . $innen . ']]]]), null, 1)')['id'] ?? 0);
        $id = $neu($art, ['author_id' => $nutzer('clara')]);
        $oeffne($art, $id, $clara)->druecke('Zur Prüfung einreichen', ['title' => 'Mit Vorlage', 'content' => $dokument(['reusableBlock', ['id' => $aussen]])]);
        $frei();
        $b = $oeffne($art, $id, $bernd);
        $aendern($innen, 'Untergeschoben');
        $b->druecke('Freigeben und veröffentlichen');
        T::check(!$b->erledigt && str_contains($b->html, 'Eine Vorlage in diesem Inhalt wurde inzwischen geändert.') && $status($art, $id) === 'pending', "{$art}: Vorlage seit dem Öffnen geändert, nicht freigegeben", mb_substr($b->text(), 0, 300));
        $b->druecke('Freigeben und veröffentlichen');
        T::same([true, 'Mit Vorlage'], [$b->erledigt, $titel($art, $id)], "{$art}: danach geht es weiter");
    }
    foreach (['post' => 'postWorkflowForm', 'page' => 'pageWorkflowForm', 'content_entry' => 'entryWorkflowForm'] as $art => $formular) {
        $vorlage = (int) ($vorlagen('$s->save(0, "Neu", $text("Harmlos"), null, 1)')['id'] ?? 0);
        $id = $neu($art, ['status' => 'pending', 'author_id' => $nutzer('clara'), 'content' => $dokument(['reusableBlock', ['id' => $vorlage]])]
            + ($art === 'post' ? ['featured_image' => '/uploads/bild.jpg', 'meta_description' => str_repeat('Eine gute Beschreibung ', 6), 'category_id' => (int) $pdo->query('SELECT id FROM cms_post_categories LIMIT 1')->fetchColumn()] : []));
        $site->runPhp('\CMS\Bootstrap::instance(); \CMS\Services\ReusableBlocks\ReusableBlockService::getInstance()->syncUsage("' . $art . '", ' . $id . ', [\CMS\Database::instance()->get_var("SELECT content FROM cms_' . $tabelle($art) . ' WHERE id = ' . $id . '")]);');
        $freigeben = static function () use ($oeffne, $art, $id, $bernd, $formular, $site): array {
            $f = $oeffne($art, $id, $bernd);
            $dokument = \Dom\HTMLDocument::createFromString($f->html, LIBXML_NOERROR);
            $post = ['workflow_action' => 'approve'];
            foreach ($dokument->getElementById($formular)->querySelectorAll('input') as $feld) {
                $post[$feld->getAttribute('name')] = $feld->getAttribute('value');
            }

            return $post;
        };
        $ziel = ['post' => '/admin/posts', 'page' => '/admin/pages', 'content_entry' => '/admin/content-entries?type=notiz'][$art];
        $lies = static fn (): string => (string) $pdo->query("SELECT status FROM cms_{$tabelle($art)} WHERE id = {$id}")->fetchColumn();
        $frei();
        $post = $freigeben();
        $aendern($vorlage, 'Untergeschoben');
        $antwort = $site->request($ziel, $bernd, $post);
        $folge = $site->request($antwort['location'] ?: $ziel, $bernd)['body'];
        T::same('pending', $lies(), "{$art}: neuer Inhalt mit inzwischen geänderter Vorlage bleibt in der Prüfung");
        T::check(str_contains($folge, 'seit dem Öffnen geändert'), "{$art}: mit Begründung");
        $site->request($ziel, $bernd, $freigeben());
        T::same('published', $lies(), "{$art}: nach erneutem Ansehen freigegeben");
    }

    // Eine Nummer, die schon in einem Inhalt steht, bekommt nie eine neue Vorlage.
    $naechste = (int) ($vorlagen('$s->save(0, "Zähler", $text("x"), null, 1)')['id'] ?? 0) + 1;
    $oeffentlich = $neu('page');
    $site->runPhp('\CMS\Bootstrap::instance(); \CMS\Services\ReusableBlocks\ReusableBlockService::getInstance()->syncUsage("page", ' . $oeffentlich . ', [json_encode(["blocks" => [["type" => "reusableBlock", "data" => ["id" => ' . $naechste . ']], ["type" => "reusableBlock", "data" => ["id" => ' . ($naechste + 1) . ']]]])]);');
    $id = (int) ($vorlagen('$s->save(0, "Untergeschoben", $text("Nie geprüft"), null, 1)')['id'] ?? 0);
    T::same($naechste + 2, $id, 'schon genannte Nummern überspringt die neue Vorlage');
    T::same(['Untergeschoben', 0], [(string) $pdo->query("SELECT title FROM cms_reusable_blocks WHERE id = {$id}")->fetchColumn(), (int) $pdo->query("SELECT COUNT(*) FROM cms_reusable_blocks WHERE id IN ({$naechste}, " . ($naechste + 1) . ')')->fetchColumn()], 'und nur sie entsteht');
    T::same($id + 1, (int) ($vorlagen('$s->save(0, "Danach", $text("x"), null, 1)')['id'] ?? 0), 'die nächste folgt darauf');
    $pflicht(false);
});
