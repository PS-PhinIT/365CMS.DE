<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Services\Content\Translation\LocaleRegistry;

if (!defined('ABSPATH')) {
    exit;
}

/** Eine Bereichsregel in Worten (4.6.1): kurz für Karten, Rollenvergleich und „Warum?“, ausführlich für die Rollenverwaltung. */
final class RuleSummary
{
    private function __construct()
    {
    }

    /** „alles“, „ansehen“ oder „ansehen, bearbeiten; nur English; Felder: SEO“. */
    public static function brief(ContentRule $rule): string
    {
        if (!$rule->valid) {
            return self::text('broken');
        }
        $writes = self::writes($rule);

        return implode('; ', array_filter([
            $rule->actions === ContentRights::ACTIONS ? self::text('everything') : self::actions($rule),
            $rule->ownOnly ? self::text('own_only') : '',
            $writes && $rule->locales !== null ? self::text('only', ['names' => self::locales($rule)]) : '',
            $writes && $rule->fields !== null ? self::text('only_fields', ['names' => self::fields($rule)]) : '',
        ]));
    }

    /** „News (alles)“ */
    public static function named(ContentRule $rule): string
    {
        return $rule->name . ' (' . self::brief($rule) . ')';
    }

    /** @return array<string, string> Überschrift => Wert, für die Liste der Regeln */
    public static function details(ContentRule $rule): array
    {
        $writes = self::writes($rule);
        $details = RightsSubject::hasCategories($rule->contentType) ? [self::text('label.categories') => self::categories($rule)] : [];
        $details += [
            self::text('label.scope') => self::text($rule->ownOnly ? 'own' : 'all'),
            self::text('label.actions') => self::actions($rule),
        ];

        return $details + ($writes ? [
            self::text('label.locales') => $rule->locales === null ? self::text('all_locales') : self::locales($rule),
            self::text('label.fields') => $rule->fields === null ? self::text('all_fields') : self::fields($rule),
        ] : []);
    }

    /**
     * Ablehnung für Betroffene: der Grund und was die Regeln der eigenen Rolle erlauben, die genannte zuerst.
     *
     * @return list<string>
     */
    public static function explain(RightsDecision $decision, string $role, string $type): array
    {
        $rules = $decision->ruleId !== null ? array_filter(ContentRuleRepository::getInstance()->rulesFor($role, $type) ?? [], static fn (ContentRule $rule): bool => $rule->valid) : [];
        usort($rules, static fn (ContentRule $a, ContentRule $b): int => ($b->id === $decision->ruleId) <=> ($a->id === $decision->ruleId) ?: $a->id <=> $b->id);

        return array_values(array_filter([$decision->text(), ...array_map(static fn (ContentRule $rule): string => RightsText::get('locked.rule_allows', ['rule' => $rule->name, 'allows' => self::brief($rule)]), $rules)]));
    }

    /** Womit eine Regel Kategorien abdeckt; leer gibt es nicht, „keine“ steht ausdrücklich da. */
    public static function categories(ContentRule $rule): string
    {
        if ($rule->categoryMode === ContentRule::MODE_ALL) {
            return self::text('all_categories');
        }
        $repository = ContentRuleRepository::getInstance();
        $names = implode(', ', array_map(static fn (int $id): string => $repository->categoryName($id) ?: '#' . $id, $rule->categoryIds));
        $parts = array_filter([
            $names !== '' && $rule->includeChildren ? self::text('with_children', ['names' => $names]) : $names,
            $rule->includeUncategorized ? self::text('uncategorized') : '',
        ]);

        return $parts === [] ? self::text('no_category') : implode('; ', $parts);
    }

    /** Deckt die Regel gar keinen Inhalt ab? */
    public static function coversNothing(ContentRule $rule): bool
    {
        return !$rule->valid || $rule->actions === [] || ($rule->categoryMode === ContentRule::MODE_SELECTED && $rule->categoryIds === [] && !$rule->includeUncategorized);
    }

    private static function writes(ContentRule $rule): bool
    {
        return array_intersect($rule->actions, ContentRights::WRITING) !== [];
    }

    private static function actions(ContentRule $rule): string
    {
        return implode(', ', array_map(RightsText::action(...), $rule->actions));
    }

    private static function locales(ContentRule $rule): string
    {
        return implode(', ', array_map(LocaleRegistry::label(...), $rule->locales ?? [])) ?: '–';
    }

    private static function fields(ContentRule $rule): string
    {
        return implode(', ', array_map(RightsText::fieldGroup(...), $rule->fields ?? [])) ?: '–';
    }

    /** @param array<string, string> $values */
    private static function text(string $key, array $values = []): string
    {
        return RightsText::get('summary.' . $key, $values);
    }
}
