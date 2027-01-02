<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Content\Translation\LocaleRegistry;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * „Rechte prüfen“ (4.6.1): alle Aktionen und Feldgruppen einer Rolle oder eines Kontos an einem Inhalt, mit Grund. Liest nur und fragt dieselbe
 * Entscheidung wie das Speichern.
 */
final class RightsCheck
{
    /** @var list<string> Feldgruppen, die jede Sprache einzeln hat; alle anderen gelten für den ganzen Inhalt und zählen zu Deutsch */
    private const PER_LOCALE = ['title', 'slug', 'text', 'excerpt', 'seo'];

    private function __construct()
    {
    }

    /**
     * @param RightsSubject $subject vorhandener Inhalt aus `RightsSubject::load()`
     * @param string $locale Sprache der Änderung
     * @return array{actions: array<string, RightsDecision>, fields: array<string, array{label: string, decision: RightsDecision}>}
     */
    public static function run(RightsActor $actor, RightsSubject $subject, string $locale = ContentRights::MAIN_LOCALE): array
    {
        $closed = self::closed($actor, $subject->type);
        $actions = [];
        foreach (ContentRights::ACTIONS as $action) {
            // „Anlegen“ fragt am vorhandenen Inhalt: Dürfte die Rolle hier einen weiteren anlegen?
            $target = $action === ContentRights::CREATE ? RightsSubject::draft($subject->type, $actor->userId, $subject->categoryId) : $subject;
            $decision = $closed ?? ContentRights::decide($actor, $action, $target, in_array($action, ContentRights::WRITING, true) ? $locale : null);
            $actions[$action] = $decision->allowed ? self::later($actor, $action, $subject, $locale) ?? $decision : $decision;
        }
        $fields = [];
        $custom = RoleAreas::customGroups($subject->type);
        foreach (RoleAreas::fieldGroups($subject->type) as $group => $label) {
            $perLocale = in_array($group, self::PER_LOCALE, true);
            if (($group === ContentRights::FIELD_CUSTOM && $custom !== []) || (!$perLocale && !in_array($locale, LocaleRegistry::COLUMN_LOCALES, true))) {
                continue;
            }
            $roles = $custom[$group]['roles'] ?? [];
            $fields[$group] = [
                'label' => $label,
                'decision' => $roles !== [] && !in_array($actor->role(), $roles, true)
                    ? RightsDecision::deny(RightsDecision::FIELD_GROUP, null, ['field' => $group])
                    : $closed ?? ContentRights::decide($actor, ContentRights::EDIT, $subject, $perLocale ? $locale : ContentRights::MAIN_LOCALE, $group),
            ];
        }

        return ['actions' => $actions, 'fields' => $fields];
    }

    /** Zugang zur Verwaltung: Beiträge und Seiten öffnen sich anderen Rollen nur mit `content.editors`. */
    private static function closed(RightsActor $actor, string $type): ?RightsDecision
    {
        return RightsSubject::hasCategories($type) && !$actor->isAdmin() && !$actor->can(DelegatedAdminAccess::EDITORS_CAPABILITY)
            ? RightsDecision::deny(RightsDecision::EDITOR_CLOSED)
            : null;
    }

    /** Was eine erlaubte Aktion an diesem Inhalt gerade trotzdem aufhält. */
    private static function later(RightsActor $actor, string $action, RightsSubject $subject, string $locale): ?RightsDecision
    {
        $trashed = $subject->status === ContentStatus::TRASH;
        $column = in_array($locale, LocaleRegistry::COLUMN_LOCALES, true);
        $detail = match ($action) {
            ContentRights::EDIT => $trashed ? RightsText::get('later.trash') : self::foreignLock($actor, $subject),
            ContentRights::PUBLISH => $trashed ? RightsText::get('later.trash') : self::publishing($actor, $subject, $column ? '' : $locale),
            ContentRights::DELETE => $trashed ? '' : RightsText::get('later.not_trashed'),
            default => '',
        };

        return $detail !== '' ? RightsDecision::deny(RightsDecision::LATER, null, ['detail' => $detail]) : null;
    }

    private static function foreignLock(RightsActor $actor, RightsSubject $subject): string
    {
        $type = RightsSubject::hasCategories($subject->type) ? $subject->type : RightsSubject::TYPE_ENTRY;
        $editor = EditLockService::getInstance()->activeEditors($type, [$subject->id], $actor->userId)[$subject->id] ?? '';

        return $editor !== '' ? RightsText::get('later.lock', ['name' => $editor]) : '';
    }

    private static function publishing(RightsActor $actor, RightsSubject $subject, string $locale): string
    {
        $release = ReleaseService::getInstance()->holding($subject->type, $subject->id, $locale);
        if ($release !== null) {
            return RightsText::get('later.release', ['title' => $release['title']]);
        }
        if (PublishGate::instance()->hasStages($subject->type)) {
            return RightsText::get('later.stages');
        }
        $workflow = ContentWorkflow::instance();
        if ($actor->userId > 0 && !ContentStatus::isPublishing($subject->status) && !$workflow->canPublish($subject->type, $actor->userId, $subject->authorId, $actor->can(...), $subject->status === ContentStatus::PENDING ? $workflow->lastSubmitterId($subject->type, $subject->id) : 0)) {
            return RightsText::get('later.second_person');
        }

        return '';
    }
}
