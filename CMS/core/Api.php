<?php
/**
 * API Controller
 * 
 * Handles REST API V1 Requests
 * 
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

if (!defined('ABSPATH')) {
    exit;
}

class Api
{
    private static ?self $instance = null;

    private const GENERIC_SERVER_ERROR_MESSAGE = 'Internal server error';
    private const MAX_SEARCH_QUERY_LENGTH = 120;
    private const MAX_SLUG_LENGTH = 200;

    /**
     * Audit 4.3.6 (ACCESS-05): Spalten einer Seite, die `/api/v1/pages/<slug>` ohne `manage_pages` ausliefert – dieselben
     * wie die Suche (`PageManager::search()`). Interne Spalten (`page_meta_json`, `author_id`, Fristen, Papierkorb- und
     * Prüfdaten) bleiben der Redaktion vorbehalten.
     */
    public const PUBLIC_PAGE_COLUMNS = [
        'id', 'slug', 'slug_en', 'title', 'title_en', 'excerpt', 'content', 'content_en', 'featured_image',
        'meta_title', 'meta_description', 'status', 'created_at', 'updated_at', 'published_at',
    ];
    
    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Private constructor – Singleton erzwingen.
     */
    private function __construct() {}  // Singleton: nur via instance() instanziieren

    /**
     * Handle API Request
     * /api/v1/{endpoint}/{id}
     * M-19: Rate-Limiting für alle API-Endpunkte.
     */
    public function handleRequest(string $endpoint, ?string $id = null): void
    {
        header('Content-Type: application/json');

        // M-19: API-Rate-Limiting – max. 60 Anfragen / 60 s pro IP
        $security = Security::instance();
        if (!$security->checkDbRateLimit(
            $security->getClientIp(),
            'api',
            60,   // max. Versuche
            60    // Zeitfenster in Sekunden
        )) {
            http_response_code(429);
            header('Retry-After: 60');
            echo json_encode(['error' => 'Rate limit exceeded. Please try again later.']);
            exit;
        }
        Security::recordDbRateLimitAttempt($security->getClientIp(), 'api');
        
        try {
            switch ($endpoint) {
                case 'status':
                    $this->sendResponse(Auth::instance()->isAdmin()
                        ? ['status' => 'ok', 'version' => defined('CMS_VERSION') ? CMS_VERSION : Version::CURRENT]
                        : ['status' => 'ok']);
                    break;
                    
                case 'pages':
                    $this->handlePages($id);
                    break;
                    
                case 'users':
                    $this->handleUsers($id);
                    break;
                    
                default:
                    $this->sendError('Endpoint not found', 404);
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('api')->error('API request failed.', [
                'endpoint' => $endpoint,
                'resource_id' => $id,
                'exception' => $e,
            ]);
            $this->sendError(self::GENERIC_SERVER_ERROR_MESSAGE, 500);
        }
    }
    
    private function handlePages(?string $slug): void
    {
        // Public API requires auth for page listing/search
        if (!Auth::instance()->isLoggedIn()) {
            $this->sendError('Unauthorized', 401);
        }

        $slug = $slug !== null ? $this->normalizeSlug($slug) : null;
        if ($slug === '') {
            $this->sendError('Invalid page slug', 400);
        }
        
        $pm = PageManager::instance();
        
        if ($slug) {
            $page = $pm->storedPageBySlug($slug);
            // Entwürfe, private und geplante Seiten nur für Redaktion: jedes registrierte
            // Mitglied konnte sonst unveröffentlichte Inhalte über die API lesen.
            // 4.6.1: Alle Angaben einer Seite bekommt eine Rolle mit Bereichsregeln nur in ihrem Bereich.
            $full = $page && Auth::instance()->hasCapability('manage_pages')
                && Services\Content\Access\ContentRights::withinRules(Services\Content\Access\RightsActor::current(), Services\Content\Access\ContentRights::VIEW, Services\Content\Access\RightsSubject::ofRow('page', $page))->allowed;
            if ($page && !$this->isPagePubliclyVisible($page) && !$full) {
                $page = null;
            }
            if ($page) {
                $this->sendResponse($full ? $page : self::readablePageView($page));
            } else {
                $this->sendError('Page not found', 404);
            }
        } else {
            // List pages (search)
            $query = $this->normalizeSearchQuery($_GET['q'] ?? '');
            $pages = $pm->search($query);
            $this->sendResponse($pages);
        }
    }
    
    /**
     * Seite auf die öffentlichen Spalten beschränken (ACCESS-05).
     *
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    public static function publicPageView(array $page): array
    {
        return array_intersect_key($page, array_flip(self::PUBLIC_PAGE_COLUMNS));
    }

    /**
     * Wie publicPageView(), gesperrter Text fehlt (4.6.1). Es gilt der Stand der Gäste wie in der verwalteten API; `access_state` steht
     * nur auf Websites mit Zugriffsregeln dabei.
     *
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private static function readablePageView(array $page): array
    {
        $page = Services\Access\ContentAccess::asGuest(static fn (): array => Services\Access\ContentAccess::redact($page, 'page'));

        return self::publicPageView($page) + array_intersect_key($page, [Services\Access\ContentAccess::KEY_STATE => true]);
    }

    /** @param array<string, mixed> $page */
    private function isPagePubliclyVisible(array $page): bool
    {
        return Services\Content\Publication::isPublic($page);
    }

    private function handleUsers(?string $id): void
    {
        if (!Auth::instance()->isAdmin()) {
            $this->sendError('Forbidden', 403);
        }
        
        $db = Database::instance();
        if ($id) {
            $userId = $this->normalizePositiveId($id);
            if ($userId < 1) {
                $this->sendError('Invalid user id', 400);
            }

            $stmt = $db->prepare("SELECT id, username, email, role FROM {$db->getPrefix()}users WHERE id = ?");
            $stmt->execute([$userId]);
            $user = $stmt->fetchObject();
            $this->sendResponse($user);
        } else {
            $stmt = $db->prepare("SELECT id, username, email, role FROM {$db->getPrefix()}users LIMIT ?");
            $stmt->bindValue(1, 50, \PDO::PARAM_INT);
            $stmt->execute();
            $this->sendResponse($stmt->fetchAll(\PDO::FETCH_OBJ));
        }
    }

    private function sendResponse($data, int $code = 200): void
    {
        http_response_code($code);
        $json = json_encode(['data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo is_string($json) ? $json : '{"error":"Internal server error"}';
        exit;
    }
    
    private function sendError(string $message, int $code = 400): void
    {
        http_response_code($code);
        $json = json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo is_string($json) ? $json : '{"error":"Internal server error"}';
        exit;
    }

    private function normalizeSearchQuery(mixed $value): string
    {
        $query = trim((string) $value);
        $query = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $query) ?? '';

        return function_exists('mb_substr')
            ? mb_substr($query, 0, self::MAX_SEARCH_QUERY_LENGTH, 'UTF-8')
            : substr($query, 0, self::MAX_SEARCH_QUERY_LENGTH);
    }

    private function normalizeSlug(string $slug): string
    {
        $slug = trim(rawurldecode($slug));
        $slug = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', $slug) ?? '';

        $length = function_exists('mb_strlen') ? mb_strlen($slug, 'UTF-8') : strlen($slug);
        if ($slug === '' || $length > self::MAX_SLUG_LENGTH) {
            return '';
        }

        return preg_match('/^[\p{L}\p{N}][\p{L}\p{N}._-]*$/u', $slug) === 1 ? $slug : '';
    }

    private function normalizePositiveId(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        $value = trim((string) $value);
        if ($value === '' || preg_match('/^[1-9][0-9]{0,9}$/', $value) !== 1) {
            return 0;
        }

        return (int) $value;
    }
}
