<?php
/** Teil von download-images: Übernahme lokaler Dateien (S454-11) und Verweise der Medienverwaltung (T453-16), im Prozess der Testinstallation. */

declare(strict_types=1);

require_once ABSPATH . 'includes/functions.php';
require_once __DIR__ . '/helfer.php';

use CMS\Database;
use CMS\Services\Downloads\DownloadImageService;
use CMS\Services\Media\MediaReferenceRewriter;
use CMS\Services\Media\MediaUsageIndex;
use CMS\Services\Media\WebpConversionService;

$db = Database::instance();
$dienst = DownloadImageService::getInstance();
$ergebnis = [];
$pruefe = static function (string $teil, bool $ok, string $text, mixed $detail = '') use (&$ergebnis): void {
    $ergebnis[] = [$teil, $ok, $text, $ok ? '' : mb_substr(is_string($detail) ? $detail : (string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 900)];
};
$gleich = static fn (string $teil, mixed $soll, mixed $ist, string $text) => $pruefe($teil, $soll === $ist, $text, ['soll' => $soll, 'ist' => $ist]);
$neu = static function (string $slug) use ($db): int {
    return (int) $db->insert('downloads_items', ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'access_level' => 'public', 'published_at' => '2026-03-01 08:00:00']);
};
$datei = static function (string $inhalt): string {
    $pfad = ABSPATH . 'private/' . bin2hex(random_bytes(8)) . '.tmp';
    file_put_contents($pfad, $inhalt);

    return $pfad;
};
$ablage = static fn (): int => count(array_filter(glob(UPLOAD_PATH . 'download-bilder/*') ?: [], 'is_file'));

$teil = 'S454-11 Bild aus einer lokalen Datei übernehmen';
$id = $neu('uebernahme');
$quelle = $datei(Bilder::foto());
$antwort = $dienst->adoptLocalFile($id, $quelle, '../../vorschau bild.php', DownloadImageService::COVER, ['alt' => ['de' => 'Vorschau']], 0, 'https://raw.githubusercontent.com/beispiel/werkzeug/main/vorschau.jpg');
$item = $db->get_row('SELECT cover_media, cover_source_url, cover_texts_json FROM cms_downloads_items WHERE id = ?', [$id]);
$pruefe($teil, $antwort['success'] === true && preg_match('~^/uploads/download-bilder/vorschau-bild[^/]*\.jpg$~', (string) ($antwort['path'] ?? '')) === 1, 'als Download-Bild, Name und Endung sicher', $antwort);
$gleich($teil, [$antwort['path'] ?? '', 'https://raw.githubusercontent.com/beispiel/werkzeug/main/vorschau.jpg'], [(string) $item->cover_media, (string) $item->cover_source_url], 'Pfad und Quelle gespeichert');
$inhalt = (string) file_get_contents(ABSPATH . ltrim((string) $item->cover_media, '/'));
$pruefe($teil, $inhalt !== '' && !str_contains($inhalt, 'GEHEIMKAMERA') && !str_contains($inhalt, 'GPSORT'), 'ohne Angaben der Kamera');
$pruefe($teil, is_file($quelle) && (glob(ABSPATH . 'private/exchange/*.jpg') ?: []) === [], 'Quelle bleibt liegen, keine Arbeitskopie übrig');
$antwort = $dienst->adoptLocalFile($id, $quelle, 'eins.jpg', DownloadImageService::SCREENSHOT, ['alt' => ['de' => 'Eins'], 'caption' => ['de' => 'Erstes Bild']], 0, 'https://raw.githubusercontent.com/beispiel/werkzeug/main/eins.jpg');
$shot = $dienst->screenshots($id)[0] ?? [];
$gleich($teil, [$antwort['id'] ?? 0, 90, 60, 'Eins', 'Erstes Bild', 'https://raw.githubusercontent.com/beispiel/werkzeug/main/eins.jpg'], [$shot['id'] ?? null, $shot['width'] ?? null, $shot['height'] ?? null, $shot['texts']['alt']['de'] ?? null, $shot['texts']['caption']['de'] ?? null, $shot['source_url'] ?? null], 'als Screenshot mit Texten, Maßen, Quelle');
$vorher = [$ablage(), count($dienst->screenshots($id))];
$faelle = [
    'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"/>', 'bild.png', 'kein Bild'],
    'HTML' => ['<html><script>1</script></html>', 'bild.jpg', 'kein Bild'],
    'zu viele Pixel' => [Bilder::riesigesPng(), 'bild.png', 'zu viele Pixel'],
    'über 10 MB' => [Bilder::bild('jpg') . str_repeat('x', 10 * 1024 * 1024), 'bild.jpg', 'zu groß'],
];
foreach ($faelle as $name => [$inhalt, $dateiname, $grund]) {
    $pfad = $datei($inhalt);
    $antwort = $dienst->adoptLocalFile($id, $pfad, $dateiname, DownloadImageService::SCREENSHOT);
    $pruefe($teil, $antwort['success'] === false && str_contains((string) $antwort['error'], $grund), $name . ' abgewiesen', $antwort);
    unlink($pfad);
}
$link = ABSPATH . 'private/verweis.tmp';
symlink($quelle, $link);
$pruefe($teil, $dienst->adoptLocalFile($id, $link, 'bild.jpg', DownloadImageService::COVER)['success'] === false, 'symbolischer Verweis abgewiesen');
unlink($link);
$pruefe($teil, $dienst->adoptLocalFile(999999, $quelle, 'bild.jpg', DownloadImageService::COVER)['success'] === false, 'unbekannter Download');
for ($i = 1; $i < 20; $i++) {
    $dienst->addScreenshot($id, (string) $item->cover_media);
}
$vorher[1] = 20;
$antwort = $dienst->adoptLocalFile($id, $quelle, 'zuviel.jpg', DownloadImageService::SCREENSHOT);
$pruefe($teil, $antwort['success'] === false && str_contains((string) $antwort['error'], 'Höchstens 20'), 'kein 21. Screenshot', $antwort);
$gleich($teil, $vorher, [$ablage(), count($dienst->screenshots($id))], 'abgewiesene Bilder hinterlassen nichts');
unlink($quelle);

$teil = 'T453-12 Speichern ohne media.view oder media.upload';
$id = $neu('rechte');
$bild = (string) $item->cover_media;
$hoch = static fn (): array => ['name' => 'neu.png', 'type' => 'image/png', 'tmp_name' => $datei(Bilder::bild('png')), 'error' => UPLOAD_ERR_OK, 'size' => 1];
$stand = static fn (): array => [(string) $db->get_var('SELECT cover_media FROM cms_downloads_items WHERE id = ?', [$id]), count($dienst->screenshots($id)), $ablage()];
$leer = $stand();
foreach (['Download-Bild' => ['cover_media' => $bild], 'Screenshot' => ['new_paths' => $bild]] as $name => $felder) {
    $antwort = $dienst->saveForm($id, $felder, [], 1, false, true);
    $pruefe($teil, !$antwort['success'] && str_contains((string) $antwort['error'], 'Dir fehlt das Recht, Bilder aus der Medienverwaltung zu wählen.'), $name . ' wählen ohne media.view', $antwort);
}
foreach (['Download-Bild' => ['cover_file' => $hoch()], 'Screenshot' => ['shot_files' => array_map(static fn (mixed $wert): array => [$wert], $hoch())]] as $name => $dateien) {
    $antwort = $dienst->saveForm($id, [], $dateien, 1, true, false);
    $pruefe($teil, !$antwort['success'] && str_contains((string) $antwort['error'], 'Dir fehlt das Recht, Medien hochzuladen.'), $name . ' hochladen ohne media.upload', $antwort);
}
$gleich($teil, $leer, $stand(), 'nichts gespeichert');
$dienst->saveForm($id, ['cover_media' => $bild], [], 1, true, false);
$antwort = $dienst->saveForm($id, ['cover_media' => $bild, 'cover_alt' => ['de' => 'Neuer Text']], [], 1, false, false);
$gleich($teil, [true, $bild, 'Neuer Text'], [$antwort['success'], $stand()[0], $dienst->screenshots($id) === [] ? (json_decode((string) $db->get_var('SELECT cover_texts_json FROM cms_downloads_items WHERE id = ?', [$id]), true)['alt']['de'] ?? '') : ''], 'Texte ändern geht ohne beide Rechte');
$andere = $neu('andere');
$fremd = (int) ($dienst->addScreenshot($andere, $bild)['id'] ?? 0);
foreach (['entfernen' => ['remove' => '1'], 'ändern' => ['alt_de' => 'Fremd']] as $name => $felder) {
    $antwort = $dienst->saveForm($id, ['cover_media' => $bild, 'shots' => [$fremd => $felder]], [], 1, true, true);
    $pruefe($teil, !$antwort['success'] && ($dienst->screenshots($andere)[0]['texts']['alt']['de'] ?? 'weg') === '', 'Screenshot eines anderen Downloads ' . $name . ': abgewiesen (S454-13)', $antwort);
}

$teil = 'T453-16 Verweise folgen der Umstellung auf WebP';
foreach (['cover', 'shot', 'kategorie'] as $name) {
    is_dir(UPLOAD_PATH . 'folgen') || mkdir(UPLOAD_PATH . 'folgen');
    file_put_contents(UPLOAD_PATH . "folgen/{$name}.png", Bilder::bild('png', 300, 200));
}
// Gleicher Name wie in der Quelle: Die Adresse der Quelle ist kein Verweis auf die Medienverwaltung.
$id = $neu('folgen');
$dienst->setCover($id, '/uploads/folgen/cover.png', ['alt' => ['de' => 'Bild cover.png']], 0, 'https://raw.githubusercontent.com/beispiel/werkzeug/main/uploads/folgen/cover.png');
$dienst->addScreenshot($id, '/uploads/folgen/shot.png', ['alt' => ['de' => 'Ansicht']], 0, 'https://raw.githubusercontent.com/beispiel/werkzeug/main/uploads/folgen/shot.png');
$kategorie = (int) $db->insert('downloads_terms', ['term_type' => 'category', 'name' => 'Folgen', 'slug' => 'folgen']);
$antwort = $dienst->saveCategoryImage($kategorie, '/uploads/folgen/kategorie.png', null, false, 1, true, true);
$pruefe($teil, $antwort['success'] === true, 'Bestand angelegt', $antwort);
$index = MediaUsageIndex::getInstance();
$index->reindexContent('download', $id);
$index->reindexContent('download_category', $kategorie);
$index->isBuilt();
$stand = static function () use ($db, $id, $kategorie): array {
    $item = $db->get_row('SELECT cover_media, cover_source_url, cover_texts_json FROM cms_downloads_items WHERE id = ?', [$id]);
    $shot = $db->get_row('SELECT path, source_url FROM cms_downloads_images WHERE download_id = ?', [$id]);

    return [(string) $item->cover_media, (string) $shot->path, (string) $db->get_var('SELECT image_media FROM cms_downloads_terms WHERE id = ?', [$kategorie]), (string) $item->cover_source_url, (string) $shot->source_url];
};
$vorher = $stand();
$auftrag = WebpConversionService::getInstance();
if ($auftrag->isSupported()) {
    // Der Auftrag braucht den vollständig aufgebauten Index.
    $rest = [];
    for ($i = 0; $i < 200 && empty($rest['done']); $i++) {
        $rest = $index->rebuildStep($rest['state'] ?? [], 200);
    }
    $start = $auftrag->start(25, true, false, 1);
    for ($i = 0; $i < 60 && ($aktiv = $auftrag->activeJob()) !== null; $i++) {
        $auftrag->step((int) $aktiv['id']);
    }
    $nachher = $stand();
    $gleich($teil, [str_replace('.png', '.webp', $vorher[0]), str_replace('.png', '.webp', $vorher[1]), str_replace('.png', '.webp', $vorher[2]), $vorher[3], $vorher[4]], $nachher, 'Download-Bild, Screenshot und Kategoriebild zeigen auf die neue Datei, die Quellen bleiben');
    $pruefe($teil, !is_file(UPLOAD_PATH . 'folgen/cover.png') && !is_file(UPLOAD_PATH . 'folgen/shot.png') && !is_file(UPLOAD_PATH . 'folgen/kategorie.png'), 'Originale werden nicht festgehalten', [$start, $auftrag->latestJob()]);
    $karte = $index->usageMap(['folgen/cover.webp', 'folgen/shot.webp', 'folgen/kategorie.webp']);
    $gleich($teil, [1, 1, 1], array_map('count', array_values($karte)), 'Verwendung stimmt danach');
    $pruefe($teil, is_file(UPLOAD_PATH . 'folgen/cover.webp') && $dienst->checkPath($nachher[0])['success'], 'neue Datei ist ein gültiges Bild');
} else {
    $pruefe($teil, false, 'GD mit WebP fehlt');
}
$umsteller = new MediaReferenceRewriter($db);
$verweise = $umsteller->buildIndex();
$gefunden = array_keys(array_filter($verweise['rows'], static fn (array $zeilen, string $name): bool => in_array($name, ['cover.webp', 'shot.webp', 'kategorie.webp'], true), ARRAY_FILTER_USE_BOTH));
sort($gefunden);
$gleich($teil, ['cover.webp', 'kategorie.webp', 'shot.webp'], $gefunden, 'der Umsteller kennt alle drei Fundorte');

echo '@@', json_encode($ergebnis, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), '@@';
