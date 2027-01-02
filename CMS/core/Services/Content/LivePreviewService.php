<?php
/**
 * Live-Vorschau im Editor (4.4.0, V44-03, D44-24).
 *
 * Der Editor schickt seinen Stand an `POST /preview/live` (englisch `/en/preview/live`) und bekommt die fertige Seite des Themes
 * zurück. Es ist derselbe Weg wie beim Vorschau-Link: Weboberfläche statt Admin, gleiche Sprache, gleiche Vorlagen, damit die
 * Vorschau nicht vom gespeicherten Stand abweicht. Gespeichert wird nichts, Speicher-Hooks laufen nicht.
 *
 * Die Ausgabe ist für ein iframe mit `sandbox="allow-same-origin"` gedacht: ohne Skripte, Formulare und fremde Inhalte
 * ({@see \CMS\Security::useLivePreviewPolicy()}).
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Auth;
use CMS\Logger;
use CMS\Security;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\ContentEditPermission;

if (!defined('ABSPATH')) {
    exit;
}

final class LivePreviewService
{
    public const ROUTE = '/preview/live';
    public const CSRF_ACTION = 'admin_post_editor';
    /** Kennzeichen im Seitenkopf: `ok` oder `error`; daran erkennt der Editor, ob die Vorschau gelungen ist. */
    public const META_NAME = 'cms-live-preview';
    public const MAX_CONTENT_BYTES = 2_097_152;
    public const MAX_BLOCKS = 1000;
    public const MAX_SECONDS = 20;

    private static bool $active = false;

    /** Läuft gerade eine Live-Vorschau? Für Plugins, die beim Ausgeben sonst zählen oder etwas senden. */
    public static function isActive(): bool
    {
        return self::$active;
    }

    /**
     * Beantwortet die Anfrage vollständig.
     *
     * @param array<string, mixed> $post
     * @param callable(string, array<string, mixed>): void $render bekommt Inhaltstyp und Zeile und gibt die Seite aus
     */
    public function respond(array $post, callable $render): void
    {
        $this->start();
        $type = self::text($post, 'content_type');
        $denied = $this->authorize($type, (int) self::text($post, 'id'), $post);
        if ($denied !== null) {
            $this->fail(...$denied);
            return;
        }
        $tooLarge = self::limitError($post);
        if ($tooLarge !== null) {
            $this->fail(413, $tooLarge);
            return;
        }

        $userId = ContentEditPermission::currentUserId();
        $this->output($type, fn (): array => $this->draftRow($type, $post, $userId), $render);
    }

    /**
     * Gespeicherter Stand eines Inhalts für das iframe der Arbeitsseite „Freigaben und Aufgaben“ (4.5.1): dieselbe Ausgabe ohne Skripte,
     * Formulare und fremde Inhalte.
     *
     * @param \Closure(): (array{type: string, row: array<string, mixed>}|null) $find prüft das Recht am Inhalt; null ergibt 404 ohne Grund
     * @param callable(string, array<string, mixed>): void $render
     */
    public function respondStored(\Closure $find, callable $render): void
    {
        $this->start();
        $found = $find();
        if ($found === null) {
            $this->fail(404, 'Dieser Inhalt ist nicht verfügbar.');
            return;
        }
        $this->output($found['type'], static fn (): array => ['row' => $found['row']], $render);
    }

    /**
     * @param \Closure(): (array{row: array<string, mixed>}|array{error: string}) $row
     * @param callable(string, array<string, mixed>): void $render
     */
    private function output(string $type, \Closure $row, callable $render): void
    {
        // Ab hier nur noch lesen: Die Sitzung blockiert weder Autosave noch die nächste Vorschau und behält ihren Stand.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(self::MAX_SECONDS);
        }

        $level = ob_get_level();
        ob_start();
        try {
            $draft = $row();
            if (isset($draft['error'])) {
                ob_end_clean();
                $this->fail(422, (string) $draft['error']);
                return;
            }
            $render($type, $draft['row']);
            $html = (string) ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            Logger::instance()->withChannel('theme')->warning('Live-Vorschau fehlgeschlagen.', [
                'content_type' => $type,
                'exception_class' => get_debug_type($e),
                'exception' => $e->getMessage(),
            ]);
            $this->fail(500, 'Die Vorschau konnte nicht erzeugt werden. Dein Text im Editor ist davon nicht betroffen.');
            return;
        }

        echo self::prepareDocument($html);
    }

    private function start(): void
    {
        self::$active = true;
        Security::instance()->useLivePreviewPolicy();
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=UTF-8');
            header('X-Robots-Tag: noindex, nofollow', true);
            header('Cache-Control: private, no-store, no-cache, must-revalidate', true);
            header('Referrer-Policy: no-referrer', true);
        }
    }

    /**
     * Die Ausgabe des Themes für das iframe: Kennzeichen, Links ohne Ziel und ohne Skripte. Die Skripte würde das iframe ohnehin
     * nicht ausführen; entfernt melden sie keine Fehler und laden nichts.
     */
    public static function prepareDocument(string $html): string
    {
        $html = preg_replace('~<script\b[^>]*+>.*?</script\s*>~is', '', $html) ?? $html;
        $html = preg_replace('~<link\b(?=[^>]*\b(?:as=["\']?script|rel=["\']?(?:modulepreload|prefetch|preconnect|dns-prefetch)))[^>]*+>~i', '', $html) ?? $html;
        $head = '<meta name="' . self::META_NAME . '" content="ok"><base target="_blank">';
        $marked = preg_replace('~<head\b[^>]*+>~i', '$0' . $head, $html, 1, $count);

        return $count === 1 && is_string($marked) ? $marked : '<!DOCTYPE html><html><head>' . $head . '</head><body>' . $html . '</body></html>';
    }

    /**
     * @param array<string, mixed> $post
     * @return array{0: int, 1: string, 2?: string}|null
     */
    private function authorize(string $type, int $id, array $post): ?array
    {
        if ($post === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            return [413, 'Der Inhalt ist für die Live-Vorschau zu groß.'];
        }
        $auth = Auth::instance();
        if (!$auth->isLoggedIn() || (!$auth->isAdmin() && !DelegatedAdminAccess::opensEditor($type === EditLockService::TYPE_PAGE ? 'pages' : 'posts'))) {
            return [403, 'Deine Anmeldung ist abgelaufen. Melde dich in einem neuen Tab an; dein Text bleibt im Editor.'];
        }
        if (!Security::instance()->verifyPersistentToken(self::text($post, 'csrf_token'), self::CSRF_ACTION)) {
            return [403, 'Das Sicherheitstoken ist abgelaufen.', 'csrf'];
        }
        if (!EditLockService::supports($type)) {
            return [400, 'Für diesen Inhalt gibt es keine Live-Vorschau.'];
        }
        if ($id <= 0) {
            return ContentEditPermission::canEditAnyOfType($type, static fn (string $capability): bool => $auth->hasCapability($capability))
                ? null
                : [403, 'Keine Berechtigung für diese Vorschau.'];
        }
        $subject = RightsSubject::load($type, $id);

        return $subject !== null && ContentEditPermission::currentUserCanEdit($type, $subject->authorId, $subject)
            ? null
            : [404, 'Dieser Inhalt ist nicht verfügbar.'];
    }

    /** @param array<string, mixed> $post */
    private static function limitError(array $post): ?string
    {
        foreach (['content', 'content_en'] as $field) {
            $content = is_string($post[$field] ?? null) ? $post[$field] : '';
            if (strlen($content) > self::MAX_CONTENT_BYTES) {
                return 'Der Inhalt ist für die Live-Vorschau zu groß.';
            }
            $decoded = str_starts_with(ltrim($content), '{') ? json_decode($content, true, 64) : null;
            if (is_array($decoded) && is_array($decoded['blocks'] ?? null) && count($decoded['blocks']) > self::MAX_BLOCKS) {
                return 'Der Inhalt hat zu viele Blöcke für die Live-Vorschau.';
            }
        }

        return null;
    }

    /**
     * Zeile, wie sie nach dem Speichern aussähe. Die Aufbereitung der Felder liegt bei den Modulen, die auch speichern.
     *
     * @param array<string, mixed> $post
     * @return array{row: array<string, mixed>}|array{error: string}
     */
    private function draftRow(string $type, array $post, int $userId): array
    {
        if ($type === EditLockService::TYPE_PAGE) {
            require_once ABSPATH . 'admin/modules/pages/PagesModule.php';

            return (new \PagesModule())->previewRow($post, $userId);
        }
        require_once ABSPATH . 'admin/modules/posts/PostsModule.php';

        return (new \PostsModule())->previewRow($post, $userId);
    }

    private function fail(int $status, string $message, string $code = ''): void
    {
        if (!headers_sent()) {
            http_response_code($status);
        }
        $escaped = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="' . self::META_NAME . '" content="error" data-code="' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '">'
            . '<title>Live-Vorschau</title></head><body><p role="alert">' . $escaped . '</p></body></html>';
    }

    /** @param array<string, mixed> $post */
    private static function text(array $post, string $key): string
    {
        return is_scalar($post[$key] ?? null) ? trim((string) $post[$key]) : '';
    }
}
