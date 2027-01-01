<?php
/** Teil von public-upload: Helfer der Teile, die im Prozess der Testinstallation laufen. */

declare(strict_types=1);

use CMS\Auth;
use CMS\Database;
use CMS\Hooks;
use CMS\Services\Forms\FormSpamGuard;
use CMS\Services\Media\ChunkedUploadService;
use CMS\Services\Media\LocalUploadSource;
use CMS\Services\PrivateStorageService;
use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadAccess;
use CMS\Services\PublicUpload\UploadIntake;
use CMS\Services\PublicUpload\UploadRepository;
use CMS\Services\Security\CaptchaService;

\CMS\Bootstrap::instance();
// Das Captcha speichert seine Aufgabe nur in einer laufenden Sitzung.
session_status() === PHP_SESSION_ACTIVE || session_start(['use_cookies' => 0, 'cache_limiter' => '', 'save_path' => ABSPATH . 'cache']);
Hoch::adresse('203.0.113.7');
Hooks::addFilter(FormSpamGuard::CAPTCHA_PROVIDER_FILTER, static fn (): string => 'math');

final class Hoch
{
    public const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\1\0\0\0\1\x08\6\0\0\0\x1f\x15\xc4\x89\0\0\0\rIDATx\x9cc\xf8\xcf\xc0\0\0\3\1\1\0\x18\xdd\x8d\xb0\0\0\0\0IEND\xaeB`\x82";

    /** @var list<array{string, bool, string, string}> */
    public static array $pruefungen = [];
    private static string $abschnitt = '';
    /** Freier Platz, den UploadIntake sieht; null = echter. */
    public static ?float $frei = null;

    public static function teil(string $abschnitt, Closure $pruefungen): void
    {
        self::$abschnitt = $abschnitt;
        self::neueSitzung();
        self::ohneBegrenzung();
        self::$frei = null;
        try {
            $pruefungen();
        } catch (Throwable $e) {
            self::pruefe(false, 'Ausnahme ' . $e::class . ': ' . $e->getMessage(), $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
        }
    }

    public static function pruefe(bool $ok, string $text, mixed $detail = ''): void
    {
        self::$pruefungen[] = [self::$abschnitt, $ok, $text, $ok ? '' : mb_substr(is_string($detail) ? $detail : (string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 1800)];
    }

    public static function gleich(mixed $soll, mixed $ist, string $text): void
    {
        self::pruefe($soll === $ist, $text, ['soll' => $soll, 'ist' => $ist]);
    }

    public static function antworten(): never
    {
        echo '@@' . json_encode(self::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
        exit;
    }

    public static function neueSitzung(): void
    {
        $_SESSION = [];
        self::als(null);
    }

    public static function als(?string $konto): int
    {
        $nutzer = $konto === null ? null : Database::instance()->get_row('SELECT * FROM cms_users WHERE username = ?', [$konto]);
        (new ReflectionProperty(Auth::class, 'currentUser'))->setValue(Auth::instance(), $nutzer);

        return (int) ($nutzer->id ?? 0);
    }

    public static function adresse(string $ip): void
    {
        $_SERVER['REMOTE_ADDR'] = $ip;
        \CMS\Services\TrustedProxyService::reset();
    }

    public static function ohneBegrenzung(): void
    {
        Database::instance()->execute('DELETE FROM cms_login_attempts');
    }

    /** Einstellungen ab Vorgabe, Seite an; `password` setzt ein Passwort. */
    public static function stelle(array $werte): void
    {
        $antwort = PublicUploadSettings::getInstance()->save($werte + PublicUploadSettings::DEFAULTS + ['confirm_open' => '1'], '');
        // Zum Einschalten braucht es einen Zugang; die Vorgabe hat keinen.
        if (($werte['enabled'] ?? true) !== false) {
            $antwort = PublicUploadSettings::getInstance()->save(['enabled' => '1'] + $werte + ['confirm_open' => '1']);
        }
        if (!$antwort['success']) {
            throw new RuntimeException('Einstellungen: ' . json_encode($antwort, JSON_UNESCAPED_UNICODE));
        }
    }

    public static function annahme(): UploadIntake
    {
        return new UploadIntake(Database::instance(), PublicUploadSettings::getInstance(), UploadAccess::getInstance(), UploadRepository::getInstance(), ChunkedUploadService::getInstance(),
            static fn (): float => self::$frei ?? 1e15);
    }

    /** Eine Anfrage des Skripts, mit frischem Prüfwert. */
    public static function ruf(string $action, array $post = [], array $files = [], string $sprache = 'de'): array
    {
        return self::annahme()->handle(['action' => $action, 'csrf_token' => UploadIntake::csrfToken()] + $post, $files, $sprache);
    }

    /** Gültige Angaben für `begin`, bei „Offen für alle“ mit gelöstem Captcha. */
    public static function angaben(array $mehr = []): array
    {
        $post = [FormSpamGuard::TIME_FIELD => FormSpamGuard::timestampToken(UploadIntake::FORM_KEY, time() - 10), 'consent' => '1'];
        $zugang = UploadAccess::getInstance()->grant();
        if ($zugang?->captchaRequired) {
            preg_match('/name="cms_captcha_id" value="([0-9a-f]+)"/', UploadIntake::captchaHtml($zugang), $treffer);
            $post[CaptchaService::FIELD_ID] = $treffer[1] ?? '';
            $post[CaptchaService::FIELD_ANSWER] = (string) self::loesung($_SESSION['cms_captcha'] ?? [], $treffer[1] ?? '');
        }

        return $mehr + $post;
    }

    private static function loesung(mixed $werte, string $id): int
    {
        foreach (is_array($werte) ? $werte : [] as $schluessel => $wert) {
            if ($schluessel === $id) {
                return (int) ($wert['private']['answer'] ?? 0);
            }
            if (is_array($wert) && ($tiefer = self::loesung($wert, $id)) !== 0) {
                return $tiefer;
            }
        }

        return 0;
    }

    /** Teilstück, wie es PHP nach einer Anfrage bereitlegt. */
    public static function stueck(string $daten): array
    {
        $pfad = PrivateStorageService::getInstance()->path('exchange') . bin2hex(random_bytes(8)) . '.tmp';
        file_put_contents($pfad, $daten);
        LocalUploadSource::trust($pfad);

        return ['chunk' => ['name' => 'blob', 'type' => '', 'tmp_name' => $pfad, 'error' => UPLOAD_ERR_OK, 'size' => strlen($daten)]];
    }

    /** Eine ganze Datei hochladen; Antwort des letzten Schritts, dazu `id`. */
    public static function datei(string $vorgang, string $name, string $daten): array
    {
        $start = self::ruf('start', ['draft' => $vorgang, 'name' => $name, 'size' => strlen($daten)]);
        if (!$start['success']) {
            return $start;
        }
        $stand = ['offset' => 0];
        foreach (str_split($daten, 4 * 1024 * 1024) as $stueck) {
            $stand = self::ruf('append', ['draft' => $vorgang, 'id' => $start['id'], 'offset' => $stand['offset'], 'sha256' => hash('sha256', $stueck)], self::stueck($stueck));
            if (!$stand['success']) {
                return $stand;
            }
        }

        return $stand + ['id' => $start['id']];
    }

    /** @param array<string, string> $dateien Name => Inhalt */
    public static function sende(array $dateien = ['bild.png' => self::PNG], array $angaben = []): array
    {
        $beginn = self::ruf('begin', self::angaben($angaben));
        if (!$beginn['success']) {
            return $beginn;
        }
        foreach ($dateien as $name => $daten) {
            $antwort = self::datei($beginn['draft'], (string) $name, $daten);
            if (!$antwort['success']) {
                return $antwort + ['draft' => $beginn['draft']];
            }
        }

        return self::ruf('complete', ['draft' => $beginn['draft']]) + ['draft' => $beginn['draft']];
    }

    /** JPEG 40 x 20 mit Kamera (EXIF) und einem Standort (XMP), beide als Klartext auffindbar. */
    public static function foto(): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(40, 20), null, 90);
        $jpeg = (string) ob_get_clean();
        $segment = static fn (string $daten): string => "\xff\xe1" . pack('n', strlen($daten) + 2) . $daten;
        $exif = "Exif\0\0II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 0x010F, 2, 13, 26) . pack('V', 0) . "GEHEIMKAMERA\0";

        return substr($jpeg, 0, 2) . $segment($exif) . $segment("http://ns.adobe.com/xap/1.0/\0<x:xmpmeta xmlns:x=\"adobe:ns:meta/\">GPSORT 47.6</x:xmpmeta>") . substr($jpeg, 2);
    }

    /** Kleine Datei, die als 30000 x 30000 Pixel gilt. */
    public static function riesigesPng(): string
    {
        $kopf = 'IHDR' . pack('NN', 30000, 30000) . "\x08\6\0\0\0";

        return substr(self::PNG, 0, 12) . $kopf . pack('N', crc32($kopf)) . substr(self::PNG, 33);
    }

    /** ID einer Einsendung nach ihrer Vorgangsnummer. */
    public static function id(array $antwort): int
    {
        return (int) self::wert('SELECT id FROM cms_upload_submissions WHERE reference = ?', [$antwort['reference'] ?? '']);
    }

    public static function wert(string $sql, array $werte = []): mixed
    {
        return Database::instance()->get_var($sql, $werte);
    }

    /** @return array{int, int, int, int} Einsendungen, Dateien, Ordner im Eingang, offene Teile */
    public static function bestand(): array
    {
        $privat = PrivateStorageService::getInstance()->root();

        return [(int) self::wert('SELECT COUNT(*) FROM cms_upload_submissions'), (int) self::wert('SELECT COUNT(*) FROM cms_upload_files'),
            count(glob($privat . 'public-uploads/*', GLOB_ONLYDIR) ?: []), count(glob($privat . 'upload-parts/*.{part,json,tmp}', GLOB_BRACE) ?: [])];
    }

    public static function leere(): void
    {
        foreach (Database::instance()->get_col('SELECT id FROM cms_upload_submissions') as $id) {
            UploadRepository::getInstance()->delete((int) $id);
        }
        Database::instance()->execute('DELETE FROM cms_upload_invitations');
        foreach (glob(PrivateStorageService::getInstance()->root() . 'upload-parts/*.{part,json,tmp}', GLOB_BRACE) ?: [] as $datei) {
            unlink($datei);
        }
    }
}
