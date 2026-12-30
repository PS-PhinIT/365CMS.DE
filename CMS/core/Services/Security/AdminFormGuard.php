<?php
/**
 * Abgelaufene und zu große Formulare, ohne dass Eingaben verloren gehen (4.4.6).
 *
 * Ein Formular-Token gilt eine Stunde und höchstens 20 weitere Seitenaufrufe lang, eine Admin-Sitzung acht Stunden. Wer länger
 * schrieb, verlor beim Speichern den ganzen Text. Jetzt zeigt das CMS eine Zwischenseite, die alle gesendeten Felder (auch die
 * versteckten der Editoren) mit einem neuen Token enthält: ein Klick sendet sie erneut. Ausgeführt oder gespeichert wird vorher
 * nichts, und die Seite erscheint nur für Anfragen, die der Browser aus dieser Website heraus abgeschickt hat.
 *
 * @package CMS\Services\Security
 */

declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\Hooks;
use CMS\Security;
use CMS\Services\FixedTextTranslator;
use CMS\Services\Forms\FormValidator;

if (!defined('ABSPATH')) {
    exit;
}

final class AdminFormGuard
{
    /**
     * Wie {@see Security::verifyToken()} für `csrf_token` eines Verwaltungsformulars. Ist das Token abgelaufen, endet die Anfrage
     * mit der Zwischenseite; false nur, wenn sie nicht angeboten werden darf (fremde Herkunft, Skriptanfrage, kein Token).
     */
    public static function verify(string $csrfAction): bool
    {
        if (Security::instance()->verifyToken($_POST['csrf_token'] ?? '', $csrfAction)) {
            return true;
        }
        self::offerResubmit($csrfAction);

        return false;
    }

    /** Zwischenseite ausgeben und beenden; kehrt zurück, wenn sie für diese Anfrage nicht in Frage kommt. */
    public static function offerResubmit(string $csrfAction, bool $adminLayout = true, string $locale = 'de'): void
    {
        if (!self::isOwnStaleForm()) {
            return;
        }

        $target = self::requestPath();
        $post = $_POST;
        unset($post['csrf_token']);
        $fields = '<input type="hidden" name="csrf_token" value="' . self::e(Security::instance()->generateToken($csrfAction)) . '">';
        foreach (self::flatten($post) as [$name, $value]) {
            $fields .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }
        $button = $adminLayout ? 'btn btn-primary' : 'cms-mfa-submit';
        // Doppelklick oder Zurück-Taste: Die Aktion lief schon. Nicht zum zweiten Mal auffordern, sondern es sagen.
        $used = Security::instance()->wasTokenUsed((string) $_POST['csrf_token']);
        // Mehrteilig bleibt mehrteilig: URL-kodiert könnte derselbe Text bis zum Dreifachen wachsen und post_max_size überschreiten.
        $enctype = str_starts_with(strtolower(trim((string) ($_SERVER['CONTENT_TYPE'] ?? ''))), 'multipart/form-data') ? ' enctype="multipart/form-data"' : '';
        $html = ($used
                ? '<p>Dieses Formular hast du schon einmal abgesendet, etwa mit einem Doppelklick oder vor dem Klick auf „Zurück“. Sieh zuerst nach, ob alles gespeichert ist.</p>'
                    . '<p><strong>Deine Eingaben sind noch da.</strong> Sende sie nur erneut ab, wenn du danach etwas geändert hast. Sonst wird die Aktion ein zweites Mal ausgeführt.</p>'
                : '<p>Seit dem Öffnen des Formulars ist viel Zeit vergangen, oder es waren viele weitere Seiten offen. Zu deiner Sicherheit hat das CMS deshalb noch nichts ausgeführt.</p>'
                    . '<p><strong>Deine Eingaben sind noch da.</strong> Sende sie jetzt erneut ab.</p>')
            . (self::hasUploads() ? '<p>Ausgewählte Dateien kann der Browser nicht noch einmal mitsenden. Wähle sie danach neu aus.</p>' : '')
            . '<form method="post" action="' . self::e($target) . '" data-cms-resubmit' . $enctype . '>' . $fields
            . '<button type="submit" class="' . $button . '"' . ($used ? '' : ' autofocus') . '>Erneut absenden</button></form>'
            . '<p class="' . ($adminLayout ? 'mt-3 mb-0' : 'cms-mfa-back') . '"><a href="' . self::e($target) . '">Eingaben verwerfen und Seite neu laden</a></p>';
        self::renderPage($used ? 'Formular schon abgesendet' : 'Formular abgelaufen', $html, 200, $adminLayout, $locale);
    }

    /**
     * Über `post_max_size` verwirft PHP alle Felder samt Token; ohne diese Prüfung meldete die Verwaltung ein ungültiges
     * Sicherheitstoken. Ruft der AdminRouter vor jeder Verwaltungsseite auf.
     */
    public static function rejectOversizedPost(): void
    {
        $limit = FormValidator::iniKb('post_max_size');
        $size = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST' || $_POST !== [] || $_FILES !== []
            || $limit < 1 || $size <= $limit * 1024) {
            return;
        }

        $message = sprintf(
            'Die Übertragung ist mit %s zu groß; dieser Server nimmt höchstens %s an. Es wurde nichts gespeichert.',
            FormValidator::formatKb((int) ceil($size / 1024)),
            FormValidator::formatKb($limit)
        );
        // Plugins mit einem anderen Weg für große Dateien nennen ihn hier (der Importer seinen Import-Ordner).
        $message = (string) Hooks::applyFilters('cms_admin_oversized_post_message', $message, $limit * 1024, self::requestPath());
        if (self::isScriptRequest()) {
            http_response_code(413);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['success' => false, 'code' => 'too_large', 'error' => $message, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        self::renderPage(
            'Übertragung zu groß',
            '<p>' . self::e($message) . '</p>'
                . '<p>Gehe im Browser zurück und verkleinere den Inhalt. Meist sind es Bilder, die direkt in den Text eingefügt wurden: Lade sie stattdessen in die Medienverwaltung hoch. Die Grenze legt <code>post_max_size</code> in der PHP-Konfiguration fest.</p>'
                . '<p class="mb-0"><a class="btn" href="' . self::e(self::requestPath()) . '">Seite neu laden</a></p>',
            413,
            true,
            'de'
        );
    }

    /**
     * Felder wie von PHP eingelesen, verschachtelte als `feld[schlüssel]`.
     *
     * @param array<array-key, mixed> $values
     * @return list<array{0: string, 1: string}>
     */
    public static function flatten(array $values, string $prefix = ''): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
            if (is_array($value)) {
                array_push($fields, ...self::flatten($value, $name));
            } elseif (is_scalar($value)) {
                $fields[] = [$name, (string) $value];
            }
        }

        return $fields;
    }

    /**
     * Abgelaufenes oder schon eingelöstes Formular dieser Website? Nur dann dürfen gesendete Felder wieder erscheinen: Eine fremde
     * Seite könnte sonst Formulare vorbelegen, die jemand anschließend selbst absendet.
     */
    public static function isOwnStaleForm(): bool
    {
        $token = $_POST['csrf_token'] ?? null;

        return is_string($token) && preg_match('/^[a-f0-9]{64}$/', trim($token)) === 1 && self::isOwnFormSubmit();
    }

    /** Vom Browser als Seitenwechsel und aus dieser Website abgeschickt? Ohne Herkunftsangabe: nein. */
    private static function isOwnFormSubmit(): bool
    {
        if (self::isScriptRequest()) {
            return false;
        }
        $site = strtolower(trim((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
        if ($site !== '') {
            return $site === 'same-origin';
        }
        // Über http senden Browser keine Sec-Fetch-Kopfzeilen, bei POST aber immer die Herkunft.
        $origin = parse_url((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        $host = is_array($origin) ? strtolower((string) ($origin['host'] ?? '') . (isset($origin['port']) ? ':' . $origin['port'] : '')) : '';

        return $host !== '' && $host === strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    }

    private static function isScriptRequest(): bool
    {
        $mode = strtolower(trim((string) ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '')));

        return ($mode !== '' && $mode !== 'navigate')
            || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            || str_starts_with(strtolower(trim((string) ($_SERVER['HTTP_ACCEPT'] ?? ''))), 'application/json');
    }

    private static function hasUploads(): bool
    {
        foreach ($_FILES as $file) {
            foreach (self::flatten((array) ($file['name'] ?? [])) as [, $name]) {
                if ($name !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /** Adresse der laufenden Anfrage, immer auf diesem Host („//host“ und „/\host“ wären fremde Ziele). */
    private static function requestPath(): string
    {
        return '/' . ltrim(str_replace('\\', '/', (string) ($_SERVER['REQUEST_URI'] ?? '')), '/');
    }

    private static function renderPage(string $title, string $html, int $status, bool $adminLayout, string $locale): never
    {
        http_response_code($status);
        // Die Seite enthält gesendete Eingaben, auch Passwortfelder: nirgends zwischenspeichern.
        header('Cache-Control: no-store, private');
        if (!$adminLayout) {
            FixedTextTranslator::bufferFor($locale);
            echo '<!DOCTYPE html><html lang="' . self::e($locale) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<meta name="robots" content="noindex"><title>' . self::e($title) . '</title>'
                . '<link rel="stylesheet" href="' . self::e((string) \cms_asset_url('css/cms-mfa.css')) . '"></head><body class="cms-mfa-body">'
                . '<main class="cms-mfa-card cms-mfa-card--wide"><h1 class="cms-mfa-title">' . self::e($title) . '</h1>' . $html . '</main></body></html>';
            exit;
        }

        // Die Rahmendateien setzen eigene Variablen in diesem Gültigkeitsbereich; der Inhalt steht deshalb vorher fest.
        $adminFormGuardContent = '<div class="page-body"><div class="container-xl"><div class="card"><div class="card-body">'
            . '<h1 class="h2">' . self::e($title) . '</h1>' . $html . '</div></div></div></div>';
        $pageTitle = $title;
        $activePage = '';
        $pageAssets = [];
        require ABSPATH . 'admin/partials/header.php';
        require ABSPATH . 'admin/partials/sidebar.php';
        echo $adminFormGuardContent;
        require ABSPATH . 'admin/partials/footer.php';
        exit;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
