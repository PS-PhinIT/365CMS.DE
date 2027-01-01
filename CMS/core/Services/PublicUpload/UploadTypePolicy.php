<?php
/**
 * Dateiarten beim Hochladen (4.5.2): Gruppen, Sperrlisten und Inhaltstypen, gemeinsam für Upload-Seite, Downloads und Formulare.
 *
 * `GROUPS`, `BASE_BLOCKED`, `MIME_TYPES` und `DANGEROUS_MIME` gelten auch für Downloads (`DownloadSettings::FILE_TYPE_GROUPS`) und
 * Formulare (`FormSettings::BLOCKED_UPLOAD_TYPES`, `FormUploadService`). Die Upload-Seite nimmt Dateien von Fremden an und prüft strenger:
 * `UPLOAD_GROUPS`, `BLOCKED` mit Grund, `check()`.
 *
 * Archive werden weder entpackt noch durchsucht. Bei Office-Dateien sucht `check()` im Rohtext nach den Namen der Makro-Teile.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadTypePolicy
{
    /** Wählbare Dateiarten der Downloads (Teilmenge der MediaService-Typkarte). */
    public const GROUPS = [
        'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'rtf', 'csv'],
        'archive' => ['zip', 'rar', '7z', 'tar', 'gz'],
        'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
        'audio' => ['mp3', 'wav', 'aac', 'flac', 'm4a'],
        'video' => ['mp4', 'webm', 'mov', 'mkv'],
    ];

    /** Gruppen der Upload-Seite in der Reihenfolge der Oberfläche. */
    public const UPLOAD_GROUPS = [
        'image' => [...self::GROUPS['image'], 'avif', 'heic'],
        'document' => [...self::GROUPS['document'], 'odt', 'ods', 'odp'],
        'video' => self::GROUPS['video'],
        'archive' => self::GROUPS['archive'],
        'audio' => self::GROUPS['audio'],
    ];

    /** Endungen, die auch Formulare nie annehmen. */
    public const BASE_BLOCKED = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash',
        'exe', 'com', 'bat', 'cmd', 'msi', 'dll', 'js', 'mjs', 'jsp', 'asp', 'aspx', 'html', 'htm', 'xhtml', 'shtml', 'svg',
        'svgz', 'xml', 'htaccess', 'htpasswd', 'ini', 'jar', 'vbs', 'ps1', 'scr', 'hta', 'swf',
    ];

    /** Nie wählbare Endungen der Upload-Seite nach Grund; der Text dazu steht unter `public_upload.blocked.<grund>`. */
    public const BLOCKED = [
        'php' => ['php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'php9', 'phpt', 'phtml', 'phar', 'pht', 'phps', 'inc'],
        'script' => ['cgi', 'pl', 'pm', 'py', 'pyc', 'pyw', 'rb', 'sh', 'bash', 'zsh', 'ksh', 'csh', 'fish', 'js', 'mjs', 'cjs', 'jse', 'jsp', 'jspx', 'asp', 'aspx', 'asa', 'ashx',
            'asmx', 'cer', 'cfm', 'vbs', 'vbe', 'vb', 'wsf', 'wsh', 'wsc', 'ps1', 'ps1xml', 'psm1', 'psd1', 'hta', 'lua', 'applescript', 'scpt', 'ahk', 'swf', 'wasm'],
        'program' => ['exe', 'com', 'bat', 'cmd', 'msi', 'msix', 'msixbundle', 'appx', 'appxbundle', 'msp', 'mst', 'dll', 'sys', 'drv', 'ocx', 'cpl', 'scr', 'pif', 'gadget', 'jar', 'war', 'ear', 'class', 'jnlp',
            'apk', 'aab', 'ipa', 'xapk', 'app', 'dmg', 'pkg', 'deb', 'rpm', 'appimage', 'run', 'bin', 'elf', 'so', 'dylib', 'out', 'command', 'workflow', 'reg', 'inf', 'lnk', 'url',
            'website', 'webloc', 'desktop', 'scf', 'chm', 'hlp', 'application', 'iso', 'img', 'vhd', 'vhdx', 'one', 'xll', 'cab'],
        'html' => ['html', 'htm', 'xhtml', 'xht', 'shtml', 'shtm', 'stm', 'mht', 'mhtml', 'htc'],
        'svg' => ['svg', 'svgz'],
        'xml' => ['xml', 'xsl', 'xslt', 'xsd', 'dtd', 'rss', 'atom', 'library-ms', 'searchms', 'wdl'],
        'macro' => ['docm', 'dotm', 'dot', 'xlsm', 'xltm', 'xlsb', 'xlam', 'xla', 'xlt', 'xlm', 'xlw', 'slk', 'iqy', 'pptm', 'potm', 'ppam', 'ppa', 'ppsm', 'sldm', 'pot', 'accdb', 'accde', 'mdb', 'mde', 'adp'],
        'server' => ['htaccess', 'htpasswd', 'htgroup', 'htdigest', 'ini', 'config', 'conf', 'cnf', 'env'],
    ];

    /** Dateinamen des Servers, unabhängig von der Endung. */
    private const SERVER_NAMES = ['htaccess', 'htpasswd', '.htaccess', '.htpasswd', 'web.config', '.user.ini', 'user.ini', 'php.ini', '.env'];

    /** Als innerer Namensteil unauffällig: „example.com.pdf“, „export.xml.zip“, „ablauf.run.pdf“. */
    private const HARMLESS_INSIDE = ['com', 'xml', 'ini', 'config', 'conf', 'url', 'app', 'run', 'out', 'bin', 'one', 'img', 'website', 'application', 'command', 'workflow', 'desktop', 'class', 'inc', 'vb', 'pl', 'so', 'rss', 'atom', 'dot', 'pot', 'env'];

    /** Erwartete MIME-Typen je Endung (finfo-Ergebnis), wie bisher in Formularen. Unbekannte Endungen: nur Sperrliste. */
    public const MIME_TYPES = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg', 'image/pjpeg'],
        'jpeg' => ['image/jpeg', 'image/pjpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif'],
        'heic' => ['image/heic', 'image/heif'],
        'txt' => ['text/plain'],
        'csv' => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'],
        'rtf' => ['text/rtf', 'application/rtf'],
        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/cdfv2', 'application/x-ole-storage'],
        'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/cdfv2', 'application/x-ole-storage'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/cdfv2', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
        'odp' => ['application/vnd.oasis.opendocument.presentation', 'application/zip'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
        'mp3' => ['audio/mpeg'],
        'mp4' => ['video/mp4'],
    ];

    /** Zusätzlich auf der Upload-Seite; Formulare prüfen diese Endungen wie bisher nur gegen die Sperrliste. */
    private const UPLOAD_MIME_TYPES = [
        'mp4' => ['video/mp4', 'video/x-m4v', 'video/quicktime'],
        'mp3' => ['audio/mpeg', 'audio/mp3'],
        'webm' => ['video/webm', 'audio/webm'],
        'mov' => ['video/quicktime', 'video/mp4'],
        'mkv' => ['video/x-matroska', 'application/x-matroska'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        'aac' => ['audio/aac', 'audio/x-aac', 'audio/x-hx-aac-adts'],
        'flac' => ['audio/flac', 'audio/x-flac'],
        'm4a' => ['audio/m4a', 'audio/x-m4a', 'audio/mp4', 'video/mp4'],
        'rar' => ['application/x-rar-compressed', 'application/vnd.rar', 'application/x-rar'],
        '7z' => ['application/x-7z-compressed'],
        'tar' => ['application/x-tar', 'application/x-gtar'],
        'gz' => ['application/gzip', 'application/x-gzip'],
    ];

    /** Aktive Inhalte, die unter keiner Endung angenommen werden. */
    public const DANGEROUS_MIME = [
        'text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/javascript', 'text/javascript',
        'application/x-php', 'text/x-php', 'application/x-httpd-php', 'application/x-msdownload',
        'application/x-dosexec', 'application/x-executable', 'application/x-sharedlib', 'application/x-sh',
        'text/x-shellscript', 'application/java-archive', 'application/x-mach-binary', 'text/xml', 'application/xml',
    ];

    private const UPLOAD_DANGEROUS_MIME = [
        'application/vnd.microsoft.portable-executable', 'application/x-pie-executable', 'application/x-object', 'application/x-elf',
        'application/x-msi', 'application/x-ms-shortcut', 'application/x-java-applet', 'application/x-shockwave-flash', 'application/vnd.adobe.flash.movie',
        'application/vnd.android.package-archive', 'application/x-debian-package', 'application/vnd.debian.binary-package', 'application/x-rpm',
        'application/x-perl', 'text/x-perl', 'text/x-python', 'text/x-script.python', 'text/x-ruby', 'text/x-msdos-batch', 'application/x-bat', 'application/x-wine-extension-ini',
        'application/vnd.ms-word.document.macroenabled.12', 'application/vnd.ms-excel.sheet.macroenabled.12', 'application/vnd.ms-powerpoint.presentation.macroenabled.12',
    ];

    private const OOXML = ['docx', 'xlsx', 'pptx'];
    private const ODF = ['odt', 'ods', 'odp'];
    private const OLE = ['doc', 'xls', 'ppt'];

    /** Teile einer Office-Datei mit Makros: VBA-Projekt (OOXML), VBA-Speicher in UTF-16 (altes Format), Basic-Bibliothek (OpenDocument). */
    private const MACRO_MARKS = ['vbaProject.bin', "_\0V\0B\0A\0_\0P\0R\0O\0J\0E\0C\0T\0", 'Basic/script-lc.xml'];

    private const HEAD_PATTERN = '/<\?php|<\?=|<\?xml|<!doctype\s+(?:html|svg)|<(?:script|html|head|body|svg|iframe|object|embed)[\s>]/i';

    private function __construct()
    {
    }

    public static function extension(string $name): string
    {
        return strtolower(trim((string) pathinfo($name, PATHINFO_EXTENSION)));
    }

    /** Endung aus einer Eingabe wie „.DWG“ oder „*.dwg“; '' bei allem, was keine Endung ist. */
    public static function normalizeExtension(mixed $value): string
    {
        $value = is_scalar($value) ? strtolower(ltrim(trim((string) $value), '.*')) : '';

        return preg_match('/^[a-z0-9]{1,10}$/D', $value) === 1 ? $value : '';
    }

    /**
     * Warum die Endung nie wählbar ist: Schlüssel aus `BLOCKED`, sonst ''.
     */
    public static function blockReason(string $extension): string
    {
        $extension = strtolower(ltrim(trim($extension), '.*'));
        foreach (self::BLOCKED as $reason => $extensions) {
            if (in_array($extension, $extensions, true)) {
                return $reason;
            }
        }

        return in_array($extension, self::BASE_BLOCKED, true) ? 'script' : '';
    }

    public static function group(string $extension): string
    {
        foreach (self::UPLOAD_GROUPS as $group => $extensions) {
            if (in_array($extension, $extensions, true)) {
                return $group;
            }
        }

        return '';
    }

    /**
     * Prüft nur den Namen. Für den Start eines Uploads, bevor Daten ankommen.
     *
     * @param list<string> $allowed erlaubte Endungen
     * @return string Fehlercode ohne Vorsatz (`type`, `blocked`, `double_extension`, `no_extension`) oder ''
     */
    public static function checkName(string $name, array $allowed): string
    {
        $lower = strtolower(trim($name));
        if (in_array($lower, self::SERVER_NAMES, true)) {
            return 'blocked';
        }
        $parts = array_map(trim(...), explode('.', $lower));
        $extension = count($parts) > 1 ? (string) array_pop($parts) : '';
        if ($extension === '') {
            return 'no_extension';
        }
        if (self::blockReason($extension) !== '') {
            return 'blocked';
        }
        foreach (array_slice($parts, 1) as $inner) {
            if (!in_array($inner, self::HARMLESS_INSIDE, true) && self::blockReason($inner) !== '') {
                return 'double_extension';
            }
        }

        return in_array($extension, $allowed, true) ? '' : 'type';
    }

    /**
     * Prüft Name und Inhalt einer vollständigen Datei.
     *
     * @param list<string> $allowed
     * @return array{error: string, mime: string} `error` wie checkName(), dazu `empty`, `content` und `macro`; '' = in Ordnung
     */
    public static function check(string $path, string $name, array $allowed): array
    {
        $error = self::checkName($name, $allowed);
        if ($error !== '') {
            return ['error' => $error, 'mime' => ''];
        }
        clearstatcache(true, $path);
        if (!is_file($path) || (int) @filesize($path) < 1) {
            return ['error' => 'empty', 'mime' => ''];
        }
        $mime = self::detectMime($path);
        $head = (string) @file_get_contents($path, false, null, 0, 4096);
        if (str_contains($mime, 'macroenabled')) {
            return ['error' => 'macro', 'mime' => $mime];
        }
        if ($mime === '' || in_array($mime, self::DANGEROUS_MIME, true) || in_array($mime, self::UPLOAD_DANGEROUS_MIME, true)
            || str_starts_with($head, "\x7fELF") || str_starts_with($head, '#!')) {
            return ['error' => 'content', 'mime' => $mime];
        }

        $extension = self::extension($name);
        $expected = self::UPLOAD_MIME_TYPES[$extension] ?? self::MIME_TYPES[$extension] ?? null;
        // Für reinen Text nennt finfo je nach Inhalt auch `text/csv`, `text/x-c` oder `application/json`.
        $text = in_array($extension, ['txt', 'csv'], true) && (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/x-ndjson'], true)
            // Sehr kurze und manche gleichförmige Texte erkennt finfo nicht oder falsch.
            || (!in_array($mime, array_merge(...array_values(self::MIME_TYPES)), true) || $mime === 'application/octet-stream') && self::isPlainText($head));
        if ($text && !str_starts_with($mime, 'text/')) {
            $mime = 'text/plain';
        }
        if ($expected !== null && !$text && !in_array($mime, $expected, true)) {
            return ['error' => 'content', 'mime' => $mime];
        }
        // finfo erkennt Skripte in Textdateien nicht immer; bei unbekannten Endungen gibt es keinen erwarteten Typ.
        // Binärdateien wie PSD enthalten oft XML-Angaben; dort zählt nur der Anfang.
        $active = preg_match(self::HEAD_PATTERN, str_contains($head, "\0") ? substr($head, 0, 16) : $head) === 1;
        if (($expected === null || $text || str_starts_with($mime, 'text/')) && ($active || ($expected === null && str_starts_with($head, 'MZ')))) {
            return ['error' => 'content', 'mime' => $mime];
        }
        $office = [...self::OOXML, ...self::ODF, ...self::OLE];
        if (in_array($extension, $office, true)) {
            $signature = in_array($extension, self::OLE, true) ? "\xD0\xCF\x11\xE0" : "PK\x03\x04";
            if (!str_starts_with($head, $signature)) {
                return ['error' => 'content', 'mime' => $mime];
            }
        }
        $mayHaveMacros = in_array($extension, $office, true)
            || ($expected === null && (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "\xD0\xCF\x11\xE0")));
        if ($mayHaveMacros && self::containsMacros($path)) {
            return ['error' => 'macro', 'mime' => $mime];
        }

        return ['error' => '', 'mime' => $mime];
    }

    /** Gültiges UTF-8 ohne Steuerzeichen; ein am Blockende abgeschnittenes Zeichen zählt nicht. */
    private static function isPlainText(string $head): bool
    {
        $head = (string) preg_replace('/[\xC2-\xF4][\x80-\xBF]{0,2}$/D', '', $head);

        return $head !== '' && preg_match('/^[^\x00-\x08\x0B\x0E-\x1F\x7F]+$/Du', $head) === 1;
    }

    /** Sucht blockweise, ohne die Datei zu entpacken oder ganz zu laden. */
    private static function containsMacros(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return true;
        }
        $overlap = max(array_map(strlen(...), self::MACRO_MARKS)) - 1;
        $tail = '';
        try {
            while (!feof($handle)) {
                $block = (string) fread($handle, 1048576);
                foreach (self::MACRO_MARKS as $mark) {
                    if (str_contains($tail . $block, $mark)) {
                        return true;
                    }
                }
                $tail = substr($tail . $block, -$overlap);
            }
        } finally {
            fclose($handle);
        }

        return false;
    }

    public static function detectMime(string $path): string
    {
        if (!is_file($path)) {
            return '';
        }
        if (class_exists(\finfo::class)) {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

            return is_string($mime) ? strtolower($mime) : '';
        }
        if (function_exists('mime_content_type')) {
            return strtolower((string) mime_content_type($path));
        }

        return '';
    }
}
