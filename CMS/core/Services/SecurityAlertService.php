<?php
declare(strict_types=1);

namespace CMS\Services;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Logger;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertOutcome;
use CMS\Services\Alerts\AlertSchema;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;
use CMS\Services\Alerts\Channels\MailChannel;

if (!defined('ABSPATH')) {
    exit;
}

final class SecurityAlertService
{
    private const CONFIG_KEYS = [
        'monitor_email_notifications_enabled',
        'monitor_alert_email',
        'security_email_notifications_enabled',
        'security_alert_bruteforce_threshold',
        'security_alert_antispam_threshold',
        'security_alert_firewall_threshold',
        'security_alert_window_minutes',
        'security_alert_cooldown_minutes',
    ];

    private const SETTINGS_GROUP = 'security_alerts';
    private const META_LAST_RUN = 'last_run';
    private const META_LAST_SENT = 'last_sent';

    private const DEFAULTS = [
        'monitor_email_notifications_enabled' => '0',
        'monitor_alert_email' => '',
        'security_email_notifications_enabled' => '0',
        'security_alert_bruteforce_threshold' => '15',
        'security_alert_antispam_threshold' => '10',
        'security_alert_firewall_threshold' => '10',
        'security_alert_window_minutes' => '60',
        'security_alert_cooldown_minutes' => '180',
    ];

    private static ?self $instance = null;

    private Database $db;
    private SettingsService $settings;
    private Logger $logger;
    private string $prefix;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->settings = SettingsService::getInstance();
        $this->logger = Logger::instance()->withChannel('security.alerts');
        $this->prefix = $this->db->getPrefix();
    }

    /**
     * @return array<string, mixed>
     */
    public function getAdminSummary(): array
    {
        $config = $this->getConfiguration();
        $snapshot = $this->collectSnapshot((int) ($config['window_minutes'] ?? 60));

        return [
            'enabled' => !empty($config['enabled']),
            'pipeline_enabled' => !empty($config['pipeline_enabled']),
            'recipient_configured' => !empty($config['recipient']),
            'window_minutes' => (int) ($config['window_minutes'] ?? 60),
            'cooldown_minutes' => (int) ($config['cooldown_minutes'] ?? 180),
            'last_run' => $this->getLastRunMeta(),
            'last_sent' => $this->getLastSentMeta(),
            'snapshot' => $snapshot,
        ];
    }

    /**
     * Stündlicher Scan (`cms_cron_hourly`). Seit 4.3.0 (W3.3) meldet er jede überschrittene Schwelle als Alarm
     * `security.<art>` (warning, Quelle `security`) an den `AlertService` und entwarnt Arten unter ihrer Schwelle.
     * Zustellung und Cooldown (`security_alert_cooldown_minutes`) liegen dort; der Mail-Kanal sendet nur mit
     * `monitor_email_notifications_enabled` und `security_email_notifications_enabled`, Admin-Hinweis und Webhook
     * melden auch ohne Mail.
     *
     * @return array<string, mixed>
     */
    public function runScheduledScan(): array
    {
        try {
            $config = $this->getConfiguration();
            $snapshot = $this->collectSnapshot((int) $config['window_minutes']);
            $summary = $this->reportSnapshot($snapshot, $config, AlertService::instance());

            $this->persistLastRunMeta([
                'executed_at' => date('Y-m-d H:i:s'),
                'enabled' => !empty($config['enabled']),
                'triggered' => $summary['alerts_triggered'],
                'sent' => $summary['alerts_sent'],
                'suppressed' => $summary['alerts_suppressed'],
                'counts' => $this->extractCounts($snapshot),
            ]);

            return $summary;
        } catch (\Throwable $e) {
            $this->logger->error('Security-Alert-Scan ist fail-soft abgefangen worden.', [
                'exception' => $e::class,
            ]);

            $this->persistLastRunMeta([
                'executed_at' => date('Y-m-d H:i:s'),
                'enabled' => false,
                'reason' => 'exception',
            ]);

            return [
                'success' => false,
                'enabled' => false,
                'pipeline_enabled' => false,
                'recipient_configured' => false,
                'alerts_triggered' => [],
                'alerts_sent' => [],
                'alerts_suppressed' => [],
                'alerts_rejected' => [],
                'snapshot' => [],
                'message' => 'Security-Alert-Scan wurde fail-soft abgefangen.',
            ];
        }
    }

    /**
     * Meldet einen Scan an den `AlertService` (4.3.0, W3.3): über der Schwelle `raise()`, darunter `resolve()`.
     * Die Audit-Aktionen `security.alerts.sent` und `security.alerts.send_failed` bleiben als Alias bis 4.4.
     *
     * @internal öffentlich für die Tests (`TESTS/alerting`)
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $config
     * @param (\Closure(string, string, array<string, mixed>, string): void)|null $audit Aktion, Text, Metadaten, Schwere
     * @return array<string, mixed>
     */
    public function reportSnapshot(array $snapshot, array $config, AlertService $alerts, ?\Closure $audit = null): array
    {
        $audit ??= static function (string $action, string $description, array $metadata, string $severity): void {
            AuditLogger::instance()->log(AuditLogger::CAT_SECURITY, $action, $description, 'security', null, $metadata, $severity);
        };
        $window = (int) ($config['window_minutes'] ?? 60);
        $summary = [
            'success' => true,
            'enabled' => !empty($config['enabled']),
            'pipeline_enabled' => !empty($config['pipeline_enabled']),
            'recipient_configured' => !empty($config['recipient']),
            'alerts_triggered' => [],
            'alerts_sent' => [],
            'alerts_suppressed' => [],
            'alerts_rejected' => [],
            'snapshot' => $snapshot,
            'message' => 'Keine Security-Schwellenwerte überschritten.',
        ];

        if (!$alerts->available()) {
            $summary['success'] = false;
            $summary['message'] = 'Alarme sind erst nach dem Datenbank-Update verfügbar.';

            return $summary;
        }

        foreach ($this->alertDefinitions($snapshot, $config) as $type => $definition) {
            $key = 'security.' . $type;
            if ($definition['count'] < $definition['threshold']) {
                $alerts->resolve($key, $definition['label'] . ': im Fenster von ' . $window . ' Minuten wieder unter der Schwelle.');
                continue;
            }

            $summary['alerts_triggered'][] = $type;
            $outcome = $alerts->raise(new Alert(
                $key,
                'security',
                'warning',
                $definition['label'],
                $this->buildAlertMessage($type, $definition, $snapshot, $window),
                ['count' => $definition['count'], 'threshold' => $definition['threshold'], 'window_minutes' => $window]
            ));
            $bucket = match ($outcome) {
                AlertOutcome::Delivered => 'alerts_sent',
                AlertOutcome::Suppressed => 'alerts_suppressed',
                AlertOutcome::Rejected => 'alerts_rejected',
            };
            $summary[$bucket][] = $type;
        }

        if ($summary['alerts_sent'] !== []) {
            $audit('security.alerts.sent', 'Security-Alarm ausgelöst', ['types' => $summary['alerts_sent'], 'window_minutes' => $window], 'warning');
        }
        if ($summary['alerts_rejected'] !== []) {
            $audit('security.alerts.send_failed', 'Security-Alarm konnte nicht gemeldet werden', ['types' => $summary['alerts_rejected'], 'window_minutes' => $window], 'error');
            $summary['success'] = false;
        }

        $summary['message'] = match (true) {
            $summary['alerts_rejected'] !== [] => 'Security-Alarm konnte nicht gemeldet werden.',
            $summary['alerts_sent'] !== [] => 'Security-Alarm ausgelöst.',
            $summary['alerts_suppressed'] !== [] => 'Schwellenwert überschritten; Meldung im Cooldown nur gezählt.',
            default => $summary['message'],
        };

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    private function getConfiguration(): array
    {
        $settings = $this->loadRawSettings();
        $pipelineEnabled = ($settings['monitor_email_notifications_enabled'] ?? '0') === '1';
        $securityEnabled = ($settings['security_email_notifications_enabled'] ?? '0') === '1';
        $recipient = trim((string) ($settings['monitor_alert_email'] ?? ''));
        // Audit 4.3 ALERT-04: dieselbe Empfängerliste wie der Mail-Kanal (bis zu fünf Adressen, Komma, Semikolon oder
        // Leerzeichen), nicht den ganzen Text als eine Adresse prüfen.
        $recipients = MailChannel::recipients(new AlertSettings(null, ['monitor_alert_email' => $recipient]));

        return [
            'pipeline_enabled' => $pipelineEnabled,
            'enabled' => $pipelineEnabled && $securityEnabled && $recipients !== [],
            'recipient' => $recipient,
            'bruteforce_threshold' => max(1, min(10000, (int) ($settings['security_alert_bruteforce_threshold'] ?? 15))),
            'antispam_threshold' => max(1, min(10000, (int) ($settings['security_alert_antispam_threshold'] ?? 10))),
            'firewall_threshold' => max(1, min(10000, (int) ($settings['security_alert_firewall_threshold'] ?? 10))),
            'window_minutes' => max(5, min(1440, (int) ($settings['security_alert_window_minutes'] ?? 60))),
            'cooldown_minutes' => max(15, min(10080, (int) ($settings['security_alert_cooldown_minutes'] ?? 180))),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function loadRawSettings(): array
    {
        $settings = self::DEFAULTS;
        $placeholders = implode(',', array_fill(0, count(self::CONFIG_KEYS), '?'));

        try {
            $rows = $this->db->get_results(
                "SELECT option_name, option_value FROM {$this->prefix}settings WHERE option_name IN ({$placeholders})",
                self::CONFIG_KEYS
            ) ?: [];

            foreach ($rows as $row) {
                $optionName = (string) ($row->option_name ?? '');
                if ($optionName !== '' && array_key_exists($optionName, $settings)) {
                    $settings[$optionName] = (string) ($row->option_value ?? '');
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Security-Alert-Konfiguration konnte nicht geladen werden.', [
                'exception' => $e::class,
            ]);
        }

        return $settings;
    }

    /**
     * @return array<string, mixed>
     */
    private function collectSnapshot(int $windowMinutes): array
    {
        return [
            'window_minutes' => $windowMinutes,
            'bruteforce' => $this->collectBruteforceSnapshot($windowMinutes),
            'antispam' => $this->collectAntispamSnapshot($windowMinutes),
            'firewall' => $this->collectFirewallSnapshot($windowMinutes),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function collectBruteforceSnapshot(int $windowMinutes): array
    {
        $since = date('Y-m-d H:i:s', time() - ($windowMinutes * 60));
        $count = 0;
        $samples = [];

        try {
            $count = (int) ($this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}login_attempts WHERE action = ? AND attempted_at >= ?",
                ['login', $since]
            ) ?? 0);

            $rows = $this->db->get_results(
                "SELECT ip_address, COUNT(*) AS hits, MAX(attempted_at) AS last_attempt
                 FROM {$this->prefix}login_attempts
                 WHERE action = ? AND attempted_at >= ?
                 GROUP BY ip_address
                 ORDER BY hits DESC, last_attempt DESC
                 LIMIT 5",
                ['login', $since]
            ) ?: [];

            foreach ($rows as $row) {
                $samples[] = [
                    'ip' => $this->maskIpAddress((string) ($row->ip_address ?? '')),
                    'hits' => (int) ($row->hits ?? 0),
                    'last_event' => (string) ($row->last_attempt ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Brute-Force-Snapshot konnte nicht geladen werden.', [
                'exception' => $e::class,
            ]);
        }

        return [
            'count' => $count,
            'samples' => $samples,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function collectAntispamSnapshot(int $windowMinutes): array
    {
        $since = date('Y-m-d H:i:s', time() - ($windowMinutes * 60));
        $count = 0;
        $samples = [];
        $reasons = [];

        try {
            $count = (int) ($this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}security_log WHERE action = ? AND created_at >= ?",
                ['antispam_rejected', $since]
            ) ?? 0);

            $rows = $this->db->get_results(
                "SELECT ip_address, request_uri, extra, created_at
                 FROM {$this->prefix}security_log
                 WHERE action = ? AND created_at >= ?
                 ORDER BY created_at DESC
                 LIMIT 10",
                ['antispam_rejected', $since]
            ) ?: [];

            foreach ($rows as $row) {
                $extra = $this->decodeJsonObject((string) ($row->extra ?? ''));
                $reason = $this->sanitizeReason((string) ($extra['reason'] ?? 'rejected'));
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;

                if (count($samples) >= 5) {
                    continue;
                }

                $samples[] = [
                    'ip' => $this->maskIpAddress((string) ($row->ip_address ?? '')),
                    'reason' => $reason,
                    'source' => $this->sanitizeReason((string) ($extra['source'] ?? 'runtime')),
                    'path' => $this->sanitizePath((string) ($row->request_uri ?? '')),
                    'last_event' => (string) ($row->created_at ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('AntiSpam-Snapshot konnte nicht geladen werden.', [
                'exception' => $e::class,
            ]);
        }

        arsort($reasons);

        return [
            'count' => $count,
            'reason_counts' => $reasons,
            'samples' => $samples,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function collectFirewallSnapshot(int $windowMinutes): array
    {
        $since = date('Y-m-d H:i:s', time() - ($windowMinutes * 60));
        $count = 0;
        $samples = [];

        try {
            $count = (int) ($this->db->get_var(
                "SELECT COUNT(*)
                 FROM {$this->prefix}security_log
                 WHERE action IN ('blocked', 'rate_limited')
                   AND created_at >= ?",
                [$since]
            ) ?? 0);

            $rows = $this->db->get_results(
                "SELECT ip_address, action, rule_matched, request_uri, created_at
                 FROM {$this->prefix}security_log
                 WHERE action IN ('blocked', 'rate_limited')
                   AND created_at >= ?
                 ORDER BY created_at DESC
                 LIMIT 5",
                [$since]
            ) ?: [];

            foreach ($rows as $row) {
                $samples[] = [
                    'ip' => $this->maskIpAddress((string) ($row->ip_address ?? '')),
                    'action' => (string) ($row->action ?? ''),
                    'rule' => $this->sanitizeRule((string) ($row->rule_matched ?? '')),
                    'path' => $this->sanitizePath((string) ($row->request_uri ?? '')),
                    'last_event' => (string) ($row->created_at ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Firewall-Snapshot konnte nicht geladen werden.', [
                'exception' => $e::class,
            ]);
        }

        return [
            'count' => $count,
            'samples' => $samples,
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $config
     * @return array<string, array{label: string, count: int, threshold: int}>
     */
    private function alertDefinitions(array $snapshot, array $config): array
    {
        $definitions = [];
        foreach (AlertSchema::SECURITY_TYPES as $type => $label) {
            $definitions[$type] = [
                'label' => $label,
                'count' => (int) ($snapshot[$type]['count'] ?? 0),
                'threshold' => (int) ($config[$type . '_threshold'] ?? self::DEFAULTS['security_alert_' . $type . '_threshold']),
            ];
        }

        return $definitions;
    }

    /**
     * Klartext des Alarms: Treffer, Schwelle, Fenster und bis zu fünf Beispiele ohne IP-Adressen.
     *
     * @param array{label: string, count: int, threshold: int} $definition
     * @param array<string, mixed> $snapshot
     */
    private function buildAlertMessage(string $type, array $definition, array $snapshot, int $window): string
    {
        $lines = [sprintf('%s: %d Treffer in %d Minuten (Schwelle %d).', $definition['label'], $definition['count'], $window, $definition['threshold'])];
        foreach ($this->buildDetailLines($type, $snapshot) as $detailLine) {
            $lines[] = '- ' . $detailLine;
        }
        $lines[] = 'Prüfen: /admin/security-audit, /admin/firewall, /admin/antispam';

        return mb_substr(implode("\n", $lines), 0, AlertService::MAX_MESSAGE_LENGTH);
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return list<string>
     */
    private function buildDetailLines(string $type, array $snapshot): array
    {
        return match ($type) {
            'bruteforce' => $this->buildBruteforceDetailLines($snapshot['bruteforce'] ?? []),
            'antispam' => $this->buildAntispamDetailLines($snapshot['antispam'] ?? []),
            'firewall' => $this->buildFirewallDetailLines($snapshot['firewall'] ?? []),
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return list<string>
     */
    private function buildBruteforceDetailLines(array $snapshot): array
    {
        $lines = [];
        foreach ((array) ($snapshot['samples'] ?? []) as $sample) {
            if (!is_array($sample)) {
                continue;
            }

            $lines[] = sprintf(
                'eine Adresse · %d Versuche · zuletzt %s',
                (int) ($sample['hits'] ?? 0),
                (string) ($sample['last_event'] ?? 'unbekannt')
            );
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return list<string>
     */
    private function buildAntispamDetailLines(array $snapshot): array
    {
        $lines = [];
        $reasonCounts = (array) ($snapshot['reason_counts'] ?? []);
        if ($reasonCounts !== []) {
            $reasonPreview = [];
            foreach ($reasonCounts as $reason => $count) {
                $reasonPreview[] = $reason . ': ' . (int) $count;
                if (count($reasonPreview) >= 3) {
                    break;
                }
            }
            $lines[] = 'Gründe · ' . implode(' · ', $reasonPreview);
        }

        foreach ((array) ($snapshot['samples'] ?? []) as $sample) {
            if (!is_array($sample)) {
                continue;
            }

            $lines[] = sprintf(
                'Beispiel · %s · %s · %s',
                (string) ($sample['reason'] ?? 'rejected'),
                (string) ($sample['source'] ?? 'runtime'),
                (string) ($sample['path'] ?? '/')
            );
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return list<string>
     */
    private function buildFirewallDetailLines(array $snapshot): array
    {
        $lines = [];
        foreach ((array) ($snapshot['samples'] ?? []) as $sample) {
            if (!is_array($sample)) {
                continue;
            }

            $lines[] = sprintf(
                'Beispiel · %s · %s · %s',
                (string) ($sample['action'] ?? 'blocked'),
                (string) ($sample['rule'] ?? 'regel'),
                (string) ($sample['path'] ?? '/')
            );
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function persistLastRunMeta(array $payload): void
    {
        $this->settings->set(self::SETTINGS_GROUP, self::META_LAST_RUN, $payload, false, 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function getLastRunMeta(): array
    {
        $value = $this->settings->get(self::SETTINGS_GROUP, self::META_LAST_RUN, []);

        return is_array($value) ? $value : [];
    }

    /**
     * Letzte Zustellung je Art: seit 4.3.0 aus `alert_state` (`security.<art>`, UTC); vor dem Datenbank-Update auf v28
     * der Stand aus 4.2 (`security_alerts.last_sent`).
     *
     * @return array<string, array<string, mixed>>
     */
    private function getLastSentMeta(): array
    {
        try {
            $table = $this->prefix . AlertSchema::TABLE;
            if ($this->db->tableExists($table)) {
                $rows = $this->db->get_results(
                    "SELECT alert_key, last_sent_at, occurrences FROM {$table} WHERE alert_key IN ('security.bruteforce', 'security.antispam', 'security.firewall') AND last_sent_at IS NOT NULL"
                ) ?: [];
                $lastSent = [];
                foreach ($rows as $row) {
                    $lastSent[substr((string) $row->alert_key, 9)] = ['sent_at' => (string) $row->last_sent_at . ' UTC', 'count' => (int) $row->occurrences];
                }

                return $lastSent;
            }
        } catch (\Throwable) {
        }
        $value = $this->settings->get(self::SETTINGS_GROUP, self::META_LAST_SENT, []);

        return is_array($value) ? $value : [];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, int>
     */
    private function extractCounts(array $snapshot): array
    {
        return [
            'bruteforce' => (int) ($snapshot['bruteforce']['count'] ?? 0),
            'antispam' => (int) ($snapshot['antispam']['count'] ?? 0),
            'firewall' => (int) ($snapshot['firewall']['count'] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $value): array
    {
        if (trim($value) === '') {
            return [];
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function sanitizeReason(string $value): string
    {
        $value = preg_replace('/[^a-z0-9_.:-]/i', '_', strtolower(trim($value))) ?? '';

        return $value !== '' ? substr($value, 0, 40) : 'unknown';
    }

    private function sanitizeRule(string $value): string
    {
        $value = preg_replace('/[^a-z0-9#_.:-]/i', '_', trim($value)) ?? '';

        return $value !== '' ? substr($value, 0, 80) : 'regel';
    }

    private function sanitizePath(string $value): string
    {
        $path = (string) parse_url($value, PHP_URL_PATH);
        if ($path === '') {
            $path = '/';
        }

        $path = preg_replace('/[\x00-\x1F\x7F]+/u', '', $path) ?? '/';

        return function_exists('mb_substr') ? mb_substr($path, 0, 120) : substr($path, 0, 120);
    }

    /**
     * Audit 4.2.0 (AP-15, 15.4): zentrale Kürzung statt eigener Kopie. Die Kopie zerlegte IPv6 an `:` und nahm die
     * ersten vier Teile; bei verkürzter Schreibweise (`2001:db8::1`) stand so die volle Adresse in der Warnmail.
     */
    private function maskIpAddress(string $ip): string
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return 'unbekannt';
        }

        $masked = TrackingService::anonymizeIp($ip);

        return $masked !== '' ? $masked : 'unbekannt';
    }
}
