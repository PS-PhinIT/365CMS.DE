<?php
declare(strict_types=1);

/**
 * PackagesModule – Abo-Pakete verwalten (CRUD)
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Http\BulkAction;
use CMS\Logger;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\Membership;
use CMS\Services\Access\TrialService;

class PackagesModule
{
    private const string REQUIRED_CAPABILITY = 'manage_settings';
    private const int MAX_NAME_LENGTH = 120;
    private const int MAX_SLUG_LENGTH = 120;
    private const int MAX_DESCRIPTION_LENGTH = 2000;
    private const int MAX_HISTORY_EVENTS = 30;

    private readonly \CMS\Database $db;
    private readonly string $prefix;

    public function __construct()
    {
        $this->db     = \CMS\Database::instance();
        $this->prefix = $this->db->getPrefix();
        \CMS\SubscriptionManager::instance();
        $this->ensurePlanColumns();
    }

    private function ensurePlanColumns(): void
    {
        $table = $this->prefix . 'subscription_plans';
        $col = $this->db->get_var("SHOW COLUMNS FROM {$table} LIKE 'is_featured'");
        if (!$col) {
            $this->db->getPdo()->exec("ALTER TABLE {$table} ADD COLUMN is_featured TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active");
        }
    }

    public function getData(): array
    {
        if (!$this->canAccess()) {
            return ['packages' => [], 'stats' => ['total' => 0, 'active' => 0, 'featured' => 0]];
        }

        $table = $this->prefix . 'subscription_plans';
        $packages = $this->db->get_results(
            "SELECT sp.*,
                    (SELECT COUNT(*)
                     FROM {$this->prefix}user_subscriptions us
                     WHERE us.plan_id = sp.id
                       AND " . Membership::accessSql('us') . ") AS subscriber_count
             FROM {$table} sp
             ORDER BY sp.sort_order ASC, sp.id ASC"
        ) ?: [];

        foreach ($packages as &$pkg) {
            $pkg->features_list = array_values(array_filter([
                !empty($pkg->feature_analytics) ? 'Analytics' : null,
                !empty($pkg->feature_advanced_search) ? 'Erweiterte Suche' : null,
                !empty($pkg->feature_api_access) ? 'API-Zugriff' : null,
                !empty($pkg->feature_custom_branding) ? 'Custom Branding' : null,
                !empty($pkg->feature_priority_support) ? 'Priority Support' : null,
                !empty($pkg->feature_export_data) ? 'Datenexport' : null,
                !empty($pkg->feature_integrations) ? 'Integrationen' : null,
                !empty($pkg->feature_custom_domains) ? 'Eigene Domains' : null,
            ]));
        }

        $stats = [
            'total'    => count($packages),
            'active'   => count(array_filter($packages, fn($p) => (int)$p->is_active === 1)),
            'featured' => count(array_filter($packages, fn($p) => (int)$p->is_featured === 1)),
        ];

        $packageRows = array_map(fn($p) => (array)$p, $packages);

        return [
            'packages' => $packageRows,
            'stats' => $stats,
            'package_history' => $this->buildPackageHistoryState($packageRows),
        ];
    }

    public function seedDefaults(): array
    {
        if (!$this->canAccess()) {
            return ['success' => false, 'error' => 'Zugriff verweigert.'];
        }

        try {
            \CMS\SubscriptionManager::instance()->seedDefaultPlans();
            $this->db->execute(
                "UPDATE {$this->prefix}subscription_plans SET is_featured = CASE WHEN slug = ? THEN 1 ELSE 0 END",
                ['professional']
            );

            AuditLogger::instance()->log(
                AuditLogger::CAT_SETTING,
                'subscriptions.packages.seed_defaults',
                'Standardpakete wurden erzeugt bzw. ergänzt.',
                'subscriptions',
                null,
                ['featured_slug' => 'professional'],
                'info'
            );

            return ['success' => true, 'message' => 'Die 6 Standardpakete wurden hinterlegt bzw. ergänzt.'];
        } catch (\Throwable $e) {
            return $this->failResult('subscriptions.packages.seed_defaults_failed', 'Die Standardpakete konnten nicht angelegt werden.', $e);
        }
    }

    public function save(array $post): array
    {
        if (!$this->canAccess()) {
            return ['success' => false, 'error' => 'Zugriff verweigert.'];
        }

        $id          = (int)($post['id'] ?? 0);
        $name        = $this->sanitizeText((string)($post['name'] ?? ''), self::MAX_NAME_LENGTH);
        $slug        = $this->sanitizeSlug((string)($post['slug'] ?? ''));
        $description = $this->sanitizeText((string)($post['description'] ?? ''), self::MAX_DESCRIPTION_LENGTH);
        // Ein leeres Preisfeld hieße 0 und damit kostenlos für alle; 0 muss ausdrücklich dastehen (4.4.6).
        foreach (['price_monthly' => 'Monatspreis', 'price_yearly' => 'Jahrespreis'] as $field => $label) {
            if (isset($post[$field]) && !is_numeric($post[$field])) {
                return ['success' => false, 'error' => $label . ': Bitte eine Zahl eintragen, 0 für kostenlos.'];
            }
        }
        $priceMonthly = max(0, (float)($post['price_monthly'] ?? 0));
        $priceYearly  = max(0, (float)($post['price_yearly'] ?? 0));
        // Leere Zahlenfelder behalten den bisherigen Wert; als 0 gelesen sperrte ein geleertes Limit den Bereich (4.4.6).
        $stored   = $id > 0 ? $this->db->get_row("SELECT * FROM {$this->prefix}subscription_plans WHERE id = ?", [$id]) : null;
        $rejected = new \CMS\Http\RejectedInput();
        $number   = static fn (string $field, string $label, int $min, int $default): int => $rejected->number($label, $post[$field] ?? $default, $min, PHP_INT_MAX, (int)($stored->{$field} ?? $default));
        $sortOrder   = $number('sort_order', 'Sortierung', 0, 0);
        $isActive    = isset($post['is_active']) ? 1 : 0;
        $isFeatured  = isset($post['is_featured']) ? 1 : 0;
        $limits = [
            'limit_experts'     => $number('limit_experts', 'Experts-Limit', PHP_INT_MIN, -1),
            'limit_companies'   => $number('limit_companies', 'Firmen-Limit', PHP_INT_MIN, -1),
            'limit_events'      => $number('limit_events', 'Events-Limit', PHP_INT_MIN, -1),
            'limit_speakers'    => $number('limit_speakers', 'Speaker-Limit', PHP_INT_MIN, -1),
            'limit_storage_mb'  => $number('limit_storage_mb', 'Speicher', 0, 0),
        ];
        $plugins = [
            'plugin_experts'   => isset($post['plugin_experts']) ? 1 : 0,
            'plugin_companies' => isset($post['plugin_companies']) ? 1 : 0,
            'plugin_events'    => isset($post['plugin_events']) ? 1 : 0,
            'plugin_speakers'  => isset($post['plugin_speakers']) ? 1 : 0,
        ];
        $features = [
            'feature_analytics'        => isset($post['feature_analytics']) ? 1 : 0,
            'feature_advanced_search'  => isset($post['feature_advanced_search']) ? 1 : 0,
            'feature_api_access'       => isset($post['feature_api_access']) ? 1 : 0,
            'feature_custom_branding'  => isset($post['feature_custom_branding']) ? 1 : 0,
            'feature_priority_support' => isset($post['feature_priority_support']) ? 1 : 0,
            'feature_export_data'      => isset($post['feature_export_data']) ? 1 : 0,
            'feature_integrations'     => isset($post['feature_integrations']) ? 1 : 0,
            'feature_custom_domains'   => isset($post['feature_custom_domains']) ? 1 : 0,
        ];

        if ($name === '') {
            return ['success' => false, 'error' => 'Paketname ist erforderlich.'];
        }
        if ($slug === '') {
            $slug = $this->sanitizeSlug($name);
        }
        if ($slug === '') {
            return ['success' => false, 'error' => 'Bitte einen gültigen Paket-Slug angeben.'];
        }
        if ($this->slugExists($slug, $id)) {
            return ['success' => false, 'error' => 'Der Paket-Slug ist bereits vergeben.'];
        }

        $table = $this->prefix . 'subscription_plans';
        $data  = [
            'name'        => $name,
            'slug'        => $slug,
            'description' => $description,
            'price_monthly' => $priceMonthly,
            'price_yearly'  => $priceYearly,
            'sort_order'  => $sortOrder,
            'is_active'   => $isActive,
            'is_featured' => $isFeatured,
        ] + $limits + $plugins + $features;
        // 4.6.2: Testtage. Die Spalte fehlt vor dem Datenbank-Update; ohne das Feld bleibt der gespeicherte Wert.
        if (isset($post['trial_days']) && $this->db->columnExists($table, 'trial_days')) {
            $data['trial_days'] = $rejected->number('Testtage', $post['trial_days'], 0, TrialService::MAX_DAYS, (int) ($stored->trial_days ?? 0));
        }
        if (($data['trial_days'] ?? (int) ($stored->trial_days ?? 0)) > 0 && $priceMonthly <= 0 && $priceYearly <= 0) {
            return ['success' => false, 'error' => 'Ein kostenloses Paket hat keine Testphase. Trage einen Preis ein oder setze die Testtage auf 0.'];
        }

        try {
            if ($isFeatured === 1) {
                $this->db->execute("UPDATE {$table} SET is_featured = 0 WHERE id != ?", [$id]);
            }

            if ($id > 0) {
                $updated = $this->db->update('subscription_plans', $data, ['id' => $id]);
                if ($updated !== true) {
                    throw new \RuntimeException('Package update failed.');
                }

                AuditLogger::instance()->log(
                    AuditLogger::CAT_SETTING,
                    'subscriptions.packages.update',
                    'Paket aktualisiert.',
                    'subscriptions',
                    $id,
                    ['id' => $id, 'slug' => $slug, 'featured' => $isFeatured],
                    'info'
                );
                return $rejected->result('Paket aktualisiert.');
            } else {
                if ($isFeatured === 1) {
                    $this->db->execute("UPDATE {$table} SET is_featured = 0");
                }
                $insertId = $this->db->insert('subscription_plans', $data);
                if ($insertId === false) {
                    throw new \RuntimeException('Package insert failed.');
                }

                AuditLogger::instance()->log(
                    AuditLogger::CAT_SETTING,
                    'subscriptions.packages.create',
                    'Paket erstellt.',
                    'subscriptions',
                    (int) $insertId,
                    ['id' => (int) $insertId, 'slug' => $slug, 'featured' => $isFeatured],
                    'info'
                );
                return $rejected->result('Paket erstellt.');
            }
        } catch (\Throwable $e) {
            return $this->failResult('subscriptions.packages.save_failed', 'Paket konnte nicht gespeichert werden.', $e);
        }
    }

    public function delete(int $id): array
    {
        if (!$this->canAccess()) {
            return ['success' => false, 'error' => 'Zugriff verweigert.'];
        }

        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige ID.'];
        }

        try {
            $plan = $this->db->get_row("SELECT id, slug FROM {$this->prefix}subscription_plans WHERE id = ?", [$id]);
            if (!$plan) {
                return ['success' => false, 'error' => 'Paket nicht gefunden.'];
            }

            $activeSubscriptions = (int)$this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}user_subscriptions WHERE plan_id = ? AND status = 'active'",
                [$id]
            );
            if ($activeSubscriptions > 0) {
                return ['success' => false, 'error' => 'Das Paket ist noch aktiven Benutzern zugewiesen.'];
            }
            // 4.4.6: Probe- und pausierte Abos sowie Gruppen verlören das Paket ohne Hinweis.
            $otherSubscriptions = (int)$this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}user_subscriptions WHERE plan_id = ? AND status IN ('trial', 'suspended')",
                [$id]
            );
            if ($otherSubscriptions > 0) {
                return ['success' => false, 'error' => 'Das Paket hat noch ' . $otherSubscriptions . ' Probe- oder pausierte Abos. Bitte die Abos zuerst beenden oder das Paket deaktivieren.'];
            }
            $groups = array_map('strval', $this->db->get_col("SELECT name FROM {$this->prefix}user_groups WHERE plan_id = ? ORDER BY name LIMIT 6", [$id]));
            if ($groups !== []) {
                return ['success' => false, 'error' => 'Das Paket ist noch Gruppen zugewiesen: ' . implode(', ', array_slice($groups, 0, 5)) . (count($groups) > 5 ? ' und weiteren' : '') . '. Bitte dort zuerst ein anderes Paket wählen.'];
            }
            $defaultPlanId = (int)$this->db->get_var("SELECT option_value FROM {$this->prefix}settings WHERE option_name = 'subscription_default_plan_id' LIMIT 1");
            if ($defaultPlanId === $id) {
                return ['success' => false, 'error' => 'Das Paket ist als Standardpaket für neue Mitglieder eingestellt. Bitte unter Abo-Einstellungen zuerst ein anderes Paket wählen.'];
            }

            // 4.4.4: Bestellungen zeigen den Paketnamen über die Verknüpfung; nach dem Löschen stünde dort nur noch „–“.
            $orders = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}orders WHERE plan_id = ?", [$id]);
            if ($orders > 0) {
                return ['success' => false, 'error' => 'Zu diesem Paket gibt es ' . $orders . ' Bestellung(en). Bitte das Paket deaktivieren statt löschen, damit die Bestellungen ihren Paketnamen behalten.'];
            }

            // 4.6.1 (B46-08): Downloads und Zugriffsregeln, die das Paket verlangen, blieben sonst für alle gesperrt.
            $refusal = AccessRuleRepository::getInstance()->planRefusal($id);
            if ($refusal !== null) {
                return ['success' => false, 'error' => $refusal];
            }

            $statement = $this->db->execute(
                "DELETE FROM {$this->prefix}subscription_plans WHERE id = ? LIMIT 1",
                [$id]
            );
            if ($statement->rowCount() < 1) {
                return ['success' => false, 'error' => 'Paket wurde zwischenzeitlich entfernt. Bitte Liste neu laden.'];
            }

            AuditLogger::instance()->log(
                AuditLogger::CAT_SETTING,
                'subscriptions.packages.delete',
                'Paket gelöscht.',
                'subscriptions',
                $id,
                ['id' => $id, 'slug' => (string)($plan->slug ?? '')],
                'warning'
            );

            return ['success' => true, 'message' => 'Paket gelöscht.'];
        } catch (\Throwable $e) {
            return $this->failResult('subscriptions.packages.delete_failed', 'Paket konnte nicht gelöscht werden.', $e);
        }
    }

    public function toggleStatus(int $id): array
    {
        if (!$this->canAccess()) {
            return ['success' => false, 'error' => 'Zugriff verweigert.'];
        }

        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige ID.'];
        }

        $table   = $this->prefix . 'subscription_plans';

        try {
            $current = $this->db->get_row("SELECT slug, is_active FROM {$table} WHERE id = ?", [$id]);
            if (!$current) {
                return ['success' => false, 'error' => 'Paket nicht gefunden.'];
            }

            $newStatus = (int)$current->is_active === 1 ? 0 : 1;
            $statement = $this->db->execute(
                "UPDATE {$table} SET is_active = ? WHERE id = ? AND is_active = ? LIMIT 1",
                [$newStatus, $id, (int)$current->is_active]
            );
            if ($statement->rowCount() < 1) {
                return ['success' => false, 'error' => 'Paket wurde zwischenzeitlich geändert. Bitte Liste neu laden und erneut versuchen.'];
            }

            AuditLogger::instance()->log(
                AuditLogger::CAT_SETTING,
                'subscriptions.packages.toggle',
                $newStatus ? 'Paket aktiviert.' : 'Paket deaktiviert.',
                'subscriptions',
                $id,
                ['id' => $id, 'slug' => (string)($current->slug ?? ''), 'active' => $newStatus],
                'info'
            );

            return ['success' => true, 'message' => $newStatus ? 'Paket aktiviert.' : 'Paket deaktiviert.'];
        } catch (\Throwable $e) {
            return $this->failResult('subscriptions.packages.toggle_failed', 'Paketstatus konnte nicht geändert werden.', $e);
        }
    }

    /** 4.5.1: Mehrfachauswahl der Paketkarten, nur Aktivieren und Deaktivieren. */
    public static function bulkAction(): BulkAction
    {
        return new BulkAction('packagesBulk', [
            'activate' => ['label' => 'Aktivieren', 'done' => ['Ein Paket aktiviert.', '%d Pakete aktiviert.']],
            'deactivate' => ['label' => 'Deaktivieren', 'done' => ['Ein Paket deaktiviert.', '%d Pakete deaktiviert.']],
        ]);
    }

    /** @param array<string, mixed> $post */
    public function bulk(array $post): array
    {
        $plans = [];
        foreach ($this->canAccess() ? ($this->db->get_results("SELECT id, name, is_active FROM {$this->prefix}subscription_plans") ?: []) : [] as $row) {
            $plans[(string) $row->id] = $row;
        }

        return self::bulkAction()->handle($post, function (string $id, string $action) use ($plans): array {
            if (isset($plans[$id]) && ((int) $plans[$id]->is_active === 1) === ($action === 'activate')) {
                return ['success' => false, 'error' => $action === 'activate' ? 'Paket ist schon aktiv.' : 'Paket ist nicht aktiv.'];
            }

            return $this->toggleStatus((int) $id);
        }, ['name' => static fn (string $id): string => (string) ($plans[$id]->name ?? '')]);
    }

    private function canAccess(): bool
    {
        return class_exists(Auth::class)
            && Auth::instance()->isAdmin()
            && Auth::instance()->hasCapability(self::REQUIRED_CAPABILITY);
    }

    /**
     * @param list<array<string,mixed>> $packages
     * @return array{events:list<array<string,mixed>>,unavailable:bool}
     */
    private function buildPackageHistoryState(array $packages): array
    {
        $packageIds = [];
        $packageLabelsById = [];
        $packageLabelsBySlug = [];

        foreach ($packages as $package) {
            $id = (int) ($package['id'] ?? 0);
            $slug = trim((string) ($package['slug'] ?? ''));
            $name = trim((string) ($package['name'] ?? ''));
            $label = $name !== '' ? $name : ($slug !== '' ? $slug : ('Paket #' . $id));

            if ($id > 0) {
                $packageIds[$id] = $id;
                $packageLabelsById[$id] = $label;
            }

            if ($slug !== '') {
                $packageLabelsBySlug[$slug] = $label;
            }
        }

        $clauses = ["action IN ('subscriptions.packages.seed_defaults')"];
        $params = [];

        if ($packageIds !== []) {
            $clauses[] = "(entity_type = 'subscriptions' AND entity_id IN (" . implode(', ', array_fill(0, count($packageIds), '?')) . '))';
            array_push($params, ...array_values($packageIds));

            foreach ($packageIds as $id) {
                $clauses[] = "metadata LIKE ? ESCAPE '!'";
                $params[] = '%"id":' . $id . '%';
            }
        }

        foreach (array_keys($packageLabelsBySlug) as $slug) {
            $clauses[] = "metadata LIKE ? ESCAPE '!'";
            $params[] = '%"slug":"' . $this->escapeSqlLike($slug) . '"%';
        }

        try {
            $stmt = $this->db->prepare(
                "SELECT id, user_id, category, action, entity_type, entity_id, description, severity, metadata, created_at
                   FROM {$this->prefix}audit_log
                  WHERE (" . implode(' OR ', $clauses) . ")
                    AND action LIKE 'subscriptions.packages.%'
                  ORDER BY created_at DESC, id DESC
                  LIMIT " . self::MAX_HISTORY_EVENTS
            );
            $stmt->execute($params);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            return [
                'events' => array_map(
                    fn (array $row): array => $this->mapPackageHistoryEvent($row, $packageLabelsById, $packageLabelsBySlug),
                    $rows
                ),
                'unavailable' => false,
            ];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.packages')->warning('Pakethistorie konnte nicht geladen werden.', [
                'exception' => $e::class,
            ]);

            return ['events' => [], 'unavailable' => true];
        }
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,string> $packageLabelsById
     * @param array<string,string> $packageLabelsBySlug
     * @return array<string,mixed>
     */
    private function mapPackageHistoryEvent(array $row, array $packageLabelsById, array $packageLabelsBySlug): array
    {
        $metadata = $this->decodeHistoryMetadata((string) ($row['metadata'] ?? ''));
        $entityId = (int) ($row['entity_id'] ?? 0);
        $slug = trim((string) ($metadata['slug'] ?? ''));

        $subject = 'Pakete';
        if ($entityId > 0 && isset($packageLabelsById[$entityId])) {
            $subject = $packageLabelsById[$entityId];
        } elseif (isset($metadata['id']) && (int) $metadata['id'] > 0 && isset($packageLabelsById[(int) $metadata['id']])) {
            $subject = $packageLabelsById[(int) $metadata['id']];
        } elseif ($slug !== '' && isset($packageLabelsBySlug[$slug])) {
            $subject = $packageLabelsBySlug[$slug];
        } elseif ($slug !== '') {
            $subject = $slug;
        }

        return [
            'action' => $this->labelPackageHistoryAction((string) ($row['action'] ?? '')),
            'subject' => $subject,
            'description' => (string) ($row['description'] ?? ''),
            'severity' => $this->normalizeHistorySeverity((string) ($row['severity'] ?? 'info')),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    /** @return array<string,mixed> */
    private function decodeHistoryMetadata(string $metadata): array
    {
        if ($metadata === '') {
            return [];
        }

        $decoded = json_decode($metadata, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function labelPackageHistoryAction(string $action): string
    {
        return match ($action) {
            'subscriptions.packages.seed_defaults' => 'Standardpakete ergänzt',
            'subscriptions.packages.create' => 'Paket erstellt',
            'subscriptions.packages.update' => 'Paket aktualisiert',
            'subscriptions.packages.delete' => 'Paket gelöscht',
            'subscriptions.packages.toggle' => 'Status geändert',
            'subscriptions.packages.save_failed' => 'Speichern fehlgeschlagen',
            'subscriptions.packages.delete_failed' => 'Löschen fehlgeschlagen',
            'subscriptions.packages.toggle_failed' => 'Statuswechsel fehlgeschlagen',
            default => $action !== '' ? $action : 'Ereignis',
        };
    }

    private function normalizeHistorySeverity(string $severity): string
    {
        $severity = strtolower(trim($severity));

        return in_array($severity, ['info', 'warning', 'error', 'critical'], true) ? $severity : 'info';
    }

    private function escapeSqlLike(string $value): string
    {
        return strtr($value, [
            '!' => '!!',
            '%' => '!%',
            '_' => '!_',
        ]);
    }

    private function sanitizeText(string $value, int $maxLength): string
    {
        $value = trim(\CMS\PlainText::stripTags($value));
        if ($value === '') {
            return '';
        }

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
    }

    private function sanitizeSlug(string $value): string
    {
        $value = \CMS\Slug::fromText($value);

        if ($value === '') {
            return '';
        }

        return function_exists('mb_substr') ? mb_substr($value, 0, self::MAX_SLUG_LENGTH) : substr($value, 0, self::MAX_SLUG_LENGTH);
    }

    private function slugExists(string $slug, int $excludeId): bool
    {
        $query = "SELECT COUNT(*) FROM {$this->prefix}subscription_plans WHERE slug = ?";
        $params = [$slug];
        if ($excludeId > 0) {
            $query .= " AND id != ?";
            $params[] = $excludeId;
        }

        return (int)$this->db->get_var($query, $params) > 0;
    }

    private function failResult(string $action, string $message, \Throwable $e): array
    {
        Logger::instance()->withChannel('admin.packages')->error($message, [
            'module' => 'PackagesModule',
            'action' => $action,
            'exception' => $e::class,
        ]);

        AuditLogger::instance()->log(
            AuditLogger::CAT_SETTING,
            $action,
            $message,
            'subscriptions',
            null,
            ['exception' => $e::class],
            'error'
        );

        return ['success' => false, 'error' => $message . ' Bitte Logs prüfen.'];
    }
}
