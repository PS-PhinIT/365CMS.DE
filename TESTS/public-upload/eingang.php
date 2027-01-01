<?php
/** Teil von public-upload: Übernehmen in Medienverwaltung und Downloads, Abbruch dazwischen, Vorschau und Zähler (T452-41; S453-10). */

declare(strict_types=1);

require __DIR__ . '/helfer.php';

use CMS\Database;
use CMS\Hooks;
use CMS\Services\AdminMenu\BadgeProvider;
use CMS\Services\Downloads\DownloadSettings;
use CMS\Services\MediaService;
use CMS\Services\PrivateStorageService;
use CMS\Services\PublicUpload\UploadInbox;
use CMS\Services\PublicUpload\UploadRepository;
use CMS\WP_Error;

$ablage = UploadRepository::getInstance();
$eingang = UploadInbox::getInstance();
$medien = MediaService::getInstance();
$db = Database::instance();
Hoch::leere();
Hoch::stelle(['access_login' => '1', 'max_per_hour' => 1000, 'extensions' => 'jpg, png, txt, gif, mp4']);
$admin = (int) Hoch::wert("SELECT id FROM cms_users WHERE role = 'admin' LIMIT 1");
$von = static function (array $dateien): int {
    Hoch::als('mona');
    $id = Hoch::id($antwort = Hoch::sende($dateien, ['name' => 'Mona', 'email' => 'mona@example.test', 'message' => 'Bitte']));
    if ($id === 0) {
        throw new RuntimeException((string) json_encode($antwort, JSON_UNESCAPED_UNICODE));
    }

    return $id;
};
$erste = static fn (int $id): int => (int) $ablage->filesOf($id)[0]['id'];
/** Dateien unter uploads/, ohne das, was das CMS selbst dort anlegt. @return list<string> */
$dateien = static function (): array {
    $funde = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(UPLOAD_PATH, FilesystemIterator::SKIP_DOTS)) as $datei) {
        if (preg_match('/\.(jpg|png|txt)$/', $datei->getFilename()) === 1 && preg_match('/-\d+x\d+\.|\.webp/', $datei->getFilename()) === 0) {
            $funde[] = substr($datei->getPathname(), strlen(UPLOAD_PATH));
        }
    }
    sort($funde);

    return $funde;
};

Hoch::teil('T452-41 In die Medienverwaltung', static function () use ($eingang, $ablage, $medien, $von, $erste, $admin, $dateien): void {
    mkdir(UPLOAD_PATH . 'kunden/fotos', 0755, true);
    $foto = Hoch::foto();
    Hoch::pruefe(str_contains($foto, 'GEHEIMKAMERA') && str_contains($foto, 'GPSORT'), 'das Testfoto trägt Kamera und Standort');
    $id = $von(['strand.jpg' => $foto, 'notiz.txt' => 'Hallo']);
    [$bild, $notiz] = array_map(static fn (array $datei): int => (int) $datei['id'], $ablage->filesOf($id));
    foreach (['../private', '.git', 'gibtesnicht', 'kunden/../kunden', 'member'] as $ordner) {
        $antwort = $eingang->adoptAsMedia($bild, $admin, $ordner);
        Hoch::pruefe($antwort instanceof WP_Error && $antwort->get_error_code() === 'upload_folder', "Zielordner „{$ordner}“ abgelehnt", $antwort);
    }
    $antwort = $eingang->adoptAsMedia($bild, $admin, 'kunden/fotos');
    Hoch::pruefe(is_array($antwort) && $antwort['type'] === 'media' && str_starts_with($antwort['ref'], 'kunden/fotos/') && !$antwort['already'], 'im gewählten Ordner', $antwort);
    $inhalt = (string) file_get_contents(UPLOAD_PATH . ($antwort['ref'] ?? ''));
    Hoch::gleich([false, false, [40, 20]], [str_contains($inhalt, 'GEHEIMKAMERA'), str_contains($inhalt, 'GPSORT'), array_slice((array) getimagesizefromstring($inhalt), 0, 2)], 'ohne Kamera und Standort, sonst unverändert');
    $vorher = $dateien();
    $nochmal = $eingang->adoptAsMedia($bild, $admin, 'kunden/fotos');
    Hoch::gleich([$antwort['ref'], true, $vorher], [$nochmal['ref'], $nochmal['already'], $dateien()], 'ein zweites Mal legt nichts an');
    Hoch::gleich('new', $ablage->find($id)['status'], 'eine Datei ist noch offen');

    $einstellungen = $medien->getSettings();
    $medien->saveSettings(['allowed_types' => ['image']] + $einstellungen);
    $antwort = $eingang->adoptAsMedia($notiz, $admin);
    Hoch::pruefe($antwort instanceof WP_Error && $ablage->path($ablage->file($notiz)) !== null, 'eine Dateiart, die die Medienverwaltung nicht erlaubt, bleibt im Eingang', $antwort);
    Hoch::gleich([], glob(dirname((string) $ablage->path($ablage->file($notiz))) . '/*.{take,adopt}', GLOB_BRACE) ?: [], 'keine Arbeitskopie, kein Vermerk');
    $medien->saveSettings($einstellungen);
    $antwort = $eingang->adoptAsMedia($notiz, $admin);
    Hoch::pruefe(is_array($antwort), 'mit erlaubter Art geht es', $antwort);
    Hoch::gleich(['accepted', 0], [$ablage->find($id)['status'], Hoch::bestand()[2]], 'fertig, Ordner weg');

    $kaputt = $von(['kaputt.jpg' => substr($foto, 0, 400)]);
    $antwort = $eingang->adoptAsMedia($erste($kaputt), $admin);
    Hoch::pruefe($antwort instanceof WP_Error && $ablage->path($ablage->file($erste($kaputt))) !== null, 'lässt sich das Bild nicht bereinigen, bleibt es im Eingang', $antwort);
    $ablage->delete($kaputt);
});

Hoch::teil('T452-41 Als Download-Entwurf', static function () use ($eingang, $ablage, $von, $erste, $admin, $db): void {
    $id = $von(['strand.jpg' => Hoch::foto()]);
    $antwort = $eingang->adoptAsDownload($erste($id), $admin);
    Hoch::pruefe($antwort instanceof WP_Error && str_contains($antwort->get_error_message(), 'pdf') && $ablage->path($ablage->file($erste($id))) !== null, 'eine Dateiart, die Downloads nicht erlauben, bleibt im Eingang', $antwort);
    Hoch::gleich(0, (int) Hoch::wert('SELECT COUNT(*) FROM cms_downloads_items'), 'kein leerer Download');
    DownloadSettings::getInstance()->save(['allowed_types' => ['jpg', 'txt']]);
    $antwort = $eingang->adoptAsDownload($erste($id), $admin);
    Hoch::pruefe(is_array($antwort) && $antwort['type'] === 'download', 'übernommen', $antwort instanceof WP_Error ? $antwort->get_error_message() : $antwort);
    $zeile = (array) $db->get_row('SELECT i.status, i.title, v.file_name, v.file_area, v.file_path, v.sha256 FROM cms_downloads_items i JOIN cms_downloads_versions v ON v.download_id = i.id AND v.current_flag = 1 WHERE i.id = ?', [(int) $antwort['ref']]);
    Hoch::gleich(['draft', 'strand.jpg'], [$zeile['status'] ?? '', $zeile['file_name'] ?? ''], 'Entwurf mit Datei');
    $pfad = PrivateStorageService::getInstance()->resolve($zeile['file_area'], $zeile['file_path']);
    Hoch::pruefe($pfad !== null && !str_contains((string) file_get_contents($pfad), 'GPSORT'), 'ohne Standort');
    $nochmal = $eingang->adoptAsDownload($erste($id), $admin);
    Hoch::gleich([$antwort['ref'], true, 1], [$nochmal['ref'], $nochmal['already'], (int) Hoch::wert('SELECT COUNT(*) FROM cms_downloads_items')], 'kein zweiter Download');
});

Hoch::teil('Prüfung durch ein Plugin und Vorschau', static function () use ($eingang, $ablage, $von, $erste, $admin): void {
    $bild = $ablage->file($erste($von(['a.png' => Hoch::PNG])));
    $text = $ablage->file($erste($von(['a.txt' => 'Hallo'])));
    $riesig = $ablage->file($erste($von(['riesig.png' => Hoch::riesigesPng()])));
    Hoch::gleich([true, false, false], array_map($eingang->hasPreview(...), [$bild, $text, $riesig]), 'Vorschau nur für Bilder innerhalb der Pixelgrenze');
    $ablage->setScanResult((int) $bild['id'], 'infected');
    Hoch::gleich([false, 'upload_scan'], [$eingang->hasPreview($ablage->file((int) $bild['id'])), $eingang->adoptAsMedia((int) $bild['id'], $admin)->get_error_code()], 'bei einem Fund keine Vorschau und keine Übernahme');
    $pruefer = static fn (): string => 'pending';
    Hooks::addFilter(UploadRepository::SCAN_FILTER, $pruefer);
    Hoch::gleich('upload_scan', $eingang->adoptAsMedia((int) $text['id'], $admin)->get_error_code(), 'mit Plugin: ohne sauberes Ergebnis keine Übernahme');
    $ablage->setScanResult((int) $text['id'], 'clean');
    Hoch::pruefe(is_array($antwort = $eingang->adoptAsMedia((int) $text['id'], $admin)), 'sauber geprüft: übernommen', $antwort);
    Hooks::removeFilter(UploadRepository::SCAN_FILTER, $pruefer);
});

Hoch::teil('S453-10 Zähler', static function () use ($ablage, $von, $admin, $db): void {
    $zaehle = static function (): int {
        UploadInbox::forgetPending();

        return UploadInbox::pending();
    };
    Hoch::leere();
    Hoch::gleich([0, '0'], [$zaehle(), get_option(UploadInbox::OPEN_OPTION, '')], 'nichts offen: Vermerk aus');
    $vorher = (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
    $zaehle();
    $ohne = (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value - $vorher;
    $zaehle();
    $zaehle();
    $mit = (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value - $vorher - $ohne;
    Hoch::gleich($ohne, $mit, 'ohne offene Einsendungen keine Abfrage');
    $id = $von(['a.png' => Hoch::PNG]);
    Hoch::gleich(['1', 1, 1], [get_option(UploadInbox::OPEN_OPTION, ''), $zaehle(), (new BadgeProvider())->counts([BadgeProvider::PUBLIC_UPLOADS])[BadgeProvider::PUBLIC_UPLOADS] ?? null], 'eine neue Einsendung zählt, auch im Menü');
    $ablage->reject($id, $admin);
    Hoch::gleich([0, '0'], [$zaehle(), get_option(UploadInbox::OPEN_OPTION, '')], 'abgelehnt: null, Vermerk wieder aus');
});

Hoch::leere();
Hoch::stelle(['enabled' => false]);
Hoch::antworten();
