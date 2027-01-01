<?php
/** Teil von public-upload: Dateiarten, Sperrlisten und Prüfung des Inhalts (T452-30, T452-31; S453-01, S453-09, S453-11). */

declare(strict_types=1);

require __DIR__ . '/helfer.php';

use CMS\Services\Downloads\DownloadSettings;
use CMS\Services\Forms\FormSettings;
use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadText;
use CMS\Services\PublicUpload\UploadTypePolicy;

$einstellungen = PublicUploadSettings::getInstance();

Hoch::teil('T452-30 Gruppen und Endungen', static function () use ($einstellungen): void {
    Hoch::gleich([false, [], false], [$einstellungen->bool('enabled'), $einstellungen->accessModes(), $einstellungen->isEnabled()], 'ab Werk aus, kein Zugang');
    Hoch::gleich([...UploadTypePolicy::UPLOAD_GROUPS['image'], ...UploadTypePolicy::UPLOAD_GROUPS['document']], $einstellungen->allowedExtensions(), 'Vorgabe: Bilder und Dokumente');
    foreach (array_keys(UploadTypePolicy::UPLOAD_GROUPS) as $gruppe) {
        $einstellungen->save(['groups' => [$gruppe]]);
        Hoch::gleich(UploadTypePolicy::UPLOAD_GROUPS[$gruppe], $einstellungen->allowedExtensions(), "nur {$gruppe}");
        $endung = UploadTypePolicy::UPLOAD_GROUPS[$gruppe][0];
        Hoch::gleich(['', 'type'], [UploadTypePolicy::checkName("datei.{$endung}", $einstellungen->allowedExtensions()), UploadTypePolicy::checkName("datei.{$endung}", array_diff(array_merge(...array_values(UploadTypePolicy::UPLOAD_GROUPS)), UploadTypePolicy::UPLOAD_GROUPS[$gruppe]))], "{$endung}: an angenommen, aus abgelehnt");
        foreach (UploadTypePolicy::UPLOAD_GROUPS[$gruppe] as $endung) {
            Hoch::gleich(['', $gruppe], [UploadTypePolicy::blockReason($endung), UploadTypePolicy::group($endung)], "{$endung} ist wählbar und nicht gesperrt");
        }
    }
    $einstellungen->save(['groups' => ['image'], 'disabled_extensions' => ['gif', 'heic', 'exe']]);
    Hoch::gleich(['jpg', 'jpeg', 'png', 'webp', 'avif'], $einstellungen->allowedExtensions(), 'einzelne Endungen abgewählt');
    $antwort = $einstellungen->save(['extra_extensions' => '.DWG, psd; *.dwg indd']);
    Hoch::gleich([true, ['dwg', 'psd', 'indd']], [$antwort['success'], $einstellungen->get('extra_extensions')], 'weitere Endungen in jeder Schreibweise');
    Hoch::gleich(['dwg', 'psd', 'indd'], array_slice($einstellungen->allowedExtensions(), -3), 'und sie gelten');
    foreach (['php' => 'php', 'exe' => 'program', 'ps1' => 'script', 'html' => 'html', 'svg' => 'svg', 'xml' => 'xml', 'docm' => 'macro', 'htaccess' => 'server', 'library-ms' => 'xml'] as $endung => $grund) {
        $antwort = $einstellungen->save(['extra_extensions' => "dwg, .{$endung}"]);
        Hoch::gleich([false, [$endung => $grund]], [$antwort['success'], PublicUploadSettings::rejectedExtensions("dwg, .{$endung}")], "{$endung} gesperrt ({$grund})");
        Hoch::pruefe(str_contains($antwort['errors']['extra_extensions'] ?? '', $endung) && !str_contains($antwort['message'], 'public_upload'), 'mit Grund in der Meldung', $antwort);
    }
    Hoch::gleich(['dwg', 'psd', 'indd'], $einstellungen->get('extra_extensions'), 'nach einem Fehler bleibt der alte Stand');
    CMS\Services\SettingsService::getInstance()->set(PublicUploadSettings::GROUP, 'extra_extensions', ['dwg', 'php', 'docm']);
    Hoch::gleich(['dwg'], $einstellungen->get('extra_extensions'), 'eine gespeicherte gesperrte Endung gilt trotzdem nicht');
    Hoch::gleich(false, $einstellungen->save(['extra_extensions' => 'zu-lange-endung-hier'])['success'], 'ungültige Schreibweise');
    $einstellungen->save(PublicUploadSettings::DEFAULTS);
});

Hoch::teil('Downloads und Formulare behalten ihre Regeln', static function (): void {
    Hoch::gleich([['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'rtf', 'csv'], ['zip', 'rar', '7z', 'tar', 'gz'], ['jpg', 'jpeg', 'png', 'gif', 'webp'], ['mp3', 'wav', 'aac', 'flac', 'm4a'], ['mp4', 'webm', 'mov', 'mkv']],
        array_values(DownloadSettings::FILE_TYPE_GROUPS), 'Dateiarten der Downloads');
    Hoch::gleich([43, 'php', 'swf'], [count(FormSettings::BLOCKED_UPLOAD_TYPES), FormSettings::BLOCKED_UPLOAD_TYPES[0], FormSettings::BLOCKED_UPLOAD_TYPES[42]], 'Sperrliste der Formulare');
    Hoch::gleich([], array_values(array_filter(FormSettings::BLOCKED_UPLOAD_TYPES, static fn (string $endung): bool => UploadTypePolicy::blockReason($endung) === '')), 'alles davon ist auch auf der Upload-Seite gesperrt');
    $alle = array_merge(...array_values(UploadTypePolicy::BLOCKED));
    Hoch::gleich([], array_keys(array_filter(array_count_values($alle), static fn (int $zahl): bool => $zahl > 1)), 'jede gesperrte Endung hat genau einen Grund');
});

Hoch::teil('T452-31 Name und Inhalt', static function (): void {
    $ordner = CMS\Services\PrivateStorageService::getInstance()->path('exchange');
    $erlaubt = [...array_merge(...array_values(UploadTypePolicy::UPLOAD_GROUPS)), 'dwg'];
    $pruefe = static function (string $name, string $daten) use ($ordner, $erlaubt): string {
        file_put_contents($ordner . 'pruefling.tmp', $daten);

        return UploadTypePolicy::check($ordner . 'pruefling.tmp', $name, $erlaubt)['error'];
    };
    $zip = static function (array $teile) use ($ordner): string {
        $archiv = new ZipArchive();
        $archiv->open($ordner . 'archiv.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($teile as $name => $inhalt) {
            $archiv->addFromString($name, $inhalt);
        }
        $archiv->close();

        return (string) file_get_contents($ordner . 'archiv.zip');
    };
    $docx = ['[Content_Types].xml' => '<?xml version="1.0"?><Types/>', '_rels/.rels' => '<x/>', 'word/document.xml' => '<w/>'];
    $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504);
    $faelle = [
        ['bild.png', Hoch::PNG, ''],
        ['BILD.PNG', Hoch::PNG, ''],
        ['bericht.pdf', "%PDF-1.4\n%\xe2\xe3\n1 0 obj\n<<>>\nendobj\n", ''],
        ['notiz.txt', "Grüße aus dem Urlaub\n", ''],
        ['werte.csv', "a;b\n1;2\n3;4\n", ''],
        ['plan.dwg', "AC1032\0\0\0" . str_repeat("\1\2", 100), ''],
        ['brief.docx', $zip($docx), ''],
        ['archiv.zip', $zip(['a/b.php' => '<?php echo 1;']), '', 'Archive werden nicht durchsucht'],
        ['example.com.pdf', "%PDF-1.4\n%\xe2\xe3\n1 0 obj\n", '', 'Domain im Namen'],
        ['foto.jpg', "<?php echo 'hallo'; ?>\n", 'content', 'PHP als JPG'],
        ['foto.jpg', Hoch::PNG, 'content', 'PNG als JPG'],
        ['bild.php.jpg', Hoch::PNG, 'double_extension'],
        ['bild.PHP5 .png', Hoch::PNG, 'double_extension'],
        ['seite.txt', "<!DOCTYPE html>\n<html><script>alert(1)</script></html>", 'content', 'HTML als TXT'],
        ['seite.txt', "Hallo <script>alert(1)</script>", 'content', 'Skript in TXT'],
        ['seite.txt', "#!/bin/sh\nrm -rf /\n", 'content', 'Shellskript als TXT'],
        ['plan.dwg', "MZ\x90\0" . str_repeat("\0", 200), 'content', 'Programm unter eigener Endung'],
        ['plan.dwg', "\x7fELF\2\1\1" . str_repeat("\0", 200), 'content', 'Linux-Programm unter eigener Endung'],
        ['plan.dwg', "<?php system('id');", 'content', 'PHP unter eigener Endung'],
        ['brief.docx', $zip($docx + ['word/vbaProject.bin' => 'makro']), 'macro', 'Makros in DOCX'],
        ['brief.docx', $zip($docx + ['word/vbaProject.bin' => 'makro']) . str_repeat('x', 1048576), 'macro', 'Makros über Blockgrenzen'],
        ['brief.docx', str_repeat('x', 1048570) . 'vbaProject.bin', 'content', 'DOCX ohne Archivkopf'],
        ['brief.odt', $zip(['mimetype' => 'application/vnd.oasis.opendocument.text', 'Basic/script-lc.xml' => '<x/>']), 'macro', 'Makros in ODT'],
        ['plan.dwg', $zip($docx + ['word/vbaProject.bin' => 'makro']), 'macro', 'Makros unter eigener Endung'],
        ['alt.doc', $ole . "_\0V\0B\0A\0_\0P\0R\0O\0J\0E\0C\0T\0", 'macro', 'Makros im alten Format'],
        ['brief.docm', $zip($docx), 'blocked'],
        ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>', 'blocked'],
        ['.htaccess', "Options +ExecCGI\n", 'blocked'],
        ['web.config', '<configuration/>', 'blocked'],
        ['leer.txt', '', 'empty'],
        ['ohne', 'x', 'no_extension'],
        ['lied.ogg', 'OggS', 'type'],
        ['kurz.txt', 'x', ''],
        ['gleichform.txt', str_repeat("Zeile\n", 1200000), '', 'gleichförmiger Text, den finfo falsch erkennt'],
        ['daten.txt', "\x01\x02Zeile\x00" . str_repeat("\x03", 200), 'content', 'Binärdaten als TXT'],
        ['daten.txt', '{"a": [1, 2]}', '', 'JSON als TXT'],
        ['plan.dwg', "8BPS\0\1" . str_repeat("\0", 50) . '<?xml version="1.0"?><x/>', '', 'Binärdatei mit XML-Angaben'],
    ];
    foreach ($faelle as $fall) {
        [$name, $daten, $soll] = $fall;
        Hoch::gleich($soll, $pruefe($name, $daten), ($fall[3] ?? $name) . ($soll === '' ? ': angenommen' : ': abgelehnt (' . $soll . ')'));
    }
    unlink($ordner . 'pruefling.tmp');
    unlink($ordner . 'archiv.zip');
});

Hoch::teil('S453-09 Namen und Texte', static function (): void {
    Hoch::gleich('Rechnunggpj.exe', UploadText::fileName("Rechnung\u{202E}gpj.exe"), 'Schreibrichtung im Dateinamen entfernt');
    Hoch::gleich(['passwd', 'c.txt', 'a_b.txt', '_script_alert(1)_.txt'], [UploadText::fileName('../../etc/passwd'), UploadText::fileName('C:\\x\\c.txt'), UploadText::fileName("a\0b.txt"), UploadText::fileName('<script>alert(1)<.txt')], 'Pfade und Steuerzeichen');
    $lang = UploadText::fileName(str_repeat('ä', 300) . '.pdf');
    Hoch::gleich([190, true], [mb_strlen($lang), str_ends_with($lang, 'ä.pdf')], 'langer Name behält die Endung');
    Hoch::gleich(["Hallo\nWelt", 'Hallo Welt', 'ab', "👩\u{200D}🚀"], [UploadText::clean("Hallo\r\nWelt\x07", 100, true), UploadText::clean("Hallo\r\nWelt", 100), UploadText::clean("a\u{202E}\u{200B}b", 100), UploadText::clean("👩\u{200D}🚀", 100)], 'Nachricht behält Zeilen, Name ist einzeilig, Emoji bleiben');
    Hoch::gleich(['50 MB', '1,5 GB', '1.5 GB', '512 Byte'], [UploadText::bytes(52428800), UploadText::bytes(1610612736, 'de'), UploadText::bytes(1610612736, 'en'), UploadText::bytes(512)], 'Größen lesbar');
});

Hoch::antworten();
