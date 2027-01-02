<?php
declare(strict_types=1);

namespace CMS\Services\ViewAs;

use CMS\Security;
use CMS\Services\TranslationService;

if (!defined('ABSPATH')) {
    exit;
}

/** Antworten der fremden Ansicht ohne Theme und Plugins (4.5.4): gesperrt, beendet, nicht protokollierbar. */
final class ViewAsPage
{
    private function __construct()
    {
    }

    /** Text unter `view_as.…`; unter `/en/…` englisch, sonst in der Sprache der Website. @param array<string, string> $replace */
    public static function text(string $key, array $replace = []): string
    {
        try {
            $text = TranslationService::getInstance()->translate('view_as.' . $key, 'default', [], self::isEnglish() ? 'en' : null);
        } catch (\Throwable) {
            $text = $key;
        }

        return strtr($text, $replace);
    }

    /** Aufruf unter `/en/…`, auch im Installationsordner? */
    public static function isEnglish(): bool
    {
        return preg_match('#^' . preg_quote(self::root(), '#') . '/en(?:/|\?|$)#i', (string) ($_SERVER['REQUEST_URI'] ?? '/')) === 1;
    }

    /** Kopfzeilen jeder Antwort in der Ansicht: nirgends speichern, nicht indexieren, den Weg nicht weitergeben. */
    public static function sendHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        foreach (['ETag', 'Last-Modified', 'Surrogate-Control', 'Surrogate-Key', 'CDN-Cache-Control'] as $name) {
            header_remove($name);
        }
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('X-LiteSpeed-Cache-Control: no-cache, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
    }

    /** @param bool $withEnd Die Ansicht läuft noch: Balken mit „Ansicht beenden“ zeigen */
    public static function send(int $status, string $title, string $message, bool $withEnd): never
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code($status);
            header_remove('Location');
            header_remove('Content-Length');
            header_remove('Content-Encoding');
            header_remove('Content-Disposition');
            self::sendHeaders();
            if ($status === 503) {
                header('Retry-After: 30');
            }
        }
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        if (preg_match('#^(?:/[a-z]{2}(?:-[a-z]{2})?)?/api(?:/|$)#i', $path) === 1 || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(['success' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $root = self::root();
        // Die Überschrift steht schon darüber; die Schnittstelle bekommt den ganzen Satz.
        $message = str_starts_with($message, $title . '. ') ? substr($message, strlen($title) + 2) : $message;
        $links = ['home' => $root . (self::isEnglish() ? '/en/' : '/')] + ($withEnd ? ['member' => $root . (self::isEnglish() ? '/en' : '') . '/member'] : []);
        echo '<!DOCTYPE html><html lang="' . (self::isEnglish() ? 'en' : 'de') . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex"><title>'
            . $e($title) . '</title><style ' . Security::instance()->nonceAttr() . '>body{font-family:system-ui,sans-serif;margin:0;background:#f8fafc;color:#0f172a}'
            . 'main{max-width:36rem;margin:0 auto;padding:15vh 1.5rem 2rem}h1{font-size:1.5rem}p{line-height:1.6}a{display:inline-block;padding:.5rem 0;margin-right:1.5rem;color:#1d4ed8}'
            . 'a:focus-visible{outline:3px solid #b45309;outline-offset:2px}</style></head><body>' . ($withEnd ? ViewAsBar::html() : '') . '<main><h1>' . $e($title) . '</h1><p>' . $e($message) . '</p><p>'
            . implode('', array_map(static fn (string $key, string $url): string => '<a href="' . $e($url) . '">' . $e(self::text($key)) . '</a>', array_keys($links), $links)) . '</p></main></body></html>';
        exit;
    }

    /** Formular „Ansicht beenden“; leer ohne laufende Ansicht. Funktioniert ohne JavaScript und auf jeder Seite der Website. */
    public static function endForm(string $buttonClass = ''): string
    {
        $state = ViewAsService::state();
        if ($state === null) {
            return '';
        }
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<form method="post" action="' . $e($state['end_url']) . '"><input type="hidden" name="' . ViewAsService::TOKEN_FIELD . '" value="' . $e($state['token']) . '">'
            . '<button type="submit"' . ($buttonClass !== '' ? ' class="' . $e($buttonClass) . '"' : '') . '>' . $e(self::text('end')) . '</button></form>';
    }

    /** Installationsordner ohne Schrägstrich am Ende ('' im Wurzelverzeichnis). */
    public static function root(): string
    {
        return defined('SITE_URL_PATH') ? rtrim((string) SITE_URL_PATH, '/') : '';
    }
}
