<?php
/**
 * Guard-Logik für Editor.js Media-Requests.
 *
 * @package CMSv2\Services
 */

declare(strict_types=1);

namespace CMS\Services\EditorJs;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorJsRequestGuard
{
    /**
     * Prüft den Zugang zur Media-API und liefert, ob das Konto Administrator ist (sonst gelten die Regeln von
     * `EditorJsMediaPolicy` für Mitglieder).
     *
     * @return array{admin: bool, user_id: int}
     */
    public function ensureEditorAccess(): array
    {
        if (!class_exists(\CMS\Auth::class) || !\CMS\Auth::instance()->isLoggedIn()) {
            throw new \RuntimeException('Nicht autorisiert.', 403);
        }

        if (\CMS\Auth::instance()->isAdmin()) {
            return ['admin' => true, 'user_id' => (int) (\CMS\Auth::instance()->currentUser()->id ?? 0)];
        }

        $currentUser = \CMS\Auth::instance()->currentUser();
        $userId = (int) ($currentUser->id ?? 0);

        // 4.6.1: `content.editors` öffnet die Editoren auch ohne das Recht, im Mitgliederbereich zu schreiben.
        if ($userId > 0 && (\CMS\Services\AdminMenu\DelegatedAdminAccess::opensEditor('posts') || \CMS\Services\AdminMenu\DelegatedAdminAccess::opensEditor('pages'))) {
            return ['admin' => false, 'user_id' => $userId];
        }

        if ($userId <= 0 || !class_exists(\CMS\Services\MemberService::class)) {
            throw new \RuntimeException('Nicht autorisiert.', 403);
        }

        try {
            $permissions = \CMS\Services\MemberService::getInstance()->getUserPermissions($userId);
        } catch (\Throwable) {
            throw new \RuntimeException('Nicht autorisiert.', 403);
        }

        if (empty($permissions['can_post'])) {
            throw new \RuntimeException('Nicht autorisiert.', 403);
        }

        return ['admin' => false, 'user_id' => $userId];
    }

    /** Aktionen, für die der Server eine fremde URL abruft. */
    public const REMOTE_FETCH_ACTIONS = ['fetch_link', 'fetch_image'];
    /** Zähler in `login_attempts` (Aktion, Kennung `user:<id>`). */
    public const REMOTE_FETCH_RATE_ACTION = 'editorjs_remote_fetch';
    public const REMOTE_FETCH_WINDOW = 600;
    /** Höchstzahl je Konto und Zeitfenster: Mitglieder 30, Redaktion (Admins) 120 in 10 Minuten. */
    public const REMOTE_FETCH_MEMBER_LIMIT = 30;
    public const REMOTE_FETCH_ADMIN_LIMIT = 120;

    /**
     * Audit 4.3.6 INJECT-05: `fetch_link` und `fetch_image` lösen je Anfrage einen ausgehenden Abruf aus. Ohne Grenze ließ
     * sich der Server als Abruf-Relay nutzen. Gezählt wird je Konto (unabhängig von der IP) vor dem Abruf und danach erneut,
     * damit gleichzeitige Anfragen einander sehen; über der Grenze antwortet die API mit 429.
     *
     * @param array{admin: bool, user_id: int} $access
     */
    public function enforceRemoteFetchLimit(string $action, array $access): void
    {
        if (!in_array($action, self::REMOTE_FETCH_ACTIONS, true) || !class_exists(\CMS\Security::class)) {
            return;
        }

        $userId = (int) ($access['user_id'] ?? 0);
        $identifier = 'user:' . max(0, $userId);
        $limit = !empty($access['admin']) ? self::REMOTE_FETCH_ADMIN_LIMIT : self::REMOTE_FETCH_MEMBER_LIMIT;

        $count = static fn (): int => \CMS\Security::countDbIdentifierAttempts($identifier, self::REMOTE_FETCH_RATE_ACTION, self::REMOTE_FETCH_WINDOW);
        // Abgelehnte Anfragen zählen nicht mit, sonst verlängerte jeder weitere Versuch die Sperre.
        if ($count() >= $limit) {
            throw new \RuntimeException('Zu viele Abrufe externer Adressen. Bitte warte einige Minuten.', 429);
        }
        \CMS\Security::recordDbRateLimitAttempt(\CMS\Security::getClientIp(), self::REMOTE_FETCH_RATE_ACTION, $identifier);
        if ($count() > $limit) {
            throw new \RuntimeException('Zu viele Abrufe externer Adressen. Bitte warte einige Minuten.', 429);
        }
    }

    public function verifyMediaToken(): void
    {
        $token = '';

        if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            $token = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
        } elseif (isset($_POST['csrf_token'])) {
            $token = (string) $_POST['csrf_token'];
        }

        if ($token === '' || !class_exists(\CMS\Security::class) || !\CMS\Security::instance()->verifyPersistentToken($token, 'editorjs_media')) {
            throw new \RuntimeException('Ungültiges Sicherheitstoken für Editor.js-Uploads.', 403);
        }
    }
}