<?php
/**
 * Feature Usage Service
 *
 * Datensparsame Telemetrie für tatsächlich genutzte Admin-/Member-Funktionen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Retention\RetentionRule;

if (!defined('ABSPATH')) {
    exit;
}

final class FeatureUsageService
{
    private const THROTTLE_SECONDS = 900;

    /** Release-Prüfung 4.1.0 (PERF, batch:10): Schlüssel der Aufbewahrungsregel für cms_feature_usage. */
    public const RETENTION_KEY = 'feature_usage';

    /** Release-Prüfung 4.1.0 (PERF, batch:10): Standardfrist in Tagen (Filter `cms_feature_usage_retention_days`, 0 = nie). */
    public const DEFAULT_RETENTION_DAYS = 180;

    private const PRUNE_BLOCK = 5000;
    private const PRUNE_MAX_BLOCKS = 200;

    private static ?self $instance = null;
    private Database $db;
    private bool $tableReady = false;

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        $this->db = Database::instance();
        // Release-Prüfung 4.1.0 (PERF, db:4): CREATE TABLE IF NOT EXISTS nur einmal je Codestand statt bei jedem
        // Admin-/Member-Aufruf; fehlt die Tabelle trotz Flag, legt trackFeatureUsage() sie beim Fehler erneut an.
        $ran = false;
        $this->db->runSchemaOnce('feature_usage', __FILE__, function () use (&$ran): bool {
            $ran = true;
            $this->createUsageTable();

            return $this->tableReady;
        });
        if (!$ran) {
            $this->tableReady = true;
        }
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:10): registriert die Aufbewahrungsregel für cms_feature_usage
     * (Aufruf aus einem `cms_init`-Hook, siehe DataRetentionService::registerRule()).
     */
    public static function registerRetentionRule(): void
    {
        DataRetentionService::registerRule(self::retentionRule());
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:10): Regel für die tägliche Datenaufbewahrung. Die Closures erzeugen den
     * Dienst erst beim Lauf, die Registrierung selbst kostet keine Datenbankabfrage.
     */
    public static function retentionRule(): RetentionRule
    {
        $translate = static function (string $key, string $fallback): string {
            $text = function_exists('__') ? (string) __($key) : '';

            return $text !== '' && $text !== $key ? $text : $fallback;
        };

        return new RetentionRule(
            self::RETENTION_KEY,
            $translate('feature_usage.retention_label', 'Funktionsnutzung (Telemetrie)'),
            $translate('feature_usage.retention_description', 'Tageswerte genutzter Admin-/Member-Funktionen je Sitzung. Frist per Filter cms_feature_usage_retention_days anpassbar.'),
            static fn (): int => self::retentionDays(),
            static fn (): int => self::getInstance()->countDue(),
            static fn (): int => self::getInstance()->prune(),
        );
    }

    /** Release-Prüfung 4.1.0 (PERF, batch:10): wirksame Frist in Tagen, 0 = nie löschen, sonst mindestens 7. */
    public static function retentionDays(): int
    {
        $days = class_exists(Hooks::class)
            ? Hooks::applyFilters('cms_feature_usage_retention_days', self::DEFAULT_RETENTION_DAYS)
            : self::DEFAULT_RETENTION_DAYS;
        $days = is_numeric($days) ? (int) $days : self::DEFAULT_RETENTION_DAYS;

        return $days <= 0 ? 0 : max(7, min(3650, $days));
    }

    /**
     * Audit 4.2.0 (AP-17, INFO-6): Ist die Funktionsnutzungsstatistik aktiv? Erfasst wird nur mit Einwilligung in „analytics“,
     * die es nur bei eingeschaltetem Consent-Banner gibt.
     */
    public static function isCollectionActive(): bool
    {
        try {
            return CookieConsentService::getInstance()->isEnabled();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Audit 4.2.0 (AP-17, INFO-6): Abschnitt der Datenschutzerklärung zur Funktionsnutzungsstatistik (Vorlage unter
     * Einstellungen → Rechtstexte). Rein: `$active` und `$retentionDays` kommen vom Aufrufer; inaktiv ergibt einen leeren Text.
     */
    public static function privacySection(bool $active, int $retentionDays): string
    {
        if (!$active) {
            return '';
        }

        $retention = $retentionDays > 0
            ? 'Die Einträge werden ' . $retentionDays . ' Tage nach der letzten Nutzung gelöscht.'
            : 'Die Einträge werden ohne feste Frist gespeichert, bis sie im Verwaltungsbereich gelöscht werden.';

        return '<h3>9a. Statistik zur Nutzung von Funktionen</h3>'
            . '<p>Haben Sie im Consent-Banner der Kategorie „Analytics“ zugestimmt, zählen wir, welche Funktionen im Mitglieder- und '
            . 'Verwaltungsbereich aufgerufen werden. Gespeichert werden Funktion, Bereich, aufgerufene Adresse, Datum und Anzahl der '
            . 'Aufrufe sowie die Kennung der Sitzung und, wenn Sie angemeldet sind, die Kennung Ihres Benutzerkontos. Die Auswertung '
            . 'dient dazu, das Angebot zu verbessern; Rechtsgrundlage ist Ihre Einwilligung (Art. 6 Abs. 1 lit. a DSGVO, § 25 Abs. 1 '
            . 'TDDDG). Ohne Einwilligung wird nichts gezählt. ' . $retention . ' Sie können die Einwilligung jederzeit in den '
            . 'Cookie-Einstellungen widerrufen.</p>';
    }

    /** Release-Prüfung 4.1.0 (PERF, batch:10): Trockenlauf, Zeilen außerhalb der Frist (über idx_last_used_at). */
    public function countDue(): int
    {
        $days = self::retentionDays();
        if ($days <= 0 || !$this->tableReady) {
            return 0;
        }

        return (int) ($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->db->getPrefix()}feature_usage WHERE last_used_at < ?",
            [$this->retentionCutoff($days)]
        ) ?? 0);
    }

    /** Release-Prüfung 4.1.0 (PERF, batch:10): löscht Zeilen außerhalb der Frist blockweise. */
    public function prune(): int
    {
        $days = self::retentionDays();
        if ($days <= 0 || !$this->tableReady) {
            return 0;
        }

        $cutoff = $this->retentionCutoff($days);
        $block = self::PRUNE_BLOCK;
        $deleted = 0;
        for ($i = 0; $i < self::PRUNE_MAX_BLOCKS; $i++) {
            $rows = $this->db->execute(
                "DELETE FROM {$this->db->getPrefix()}feature_usage WHERE last_used_at < ? LIMIT {$block}",
                [$cutoff]
            )->rowCount();
            $deleted += $rows;
            if ($rows < $block) {
                break;
            }
        }

        return $deleted;
    }

    private function retentionCutoff(int $days): string
    {
        return date('Y-m-d 00:00:00', strtotime('-' . $days . ' days'));
    }

    public function trackFeatureUsage(
        string $featureKey,
        string $featureArea,
        string $routePath,
        ?int $userId = null,
        array $context = []
    ): bool {
        if (\CMS\Http\ReadOnlyMode::active()) {
            return false;
        }
        if (!$this->tableReady) {
            return false;
        }

        $featureKey = $this->normalizeSlug($featureKey, 190);
        $featureArea = $this->normalizeSlug($featureArea, 50);
        $routePath = $this->normalizeRoutePath($routePath);

        if ($featureKey === '' || $featureArea === '' || $routePath === '') {
            return false;
        }

        if ($userId === null || $userId <= 0) {
            $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
        }

        // Audit 4.2.0 (AP-17, INFO-6, entschieden 13.12.2026): Funktionsnutzung nur mit Einwilligung in „analytics“, für
        // Gäste und Angemeldete gleich (vorher wurden Angemeldete ohne Einwilligung mit Konto-ID und Sitzung erfasst).
        // Ohne aktiven Consent-Banner gibt es keine Einwilligung und damit keine Erfassung.
        if (!TrackingService::hasAnalyticsConsent()) {
            return false;
        }

        // Audit 4.3.6 (PRIV-01, gleiche Ursache): Besucherschlüssel statt roher Sitzungskennung.
        $sessionId = VisitorKey::forCurrentSession() ?? $this->buildFallbackSessionId();

        $throttleKey = $featureArea . '|' . $featureKey . '|' . $routePath;
        if ($this->isThrottled($throttleKey)) {
            return false;
        }

        $featureLabel = trim((string) ($context['label'] ?? $this->humanizeKey($featureKey)));
        $featureLabel = substr($featureLabel !== '' ? $featureLabel : $this->humanizeKey($featureKey), 0, 190);
        $routeGroup = $this->normalizeSlug((string) ($context['route_group'] ?? $this->deriveRouteGroup($routePath)), 120);
        $pluginSlug = $this->normalizeSlug((string) ($context['plugin_slug'] ?? ''), 120);
        $usageDate = date('Y-m-d');

        try {
            $sql = "INSERT INTO {$this->db->getPrefix()}feature_usage (
                        feature_key,
                        feature_label,
                        feature_area,
                        route_path,
                        route_group,
                        plugin_slug,
                        user_id,
                        session_id,
                        usage_date,
                        use_count,
                        first_used_at,
                        last_used_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(), NOW())
                    ON DUPLICATE KEY UPDATE
                        feature_label = VALUES(feature_label),
                        feature_area = VALUES(feature_area),
                        route_path = VALUES(route_path),
                        route_group = VALUES(route_group),
                        plugin_slug = VALUES(plugin_slug),
                        user_id = COALESCE(VALUES(user_id), user_id),
                        use_count = use_count + 1,
                        last_used_at = NOW()";

            $this->db->execute($sql, [
                $featureKey,
                $featureLabel,
                $featureArea,
                $routePath,
                $routeGroup,
                $pluginSlug !== '' ? $pluginSlug : null,
                $userId,
                $sessionId,
                $usageDate,
            ]);

            $_SESSION['feature_usage_last'][$throttleKey] = time();

            return true;
        } catch (\Throwable $e) {
            // Release-Prüfung 4.1.0 (PERF, db:4): Schema-Flag vorhanden, Tabelle aber entfernt: einmal neu anlegen.
            if ($this->isMissingTableError($e)) {
                $this->createUsageTable();
            }
            Logger::instance()->withChannel('feature-usage')->warning('Feature usage could not be tracked.', [
                'feature_key' => $featureKey,
                'feature_area' => $featureArea,
                'route_path' => $routePath,
                'exception' => $e,
            ]);
            return false;
        }
    }

    public function getUsageTotals(int $days = 30): array
    {
        if (!$this->tableReady) {
            return $this->getEmptyTotals();
        }

        try {
            $stmt = $this->db->prepare(
                "SELECT
                    COALESCE(SUM(use_count), 0) AS total_events,
                    COUNT(DISTINCT feature_key) AS unique_features,
                    COUNT(DISTINCT COALESCE(CAST(user_id AS CHAR), session_id)) AS unique_actors,
                    COUNT(DISTINCT CASE WHEN user_id IS NOT NULL THEN user_id END) AS unique_users,
                    COUNT(DISTINCT session_id) AS unique_sessions
                 FROM {$this->db->getPrefix()}feature_usage
                 WHERE last_used_at >= DATE_SUB(NOW(), INTERVAL ? DAY)"
            );

            if (!$stmt) {
                return $this->getEmptyTotals();
            }

            $stmt->execute([$days]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];

            return [
                'total_events' => (int) ($row['total_events'] ?? 0),
                'unique_features' => (int) ($row['unique_features'] ?? 0),
                'unique_actors' => (int) ($row['unique_actors'] ?? 0),
                'unique_users' => (int) ($row['unique_users'] ?? 0),
                'unique_sessions' => (int) ($row['unique_sessions'] ?? 0),
            ];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('feature-usage')->warning('Feature usage totals could not be loaded.', [
                'days' => $days,
                'exception' => $e,
            ]);
            return $this->getEmptyTotals();
        }
    }

    public function getTopFeatures(int $days = 30, int $limit = 10): array
    {
        if (!$this->tableReady) {
            return [];
        }

        try {
            $stmt = $this->db->prepare(
                "SELECT
                    feature_key,
                    feature_label,
                    feature_area,
                    route_group,
                    plugin_slug,
                    COALESCE(SUM(use_count), 0) AS total_uses,
                    COUNT(DISTINCT COALESCE(CAST(user_id AS CHAR), session_id)) AS unique_actors,
                    COUNT(DISTINCT CASE WHEN user_id IS NOT NULL THEN user_id END) AS unique_users,
                    MAX(last_used_at) AS last_used_at
                 FROM {$this->db->getPrefix()}feature_usage
                 WHERE last_used_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                 GROUP BY feature_key, feature_label, feature_area, route_group, plugin_slug
                 ORDER BY total_uses DESC, unique_actors DESC, last_used_at DESC
                 LIMIT ?"
            );

            if (!$stmt) {
                return [];
            }

            $stmt->execute([$days, $limit]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            return array_map(static fn(array $row): array => [
                'feature_key' => (string) ($row['feature_key'] ?? ''),
                'feature_label' => (string) ($row['feature_label'] ?? ''),
                'feature_area' => (string) ($row['feature_area'] ?? ''),
                'route_group' => (string) ($row['route_group'] ?? ''),
                'plugin_slug' => (string) ($row['plugin_slug'] ?? ''),
                'total_uses' => (int) ($row['total_uses'] ?? 0),
                'unique_actors' => (int) ($row['unique_actors'] ?? 0),
                'unique_users' => (int) ($row['unique_users'] ?? 0),
                'last_used_at' => (string) ($row['last_used_at'] ?? ''),
            ], $rows);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('feature-usage')->warning('Top feature usage data could not be loaded.', [
                'days' => $days,
                'limit' => $limit,
                'exception' => $e,
            ]);
            return [];
        }
    }

    public function getAreaBreakdown(int $days = 30): array
    {
        if (!$this->tableReady) {
            return [];
        }

        try {
            $stmt = $this->db->prepare(
                "SELECT
                    feature_area,
                    COALESCE(SUM(use_count), 0) AS total_uses,
                    COUNT(DISTINCT feature_key) AS feature_count,
                    COUNT(DISTINCT COALESCE(CAST(user_id AS CHAR), session_id)) AS unique_actors
                 FROM {$this->db->getPrefix()}feature_usage
                 WHERE last_used_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                 GROUP BY feature_area
                 ORDER BY total_uses DESC, feature_area ASC"
            );

            if (!$stmt) {
                return [];
            }

            $stmt->execute([$days]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            return array_map(static fn(array $row): array => [
                'feature_area' => (string) ($row['feature_area'] ?? ''),
                'total_uses' => (int) ($row['total_uses'] ?? 0),
                'feature_count' => (int) ($row['feature_count'] ?? 0),
                'unique_actors' => (int) ($row['unique_actors'] ?? 0),
            ], $rows);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('feature-usage')->warning('Feature usage area breakdown could not be loaded.', [
                'days' => $days,
                'exception' => $e,
            ]);
            return [];
        }
    }

    public function getDailyUsage(int $days = 30): array
    {
        if (!$this->tableReady) {
            return [];
        }

        try {
            $stmt = $this->db->prepare(
                "SELECT
                    usage_date,
                    COALESCE(SUM(use_count), 0) AS total_uses
                 FROM {$this->db->getPrefix()}feature_usage
                 WHERE usage_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
                 GROUP BY usage_date
                 ORDER BY usage_date ASC"
            );

            if (!$stmt) {
                return [];
            }

            $stmt->execute([$days]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            return array_map(static fn(array $row): array => [
                'day' => (string) ($row['usage_date'] ?? ''),
                'uses' => (int) ($row['total_uses'] ?? 0),
            ], $rows);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('feature-usage')->warning('Daily feature usage data could not be loaded.', [
                'days' => $days,
                'exception' => $e,
            ]);
            return [];
        }
    }

    private function createUsageTable(): void
    {
        $sql = "CREATE TABLE IF NOT EXISTS {$this->db->getPrefix()}feature_usage (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            feature_key VARCHAR(190) NOT NULL,
            feature_label VARCHAR(190) NOT NULL,
            feature_area VARCHAR(50) NOT NULL,
            route_path VARCHAR(255) NOT NULL,
            route_group VARCHAR(120) NOT NULL DEFAULT '',
            plugin_slug VARCHAR(120) NULL,
            user_id INT UNSIGNED NULL,
            session_id VARCHAR(128) NOT NULL,
            usage_date DATE NOT NULL,
            use_count INT UNSIGNED NOT NULL DEFAULT 1,
            first_used_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            last_used_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_feature_session_day (feature_key, session_id, usage_date),
            INDEX idx_area_date (feature_area, usage_date),
            INDEX idx_route_group (route_group),
            INDEX idx_user_id (user_id),
            INDEX idx_last_used_at (last_used_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        try {
            $this->db->query($sql);
            $this->tableReady = true;
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('feature-usage')->warning('Feature usage table could not be created.', [
                'exception' => $e,
            ]);
            $this->tableReady = false;
        }
    }

    private function isMissingTableError(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            if (str_contains($message, '42S02') || str_contains($message, '1146')) {
                return true;
            }
        }

        return false;
    }

    private function isThrottled(string $throttleKey): bool
    {
        if (!isset($_SESSION)) {
            return false;
        }

        if (!isset($_SESSION['feature_usage_last']) || !is_array($_SESSION['feature_usage_last'])) {
            $_SESSION['feature_usage_last'] = [];
        }

        $lastSeen = (int) ($_SESSION['feature_usage_last'][$throttleKey] ?? 0);
        if ($lastSeen <= 0) {
            return false;
        }

        return (time() - $lastSeen) < self::THROTTLE_SECONDS;
    }

    private function buildFallbackSessionId(): string
    {
        $raw = TrustedProxyService::clientIp() . '|' . (string) ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . date('Y-m-d');
        return 'fallback-' . substr(hash('sha256', $raw), 0, 40);
    }

    private function normalizeSlug(string $value, int $maxLength): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9._\/-]+/', '-', $value) ?? '';
        $value = trim($value, '-./');

        return substr($value, 0, $maxLength);
    }

    private function normalizeRoutePath(string $routePath): string
    {
        $path = trim((string) parse_url($routePath, PHP_URL_PATH));
        if ($path === '') {
            $path = trim($routePath);
        }
        if ($path === '') {
            return '';
        }
        if (!str_starts_with($path, '/')) {
            $path = '/' . ltrim($path, '/');
        }

        return substr($path, 0, 255);
    }

    private function deriveRouteGroup(string $routePath): string
    {
        $segments = array_values(array_filter(explode('/', trim($routePath, '/')), static fn(string $segment): bool => $segment !== ''));
        if ($segments === []) {
            return 'root';
        }

        return $segments[1] ?? $segments[0];
    }

    private function humanizeKey(string $featureKey): string
    {
        $label = str_replace(['.', '-', '_', '/'], ' ', $featureKey);
        $label = preg_replace('/\s+/', ' ', $label) ?? $featureKey;
        return ucwords(trim($label));
    }

    private function getEmptyTotals(): array
    {
        return [
            'total_events' => 0,
            'unique_features' => 0,
            'unique_actors' => 0,
            'unique_users' => 0,
            'unique_sessions' => 0,
        ];
    }
}
