<?php
/**
 * Zugriffsregeln in Worten und als Auswahl (4.6.1): Wirkung in einem Satz, Auswahllisten, Angabe im Statusfeld und Filter der Listen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\UserService;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessSummary
{
    /** Filterwerte neben der Nummer einer Regel */
    public const FILTER_PUBLIC = 'public';
    public const FILTER_RULED = 'rules';
    public const FILTER_PATTERN = '/^(public|rules|[1-9][0-9]{0,9})$/D';

    private function __construct()
    {
    }

    /**
     * „Lesen dürfen: Rolle Redaktion oder Paket Premium.“
     *
     * @param list<array{kind: string, value: string}> $conditions
     */
    public static function sentence(array $conditions, bool $valid = true): string
    {
        if (!$valid || $conditions === []) {
            return AccessText::get('summary.nobody');
        }

        return AccessText::get('summary.sentence', ['who' => implode(' ' . AccessText::get('summary.or') . ' ', array_map(self::condition(...), $conditions))]);
    }

    /** @param array{kind: string, value: string} $condition */
    public static function condition(array $condition): string
    {
        $value = $condition['value'];

        return match ($condition['kind']) {
            AccessRule::LOGGED_IN => AccessText::get('summary.logged_in'),
            AccessRule::ROLE => AccessText::get('summary.role', ['name' => self::roles()[$value] ?? $value]),
            AccessRule::GROUP => isset(self::groups()[$value]) ? AccessText::get('summary.group', ['name' => self::groups()[$value]]) : AccessText::get('summary.group_gone', ['id' => $value]),
            AccessRule::PLAN => $value === AccessRule::ANY_PLAN
                ? AccessText::get('summary.any_plan')
                : (isset(self::plans()[$value]) ? AccessText::get('summary.plan', ['name' => self::plans()[$value]]) : AccessText::get('summary.plan_gone', ['id' => $value])),
            default => AccessText::get('summary.unknown'),
        };
    }

    /** @return array<array-key, string> Rollen ohne Administratoren; die lesen immer alles */
    public static function roles(): array
    {
        return array_diff_key(UserService::getInstance()->getAvailableRoles(), ['admin' => 1]);
    }

    /** @return array<array-key, string> Nummer => Name */
    public static function groups(): array
    {
        return self::names('user_groups');
    }

    /** @return array<array-key, string> Nummer => Name */
    public static function plans(): array
    {
        return self::names('subscription_plans');
    }

    /**
     * Auswahl für Inhalte, Kategorien und Vorgaben.
     *
     * @return array<array-key, string> Formularwert => Text; '' = erbt, '0' = öffentlich
     */
    public static function options(string $inherit): array
    {
        $options = ['' => $inherit, '0' => AccessText::get('option.public')];
        foreach (AccessRuleRepository::getInstance()->all() as $id => $rule) {
            $options[(string) $id] = $rule->name . ($rule->valid ? '' : ' ' . AccessText::get('option.invalid'));
        }

        return $options;
    }

    /** Name einer Angabe in Meldungen. */
    public static function optionLabel(?int $ruleId): string
    {
        return match (true) {
            $ruleId === null => AccessText::get('option.inherit'),
            $ruleId === 0 => AccessText::get('option.public'),
            default => AccessRuleRepository::getInstance()->find($ruleId)->name ?? AccessText::get('option.gone'),
        };
    }

    /** Name einer Angabe samt Zeitangabe: „Nur Premium, ab Tag 7, für 30 Tage“ (4.6.2). `false` = Regel bleibt, null = Zeitangabe bleibt. */
    public static function changeLabel(int|null|false $ruleId, ?AccessSchedule $schedule): string
    {
        $time = $schedule === null ? '' : $schedule->label();

        return $ruleId === false
            ? ($time !== '' ? $time : AccessText::get('schedule.none'))
            : self::optionLabel($ruleId) . ($time !== '' ? ', ' . $time : '');
    }

    /**
     * Formularwert lesen: '' = erbt (null), '0' = öffentlich, sonst die Nummer.
     *
     * @return int|null|false false: kein gültiger Wert
     */
    public static function parse(mixed $value): int|null|false
    {
        $value = is_scalar($value) ? trim((string) $value) : null;

        return match (true) {
            $value === '' => null,
            $value !== null && preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value) === 1 => (int) $value,
            default => false,
        };
    }

    // ── Listen ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Wirksame Regel je Zeile für das Statusfeld; Öffentliches fehlt. Ohne Regeln keine Abfrage.
     *
     * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
     * @param iterable<array<string, mixed>|object> $rows mit `id`, `category_id`, `slug` und den Spalten aus listColumn()
     * @return array<int, string> Nummer => „Zugriff: Nur Premium, ab Tag 7“
     */
    public static function listLabels(string $type, iterable $rows): array
    {
        if (!RuleFlags::hasAccessRules()) {
            return [];
        }
        $labels = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $origin = AccessChange::origin($type, $row);
            if ((int) $origin['rule'] > 0 || $origin['source'] === 'unavailable') {
                $labels[(int) $row['id']] = AccessText::get('list.status', ['rule' => (int) $origin['rule'] > 0 ? self::changeLabel((int) $origin['rule'], AccessSchedule::ofRow($row)) : AccessText::get('option.gone')]);
            }
        }

        return $labels;
    }

    /** Spalten für listLabels(), leer ohne Regeln oder ohne die Spalte. @param string $alias Alias der Tabelle */
    public static function listColumn(string $alias, string $type): string
    {
        $repository = AccessRuleRepository::getInstance();
        if (!RuleFlags::hasAccessRules() || !$repository->hasColumn($type)) {
            return '';
        }

        return ", {$alias}.access_rule_id" . ($repository->hasSchedule($type) ? ", {$alias}." . AccessSchedule::AFTER . ", {$alias}." . AccessSchedule::FOR : '');
    }

    /** @return array<array-key, string> Auswahl des Filters; leer ohne Regeln, dann gibt es ihn nicht */
    public static function filterOptions(): array
    {
        if (!RuleFlags::hasAccessRules()) {
            return [];
        }
        $options = ['' => AccessText::get('list.filter_all'), self::FILTER_PUBLIC => AccessText::get('option.public'), self::FILTER_RULED => AccessText::get('list.filter_ruled')];
        foreach (AccessRuleRepository::getInstance()->all() as $id => $rule) {
            $options[(string) $id] = $rule->name;
        }

        return $options;
    }

    /** Bedingung zum Filterwert; null ohne Filter oder ohne Regeln. */
    public static function filterSql(string $alias, string $type, string $value): ?string
    {
        if ($value === '' || !RuleFlags::hasAccessRules() || preg_match(self::FILTER_PATTERN, $value) !== 1) {
            return null;
        }
        $repository = AccessRuleRepository::getInstance();
        if ($value !== self::FILTER_PUBLIC && $value !== self::FILTER_RULED) {
            return $repository->effectiveSql($alias, $type, [(int) $value], false);
        }
        $public = $repository->effectiveSql($alias, $type, [], true);

        // „Mit Regel“ umfasst auch Verweise auf eine fehlende Regel: Sie sperren.
        return $value === self::FILTER_PUBLIC ? $public : "COALESCE(({$public}), 0) = 0";
    }

    /** @return array<array-key, string> */
    private static function names(string $table): array
    {
        static $names = [];
        if (!isset($names[$table])) {
            $db = Database::instance();
            $names[$table] = [];
            try {
                foreach ($db->get_results("SELECT id, name FROM {$db->getPrefix()}{$table} ORDER BY name, id") ?: [] as $row) {
                    $names[$table][(string) $row->id] = (string) $row->name;
                }
            } catch (\Throwable) {
                // Ohne die Tabelle gibt es nichts zu wählen.
            }
        }

        return $names[$table];
    }
}
