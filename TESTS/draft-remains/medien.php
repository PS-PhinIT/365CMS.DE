<?php
/** Teil von draft-remains: verwendete Dateien in der Mediathek löschen, über echte Anfragen und ohne JavaScript (A45-0-Z3-02). */

declare(strict_types=1);

$uploads = $site->dir . '/uploads';
$datei = static function (string $pfad) use ($uploads): string {
    if (!is_dir(dirname("{$uploads}/{$pfad}"))) {
        mkdir(dirname("{$uploads}/{$pfad}"), 0755, true);
    }
    file_put_contents("{$uploads}/{$pfad}", base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

    return $pfad;
};
$bild = static fn (string $pfad): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'bild000001', 'type' => 'image', 'data' => ['file' => ['url' => '/uploads/' . $pfad], 'caption' => 'Bild']]], 'version' => '2.31.0'], JSON_UNESCAPED_SLASHES);
$mediathek = static fn (string $ordner = 'netz'): string => $site->request('/admin/media?path=' . $ordner, $anna)['body'];
$sende = static function (array $post) use ($site, $anna, $mediathek): string {
    $antwort = $site->request('/admin/media?path=netz', $anna, $post + ['csrf_token' => LiveSite::csrfToken($mediathek(), 'id="deleteMediaForm"')]);

    return $site->request($antwort['location'] !== '' ? $antwort['location'] : '/admin/media?path=netz', $anna)['body'];
};
/** Formular der Rückfrage abschicken, mit genau den Feldern der Seite. */
$bestaetige = static function (string $html) use ($site, $anna): string {
    $karte = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById('mediaDeleteConfirmation');
    $post = [];
    foreach ($karte?->querySelectorAll('form input') ?? [] as $feld) {
        $post[(string) $feld->getAttribute('name')] = (string) $feld->getAttribute('value');
    }
    $antwort = $site->request('/admin/media?path=netz', $anna, $post);

    return $site->request($antwort['location'] !== '' ? $antwort['location'] : '/admin/media?path=netz', $anna)['body'];
};
/** Der Server verschiebt die Datei, dieser Prozess merkt sich sonst ihren alten Zustand. */
$da = static function (string $pfad) use ($uploads): bool {
    clearstatcache();

    return is_file("{$uploads}/{$pfad}");
};
$karte = static fn (string $html): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(explode('</form>', explode('id="mediaDeleteConfirmation"', $html, 2)[1] ?? '', 2)[0]), ENT_QUOTES)));

T::run('A45-0-Z3-02 Mediathek: Datei nur in einer Arbeitsfassung', static function () use ($neu, $oeffne, $anna, $datei, $bild, $sende, $bestaetige, $karte, $mediathek, $da, $pdo): void {
    $pfad = $datei('netz/fassung.png');
    $id = $neu('content_entry', ['title' => 'Eintrag mit <b>Bild</b>']);
    $oeffne('content_entry', $id, $anna)->druecke('Als Arbeitsfassung speichern', ['content' => $bild($pfad)]);
    $seite = $sende(['action' => 'delete_item', 'item_path' => $pfad]);
    T::check($da($pfad), 'Datei bleibt liegen');
    T::check(str_contains($karte($seite), $pfad) && str_contains($karte($seite), 'Eintrag mit <b>Bild</b>') && !str_contains($seite, 'Eintrag mit <b>Bild</b>'), 'Die Rückfrage nennt Datei und Inhalt, maskiert', $karte($seite));
    T::check($karte($mediathek()) === '', 'einmal gezeigt, danach weg');
    $seite = $sende(['action' => 'delete_item', 'item_path' => $pfad]);
    $nachher = $bestaetige($seite);
    T::check(!$da($pfad) && $karte($nachher) === '' && (int) $pdo->query("SELECT COUNT(*) FROM cms_trash_media WHERE original_path = '{$pfad}'")->fetchColumn() === 1, 'nach der Bestätigung im Papierkorb', $karte($nachher));
    $frei = $datei('netz/frei.png');
    $seite = $sende(['action' => 'delete_item', 'item_path' => $frei]);
    T::check(!$da($frei) && $karte($seite) === '', 'unbenutzte Datei wie bisher sofort');
});

T::run('A45-0-Z3-02 Mediathek: Auswahl und Ordner', static function () use ($neu, $datei, $bild, $sende, $bestaetige, $karte, $da, $oeffne, $anna): void {
    [$benutzt, $frei] = [$datei('netz/benutzt.png'), $datei('netz/frei-2.png')];
    $innen = $datei('netz/2026/innen.png');
    $oeffne('kb_entry', $neu('kb_entry'), $anna)->druecke('Als Arbeitsfassung speichern', ['content' => $bild($benutzt), 'content_details' => $bild($innen)]);
    $seite = $sende(['action' => 'bulk_items', 'bulk_action' => 'delete', 'item_paths_json' => json_encode([$benutzt, $frei, 'netz/2026'])]);
    T::check($da($benutzt) && $da($innen) && !$da($frei), 'nur das Unbenutzte ist verschoben');
    T::check(str_contains($karte($seite), $benutzt) && str_contains($karte($seite), 'netz/2026'), 'Rückfrage nennt Datei und Ordner', $karte($seite));
    $bestaetige($seite);
    T::check(!$da($benutzt) && !$da($innen), 'nach der Bestätigung beide im Papierkorb');
});

T::run('A45-0-Z3-02 Mediathek: Schutz', static function () use ($site, $anna, $neu, $oeffne, $datei, $bild, $da): void {
    $pfad = $datei('netz/schutz.png');
    $oeffne('content_entry', $neu('content_entry'), $anna)->druecke('Als Arbeitsfassung speichern', ['content' => $bild($pfad)]);
    $site->request('/admin/media?path=netz', $anna, ['action' => 'delete_item', 'item_path' => $pfad, 'confirmed' => '1']);
    T::check($da($pfad), 'ohne CSRF-Token bewirkt auch die Bestätigung nichts');
});
