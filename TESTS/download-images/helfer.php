<?php
/** Teil von download-images: Bestand anlegen, Formulare der Verwaltung ausfüllen. */

declare(strict_types=1);

final class Bilder
{
    public readonly PDO $pdo;
    public readonly string $admin;
    /** Redakteurin mit allen Rechten für Downloads und Medien, aber ohne Zugang als Administratorin. */
    public readonly string $dora;
    public readonly string $ordner;
    /** Zielseite des letzten abgesendeten Formulars. */
    public string $seite = '';

    public function __construct(public readonly LiveSite $site)
    {
        $this->pdo = $site->pdo();
        $this->eigenesTheme();
        $this->admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
        $this->ordner = $site->dir . '/private/pruefbilder';
        mkdir($this->ordner);
        $site->createUser('dora', 'Bilder-Kennwort-7!dora', 'editor');
        foreach (['manage_downloads' => true, 'media.view' => true, 'media.upload' => true] as $recht => $an) {
            $site->grant('editor', $recht, $an);
        }
        $this->dora = (string) $site->login('dora', 'Bilder-Kennwort-7!dora');
    }

    /** Theme mit eigenen Vorlagen für 4.5.2. Vor dem ersten Aufruf: Der Server merkt sich aufgelöste Verknüpfungen. */
    private function eigenesTheme(): void
    {
        $themes = $this->site->dir . '/themes';
        $quelle = (string) readlink($themes);
        unlink($themes);
        mkdir($themes);
        foreach (['cms-default', 'eigenes-theme'] as $ziel) {
            exec('cp -r ' . escapeshellarg($quelle . '/cms-default') . ' ' . escapeshellarg($themes . '/' . $ziel));
        }
        // Die Verwaltung eines zweiten Themes mit denselben Funktionsnamen ließe sich nicht laden.
        rename($themes . '/eigenes-theme/admin', $this->site->dir . '/private/ohne-verwaltung');
        foreach (['/partials/download', '/downloads'] as $ordner) {
            is_dir($themes . '/eigenes-theme' . $ordner) || mkdir($themes . '/eigenes-theme' . $ordner, 0755, true);
        }
        copy(__DIR__ . '/vorlagen/featured.php', $themes . '/eigenes-theme/partials/download/featured.php');
        copy(__DIR__ . '/vorlagen/single.php', $themes . '/eigenes-theme/downloads/single.php');
    }

    public function einfuegen(string $tabelle, array $werte): int
    {
        $this->pdo->prepare("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

        return (int) $this->pdo->lastInsertId();
    }

    public function download(string $titel, string $slug, array $mehr = []): int
    {
        $id = $this->einfuegen('downloads_items', $mehr + ['title' => $titel, 'slug' => $slug, 'summary' => 'Kurztext ' . $titel, 'description' => '', 'status' => 'published', 'access_level' => 'public', 'published_at' => '2026-03-01 08:00:00']);
        $this->einfuegen('downloads_versions', ['download_id' => $id, 'version' => '1.0', 'status' => 'current', 'current_flag' => 1, 'external_url' => 'https://example.com/' . $slug . '.zip', 'file_name' => $slug . '.zip']);

        return $id;
    }

    /** Bilddatei in uploads/; Pfad ab `/uploads/`. */
    public function medium(string $pfad, int $breite = 64, int $hoehe = 40): string
    {
        $ziel = $this->site->dir . '/uploads/' . $pfad;
        is_dir(dirname($ziel)) || mkdir(dirname($ziel), 0755, true);
        file_put_contents($ziel, self::bild(pathinfo($pfad, PATHINFO_EXTENSION), $breite, $hoehe));

        return '/uploads/' . $pfad;
    }

    public static function bild(string $endung, int $breite = 64, int $hoehe = 40, int $farbe = 0x3366aa): string
    {
        $bild = imagecreatetruecolor($breite, $hoehe);
        imagefill($bild, 0, 0, $farbe);
        imagestring($bild, 3, 4, 4, "{$breite}x{$hoehe}", 0xffffff);
        ob_start();
        match ($endung) {
            'png' => imagepng($bild),
            'webp' => imagewebp($bild),
            'gif' => imagegif($bild),
            default => imagejpeg($bild, null, 85),
        };

        return (string) ob_get_clean();
    }

    /** JPEG mit Angaben der Kamera und zum Aufnahmeort. */
    public static function foto(): string
    {
        $jpeg = self::bild('jpg', 90, 60);
        $segment = static fn (string $daten): string => "\xFF\xE1" . pack('n', strlen($daten) + 2) . $daten;
        $exif = "Exif\0\0II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 0x010F, 2, 13, 26) . pack('V', 0) . "GEHEIMKAMERA\0";

        return substr($jpeg, 0, 2) . $segment($exif) . $segment("http://ns.adobe.com/xap/1.0/\0<x:xmpmeta xmlns:x=\"adobe:ns:meta/\">GPSORT 47.6</x:xmpmeta>") . substr($jpeg, 2);
    }

    /** PNG, das wenige Byte groß ist und 30000 mal 30000 Pixel angibt. */
    public static function riesigesPng(): string
    {
        $stueck = static fn (string $art, string $daten): string => pack('N', strlen($daten)) . $art . $daten . pack('N', crc32($art . $daten));

        return "\x89PNG\r\n\x1a\n" . $stueck('IHDR', pack('NN', 30000, 30000) . "\x08\x02\0\0\0") . $stueck('IDAT', (string) gzcompress(str_repeat("\0", 1000))) . $stueck('IEND', '');
    }

    /** Datei zum Hochladen. */
    public function datei(string $name, string $inhalt): CURLFile
    {
        $pfad = $this->ordner . '/' . bin2hex(random_bytes(6));
        file_put_contents($pfad, $inhalt);

        return new CURLFile($pfad, 'application/octet-stream', $name);
    }

    /** Ein Formular der Verwaltung absenden. @return string Meldungen der Zielseite als Text */
    public function sende(string $adresse, string $aktion, array $felder, ?string $wer = null): string
    {
        $wer ??= $this->admin;
        $seite = $this->site->request($adresse, $wer)['body'];
        $antwort = $this->site->request($adresse, $wer, $felder + ['csrf_token' => self::token($seite, $aktion), 'action' => $aktion]);
        $ziel = (string) preg_replace('~^https?://[^/]+~', '', $antwort['location']);

        $this->seite = $antwort['status'] === 303 && $ziel !== '' ? $this->site->request($ziel, $wer)['body'] : '';

        return $this->seite !== '' ? self::meldung($this->seite) : 'Status ' . $antwort['status'];
    }

    /** Token des Formulars, das `$aktion` auslöst. */
    private static function token(string $seite, string $aktion): string
    {
        foreach (array_slice(explode('<form ', $seite), 1) as $form) {
            if (str_contains($form, 'name="action" value="' . $aktion . '"')) {
                return LiveSite::csrfToken($form);
            }
        }

        return '';
    }

    public static function meldung(string $seite): string
    {
        preg_match_all('~<div class="alert cms-admin-alert.*?</div>\s*(?:<ul.*?</ul>)?~s', $seite, $treffer);

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $treffer[0])), ENT_QUOTES)));
    }

    public function bilderSeite(int $id): string
    {
        return '/admin/downloads?action=edit&id=' . $id . '&section=images';
    }

    /** Abschnitt „Bilder“ eines Downloads speichern. */
    public function speichere(int $id, array $felder, ?string $wer = null): string
    {
        return $this->sende($this->bilderSeite($id), 'save_images', $felder + ['id' => (string) $id], $wer);
    }

    /** @return list<string> Pfade der Screenshots in ihrer Reihenfolge */
    public function screenshots(int $id): array
    {
        return $this->pdo->query('SELECT path FROM cms_downloads_images WHERE download_id = ' . $id . ' ORDER BY sort_order, id')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<int> */
    public function nummern(int $id): array
    {
        return array_map('intval', $this->pdo->query('SELECT id FROM cms_downloads_images WHERE download_id = ' . $id . ' ORDER BY sort_order, id')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function wert(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    public function einstellung(string $name, string $wert): void
    {
        $this->site->runPhp("require_once ABSPATH . 'includes/functions.php'; CMS\\Services\\Downloads\\DownloadSettings::getInstance()->save([" . var_export($name, true) . ' => ' . var_export($wert, true) . ']);');
    }

    /** @return list<string> Dateien im Ordner der hochgeladenen Bilder */
    public function abgelegt(): array
    {
        return array_map('basename', array_filter(glob($this->site->dir . '/uploads/download-bilder/*') ?: [], 'is_file'));
    }
}
