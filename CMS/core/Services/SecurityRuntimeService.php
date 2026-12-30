<?php
declare(strict_types=1);

namespace CMS\Services;

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Database;
use CMS\Logger;
use CMS\Security;

if (!defined('ABSPATH')) {
    exit;
}

final class SecurityRuntimeService
{
    private const DEFAULT_RATE_LIMIT = 60;
    private const DEFAULT_RATE_WINDOW = 60;
    private const DEFAULT_BLOCK_DURATION = 3600;
    private const RULE_MODE_ENFORCE = 'enforce';
    private const RULE_MODE_SIMULATE = 'simulate';
    private const AUTO_BLOCK_REASON = 'Automatisches Rate-Limit';

    private static ?self $instance = null;

    private Database $db;
    private string $prefix;
    private ?bool $rateLimitExempt = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
        try {
            $this->db->runSchemaOnce('security_runtime', __FILE__, function (): void {
                $this->ensureTables();
            });
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('security.runtime')->warning('Firewall-Runtime-Tabellen konnten nicht vorbereitet werden.', [
                'exception' => $e::class,
            ]);
        }
    }

    private function ensureTables(): void
    {
        $this->db->getPdo()->exec(
            "CREATE TABLE IF NOT EXISTS {$this->prefix}firewall_rules (
                id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                rule_type   VARCHAR(20) NOT NULL DEFAULT 'block_ip',
                rule_mode   VARCHAR(20) NOT NULL DEFAULT 'enforce',
                value       VARCHAR(255) NOT NULL,
                reason      VARCHAR(255) DEFAULT NULL,
                is_active   TINYINT(1) NOT NULL DEFAULT 1,
                expires_at  DATETIME DEFAULT NULL,
                created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_type  (rule_type),
                INDEX idx_mode  (rule_mode),
                INDEX idx_value (value)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->db->getPdo()->exec(
            "CREATE TABLE IF NOT EXISTS {$this->prefix}security_log (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                action VARCHAR(50) NOT NULL,
                ip_address VARCHAR(45) DEFAULT NULL,
                request_uri TEXT,
                user_agent TEXT,
                rule_matched VARCHAR(255) DEFAULT NULL,
                user_id INT UNSIGNED DEFAULT NULL,
                extra JSON DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_action (action),
                INDEX idx_ip_created (ip_address, created_at),
                INDEX idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->ensureColumn(
            $this->prefix . 'firewall_rules',
            'rule_mode',
            "ALTER TABLE {$this->prefix}firewall_rules ADD COLUMN rule_mode VARCHAR(20) NOT NULL DEFAULT 'enforce' AFTER rule_type"
        );

        // Rate-Limit-Zählung filtert nach IP und Zeitfenster.
        $indexStmt = $this->db->getPdo()->query("SHOW INDEX FROM {$this->prefix}security_log WHERE Key_name = 'idx_ip_created'");
        $hasIndex = $indexStmt instanceof \PDOStatement && $indexStmt->fetch(\PDO::FETCH_ASSOC) !== false;
        if ($indexStmt instanceof \PDOStatement) {
            $indexStmt->closeCursor();
        }
        if (!$hasIndex) {
            $this->db->getPdo()->exec("ALTER TABLE {$this->prefix}security_log ADD INDEX idx_ip_created (ip_address, created_at)");
        }
    }

    public function handleRequest(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        // Client-IP immer einmal auflösen: erkennt unbekannte vorgelagerte Proxys/CDNs (Hoster-CDN)
        // auch bei deaktivierter Firewall; das Ergebnis wird pro Request zwischengespeichert.
        $ip = Security::getClientIp();

        $settings = $this->loadFirewallSettings();
        if (($settings['firewall_enabled'] ?? '0') !== '1') {
            return;
        }

        $uri = $this->sanitizeLogText((string)($_SERVER['REQUEST_URI'] ?? '/'), 1000);
        $userAgent = $this->sanitizeLogText((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 500);

        try {
            $this->cleanupExpiredRuntimeBlocks();
            $decision = $this->evaluateRules($ip, $userAgent);

            if ($decision['decision'] === 'block') {
                $this->denyRequest($ip, $uri, $userAgent, $decision['rule'], 'Firewall-Regel blockiert den Request.', 403, 0, [
                    'source' => 'firewall_rule',
                    'rule_id' => $decision['rule_id'],
                    'rule_type' => $decision['rule_type'],
                    'rule_mode' => $decision['rule_mode'],
                ]);
            }

            if ($decision['decision'] === 'simulate') {
                $this->logSecurityEvent('simulated', $ip, $uri, $userAgent, $decision['rule'], [
                    'source' => 'simulate_rule',
                    'rule_id' => $decision['rule_id'],
                    'rule_type' => $decision['rule_type'],
                    'rule_mode' => $decision['rule_mode'],
                ]);
            }

            if ($decision['decision'] === 'allow') {
                // allow_ip hat Vorrang vor Block-Regeln und Rate-Limit.
                if (($settings['firewall_log_enabled'] ?? '0') === '1') {
                    $this->logSecurityEvent('allowed', $ip, $uri, $userAgent, $decision['rule'], [
                        'source' => 'allow_rule',
                        'rule_id' => $decision['rule_id'],
                        'rule_type' => $decision['rule_type'],
                        'rule_mode' => $decision['rule_mode'],
                    ]);
                }
                return;
            }

            if (!$this->isRateLimitExempt()) {
                $this->enforceRateLimit($settings, $ip, $uri, $userAgent);
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('security.runtime')->warning('Firewall-Runtime-Prüfung fehlgeschlagen.', [
                'exception' => $e::class,
            ]);
        }
    }

    /** @return array<string,string> */
    private function loadFirewallSettings(): array
    {
        $keys = [
            'firewall_enabled',
            'firewall_rate_limit',
            'firewall_rate_window',
            'firewall_block_duration',
            'firewall_log_enabled',
        ];
        $settings = [
            'firewall_enabled' => '0',
            'firewall_rate_limit' => (string)self::DEFAULT_RATE_LIMIT,
            'firewall_rate_window' => (string)self::DEFAULT_RATE_WINDOW,
            'firewall_block_duration' => (string)self::DEFAULT_BLOCK_DURATION,
            'firewall_log_enabled' => '0',
        ];

        foreach (OptionStore::getInstance()->getMany($keys) as $name => $value) {
            if ($value !== null && array_key_exists($name, $settings)) {
                $settings[$name] = $value;
            }
        }

        return $settings;
    }

    /**
     * Angemeldete Konten mit `manage_settings` (Administratoren) zählen nicht zum Rate-Limit und umgehen
     * automatische Rate-Limit-Sperren. Sonst sperrt zügiges Arbeiten im Backend die eigene IP für die
     * ganze Sperrdauer aus – samt Firewall-Seite, über die sich die Sperre aufheben ließe.
     */
    private function isRateLimitExempt(): bool
    {
        if ($this->rateLimitExempt !== null) {
            return $this->rateLimitExempt;
        }

        try {
            $auth = Auth::instance();
            $this->rateLimitExempt = $auth->currentUser() !== null && $auth->hasCapability('manage_settings');
        } catch (\Throwable) {
            $this->rateLimitExempt = false;
        }

        return $this->rateLimitExempt;
    }

    /**
     * Allow-Regeln zuerst, danach nach Nummer; die erste scharfe Regel entscheidet. Ein Simulationstreffer wird nur gemerkt,
     * damit eine Testregel keine später angelegte scharfe Sperre aushebelt (4.4.6).
     *
     * @return array{decision:string,rule:string,rule_id:int,rule_type:string,rule_mode:string}
     */
    private function evaluateRules(string $ip, string $userAgent): array
    {
        // Länder-Header nur von vertrauenswürdigen Proxys/CDNs – direkt gesendet wären sie beliebig fälschbar.
        $country = TrustedProxyService::countryCode();
        $simulated = null;

        foreach ($this->candidateRules($ip) as $row) {
            $ruleId = (int)($row->id ?? 0);
            $type = (string)($row->rule_type ?? '');
            $mode = $this->normalizeRuleMode((string)($row->rule_mode ?? self::RULE_MODE_ENFORCE), $type);
            if (!self::ruleMatches($type, (string)($row->value ?? ''), $ip, $userAgent, $country)) {
                continue;
            }
            // Automatische Rate-Limit-Sperren gelten nicht für angemeldete Administratoren
            // (isRateLimitExempt()); manuell angelegte Regeln werden weiter geprüft.
            if ($type === 'block_ip' && (string)($row->reason ?? '') === self::AUTO_BLOCK_REASON && $this->isRateLimitExempt()) {
                continue;
            }

            $match = [
                'decision' => $type === 'allow_ip' ? 'allow' : ($mode === self::RULE_MODE_SIMULATE ? 'simulate' : 'block'),
                'rule' => $this->buildRuleMatchKey($ruleId),
                'rule_id' => $ruleId,
                'rule_type' => $type,
                'rule_mode' => $mode,
            ];
            if ($match['decision'] !== 'simulate') {
                return $match;
            }
            $simulated ??= $match;
        }

        return $simulated ?? ['decision' => 'none', 'rule' => '', 'rule_id' => 0, 'rule_type' => '', 'rule_mode' => ''];
    }

    /**
     * Aktive Regeln, die für diese Adresse in Frage kommen. Adressregeln wählt schon die Datenbank aus: Bis 4.4.5 galt eine Grenze
     * von 500 Regeln, und viele automatische Sperren verdrängten eine von Hand angelegte. Der Vergleich über INET6_ATON trifft auch
     * ältere Einträge in anderer Schreibweise; automatische Sperren stehen immer in der Schreibweise von `canonicalIp()`.
     *
     * @return array<int,object>
     */
    private function candidateRules(string $ip): array
    {
        $canonical = TrustedProxyService::canonicalIp($ip);
        $mapped = str_contains($canonical, '.') ? '::ffff:' . $canonical : $canonical;

        return $this->db->get_results(
            "SELECT id, rule_type, rule_mode, value, reason
             FROM {$this->prefix}firewall_rules
             WHERE is_active = 1
               AND (expires_at IS NULL OR expires_at > NOW())
               AND (
                    rule_type NOT IN ('allow_ip', 'block_ip')
                    OR value IN (?, ?)
                    OR (COALESCE(reason, '') <> ? AND INET6_ATON(TRIM(value)) IN (INET6_ATON(?), INET6_ATON(?)))
               )
             ORDER BY CASE WHEN rule_type = 'allow_ip' THEN 0 ELSE 1 END, id ASC",
            [$ip, $canonical, self::AUTO_BLOCK_REASON, $canonical, $mapped]
        ) ?: [];
    }

    /** Trifft eine Regel mit diesem Typ und Wert auf den Besucher zu? Auch für die Prüfung beim Anlegen (FirewallModule). */
    public static function ruleMatches(string $type, string $value, string $ip, string $userAgent, string $country): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }

        return match ($type) {
            'allow_ip', 'block_ip' => $value === $ip
                || (($canonical = TrustedProxyService::canonicalIp($value)) !== '' && $canonical === TrustedProxyService::canonicalIp($ip)),
            'block_range' => self::ipMatchesCidr($ip, $value),
            'block_ua' => $userAgent !== '' && stripos($userAgent, $value) !== false,
            'block_country' => $country !== '' && strtoupper($value) === $country,
            default => false,
        };
    }

    private function enforceRateLimit(array $settings, string $ip, string $uri, string $userAgent): void
    {
        $limit = max(10, min(1000, (int)($settings['firewall_rate_limit'] ?? self::DEFAULT_RATE_LIMIT)));
        $window = max(60, min(3600, (int)($settings['firewall_rate_window'] ?? self::DEFAULT_RATE_WINDOW)));
        $duration = max(60, min(86400, (int)($settings['firewall_block_duration'] ?? self::DEFAULT_BLOCK_DURATION)));
        $since = date('Y-m-d H:i:s', time() - $window);

        $count = (int)($this->db->get_var(
            "SELECT COUNT(*)
             FROM {$this->prefix}security_log
             WHERE ip_address = ?
               AND created_at >= ?
               AND action IN ('allowed', 'blocked', 'rate_limited', 'challenge')",
            [$ip, $since]
        ) ?? 0);

        if ($count >= $limit) {
            $expiresAt = date('Y-m-d H:i:s', time() + $duration);
            $this->createTemporaryBlock($ip, $expiresAt);
            $this->denyRequest($ip, $uri, $userAgent, 'rate_limit:' . $limit . '/' . $window, 'Firewall-Rate-Limit überschritten.', 429, $duration);
        }

        $this->logSecurityEvent('allowed', $ip, $uri, $userAgent, '', ['rate_count' => $count + 1, 'rate_limit' => $limit, 'window' => $window]);
    }

    private function createTemporaryBlock(string $ip, string $expiresAt): void
    {
        $ip = TrustedProxyService::canonicalIp($ip);
        if ($ip === '') {
            return;
        }

        $exists = (int)($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}firewall_rules
             WHERE rule_type = 'block_ip' AND value = ? AND is_active = 1 AND (rule_mode IS NULL OR rule_mode = ?)
               AND (expires_at IS NULL OR expires_at > NOW())",
            [$ip, self::RULE_MODE_ENFORCE]
        ) ?? 0);
        if ($exists > 0) {
            return;
        }

        $this->db->insert('firewall_rules', [
            'rule_type' => 'block_ip',
            'rule_mode' => self::RULE_MODE_ENFORCE,
            'value' => $ip,
            'reason' => self::AUTO_BLOCK_REASON,
            'is_active' => 1,
            'expires_at' => $expiresAt,
        ]);
    }

    private function cleanupExpiredRuntimeBlocks(): void
    {
        if (random_int(1, 50) !== 1) {
            return;
        }

        $this->db->execute(
            "DELETE FROM {$this->prefix}firewall_rules WHERE rule_type = 'block_ip' AND reason = ? AND expires_at IS NOT NULL AND expires_at <= NOW()",
            [self::AUTO_BLOCK_REASON]
        );
        // In Blöcken löschen: ein einziges DELETE über Hunderttausende Zeilen sperrt die Tabelle lange.
        $this->db->execute(
            "DELETE FROM {$this->prefix}security_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY) LIMIT 5000"
        );
        // 4.3.9: Zählzeilen des Rate-Limits (jeder Seitenaufruf, ohne Regel) braucht nur enforceRateLimit(), höchstens eine
        // Stunde zurück. Bis 4.3.8 blieben sie samt IP und Browserkennung 7 Tage und machten den Großteil der Tabelle aus.
        $this->db->execute(
            "DELETE FROM {$this->prefix}security_log WHERE action = 'allowed' AND rule_matched = '' AND created_at < DATE_SUB(NOW(), INTERVAL 2 HOUR) LIMIT 5000"
        );
    }

    /** @param array<string,mixed> $extra */
    private function denyRequest(string $ip, string $uri, string $userAgent, string $rule, string $message, int $status = 403, int $retryAfter = 0, array $extra = []): never
    {
        $action = $status === 429 ? 'rate_limited' : 'blocked';
        $extra['status'] = $status;

        // Eine bereits gesperrte IP erzeugt höchstens einen Protokolleintrag je Regel und Minute;
        // vorher schrieb jede Anfrage einer Flut zwei Zeilen (security_log + audit_log).
        if (!$this->wasRecentlyLogged($ip, $action, $rule)) {
            $this->logSecurityEvent($action, $ip, $uri, $userAgent, $rule, $extra);
            AuditLogger::instance()->log(
                AuditLogger::CAT_SECURITY,
                'firewall.request.' . $action,
                $message,
                'ip',
                null,
                ['ip' => $ip, 'rule' => $rule, 'uri' => $this->sanitizeLogText($uri, 180)],
                'warning'
            );
        }

        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=UTF-8');
            header('X-Robots-Tag: noindex, nofollow');
            if ($retryAfter > 0) {
                header('Retry-After: ' . $retryAfter);
            }
        }

        echo $status === 429 ? 'Too many requests.' : 'Request blocked.';
        exit;
    }

    private function wasRecentlyLogged(string $ip, string $action, string $rule): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        try {
            return $this->db->get_var(
                "SELECT 1 FROM {$this->prefix}security_log
                 WHERE ip_address = ? AND created_at >= ? AND action = ? AND rule_matched = ?
                 LIMIT 1",
                [$ip, date('Y-m-d H:i:s', time() - 60), $action, $this->sanitizeLogText($rule, 255)]
            ) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array<string,mixed> $extra */
    private function logSecurityEvent(string $action, string $ip, string $uri, string $userAgent, string $rule, array $extra = []): void
    {
        $this->db->insert('security_log', [
            'action' => $action,
            'ip_address' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null,
            'request_uri' => $this->sanitizeLogText($uri, 1000),
            'user_agent' => $this->sanitizeLogText($userAgent, 500),
            'rule_matched' => $this->sanitizeLogText($rule, 255),
            'user_id' => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
            'extra' => $extra !== [] ? json_encode($this->sanitizeLogContext($extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ]);
    }

    /** @param array<string,mixed> $context @return array<string,mixed> */
    private function sanitizeLogContext(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($value)) {
                $context[$key] = $this->sanitizeLogText($value, 240);
            } elseif (is_array($value)) {
                $context[$key] = $this->sanitizeLogContext($value);
            }
        }

        return $context;
    }

    private function sanitizeLogText(string $value, int $maxLength): string
    {
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
    }

    private static function ipMatchesCidr(string $ip, string $cidr): bool
    {
        if (preg_match('/^([^\/]+)\/(\d{1,3})$/D', $cidr, $parts) !== 1) {
            return false;
        }
        [, $range, $bits] = $parts;
        // Bereich über IPv4 in IPv6 (`::ffff:198.51.100.0/120`) wie der IPv4-Bereich.
        $canonical = TrustedProxyService::canonicalIp($range);
        if (str_contains($range, ':') && str_contains($canonical, '.') && (int)$bits >= 96) {
            [$range, $bits] = [$canonical, (string)((int)$bits - 96)];
        }

        return TrustedProxyService::ipMatchesAny(TrustedProxyService::canonicalIp($ip), [$range . '/' . $bits]);
    }

    private function buildRuleMatchKey(int $ruleId): string
    {
        return $ruleId > 0 ? 'rule#' . $ruleId : '';
    }

    private function normalizeRuleMode(string $mode, string $type): string
    {
        if ($type === 'allow_ip') {
            return self::RULE_MODE_ENFORCE;
        }

        return $mode === self::RULE_MODE_SIMULATE ? self::RULE_MODE_SIMULATE : self::RULE_MODE_ENFORCE;
    }

    private function ensureColumn(string $table, string $column, string $alterSql): void
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1 || preg_match('/^[A-Za-z0-9_]+$/', $column) !== 1) {
            return;
        }

        if ($this->db->columnExists($table, $column)) {
            return;
        }

        $this->db->getPdo()->exec($alterSql);
    }
}