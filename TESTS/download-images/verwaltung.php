<?php
/** Teil von download-images: Abschnitt „Bilder“ und Kategoriebild in der Verwaltung, Rechte, Grenzen (T453-12, T453-13, T453-16). */

declare(strict_types=1);

$ziel = $bilder->download('Ziel', 'ziel');
$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>';
$zeile = static fn (int $id): array => $bilder->pdo->query('SELECT cover_media, cover_texts_json, cover_source_url FROM cms_downloads_items WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);

T::run('T453-12 Auswählen und Hochladen', static function () use ($site, $bilder, $ziel, $svg, $zeile): void {
    $eigenes = $bilder->medium('2026/04/auswahl.webp', 120, 80);
    $meldung = $bilder->speichere($ziel, ['cover_media' => $eigenes, 'cover_alt[de]' => 'Fenster mit Liste', 'cover_alt[en]' => 'Window with list']);
    T::check(str_contains($meldung, 'Gespeichert'), 'aus der Medienverwaltung', $meldung);
    T::same([$eigenes, ['alt' => ['de' => 'Fenster mit Liste', 'en' => 'Window with list']]], [$zeile($ziel)['cover_media'], array_intersect_key((array) json_decode((string) $zeile($ziel)['cover_texts_json'], true), ['alt' => 1])], 'Pfad und Texte gespeichert');
    T::check(str_contains($site->request('/downloads/ziel')['body'], 'alt="Fenster mit Liste"'), 'Alternativtext auf der Website');
    T::check(str_contains($site->request($bilder->bilderSeite($ziel), $bilder->admin)['body'], 'Bilder kann jeder sehen, auch bei Downloads nur für Mitglieder.'), 'Hinweis auf die Sichtbarkeit');

    $meldung = $bilder->speichere($ziel, ['cover_file' => $bilder->datei('Mein Foto.JPG', Bilder::foto()), 'cover_media' => $eigenes, 'cover_alt[de]' => 'Foto']);
    T::check(str_contains($meldung, 'Gespeichert'), 'hochgeladen, die Datei geht vor', $meldung);
    $pfad = (string) $zeile($ziel)['cover_media'];
    T::check(preg_match('~^/uploads/download-bilder/[^/]+\.jpg$~i', $pfad) === 1 && is_file($site->dir . $pfad), 'liegt im Ordner der Medienverwaltung', $pfad);
    $inhalt = (string) file_get_contents($site->dir . $pfad);
    T::check($inhalt !== '' && !str_contains($inhalt, 'GEHEIMKAMERA') && !str_contains($inhalt, 'GPSORT'), 'ohne Angaben der Kamera');

    $vorher = [$zeile($ziel), $bilder->abgelegt(), $bilder->screenshots($ziel)];
    foreach ([
        'SVG' => [['cover_file' => $bilder->datei('bild.svg', $svg)], 'kein Bild in einem erlaubten Format'],
        'SVG mit der Endung PNG' => [['cover_file' => $bilder->datei('bild.png', $svg)], 'kein Bild in einem erlaubten Format'],
        'zu viele Pixel' => [['cover_file' => $bilder->datei('riesig.png', Bilder::riesigesPng())], 'zu viele Pixel'],
        'fremder Server' => [['cover_media' => 'https://example.com/neu.png'], 'Bilder von fremden Servern sind nicht möglich'],
        'Pfad außerhalb' => [['cover_media' => '/uploads/../config/app.php'], 'muss zu einem Bild unter /uploads/ führen'],
        'fehlende Datei' => [['cover_media' => '/uploads/gibtesnicht.png'], 'gibt es in der Medienverwaltung nicht'],
        'ein schlechter Screenshot unter guten' => [['shot_files[0]' => $bilder->datei('gut.png', Bilder::bild('png')), 'shot_files[1]' => $bilder->datei('boese.svg', $svg)], 'kein Bild in einem erlaubten Format'],
        'fremde Nummer eines Screenshots' => [['shots[99999][remove]' => '1'], 'gehört nicht zu diesem Download'],
    ] as $fall => [$felder, $grund]) {
        $meldung = $bilder->speichere($ziel, $felder + ['cover_media' => $vorher[0]['cover_media']]);
        T::check(str_contains($meldung, $grund), $fall . ': Grund genannt', $meldung);
        T::same($vorher, [$zeile($ziel), $bilder->abgelegt(), $bilder->screenshots($ziel)], $fall . ': nichts geändert, keine Datei übrig');
    }
    $setze = static fn (string $groesse): string => $site->runPhp("require_once ABSPATH . 'includes/functions.php'; \$m = CMS\\Services\\MediaService::getInstance(); \$m->saveSettings(['max_upload_size' => '{$groesse}'] + \$m->getSettings());");
    $setze('1M');
    $meldung = $bilder->speichere($ziel, ['cover_file' => $bilder->datei('gross.jpg', Bilder::bild('jpg') . random_bytes(1200000)), 'cover_media' => $vorher[0]['cover_media']]);
    T::check(str_contains($meldung, 'Das Bild ist zu groß (höchstens 1'), 'zu groß: Grund mit Grenze', $meldung);
    $setze('64M');
    T::same($vorher, [$zeile($ziel), $bilder->abgelegt(), $bilder->screenshots($ziel)], 'zu groß: nichts geändert');
});

T::run('T453-12 Zugang zur Verwaltung', static function () use ($site, $bilder, $ziel, $zeile): void {
    $liste = $site->request('/admin/downloads?action=images', $bilder->admin);
    $daten = json_decode($liste['body'], true);
    T::check($liste['status'] === 200 && in_array('2026/04/auswahl.webp', array_column($daten['items'] ?? [], 'path'), true), 'Liste der Bilder für „Aus Medien wählen“', mb_substr($liste['body'], 0, 300));
    T::check(str_contains($liste['headers']['cache-control'][0] ?? '', 'no-store'), 'nicht zwischengespeichert');
    $pfad = (string) $zeile($ziel)['cover_media'];
    // Die Downloads verwaltet nur ein Administrator; ein Redakteur mit allen drei Rechten kommt weiter nicht hinein (wie 4.5.2).
    foreach ([null, $bilder->dora] as $wer) {
        T::same(302, $site->request('/admin/downloads?action=images', $wer)['status'], 'keine Liste ' . ($wer === null ? 'ohne Anmeldung' : 'für Redakteure'));
        $site->request($bilder->bilderSeite($ziel), $wer, ['action' => 'save_images', 'id' => (string) $ziel, 'cover_media' => '']);
    }
    $site->request($bilder->bilderSeite($ziel), $bilder->admin, ['action' => 'save_images', 'id' => (string) $ziel, 'cover_media' => '', 'csrf_token' => 'falsch']);
    T::same($pfad, $zeile($ziel)['cover_media'], 'ohne Zugang oder gültiges Token geschieht nichts');
    T::check(str_contains($bilder->speichere($ziel, ['cover_media' => $pfad, 'cover_remove' => '1']), 'Gespeichert') && $zeile($ziel)['cover_media'] === '', 'Kästchen „Download-Bild entfernen“');
    T::check(is_file($site->dir . $pfad), 'die Datei bleibt in der Medienverwaltung');
    $bilder->speichere($ziel, ['cover_media' => '/uploads/2026/04/auswahl.webp']);
});

T::run('T453-13 Screenshots: 20, 21, Reihenfolge, Texte, englische Seite', static function () use ($site, $bilder, $ziel, $zeile): void {
    $pfade = [];
    for ($i = 1; $i <= 21; $i++) {
        $pfade[] = $bilder->medium(sprintf('shots/bild-%02d.png', $i), 100 + $i, 60);
    }
    $cover = ['cover_media' => (string) $zeile($ziel)['cover_media']];
    $meldung = $bilder->speichere($ziel, $cover + ['new_paths' => implode("\r\n", $pfade)]);
    T::check(str_contains($meldung, 'Höchstens 20 Screenshots je Download. Es wurde nichts gespeichert.'), '21 auf einmal', $meldung);
    T::same([], $bilder->screenshots($ziel), 'nichts gespeichert');
    $meldung = $bilder->speichere($ziel, $cover + ['new_paths' => implode("\n", array_slice($pfade, 0, 19)), 'shot_files[0]' => $bilder->datei('neu.png', Bilder::bild('png'))]);
    T::check(str_contains($meldung, '20 Screenshots sind dazugekommen.'), '20 aus beiden Wegen', $meldung);
    T::same(array_slice($pfade, 0, 19), array_slice($bilder->screenshots($ziel), 0, 19), 'in der genannten Reihenfolge');
    T::check(!str_contains($site->request($bilder->bilderSeite($ziel), $bilder->admin)['body'], 'name="new_paths"'), 'voll: keine Felder für weitere');
    $abgelegt = $bilder->abgelegt();
    T::check(str_contains($bilder->speichere($ziel, $cover + ['shot_files[0]' => $bilder->datei('mehr.png', Bilder::bild('png'))]), 'Höchstens 20'), 'der 21. wird abgewiesen');
    T::same([20, $abgelegt], [count($bilder->screenshots($ziel)), $bilder->abgelegt()], 'und hinterlässt keine Datei');

    $nummern = $bilder->nummern($ziel);
    $felder = $cover;
    foreach (array_slice($nummern, 3) as $nummer) {
        $felder["shots[{$nummer}][remove]"] = '1';
    }
    // Drittes Bild an die erste Stelle, nur deutsche Texte; das zweite ohne Text, das erste ist Schmuck mit englischer Unterschrift.
    $felder += [
        "shots[{$nummern[2]}][sort]" => '1', "shots[{$nummern[2]}][alt_de]" => 'Übersicht "der" Regeln', "shots[{$nummern[2]}][caption_de]" => 'Regeln auf einen Blick',
        "shots[{$nummern[0]}][sort]" => '1', "shots[{$nummern[0]}][decorative]" => '1', "shots[{$nummern[0]}][caption_de]" => 'Anfang', "shots[{$nummern[0]}][caption_en]" => 'Start',
        "shots[{$nummern[1]}][sort]" => '2',
    ];
    T::check(str_contains($bilder->speichere($ziel, $felder), 'Gespeichert'), 'sortiert, beschrieben, entfernt');
    T::same([$pfade[2], $pfade[0], $pfade[1]], $bilder->screenshots($ziel), 'nach oben geschoben steht es vor dem bisherigen Ersten');
    T::check(is_file($site->dir . $pfade[10]), 'entfernte Screenshots bleiben in der Medienverwaltung');

    $bilder->einfuegen('content_translations', ['entity_type' => 'download', 'entity_id' => $ziel, 'locale' => 'en', 'title' => 'Target', 'slug' => 'target', 'status' => 'published', 'created_at' => '2026-03-01 08:00:00', 'updated_at' => '2026-03-01 08:00:00']);
    $deutsch = $site->request('/downloads/ziel')['body'];
    $englisch = $site->request('/en/downloads/target')['body'];
    T::same([3, 3], [substr_count($deutsch, 'class="cms-dl-gallery__link"'), substr_count($englisch, 'class="cms-dl-gallery__link"')], 'drei Bilder auf beiden Seiten');
    T::check(str_contains($deutsch, 'alt="Übersicht &quot;der&quot; Regeln" width="103" height="60"') && str_contains($deutsch, '<figcaption>Regeln auf einen Blick</figcaption>'), 'deutsche Texte ohne Sprachangabe');
    T::check(str_contains($englisch, 'alt="Übersicht &quot;der&quot; Regeln" lang="de"') && str_contains($englisch, '<figcaption lang="de">Regeln auf einen Blick</figcaption>'), 'englische Seite: deutsche Texte mit lang="de"');
    T::check(str_contains($englisch, '<figcaption>Start</figcaption>') && str_contains($englisch, 'aria-label="Enlarge screenshot 2 of 3"'), 'englischer Text und englischer Name des Links');
    T::check(str_contains($deutsch, 'aria-label="Screenshot 2 von 3 vergrößern"') && str_contains($deutsch, 'aria-label="Screenshot 3 von 3 vergrößern"'), 'Link ohne Alternativtext hat einen Namen');
    T::check(str_contains($deutsch, 'photoswipe-init') && !str_contains($site->request('/downloads/category/werkzeuge')['body'], 'photoswipe-init'), 'PhotoSwipe nur auf der Seite mit Galerie');
    $verwaltung = $site->request($bilder->bilderSeite($ziel), $bilder->admin)['body'];
    T::same(2, substr_count($verwaltung, 'Der Alternativtext fehlt.'), 'Hinweis am Download-Bild und am zweiten Screenshot, nicht am Schmuckbild');
});

T::run('T453-13 Mehr Dateien, als PHP je Formular annimmt', static function () use ($bilder): void {
    // `max_file_uploads` steht ab Werk auf 20; PHP verwirft weitere Dateien ohne Meldung.
    $dateien = static function (int $anzahl) use ($bilder): array {
        $felder = [];
        for ($i = 0; $i < $anzahl; $i++) {
            $felder["shot_files[{$i}]"] = $bilder->datei("viele-{$i}.png", Bilder::bild('png'));
        }

        return $felder;
    };
    $id = $bilder->download('Viele Dateien', 'viele-dateien');
    $vorher = $bilder->abgelegt();
    $meldung = $bilder->speichere($id, $dateien(21) + ['file_count' => '21']);
    T::check(str_contains($meldung, 'Höchstens 20 Screenshots je Download. Es wurde nichts gespeichert.'), '21 Screenshots: abgewiesen', $meldung);
    $meldung = $bilder->speichere($id, ['cover_file' => $bilder->datei('titel.png', Bilder::bild('png'))] + $dateien(20) + ['file_count' => '21']);
    T::check(str_contains($meldung, 'Dein Server nimmt höchstens 20 Dateien auf einmal an. Es wurde nichts gespeichert.'), 'Download-Bild und 20 Screenshots: Grund genannt', $meldung);
    T::same([[], $vorher, ''], [$bilder->screenshots($id), $bilder->abgelegt(), $bilder->wert('SELECT cover_media FROM cms_downloads_items WHERE id = ' . $id)], 'nichts gespeichert, keine Datei übrig');
    $meldung = $bilder->speichere($id, $dateien(20) + ['file_count' => '20']);
    T::check(str_contains($meldung, '20 Screenshots sind dazugekommen.') && !str_contains($meldung, 'Dein Server'), 'genau 20 gehen ohne Hinweis', $meldung);
    $ohne = $bilder->download('Viele ohne Skript', 'viele-ohne-skript');
    $meldung = $bilder->speichere($ohne, ['cover_file' => $bilder->datei('titel.png', Bilder::bild('png'))] + $dateien(20));
    T::check(str_contains($meldung, '19 Screenshots sind dazugekommen.') && str_contains($meldung, 'Dein Server nimmt höchstens 20 Dateien auf einmal an. Fehlt ein Bild'), 'ohne JavaScript: Hinweis nach dem Speichern', $meldung);
    $meldung = $bilder->speichere($ohne, ['cover_file' => $bilder->datei('gross.jpg', Bilder::bild('jpg') . random_bytes(2200000))]);
    T::check(str_contains($meldung, 'Das Bild ist zu groß (höchstens 2'), 'über `upload_max_filesize`: die Meldung nennt die Grenze von PHP, nicht die der Medien', $meldung);
});

T::run('Abgewiesenes Formular behält die Eingaben', static function () use ($bilder): void {
    $id = $bilder->download('Eingaben', 'eingaben');
    $pfad = $bilder->medium('shots/eingaben.png');
    $bilder->speichere($id, ['cover_media' => $pfad, 'new_paths' => "{$pfad}\n{$pfad}"]);
    [$a, $b] = $bilder->nummern($id);
    $meldung = $bilder->speichere($id, [
        'cover_media' => $pfad, 'cover_alt[de]' => 'Text <b> zum Bild', 'cover_alt[en]' => 'Image text', 'new_paths' => '/uploads/gibtesnicht.png',
        "shots[{$a}][sort]" => '1', "shots[{$a}][alt_de]" => 'Erster Text', "shots[{$a}][remove]" => '1',
        "shots[{$b}][sort]" => '1', "shots[{$b}][caption_en]" => 'Second caption', "shots[{$b}][decorative]" => '1',
    ]);
    $seite = $bilder->seite;
    T::check(str_contains($meldung, 'gibt es in der Medienverwaltung nicht'), 'abgewiesen', $meldung);
    foreach (['value="Text &lt;b&gt; zum Bild"', 'value="Image text"', 'value="Erster Text"', 'value="Second caption"', '>/uploads/gibtesnicht.png</textarea>'] as $text) {
        T::check(str_contains($seite, $text), 'steht noch da: ' . $text);
    }
    T::check(str_contains($seite, 'name="shots[' . $a . '][remove]" value="1" checked') && str_contains($seite, 'name="shots[' . $b . '][decorative]" value="1" checked'), 'Kästchen ebenso');
    T::check(strpos($seite, 'name="shots[' . $b . '][sort]"') < strpos($seite, 'name="shots[' . $a . '][sort]"'), 'gewünschte Reihenfolge ebenso');
    T::same(0, (int) $bilder->wert("SELECT COUNT(*) FROM cms_downloads_images WHERE download_id = {$id} AND texts_json IS NOT NULL"), 'gespeichert ist nichts davon');
    T::check(!str_contains($bilder->site->request($bilder->bilderSeite($id), $bilder->admin)['body'], 'Erster Text'), 'danach wieder der gespeicherte Stand');
});

T::run('T453-16 Umbenennen, Löschen, Kategorie', static function () use ($site, $bilder, $ziel, $zeile, $kategorie): void {
    $medien = static fn (string $aktion, array $felder): string => $bilder->sende('/admin/media?path=shots', $aktion, $felder);
    $felder = $site->request('/admin/media?path=shots', $bilder->admin)['body'];
    T::check(preg_match('~bild-01\.png~', $felder) === 1, 'Ordner in der Medienverwaltung');
    $verwendung = json_decode(trim((string) strstr($site->runPhp("require_once ABSPATH . 'includes/functions.php'; \$i = CMS\\Services\\Media\\MediaUsageIndex::getInstance(); echo '@@', json_encode(\$i->usageMap(['shots/bild-01.png', 'kategorie.jpg', '2026/04/auswahl.webp', 'shots/bild-11.png']));"), '@@'), '@'), true);
    $kurz = array_map(static fn (array $orte): array => array_map(static fn (array $ort): array => [$ort['content_type_label'], $ort['title'], $ort['field_label'], $ort['edit_url']], $orte), (array) $verwendung);
    T::same([['Ziel', 'Screenshots']], array_map(static fn (array $ort): array => [$ort[1], $ort[2]], $kurz['shots/bild-01.png'] ?? []), 'Screenshot: Verwendet in');
    T::same([['Ziel', 'Download-Bild']], array_map(static fn (array $ort): array => [$ort[1], $ort[2]], $kurz['2026/04/auswahl.webp'] ?? []), 'Download-Bild: Verwendet in');
    T::same([['Werkzeuge', 'Kategoriebild']], array_map(static fn (array $ort): array => [$ort[1], $ort[2]], $kurz['kategorie.jpg'] ?? []), 'Kategoriebild: Verwendet in');
    T::same([], $kurz['shots/bild-11.png'] ?? null, 'entfernter Screenshot gilt als unbenutzt');

    // Endgültig gelöschter Download und gelöschte Kategorie: Zeilen weg, Dateien bleiben, Verwendung weg.
    $weg = $bilder->download('Weg', 'weg');
    $datei = $bilder->medium('shots/weg.png');
    $bilder->speichere($weg, ['cover_media' => $datei, 'new_paths' => $datei]);
    T::same(1, count($bilder->screenshots($weg)), 'Download mit Screenshot');
    foreach (['trash', 'delete'] as $aktion) {
        $bilder->sende('/admin/downloads?action=edit&id=' . $weg, $aktion, ['id' => (string) $weg]);
    }
    T::same([[], false], [$bilder->screenshots($weg), $bilder->wert('SELECT id FROM cms_downloads_items WHERE id = ' . $weg)], 'endgültig gelöscht');
    T::check(is_file($site->dir . $datei), 'die Datei bleibt');
    T::same(0, (int) $bilder->wert("SELECT COUNT(*) FROM cms_media_usage WHERE content_type = 'download' AND content_id = " . $weg), 'keine Verwendung mehr');

    $zweite = $bilder->einfuegen('downloads_terms', ['term_type' => 'category', 'name' => 'Kurzlebig', 'slug' => 'kurzlebig']);
    $adresse = '/admin/downloads?tab=categories&edit=' . $zweite;
    $meldung = $bilder->sende($adresse, 'save_category', ['category_id' => (string) $zweite, 'name' => 'Kurzlebig', 'image_file' => $bilder->datei('k.svg', '<svg/>')]);
    T::check(str_contains($meldung, 'Die Kategorie wurde gespeichert, das Bild nicht.') && str_contains($meldung, 'kein Bild'), 'Kategorie gespeichert, schlechtes Bild abgewiesen', $meldung);
    $bilder->sende($adresse, 'save_category', ['category_id' => (string) $zweite, 'name' => 'Kurzlebig', 'image_file' => $bilder->datei('k.png', Bilder::bild('png'))]);
    $bild = (string) $bilder->wert('SELECT image_media FROM cms_downloads_terms WHERE id = ' . $zweite);
    T::check(str_starts_with($bild, '/uploads/download-bilder/') && is_file($site->dir . $bild), 'Kategoriebild hochgeladen', $bild);
    T::same(1, (int) $bilder->wert("SELECT COUNT(*) FROM cms_media_usage WHERE content_type = 'download_category' AND content_id = " . $zweite), 'Verwendung eingetragen');
    $bilder->sende($adresse, 'save_category', ['category_id' => (string) $zweite, 'name' => 'Kurzlebig', 'image_media' => $bild, 'image_remove' => '1']);
    T::same('', $bilder->wert('SELECT image_media FROM cms_downloads_terms WHERE id = ' . $zweite), 'über das Kästchen entfernt');
    $bilder->sende($adresse, 'save_category', ['category_id' => (string) $zweite, 'name' => 'Kurzlebig', 'image_media' => $bild]);
    $bilder->sende('/admin/downloads?tab=categories', 'delete_category', ['category_id' => (string) $zweite]);
    T::same([0, true], [(int) $bilder->wert("SELECT COUNT(*) FROM cms_media_usage WHERE content_type = 'download_category' AND content_id = " . $zweite), is_file($site->dir . $bild)], 'Kategorie gelöscht: Verwendung weg, Datei bleibt');
    $papier = $bilder->download('Papierkorb', 'papierkorb', ['status' => 'trash']);
    T::check(str_contains($site->request($bilder->bilderSeite($papier), $bilder->admin)['body'], 'name="cover_file"'), 'Abschnitt im Papierkorb lesbar');
    $bilder->speichere($papier, ['cover_media' => $datei]);
    T::same('', $zeile($papier)['cover_media'], 'im Papierkorb unverändert');
});
