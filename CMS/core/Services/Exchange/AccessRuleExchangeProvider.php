<?php
/**
 * Import/Export der Zugriffsregeln (4.6.1). Kommt vor allen Inhalten an die Reihe, damit sie ihre Regel finden.
 *
 * Der Name entscheidet über den Konflikt. Gruppen und Pakete reisen mit ihrer Kennung, Rollen mit ihrem Schlüssel. Was es hier nicht gibt,
 * entfällt mit Hinweis; bleibt keine Bedingung übrig, wird die Regel nicht angelegt. Eine Regel in Gebrauch überschreibt der Import nur,
 * wenn sie danach niemanden zusätzlich zulässt: Die Rückfrage dazu stellt nur die Verwaltung.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

use CMS\Database;
use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessExchange;
use CMS\Services\Access\AccessImpact;
use CMS\Services\Access\AccessRule;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\AccessText;
use CMS\Services\Access\ContentAccess;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\ContentTypes\ExchangeProvider;
use CMS\Services\ContentTypes\ExportBatch;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\ContentTypes\ImportPreview;
use CMS\Services\ContentTypes\ImportResult;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessRuleExchangeProvider implements ExchangeProvider
{
    private const TABLES = [AccessRule::GROUP => 'user_groups', AccessRule::PLAN => 'subscription_plans'];

    private AccessRuleRepository $rules;
    private Database $db;

    public function __construct()
    {
        $this->rules = AccessRuleRepository::getInstance();
        $this->db = Database::instance();
    }

    public function type(): string
    {
        return AccessExchange::TYPE;
    }

    public function label(): string
    {
        return AccessText::get('ui.title');
    }

    public function capability(): string
    {
        return AccessChange::CAPABILITY;
    }

    public function importPriority(): int
    {
        return 5;
    }

    public function countExport(ExchangeFilter $filter): int
    {
        return count($this->rules->all());
    }

    public function exportBatch(ExchangeFilter $filter, int $cursor, int $limit): ExportBatch
    {
        $rules = array_filter($this->rules->all(), static fn (AccessRule $rule): bool => $rule->id > $cursor);
        usort($rules, static fn (AccessRule $a, AccessRule $b): int => $a->id <=> $b->id);
        $batch = array_slice($rules, 0, max(1, min(500, $limit)));
        $records = array_map(fn (AccessRule $rule): array => [
            'id' => $rule->id,
            'name' => $rule->name,
            'conditions' => array_map($this->portable(...), $rule->conditions),
            'notice_de' => $rule->noticeDe,
            'notice_en' => $rule->noticeEn,
            'button_url' => $rule->buttonUrl,
            'index_teaser' => $rule->indexTeaser,
        ], $batch);

        return new ExportBatch($records, [], $batch === [] ? $cursor : $batch[array_key_last($batch)]->id, count($batch) === count($rules));
    }

    public function preview(array $record, ImportContext $context): ImportPreview
    {
        $name = ExchangeSupport::text($record['name'] ?? '', AccessRuleRepository::NAME_MAX);
        if ($name === '' || !is_array($record['conditions'] ?? null)) {
            return new ImportPreview(ImportPreview::ACTION_INVALID, $name !== '' ? $name : '#' . (int) ($record['id'] ?? 0), '', (string) __('exchange.error.invalid_record'));
        }
        [$conditions, $gone] = $this->local($record['conditions']);
        if ($conditions === []) {
            return new ImportPreview(ImportPreview::ACTION_INVALID, $name, $name, AccessText::get('exchange.rule_empty', ['names' => AccessText::names($gone)]));
        }

        return AccessExchange::byName($name) !== null
            ? new ImportPreview(ImportPreview::ACTION_CONFLICT, $name, $name, AccessText::get('error.name_taken'))
            : new ImportPreview(ImportPreview::ACTION_CREATE, $name, $name, $gone === [] ? '' : AccessText::get('exchange.rule_gone', ['names' => AccessText::names($gone)]));
    }

    public function import(array $record, ImportContext $context): ImportResult
    {
        if (!AccessExchange::may($context->userId)) {
            return new ImportResult(ImportResult::FAILED, null, AccessText::get('exchange.rule_right'));
        }
        $preview = $this->preview($record, $context);
        $name = $preview->conflictKey;
        $existing = $name !== '' ? AccessExchange::byName($name) : null;
        $oldId = (int) ($record['id'] ?? 0);
        if ($existing !== null && $context->conflictStrategy === ImportContext::STRATEGY_SKIP) {
            $context->map(AccessExchange::TYPE, $oldId, $existing->id);

            return new ImportResult(ImportResult::SKIPPED, $existing->id, $preview->message);
        }
        if ($preview->action === ImportPreview::ACTION_INVALID) {
            return new ImportResult(ImportResult::FAILED, null, $preview->message);
        }
        [$conditions, $gone] = $this->local($record['conditions']);
        $overwrite = $existing !== null && $context->conflictStrategy === ImportContext::STRATEGY_OVERWRITE;
        if ($overwrite && ((ContentAccess::admitsMore($existing->conditions, $conditions) && AccessText::usage($this->rules->usage($existing->id)) !== '') || AccessImpact::ofRule($existing->id, $conditions)->opened > 0)) {
            $context->map(AccessExchange::TYPE, $oldId, $existing->id);

            return new ImportResult(ImportResult::FAILED, $existing->id, AccessText::get('exchange.rule_opens'));
        }
        if ($existing !== null && !$overwrite) {
            for ($n = 2; AccessExchange::byName($name) !== null; $n++) {
                $name = mb_substr($preview->conflictKey, 0, AccessRuleRepository::NAME_MAX - 5) . ' ' . $n;
            }
        }
        $result = $this->rules->save([
            'name' => $name,
            'conditions' => $conditions,
            'notice_de' => ExchangeSupport::text($record['notice_de'] ?? '', AccessRuleRepository::NOTICE_MAX, true),
            'notice_en' => ExchangeSupport::text($record['notice_en'] ?? '', AccessRuleRepository::NOTICE_MAX, true),
            'button_url' => is_string($record['button_url'] ?? null) ? $record['button_url'] : '',
            'index_teaser' => ($record['index_teaser'] ?? true) !== false,
        ], $context->userId, $overwrite ? $existing->id : null, $overwrite ? $existing->version : 0);
        if (!$result['success']) {
            return new ImportResult(ImportResult::FAILED, null, (string) ($result['error'] ?? __('exchange.error.save')));
        }
        $context->map(AccessExchange::TYPE, $oldId, (int) $result['id']);
        $renamed = $name !== $preview->conflictKey;

        return new ImportResult(
            $overwrite ? ImportResult::UPDATED : ($renamed ? ImportResult::RENAMED : ImportResult::CREATED),
            (int) $result['id'],
            $renamed ? sprintf((string) __('exchange.result.renamed'), $name) : '',
            $gone === [] ? '' : AccessText::get('exchange.rule_gone', ['names' => AccessText::names($gone)])
        );
    }

    /**
     * Bedingung mit der Kennung statt der Nummer von Gruppe oder Paket.
     *
     * @param array{kind: string, value: string} $condition
     * @return array{kind: string, value: string, name?: string}
     */
    private function portable(array $condition): array
    {
        $table = self::TABLES[$condition['kind']] ?? null;
        if ($table === null || $condition['value'] === AccessRule::ANY_PLAN) {
            return $condition;
        }
        $row = $this->db->get_row("SELECT name, slug FROM {$this->db->getPrefix()}{$table} WHERE id = ?", [(int) $condition['value']]);

        return ['kind' => $condition['kind'], 'value' => (string) ($row->slug ?? ''), 'name' => (string) ($row->name ?? '')];
    }

    /**
     * Bedingungen dieser Website.
     *
     * @param array<mixed> $conditions
     * @return array{0: list<array{kind: string, value: string}>, 1: list<string>} vorhandene und die Namen der fehlenden
     */
    private function local(array $conditions): array
    {
        $local = $gone = [];
        foreach ($conditions as $condition) {
            $kind = is_array($condition) && is_string($condition['kind'] ?? null) ? $condition['kind'] : '';
            $value = is_array($condition) && is_scalar($condition['value'] ?? null) ? trim((string) $condition['value']) : '';
            $name = is_array($condition) && is_string($condition['name'] ?? null) ? ExchangeSupport::text($condition['name'], 120) : '';
            $found = match (true) {
                isset(self::TABLES[$kind]) && $value !== AccessRule::ANY_PLAN => $value === '' ? null : $this->db->get_var('SELECT id FROM ' . $this->db->getPrefix() . self::TABLES[$kind] . ' WHERE slug = ? LIMIT 1', [$value]),
                $kind === AccessRule::ROLE => $this->hasRole($value) ? $value : null,
                in_array($kind, AccessRule::KINDS, true) => $value,
                default => null,
            };
            if ($found === null) {
                $gone[] = $name !== '' ? $name : ($value !== '' ? ExchangeSupport::text($value, 120) : $kind);
            } else {
                $local[] = ['kind' => $kind, 'value' => (string) $found];
            }
        }

        return [$local, $gone];
    }

    private function hasRole(string $role): bool
    {
        return isset(\CMS\Services\Access\AccessSummary::roles()[$role]);
    }
}
