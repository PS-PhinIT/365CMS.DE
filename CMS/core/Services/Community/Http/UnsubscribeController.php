<?php
/**
 * Abmeldelink der Community-Mails (Audit AP-11, TMP-AP11-2): `/cms-community-unsubscribe/<token>` ohne Sprachpräfix und außerhalb von
 * `base_path` (`Urls::unsubscribe()`).
 *
 * - GET: Rückfrage mit Knopf (Postfach-Scanner, die Links vorab öffnen, bestellen so nichts ab). Ungültiges Token: 404 wie überall.
 * - POST: `SubscriptionService::unsubscribeByToken()` (HMAC-Token, idempotent, ohne Anmeldung, auch für gesperrte Konten). Die
 *   One-Click-Abmeldung nach RFC 8058 (`List-Unsubscribe=One-Click`, Kopf `List-Unsubscribe-Post` der Mail) bekommt Klartext 200/404.
 *   Der Router lässt den POST ohne CSRF-Token durch (`Router::$csrfBypassPrefixes`), weil Postfachanbieter ohne Sitzung senden; geschützt
 *   ist er durch das geheime Token.
 *
 * Die Seiten tragen `noindex` und `Cache-Control: private, no-store` (Hülle von `PublicController`).
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

namespace CMS\Services\Community\Http;

use CMS\Services\Community\Service\SubscriptionService;
use CMS\Services\Community\Support\I18n;

if (!defined('ABSPATH')) {
    exit;
}

final class UnsubscribeController
{
    /**
     * Routenmuster des Tokens `<user>.<scope>.<signatur>`: Router-Parameter erlauben keinen Punkt, deshalb drei Parameter mit
     * maskiertem Punkt dazwischen; `token()` setzt sie wieder zusammen.
     */
    public const PATTERN = '/cms-community-unsubscribe/:user\\.:scope\\.:signature';

    private static ?self $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function registerRoutes(object $router): void
    {
        if (!method_exists($router, 'addRoute')) {
            return;
        }
        $router->addRoute('GET', self::PATTERN, fn (string ...$parts) => $this->confirm(self::token($parts)));
        $router->addRoute('POST', self::PATTERN, fn (string ...$parts) => $this->unsubscribe(self::token($parts)));
    }

    /** @param array<int|string, string> $parts */
    private static function token(array $parts): string
    {
        return implode('.', array_map('rawurldecode', array_values($parts)));
    }

    public function confirm(string $token): void
    {
        $page = PublicController::instance();
        $verified = SubscriptionService::instance()->verifyToken($token);
        if ($verified === null) {
            $page->showNotFound();

            return;
        }
        $page->renderPage('unsubscribe', ['state' => 'confirm', 'scope' => $verified['scope'], 'action' => self::path($token)], $this->meta());
    }

    public function unsubscribe(string $token): void
    {
        $result = SubscriptionService::instance()->unsubscribeByToken($token);
        $ok = !empty($result['success']);
        if (str_contains((string) ($_POST['List-Unsubscribe'] ?? ''), 'One-Click')) {
            if (!headers_sent()) {
                http_response_code($ok ? 200 : 404);
                header('Content-Type: text/plain; charset=utf-8');
                header('Cache-Control: no-store');
            }
            echo $ok ? 'Unsubscribed' : 'Unknown token';

            return;
        }
        if (!$ok && ($result['error'] ?? '') === 'invalid_token') {
            PublicController::instance()->showNotFound();

            return;
        }
        PublicController::instance()->renderPage('unsubscribe', ['state' => $ok ? 'done' : 'failed', 'scope' => (string) ($result['scope'] ?? ''), 'action' => self::path($token)], $this->meta(), $ok ? 200 : 500);
    }

    public static function path(string $token): string
    {
        return '/cms-community-unsubscribe/' . rawurlencode($token);
    }

    /** @return array<string, mixed> */
    private function meta(): array
    {
        return ['title' => I18n::t('community.unsubscribe.heading'), 'noindex' => true];
    }
}
