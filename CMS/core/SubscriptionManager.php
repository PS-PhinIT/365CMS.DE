<?php
/**
 * Subscription Manager
 * 
 * Verwaltet Abo-Pakete, Benutzer-Zuweisungen und Limits
 * 
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

if (!defined('ABSPATH')) {
    exit;
}

class SubscriptionManager
{
    private static ?self $instance = null;
    private Database $db;
    private array $cache = [];

    /** @var array<string, string> */
    private array $settingsCache = [];
    
    /**
     * Singleton instance
     */
    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Private constructor
     */
    private function __construct()
    {
        $this->db = Database::instance();
        // Only create tables when not already verified
        $flagFile = ABSPATH . 'cache/db_schema_subscriptions.flag';
        // „Als Benutzer ansehen“ (4.5.4) legt nichts an; das holt die nächste normale Anfrage nach.
        if (!file_exists($flagFile) && !Http\ReadOnlyMode::active()) {
            $this->createTables();
            $cacheDir = ABSPATH . 'cache/';
            if (!is_dir($cacheDir)) {
                if (!mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
                    error_log('SubscriptionManager: Cache-Verzeichnis konnte nicht erstellt werden: ' . $cacheDir);
                }
            }
            if (file_put_contents($flagFile, date('Y-m-d H:i:s')) === false) {
                error_log('SubscriptionManager: Flag-Datei konnte nicht geschrieben werden: ' . $flagFile);
            }
        }
    }
    
    /**
     * Erstellt Datenbank-Tabellen
     */
    public function createTables(): void
    {
        $prefix = $this->db->getPrefix();
        
        // Subscription Plans
        $this->db->query("
            CREATE TABLE IF NOT EXISTS {$prefix}subscription_plans (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                slug VARCHAR(100) NOT NULL UNIQUE,
                description TEXT,
                price_monthly DECIMAL(10,2) DEFAULT 0.00,
                price_yearly DECIMAL(10,2) DEFAULT 0.00,
                
                -- Feature Limits
                limit_experts INT DEFAULT -1 COMMENT '-1 = unlimited, 0 = disabled',
                limit_companies INT DEFAULT -1,
                limit_events INT DEFAULT -1,
                limit_speakers INT DEFAULT -1,
                limit_storage_mb INT DEFAULT 1000,
                
                -- Plugin Access
                plugin_experts BOOLEAN DEFAULT 1,
                plugin_companies BOOLEAN DEFAULT 1,
                plugin_events BOOLEAN DEFAULT 1,
                plugin_speakers BOOLEAN DEFAULT 1,
                
                -- Premium Features
                feature_analytics BOOLEAN DEFAULT 0,
                feature_advanced_search BOOLEAN DEFAULT 0,
                feature_api_access BOOLEAN DEFAULT 0,
                feature_custom_branding BOOLEAN DEFAULT 0,
                feature_priority_support BOOLEAN DEFAULT 0,
                feature_export_data BOOLEAN DEFAULT 0,
                feature_integrations BOOLEAN DEFAULT 0,
                feature_custom_domains BOOLEAN DEFAULT 0,
                
                -- Meta
                is_active BOOLEAN DEFAULT 1,
                sort_order INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                
                INDEX idx_active (is_active)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        
        // User Subscriptions
        $this->db->query("
            CREATE TABLE IF NOT EXISTS {$prefix}user_subscriptions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                plan_id INT NOT NULL,
                
                -- Billing
                status ENUM('active', 'cancelled', 'expired', 'trial', 'suspended') DEFAULT 'active',
                billing_cycle ENUM('monthly', 'yearly', 'lifetime') DEFAULT 'monthly',
                
                -- Dates
                start_date DATETIME NOT NULL,
                end_date DATETIME,
                next_billing_date DATETIME,
                cancelled_at DATETIME,
                
                -- Tracking
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                
                FOREIGN KEY (plan_id) REFERENCES {$prefix}subscription_plans(id) ON DELETE CASCADE,
                INDEX idx_user_id (user_id),
                INDEX idx_status (status),
                INDEX idx_dates (start_date, end_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        
        // User Groups
        $this->db->query("
            CREATE TABLE IF NOT EXISTS {$prefix}user_groups (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                slug VARCHAR(100) NOT NULL UNIQUE,
                description TEXT,
                plan_id INT,
                is_active BOOLEAN DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                
                FOREIGN KEY (plan_id) REFERENCES {$prefix}subscription_plans(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        
        // User-Group Assignments
        $this->db->query("
            CREATE TABLE IF NOT EXISTS {$prefix}user_group_members (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                group_id INT NOT NULL,
                joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                
                FOREIGN KEY (group_id) REFERENCES {$prefix}user_groups(id) ON DELETE CASCADE,
                UNIQUE KEY unique_user_group (user_id, group_id),
                INDEX idx_group_id (group_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        
        // Usage Tracking
        $this->db->query("
            CREATE TABLE IF NOT EXISTS {$prefix}subscription_usage (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                resource_type VARCHAR(50) NOT NULL COMMENT 'experts, companies, events, speakers, storage',
                current_count INT DEFAULT 0,
                last_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                
                UNIQUE KEY unique_user_resource (user_id, resource_type)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 4.6.2: Spalten von v38, falls die Tabellen erst hier entstanden sind. Große Tabellen warten auf das Datenbank-Update.
        try {
            foreach (Services\Schema\SchemaV38::migrate($this->db, false) as $element => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('SubscriptionManager: ' . $element . ' ' . $outcome);
                }
            }
        } catch (\Throwable $e) {
            error_log('SubscriptionManager: Schema v38 nicht ergänzt: ' . $e->getMessage());
        }
    }
    
    /**
     * Gelesene Abos verwerfen (4.6.2), nach Schreibzugriffen über {@see Services\Access\Membership::flush()}.
     *
     * @internal
     */
    public static function forgetSubscriptions(): void
    {
        if (self::$instance !== null) {
            self::$instance->cache = array_filter(self::$instance->cache, static fn (string $key): bool => !str_starts_with($key, 'user_subscription_'), ARRAY_FILTER_USE_KEY);
        }
    }

    /**
     * Abo mit Zugang eines Benutzers, sonst Paket der Gruppe, sonst Gratispaket.
     *
     * Seit 4.6.2 zählt auch eine Testphase (B46-11). Sie geht einem Paket zum Preis 0 vor, ein bezahltes Abo geht ihr vor (K462-04); ein
     * gleich teures oder teureres Paket über eine Gruppe ebenso. Ein pausiertes Abo (`suspended`) gibt keinen Zugang.
     */
    public function getUserSubscription(int $userId): ?object
    {
        $cacheKey = 'user_subscription_' . $userId;
        
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }
        
        // Release-Prüfung 4.1.0 (FUN-410-28): Ein Abo mit wiederkehrender Zahlung beim Anbieter (nicht gekündigt) behält
        // den Zugang bis zu `grace_period_days` über das Laufzeitende hinaus, bis die Verlängerung eintrifft.
        // Gekündigte, erstattete und manuell bzw. per Rechnung bezahlte Abos enden mit `end_date`.
        // 4.6.1: Dieselbe Bedingung lesen Downloads und Zugriffsregeln (B46-07), seit 4.6.2 samt Status.
        $access = Services\Access\Membership::accessSql('us', $this->getIntSetting('grace_period_days', 3, 0, 365));
        $rank = Services\Access\Membership::rankSql('us', 'sp');
        $stmt = $this->db->prepare("
            SELECT us.*, sp.*,
                   us.id as subscription_id,
                   sp.id as plan_id
            FROM {$this->db->prefix()}user_subscriptions us
            JOIN {$this->db->prefix()}subscription_plans sp ON us.plan_id = sp.id
            WHERE us.user_id = ?
              AND ({$access} OR us.status = 'suspended')
            ORDER BY {$access} DESC, {$rank} DESC, us.created_at DESC, us.id DESC
            LIMIT 1
        ");
        
        $stmt->execute([$userId]);
        $subscription = $stmt->fetch();
        // Ein pausiertes Abo gibt keinen Zugang; gemerkt nur für pausedSubscription().
        $this->cache[$cacheKey . '_paused'] = $subscription && $subscription->status === 'suspended' ? $subscription : false;
        if ($this->cache[$cacheKey . '_paused'] !== false) {
            $subscription = false;
        }
        
        // Fallback: Check Group Subscription
        if (!$subscription) {
            $subscription = $this->getUserGroupSubscription($userId);
        } elseif ((string) ($subscription->status ?? '') === 'trial') {
            $group = $this->getUserGroupSubscription($userId);
            if ($group !== null && (float) $group->price_monthly >= (float) $subscription->price_monthly) {
                $subscription = $group;
            }
        }
        
        // Fallback: Free Plan
        if (!$subscription) {
            $subscription = $this->getFreePlan();
        }
        
        $this->cache[$cacheKey] = $subscription ?: null;
        return $this->cache[$cacheKey];
    }

    /**
     * Pausiertes Abo eines Benutzers samt Paket (4.6.2), solange kein anderes eigenes Abo Zugang gibt. Nach getUserSubscription() ohne
     * weitere Abfrage.
     */
    public function pausedSubscription(int $userId): ?object
    {
        $key = 'user_subscription_' . $userId . '_paused';
        if (!isset($this->cache[$key])) {
            $this->getUserSubscription($userId);
        }

        return ($this->cache[$key] ?? false) ?: null;
    }

    /**
     * Prüft, ob die systemweite Limit-/Abo-Durchsetzung aktiv ist.
     */
    public function isLimitEnforcementEnabled(): bool
    {
        if (class_exists('\CMS\Services\CoreModuleService')) {
            return \CMS\Services\CoreModuleService::getInstance()->isModuleEnabled('subscription_limits');
        }

        return $this->getSetting('subscription_limits_enabled', '1') === '1';
    }
    
    /**
     * Holt Abo durch Gruppen-Mitgliedschaft
     */
    private function getUserGroupSubscription(int $userId): ?object
    {
        $stmt = $this->db->prepare("
            SELECT ug.*, sp.*,
                   ug.id as group_id,
                   sp.id as plan_id
            FROM {$this->db->getPrefix()}user_group_members ugm
            JOIN {$this->db->getPrefix()}user_groups ug ON ugm.group_id = ug.id
            JOIN {$this->db->getPrefix()}subscription_plans sp ON ug.plan_id = sp.id
            WHERE ugm.user_id = ?
              AND ug.is_active = 1
              AND sp.is_active = 1
            ORDER BY sp.price_monthly DESC
            LIMIT 1
        ");
        
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }
    
    /**
     * Kostenloses Paket für Konten ohne Abo oder null. Nur ein Paket zum Preis 0 kommt infrage (4.4.6): Vorher galt ersatzweise
     * das günstigste kostenpflichtige, und ein Konto ohne Kauf nutzte dessen Leistungen.
     */
    private function getFreePlan(): ?object
    {
        $stmt = $this->db->query("
            SELECT * FROM {$this->db->getPrefix()}subscription_plans
            WHERE is_active = 1 AND COALESCE(price_monthly, 0) = 0 AND COALESCE(price_yearly, 0) = 0
            ORDER BY (slug = 'free') DESC, sort_order ASC, id ASC
            LIMIT 1
        ");
        
        return $stmt->fetch() ?: null;
    }
    
    /**
     * Prüft ob Benutzer Zugriff auf Plugin hat
     */
    public function canAccessPlugin(int $userId, string $pluginSlug): bool
    {
        if (!$this->isLimitEnforcementEnabled()) {
            return true;
        }

        $subscription = $this->getUserSubscription($userId);
        
        if (!$subscription) {
            return false;
        }
        
        $fieldName = 'plugin_' . str_replace('-', '_', $pluginSlug);
        
        return !empty($subscription->{$fieldName});
    }
    
    /**
     * Prüft ob Limit erreicht ist
     */
    public function checkLimit(int $userId, string $resourceType): bool
    {
        if (!$this->isLimitEnforcementEnabled()) {
            return true;
        }

        $subscription = $this->getUserSubscription($userId);
        
        if (!$subscription) {
            return false;
        }
        
        $limitKey = str_replace('-', '_', $resourceType);
        // Spalte heißt limit_storage_mb – Ressourcenname „storage“ darauf abbilden.
        if ($limitKey === 'storage') {
            $limitKey = 'storage_mb';
        }
        $limitField = 'limit_' . $limitKey;
        $limit = (int) ($subscription->{$limitField} ?? 0);
        
        // -1 = unlimited
        if ($limit === -1) {
            return true;
        }
        
        // 0 = disabled
        if ($limit === 0) {
            return false;
        }
        
        // Check current usage
        $currentCount = $this->getCurrentUsage($userId, $resourceType);
        
        return $currentCount < $limit;
    }

    /**
     * Liest ein Setting aus der DB mit kleinem Runtime-Cache.
     */
    private function getSetting(string $key, string $default = ''): string
    {
        if (array_key_exists($key, $this->settingsCache)) {
            return $this->settingsCache[$key];
        }

        $this->settingsCache[$key] = Services\OptionStore::getInstance()->get($key) ?? $default;

        return $this->settingsCache[$key];
    }

    private function getIntSetting(string $key, int $default, int $min, int $max): int
    {
        return max($min, min($max, (int) $this->getSetting($key, (string) $default)));
    }

    /**
     * @return array{warning_days:int,auto_renewal_enabled:bool,grace_period_days:int,notification_email_configured:bool}
     */
    public function getRenewalSettings(): array
    {
        return [
            'warning_days' => $this->getIntSetting('notification_before_expiry', 7, 0, 365),
            'auto_renewal_enabled' => $this->getSetting('auto_renewal', '1') === '1',
            'grace_period_days' => $this->getIntSetting('grace_period_days', 3, 0, 365),
            'notification_email_configured' => trim($this->getSetting('notification_email', '')) !== '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeSubscriptionData(object|array|null $subscription): array
    {
        if (is_object($subscription)) {
            $subscription = (array) $subscription;
        }

        if (!is_array($subscription)) {
            return [];
        }

        return $subscription;
    }

    private function parseDateValue(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveSubscriptionDueDate(array $subscription): ?\DateTimeImmutable
    {
        // FUN-410-28: Bei Abos mit Anbieter-Verlängerung ist `current_period_end` das Laufzeitende der bezahlten Periode.
        // 42X-13 (4.2.8): `current_period_end` steht seit DB-420-02 in UTC, die übrigen Spalten in Ortszeit. Ohne
        // Umrechnung zeigte die Mitgliederseite das UTC-Datum als Ortszeit (z. B. 28.03. 23:30 statt 29.03. 01:30).
        $periodEnd = trim((string) ($subscription['current_period_end'] ?? ''));
        if ($periodEnd !== '') {
            try {
                return (new \DateTimeImmutable($periodEnd, new \DateTimeZone('UTC')))
                    ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
            } catch (\Throwable) {
                // ungültiger Wert: wie bisher auf die Ortszeit-Spalten zurückfallen
            }
        }
        $candidates = [
            (string) ($subscription['current_period_end'] ?? ''),
            (string) ($subscription['next_billing_date'] ?? ''),
            (string) ($subscription['end_date'] ?? ''),
            (string) ($subscription['expires_at'] ?? ''),
        ];

        foreach ($candidates as $candidate) {
            $parsed = $this->parseDateValue($candidate);
            if ($parsed instanceof \DateTimeImmutable) {
                return $parsed;
            }
        }

        return null;
    }

    private function calculateDayDifference(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $from->setTime(0, 0)->diff($to->setTime(0, 0))->format('%r%a');
    }

    private function formatDueLabel(\DateTimeImmutable $dueAt): string
    {
        return $dueAt->format('d.m.Y H:i');
    }

    /**
     * @param array<string, mixed> $notice
     */
    private function buildRenewalAdminSummary(array $notice): string
    {
        $daysUntilDue = isset($notice['days_until_due']) ? (int) $notice['days_until_due'] : null;
        $isAutoRenewal = !empty($notice['is_auto_renewal']);

        if ($daysUntilDue === null) {
            return '';
        }

        if ($daysUntilDue < 0) {
            $days = abs($daysUntilDue);
            return $isAutoRenewal
                ? 'Verlängerung seit ' . $days . ' Tag' . ($days === 1 ? '' : 'en') . ' fällig'
                : 'Seit ' . $days . ' Tag' . ($days === 1 ? '' : 'en') . ' abgelaufen';
        }

        if ($daysUntilDue === 0) {
            return $isAutoRenewal ? 'Verlängerung heute fällig' : 'Läuft heute aus';
        }

        return $isAutoRenewal
            ? 'Verlängerung in ' . $daysUntilDue . ' Tagen'
            : 'Läuft in ' . $daysUntilDue . ' Tagen aus';
    }

    /**
     * @return array<string, mixed>
     */
    public function getSubscriptionRenewalNotice(object|array|null $subscription): array
    {
        $settings = $this->getRenewalSettings();
        $data = $this->normalizeSubscriptionData($subscription);

        $defaults = [
            'has_notice' => false,
            'is_highlighted' => false,
            'is_overdue' => false,
            'is_due_today' => false,
            'kind' => 'none',
            'severity' => 'info',
            'title' => '',
            'message' => '',
            'due_at' => '',
            'due_label' => '',
            'days_until_due' => null,
            'warning_days' => $settings['warning_days'],
            'auto_renewal_enabled' => $settings['auto_renewal_enabled'],
            'grace_period_days' => $settings['grace_period_days'],
            'is_auto_renewal' => false,
            'status' => '',
        ];

        if ($data === []) {
            return $defaults;
        }

        $dueAt = $this->resolveSubscriptionDueDate($data);
        if (!$dueAt instanceof \DateTimeImmutable) {
            return $defaults;
        }

        $now = new \DateTimeImmutable('now');
        $daysUntilDue = $this->calculateDayDifference($now, $dueAt);
        $hasNextBillingDate = trim((string) ($data['next_billing_date'] ?? '')) !== '';
        $billingCycle = strtolower(trim((string) ($data['billing_cycle'] ?? '')));
        $status = strtolower(trim((string) ($data['status'] ?? '')));
        // FUN-410-28: „Nächste Verlängerung“ gilt nur, wenn der Anbieter wiederkehrend abbucht (Stripe/Mollie-Abo, nicht
        // gekündigt). Abos ohne Anbieter (Rechnung, manuell zugewiesen) laufen zum Datum aus.
        $isProviderRenewing = trim((string) ($data['provider_subscription_id'] ?? '')) !== ''
            && trim((string) ($data['cancelled_at'] ?? '')) === '';
        $isAutoRenewal = $settings['auto_renewal_enabled'] && ($hasNextBillingDate || trim((string) ($data['current_period_end'] ?? '')) !== '')
            && $billingCycle !== 'lifetime' && $isProviderRenewing;
        $isOverdue = $daysUntilDue < 0;
        $isDueToday = $daysUntilDue === 0;
        $isHighlighted = $isOverdue || $isDueToday || ($settings['warning_days'] > 0 && $daysUntilDue > 0 && $daysUntilDue <= $settings['warning_days']);
        $dueLabel = $this->formatDueLabel($dueAt);

        $title = $isAutoRenewal ? 'Nächste Verlängerung' : 'Aktive Laufzeit';
        $message = $isAutoRenewal
            ? 'Die nächste Verlängerung ist am ' . $dueLabel . ' vorgesehen.'
            : 'Die aktuelle Laufzeit endet am ' . $dueLabel . '.';
        $kind = $isAutoRenewal ? 'renewal_scheduled' : 'active_until';
        $severity = 'info';

        if ($isOverdue) {
            $kind = $isAutoRenewal ? 'renewal_overdue' : 'expired';
            $severity = 'danger';
            $title = $isAutoRenewal ? 'Verlängerung überfällig' : 'Abo abgelaufen';
            $message = $isAutoRenewal
                ? 'Die nächste Verlängerung war für ' . $dueLabel . ' vorgesehen. Zahlungs- und Vertragsstatus prüfen.'
                : 'Die Laufzeit endete am ' . $dueLabel . '.';

            // FUN-410-28: Die Kulanzzeit gilt nur für Abos mit Anbieter-Verlängerung (siehe getUserSubscription()).
            if ($isAutoRenewal && $settings['grace_period_days'] > 0) {
                $message .= ' Der Zugang bleibt bis zum Eingang der Zahlung, längstens ' . $settings['grace_period_days'] . ' Tage nach diesem Datum, bestehen.';
            }
        } elseif ($isDueToday) {
            $kind = $isAutoRenewal ? 'renewal_due' : 'expires_today';
            $severity = 'warning';
            $title = $isAutoRenewal ? 'Verlängerung heute fällig' : 'Abo läuft heute aus';
            $message = $isAutoRenewal
                ? 'Die nächste Verlängerung ist heute fällig.'
                : 'Die aktuelle Laufzeit endet heute.';
        } elseif ($isHighlighted) {
            $kind = $isAutoRenewal ? 'renewal_soon' : 'expiring_soon';
            $severity = 'warning';
            $title = $isAutoRenewal ? 'Verlängerung bald fällig' : 'Abo läuft bald aus';
            $message = $isAutoRenewal
                ? 'Die nächste Verlängerung ist in ' . $daysUntilDue . ' Tagen fällig.'
                : 'Die aktuelle Laufzeit endet in ' . $daysUntilDue . ' Tagen.';
        }

        return [
            'has_notice' => true,
            'is_highlighted' => $isHighlighted,
            'is_overdue' => $isOverdue,
            'is_due_today' => $isDueToday,
            'kind' => $kind,
            'severity' => $severity,
            'title' => $title,
            'message' => $message,
            'due_at' => $dueAt->format('Y-m-d H:i:s'),
            'due_label' => $dueLabel,
            'days_until_due' => $daysUntilDue,
            'warning_days' => $settings['warning_days'],
            'auto_renewal_enabled' => $settings['auto_renewal_enabled'],
            'grace_period_days' => $settings['grace_period_days'],
            'is_auto_renewal' => $isAutoRenewal,
            'status' => $status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getRenewalOverview(int $limit = 10): array
    {
        $settings = $this->getRenewalSettings();
        $limit = max(1, min(25, $limit));
        $now = new \DateTimeImmutable('now');
        $cutoff = $now->modify('+' . $settings['warning_days'] . ' days');
        $defaultOverview = [
            'warning_days' => $settings['warning_days'],
            'auto_renewal_enabled' => $settings['auto_renewal_enabled'],
            'grace_period_days' => $settings['grace_period_days'],
            'counts' => [
                'total' => 0,
                'overdue' => 0,
                'upcoming' => 0,
            ],
            'items' => [],
            'basis_note' => $settings['warning_days'] > 0
                ? 'Die Hinweise basieren auf dem globalen Ablaufhinweis von ' . $settings['warning_days'] . ' Tagen. Bei aktiver Auto-Verlängerung wird das Fälligkeitsdatum als Renewal-Termin interpretiert.'
                : 'Die Hinweise zeigen nur heute fällige oder bereits überfällige Abos. Bei aktiver Auto-Verlängerung wird das Fälligkeitsdatum als Renewal-Termin interpretiert.',
        ];

        try {
            $countRow = $this->db->get_row(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN COALESCE(us.next_billing_date, us.end_date) < ? THEN 1 ELSE 0 END) AS overdue
                 FROM {$this->db->getPrefix()}user_subscriptions us
                 WHERE us.status IN ('active', 'trial')
                   AND COALESCE(us.next_billing_date, us.end_date) IS NOT NULL
                   AND COALESCE(us.next_billing_date, us.end_date) <= ?",
                [$now->format('Y-m-d H:i:s'), $cutoff->format('Y-m-d H:i:s')]
            );

            $rows = $this->db->get_results(
                "SELECT us.id AS subscription_id,
                        us.user_id,
                        us.plan_id,
                        us.status,
                        us.billing_cycle,
                        us.start_date,
                        us.end_date,
                        us.next_billing_date,
                        us.cancelled_at,
                        u.username,
                        u.email,
                        sp.name AS plan_name
                 FROM {$this->db->getPrefix()}user_subscriptions us
                 LEFT JOIN {$this->db->getPrefix()}users u ON us.user_id = u.id
                 LEFT JOIN {$this->db->getPrefix()}subscription_plans sp ON us.plan_id = sp.id
                 WHERE us.status IN ('active', 'trial')
                   AND COALESCE(us.next_billing_date, us.end_date) IS NOT NULL
                   AND COALESCE(us.next_billing_date, us.end_date) <= ?
                 ORDER BY COALESCE(us.next_billing_date, us.end_date) ASC
                 LIMIT {$limit}",
                [$cutoff->format('Y-m-d H:i:s')]
            ) ?: [];
        } catch (\Throwable) {
            return $defaultOverview;
        }

        $total = (int) ($countRow->total ?? 0);
        $overdue = (int) ($countRow->overdue ?? 0);
        $items = [];

        foreach ($rows as $row) {
            $data = (array) $row;
            $notice = $this->getSubscriptionRenewalNotice($data);
            if (empty($notice['has_notice'])) {
                continue;
            }

            $items[] = [
                'subscription_id' => (int) ($data['subscription_id'] ?? 0),
                'user_id' => (int) ($data['user_id'] ?? 0),
                'username' => trim((string) ($data['username'] ?? '')),
                'email' => trim((string) ($data['email'] ?? '')),
                'plan_name' => trim((string) ($data['plan_name'] ?? '')),
                'status' => trim((string) ($data['status'] ?? 'active')),
                'billing_cycle' => trim((string) ($data['billing_cycle'] ?? 'monthly')),
                'due_at' => (string) ($notice['due_at'] ?? ''),
                'due_label' => (string) ($notice['due_label'] ?? ''),
                'days_until_due' => $notice['days_until_due'],
                'severity' => (string) ($notice['severity'] ?? 'info'),
                'kind' => (string) ($notice['kind'] ?? 'none'),
                'summary' => $this->buildRenewalAdminSummary($notice),
                'is_auto_renewal' => !empty($notice['is_auto_renewal']),
            ];
        }

        $defaultOverview['counts'] = [
            'total' => $total,
            'overdue' => $overdue,
            'upcoming' => max(0, $total - $overdue),
        ];
        $defaultOverview['items'] = $items;

        return $defaultOverview;
    }
    
    /**
     * Holt aktuelle Nutzung
     */
    public function getCurrentUsage(int $userId, string $resourceType): int
    {
        $stmt = $this->db->prepare("
            SELECT current_count
            FROM {$this->db->getPrefix()}subscription_usage
            WHERE user_id = ? AND resource_type = ?
        ");
        
        $stmt->execute([$userId, $resourceType]);
        $result = $stmt->fetch();
        
        return $result ? (int)$result->current_count : 0;
    }
    
    /**
     * Aktualisiert Nutzungszähler
     */
    public function updateUsage(int $userId, string $resourceType, int $count): bool
    {
        $existing = $this->db->prepare("
            SELECT id FROM {$this->db->getPrefix()}subscription_usage
            WHERE user_id = ? AND resource_type = ?
        ");
        $existing->execute([$userId, $resourceType]);
        
        if ($existing->fetch()) {
            return $this->db->update('subscription_usage', 
                ['current_count' => $count],
                ['user_id' => $userId, 'resource_type' => $resourceType]
            );
        } else {
            return $this->db->insert('subscription_usage', [
                'user_id' => $userId,
                'resource_type' => $resourceType,
                'current_count' => $count
            ]) > 0;
        }
    }
    
    /**
     * Weist Benutzer ein Abo zu. Es ersetzt jedes laufende, seit 4.6.2 auch eine Testphase und ein pausiertes Abo; sonst liefe die
     * Testphase neben dem gekauften Paket weiter, und ein Fortsetzen ergäbe zwei Abos. Die Uhr der Mitgliedschaft läuft weiter oder beginnt
     * neu, siehe {@see Services\Access\MembershipClock}.
     */
    public function assignSubscription(int $userId, int $planId, string $billingCycle = 'monthly'): bool
    {
        $startDate = date('Y-m-d H:i:s');
        // Vor dem Beenden des alten Abos: Seine Karenz zählt als genutzte Zeit.
        try {
            $accessSince = $this->hasClock() ? Services\Access\MembershipClock::beginFor($userId, $planId, $startDate) : null;
        } catch (\Throwable $e) {
            $accessSince = null; // Bleibt leer und wird beim Lesen berechnet.
            error_log('SubscriptionManager::assignSubscription() Beginn nicht ermittelt: ' . $e->getMessage());
        }

        // Release-Prüfung 4.1.0 (FUN-410-21): Ein Tarifwechsel ersetzt das alte Abo. Dessen wiederkehrende Zahlung
        // beim Anbieter wird beendet, sonst würde das alte Paket weiter abgebucht (Doppelabbuchung).
        try {
            $keep = \CMS\Services\Payments\PaymentService::$assigningProviderSubscriptionId;
            $previous = $this->db->get_results(
                "SELECT * FROM {$this->db->prefix()}user_subscriptions WHERE user_id = ? AND status IN ('active', 'trial', 'suspended') AND provider_subscription_id IS NOT NULL AND provider_subscription_id <> ''",
                [$userId]
            ) ?: [];
            foreach ($previous as $row) {
                $row = (array) $row;
                if ($keep !== '' && hash_equals((string) $row['provider_subscription_id'], $keep)) {
                    continue;
                }
                // 4.4.6: scheitert das, läuft der Wechsel weiter und ein Alarm nennt das Anbieter-Abo.
                \CMS\Services\Payments\PaymentService::getInstance()->endRecurring($row, 'plan_change');
            }
        } catch (\Throwable $e) {
            error_log('SubscriptionManager::assignSubscription() Anbieter-Abo nicht beendet: ' . $e->getMessage());
        }

        // Deaktiviere alte Abos
        $replaced = 0;
        try {
            $replaced = $this->db->execute(
                "UPDATE {$this->db->prefix()}user_subscriptions SET status = 'cancelled', cancelled_at = ? WHERE user_id = ? AND status IN ('active', 'trial', 'suspended')",
                [$startDate, $userId]
            )->rowCount();
        } catch (\Throwable $e) {
            error_log('SubscriptionManager::assignSubscription() altes Abo nicht beendet: ' . $e->getMessage());
        }
        
        // Erstelle neues Abo
        $endDate = null;
        $nextBilling = null;
        
        // 4.3.0 (W4.2, AP-08 INFO-6): am Monatsletzten bleiben (31.01. → 28./29.02.).
        $next = \CMS\Services\Payments\BillingCycle::shift(time(), $billingCycle, 1, new \DateTimeZone(date_default_timezone_get()));
        if ($next !== null) {
            $nextBilling = date('Y-m-d H:i:s', $next);
            $endDate = $nextBilling;
        }
        
        $result = $this->db->insert('user_subscriptions', [
            'user_id' => $userId,
            'plan_id' => $planId,
            'status' => 'active',
            'billing_cycle' => $billingCycle,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'next_billing_date' => $nextBilling
        ] + ($accessSince !== null ? ['access_since' => $accessSince] : []));
        
        // Clear cache
        unset($this->cache['user_subscription_' . $userId]);
        
        Hooks::doAction('subscription_assigned', $userId, $planId);

        // 4.6.2: War das ersetzte Abo eine Testphase, ist sie damit abgeschlossen.
        if ($replaced > 0 && $result > 0) {
            try {
                Services\Access\TrialService::getInstance()->closeAfterAssignment($userId, $planId);
            } catch (\Throwable $e) {
                error_log('SubscriptionManager::assignSubscription() Testphase nicht abgeschlossen: ' . $e::class);
            }
        }

        return $result > 0;
    }

    /**
     * Laufendes Abo sofort beenden (Bestellungen & Zuweisung, 4.4.4), seit 4.6.2 auch eine Testphase und ein pausiertes. Eine wiederkehrende Zahlung wird zuerst beim Anbieter
     * beendet; scheitert das, bleibt das Abo unverändert, sonst liefe die Abbuchung ohne Gegenleistung weiter.
     *
     * @return array{success: bool, error?: string, user_id?: int, plan_id?: int}
     */
    public function endSubscription(int $subscriptionId): array
    {
        $row = $this->db->get_row("SELECT * FROM {$this->db->prefix()}user_subscriptions WHERE id = ? AND status IN ('active', 'trial', 'suspended')", [$subscriptionId]);
        if ($row === null) {
            return ['success' => false, 'error' => 'Laufendes Abo nicht gefunden.'];
        }
        $subscription = (array) $row;
        $result = \CMS\Services\Payments\PaymentService::getInstance()->cancelRecurring($subscription, false);
        if (empty($result['success'])) {
            return ['success' => false, 'error' => 'Die wiederkehrende Zahlung konnte beim Anbieter nicht beendet werden. Das Abo bleibt aktiv.'];
        }
        $now = date('Y-m-d H:i:s');
        // `cancelled_at` ist das tatsächliche Ende (Uhr der Mitgliedschaft), auch wenn das Mitglied schon früher gekündigt hat.
        $this->db->execute(
            "UPDATE {$this->db->prefix()}user_subscriptions
                SET status = 'cancelled', cancelled_at = ?, end_date = CASE WHEN end_date IS NULL OR end_date > ? THEN ? ELSE end_date END, next_billing_date = NULL
              WHERE id = ? AND status IN ('active', 'trial', 'suspended')",
            [$now, $now, $now, $subscriptionId]
        );
        unset($this->cache['user_subscription_' . (int) $subscription['user_id']]);
        Hooks::doAction('cms_subscription_ended', $subscriptionId, (int) $subscription['user_id']);
        if ((string) $subscription['status'] === 'trial') {
            try {
                Services\Access\TrialService::getInstance()->closeAfterEnd($subscriptionId);
            } catch (\Throwable $e) {
                error_log('SubscriptionManager::endSubscription() Testphase nicht abgeschlossen: ' . $e::class);
            }
        }

        return ['success' => true, 'user_id' => (int) $subscription['user_id'], 'plan_id' => (int) $subscription['plan_id']];
    }

    /** Spalten für Beginn und Pause vorhanden (Schema v38)? Große Tabellen bekommen sie erst im Datenbank-Update. */
    private function hasClock(): bool
    {
        return $this->db->columnExists($this->db->prefix() . 'user_subscriptions', 'paused_at');
    }

    /**
     * Abo pausieren (4.6.2): kein Zugang, Laufzeit und Uhr der Mitgliedschaft stehen. Nur laufende Abos ohne Abbuchung beim
     * Zahlungsanbieter; der bucht sonst weiter ab. Eine Testphase lässt sich nicht pausieren.
     *
     * @return array{success: bool, error?: string, user_id?: int, plan_id?: int}
     */
    public function pauseSubscription(int $subscriptionId): array
    {
        if (!$this->hasClock()) {
            return ['success' => false, 'error' => 'Das Datenbank-Update steht noch aus. Danach lassen sich Abos pausieren.'];
        }
        $now = date('Y-m-d H:i:s');
        $row = $this->db->get_row("SELECT * FROM {$this->db->prefix()}user_subscriptions WHERE id = ?", [$subscriptionId]);
        $error = match (true) {
            $row === null => 'Abo nicht gefunden.',
            $row->status === 'suspended' => 'Das Abo ist schon pausiert.',
            $row->status === 'trial' => 'Eine Testphase lässt sich nicht pausieren.',
            (string) $row->provider_subscription_id !== '' => 'Dieses Abo bucht der Zahlungsanbieter ab. Es lässt sich nicht pausieren.',
            $row->status !== 'active' || ($row->end_date !== null && $row->end_date <= $now) => 'Das Abo läuft nicht mehr.',
            default => '',
        };
        if ($error !== '') {
            return ['success' => false, 'error' => $error];
        }
        // Bedingt: Zwischen Lesen und Schreiben kann ein Abo beim Anbieter oder ein Wechsel dazukommen.
        $done = $this->db->execute(
            "UPDATE {$this->db->prefix()}user_subscriptions SET status = 'suspended', paused_at = ?, access_since = COALESCE(access_since, ?)
              WHERE id = ? AND status = 'active' AND (provider_subscription_id IS NULL OR provider_subscription_id = '') AND (end_date IS NULL OR end_date > ?)",
            [$now, Services\Access\MembershipClock::forSubscription((array) $row), $subscriptionId, $now]
        )->rowCount() === 1;
        if (!$done) {
            return ['success' => false, 'error' => 'Das Abo wurde inzwischen geändert. Lade die Seite neu.'];
        }
        Hooks::doAction('cms_subscription_paused', $subscriptionId, (int) $row->user_id);

        return ['success' => true, 'user_id' => (int) $row->user_id, 'plan_id' => (int) $row->plan_id];
    }

    /**
     * Pausiertes Abo fortsetzen (4.6.2): Beginn, Ende und nächste Abrechnung verschieben sich um die Dauer der Pause. Bei einem Abo, das
     * vor 4.6.2 auf `suspended` gesetzt wurde, ist die Dauer unbekannt; es läuft mit seinem alten Ende weiter.
     *
     * @return array{success: bool, error?: string, user_id?: int, plan_id?: int, end_date?: string|null}
     */
    public function resumeSubscription(int $subscriptionId): array
    {
        if (!$this->hasClock()) {
            return ['success' => false, 'error' => 'Das Datenbank-Update steht noch aus. Danach lässt sich das Abo fortsetzen.'];
        }
        $now = date('Y-m-d H:i:s');
        $row = $this->db->get_row("SELECT * FROM {$this->db->prefix()}user_subscriptions WHERE id = ? AND status = 'suspended'", [$subscriptionId]);
        if ($row === null) {
            return ['success' => false, 'error' => 'Das Abo ist nicht pausiert.'];
        }
        $paused = $row->paused_at;
        $move = static fn (?string $value): ?string => $value === null || $paused === null ? $value : Services\Access\MembershipClock::move($value, $paused, $now);
        $end = $move($row->end_date);
        if ($end !== null && $end <= $now) {
            return ['success' => false, 'error' => 'Die Laufzeit ist abgelaufen. Weise das Paket neu zu.'];
        }
        // `current_period_end` steht in UTC. Verschoben wird in Ortszeit, sonst wiche es nach einer Zeitumstellung vom Ende ab.
        $period = $row->current_period_end;
        if ($period !== null && $paused !== null) {
            $utc = new \DateTimeZone('UTC');
            $local = new \DateTimeZone(date_default_timezone_get());
            $moved = $move((new \DateTimeImmutable($period, $utc))->setTimezone($local)->format('Y-m-d H:i:s'));
            $period = (new \DateTimeImmutable($moved, $local))->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        $done = $this->db->execute(
            "UPDATE {$this->db->prefix()}user_subscriptions SET status = 'active', paused_at = NULL, access_since = ?, end_date = ?, next_billing_date = ?, current_period_end = ?
              WHERE id = ? AND status = 'suspended' AND paused_at <=> ?",
            [$move(Services\Access\MembershipClock::forSubscription((array) $row)), $end, $move($row->next_billing_date), $period, $subscriptionId, $paused]
        )->rowCount() === 1;
        if (!$done) {
            return ['success' => false, 'error' => 'Das Abo wurde inzwischen geändert. Lade die Seite neu.'];
        }
        Hooks::doAction('cms_subscription_resumed', $subscriptionId, (int) $row->user_id);

        return ['success' => true, 'user_id' => (int) $row->user_id, 'plan_id' => (int) $row->plan_id, 'end_date' => $end];
    }

    /**
     * Beginn der Mitgliedschaft eines laufenden oder pausierten Abos ändern (4.6.2). Er zählt für Inhalte, die erst ab einem Tag frei sind;
     * Laufzeit und Preis bleiben. Recht, Begründung und Protokoll sind Sache des Aufrufers.
     *
     * @param string $date neuer Beginn als `Y-m-d`, spätestens heute, in einer Pause spätestens deren Beginn
     * @param string $expected bisher angezeigter Beginn als `Y-m-d` ('' = keiner); wurde er inzwischen geändert, bleibt alles, wie es ist
     * @return array{success: bool, error?: string, user_id?: int, plan_id?: int, from?: string, to?: string}
     */
    public function changeBegin(int $subscriptionId, string $date, string $expected): array
    {
        if (!$this->hasClock()) {
            return ['success' => false, 'error' => 'Das Datenbank-Update steht noch aus. Danach lässt sich der Beginn ändern.'];
        }
        $row = $this->db->get_row("SELECT * FROM {$this->db->prefix()}user_subscriptions WHERE id = ? AND status IN ('active', 'trial', 'suspended')", [$subscriptionId]);
        if ($row === null) {
            return ['success' => false, 'error' => 'Das Abo läuft nicht mehr.'];
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $latest = substr((string) ($row->paused_at ?? date('Y-m-d')), 0, 10);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date || $date < '1990-01-01') {
            return ['success' => false, 'error' => 'Gib ein gültiges Datum an.'];
        }
        if ($date > $latest) {
            return ['success' => false, 'error' => $row->paused_at !== null ? 'Der Beginn darf nicht nach dem Beginn der Pause liegen.' : 'Der Beginn darf nicht in der Zukunft liegen.'];
        }
        $from = substr((string) Services\Access\MembershipClock::forSubscription((array) $row), 0, 10);
        if ($from !== $expected) {
            return ['success' => false, 'error' => 'Der Beginn wurde inzwischen geändert. Lade die Seite neu.'];
        }
        if ($from === $date) {
            return ['success' => false, 'error' => 'Das ist schon der Beginn.'];
        }
        if ($this->db->execute(
            "UPDATE {$this->db->prefix()}user_subscriptions SET access_since = ? WHERE id = ? AND status = ? AND access_since <=> ? AND paused_at <=> ?",
            [$date . ' 00:00:00', $subscriptionId, $row->status, $row->access_since, $row->paused_at]
        )->rowCount() !== 1) {
            return ['success' => false, 'error' => 'Das Abo wurde inzwischen geändert. Lade die Seite neu.'];
        }
        Hooks::doAction('cms_subscription_begin_changed', $subscriptionId, (int) $row->user_id, $date, $from);

        return ['success' => true, 'user_id' => (int) $row->user_id, 'plan_id' => (int) $row->plan_id, 'from' => $from, 'to' => $date];
    }

    /**
     * Weist einem neuen Benutzer das konfigurierte Standardpaket zu, sofern eines aktiv hinterlegt ist.
     */
    public function assignConfiguredDefaultPlan(int $userId, string $billingCycle = 'monthly'): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $planId = (int) $this->getSetting('subscription_default_plan_id', '0');
        if ($planId <= 0) {
            return true;
        }

        $plan = $this->getPlan($planId);
        if ($plan === null || (int) ($plan->is_active ?? 0) !== 1) {
            return false;
        }

        $billingCycle = in_array($billingCycle, ['monthly', 'yearly', 'lifetime'], true)
            ? $billingCycle
            : 'monthly';

        $existing = $this->db->prepare("\n            SELECT id\n            FROM {$this->db->getPrefix()}user_subscriptions\n            WHERE user_id = ?\n              AND status IN ('active', 'trial', 'suspended')\n            LIMIT 1\n        ");
        $existing->execute([$userId]);

        if ($existing->fetch()) {
            return true;
        }

        return $this->assignSubscription($userId, $planId, $billingCycle);
    }
    
    /**
     * Holt alle Pläne
     */
    public function getAllPlans(): array
    {
        $stmt = $this->db->query("
            SELECT * FROM {$this->db->getPrefix()}subscription_plans
            WHERE is_active = 1
            ORDER BY sort_order ASC, price_monthly ASC
        ");
        
        return $stmt->fetchAll() ?: [];
    }
    
    /**
     * Holt Plan nach ID
     */
    public function getPlan(int $planId): ?object
    {
        $stmt = $this->db->prepare("
            SELECT * FROM {$this->db->getPrefix()}subscription_plans
            WHERE id = ?
        ");
        
        $stmt->execute([$planId]);
        return $stmt->fetch() ?: null;
    }
    
    /**
     * Erstellt Standard-Pakete
     */
    public function seedDefaultPlans(): void
    {
        $plans = [
            [
                'name' => 'Free',
                'slug' => 'free',
                'description' => 'Kostenloser Basis-Zugang mit eingeschränkten Features',
                'price_monthly' => 0.00,
                'price_yearly' => 0.00,
                'limit_experts' => 1,
                'limit_companies' => 1,
                'limit_events' => 5,
                'limit_speakers' => 1,
                'limit_storage_mb' => 100,
                'plugin_experts' => 1,
                'plugin_companies' => 0,
                'plugin_events' => 1,
                'plugin_speakers' => 0,
                'feature_analytics' => 0,
                'feature_advanced_search' => 0,
                'feature_api_access' => 0,
                'feature_custom_branding' => 0,
                'feature_priority_support' => 0,
                'feature_export_data' => 0,
                'feature_integrations' => 0,
                'feature_custom_domains' => 0,
                'sort_order' => 1
            ],
            [
                'name' => 'Basic',
                'slug' => 'basic',
                'description' => 'Ideal für Einzelpersonen und kleine Projekte',
                'price_monthly' => 9.99,
                'price_yearly' => 99.00,
                'limit_experts' => 5,
                'limit_companies' => 3,
                'limit_events' => 20,
                'limit_speakers' => 5,
                'limit_storage_mb' => 500,
                'plugin_experts' => 1,
                'plugin_companies' => 1,
                'plugin_events' => 1,
                'plugin_speakers' => 1,
                'feature_analytics' => 0,
                'feature_advanced_search' => 1,
                'feature_api_access' => 0,
                'feature_custom_branding' => 0,
                'feature_priority_support' => 0,
                'feature_export_data' => 1,
                'feature_integrations' => 0,
                'feature_custom_domains' => 0,
                'sort_order' => 2
            ],
            [
                'name' => 'Professional',
                'slug' => 'professional',
                'description' => 'Für professionelle Anwender und wachsende Teams',
                'price_monthly' => 29.99,
                'price_yearly' => 299.00,
                'limit_experts' => 20,
                'limit_companies' => 10,
                'limit_events' => 100,
                'limit_speakers' => 20,
                'limit_storage_mb' => 2000,
                'plugin_experts' => 1,
                'plugin_companies' => 1,
                'plugin_events' => 1,
                'plugin_speakers' => 1,
                'feature_analytics' => 1,
                'feature_advanced_search' => 1,
                'feature_api_access' => 1,
                'feature_custom_branding' => 1,
                'feature_priority_support' => 0,
                'feature_export_data' => 1,
                'feature_integrations' => 1,
                'feature_custom_domains' => 0,
                'sort_order' => 3
            ],
            [
                'name' => 'Business',
                'slug' => 'business',
                'description' => 'Für Unternehmen mit erweiterten Anforderungen',
                'price_monthly' => 79.99,
                'price_yearly' => 799.00,
                'limit_experts' => 100,
                'limit_companies' => 50,
                'limit_events' => 500,
                'limit_speakers' => 100,
                'limit_storage_mb' => 10000,
                'plugin_experts' => 1,
                'plugin_companies' => 1,
                'plugin_events' => 1,
                'plugin_speakers' => 1,
                'feature_analytics' => 1,
                'feature_advanced_search' => 1,
                'feature_api_access' => 1,
                'feature_custom_branding' => 1,
                'feature_priority_support' => 1,
                'feature_export_data' => 1,
                'feature_integrations' => 1,
                'feature_custom_domains' => 1,
                'sort_order' => 4
            ],
            [
                'name' => 'Premium',
                'slug' => 'premium',
                'description' => 'Premium-Paket mit allen Features und hohen Limits',
                'price_monthly' => 149.99,
                'price_yearly' => 1499.00,
                'limit_experts' => 500,
                'limit_companies' => 200,
                'limit_events' => 2000,
                'limit_speakers' => 500,
                'limit_storage_mb' => 50000,
                'plugin_experts' => 1,
                'plugin_companies' => 1,
                'plugin_events' => 1,
                'plugin_speakers' => 1,
                'feature_analytics' => 1,
                'feature_advanced_search' => 1,
                'feature_api_access' => 1,
                'feature_custom_branding' => 1,
                'feature_priority_support' => 1,
                'feature_export_data' => 1,
                'feature_integrations' => 1,
                'feature_custom_domains' => 1,
                'sort_order' => 5
            ],
            [
                'name' => 'Enterprise',
                'slug' => 'enterprise',
                'description' => 'Unbegrenzte Möglichkeiten für große Organisationen',
                'price_monthly' => 499.99,
                'price_yearly' => 4999.00,
                'limit_experts' => -1,
                'limit_companies' => -1,
                'limit_events' => -1,
                'limit_speakers' => -1,
                'limit_storage_mb' => 200000,
                'plugin_experts' => 1,
                'plugin_companies' => 1,
                'plugin_events' => 1,
                'plugin_speakers' => 1,
                'feature_analytics' => 1,
                'feature_advanced_search' => 1,
                'feature_api_access' => 1,
                'feature_custom_branding' => 1,
                'feature_priority_support' => 1,
                'feature_export_data' => 1,
                'feature_integrations' => 1,
                'feature_custom_domains' => 1,
                'sort_order' => 6
            ]
        ];
        
        foreach ($plans as $plan) {
            // Check if exists
            $stmt = $this->db->prepare("SELECT id FROM {$this->db->getPrefix()}subscription_plans WHERE slug = ?");
            $stmt->execute([$plan['slug']]);
            
            if (!$stmt->fetch()) {
                $this->db->insert('subscription_plans', $plan);
            }
        }
    }
}
