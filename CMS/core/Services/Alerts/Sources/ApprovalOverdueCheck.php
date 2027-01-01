<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Database;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalSettings;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ContentWorkflow;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `content.approval_overdue` (warning, 4.5.1): Eine Freigabestufe wartet länger als eingestellt (`setting_content_approval_overdue_days`,
 * 0 schaltet ab). Ein Alarm für alle Inhalte, damit nach dem Einschalten mit vielen eingereichten Inhalten nicht jeder einzeln meldet. Er
 * nennt nur Titel, Nummer und Link der ältesten. Entwarnung, sobald keine Stufe mehr überfällig ist oder kein Typ mehr Stufen hat.
 */
final class ApprovalOverdueCheck implements AlertCheck
{
    public const KEY = 'content.approval_overdue';
    /** So viele Inhalte nennt der Alarm höchstens. */
    public const LISTED = 5;
    /** So viele Durchläufe liest eine Prüfung höchstens. */
    private const SCANNED = 100;

    public function __construct(private readonly Database $db)
    {
    }

    public static function create(Database $db): self
    {
        return new self($db);
    }

    public function name(): string
    {
        return 'content_approvals';
    }

    public function run(AlertService $alerts): array
    {
        $types = ApprovalStages::types();
        $days = ApprovalSettings::overdueDays();
        if ($types === [] || $days === 0 || !ApprovalRunService::available()) {
            $alerts->resolve(self::KEY, 'Freigabestufen werden nicht überwacht.');

            return [self::KEY => self::SKIPPED];
        }

        $rows = $this->db->get_results(
            "SELECT content_type, content_id, locale FROM {$this->db->getPrefix()}content_approval_runs
             WHERE status = ? AND open_key IS NOT NULL AND stage_since < ? AND content_type IN (" . implode(',', array_fill(0, count($types), '?')) . ')
             ORDER BY stage_since, id LIMIT ' . self::SCANNED,
            [ApprovalRunService::PENDING, date('Y-m-d H:i:s', time() - $days * 86400), ...$types]
        ) ?: [];
        $count = 0;
        $listed = [];
        foreach ($rows as $row) {
            // Im Papierkorb oder zurückgezogen wartet der Inhalt auf niemanden.
            $subject = ApprovalRunService::getInstance()->subject((string) $row->content_type, (int) $row->content_id, (string) $row->locale);
            if ($subject === null || !$subject->waiting) {
                continue;
            }
            $count++;
            if (count($listed) < self::LISTED) {
                $listed[] = sprintf('%s „%s“ (Nr. %d): %s', ContentWorkflow::typeLabel($subject->type), mb_substr($subject->title, 0, 80), $subject->key->id, self::link($subject->editUrl));
            }
        }
        if ($count === 0) {
            $alerts->resolve(self::KEY, 'Keine Freigabestufe ist mehr überfällig.');

            return [self::KEY => self::RESOLVED];
        }
        $more = $count - count($listed);
        $alerts->raise(new Alert(
            self::KEY,
            'system',
            'warning',
            $count === 1 ? 'Eine Freigabe ist überfällig' : 'Freigaben sind überfällig',
            sprintf($days === 1 ? 'Länger als einen Tag wartet: %2$s' : 'Länger als %1$d Tage warten: %2$s', $days, implode('; ', $listed))
                . ($more > 0 ? sprintf(' Dazu %d weitere%s.', $more, count($rows) === self::SCANNED ? ' oder mehr' : '') : ''),
            ['count' => $count, 'threshold_days' => $days]
        ));

        return [self::KEY => self::RAISED];
    }

    private static function link(string $path): string
    {
        return str_starts_with($path, '/') && defined('SITE_URL') ? rtrim((string) SITE_URL, '/') . $path : $path;
    }
}
