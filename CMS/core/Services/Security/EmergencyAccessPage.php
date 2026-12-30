<?php
/**
 * Seite `/cms-emergency` und Fehlerseite für Admins (4.4.3, V50-56): eigenständiges HTML ohne Theme, Plugins und Assets.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\Auth;
use CMS\Security;

if (!defined('ABSPATH')) {
    exit;
}

final class EmergencyAccessPage
{
    private const CSRF_ACTION = 'emergency_access';
    private const RATE_ACTION = 'emergency_access';
    private const RATE_ATTEMPTS = 10;
    private const RATE_WINDOW = 900;

    private readonly EmergencyAccessService $service;

    public function __construct(?EmergencyAccessService $service = null)
    {
        $this->service = $service ?? EmergencyAccessService::getInstance();
    }

    /** Beantwortet die Anfrage vollständig; läuft vor Routing, Weiterleitungsregeln und Wartungsmodus. */
    public function handle(): void
    {
        $this->headers(200);
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'POST') {
            $this->handlePost();

            return;
        }
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            header('Allow: GET, POST');
            $this->page('Notzugang', '<p>Diese Anfrage ist hier nicht möglich.</p>', 405);

            return;
        }
        $token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
        if ($token !== '') {
            $this->showToken($token);

            return;
        }
        $this->overview();
    }

    private function handlePost(): void
    {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

        // Der Link aus der Mail kommt ohne Sitzung an (SameSite=Strict); sein Token ersetzt das CSRF-Token.
        if ($action === 'redeem') {
            if (!$this->withinLimit()) {
                return;
            }
            if ($this->service->redeem(is_string($_POST['token'] ?? null) ? $_POST['token'] : '')) {
                $this->redirect('/cms-login?redirect=' . rawurlencode('/admin/plugins'));

                return;
            }
            $this->page('Link ungültig', '<p>Der Link ist abgelaufen oder wurde schon benutzt.</p>' . $this->backLink(), 403);

            return;
        }
        if (!Security::instance()->verifyToken($_POST['csrf_token'] ?? '', self::CSRF_ACTION)) {
            $this->page('Formular abgelaufen', '<p>Lade die Seite neu und versuche es noch einmal.</p>' . $this->backLink(), 403);

            return;
        }
        if ($action === 'request') {
            if (!$this->withinLimit()) {
                return;
            }
            $this->service->request();
            $this->page('Mail angefordert', '<p>Ist eine Adresse für die Website-Verwaltung hinterlegt, geht der Link dorthin. Eine neue Mail gibt es höchstens alle '
                . (int) (EmergencyAccessService::REQUEST_INTERVAL / 60) . ' Minuten; der zuletzt verschickte Link gilt '
                . (int) (EmergencyAccessService::TOKEN_TTL / 3600) . ' Stunden.</p>'
                . '<p>Kommt nichts an, erzeugt die Konsole einen Link: <code>php cli.php plugin:emergency-link</code></p>');

            return;
        }
        if ($action === 'enter' && $this->isAdmin()) {
            $this->service->enter('admin');
            $this->redirect('/admin/plugins');

            return;
        }
        if ($action === 'leave') {
            $this->service->leave();
            $this->redirect($this->isAdmin() ? '/admin/plugins' : '/cms-login');

            return;
        }
        $this->overview();
    }

    private function showToken(string $token): void
    {
        if (!$this->withinLimit()) {
            return;
        }
        if (!$this->service->isValidToken($token)) {
            $this->page('Link ungültig', '<p>Der Link ist abgelaufen oder wurde schon benutzt.</p>' . $this->backLink(), 403);

            return;
        }
        // Erst der Klick löst den Link ein: Mailprogramme und Virenscanner rufen Links vorab auf.
        $this->page('Abgesicherten Modus starten', '<p>Im abgesicherten Modus lädt die Website für deine Sitzung keine Plugins. Danach meldest du dich wie gewohnt an.</p>'
            . '<form method="post" action="' . $this->esc($this->url(EmergencyAccessService::PATH)) . '">'
            . '<input type="hidden" name="action" value="redeem"><input type="hidden" name="token" value="' . $this->esc($token) . '">'
            . '<button type="submit">Starten und anmelden</button></form>');
    }

    private function overview(): void
    {
        $csrf = '<input type="hidden" name="csrf_token" value="' . $this->esc(Security::instance()->generateToken(self::CSRF_ACTION)) . '">';
        $form = fn (string $action, string $label): string => '<form method="post" action="' . $this->esc($this->url(EmergencyAccessService::PATH)) . '">'
            . $csrf . '<input type="hidden" name="action" value="' . $action . '"><button type="submit">' . $label . '</button></form>';

        if (EmergencyAccessService::safeModeUntil() > 0) {
            $this->page('Abgesicherter Modus', '<p>Der abgesicherte Modus ist für deine Sitzung an. Plugins werden für dich nicht geladen.</p>'
                . '<p><a href="' . $this->esc($this->url($this->isAdmin() ? '/admin/plugins' : '/cms-login?redirect=' . rawurlencode('/admin/plugins'))) . '">Zur Plugin-Verwaltung</a></p>'
                . $form('leave', 'Abgesicherten Modus beenden'));

            return;
        }
        if ($this->isAdmin()) {
            $this->page('Abgesicherter Modus', '<p>Im abgesicherten Modus lädt die Website für deine Sitzung keine Plugins. Besucher merken davon nichts. Er endet nach '
                . (int) (EmergencyAccessService::SAFE_MODE_TTL / 3600) . ' Stunden oder wenn du ihn beendest.</p>'
                . $form('enter', 'Abgesicherten Modus starten'));

            return;
        }
        $this->page('Notzugang', '<p>Sperrt ein defektes Plugin die Anmeldung oder den Adminbereich, startet ein Link den abgesicherten Modus ohne Plugins. '
            . 'Er geht an die E-Mail-Adresse der Website-Verwaltung.</p>'
            . $form('request', 'Link anfordern'));
    }

    /**
     * Fehlerseite für angemeldete Admins, wenn ein Plugin die Anfrage abgebrochen hat.
     *
     * @param array<string, mixed> $fault
     */
    public static function adminFaultHtml(array $fault): string
    {
        $page = new self();
        $where = (string) ($fault['file'] ?? '') !== '' ? $page->esc($fault['file'] . ((int) ($fault['line'] ?? 0) > 0 ? ':' . (int) $fault['line'] : '')) : '–';
        $slug = '<strong>' . $page->esc((string) $fault['slug']) . '</strong>';
        $body = !empty($fault['paused'])
            ? '<p>Das Plugin ' . $slug . ' ist abgestürzt und wurde pausiert. Lade die Seite neu, die Website läuft ohne das Plugin weiter.</p>'
                . '<p><a href="' . $page->esc($page->url('/admin/plugins')) . '">Zur Plugin-Verwaltung</a></p>'
            : '<p>Das Plugin ' . $slug . ' hat diese Seite abgebrochen. Kommst du nicht weiter, starte den abgesicherten Modus und pausiere das Plugin dort.</p>'
                . '<p><a href="' . $page->esc($page->url(EmergencyAccessService::PATH)) . '">Zum abgesicherten Modus</a></p>';

        return $page->html('Plugin-Fehler', $body
            . '<dl><dt>Fehler</dt><dd>' . $page->esc((string) ($fault['type'] ?? '')) . '</dd><dt>Meldung</dt><dd>' . $page->esc((string) ($fault['message'] ?? '')) . '</dd><dt>Stelle</dt><dd><code>' . $where . '</code></dd></dl>');
    }

    private function isAdmin(): bool
    {
        try {
            return Auth::instance()->isAdmin() && Auth::instance()->hasCapability('manage_settings');
        } catch (\Throwable) {
            return false;
        }
    }

    private function withinLimit(): bool
    {
        if (Security::consumeDbRateLimit(Security::getClientIp(), self::RATE_ACTION, self::RATE_ATTEMPTS, self::RATE_WINDOW)) {
            return true;
        }
        $this->page('Zu viele Versuche', '<p>Bitte warte eine Viertelstunde und versuche es dann noch einmal.</p>', 429);

        return false;
    }

    private function redirect(string $path): void
    {
        header('Location: ' . $this->url($path), true, 303);
    }

    private function url(string $path): string
    {
        return rtrim(defined('SITE_URL') ? (string) SITE_URL : '', '/') . $path;
    }

    private function backLink(): string
    {
        return '<p><a href="' . $this->esc($this->url(EmergencyAccessService::PATH)) . '">Zum Notzugang</a></p>';
    }

    private function headers(int $status): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private');
        // Die Adresse mit dem Einmal-Link darf nicht als Verweis weitergehen.
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
    }

    private function page(string $title, string $body, int $status = 200): void
    {
        http_response_code($status);
        echo $this->html($title, $body);
    }

    private function html(string $title, string $body): string
    {
        $nonce = class_exists(Security::class, false) ? Security::instance()->nonceAttr() : '';

        return '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
            . '<title>' . $this->esc($title . ' – ' . (defined('SITE_NAME') ? (string) SITE_NAME : '365CMS')) . '</title>'
            . '<style ' . $nonce . '>:root{color-scheme:light dark}body{font:1rem/1.6 system-ui,sans-serif;margin:0;background:Canvas;color:CanvasText}main{max-width:36rem;margin:12vh auto;padding:0 1.25rem}'
            . 'h1{font-size:1.5rem;line-height:1.25}button{font:inherit;padding:.65rem 1.1rem;border:0;border-radius:.4rem;background:#1d4ed8;color:#fff;cursor:pointer}'
            . 'button:focus-visible,a:focus-visible{outline:3px solid #f59e0b;outline-offset:2px}form{margin:1.25rem 0}dt{font-weight:600}dd{margin:0 0 .6rem;overflow-wrap:anywhere}code{overflow-wrap:anywhere}</style></head>'
            . '<body><main><h1>' . $this->esc($title) . '</h1>' . $body . '</main></body></html>';
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
