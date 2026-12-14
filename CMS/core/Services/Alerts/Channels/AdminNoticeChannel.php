<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Channels;

use CMS\CacheManager;
use CMS\Database;
use CMS\Services\AdminNoticeService;
use CMS\Services\Alerts\AlertChannel;
use CMS\Services\Alerts\AlertDelivery;
use CMS\Services\Alerts\AlertSchema;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin-Hinweis für Alarme (4.3.0, W3.2). Der Hinweis selbst ist eine Prüfung im `AdminNoticeService` (`notice()`),
 * die `alert_state` liest; die Zustellung verwirft nur den Hinweis-Cache, damit der Alarm sofort erscheint.
 *
 * Angezeigt werden unbestätigte Alarme ab `warning`: `warning` bis zur Bestätigung oder Entwarnung (gelb),
 * `error`/`critical` bis zur Bestätigung, auch nach der Entwarnung (rot). Die Schwere steht als Text im Hinweis,
 * nicht nur als Farbe.
 */
final class AdminNoticeChannel implements AlertChannel
{
    public const NAME = 'admin_notice';
    public const NOTICE_ID = 'alerts';
    public const CHECK_NAME = 'Alarme';

    /** @param \Closure(): void $clearCache */
    public function __construct(private readonly \Closure $clearCache)
    {
    }

    public static function create(): self
    {
        return new self(static function (): void {
            CacheManager::instance()->delete(AdminNoticeService::CACHE_KEY);
        });
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function wants(AlertDelivery $delivery, AlertSettings $settings): bool
    {
        return !$delivery->isResolved() && AlertService::severityRank($delivery->alert->severity) >= 1;
    }

    public function deliver(AlertDelivery $delivery, AlertSettings $settings): bool
    {
        ($this->clearCache)();

        return true;
    }

    /**
     * Hinweis für die Seitenleiste oder null, wenn kein Alarm aussteht.
     *
     * @return array{id:string,severity:string,title:string,text:string,url:string,link_label:string}|null
     */
    public static function notice(Database $db): ?array
    {
        $rows = $db->get_results(
            "SELECT alert_key, severity, title, resolved_at FROM {$db->getPrefix()}" . AlertSchema::TABLE . "
             WHERE acknowledged_at IS NULL
               AND (severity IN ('error', 'critical') OR (severity = 'warning' AND resolved_at IS NULL))
             ORDER BY FIELD(severity, 'warning', 'error', 'critical') DESC, last_raised_at DESC, alert_key ASC
             LIMIT 100"
        );
        if ($rows === []) {
            return null;
        }

        $counts = ['critical' => 0, 'error' => 0, 'warning' => 0];
        foreach ($rows as $row) {
            $counts[(string) $row->severity]++;
        }
        $top = $rows[0];
        $label = MailChannel::SEVERITY_LABELS[(string) $top->severity] ?? (string) $top->severity;
        $title = count($rows) === 1
            ? $label . ': ' . (string) $top->title . ($top->resolved_at !== null ? ' (entwarnt)' : '')
            : (count($rows) >= 100 ? 'Mindestens 100' : (string) count($rows)) . ' unbestätigte Alarme';
        $parts = [];
        foreach ($counts as $severity => $count) {
            if ($count > 0) {
                $parts[] = MailChannel::SEVERITY_LABELS[$severity] . ': ' . $count;
            }
        }
        $text = implode(' · ', $parts) . '.';
        if (count($rows) > 1) {
            $text .= ' Zuerst: ' . (string) $top->title . ($top->resolved_at !== null ? ' (entwarnt)' : '') . '.';
        }

        return AdminNoticeService::makeNotice(
            self::NOTICE_ID,
            $counts['critical'] + $counts['error'] > 0 ? 'danger' : 'warning',
            $title,
            $text,
            MailChannel::OVERVIEW_PATH,
            'Alarme ansehen'
        );
    }
}
