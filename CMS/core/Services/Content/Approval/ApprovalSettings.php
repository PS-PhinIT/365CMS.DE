<?php
/**
 * Einstellungen der mehrstufigen Freigabe (4.5.1). Die Stufen selbst stehen in `content_approval_stages`.
 *
 * @package CMSv2\Core\Services\Content\Approval
 */

declare(strict_types=1);

namespace CMS\Services\Content\Approval;

if (!defined('ABSPATH')) {
    exit;
}

final class ApprovalSettings
{
    /** So viele Tage darf eine Stufe warten, bevor ein Alarm entsteht; 0 schaltet ihn ab. */
    public const SETTING_OVERDUE_DAYS = 'setting_content_approval_overdue_days';
    public const DEFAULT_OVERDUE_DAYS = 3;
    public const MAX_OVERDUE_DAYS = 365;

    private function __construct()
    {
    }

    /** Ein fehlender oder unlesbarer Wert gilt als Vorgabe. */
    public static function overdueDays(): int
    {
        $value = function_exists('get_option') ? get_option(self::SETTING_OVERDUE_DAYS, self::DEFAULT_OVERDUE_DAYS) : self::DEFAULT_OVERDUE_DAYS;
        $days = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $days === false ? self::DEFAULT_OVERDUE_DAYS : min($days, self::MAX_OVERDUE_DAYS);
    }
}
