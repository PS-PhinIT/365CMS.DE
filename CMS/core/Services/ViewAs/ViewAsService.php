<?php
declare(strict_types=1);

namespace CMS\Services\ViewAs;

use CMS\Auth;
use CMS\Auth\SSO\EntraSsoService;
use CMS\AuditLogger;
use CMS\Database;
use CMS\Hooks;
use CMS\Http\MemorySessionHandler;
use CMS\Http\ReadOnlyMode;
use CMS\Logger;
use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * „Als Benutzer ansehen“ (4.5.4): Ein Admin sieht die Website 15 Minuten lang wie ein Mitglied und kann dabei nichts ändern.
 *
 * In der Sitzung des Admins steht nur ein Vermerk. Jede Anfrage prüft ihn neu (handleRequest(), aufgerufen vor Plugins und Theme),
 * trägt den Aufruf ins Protokoll ein, sperrt das Schreiben und tauscht das Konto im Speicher. Die Anmeldung selbst ändert sich nie.
 * Ohne Vermerk kostet die Funktion nichts.
 */
final class ViewAsService
{
    /** Vermerk in der Sitzung: `id`, `token`, `until`, `target`. */
    public const SESSION_KEY = 'view_as';
    /** Warum die letzte Ansicht endete; die Oberfläche zeigt es einmal ({@see takeNotice()}). */
    public const NOTICE_KEY = 'view_as_notice';
    private const EVENT_KEY = 'view_as_ended';

    public const OPTION = 'view_as_enabled';
    public const CAPABILITY = 'users.view_as';
    public const END_PATH = '/view-as/end';
    public const TOKEN_FIELD = 'view_as_token';
    public const SECONDS = 900;
    public const REASON_MIN = 10;
    public const REASON_MAX = 500;

    public const STARTED_ACTION = 'cms_view_as_started';
    public const ENDED_ACTION = 'cms_view_as_ended';

    /** @var array{view_id: int, target_id: int, name: string, expires_at: int, minutes: int, end_url: string, token: string}|null */
    private static ?array $state = null;
    private static int $requestId = 0;
    /** @var array{0: int, 1: int, 2: int, 3: string}|null */
    private static ?array $endedEvent = null;

    private function __construct()
    {
    }

    // ── Auskunft ─────────────────────────────────────────────────────────────

    /** Eingeschaltet? Ohne Abfrage; ob die Tabellen da sind, prüft erst isAvailable(). */
    public static function isEnabled(): bool
    {
        return OptionStore::getInstance()->get(self::OPTION, '0') === '1';
    }

    public static function isAvailable(): bool
    {
        return self::isEnabled() && ViewAsLog::ready();
    }

    /** Darf das angemeldete Konto Ansichten starten? Verlangt die Rolle „admin“ und das Recht `users.view_as`. */
    public static function mayStart(): bool
    {
        return self::isEnabled() && !ReadOnlyMode::active() && Auth::isAdmin() && Auth::instance()->hasCapability(self::CAPABILITY);
    }

    /**
     * Warum lässt sich dieses Konto nicht ansehen? '' = es geht, sonst `missing`, `inactive`, `self`, `admin` oder `rights`.
     * Der Text dazu steht unter `view_as.error.<grund>`.
     */
    public static function refusal(int $targetId): string
    {
        return ViewAsPolicy::targetRefusal($targetId, (int) (Auth::getCurrentUser()->id ?? 0));
    }

    /** Genügt statt des Passworts die gerade erfolgte Anmeldung über Microsoft? */
    public static function hasFreshLogin(): bool
    {
        return EntraSsoService::isFreshSsoSession((int) (Auth::getCurrentUser()->id ?? 0));
    }

    /**
     * Laufende Ansicht dieser Anfrage, null ohne Ansicht.
     *
     * @return array{view_id: int, target_id: int, name: string, expires_at: int, minutes: int, end_url: string, token: string}|null
     */
    public static function state(): ?array
    {
        return self::$state;
    }

    /** Warum die letzte Ansicht endete, genau einmal: `ended`, `expired`, `replaced`, `disabled`, `rights`, `target`; '' = nichts zu melden. */
    public static function takeNotice(): string
    {
        if (ReadOnlyMode::active() || !isset($_SESSION[self::NOTICE_KEY])) {
            return '';
        }
        $notice = $_SESSION[self::NOTICE_KEY];
        unset($_SESSION[self::NOTICE_KEY]);

        return is_string($notice) ? $notice : '';
    }

    // ── Start ────────────────────────────────────────────────────────────────

    /**
     * Ansicht starten. Den Aufruf schützt die Seite mit POST, CSRF-Token und Rechteprüfung; Rolle, Recht, Konto, Grund und Passwort
     * prüft diese Methode noch einmal selbst.
     *
     * @return array{success: bool, code: string, error: string, view_id: int, redirect: string} `code` ist '' oder `method`, `disabled`, `forbidden`, `reason`, `password`, `failed` oder ein Grund aus refusal()
     */
    public static function start(int $targetId, string $reason, #[\SensitiveParameter] string $password = ''): array
    {
        $admin = Auth::getCurrentUser();
        $adminId = (int) ($admin->id ?? 0);
        $code = match (true) {
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST' || session_status() !== PHP_SESSION_ACTIVE => 'method',
            !self::isEnabled() => 'disabled',
            $adminId < 1 || !self::mayStart() || Auth::instance()->isBearerAuthenticated() => 'forbidden',
            !ViewAsLog::ready() => 'disabled',
            default => '',
        };
        if ($code !== '') {
            return self::failure($code);
        }
        $reason = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', mb_scrub($reason, 'UTF-8')));
        if (mb_strlen($reason, 'UTF-8') < self::REASON_MIN || mb_strlen($reason, 'UTF-8') > self::REASON_MAX) {
            return self::failure('reason');
        }
        try {
            $refusal = self::refusal($targetId);
            if ($refusal !== '') {
                return self::failure($refusal);
            }
            if (!self::hasFreshLogin()) {
                $verified = Auth::instance()->verifyCurrentPassword($adminId, $password);
                if ($verified !== true) {
                    return self::failure('password', is_string($verified) ? $verified : '');
                }
            }
            $now = time();
            $view = ViewAsLog::open(
                $adminId,
                (string) ($admin->display_name ?: $admin->username),
                $targetId,
                $reason,
                $now,
                self::SECONDS,
                static fn (): string => ViewAsPolicy::targetRefusal($targetId, $adminId)
            );
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('view.as')->error('Eine Ansicht ließ sich nicht starten.', ['exception' => $e]);

            return self::failure('failed');
        }
        if ($view['refusal'] !== '') {
            return self::failure($view['refusal']);
        }
        unset($_SESSION[self::NOTICE_KEY]);
        $_SESSION[self::SESSION_KEY] = ['id' => $view['id'], 'token' => bin2hex(random_bytes(32)), 'until' => $now + self::SECONDS, 'target' => $targetId];
        AuditLogger::instance()->log(AuditLogger::CAT_SECURITY, 'view_as_started', 'Ansicht als Benutzer gestartet.', 'user', $targetId, ['view_id' => $view['id'], 'expires_at' => $view['expires_at']], 'warning');
        Hooks::doActionIsolated(self::STARTED_ACTION, self::hookFailed(...), $view['id'], $adminId, $targetId);

        return ['success' => true, 'code' => '', 'error' => '', 'view_id' => $view['id'], 'redirect' => ViewAsPage::root() . '/'];
    }

    /** @return array{success: bool, code: string, error: string, view_id: int, redirect: string} */
    private static function failure(string $code, string $error = ''): array
    {
        return ['success' => false, 'code' => $code, 'error' => $error !== '' ? $error : ViewAsPage::text('error.' . $code), 'view_id' => 0, 'redirect' => ''];
    }

    // ── Jede Anfrage ─────────────────────────────────────────────────────────

    /** Aus dem Bootstrap, sobald das Konto feststeht und bevor Plugins und Theme laden. Nur mit Vermerk in der Sitzung. */
    public static function handleRequest(): void
    {
        $mark = $_SESSION[self::SESSION_KEY] ?? null;
        if (ReadOnlyMode::active() || $mark === null) {
            return;
        }
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if (!is_array($mark) || !is_int($mark['id'] ?? null) || !is_string($mark['token'] ?? null) || !is_int($mark['until'] ?? null) || !is_int($mark['target'] ?? null)) {
            unset($_SESSION[self::SESSION_KEY]);

            return;
        }
        $isEnd = ViewAsPolicy::canonicalPath($uri) === self::END_PATH && $method === 'POST';
        try {
            $over = self::overBecause($mark);
        } catch (\Throwable $e) {
            self::unavailable($e);
        }
        if ($over !== '') {
            self::end($mark, $over);
            // Das Formular stammt aus der Ansicht oder von davor. Mit dem Konto des Admins darf es nichts auslösen.
            if (!in_array($method, ['GET', 'HEAD'], true) && !$isEnd) {
                unset($_SESSION[self::NOTICE_KEY]); // steht schon auf dieser Seite
                ViewAsPage::send(403, ViewAsPage::text('over.title'), ViewAsPage::text('over.' . $over), false);
            }

            return;
        }
        self::$state = self::describe($mark);
        if ($isEnd && hash_equals($mark['token'], is_string($_POST[self::TOKEN_FIELD] ?? null) ? $_POST[self::TOKEN_FIELD] : '')) {
            try {
                ViewAsLog::request($mark['id'], $method, self::END_PATH, true);
            } catch (\Throwable $e) {
                // Beenden geht immer, auch wenn das Protokoll gerade nicht mitschreibt.
                Logger::instance()->withChannel('view.as')->error('Das Ende einer Ansicht fehlt in der Liste der Aufrufe.', ['view_id' => $mark['id'], 'exception' => $e]);
            }
            self::$state = null;
            self::end($mark, 'ended');

            return;
        }
        try {
            $allowed = ViewAsPolicy::allowsRequest($method, $uri, $_GET);
            self::$requestId = ViewAsLog::request($mark['id'], $method, ViewAsPolicy::logPath($uri, $allowed), $allowed);
            if (!$allowed) {
                ReadOnlyMode::enable(); // auch die gesperrte Seite legt nichts ab
                ViewAsPage::send(403, ViewAsPage::text('blocked.title'), ViewAsPage::text('blocked.text'), true);
            }
            self::lock($mark['target']);
        } catch (\Throwable $e) {
            self::unavailable($e);
        }
    }

    /**
     * Warum ist die Ansicht vorbei? '' = sie läuft noch.
     *
     * @param array{id: int, token: string, until: int, target: int} $mark
     */
    private static function overBecause(array $mark): string
    {
        if (!self::isEnabled()) {
            return 'disabled';
        }
        $adminId = (int) (Auth::getCurrentUser()->id ?? 0);
        if ($adminId < 1 || !self::mayStart()) {
            return 'rights';
        }
        if ($mark['until'] <= time()) {
            return 'expired';
        }
        $view = ViewAsLog::find($mark['id']);
        if ($view === null || (int) $view->admin_id !== $adminId) {
            return 'replaced';
        }
        if ($view->ended_at !== null) {
            return (string) $view->end_reason === 'expired' ? 'expired' : 'replaced';
        }
        if ((int) $view->target_id !== $mark['target'] || ViewAsPolicy::targetRefusal($mark['target'], $adminId) !== '') {
            return 'target';
        }

        return '';
    }

    /**
     * Vier Schichten: Die Anfrage ist schon geprüft, Fachcode fragt ReadOnlyMode, die Datenbankklasse lässt nur Lesen durch, und der Server
     * öffnet jede Transaktion nur lesend. Die Sitzung des Admins ist dabei geschlossen; Kern und Plugins sehen nur noch das Konto.
     */
    private static function lock(int $targetId): void
    {
        $user = Database::instance()->get_row('SELECT role FROM ' . Database::instance()->getPrefix() . "users WHERE id = ? AND status = 'active'", [$targetId]);
        if ($user === null || !MemorySessionHandler::replaceSession(['initialized' => true, 'user_id' => $targetId, 'user_role' => (string) $user->role, 'session_start_time' => time()])) {
            throw new \RuntimeException('Die Sitzung ließ sich nicht trennen.');
        }
        ReadOnlyMode::enable();
        Database::instance()->enterReadOnlyMode();
        if (!Auth::instance()->assumeForViewing($targetId)) {
            throw new \RuntimeException('Das Konto ist nicht mehr aktiv.');
        }
        // Keine Antwort aus dem Speicher des Browsers oder eines Proxys, auch nicht als 304.
        unset($_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE'], $_SERVER['HTTP_RANGE'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        ViewAsPage::sendHeaders();
        header_register_callback(ViewAsPage::sendHeaders(...));
        ViewAsBar::start();
    }

    /** Erst der Router kennt das Ziel: Dieser Weg ist in der Ansicht gesperrt. */
    public static function block(): never
    {
        ViewAsLog::markBlocked(self::$requestId);
        ViewAsPage::send(403, ViewAsPage::text('blocked.title'), ViewAsPage::text('blocked.text'), true);
    }

    /** Ohne Protokoll keine Ansicht: nichts ausgeben, auch nicht mit dem Konto des Admins. */
    private static function unavailable(\Throwable $e): never
    {
        Logger::instance()->withChannel('view.as')->error('Eine Ansicht als Benutzer ist gerade nicht möglich.', ['exception' => $e]);
        ViewAsPage::send(503, ViewAsPage::text('unavailable.title'), ViewAsPage::text('unavailable.text'), self::$state !== null);
    }

    /**
     * @param array{id: int, token: string, until: int, target: int} $mark
     * @return array{view_id: int, target_id: int, name: string, expires_at: int, minutes: int, end_url: string, token: string}
     */
    private static function describe(array $mark): array
    {
        $name = '';
        try {
            $user = Database::instance()->get_row('SELECT username, display_name FROM ' . Database::instance()->getPrefix() . 'users WHERE id = ? LIMIT 1', [$mark['target']]);
            $name = trim((string) ($user->display_name ?? '')) ?: (string) ($user->username ?? '');
        } catch (\Throwable) {
        }

        return [
            'view_id' => $mark['id'],
            'target_id' => $mark['target'],
            'name' => $name,
            'expires_at' => $mark['until'],
            'minutes' => max(1, (int) ceil(($mark['until'] - time()) / 60)),
            'end_url' => ViewAsPage::root() . self::END_PATH,
            'token' => $mark['token'],
        ];
    }

    // ── Ende ─────────────────────────────────────────────────────────────────

    /** @param array{id: int, token: string, until: int, target: int} $mark */
    private static function end(array $mark, string $reason): void
    {
        unset($_SESSION[self::SESSION_KEY]);
        $adminId = (int) ($_SESSION['user_id'] ?? 0);
        $_SESSION[self::NOTICE_KEY] = $reason;
        $_SESSION[self::EVENT_KEY] = [$mark['id'], $adminId, $mark['target'], $reason];
        self::closeRow($mark['id'], $reason);
        Auth::instance()->renewSessionAfterViewing();
        self::auditEnd($mark, $reason);
    }

    /** Die Sitzung des Admins endet (Abmeldung, gesperrtes Konto, widerrufene Sitzung): Die Ansicht endet mit. */
    public static function closeWithSession(): void
    {
        $mark = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);
        if (!is_array($mark) || !is_int($mark['id'] ?? null)) {
            return;
        }
        self::$endedEvent = [$mark['id'], (int) ($_SESSION['user_id'] ?? 0), (int) ($mark['target'] ?? 0), 'session'];
        self::closeRow($mark['id'], 'session');
        self::auditEnd($mark, 'session');
    }

    private static function closeRow(int $viewId, string $reason): void
    {
        try {
            ViewAsLog::close($viewId, $reason);
        } catch (\Throwable $e) {
            // Der Vermerk ist schon weg, die Ansicht also beendet; die Zeile schließt spätestens der tägliche Cron.
            Logger::instance()->withChannel('view.as')->error('Das Ende einer Ansicht steht nicht im Protokoll.', ['view_id' => $viewId, 'exception' => $e]);
        }
    }

    /** @param array<string, mixed> $mark */
    private static function auditEnd(array $mark, string $reason): void
    {
        AuditLogger::instance()->log(AuditLogger::CAT_SECURITY, 'view_as_ended', 'Ansicht als Benutzer beendet.', 'user', (int) ($mark['target'] ?? 0), ['view_id' => (int) $mark['id'], 'reason' => $reason]);
    }

    /** `cms_view_as_ended` melden, sobald die Plugins geladen sind. Endete die Ansicht vorher mit einer eigenen Antwort, in der nächsten Anfrage. */
    public static function announceEnd(): void
    {
        $event = self::$endedEvent ?? $_SESSION[self::EVENT_KEY] ?? null;
        self::$endedEvent = null;
        if (ReadOnlyMode::active() || $event === null) {
            return;
        }
        unset($_SESSION[self::EVENT_KEY]);
        if (is_array($event) && count($event) === 4) {
            Hooks::doActionIsolated(self::ENDED_ACTION, self::hookFailed(...), (int) $event[0], (int) $event[1], (int) $event[2], (string) $event[3]);
        }
    }

    private static function hookFailed(\Throwable $e): void
    {
        Logger::instance()->withChannel('view.as')->warning('Ein Plugin ist bei Beginn oder Ende einer Ansicht ausgefallen.', ['exception' => $e]);
    }
}
