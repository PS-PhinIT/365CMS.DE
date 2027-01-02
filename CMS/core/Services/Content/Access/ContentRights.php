<?php
/**
 * Rechte an einem Inhalt (4.6.1): Recht der Rolle am Typ, dazu die Bereichsregeln der Rolle nach Kategorie, Umfang, Aktion, Sprache und
 * Feldgruppe.
 *
 * Regeln schränken nur ein. Ohne Regel für Rolle und Typ gilt das Recht wie in 4.5; Administratoren haben keine Regeln. Mehrere Regeln
 * ergänzen sich, jede gilt als Ganzes. Papierkorb, Bearbeitungssperre, Freigaben und Release-Pakete prüfen ihre Dienste danach selbst.
 *
 * Dieselbe Entscheidung als SQL-Bedingung für Listen und Zähler: {@see RightsScope}. Beide nutzen dieselben Regeln und dieselbe Liste
 * abgedeckter Kategorien aus {@see ContentRuleRepository}.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Types\ContentTypeRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentRights
{
    public const VIEW = 'view';
    public const CREATE = 'create';
    public const EDIT = 'edit';
    public const PUBLISH = 'publish';
    public const TRASH = 'trash';
    public const DELETE = 'delete';

    /** @var list<string> in der Reihenfolge der Oberfläche */
    public const ACTIONS = [self::VIEW, self::CREATE, self::EDIT, self::PUBLISH, self::TRASH, self::DELETE];

    /** @var list<string> Aktionen, die Sprache und Feldgruppe einer Regel begrenzen */
    public const WRITING = [self::CREATE, self::EDIT, self::PUBLISH];

    public const FIELD_CUSTOM = 'custom';

    /** @var list<string> Feldgruppen; dazu kommt `custom:<slug>` je Gruppe eigener Felder */
    public const FIELD_GROUPS = ['title', 'slug', 'text', 'excerpt', 'image', 'seo', 'category', 'tags', 'template', 'byline', 'sponsored', 'dates', self::FIELD_CUSTOM];

    /** Gemeinsame Angaben eines Inhalts gehören zu Deutsch. */
    public const MAIN_LOCALE = 'de';

    /** Als Sprache: eine Sprache, die die Website noch nicht hat. Erlaubt nur eine Regel für alle Sprachen. */
    public const NEW_LOCALE = '*';

    /** @internal Umfang des Rechts am Typ */
    public const LEVEL_NONE = 0;
    public const LEVEL_OWN = 1;
    public const LEVEL_ALL = 2;

    private function __construct()
    {
    }

    /**
     * Darf `$actor` die Aktion am Inhalt ausführen?
     *
     * @param string $action eine von ACTIONS
     * @param string|null $locale Sprache der Änderung; null = nicht gefragt
     * @param string|null $fieldGroup Feldgruppe der Änderung; null = nicht gefragt
     */
    public static function decide(RightsActor $actor, string $action, RightsSubject $subject, ?string $locale = null, ?string $fieldGroup = null): RightsDecision
    {
        if ($actor->isSystem) {
            return RightsDecision::allow();
        }
        $level = self::level($actor, $action, $subject->type);
        if ($level === self::LEVEL_OWN) {
            $subject = $subject->completed();
            if ($subject === null || !$actor->owns($subject->authorId)) {
                $level = self::LEVEL_NONE;
            }
        }
        if ($level === self::LEVEL_NONE || $subject === null) {
            return RightsDecision::deny(RightsDecision::CAPABILITY, null, ['capability' => self::missingCapability($actor, $action, $subject->type ?? '')]);
        }

        return self::withinRules($actor, $action, $subject, $locale, $fieldGroup);
    }

    /**
     * Nur die Bereichsregeln, ohne das Recht am Typ. Für Stellen, die das Recht selbst prüfen und deren Antwort ohne Regel bleiben muss,
     * wie sie ist.
     */
    public static function withinRules(RightsActor $actor, string $action, RightsSubject $subject, ?string $locale = null, ?string $fieldGroup = null): RightsDecision
    {
        if ($actor->isSystem || !RuleFlags::hasAreaRules() || $actor->isAdmin()) {
            return RightsDecision::allow();
        }
        if ($actor->role() === '') {
            return RightsDecision::deny(RightsDecision::CAPABILITY);
        }
        $repository = ContentRuleRepository::getInstance();
        $rules = $repository->rulesFor($actor->role(), $subject->type);
        if ($rules === []) {
            return RightsDecision::allow();
        }
        $subject = $subject->completed();
        if ($rules === null || $subject === null) {
            return RightsDecision::deny(RightsDecision::UNAVAILABLE);
        }
        $best = null;
        $bestDepth = -1;
        foreach ($rules as $rule) {
            [$depth, $reason] = self::test($repository, $rule, $actor, $action, $subject, $locale, $fieldGroup);
            if ($reason === null) {
                return RightsDecision::allow($rule->id);
            }
            if ($depth > $bestDepth) {
                $bestDepth = $depth;
                $best = [$rule, $reason];
            }
        }
        [$rule, $reason] = $best;

        return RightsDecision::deny($reason, $bestDepth > 0 || count($rules) === 1 ? $rule->id : null, [
            'rule' => $bestDepth > 0 || count($rules) === 1 ? $rule->name : '',
            'type' => $subject->type,
            'category_id' => $subject->categoryId,
            'areas' => self::areas($rules),
            'action' => $action,
            'locales' => $rule->locales,
            'field' => $fieldGroup,
        ]);
    }

    /**
     * Feldgruppen, die `$actor` an diesem Inhalt in dieser Sprache schreiben darf.
     *
     * @return list<string>|null null = alle, auch unbekannte; [] = keine
     */
    public static function writableFields(RightsActor $actor, RightsSubject $subject, ?string $locale = self::MAIN_LOCALE, string $action = self::EDIT): ?array
    {
        if (!self::decide($actor, $action, $subject, $locale)->allowed) {
            return [];
        }
        if (!self::restricts($actor, $subject->type)) {
            return null;
        }
        $repository = ContentRuleRepository::getInstance();
        $subject = $subject->completed();
        $fields = [];
        foreach ($subject === null ? [] : $repository->rulesFor($actor->role(), $subject->type) ?? [] as $rule) {
            if (self::test($repository, $rule, $actor, $action, $subject, $locale, null)[1] !== null) {
                continue;
            }
            if ($rule->fields === null) {
                return null;
            }
            array_push($fields, ...$rule->fields);
        }

        return array_values(array_unique($fields));
    }

    /** Gelten für diese Rolle Regeln an diesem Typ? Ohne Regeln auf der Website keine Abfrage. */
    public static function restricts(RightsActor $actor, string $type): bool
    {
        return !$actor->isSystem && RuleFlags::hasAreaRules() && !$actor->isAdmin()
            && ($actor->role() === '' || ContentRuleRepository::getInstance()->rulesFor($actor->role(), $type) !== []);
    }

    /** Gelten für diese Rolle Regeln an irgendeinem Typ? Für Wege über alle Inhalte, die keinen Bereich kennen. */
    public static function restrictsAny(RightsActor $actor): bool
    {
        return !$actor->isSystem && RuleFlags::hasAreaRules() && !$actor->isAdmin()
            && ($actor->role() === '' || ContentRuleRepository::getInstance()->forRole($actor->role()) !== []);
    }

    /**
     * Meldung, wenn ein Konto einen Weg über alle Inhalte nutzt, den seine Bereichsregeln nicht begrenzen können; null, wenn er offensteht.
     * Import, Export und Werkzeuge der ganzen Website fragen hier nach. Ohne Konto handelt das CMS selbst.
     *
     * @param int $userId 0: das angemeldete Konto
     */
    public static function siteWideRefusal(int $userId = 0): ?string
    {
        if (!RuleFlags::hasAreaRules()) {
            return null;
        }
        $userId = $userId > 0 ? $userId : RightsActor::current()->userId;

        return $userId > 0 && self::restrictsAny(RightsActor::forUser($userId)) ? RightsText::get('site_wide') : null;
    }

    /** Kann die Rolle die Aktion an mindestens einem Bereich dieses Typs ausführen? Für Knöpfe, Menü und Fragen ohne Inhalt. */
    public static function allowsAny(RightsActor $actor, string $action, string $type, ?string $locale = null, ?string $fieldGroup = null): bool
    {
        return !RightsScope::forType($actor, $action, $type, '', $locale, $fieldGroup)->isEmpty();
    }

    /**
     * @internal Recht der Rolle am Typ, ohne Regeln: alle Inhalte, nur eigene oder keine.
     */
    public static function level(RightsActor $actor, string $action, string $type): int
    {
        if ($actor->isSystem) {
            return self::LEVEL_ALL;
        }
        [$all, $own] = self::capabilities($type);
        $level = match (true) {
            $all === '' || !in_array($action, self::ACTIONS, true) => self::LEVEL_NONE,
            $actor->can($all) => self::LEVEL_ALL,
            $own !== '' && $actor->can($own) => $action === self::CREATE ? self::LEVEL_ALL : self::LEVEL_OWN,
            default => self::LEVEL_NONE,
        };

        return $action === self::PUBLISH && $level !== self::LEVEL_NONE && !$actor->can(ContentWorkflow::capabilityFor($type)) ? self::LEVEL_NONE : $level;
    }

    /** @return array{string, string} Recht an allen und an eigenen Inhalten; leer = gibt es nicht */
    private static function capabilities(string $type): array
    {
        if ($type === ContentWorkflow::TYPE_POST) {
            return ['edit_all_posts', 'edit_own_posts'];
        }
        if ($type === ContentWorkflow::TYPE_PAGE) {
            return ['manage_pages', ''];
        }
        $definition = $type !== '' ? ContentTypeRepository::getInstance()->byKey($type) : null;

        return $definition !== null ? [$definition->manageCapability(), $definition->editCapability()] : ['', ''];
    }

    private static function missingCapability(RightsActor $actor, string $action, string $type): string
    {
        $capability = self::capabilities($type)[0];

        return $action === self::PUBLISH && self::level($actor, self::EDIT, $type) !== self::LEVEL_NONE ? ContentWorkflow::capabilityFor($type) : $capability;
    }

    /**
     * Eine Regel gegen den Inhalt: Kategorie, Umfang, Aktion, Sprache, Feld.
     *
     * @return array{int, string|null} Zahl der bestandenen Prüfungen und Grund; null = erlaubt
     */
    private static function test(ContentRuleRepository $repository, ContentRule $rule, RightsActor $actor, string $action, RightsSubject $subject, ?string $locale, ?string $fieldGroup): array
    {
        if (!$rule->valid) {
            return [0, RightsDecision::UNAVAILABLE];
        }
        if (!self::coversCategory($repository, $rule, $subject->categoryId)) {
            return [0, match (true) {
                $subject->categoryId === null => RightsDecision::NO_CATEGORY,
                $subject->isDraft => RightsDecision::TARGET,
                default => RightsDecision::AREA,
            }];
        }
        if ($rule->ownOnly && !$actor->owns($subject->authorId)) {
            return [1, RightsDecision::OWN_ONLY];
        }
        $reason = $rule->refusal($action, $locale === '' ? self::MAIN_LOCALE : $locale, $fieldGroup);

        return [match ($reason) {
            RightsDecision::ACTION => 2,
            RightsDecision::LOCALE => 3,
            default => 4,
        }, $reason];
    }

    private static function coversCategory(ContentRuleRepository $repository, ContentRule $rule, ?int $categoryId): bool
    {
        if ($rule->categoryMode === ContentRule::MODE_ALL) {
            return true;
        }

        return $categoryId === null ? $rule->includeUncategorized : isset($repository->coveredCategories($rule)[$categoryId]);
    }

    /**
     * Gewählte Kategorien aller Regeln, für „Die Regeln der Rolle umfassen: …“.
     *
     * @param list<ContentRule> $rules
     * @return list<int>
     */
    private static function areas(array $rules): array
    {
        return array_values(array_unique(array_merge(...array_map(static fn (ContentRule $rule): array => $rule->categoryIds, $rules))));
    }
}
