<?php
/** Teil von download-github: Herkunft im Editor, Vergleich nach gleichzeitigen Änderungen und Bildvorschläge (T453-35, T453-48). */

declare(strict_types=1);

T::run('T453-48 Editor und Abgleich zugleich', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $verwaltung->github('anna/editor', ['a/README.md' => "# A\n\nErster Text."]);
    $quelle = $verwaltung->verbinden($verwaltung->kategorie('Editor'), 'https://github.com/anna/editor');
    $id = (int) $verwaltung->anlegen($quelle, ['a'])['a'];
    $ansicht = new Formular($verwaltung->site, (string) $verwaltung->site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD));
    $oeffne = static fn (string $abschnitt = 'general'): int => $ansicht->oeffne("/admin/downloads?action=edit&id={$id}&section={$abschnitt}");

    T::same(200, $oeffne(), 'Editor');
    T::check(str_contains($ansicht->html, 'anna/editor/a') && str_contains($ansicht->html, 'Zuletzt geprüft') && str_contains($ansicht->html, 'Stand 2026-12-31'), 'Herkunft, zuletzt geprüft und Stand');
    T::same(['license', 'status', 'summary', 'tags'], (static function (array $namen): array { sort($namen); return $namen; })(array_map(static fn (DOMElement $feld): string => (string) preg_replace('/^opened_hashes\[(.+)\]$/', '$1', $feld->getAttribute('name')), $ansicht->alle('//input[starts-with(@name, "opened_hashes[")]'))), 'Prüfsumme je Feld im Formular');

    $verwaltung->github('anna/editor', ['a/README.md' => "# A\n\nZweiter Text."], '2027-01-01T08:00:00Z');
    $verwaltung->abgleich($quelle);
    $ansicht->sende('save', ['title' => 'Mein Titel']);
    T::same(['Mein Titel', 'Zweiter Text.'], [$verwaltung->eintrag($id)['title'], $verwaltung->eintrag($id)['summary']], 'nur der Titel geändert: der Abgleich geht nicht verloren', $ansicht->meldung());
    T::same([], $ansicht->alle('//button[starts-with(@form, "dlFollow_")]'), 'nichts außer dem Titel gilt als geändert');

    $verwaltung->github('anna/editor', ['a/README.md' => "# A\n\nDritter Text."], '2027-01-01T09:00:00Z');
    $verwaltung->abgleich($quelle);
    $ansicht->sende('save', ['title' => 'Noch ein Titel', 'summary' => "Mein Text <b>\n"]);
    $vergleich = $ansicht->text('//div[@aria-labelledby="dlItemConflict"]');
    T::check(str_contains($vergleich, 'Meine FassungMein Text') && str_contains($vergleich, 'Heutige FassungDritter Text.'), 'dasselbe Feld: beide Fassungen zum Vergleich', $ansicht->meldung() . ' ' . $vergleich);
    T::same(['Mein Titel', 'Dritter Text.'], [$verwaltung->eintrag($id)['title'], $verwaltung->eintrag($id)['summary']], 'bis dahin ist nichts gespeichert');
    T::same('Noch ein Titel', $ansicht->alle('//form//input[@name="title"]')[0]->getAttribute('value'), 'Eingaben bleiben stehen');
    $ansicht->sende('save', ['resolve[summary]' => 'github']);
    T::same(['Noch ein Titel', 'Dritter Text.', 0], [$verwaltung->eintrag($id)['title'], $verwaltung->eintrag($id)['summary'], count($ansicht->alle('//*[@form="dlFollow_summary"]'))], 'heutige Fassung gewählt, Feld folgt GitHub weiter', $ansicht->meldung());

    $verwaltung->github('anna/editor', ['a/README.md' => "# A\n\nVierter Text."], '2027-01-01T10:00:00Z');
    $verwaltung->abgleich($quelle);
    $ansicht->sende('save', ['summary' => 'Mein Text']);
    // Zwischen Vergleich und Entscheidung ändert der Abgleich noch einmal.
    $verwaltung->github('anna/editor', ['a/README.md' => "# A\n\nFünfter Text."], '2027-01-01T11:00:00Z');
    $verwaltung->abgleich($quelle);
    $ansicht->sende('save', ['resolve[summary]' => 'mine']);
    T::check(str_contains($ansicht->text('//div[@aria-labelledby="dlItemConflict"]'), 'Fünfter Text.') && $verwaltung->eintrag($id)['summary'] === 'Fünfter Text.', 'neue Änderung nach dem Vergleich fragt noch einmal', $ansicht->meldung());
    $ansicht->sende('save', ['resolve[summary]' => 'mine']);
    T::same('Mein Text', $verwaltung->eintrag($id)['summary'], 'eigene Fassung gewählt', $ansicht->meldung());
    T::check($ansicht->alle('//button[@form="dlFollow_summary"]') !== [] && str_contains($ansicht->html, 'Von dir geändert'), '„Von dir geändert“ am Feld');
    $verwaltung->github('anna/editor', ['a/README.md' => "# A\n\nSechster Text."], '2027-01-01T12:00:00Z');
    $bericht = $verwaltung->abgleich($quelle);
    T::check($verwaltung->eintrag($id)['summary'] === 'Mein Text' && str_contains($bericht, 'Von dir geändert und deshalb behalten'), 'Abgleich lässt das Feld stehen');
    $oeffne();
    $ansicht->sende('source_follow', [], '', '@id="dlFollow_summary"');
    $verwaltung->abgleich($quelle);
    T::same('Sechster Text.', $verwaltung->eintrag($id)['summary'], '„Wieder von GitHub übernehmen“', $ansicht->meldung());

    // Version
    $oeffne('versions');
    $form = './/input[@name="version"] and .//input[@value="update_version"]';
    $verwaltung->github('anna/editor', ['a/README.md' => "# A\n\nSechster Text."], '2027-01-02T12:00:00Z');
    $verwaltung->abgleich($quelle);
    $jetzt = (string) $verwaltung->wert('SELECT version FROM cms_downloads_versions WHERE download_id = ? AND current_flag = 1', [$id]);
    $ansicht->sende('update_version', ['changelog' => 'Notiz von mir'], '', $form);
    T::same([$jetzt, 'Notiz von mir'], array_values($verwaltung->zeilen('SELECT version, changelog FROM cms_downloads_versions WHERE download_id = ? AND current_flag = 1', [$id])[0]), 'Version: unberührte Felder überschreiben den neuen Stand nicht', $ansicht->meldung());
    $oeffne('versions');
    $verwaltung->github('anna/editor', ['a/README.md' => "# A\n\nSiebter Text."], '2027-01-03T12:00:00Z');
    $verwaltung->abgleich($quelle);
    $neuer = (string) $verwaltung->wert('SELECT version FROM cms_downloads_versions WHERE download_id = ? AND current_flag = 1', [$id]);
    $ansicht->sende('update_version', ['version' => '9.9'], '', $form);
    $konflikt = $ansicht->alle('//details[@open]//fieldset[.//input[@name="resolve[version]"]]') !== [];
    T::same([$neuer !== $jetzt, $neuer !== $jetzt], [$konflikt, $verwaltung->wert('SELECT version FROM cms_downloads_versions WHERE download_id = ? AND current_flag = 1', [$id]) === $neuer], 'Version: dieselbe Nummer von beiden geändert, Vergleich in der offenen Zeile', $ansicht->meldung() . " {$jetzt} {$neuer}");
    if ($konflikt) {
        $ansicht->sende('update_version', ['resolve[version]' => 'mine'], '', $form . ' and .//input[@name="resolve[version]"]');
    }
    T::same('9.9', $verwaltung->wert('SELECT version FROM cms_downloads_versions WHERE download_id = ? AND current_flag = 1', [$id]), 'eigene Nummer gewählt', $ansicht->meldung());

    // Archiviert bleibt archiviert; fehlende Rolle
    $verwaltung->pdo->exec("UPDATE cms_downloads_items SET access_level = 'roles', access_roles = '[\"gibtsnicht\"]' WHERE id = {$id}");
    $oeffne();
    $verwaltung->github('anna/editor', ['b/x' => '1'], '2027-01-04T12:00:00Z');
    $verwaltung->abgleich($quelle);
    $verwaltung->stunden(13);
    $verwaltung->abgleich($quelle);
    $verwaltung->eintrag($id)['status'] === 'archived' || ($verwaltung->detail($quelle) && $admin->sende('source_answer', [], '', './/input[@name="answer" and @value="archive"]'));
    T::same('archived', $verwaltung->eintrag($id)['status'], 'Ziel fehlt, archiviert trotz fehlender Rolle');
    $verwaltung->pdo->exec("UPDATE cms_downloads_items SET access_level = 'public', access_roles = NULL WHERE id = {$id}");
    $ansicht->sende('save', ['title' => 'Titel danach']);
    T::same(['Titel danach', 'archived'], [$verwaltung->eintrag($id)['title'], $verwaltung->eintrag($id)['status']], 'gespeichert, archiviert bleibt archiviert', $ansicht->meldung());

    $oeffne();
    $ansicht->sende('source_detach');
    T::same('detached', $verwaltung->zustaende($quelle)['a'], 'im Editor „Nicht mehr abgleichen“', $ansicht->meldung());
    T::check(str_contains($ansicht->html, 'Nicht mehr abgeglichen'), 'Editor zeigt es');
    $ansicht->sende('source_attach');
    T::same('linked', $verwaltung->zustaende($quelle)['a'], 'und „Wieder abgleichen“');

    $admin->oeffne('/admin/downloads?action=new');
    $admin->sende('create', ['title' => 'Ohne Herkunft', 'version' => '1', 'external_url' => 'https://example.org/frei.zip']);
    $frei = (int) $verwaltung->wert("SELECT id FROM cms_downloads_items WHERE title = 'Ohne Herkunft'");
    $verwaltung->editor($frei);
    T::check(!str_contains($admin->html, 'Von GitHub:') && $admin->alle('//input[starts-with(@name, "opened_hashes")]') === [], 'nicht verbundener Download: Editor wie bisher');
});

T::run('T453-35 Bildvorschläge', static function () use ($verwaltung): void {
    $admin = $verwaltung->admin;
    $site = $verwaltung->site;
    $bild = Bilder::bild('png', 900, 600);
    $zweites = Bilder::bild('jpg', 640, 480);
    $dateien = ['a/README.md' => "# A\n\n![Bild](bilder/eins.png) ![Zeichnung](bilder/logo.svg)", 'a/bilder/eins.png' => $bild, 'a/bilder/zwei.jpg' => $zweites, 'a/bilder/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)">' . str_repeat('<g></g>', 100) . '</svg>', 'a/bilder/falsch.png' => str_repeat('kein Bild ', 100)];
    $verwaltung->github('anna/bilder', $dateien);
    $quelle = $verwaltung->verbinden($verwaltung->kategorie('Bilder'), 'https://github.com/anna/bilder');
    $id = (int) $verwaltung->anlegen($quelle, ['a'])['a'];
    $verwaltung->hub->protokoll($site);
    $verwaltung->editor($id, 'images');
    T::check($admin->alle('//a[contains(@href, "suggest=1")]') !== [] && $verwaltung->hub->protokoll($site) === [], 'Vorschläge erst auf Wunsch, vorher keine Abfrage');
    $verwaltung->editor($id, 'images', '&suggest=1');
    $pfade = array_map(static fn (DOMElement $feld): string => $feld->getAttribute('value'), $admin->alle('//input[@name="shots[]"]'));
    T::same('a/bilder/eins.png', $pfade[0] ?? '', 'Bild aus der README zuerst', $admin->meldung());
    T::check(!in_array('a/bilder/logo.svg', $pfade, true) && in_array('a/bilder/zwei.jpg', $pfade, true), 'kein SVG', json_encode($pfade));
    T::check(str_contains($admin->html, 'Öffentlich heißt nicht frei nutzbar.'), 'Lizenzhinweis bei den Bildern');
    $quellen = array_map(static fn (DOMElement $feld): string => $feld->getAttribute('src'), $admin->alle('//ul[contains(@class, "cms-dl-suggestions")]//img'));
    T::same([], array_values(array_filter($quellen, static fn (string $src): bool => !str_starts_with($src, '/admin/downloads?action=source-image'))), 'S454-12: Vorschau nur über den eigenen Server');
    T::check(!preg_match('~<(?:img|script|link)[^>]+(?:github\.com|githubusercontent)~', $admin->html), 'nichts auf der Seite lädt von GitHub');

    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $hole = static fn (string $pfad): array => $site->request('/admin/downloads?' . http_build_query(['action' => 'source-image', 'id' => $id, 'path' => $pfad]), $jar);
    $vorschau = $hole('a/bilder/eins.png');
    $masse = getimagesizefromstring($vorschau['body']) ?: [0, 0];
    T::same([200, 'image/png', 'nosniff', true], [$vorschau['status'], $vorschau['headers']['content-type'][0] ?? '', $vorschau['headers']['x-content-type-options'][0] ?? '', $masse[0] > 0 && max($masse[0], $masse[1]) <= 320 && $vorschau['body'] !== $bild], 'verkleinerte, neu berechnete Vorschau');
    T::same([false, false, false, false], array_map(static fn (string $pfad): bool => $hole($pfad)['status'] === 200, ['a/bilder/logo.svg', 'a/bilder/falsch.png', '../geheim.png', 'a/README.md']), 'SVG, falscher Inhalt, fremder Pfad und Text abgelehnt');

    $zahl = static fn (): int => count(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site->dir . '/uploads', FilesystemIterator::SKIP_DOTS))));
    $vorher = $zahl();
    $verwaltung->editor($id, 'images', '&suggest=1');
    $admin->sende('source_images');
    T::same([$vorher, true], [$zahl(), str_contains($admin->meldung(), 'mindestens ein Bild')], 'ohne Auswahl keine Kopie', $admin->meldung());
    $verwaltung->editor($id, 'images', '&suggest=1');
    $admin->sende('source_images', ['shots[]' => ['a/bilder/logo.svg', 'a/bilder/falsch.png']]);
    T::same($vorher, $zahl(), 'SVG und falscher Inhalt: keine Datei', $admin->meldung());

    // Inhalt passt nicht zur Prüfsumme des Baums
    $verwaltung->hub->antworte('~eins\.png~', ['status' => 200, 'body' => $zweites]);
    $verwaltung->hub->antworte('~/git/blobs/~', ['status' => 200, 'body' => json_encode(['encoding' => 'base64', 'content' => base64_encode($zweites), 'size' => strlen($zweites)])]);
    $verwaltung->hub->einrichten($site);
    $verwaltung->editor($id, 'images', '&suggest=1');
    $admin->sende('source_images', ['cover' => 'a/bilder/eins.png']);
    T::same([$vorher, ''], [$zahl(), (string) $verwaltung->eintrag($id)['cover_media']], 'falsche Prüfsumme: nicht übernommen', $admin->meldung());
    $verwaltung->hub->normal();
    $verwaltung->hub->einrichten($site);

    $verwaltung->editor($id, 'images', '&suggest=1');
    $admin->sende('source_images', ['cover' => 'a/bilder/eins.png', 'shots[]' => ['a/bilder/eins.png', 'a/bilder/zwei.jpg']]);
    $titel = (string) $verwaltung->eintrag($id)['cover_media'];
    T::check(str_starts_with($titel, '/uploads/') && is_file($site->dir . $titel) && sha1_file($site->dir . $titel) === sha1($bild), 'Kopie des Titelbilds auf dem eigenen Server', $titel . ' ' . $admin->meldung());
    T::same(2, (int) $verwaltung->wert('SELECT COUNT(*) FROM cms_downloads_images WHERE download_id = ?', [$id]), 'zwei Screenshots übernommen');
    T::check(str_contains($admin->meldung(), 'Alternativtext'), 'Meldung erinnert an den Alternativtext', $admin->meldung());

    $ohne = $site->runPhp("require ABSPATH . 'includes/functions.php';\ntry { \$b = (new CMS\\Services\\Downloads\\Github\\ImageSuggestions())->adopt({$id}, 'a/bilder/zwei.jpg', [], 0); echo json_encode(\$b); } catch (Throwable \$e) { echo json_encode(['added' => 0, 'errors' => [\$e->getMessage()]]); }");
    $ohne = json_decode($ohne, true);
    T::same([0, $titel], [(int) ($ohne['added'] ?? -1), (string) $verwaltung->eintrag($id)['cover_media']], 'ohne das Recht media.upload lehnt auch der Dienst ab', json_encode($ohne));
});
