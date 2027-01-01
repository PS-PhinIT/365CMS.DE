<?php
/** Teil von download-github: „Jetzt abgleichen“, Bericht, Rückfragen, Sammelaktionen, Einstellungen und Löschen (T453-47, T453-60). */

declare(strict_types=1);

T::run('T453-60 Neue Ordner und gemeldete Änderungen', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $stand = ['alt/README.md' => "# Alt\n\nErster Stand."];
    $verwaltung->github('anna/neues', $stand);
    $quelle = $verwaltung->verbinden($verwaltung->kategorie('Neues'), 'https://github.com/anna/neues', ['updates' => 'report']);
    $alt = $verwaltung->anlegen($quelle, ['alt'])['alt'];
    $verwaltung->github('anna/neues', $stand = ['alt/README.md' => "# Alt\n\nZweiter Stand.", 'neu/x' => '1', 'auch/x' => '2'], '2027-01-01T08:00:00Z');
    $bericht = $verwaltung->abgleich($quelle);
    T::check(str_contains($admin->adresse, 'run=') && str_contains($bericht, 'Der Abgleich ist fertig.') && str_contains($bericht, 'Neu bei GitHub 2') && str_contains($bericht, 'Gemeldete Änderungen 1') && str_contains($bericht, 'Kurzbeschreibung'), 'Bericht nennt Neues und gemeldete Felder', $bericht);
    T::same(['alt' => $alt], $verwaltung->eintraege($quelle), 'nur gemeldet, nichts angelegt');
    T::same('Erster Stand.', $verwaltung->eintrag($alt)['summary'], 'Änderung nur gemeldet');
    $verwaltung->abgleich($quelle);
    $verwaltung->detail($quelle);
    T::check(str_contains($admin->text('//section[@aria-labelledby="dsOpen"]'), 'alt'), 'Meldung bleibt beim nächsten Abgleich offen');
    $admin->sende('source_sync', [], '', './/input[@name="accepting"]');
    T::check(str_contains($admin->meldung(), 'mindestens eine Änderung') && $verwaltung->eintrag($alt)['summary'] === 'Erster Stand.', 'ohne Haken wird nichts übernommen', $admin->meldung());
    $feld = $admin->alle('//section[@aria-labelledby="dsOpen"]//input[starts-with(@name, "accept[")]')[0];
    $admin->sende('source_sync', [$feld->getAttribute('name') => $feld->getAttribute('value')], '', './/input[@name="accepting"]');
    T::same('Zweiter Stand.', $verwaltung->eintrag($alt)['summary'], '„Übernehmen“ schreibt die Änderung');
    $verwaltung->detail($quelle);
    T::same([], $admin->alle('//section[@aria-labelledby="dsOpen"]'), 'danach ist nichts mehr offen');

    T::check(str_contains($verwaltung->sammel($quelle, 'ignore', ['auch']), 'nicht mehr gemeldet'), '„Nicht mehr melden“', $admin->meldung());
    $verwaltung->github('anna/neues', $stand + ['auch/y' => '3'], '2027-01-01T09:00:00Z');
    $verwaltung->abgleich($quelle);
    T::same(['alt' => 'linked', 'auch' => 'ignored', 'neu' => 'new'], $verwaltung->zustaende($quelle), 'bleibt still');
    // Ein laufender Abgleich hält die Sperre
    $sperre = fopen($verwaltung->site->dir . '/cache/locks/download-sources.lock', 'c');
    flock($sperre, LOCK_EX);
    $verwaltung->sammel($quelle, 'offer', ['auch']);
    T::same([true, 'ignored'], [str_contains($admin->html, 'Gerade läuft schon ein Abgleich'), $verwaltung->zustaende($quelle)['auch']], 'während eines Laufs: Die Meldung nennt den Grund, nichts ändert sich', $admin->meldung());
    fclose($sperre);
    $verwaltung->sammel($quelle, 'offer', ['auch']);
    T::same('new', $verwaltung->zustaende($quelle)['auch'], '„Wieder anbieten“');
    $verwaltung->sammel($quelle, 'archive', ['neu']);
    $admin->sende('source_items', [], '', '@data-bulk-confirm');
    T::check(str_contains($admin->html, 'Das geht nur, wenn das Ziel bei GitHub fehlt.'), 'unpassende Sammelaktion nennt den Grund');
    $verwaltung->sammel($quelle, 'select', ['neu', 'auch']);
    T::check(str_contains($admin->adresse, 'step=preview') && count($admin->alle('//fieldset[input[contains(@name, "[path]")]]')) === 2, 'Neues auswählen führt zur Vorschau', $admin->adresse);
    $admin->sende('source_preview', [], 'create');
    T::same(3, count($verwaltung->eintraege($quelle)), 'daraus angelegt');

    // Von selbst anlegen: höchstens 20 je Lauf
    $verwaltung->detail($quelle);
    $admin->sende('source_settings', ['new_entries' => 'publish', 'sync_interval' => 'daily', 'confirmed' => null]);
    T::check(str_contains($admin->meldung(), 'Bitte bestätige den Hinweis') && $verwaltung->wert('SELECT sync_interval FROM cms_downloads_sources WHERE id = ?', [$quelle]) === 'off', 'T453-60, D45-84: Warnung vor dem Einschalten', $admin->meldung());
    $admin->sende('source_settings', ['new_entries' => 'publish', 'sync_interval' => 'daily', 'confirmed' => '1']);
    T::same('daily', $verwaltung->wert('SELECT sync_interval FROM cms_downloads_sources WHERE id = ?', [$quelle]), 'mit Bestätigung eingeschaltet', $admin->meldung());
    $admin->sende('source_settings', ['access_level' => 'public']);
    T::check(str_contains($admin->meldung(), 'gespeichert'), 'weitere Änderungen ohne neue Bestätigung', $admin->meldung());
    $viele = $stand;
    for ($i = 1; $i <= 25; $i++) {
        $viele[sprintf('v%02d/x', $i)] = (string) $i;
    }
    $verwaltung->github('anna/neues', $viele, '2027-01-01T10:00:00Z');
    $bericht = $verwaltung->abgleich($quelle);
    T::same([23, true], [count($verwaltung->eintraege($quelle)), str_contains($bericht, 'Weitere neue Ziele für die nächsten Läufe: 5.')], 'höchstens 20 je Abgleich, Rest genannt');
    $pdo = $verwaltung->pdo;
    $pdo->exec('UPDATE cms_downloads_sources SET publish_confirmed_by = (SELECT id FROM cms_users WHERE username = \'dora\') WHERE id = ' . $quelle);
    $verwaltung->site->grant('editor', 'manage_downloads', false);
    $verwaltung->abgleich($quelle);
    $entwuerfe = (int) $verwaltung->wert("SELECT COUNT(*) FROM cms_downloads_source_items s INNER JOIN cms_downloads_items i ON i.id = s.download_id WHERE s.source_id = ? AND s.path LIKE 'v%' AND i.status = 'draft'", [$quelle]);
    $verwaltung->detail($quelle);
    T::same([5, true], [$entwuerfe, str_contains($admin->html, 'entstehen zurzeit nur als Entwurf')], 'Konto ohne Recht: nur Entwürfe, Hinweis an der Verbindung');
    $verwaltung->site->grant('editor', 'manage_downloads');
});

T::run('Rückfrage, archivieren, behalten und zurückholen', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $stand = [];
    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $name) {
        $stand[$name . '/x'] = $name;
    }
    $verwaltung->github('anna/fehlt', $stand);
    $quelle = $verwaltung->verbinden($verwaltung->kategorie('Fehlt'), 'https://github.com/anna/fehlt');
    $admin->sende('source_select', ['paths[]' => ['a', 'b', 'c', 'd', 'e', 'f']], 'next');
    $admin->sende('source_preview', ['status' => 'published'], 'create');
    $ids = $verwaltung->eintraege($quelle);
    T::same(6, count($ids), 'sechs Einträge');

    $verwaltung->github('anna/fehlt', ['a/x' => 'a'], '2027-01-01T08:00:00Z');
    $verwaltung->abgleich($quelle);
    $verwaltung->stunden(13);
    $verwaltung->abgleich($quelle);
    $verwaltung->detail($quelle);
    T::check(str_contains($admin->text('//section[@aria-labelledby="dsQuestion"]'), '5 Einträge fehlen auf GitHub') && $verwaltung->eintrag((int) $ids['b'])['status'] === 'published', 'viele fehlen: Rückfrage statt Archivieren', $admin->text('//*[@id="cms-main"]'));
    $admin->sende('source_answer', [], '', './/input[@name="answer" and @value="archive"]');
    T::same([['archived', 'published'], true], [[$verwaltung->eintrag((int) $ids['b'])['status'], $verwaltung->eintrag((int) $ids['a'])['status']], str_contains($admin->meldung(), '5 Downloads sind archiviert')], '„Jetzt archivieren“ als Antwort', $admin->meldung());

    $verwaltung->github('anna/fehlt', ['a/x' => 'a', 'b/x' => 'b', 'c/x' => 'c'], '2027-01-01T09:00:00Z');
    $verwaltung->abgleich($quelle);
    $verwaltung->sammel($quelle, 'republish', ['b']);
    T::same(['published', 'linked'], [$verwaltung->eintrag((int) $ids['b'])['status'], $verwaltung->zustaende($quelle)['b']], '„Wieder veröffentlichen“ oder der Abgleich holt zurück');

    // Ein einzelner fehlender Eintrag: Sammelaktion mit Rückfrage, ohne zwei Läufe abzuwarten
    $verwaltung->github('anna/fehlt', ['a/x' => 'a', 'c/x' => 'c'], '2027-01-01T10:00:00Z');
    $verwaltung->abgleich($quelle);
    $verwaltung->sammel($quelle, 'archive', ['b']);
    T::check($admin->alle('//form[@data-bulk-confirm]') !== [] && str_contains($admin->html, 'Einen Download archivieren?') && $verwaltung->eintrag((int) $ids['b'])['status'] === 'published', 'Rückfrage vor dem Archivieren');
    $admin->sende('source_items', [], '', '@data-bulk-confirm');
    T::same('archived', $verwaltung->eintrag((int) $ids['b'])['status'], 'danach archiviert', $admin->meldung());

    $verwaltung->sammel($quelle, 'detach', ['a']);
    T::same('detached', $verwaltung->zustaende($quelle)['a'], '„Nicht mehr abgleichen“');
    $verwaltung->sammel($quelle, 'attach', ['a']);
    T::same('linked', $verwaltung->zustaende($quelle)['a'], '„Wieder abgleichen“');

    // Entfernt: Papierkorb leeren merkt das Ziel, „Wieder anbieten“ nimmt es zurück
    $admin->oeffne('/admin/downloads');
    foreach (['trash', 'delete'] as $schritt) {
        $admin->oeffne('/admin/downloads' . ($schritt === 'delete' ? '?status=trash' : ''));
        $admin->sende('bulk', ['ids[]' => [(string) $ids['a']], 'bulk_action' => $schritt, 'confirm_delete' => '1']);
    }
    T::same([[], 'removed'], [$verwaltung->eintrag((int) $ids['a']), $verwaltung->zustaende($quelle)['a'] ?? ''], 'gelöschter Eintrag steht als „Von dir entfernt“', $admin->meldung());
    $verwaltung->auswahl($quelle);
    T::check(str_contains($admin->text('//li[.//input[@value="a"]]'), 'Von dir entfernt'), 'auch in der Auswahl zu sehen');
    $verwaltung->sammel($quelle, 'offer', ['a']);
    T::same('new', $verwaltung->zustaende($quelle)['a'], '„Wieder anbieten“');
});

T::run('Branch, Ordner, anhalten und fortsetzen', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $verwaltung->github('anna/zweige', ['tools/a/x' => '1']);
    $verwaltung->hub->commit('anna/zweige', 'alt', ['tools/a/x' => '1']);
    $verwaltung->hub->einrichten($verwaltung->site);
    $quelle = $verwaltung->verbinden($verwaltung->kategorie('Zweige'), 'https://github.com/anna/zweige/tree/alt/tools');
    T::same(['alt', 'tools'], array_values($verwaltung->zeilen('SELECT ref_name, sub_path FROM cms_downloads_sources WHERE id = ?', [$quelle])[0]), 'Branch und Ordner aus der Adresse');
    $admin->sende('source_select', ['paths[]' => ['tools/a']], 'next');
    $admin->sende('source_preview', ['status' => 'published'], 'create');
    T::same(['tools/a'], array_keys($verwaltung->eintraege($quelle)), 'angelegt ab dem Ordner der Adresse');
    $verwaltung->hub->branchLoeschen('anna/zweige', 'alt');
    $verwaltung->hub->einrichten($verwaltung->site);
    $verwaltung->abgleich($quelle);
    $verwaltung->detail($quelle);
    T::check(str_contains($admin->text('//section[@aria-labelledby="dsQuestion"]'), 'Den Branch gibt es bei GitHub nicht mehr'), 'fehlender Branch fragt nach', $admin->text('//*[@id="cms-main"]'));
    $admin->sende('source_answer', ['branch' => 'gibtsnicht']);
    T::check($verwaltung->wert('SELECT status FROM cms_downloads_sources WHERE id = ?', [$quelle]) === 'question', 'falsche Antwort ändert nichts', $admin->meldung());
    $admin->sende('source_answer', ['branch' => 'main']);
    T::same(['main', 'active'], array_values($verwaltung->zeilen('SELECT ref_name, status FROM cms_downloads_sources WHERE id = ?', [$quelle])[0]), 'neuer Branch als Antwort', $admin->meldung());
    $admin->sende('source_pause');
    T::check($admin->alle('//form[.//input[@value="source_sync"]]') === [] && $verwaltung->wert('SELECT status FROM cms_downloads_sources WHERE id = ?', [$quelle]) === 'paused', 'angehalten, kein Abgleich möglich');
    $admin->sende('source_resume');
    T::same('active', $verwaltung->wert('SELECT status FROM cms_downloads_sources WHERE id = ?', [$quelle]), 'fortgesetzt');
});

T::run('T453-47 Kategorie und Verbindung löschen, neu verbinden', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $verwaltung->github('anna/wieder', ['a/x' => '1', 'b/x' => '2']);
    $kategorie = $verwaltung->kategorie('Wieder');
    $quelle = $verwaltung->verbinden($kategorie, 'https://github.com/anna/wieder');
    $ids = $verwaltung->anlegen($quelle, ['a', 'b']);
    $admin->oeffne('/admin/downloads?tab=categories');
    $bei = './/input[@name="category_id" and @value="' . $kategorie . '"]';
    $form = $admin->alle('//form[.//input[@value="delete_category"] and ' . $bei . ']')[0];
    T::same(false, $form->hasAttribute('data-confirm-title'), 'Kategorie mit Verbindung: der Server fragt nach');
    $admin->sende('delete_category', [], '', $bei);
    T::check(str_contains($admin->html, 'eine GitHub-Verbindung verknüpft') && (int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_terms WHERE id = ?', [$kategorie]) === 1, 'Rückfrage nennt die Zahl der Verbindungen');
    $admin->sende(str_contains($admin->html, 'value="bulk_categories"') ? 'bulk_categories' : 'delete_category', [], '', '@data-bulk-confirm');
    T::same([0, 'paused', 2], [(int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_terms WHERE id = ?', [$kategorie]), $verwaltung->wert('SELECT status FROM cms_downloads_sources WHERE id = ?', [$quelle]), count($verwaltung->eintraege($quelle))], 'Kategorie weg, Verbindung ruht, Einträge bleiben', $admin->meldung());
    $verwaltung->detail($quelle);
    T::check(str_contains($admin->html, 'Die Kategorie dieser Verbindung wurde gelöscht.'), 'Verbindung erklärt das');
    $neu = $verwaltung->kategorie('Wieder zwei');
    $verwaltung->detail($quelle);
    $admin->sende('source_settings', ['category_id' => (string) $neu]);
    $verwaltung->wert('SELECT status FROM cms_downloads_sources WHERE id = ?', [$quelle]) === 'paused' && $admin->sende('source_resume');
    T::same('active', $verwaltung->wert('SELECT status FROM cms_downloads_sources WHERE id = ?', [$quelle]), 'mit neuer Kategorie geht es weiter', $admin->meldung());

    $verwaltung->detail($quelle);
    $admin->sende('source_delete');
    T::check(str_contains($admin->meldung(), 'Bitte bestätige') && (int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_sources WHERE id = ?', [$quelle]) === 1, 'Löschen nur mit Haken', $admin->meldung());
    $admin->sende('source_delete', ['confirmed' => '1']);
    T::same([0, 2], [(int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_sources WHERE id = ?', [$quelle]), (int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_items WHERE id IN (?, ?)', array_values($ids))], 'Verbindung weg, Einträge bleiben');
    $verwaltung->editor((int) $ids['a']);
    T::check(str_contains($admin->html, 'Die Verbindung gibt es nicht mehr.'), 'Editor sagt es');
    $wieder = $verwaltung->verbinden($neu, 'https://github.com/anna/wieder');
    $admin->sende('source_select', ['paths[]' => ['a', 'b']], 'next');
    $admin->sende('source_preview', ['rows[0][action]' => 'connect', 'rows[1][action]' => 'connect'], 'create');
    T::same($ids, $verwaltung->eintraege($wieder), 'T453-47: neue Verbindung übernimmt beide ohne Dopplung');
});
