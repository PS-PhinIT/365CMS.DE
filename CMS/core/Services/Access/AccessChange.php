<?php
/**
 * Wer den Zugriff auf einen Inhalt ändern darf (4.6.1, D46-50), für Editoren, Sammelaktion, Arbeitsfassung, Release-Paket und Import.
 *
 * Verschärfen verlangt das Bearbeitungsrecht; das prüft der Aufrufer wie bei jeder Änderung am Inhalt. Lockern macht den Inhalt für mehr
 * Personen lesbar und verlangt dasselbe wie Veröffentlichen, auch ohne Freigabepflicht und in jedem Status. Gelten für den Typ
 * Freigabestufen, lockert nur, wer Zugriffsregeln verwaltet: Eine Stufe sähe die Änderung nicht.
 *
 * Auch die Zeitangabe zählt (4.6.2): früher, länger oder ohne Zeitangabe lockert. Ebenso kann ein Wechsel der Hauptkategorie lockern. Ohne Zugriffsregel auf der Website stellt diese Klasse keine Abfrage.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsDecision;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessChange
{
    /** Recht für Regeln und Vorgaben; damit darf man auch trotz Freigabestufen lockern. */
    public const CAPABILITY = 'content_access.manage';

    /** Seite „Zugriffsregeln“ */
    public const ROUTE = '/admin/access-rules';

    /** `code` der Ablehnung */
    public const CODE_REFUSED = 'access_loosening';

    private function __construct()
    {
    }

    /** Darf das angemeldete Konto Regeln und Vorgaben verwalten? */
    public static function canManage(): bool
    {
        return RightsActor::current()->can(self::CAPABILITY);
    }

    /** Darf das angemeldete Konto die Seite „Zugriffsregeln“ öffnen? Dann zeigen Editoren und Listen den Verweis dorthin. */
    public static function canManagePage(): bool
    {
        return self::canManage() && DelegatedAdminAccess::canAccess('access-rules', self::CAPABILITY);
    }

    /**
     * Darf das Konto diesen Inhalt für mehr Personen lesbar machen?
     *
     * @param int $userId 0: Das CMS handelt selbst
     * @param RightsSubject $subject gespeicherter Inhalt oder `RightsSubject::draft()` für einen neuen
     * @param string $locale Sprache, deren Text offener wird; die Regel am Inhalt gehört wie alle gemeinsamen Angaben zu Deutsch
     */
    public static function mayLoosen(int $userId, RightsSubject $subject, string $locale = ContentRights::MAIN_LOCALE): bool
    {
        if ($userId <= 0) {
            return true;
        }
        $current = RightsActor::current();
        $actor = $current->userId === $userId ? $current : RightsActor::forUser($userId);
        if (ApprovalStages::isActive($subject->type)) {
            return $actor->can(self::CAPABILITY);
        }

        return ContentWorkflow::canChangePublished($subject->type, $userId, $subject->authorId, $actor->can(...))
            && ContentRights::decide($actor, ContentRights::PUBLISH, $subject, $locale)->allowed;
    }

    /**
     * Ablehnung, wenn eine andere Angabe am Inhalt lockert und das Konto das nicht darf.
     *
     * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
     * @param array<string, mixed> $row aus `row()`; für einen neuen Inhalt ohne `id`, mit `author_id` und `category_id`
     * @param int|null|false $ruleId neue Angabe: null = erbt, 0 = öffentlich, false = bleibt
     * @param AccessSchedule|null $schedule neue Zeitangabe (4.6.2), null = bleibt
     * @return array{success: false, code: string, error: string}|null
     */
    public static function assignRefusal(int $userId, string $type, array $row, int|null|false $ruleId, ?AccessSchedule $schedule = null): ?array
    {
        return self::refusal($userId, $type, $row, self::changed($row, $ruleId, $schedule), 'rule');
    }

    /**
     * Ablehnung, wenn der Wechsel der Hauptkategorie oder der Adresse den gespeicherten Inhalt lockert und das Konto das nicht darf.
     *
     * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
     * @param int $categoryId künftige Hauptkategorie, 0 = keine
     * @param string|null $slug künftige Adresse; zählt bei Seiten, denn die Kontaktseite trägt keine Regel
     * @return array{success: false, code: string, error: string}|null
     */
    public static function categoryRefusal(int $userId, string $type, int $id, int $categoryId, ?string $slug = null): ?array
    {
        if ($userId <= 0 || $id <= 0 || !RuleFlags::hasAccessRules() || !RightsSubject::hasCategories($type)) {
            return null;
        }
        $row = self::row($type, $id);
        $changed = ['category_id' => $categoryId] + ($type === ContentWorkflow::TYPE_PAGE && $slug !== null ? ['slug' => $slug] : []);

        return $row === null ? null : self::refusal($userId, $type, $row, $changed + $row, 'category');
    }

    /**
     * Inhalte einer Sammelaktion, deren Kategoriewechsel das Konto nicht ausführen darf. Eine Abfrage, ohne Zugriffsregeln keine.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public static function heldByCategory(int $userId, string $type, array $ids, int $categoryId): array
    {
        if ($userId <= 0 || $ids === [] || !RuleFlags::hasAccessRules()) {
            return [];
        }
        $held = [];
        foreach (self::rows($type, $ids) as $id => $row) {
            if (self::refusal($userId, $type, $row, ['category_id' => $categoryId] + $row, 'category') !== null) {
                $held[] = $id;
            }
        }

        return $held;
    }

    /** Satz zu übersprungenen Inhalten, nur mit ihrer Zahl. */
    public static function skippedNote(int $count): string
    {
        return $count <= 0 ? '' : AccessText::get($count === 1 ? 'bulk.held_one' : 'bulk.held', ['count' => $count]);
    }

    /**
     * Regel setzen und das Recht dabei an der gesperrten Zeile prüfen (S461-14): Zwischen Prüfung und Speichern kann jemand eine strengere
     * Regel gesetzt oder die Kategorie gewechselt haben.
     *
     * @param list<int> $ids
     * @return array{success: bool, changed?: int, error?: string}
     */
    public static function assign(string $type, array $ids, int|null|false $ruleId, int $userId, ?AccessSchedule $schedule = null): array
    {
        return AccessRuleRepository::getInstance()->assign($type, $ids, $ruleId, $userId, static fn (array $row): ?array => self::assignRefusal($userId, $type, $row, $ruleId, $schedule), $schedule);
    }

    /**
     * Zeile mit der neuen Angabe.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function changed(array $row, int|null|false $ruleId, ?AccessSchedule $schedule): array
    {
        return ($ruleId === false ? [] : ['access_rule_id' => $ruleId]) + ($schedule?->columns() ?? []) + $row;
    }

    /**
     * Regel, Zeitangabe oder beides an mehreren Inhalten setzen. Was das Konto nicht lockern darf und Seiten ohne Regel bleiben, wie sie sind.
     *
     * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
     * @param list<int> $ids Inhalte, die das Konto bearbeiten darf
     * @param int|null|false $ruleId null = erbt, 0 = öffentlich, false = Regel behalten (4.6.2)
     * @param AccessSchedule|null $schedule neue Zeitangabe (4.6.2), null = bleibt
     * @return array{success: bool, type?: string, message?: string, error?: string, changed?: int}
     */
    public static function assignMany(string $type, array $ids, int|null|false $ruleId, int $userId, ?AccessSchedule $schedule = null): array
    {
        $repository = AccessRuleRepository::getInstance();
        if (!$repository->hasColumn($type)) {
            return ['success' => false, 'error' => AccessText::get('error.column')];
        }
        if ($schedule?->isSet() && !$repository->hasSchedule($type)) {
            return ['success' => false, 'error' => AccessText::get('schedule.column')];
        }
        if ((int) $ruleId > 0 && $repository->find((int) $ruleId) === null) {
            return ['success' => false, 'error' => AccessText::get('error.gone')];
        }
        $held = $exempt = 0;
        $allowed = [];
        foreach (self::rows($type, $ids) as $id => $row) {
            if ($row['status'] === ContentStatus::TRASH) {
                continue;
            }
            if ($ruleId !== null && $type === ContentWorkflow::TYPE_PAGE && $repository->isExemptPage($id, (string) $row['slug'])) {
                $exempt++;
            } elseif (self::assignRefusal($userId, $type, $row, $ruleId, $schedule) !== null) {
                $held++;
            } else {
                $allowed[] = $id;
            }
        }
        $notes = trim(self::skippedNote($held) . ' ' . ($exempt > 0 ? AccessText::get('bulk.exempt', ['count' => $exempt]) : ''));
        if ($allowed === []) {
            return ['success' => false, 'error' => $notes !== '' ? $notes : AccessText::get('bulk.none')];
        }
        $result = self::assign($type, $allowed, $ruleId, $userId, $schedule);
        if (!$result['success']) {
            return $result;
        }
        $message = AccessText::get($result['changed'] === 1 ? 'bulk.done_one' : 'bulk.done', ['count' => $result['changed'], 'rule' => AccessSummary::changeLabel($ruleId, $schedule)]);

        return ['success' => true, 'changed' => $result['changed'], 'message' => trim($message . ' ' . $notes)] + ($notes !== '' ? ['type' => 'warning'] : []);
    }

    /**
     * Angaben eines Inhalts, die über den Zugriff entscheiden, frisch gelesen.
     *
     * @return array<string, mixed>|null `id`, `author_id`, `status`, `slug`, `category_id` (nur Beiträge und Seiten), `access_rule_id`,
     *     dazu die Zeitangabe, sobald es ihre Spalten gibt
     */
    public static function row(string $type, int $id): ?array
    {
        return self::rows($type, [$id])[$id] ?? null;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private static function rows(string $type, array $ids): array
    {
        $db = Database::instance();
        $ids = array_values(array_unique(array_map(intval(...), $ids)));
        $columns = 'id, author_id, status, slug' . (RightsSubject::hasCategories($type) ? ', category_id' : ', content_type_id')
            . (AccessRuleRepository::getInstance()->hasColumn($type) ? ', access_rule_id' : ', NULL AS access_rule_id')
            . (AccessRuleRepository::getInstance()->hasSchedule($type) ? ', ' . AccessSchedule::AFTER . ', ' . AccessSchedule::FOR : '');
        $rows = [];
        foreach ($ids === [] ? [] : ($db->get_results("SELECT {$columns} FROM {$db->getPrefix()}" . AccessRuleRepository::table($type) . ' WHERE id IN (' . implode(', ', $ids) . ') ORDER BY id') ?: []) as $row) {
            $rows[(int) $row->id] = (array) $row;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     * @return array{success: false, code: string, error: string}|null
     */
    private static function refusal(int $userId, string $type, array $from, array $to, string $reason): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $subject = isset($from['id']) ? RightsSubject::ofRow($type, $from) : RightsSubject::draft($type, (int) ($from['author_id'] ?? $userId), (int) ($from['category_id'] ?? 0));
        // Wer nur eine andere Sprache pflegt, sperrt den ganzen Inhalt auch nicht.
        $actor = $reason === 'rule' ? FieldGuard::restrictedActor($userId, $type) : null;
        $edit = $actor !== null ? ContentRights::withinRules($actor, ContentRights::EDIT, $subject, ContentRights::MAIN_LOCALE) : null;
        if ($edit?->reason === RightsDecision::LOCALE) {
            return ['success' => false, 'code' => self::CODE_REFUSED, 'error' => $edit->text()];
        }
        if (!self::loosens($type, $from, $to)) {
            return null;
        }
        if (self::mayLoosen($userId, $subject)) {
            return null;
        }
        $key = 'refused.' . $reason . (ApprovalStages::isActive($type) ? '_stages' : '');

        return ['success' => false, 'code' => self::CODE_REFUSED, 'error' => AccessText::get($key)];
    }

    /**
     * Wird der Inhalt mit der zweiten Zeile für mehr Personen oder zu mehr Zeiten lesbar als mit der ersten?
     *
     * @param array<string, mixed> $from aus `row()`
     * @param array<string, mixed> $to
     */
    public static function loosens(string $type, array $from, array $to): bool
    {
        [$before, $after] = array_map(static fn (array $row): array => self::origin($type, $row), [$from, $to]);
        if ($before['source'] === 'unavailable' || $after['source'] === 'unavailable') {
            // Nicht lesbar: Ob der Inhalt danach mehr Personen offensteht, lässt sich nicht sagen.
            return $before !== $after || ($from['category_id'] ?? null) !== ($to['category_id'] ?? null) || AccessSchedule::ofRow($to)->isLooserThan(AccessSchedule::ofRow($from));
        }

        return ContentAccess::isLoosening($before['rule'], $after['rule'], AccessSchedule::ofRow($from), AccessSchedule::ofRow($to));
    }

    /**
     * Woher die Regel eines Inhalts aus `row()` kommt.
     *
     * @param array<string, mixed> $row
     * @return array{rule: int|null, source: string, category: string}
     */
    public static function origin(string $type, array $row): array
    {
        $ruleId = $row['access_rule_id'] ?? null;

        return AccessRuleRepository::getInstance()->origin($type, $ruleId === null ? null : (int) $ruleId, (int) ($row['category_id'] ?? 0), (int) ($row['id'] ?? 0), (string) ($row['slug'] ?? ''));
    }
}
