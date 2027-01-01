<?php
/** Teil von download-github: Verbinden, Auswahl, Vorschau, Anlegen und Zugangsschlüssel (T453-30 bis T453-32, T453-46). */

declare(strict_types=1);

T::run('Verbinden über die Kategorie', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $kategorie = $verwaltung->kategorie('Werkzeuge & Co');
    $knopf = $admin->alle('//a[contains(normalize-space(.), "Mit GitHub verbinden")]');
    T::same([1, 'Mit GitHub verbinden: Werkzeuge & Co'], [count($knopf), trim((string) preg_replace('/\s+/', ' ', $knopf[0]?->textContent ?? ''))], 'Knopf an der Kategorie nennt sie auch Screenreadern');
    T::same(200, $admin->oeffne($knopf[0]->getAttribute('href')), 'Formular öffnet sich');
    T::same((string) $kategorie, $admin->alle('//select[@name="category_id"]/option[@selected]')[0]->getAttribute('value'), 'Kategorie vorgewählt');
    T::check(str_contains($admin->html, 'Jeder mit Schreibrecht in diesem Repository kann dann ohne Prüfung') && str_contains($admin->html, 'Öffentlich heißt nicht frei nutzbar.'), 'Warnung und Lizenzhinweis stehen da');
    T::same('', $admin->alle('//select[@name="category_id"]')[0]->hasAttribute('required') ? '' : 'nicht Pflicht', 'Kategorie ist Pflicht');

    $admin->sende('source_connect', ['address' => 'https://example.org/anna/x']);
    T::check($admin->meldung() !== '' && str_contains($admin->html, 'value="https://example.org/anna/x"'), 'falsche Adresse: Meldung, Eingabe bleibt', $admin->meldung());
    $verwaltung->github('anna/privat', ['a/x' => '1'], felder: ['private' => true, 'visibility' => 'private']);
    $admin->sende('source_connect', ['address' => 'https://github.com/anna/privat']);
    T::same(0, (int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_sources'), 'privates Repository abgelehnt');
    $verwaltung->github('anna/erstes', ['a/x' => '1', 'b/y' => '2']);
    $admin->sende('source_connect', ['address' => 'https://github.com/anna/erstes', 'sync_interval' => 'daily']);
    T::check(str_contains($admin->meldung(), 'Bitte bestätige den Hinweis') && (int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_sources') === 0, 'T453-60, D45-84: automatischer Abgleich nur nach der Warnung', $admin->meldung());
    T::same('daily', $admin->alle('//select[@name="sync_interval"]/option[@selected]')[0]->getAttribute('value'), 'Auswahl bleibt stehen');
    $admin->sende('source_connect', ['address' => 'https://github.com/anna/erstes', 'sync_interval' => 'off']);
    $quelle = (int) $verwaltung->wert('SELECT id FROM cms_downloads_sources');
    T::check($quelle > 0 && str_contains($admin->adresse, 'step=select'), 'verbunden, weiter zur Auswahl', $admin->meldung());
    $admin->oeffne(Verwaltung::TAB . '&action=connect&category=' . $kategorie);
    $admin->sende('source_connect', ['address' => 'https://github.com/Anna/Erstes/']);
    T::check(str_contains($admin->meldung(), 'schon verbunden') && (int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_sources') === 1, 'T453-46: dieselbe Adresse nur einmal', $admin->meldung());

    $admin->oeffne(Verwaltung::TAB);
    T::check(str_contains($admin->text('//table'), 'anna/erstes') && str_contains($admin->text('//table'), 'Werkzeuge & Co'), 'Übersicht zeigt Verbindung und Kategorie');
    $admin->oeffne('/admin/downloads?tab=categories');
    T::check($admin->alle('//a[contains(@href, "tab=connections") and contains(@href, "category=' . $kategorie . '") and normalize-space(.)="Eine Verbindung"]') !== [], 'Kategorie nennt ihre Verbindung');

    $verwaltung->hub->protokoll($verwaltung->site);
    $admin->oeffne(Verwaltung::TAB);
    $verwaltung->detail($quelle);
    $admin->oeffne('/admin/downloads?tab=categories');
    T::same([], $verwaltung->hub->protokoll($verwaltung->site), 'S454-08: Ansehen fragt GitHub nicht ab');
});

T::run('T453-30 Auswahl über mehrere Ordner', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $dateien = ['skripte/eins.ps1' => '1', 'skripte/zwei.txt' => '2', 'skripte/tief/eins.zip' => '3', 'programme/drei.exe' => '4'];
    for ($i = 1; $i <= 205; $i++) {
        $dateien[sprintf('viele/datei%03d.txt', $i)] = (string) $i;
    }
    $verwaltung->github('anna/auswahl', $dateien);
    $quelle = $verwaltung->verbinden($verwaltung->kategorie('Auswahl'), 'https://github.com/anna/auswahl');
    $stand = static fn (): string => $admin->text('//*[@data-dl-select-count]');
    T::same('0 von höchstens 200 ausgewählt', $stand(), 'Zahl der Auswahl');
    T::same('status', $admin->alle('//*[@data-dl-select-count]')[0]->getAttribute('role'), 'Zahl wird vorgelesen');
    $admin->sende('source_select', ['paths[]' => ['programme']], 'go=skripte');
    T::same(['1 von höchstens 200 ausgewählt', 'Ordner „skripte“'], [$stand(), $admin->text('//*[@id="dlFolder"]')], 'Ordner geöffnet, Haken bleibt');
    T::check(str_ends_with($admin->alle('//form[@data-dl-select]')[0]->getAttribute('action'), '#dlFolder') && $admin->alle('//*[@id="dlFolder"]')[0]->getAttribute('tabindex') === '-1', 'Fokus geht wie im Katalog zur Überschrift des Ordners');
    $admin->sende('source_select', ['paths[]' => ['skripte/eins.ps1', 'skripte/zwei.txt']], 'go=skripte/tief');
    $admin->sende('source_select', ['paths[]' => ['skripte/tief/eins.zip']], 'go=');
    T::same(['4 von höchstens 200 ausgewählt', ['programme']], [$stand(), $verwaltung->gewaehlt()], 'Auswahl über drei Ordner');
    $admin->sende('source_select', ['q' => 'eins'], 'filter');
    T::same([['skripte/eins.ps1', 'skripte/tief/eins.zip'], '4 von höchstens 200 ausgewählt'], [$verwaltung->gewaehlt(), $stand()], 'Suche findet im ganzen Ordner und zeigt die Haken');
    $admin->sende('source_select', ['q' => 'nichts da'], 'filter');
    T::check(str_contains($admin->text('//form[@data-dl-select]'), 'Nichts gefunden.') && str_starts_with($stand(), '4 '), 'leere Suche behält die Auswahl');
    $verwaltung->auswahl($quelle, 'skripte');
    $admin->sende('source_select', ['ext' => 'ps1'], 'filter');
    T::same(['skripte/tief', 'skripte/eins.ps1'], array_map(static fn (DOMElement $feld): string => $feld->getAttribute('value'), $admin->alle('//input[@name="shown[]"]')), 'Filter nach Endung, Ordner bleiben');
    $admin->sende('source_select', ['paths[]' => null], 'filter');
    T::same('3 von höchstens 200 ausgewählt', $stand(), 'nur gezeigte Haken lassen sich entfernen');

    $verwaltung->auswahl($quelle, 'viele');
    $alle = static fn (): array => array_map(static fn (DOMElement $feld): string => $feld->getAttribute('value'), $admin->alle('//input[@name="shown[]"]'));
    T::same(100, count($alle()), 'hundert je Seite');
    $admin->sende('source_select', ['paths[]' => $alle()], 'page=2');
    T::same(['103 von höchstens 200 ausgewählt', 'viele/datei101.txt'], [$stand(), $alle()[0]], 'Blättern nimmt die Haken mit');
    $admin->sende('source_select', ['paths[]' => $alle()], 'page=3');
    T::check(str_contains($admin->meldung(), 'höchstens 200') && $stand() === '103 von höchstens 200 ausgewählt', 'mehr als 200 abgelehnt, bisherige Auswahl bleibt', $admin->meldung());
    $admin->sende('source_select', [], 'clear');
    T::same('0 von höchstens 200 ausgewählt', $stand(), 'Auswahl geleert');
    $admin->sende('source_select', [], 'next');
    T::check(str_contains($admin->meldung(), 'Bitte wähle zuerst'), 'ohne Auswahl keine Vorschau', $admin->meldung());
});

T::run('T453-31, T453-32 Besondere Namen und Ziele', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $namen = ['mit leer.txt', 'grün.txt', 'raute#1.txt', 'frage?.txt', '100%.txt', '<script>alert(1).txt'];
    $vor = 'https://github.com/anna/namen/blob/main/';
    $lang = static fn (int $laenge): string => 'lang/' . str_repeat('a', 200) . '/' . str_pad('', $laenge - strlen($vor) - 206 - 4, 'b') . '.txt';
    $dateien = array_fill_keys($namen, 'x') + [$lang(500) => '1', $lang(501) => '2', 'ziel/x' => '3', 'verweis' => ['link' => 'ziel'], 'modul' => ['submodul' => str_repeat('b', 40)]];
    $verwaltung->github('anna/namen', $dateien);
    $quelle = $verwaltung->verbinden($verwaltung->kategorie('Namen'), 'https://github.com/anna/namen');
    T::check(!str_contains($admin->html, '<script>alert(1)') && str_contains($admin->text('//form[@data-dl-select]'), '<script>alert(1)'), 'Name mit Skript nur als Text');
    $grund = static fn (string $name): string => $admin->text('//li[contains(., "' . $name . '")]//*[starts-with(@id, "dsReason")]');
    $waehlbar = static fn (string $pfad): bool => $admin->alle('//input[@name="paths[]" and @value="' . $pfad . '"]') !== [];
    T::same([false, true, false, true], [$waehlbar('verweis'), str_contains($grund('verweis'), 'Symbolische Links'), $waehlbar('modul'), str_contains($grund('modul'), 'Submodul')], 'T453-32: Link und Submodul nicht wählbar, mit Grund');
    $admin->sende('source_select', ['paths[]' => [...$namen, 'verweis', 'modul', '../geheim', '/etc/passwd', 'gibt/es/nicht']]);
    T::same((string) count($namen), explode(' ', $admin->text('//*[@data-dl-select-count]'))[0], 'T453-32: Pfade außerhalb des Baums und gesperrte Arten zählen nicht');
    $ordner = dirname($lang(500));
    $verwaltung->auswahl($quelle, $ordner);
    T::same([true, false], [$waehlbar($lang(500)), $waehlbar($lang(501))], 'T453-31: 500 Zeichen wählbar, 501 nicht');
    T::check(str_contains($admin->text('//form[@data-dl-select]'), 'länger als 500 Zeichen'), 'Grund steht dabei');
    $admin->sende('source_select', ['paths[]' => [$lang(500)]], 'next');
    $admin->sende('source_preview', ['status' => 'published'], 'create');
    $adressen = array_column($verwaltung->zeilen('SELECT external_url FROM cms_downloads_versions v INNER JOIN cms_downloads_source_items i ON i.download_id = v.download_id WHERE i.source_id = ?', [$quelle]), 'external_url');
    sort($adressen);
    $soll = [...array_map(static fn (string $name): string => $vor . rawurlencode($name), $namen), $vor . $lang(500)];
    sort($soll);
    T::same($soll, $adressen, 'T453-31: jeder Link führt zur richtigen Datei');
    T::same(500, max(array_map('strlen', $adressen)), 'längster Link hat 500 Zeichen');

    $verwaltung->github('anna/domain', ['a/x' => '1']);
    $domain = $verwaltung->verbinden($verwaltung->kategorie('Domain'), 'https://github.com/anna/domain');
    $admin->oeffne('/admin/downloads?tab=settings');
    $admin->sende('save_settings', ['settings[external_allowed_domains]' => 'example.org']);
    $verwaltung->auswahl($domain);
    T::same([false, true], [$waehlbar('a'), str_contains($grund('a'), 'github.com fehlt in den erlaubten Zieldomains')], 'T453-32: Zieldomain fehlt, nicht wählbar');
    $admin->sende('source_select', ['paths[]' => ['a']], 'next');
    T::check(str_contains($admin->meldung(), 'Bitte wähle zuerst') && $verwaltung->eintraege($domain) === [], 'auch ein gefälschter Haken legt nichts an');
    $admin->oeffne('/admin/downloads?tab=settings');
    $admin->sende('save_settings', ['settings[external_allowed_domains]' => "example.org\ngithub.com"]);
    $verwaltung->auswahl($domain);
    T::same(true, $waehlbar('a'), 'mit github.com wieder wählbar');
    $admin->oeffne('/admin/downloads?tab=settings');
    $admin->sende('save_settings', ['settings[external_allowed_domains]' => '']);
});

T::run('T453-46 Vorschau, vorhandene Einträge und Anlegen', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $verwaltung->github('anna/doppelt', ['eins/README.md' => "# Eins\n\nErster Kurztext.", 'zwei/x' => '2', 'drei/x' => '3', 'vier/x' => '4']);
    $erste = $verwaltung->verbinden($verwaltung->kategorie('Erste'), 'https://github.com/anna/doppelt');
    $ids = $verwaltung->anlegen($erste, ['eins']);
    // Von Hand angelegter Download mit demselben Link
    $admin->oeffne('/admin/downloads?action=new');
    $admin->sende('create', ['title' => 'Von Hand', 'version' => '1', 'external_url' => 'https://github.com/anna/doppelt/tree/main/zwei']);
    $hand = (int) $verwaltung->wert("SELECT id FROM cms_downloads_items WHERE title = 'Von Hand'");
    T::same(1, (int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_versions WHERE download_id = ?', [$hand]), 'Version von Hand', $admin->meldung());

    $zweite = $verwaltung->verbinden($verwaltung->kategorie('Zweite'), 'https://github.com/anna/doppelt');
    T::check($zweite !== $erste, 'dasselbe Repository in einer zweiten Kategorie');
    $admin->sende('source_select', ['paths[]' => ['eins', 'zwei', 'drei', 'vier']], 'next');
    $zeile = static fn (string $pfad): string => '//fieldset[input[@value="' . $pfad . '" and contains(@name, "[path]")]]';
    $nummer = static fn (string $pfad): string => (string) preg_replace('/\D/', '', $admin->alle($zeile($pfad) . '/input')[0]->getAttribute('name'));
    $aktionen = static fn (string $pfad): array => array_map(static fn (DOMElement $feld): string => $feld->getAttribute('value'), $admin->alle($zeile($pfad) . '//input[contains(@name, "[action]")]'));
    T::same([['skip', 'force'], ['connect', 'skip', 'force'], []], [$aktionen('eins'), $aktionen('zwei'), $aktionen('drei')], 'vorhandene Einträge mit Wahl; was eine andere Verbindung abgleicht, bleibt dort');
    T::check(str_contains($admin->text($zeile('zwei')), 'Dazu gibt es schon einen Eintrag: Von Hand'), 'Hinweis nennt den Eintrag');
    T::check(str_contains($admin->text('//form[.//input[@value="source_preview"]]'), 'bleiben bei GitHub für alle öffentlich'), 'Hinweis zum Zugriff');
    T::same(['refresh', 'true'], [$admin->alle('//form[.//input[@value="source_preview"]]//button')[0]->getAttribute('name'), $admin->alle('//form[.//input[@value="source_preview"]]//button')[0]->getAttribute('aria-hidden')], 'Eingabetaste im Formular entfernt und legt nichts an');
    $admin->sende('source_preview', ["rows[{$nummer('drei')}][title]" => 'Mein Titel', "rows[{$nummer('drei')}][access_level]" => 'roles'], 'refresh');
    T::check(str_contains($admin->meldung(), 'mindestens eine Rolle'), 'Zugriff nach Rollen braucht eine Rolle', $admin->meldung());
    $admin->sende('source_preview', ["rows[{$nummer('drei')}][title]" => 'Mein Titel', "rows[{$nummer('drei')}][access_level]" => 'roles', 'access_roles[]' => ['member']], 'drop=vier');
    T::same([0, 'Mein Titel'], [count($admin->alle($zeile('vier'))), $admin->alle($zeile('drei') . '//input[contains(@name, "[title]")]')[0]->getAttribute('value')], '„Nicht anlegen“ behält die übrigen Eingaben');
    $admin->sende('source_preview', ["rows[{$nummer('zwei')}][action]" => 'connect', "rows[{$nummer('eins')}][action]" => 'skip'], 'create');
    T::same(['drei', 'zwei'], array_keys($verwaltung->eintraege($zweite)), 'angelegt und verbunden, übersprungen');
    T::same([$hand, 1, 1], [(int) $verwaltung->eintraege($zweite)['zwei'], (int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_source_items WHERE download_id = ?', [$ids['eins']]), (int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_source_items WHERE download_id = ?', [$hand])], 'T453-46: ein Ziel, ein Eintrag');
    $drei = $verwaltung->eintrag((int) $verwaltung->eintraege($zweite)['drei']);
    T::same(['Mein Titel', 'draft', 'roles', '["member"]'], [$drei['title'], $drei['status'], $drei['access_level'], $drei['access_roles']], 'Entwurf mit Titel und Zugriff aus der Vorschau');
    T::check(str_contains($admin->text('//*[@id="cms-main"]'), '1 übersprungen.') && str_contains($admin->text('//*[@id="cms-main"]'), 'Von Hand'), 'Ergebnis nennt Angelegtes, Verbundenes und Übersprungenes');

    // Später verbinden: „Mit vorhandenem Eintrag verbinden“ aus der Liste
    $verwaltung->github('anna/doppelt', ['eins/README.md' => "# Eins\n\nErster Kurztext.", 'zwei/x' => '2', 'drei/x' => '3', 'vier/x' => '4', 'neu/x' => '5'], '2026-12-31T12:00:00Z');
    $bericht = $verwaltung->abgleich($zweite);
    T::check(str_contains($bericht, 'Neu bei GitHub') && str_contains($bericht, 'neu'), 'neuer Ordner im Bericht');
    $admin->oeffne('/admin/downloads?action=new');
    $admin->sende('create', ['title' => 'Später verbunden', 'version' => '1', 'external_url' => 'https://example.org/spaeter.zip']);
    $spaeter = (int) $verwaltung->wert("SELECT id FROM cms_downloads_items WHERE title = 'Später verbunden'");
    $verwaltung->editor($spaeter);
    $admin->sende('save', ['summary' => 'Mein Kurztext']);
    $verwaltung->detail($zweite, '&state=new');
    $admin->oeffne($admin->alle('//a[contains(@href, "step=link")]')[0]->getAttribute('href'));
    T::same(200, $admin->oeffne($admin->adresse . '&q=' . rawurlencode('Später')), 'Suche nach dem Download');
    $admin->sende('source_link', ['download' => (string) $spaeter]);
    T::same([$spaeter, 'Mein Kurztext'], [(int) ($verwaltung->eintraege($zweite)['neu'] ?? 0), $verwaltung->eintrag($spaeter)['summary']], 'verbunden, eigener Text bleibt');
});

T::run('Anlegen in Etappen ohne JavaScript und als Auftrag', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $dateien = [];
    for ($i = 1; $i <= 24; $i++) {
        $dateien[sprintf('o%02d/README.md', $i)] = "# O\n\nText {$i}";
    }
    $verwaltung->github('anna/etappen', $dateien);
    $quelle = $verwaltung->verbinden($verwaltung->kategorie('Etappen'), 'https://github.com/anna/etappen');
    $admin->sende('source_select', ['paths[]' => array_map(static fn (int $i): string => sprintf('o%02d', $i), range(1, 24))], 'next');
    $admin->sende('source_preview', [], 'create');
    for ($runden = 0; $runden < 12 && $admin->alle('//form[.//input[@value="source_step"]]') !== []; $runden++) {
        $runden === 0 && T::check($admin->alle('//form[.//input[@value="source_cancel"]]') !== [] && preg_match('/\d+ von 24 Einträgen bearbeitet/', $admin->html) === 1, 'Stand, „Weiter“ und „Abbrechen“');
        $admin->sende('source_step');
    }
    T::check($runden > 0 && count($verwaltung->eintraege($quelle)) === 24, 'alle 24 in Etappen angelegt', $runden . ' / ' . count($verwaltung->eintraege($quelle)));

    $jar = (string) $verwaltung->site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $ohne = $verwaltung->site->request('/admin/downloads?source_job=1', $jar, ['action' => 'source_step', 'source' => $quelle, 'job_id' => 1, 'csrf_token' => 'falsch']);
    T::same([403, false], [$ohne['status'], json_decode($ohne['body'], true)['success'] ?? null], 'Auftrag ohne gültiges Token abgelehnt');
    $fremd = $verwaltung->site->request('/admin/downloads?source_job=1', $verwaltung->site->newJar(), ['action' => 'source_step', 'source' => $quelle, 'job_id' => 1]);
    T::check($fremd['status'] === 403 || in_array($fremd['status'], [302, 303], true), 'ohne Anmeldung abgelehnt', (string) $fremd['status']);
});

T::run('Ein Projekt mit Releases', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $verwaltung->github('anna/projekt', ['README.md' => "# Projekt\n\nEin Projekt."], felder: ['description' => 'Beschreibung des Projekts']);
    $verwaltung->hub->release('anna/projekt', 'v1.0', ['assets' => ['projekt-1.0.zip', 'projekt-1.0.msi']]);
    $verwaltung->hub->einrichten($verwaltung->site);
    $quelle = $verwaltung->verbinden($verwaltung->kategorie('Projekte'), 'https://github.com/anna/projekt', ['kind' => 'project']);
    T::check(str_contains($admin->adresse, 'step=preview'), 'Projekt geht gleich zur Vorschau', $admin->adresse . $admin->meldung());
    $admin->sende('source_preview', ['target' => 'release', 'project_link' => 'asset', 'pattern' => '*'], 'refresh');
    T::check(str_contains($admin->text('//*[@id="cms-main"]'), 'muss auf genau eine Datei') && $admin->alle('//button[@name="create" and @disabled]') !== [], 'Muster mit zwei Treffern sperrt das Anlegen');
    $admin->sende('source_preview', ['pattern' => '*.zip'], 'refresh');
    T::check(str_contains($admin->html, 'Neuestes Release: v1.0') && $admin->alle('//button[@name="create" and not(@disabled)]') !== [], 'eindeutiges Muster');
    $admin->sende('source_preview', ['status' => 'published'], 'create');
    $id = (int) ($verwaltung->eintraege($quelle)[''] ?? 0);
    $version = $verwaltung->zeilen('SELECT version, external_url FROM cms_downloads_versions WHERE download_id = ?', [$id])[0] ?? [];
    T::check($id > 0 && $version['version'] === '1.0' && str_contains($version['external_url'], 'projekt-1.0.zip'), 'Download zum Release', json_encode($version));
    $verwaltung->detail($quelle);
    T::check($admin->alle('//select[@name="target"]') === [] && $admin->alle('//input[@name="pattern"]') !== [], 'Ziel danach fest, Muster änderbar');
});

T::run('Ohne erkannte Lizenz', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $verwaltung->github('anna/frei', ['werk/README.md' => "# Werk\n\nEin Text."], felder: ['license' => null, 'description' => 'Kurz beschrieben']);
    $kategorie = $verwaltung->kategorie('Ohne Lizenz');
    $quelle = $verwaltung->verbinden($kategorie, 'https://github.com/anna/frei', ['kind' => 'project']);
    $seite = $admin->text('//*[@id="cms-main"]');
    T::check(str_contains($seite, 'Keine Lizenz erkannt.') && !str_contains($seite, 'Der Kurztext bleibt deshalb leer.') && str_contains($seite, 'Einträge: 1'), 'Projekt: kein Hinweis auf einen leeren Kurztext');
    $admin->sende('source_preview', [], 'create');
    T::same('Kurz beschrieben', $verwaltung->eintrag((int) ($verwaltung->eintraege($quelle)[''] ?? 0))['summary'] ?? null, 'die Beschreibung des Repositorys wird Kurztext');
    $quelle = $verwaltung->verbinden($kategorie, 'https://github.com/anna/frei');
    $verwaltung->auswahl($quelle);
    $admin->sende('source_select', ['paths[]' => ['werk']], 'next');
    T::check(str_contains($admin->text('//*[@id="cms-main"]'), 'Der Kurztext bleibt deshalb leer.'), 'Ordner: der Hinweis bleibt');
    $admin->sende('source_preview', [], 'create');
    T::same('', $verwaltung->eintrag((int) ($verwaltung->eintraege($quelle)['werk'] ?? 0))['summary'] ?? null, 'Ordner ohne Kurztext');
});

T::run('Zugangsschlüssel', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $schluessel = 'github_pat_' . str_repeat('Xy7', 12);
    $admin->oeffne(Verwaltung::TAB);
    T::check(str_contains($admin->html, 'ohne jede Berechtigung') && str_contains($admin->html, 'Datenschutzerklärung'), 'Hinweise zu Rechten und Datenschutz');
    $admin->sende('source_token', ['github_token' => 'kurz']);
    T::check(str_contains($admin->meldung(), 'kein gültiger Zugangsschlüssel'), 'ungültige Eingabe', $admin->meldung());
    $admin->sende('source_token', ['github_token' => $schluessel]);
    $seiten = $admin->html;
    foreach ([Verwaltung::TAB, Verwaltung::TAB . '&source=1', Verwaltung::TAB . '&action=connect', '/admin/downloads?tab=settings'] as $seite) {
        $admin->oeffne($seite);
        $seiten .= $admin->html;
    }
    T::check(str_contains($seiten, 'Ein Schlüssel ist hinterlegt.') && !str_contains($seiten, $schluessel) && !str_contains($seiten, substr($schluessel, -8)), 'S454-01: gespeichert und nie ausgegeben');
    $spuren = json_encode([$verwaltung->zeilen('SELECT * FROM cms_settings'), $verwaltung->zeilen('SELECT * FROM cms_audit_log')]) . $verwaltung->site->logs();
    T::check(!str_contains($spuren, $schluessel), 'weder Einstellungen noch Protokolle enthalten den Klartext');
    $admin->oeffne(Verwaltung::TAB);
    $admin->sende('source_token_delete');
    T::check(str_contains($admin->html, 'Es ist kein Schlüssel hinterlegt.'), 'entfernt');
});

T::run('Rechte und Token', static function () use ($verwaltung): void {
    $site = $verwaltung->site;
    $admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $vorher = $verwaltung->zeilen('SELECT id, status FROM cms_downloads_sources');
    $site->request(Verwaltung::TAB, $admin, ['action' => 'source_pause', 'source' => '1', 'csrf_token' => 'falsch']);
    T::same($vorher, $verwaltung->zeilen('SELECT id, status FROM cms_downloads_sources'), 'ohne gültiges Token ändert sich nichts');
    // Die Verwaltung der Downloads steht nur Administratoren offen, auch wenn eine andere Rolle manage_downloads hat.
    $dora = (string) $site->login('dora', 'Abgleich-Kennwort-7!dora');
    $antworten = [$site->request(Verwaltung::TAB, $dora), $site->request(Verwaltung::TAB, $dora, ['action' => 'source_pause', 'source' => '1']), $site->request('/admin/downloads?action=source-image&id=1&path=x.png', $dora), $site->request('/admin/downloads?source_job=1', $dora, ['action' => 'source_step'])];
    T::same([], array_values(array_filter($antworten, static fn (array $a): bool => $a['status'] === 200)), 'ohne Zugang bleibt alles zu', json_encode(array_column($antworten, 'status')));
    T::same($vorher, $verwaltung->zeilen('SELECT id, status FROM cms_downloads_sources'), 'nichts geändert');
});
