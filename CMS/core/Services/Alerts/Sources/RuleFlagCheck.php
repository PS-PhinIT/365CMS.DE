<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Database;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Content\Access\RightsText;
use CMS\Services\Content\Access\RuleFlags;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `content.rule_flags` (critical, 4.6.1): Ein Merker „es gibt Regeln“ passt nicht zu den Tabellen, etwa nach einem Eingriff in die
 * Datenbank. Steht er fälschlich auf aus, wirken Bereichsregeln oder Zugriffsregeln nicht. Das Datenbank-Update setzt beide neu.
 */
final class RuleFlagCheck implements AlertCheck
{
    public const KEY = 'content.rule_flags';

    public function __construct(private readonly Database $db)
    {
    }

    public static function create(Database $db): self
    {
        return new self($db);
    }

    public function name(): string
    {
        return 'content_rules';
    }

    public function run(AlertService $alerts): array
    {
        $wrong = RuleFlags::mismatches($this->db);
        if ($wrong === []) {
            $alerts->resolve(self::KEY, 'Bereichsregeln und Zugriffsregeln wirken wieder.');

            return [self::KEY => self::RESOLVED];
        }
        $alerts->raise(new Alert(self::KEY, 'system', 'critical', RightsText::get('flags_alert_title'), RightsText::get('flags_alert_message'), ['options' => implode(', ', $wrong)]));

        return [self::KEY => self::RAISED];
    }
}
