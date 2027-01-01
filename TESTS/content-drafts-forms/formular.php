<?php
/** Teil von content-drafts-forms: Verhalten der Formulare über echte Anfragen, zwei Konten, ohne JavaScript. */

declare(strict_types=1);

$je('Eingabetaste', $editoren, static function (string $art) use ($neu, $anna, $oeffne, $zeile, $fassung): void {
    $id = $neu($art);
    $f = $oeffne($art, $id, $anna)->eingabetaste(['title' => 'Mit Eingabetaste']);
    T::same([null, 'Mit Eingabetaste'], [$fassung($art, $id), $zeile($art, $id)['title']], 'ohne Fassung speichert sie wie die Schaltfläche');
    $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
    $davor = $zeile($art, $id);
    $f->eingabetaste(['title' => 'Fassung zwei']);
    T::same(['Fassung zwei', $davor], [$fassung($art, $id)['title'] ?? null, $zeile($art, $id)], 'mit Fassung speichert sie diese');
});

$je('Eingabetaste im Entwurf', array_diff($editoren, ['post']), static function (string $art) use ($neu, $anna, $oeffne, $zeile): void {
    $id = $neu($art, $art === 'kb_entry' ? ['is_active' => 0] : ['status' => 'draft']);
    $oeffne($art, $id, $anna)->eingabetaste(['title' => 'Weiter geschrieben']);
    T::same('Weiter geschrieben', $zeile($art, $id)['title'], 'speichert');
});

foreach (['published' => 'veröffentlichte Seite', 'draft' => 'Entwurf'] as $status => $name) {
    T::run('Eingabetaste, während ein anderes Konto bearbeitet: ' . $name, static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung, $status, $frei, $pdo): void {
        $frei();
        $id = $neu('page', ['status' => $status]);
        $davor = $zeile('page', $id);
        $oeffne('page', $id, $bernd);
        $wer = static fn (): string => (string) $pdo->query("SELECT u.username FROM cms_content_edit_locks l JOIN cms_users u ON u.id = l.user_id WHERE l.content_type = 'page' AND l.content_id = {$id}")->fetchColumn();
        $a = $oeffne('page', $id, $anna);
        T::check(str_contains($a->html, 'Bearbeitung übernehmen'), 'Anna sieht, dass Bernd bearbeitet');
        $a->eingabetaste(['title' => 'Annas Titel']);
        T::same(['bernd', $davor, null, 'Annas Titel'], [$wer(), $zeile('page', $id), $fassung('page', $id), $a->wert('title')], 'nichts übernommen, nichts gespeichert, Eingabe steht noch');
        T::check(str_contains($a->html, 'data-edit-conflict'), 'die Rückfrage nennt Bernd');
    });
}

$je('Zwei Rückfragen nacheinander', ['content_entry', 'kb_entry'], static function (string $art) use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung): void {
    $kb = $art === 'kb_entry';
    $id = $neu($art);
    $a = $oeffne($art, $id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Annas Titel']);
    if (!$kb) {
        $oeffne($art, $id, $bernd)->druecke('Änderungen veröffentlichen', ['status' => 'private']);
        $oeffne($art, $id, $bernd)->druecke('Als Arbeitsfassung speichern', ['excerpt' => 'Bernds Auszug']);
    }
    // Ohne lesbare Angabe zu Status und Terminen fragt das Speichern nach jeder Abweichung.
    $a->druecke('Änderungen veröffentlichen', $kb ? ['is_active' => '0', 'draft_controls' => ''] : ['status' => 'draft']);
    T::check($fassung($art, $id) !== null && str_contains($a->text(), 'Meine Fassung speichern'), 'erste Rückfrage zum Status');
    $b = $oeffne($art, $id, $bernd);
    $b->druecke($kb ? 'Änderungen veröffentlichen' : 'Änderungen übernehmen', ['title' => 'Bernds Titel']);
    for ($schritt = 1; $schritt <= 4 && !$a->erledigt; $schritt++) {
        $texte = array_column($a->knoepfe, 'text');
        $a->druecke(array_values(array_intersect(['Meine Fassung speichern', 'Trotzdem speichern', 'Auswahl speichern', 'Speichern'], $texte))[0] ?? '-', array_fill_keys(array_filter(['draft_input_choice[title]'], static fn (string $feld): bool => str_contains($a->html, $feld)), 'mine'));
    }
    T::check($schritt <= 4, 'höchstens drei Schritte, keine Schleife', "{$schritt}: " . mb_substr($a->text(), 0, 300));
    T::same(['Annas Titel', null], [$zeile($art, $id)['title'], $fassung($art, $id)], 'Annas Fassung ist gespeichert');
    T::same($kb ? '0' : 'draft', (string) $zeile($art, $id)[$kb ? 'is_active' : 'status'], 'mit ihrem Status');
});

T::run('Status und Texte in einer Rückfrage: Wissensdatenbank', static function () use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung): void {
    $id = $neu('kb_entry', ['is_active' => 0]);
    $a = $oeffne('kb_entry', $id, $anna);
    $oeffne('kb_entry', $id, $bernd)->druecke('Speichern', ['is_active' => '1']);
    $oeffne('kb_entry', $id, $bernd)->druecke('Als Arbeitsfassung speichern', ['title' => 'Bernds Titel', 'excerpt' => 'Bernds Auszug']);
    $eingaben = ['title' => 'Annas Titel', 'excerpt' => 'Annas Auszug', 'is_active' => '0'];
    $a->druecke('Speichern', $eingaben);
    for ($schritt = 1; $schritt < 6 && !$a->erledigt; $schritt++) {
        $wahl = array_fill_keys(array_filter(['draft_input_choice[title]', 'draft_input_choice[excerpt]'], static fn (string $feld): bool => str_contains($a->html, $feld)), 'mine');
        $a->druecke(array_values(array_intersect(['Trotzdem speichern', 'Meine Fassung speichern', 'Auswahl speichern', 'Speichern'], array_column($a->knoepfe, 'text')))[0] ?? '-', $wahl);
    }
    T::check($schritt <= 3, 'höchstens drei Schritte', (string) $schritt);
    T::same(['Annas Titel', 'Annas Auszug', '0', null], [$zeile('kb_entry', $id)['title'], $zeile('kb_entry', $id)['excerpt'], (string) $zeile('kb_entry', $id)['is_active'], $fassung('kb_entry', $id)], 'Annas Eingaben gelten');
});

$je('Status in der Rückfrage', ['content_entry', 'kb_entry', 'post/fr', 'download/fr', 'kb_entry/en'], static function (string $art) use ($neu, $anna, $bernd, $oeffne, $zeile): void {
    $kb = $art === 'kb_entry';
    $feld = $kb ? 'is_active' : 'status';
    $id = $neu($art);
    $a = $oeffne($art, $id, $anna);
    $oeffne($art, $id, $bernd)->druecke('Aktualisieren', [$feld => $kb ? '0' : 'draft', 'title' => 'Bernds Titel']);
    $a->druecke('Aktualisieren', ['title' => 'Annas Titel']);
    T::same($kb ? '0' : 'draft', (string) $zeile($art, $id)[$feld], 'bleibt offline, bis Anna antwortet');
    T::check(preg_match('/hat gerade den Status „(Entwurf|Inaktiv)“\. Speicherst du deine Fassung, bekommt er den Status „(Veröffentlicht|Aktiv)“/', $a->text()) === 1, 'die Rückfrage sagt, dass der Inhalt wieder online geht', mb_substr($a->text(), 0, 500));
    $a->druecke('Trotzdem speichern');
    T::same('Annas Titel', $zeile($art, $id)['title'], 'bestätigt');

    $id = $neu($art);
    $a = $oeffne($art, $id, $anna);
    $oeffne($art, $id, $bernd)->druecke('Aktualisieren', ['title' => 'Bernds Titel']);
    $a->druecke('Aktualisieren', ['title' => 'Annas Titel']);
    T::check(str_contains($a->html, 'data-edit-conflict') && !str_contains($a->text(), 'hat gerade den Status'), 'ohne geänderten Status kein Satz dazu');
});

$je('Geleertes Aktualisierungsdatum', ['post', 'page'], static function (string $art) use ($neu, $anna, $oeffne, $zeile, $fassung, $knopfOhne): void {
    $id = $neu($art, ['content_updated_at' => '2025-03-04 05:06:00', 'expires_at' => '2097-03-04 05:06:00']);
    $leer = ['content_updated_date' => '', 'content_updated_time' => '', 'expires_date' => '', 'expires_time' => ''];
    $belegt = $zeile($art, $neu($art))['slug'];
    foreach (['Als Arbeitsfassung speichern', ''] as $knopf) {
        $f = $oeffne($art, $id, $anna);
        T::same('2025-03-04', $f->wert('content_updated_date'), 'gespeichertes Datum steht da');
        $f->druecke($knopf ?: $knopfOhne($f), $leer + ['slug' => $belegt]);
        T::same([false, null], [$f->erledigt, $fassung($art, $id)], 'abgelehnt');
        T::same(['', '', '', ''], array_map($f->wert(...), array_keys($leer)), 'nach der Ablehnung weiter leer');
    }
    $f->druecke($knopfOhne($f), ['title' => 'Mit Titel', 'slug' => "frei-{$id}"]);
    T::same(['Mit Titel', null], [$zeile($art, $id)['title'], $zeile($art, $id)['content_updated_at']], 'gespeichert ist es dann auch leer');
});

T::run('Geleerte Zahlen der Wissensdatenbank', static function () use ($neu, $anna, $oeffne): void {
    $id = $neu('kb_entry', ['priority' => 70, 'max_links_per_page' => 3]);
    $f = $oeffne('kb_entry', $id, $anna);
    T::same(['70', '3'], [$f->wert('priority'), $f->wert('max_links_per_page')], 'gespeicherte Werte');
    foreach ([['', ''], ['viel', '2,5']] as $eingaben) {
        $f->druecke('Aktualisieren', ['title' => '', 'keyword' => '', 'priority' => $eingaben[0], 'max_links_per_page' => $eingaben[1]]);
        T::same($eingaben, [$f->wert('priority'), $f->wert('max_links_per_page')], 'stehen da, wie sie abgeschickt wurden');
    }
});

$je('Englische SEO-Angaben ohne Arbeitsfassung', ['post', 'page', 'content_entry'], static function (string $art) use ($neu, $anna, $bernd, $zeile, $fassung, $oeffne): void {
    $meta = static fn (int $id): string => (string) ($zeile("{$art}/en", $id)['meta_json'] ?? '');
    foreach (['Ja, verwerfen', 'Änderungen veröffentlichen'] as $ende) {
        $id = $neu($art);
        $oeffne($art, $id, $bernd)->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
        $a = $oeffne("{$art}/en", $id, $anna);
        $oeffne($art, $id, $bernd)->druecke($ende);
        T::same(null, $fassung($art, $id), 'die Fassung ist weg');
        $a->druecke('Speichern', ['meta[meta_title]' => 'English title']);
        T::check(!str_contains($meta($id), 'English title') && str_contains($a->html, 'veröffentlicht oder verworfen'), 'fragt, statt sofort zu veröffentlichen', mb_substr($a->text(), 0, 300));
        T::same('English title', $a->wert('meta[meta_title]'), 'Eingabe steht noch');
        $a->druecke('Trotzdem speichern');
        T::check(str_contains($meta($id), 'English title'), 'bestätigt gespeichert');
    }
    $id = $neu($art);
    $a = $oeffne("{$art}/en", $id, $anna);
    $oeffne($art, $id, $bernd)->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
    $a->druecke('Speichern', ['meta[meta_title]' => 'English title']);
    T::same([true, false], [str_contains($fassung($art, $id)['seo_en'] ?? '', 'English title'), str_contains($meta($id), 'English title')], 'neue Fassung: Die Angaben gehen ohne Frage hinein');
});

$je('Vergebener Slug in der Arbeitsfassung', ['post', 'page', 'content_entry'], static function (string $art) use ($neu, $anna, $oeffne, $fassung, $pdo): void {
    $id = $neu($art);
    $oeffne($art, $id, $anna)->druecke('Als Arbeitsfassung speichern', ['slug' => "bald-vergeben-{$id}"]);
    $neu($art, ['slug' => "bald-vergeben-{$id}"]);
    $f = $oeffne("{$art}/en", $id, $anna)->druecke('Speichern', ['meta[meta_title]' => 'English title']);
    T::check(str_contains($f->html, 'Der Fehler liegt in der Arbeitsfassung im Editor des Inhalts'), 'die Meldung sagt, wo der Fehler liegt', mb_substr(strip_tags($f->html), 0, 600));
    T::check(str_contains($f->html, 'Deutsche Fassung bearbeiten') && $f->wert('meta[meta_title]') === 'English title', 'Weg dorthin, Eingabe bleibt');
});

$je('Sprachfassung gelöscht', ['post/fr', 'download/fr', 'kb_entry/en'], static function (string $art) use ($neu, $anna, $bernd, $oeffne, $zeile, $fassung, $pdo, $wo): void {
    foreach ([['Aktualisieren', false], ['Als Arbeitsfassung speichern', false], ['Arbeitsfassung speichern', true], ['Änderungen veröffentlichen', true]] as [$knopf, $mitFassung]) {
        $id = $neu($art);
        $a = $oeffne($art, $id, $anna);
        if ($mitFassung) {
            $a->druecke('Als Arbeitsfassung speichern', ['title' => 'Halb fertig']);
        }
        $oeffne($art, $id, $bernd);
        $dokument = \Dom\HTMLDocument::createFromString($oeffne($art, $id, $bernd)->html, LIBXML_NOERROR);
        // Auch die Notizkarte hat Formulare zum Löschen; gemeint ist das der Sprachfassung.
        $loeschen = $dokument->querySelectorAll('form:not([data-note-form]):has(input[value="delete"])');
        T::same(1, $loeschen->length, 'Löschen wird angeboten');
        $formular = $loeschen->item(0);
        $post = [];
        foreach ($formular->querySelectorAll('input[name]') as $feld) {
            $post[(string) $feld->getAttribute('name')] = (string) $feld->getAttribute('value');
        }
        Fenster::$site->request('/admin/translations', $bernd, $post);
        T::same([[], null], [$zeile($art, $id), $fassung($art, $id)], 'Bernd hat gelöscht');

        $a->druecke($knopf, ['title' => 'Ganz halb fertig']);
        T::check(str_contains($a->html, 'Diese Sprachfassung wurde inzwischen gelöscht') && $zeile($art, $id) === [], "{$knopf}: Meldung nennt das Löschen, nichts gespeichert", mb_substr($a->text(), 0, 300));
        T::same(['Ganz halb fertig', 'draft'], [$a->wert('title'), $a->wert('status')], "{$knopf}: Eingaben stehen noch, Status „Entwurf“");
        $a->druecke('Speichern');
        T::same(['Ganz halb fertig', 'draft'], [$zeile($art, $id)['title'] ?? null, $zeile($art, $id)['status'] ?? null], "{$knopf}: das nächste Speichern legt sie als Entwurf neu an");
    }
});

$je('Frühere Version über die Arbeitsfassung', ['post/fr', 'download/fr', 'kb_entry/en'], static function (string $art) use ($neu, $anna, $oeffne, $zeile, $fassung, $pdo, $tabellen, $site): void {
    [$typ] = explode('/', $art);
    $veraltet = static fn (Fenster $f): bool => str_contains($f->html, 'Der deutsche Text wurde nach dieser Übersetzung geändert');
    $laden = static function (Fenster $f, int $stelle): Fenster {
        $versionen = array_values(array_filter($f->knoepfe, static fn (array $knopf): bool => str_starts_with($knopf['wert'], 'draft_revision:')));

        return $f->druecke($versionen[$stelle]['text'] ?? '-');
    };
    $id = $neu($art);
    $f = $oeffne($art, $id, $anna)->druecke('Aktualisieren', ['title' => 'Erste']);
    $pdo->exec("UPDATE cms_{$tabellen[$typ]} SET title = 'Neuer deutscher Titel' WHERE id = {$id}");
    $f = $oeffne($art, $id, $anna);
    T::check($veraltet($f), 'nach der Änderung am deutschen Text veraltet');
    $f->druecke('Aktualisieren', ['title' => 'Zweite']);
    T::check(!$veraltet($f), 'neu gespeichert: aktuell');
    $laden($f, 0);
    T::same('Erste', $fassung($art, $id)['title'] ?? null, 'alte Version liegt in der Fassung');
    T::check(str_contains($f->text(), 'älteren deutschen Text'), 'Hinweis vor dem Veröffentlichen');
    $f->druecke('Änderungen veröffentlichen');
    T::check($zeile($art, $id)['title'] === 'Erste' && $veraltet($f), 'veröffentlicht und weiter veraltet');
    $liste = $site->request("/admin/translations?type={$typ}&status=outdated", $anna)['body'];
    T::check(str_contains($liste, 'Neuer deutscher Titel'), 'steht in der Liste der veralteten');
    $f->druecke('Aktualisieren', ['excerpt' => 'Geprüft']);
    T::check(!$veraltet($f), 'erneut gespeichert: aktuell');

    $id = $neu($art);
    $f = $oeffne($art, $id, $anna)->druecke('Aktualisieren', ['title' => 'Erste']);
    $f->druecke('Aktualisieren', ['title' => 'Zweite']);
    $laden($f, 0);
    T::check(!str_contains($f->text(), 'älteren deutschen Text'), 'Version zum heutigen Text: kein Hinweis');
    $f->druecke('Änderungen veröffentlichen');
    T::check($zeile($art, $id)['title'] === 'Erste' && !$veraltet($f), 'und danach aktuell');
});

$je('Alte Version geladen und Text wieder wie veröffentlicht', ['post/fr', 'page/fr', 'content_entry/fr', 'download/fr', 'kb_entry/en'], static function (string $art) use ($neu, $anna, $oeffne, $zeile, $fassung, $pdo, $tabellen): void {
    [$typ] = explode('/', $art);
    $veraltet = static fn (Fenster $f): bool => str_contains($f->html, 'Der deutsche Text wurde nach dieser Übersetzung geändert');
    $laden = static fn (Fenster $f): Fenster => $f->druecke(array_values(array_filter($f->knoepfe, static fn (array $knopf): bool => str_starts_with($knopf['wert'], 'draft_revision:')))[0]['text'] ?? '-');
    foreach (['Arbeitsfassung speichern', 'Änderungen veröffentlichen'] as $knopf) {
        $id = $neu($art);
        $oeffne($art, $id, $anna)->druecke('Aktualisieren', ['title' => 'Erste']);
        $pdo->exec("UPDATE cms_{$tabellen[$typ]} SET title = 'Neuer deutscher Titel' WHERE id = {$id}");
        $f = $oeffne($art, $id, $anna)->druecke('Aktualisieren', ['title' => 'Zweite']);
        $davor = $zeile($art, $id);
        $laden($f)->druecke($knopf, ['title' => 'Zweite']);
        T::same([$davor, null, false], [$zeile($art, $id), $fassung($art, $id), $veraltet($f)], "{$knopf}: keine Arbeitsfassung übrig, die Übersetzung bleibt aktuell");
        $laden($f)->druecke('Arbeitsfassung speichern', ['title' => 'Dritte']);
        T::check(str_contains($f->text(), 'älteren deutschen Text'), 'mit anderem Text bleibt der Hinweis');
        $f->druecke('Änderungen veröffentlichen', ['title' => 'Zweite', 'status' => 'draft']);
        T::same(['draft', 'Zweite', null, false], [$zeile($art, $id)['status'], $zeile($art, $id)['title'], $fassung($art, $id), $veraltet($f)], 'nur der Status geändert: weiter aktuell');
    }
});

$je('Englische Fassung geleert, während ihr SEO-Fenster offen ist', ['post', 'page', 'content_entry'], static function (string $art) use ($neu, $anna, $oeffne, $zeile, $tabellen, $pdo): void {
    foreach ([false, true] as $mitFassung) {
        $id = $neu($art);
        if ($mitFassung) {
            $oeffne($art, $id, $anna)->druecke('Als Arbeitsfassung speichern', ['title' => 'Fassung']);
        }
        $f = $oeffne("{$art}/en", $id, $anna);
        $pdo->exec("UPDATE cms_{$tabellen[$art]} SET title_en = '', slug_en = '', content_en = '' WHERE id = {$id}");
        $pdo->exec("DELETE FROM cms_content_translations WHERE entity_type = '{$art}' AND locale = 'en' AND entity_id = {$id}");
        for ($versuch = 1; $versuch <= 2; $versuch++) {
            $f->druecke(str_contains($f->html, 'Trotzdem speichern') ? 'Trotzdem speichern' : 'Speichern', $versuch === 1 ? ['meta[meta_title]' => 'Getippter Titel', 'meta[og_title]' => 'Getippt für soziale Netzwerke'] : []);
            T::same([200, false, 'Getippter Titel', 'Getippt für soziale Netzwerke'], [$f->status, $f->erledigt, $f->wert('meta[meta_title]'), $f->wert('meta[og_title]')], "Versuch {$versuch}: Eingaben stehen noch");
        }
        T::check(str_contains(strip_tags($f->html), 'Es gibt noch keine englische Fassung.'), 'die Meldung nennt den Grund', mb_substr($f->text(), 0, 300));
        $pdo->exec("UPDATE cms_{$tabellen[$art]} SET title_en = 'Back again', slug_en = 'back-{$id}' WHERE id = {$id}");
        for ($schritt = 1; $schritt <= 3 && !$f->erledigt; $schritt++) {
            $f->druecke(str_contains($f->html, 'Trotzdem speichern') ? 'Trotzdem speichern' : 'Speichern');
        }
        T::check($f->erledigt && $f->wert('meta[meta_title]') === 'Getippter Titel', 'mit wieder vorhandener Fassung lässt es sich speichern', mb_substr($f->text(), 0, 300));
    }
    T::same(303, Fenster::$site->request('/admin/translations?action=edit&type=' . $art . '&locale=en&id=' . $neu($art, ['title_en' => '', 'slug_en' => '', 'content_en' => '']), $anna)['status'], 'ohne Eingaben führt der Link weiter zur Übersicht');
});

T::run('SEO-Angaben einer Sprachfassung auf der Website: Einträge', static function () use ($neu, $site, $zeile, $oeffne, $anna): void {
    $id = $neu('content_entry/fr', ['meta_json' => json_encode(['meta_title' => 'Titre SEO', 'meta_description' => 'Description SEO', 'og_title' => 'Titre OG', 'og_description' => 'Description OG', 'og_image' => '/uploads/og.png', 'twitter_title' => 'Titre X', 'twitter_description' => 'Description X', 'canonical_url' => 'https://example.test/seo'])]);
    preg_match('/href="([^"]+)"[^>]*>Ansehen</', $oeffne('content_entry/fr', $id, $anna)->html, $treffer);
    $adresse = (string) parse_url($treffer[1] ?? '', PHP_URL_PATH);
    $kopf = explode('</head>', $site->request($adresse)['body'])[0];
    foreach (['<title>Titre SEO', 'content="Description SEO"', 'content="Titre OG"', 'content="Description OG"', '/uploads/og.png"', 'content="Titre X"', 'content="Description X"', 'href="https://example.test/seo"'] as $text) {
        T::check(str_contains($kopf, $text), 'im Kopf steht ' . $text, $adresse . ' ' . implode(' ', preg_match_all('/<title>.*?<\/title>|<meta[^>]*>|<link[^>]*canonical[^>]*>/s', $kopf, $treffer) ? $treffer[0] : []));
    }
    $deutsch = explode('</head>', $site->request('/notizen/' . $zeile('content_entry', $id)['slug'])['body'])[0];
    T::check(str_contains($deutsch, 'Netz') && !str_contains($deutsch, 'Titre'), 'die deutsche Fassung zeigt sie nicht');
});
