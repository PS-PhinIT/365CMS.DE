<?php
/**
 * Karte „Zugriff“ in den Editoren von Beitrag, Seite und Eintrag (4.6.1).
 *
 * Regel und Zeitangabe gelten sofort und gehören nicht zur Arbeitsfassung. Das Formular schickt die gewählte Angabe und die, mit der es geladen wurde;
 * sind beide gleich, bleibt die gespeicherte. Autospeichern ändert den Zugriff nicht.
 *
 * Kein Inhalt soll kurz offenstehen: Bei einem neuen kommt die Regel in dieselbe Transaktion ({@see applyNew()}), Verschärfen geht dem
 * Speichern voraus, Lockern folgt ihm.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessEditor
{
    /** Gewählte Angabe: '' = erbt, '0' = öffentlich, sonst die Nummer der Regel */
    public const FIELD = 'access_rule';

    /** Angabe beim Laden des Formulars */
    public const FIELD_LOADED = 'access_rule_loaded';

    /** Zeitangabe (4.6.2): frei ab Tag, frei für Tage */
    public const FIELD_AFTER = 'access_after';
    public const FIELD_FOR = 'access_for';

    /** Zeitangabe beim Laden des Formulars */
    public const FIELD_AFTER_LOADED = 'access_after_loaded';
    public const FIELD_FOR_LOADED = 'access_for_loaded';

    private const FIELDS = [self::FIELD, self::FIELD_LOADED, self::FIELD_AFTER, self::FIELD_FOR, self::FIELD_AFTER_LOADED, self::FIELD_FOR_LOADED];

    private function __construct()
    {
    }

    /**
     * Speichern aus dem Editor samt Karte „Zugriff“. Ohne die Felder der Karte und ohne Änderung an ihr läuft nur `$save`.
     *
     * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
     * @param int $id 0 = neuer Inhalt
     * @param array<string, mixed> $post
     * @param \Closure(array<string, mixed>): array<string, mixed> $save speichert das Formular und prüft dabei das Bearbeitungsrecht
     * @param \Closure(): bool $mayEdit Bearbeitungsrecht am gespeicherten Inhalt
     * @return array<string, mixed> Antwort von `$save`
     */
    public static function save(string $type, int $id, array $post, int $userId, \Closure $save, \Closure $mayEdit): array
    {
        $chosen = array_key_exists(self::FIELD, $post) ? AccessSummary::parse($post[self::FIELD]) : false;
        $schedule = self::schedule($post);
        if ($schedule === false) {
            return ['success' => false, 'error' => AccessText::get('schedule.invalid', ['max' => AccessSchedule::MAX_DAYS])];
        }
        if ($id <= 0) {
            $chosen = $chosen === null ? false : $chosen;
            $refused = $chosen === false && !$schedule?->isSet() ? null : self::newRefusal($type, $post, $userId, $chosen, $schedule);

            return $refused ?? $save($post);
        }
        $loaded = AccessSummary::parse($post[self::FIELD_LOADED] ?? null);
        $loadedSchedule = self::schedule($post, true) ?: null;
        $form = array_diff_key($post, array_flip(self::FIELDS));
        // Was sich gegenüber dem geladenen Formular nicht geändert hat, bleibt, wie es gespeichert ist.
        $chosen = $loaded === false || $chosen === $loaded ? false : $chosen;
        $schedule = $schedule === null || $loadedSchedule === null || $schedule->equals($loadedSchedule) ? null : $schedule;
        if ($chosen === false && $schedule === null) {
            return $save($form);
        }
        $row = AccessChange::row($type, $id);
        if ($row === null || $row['status'] === ContentStatus::TRASH || !$mayEdit()) {
            return $save($form);
        }
        $current = $row['access_rule_id'] === null ? null : (int) $row['access_rule_id'];
        $currentSchedule = AccessSchedule::ofRow($row);
        $chosen = $current === $chosen ? false : $chosen;
        $schedule = $schedule?->equals($currentSchedule) ? null : $schedule;
        if ($chosen === false && $schedule === null) {
            return $save($form);
        }
        if (($chosen !== false && $current !== $loaded) || ($schedule !== null && !$currentSchedule->equals($loadedSchedule))) {
            return ['success' => false, 'error' => AccessText::get('card.conflict')];
        }
        $refused = AccessChange::assignRefusal($userId, $type, $row, $chosen, $schedule) ?? self::targetRefusal($type, $row, $chosen, $schedule);
        if ($refused !== null) {
            return $refused;
        }
        $note = AccessText::get('card.saved', ['rule' => AccessSummary::changeLabel($chosen, $schedule)]);
        if (!AccessChange::loosens($type, $row, AccessChange::changed($row, $chosen, $schedule))) {
            $assigned = AccessChange::assign($type, [$id], $chosen, $userId, $schedule);

            return $assigned['success'] ? self::withNote($save($form), $note) : $assigned;
        }
        $result = $save($form);
        if (empty($result['success'])) {
            return $result;
        }
        // Das Speichern kann Kategorie und Person geändert haben: am neuen Stand noch einmal prüfen.
        $assigned = AccessChange::assign($type, [$id], $chosen, $userId, $schedule);

        return $assigned['success']
            ? self::withNote($result, $note)
            : ['type' => 'warning'] + self::withNote($result, (string) $assigned['error']);
    }

    /**
     * Regel und Zeitangabe an einem eben angelegten Inhalt setzen, in der Transaktion des Anlegens.
     *
     * @param array<string, mixed> $post Formular
     * @throws AccessRefused wenn das Konto sie nicht setzen darf; nichts bleibt angelegt
     */
    public static function applyNew(string $type, int $id, array $post, int $userId): void
    {
        $chosen = array_key_exists(self::FIELD, $post) ? AccessSummary::parse($post[self::FIELD]) : null;
        $chosen = $chosen === null ? false : $chosen;
        $schedule = self::schedule($post) ?: null;
        $schedule = $schedule?->isSet() ? $schedule : null;
        if (($chosen === false && $schedule === null) || $id <= 0) {
            return;
        }
        $result = AccessChange::assign($type, [$id], $chosen, $userId, $schedule);
        if (!$result['success']) {
            throw new AccessRefused((string) $result['error']);
        }
    }

    /**
     * Was die Karte zeigt.
     *
     * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
     * @param int $id 0 = neuer Inhalt
     * @param array<string, mixed>|null $post abgelehnte Eingaben
     * @return array{state: string, source: string, lines: list<string>, hints: list<string>, options: array<array-key, string>, blocked: list<string>, selected: string, loaded: string, locked: string, teaser: array{title: string, excerpt: string, image: string, notice: string}|null, manage: bool, schedule: array{after: string, for: string, after_loaded: string, for_loaded: string, hint: string, example: string, note: string}|null}
     *     `schedule` ist null ohne die Spalten der Zeitangabe; `example` nennt die Wirkung für ein Mitglied seit heute
     */
    public static function card(string $type, int $id, int $userId, ?array $post = null): array
    {
        $card = ['state' => AccessText::get('option.public'), 'source' => '', 'lines' => [], 'hints' => [], 'options' => [], 'blocked' => [], 'selected' => '', 'loaded' => '', 'locked' => '', 'teaser' => null, 'manage' => AccessChange::canManagePage(), 'schedule' => null];
        if (!RuleFlags::hasAccessRules()) {
            $card['lines'][] = AccessText::get('card.no_rules');

            return $card;
        }
        $row = $id > 0 ? AccessChange::row($type, $id) : null;
        $row ??= ['author_id' => $userId, 'status' => ContentStatus::DRAFT, 'slug' => '', 'category_id' => 0, 'access_rule_id' => null];
        $origin = AccessChange::origin($type, $row);
        $rule = (int) $origin['rule'] > 0 ? AccessRuleRepository::getInstance()->find((int) $origin['rule']) : null;
        $name = AccessSummary::optionLabel((int) $origin['rule']);
        $card['source'] = $origin['source'];
        $card['state'] = match ($origin['source']) {
            'category' => AccessText::get('card.from_category', ['category' => $origin['category'], 'rule' => $name]),
            'type' => AccessText::get('card.from_type', ['rule' => $name]),
            'unavailable' => AccessText::get('card.unavailable'),
            default => $name,
        };
        if ($origin['source'] === 'exempt') {
            $card['locked'] = AccessText::get('error.exempt');

            return $card;
        }
        if ((int) $origin['rule'] > 0) {
            $card['lines'][] = $rule !== null ? AccessSummary::sentence($rule->conditions, $rule->valid) : AccessText::get('card.rule_gone');
            $private = $row['status'] === ContentStatus::PRIVATE;
            $card['lines'][] = AccessText::get($private ? 'card.private' : ($row['status'] === ContentStatus::PUBLISHED ? 'card.teaser' : 'card.teaser_later'));
            if (!$private && $id > 0) {
                $card['teaser'] = self::teaser($type, $id, (int) $origin['rule']);
                if ($card['teaser']['excerpt'] === '') {
                    $card['lines'][] = AccessText::get('card.no_excerpt');
                }
            }
        }
        $loaded = $row['access_rule_id'] === null ? '' : (string) (int) $row['access_rule_id'];
        if (!AccessRuleRepository::getInstance()->hasColumn($type)) {
            $card['locked'] = AccessText::get('error.column');

            return $card;
        }
        $card['options'] = AccessSummary::options(RightsSubject::hasCategories($type) ? AccessText::get('card.inherit') : AccessText::get('card.inherit_type'));
        if (!isset($card['options'][$loaded])) {
            $card['options'][$loaded] = AccessText::get('option.gone');
        }
        foreach (array_keys($card['options']) as $value) {
            $value = (string) $value;
            $refused = $value === $loaded ? null : AccessChange::assignRefusal($userId, $type, $row, $value === '' ? null : (int) $value);
            if ($refused !== null) {
                $card['blocked'][] = $value;
                $reason = (string) $refused['error'];
            }
        }
        $stages = ApprovalStages::isActive($type);
        if ($card['blocked'] !== []) {
            $card['hints'][] = $reason;
        }
        if ($stages) {
            $card['hints'][] = AccessText::get('card.stages');
        }
        if ($type === ContentWorkflow::TYPE_POST) {
            $card['hints'][] = AccessText::get('card.extra_categories');
        }
        $card['hints'][] = AccessText::get($id > 0 ? 'card.immediate' : 'card.immediate_new');
        $card['loaded'] = $loaded;
        $chosen = $post !== null && isset($post[self::FIELD]) && is_string($post[self::FIELD]) ? $post[self::FIELD] : $loaded;
        $card['selected'] = isset($card['options'][$chosen]) ? $chosen : $loaded;
        if (AccessRuleRepository::getInstance()->hasSchedule($type)) {
            $card['schedule'] = self::scheduleFields(AccessSchedule::ofRow($row), $rule, $post);
        }

        return $card;
    }

    /** @return array{title: string, excerpt: string, image: string, notice: string} */
    private static function teaser(string $type, int $id, int $ruleId): array
    {
        $db = Database::instance();
        $row = (array) $db->get_row('SELECT title, ' . ($type === ContentWorkflow::TYPE_PAGE ? "meta_description AS excerpt" : 'excerpt') . ", featured_image FROM {$db->getPrefix()}" . AccessRuleRepository::table($type) . ' WHERE id = ?', [$id]);

        return [
            'title' => (string) ($row['title'] ?? ''),
            'excerpt' => trim(\CMS\PlainText::stripTags((string) ($row['excerpt'] ?? ''))),
            'image' => (string) ($row['featured_image'] ?? ''),
            'notice' => trim(\CMS\PlainText::stripTags(ContentAccess::asGuest(static fn (): string => str_replace('</p>', ' </p>', AccessNotice::html([ContentAccess::KEY_STATE => AccessDecision::TEASER, ContentAccess::KEY_RULE => $ruleId], 'de'))))),
        ];
    }

    /**
     * Vor dem Anlegen, damit ein abgelehntes Formular seine Medien behält; verbindlich prüft applyNew().
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null
     */
    private static function newRefusal(string $type, array $post, int $userId, int|false $ruleId, ?AccessSchedule $schedule): ?array
    {
        $number = static fn (mixed $value): int => is_scalar($value) ? max(0, (int) $value) : 0;
        $category = $number($post['category_id'] ?? 0);
        if ($category === 0 && is_array($post['additional_category_ids'] ?? null)) {
            $category = $number(array_values($post['additional_category_ids'])[0] ?? 0);
        }
        $row = ['author_id' => $userId, 'category_id' => $category, 'slug' => is_string($post['slug'] ?? null) ? $post['slug'] : '', 'access_rule_id' => null];

        return AccessChange::assignRefusal($userId, $type, $row, $ruleId, $schedule) ?? self::targetRefusal($type, $row, $ruleId, $schedule);
    }

    /** @param array<string, mixed> $row @return array{success: false, error: string}|null */
    private static function targetRefusal(string $type, array $row, int|null|false $ruleId, ?AccessSchedule $schedule): ?array
    {
        $repository = AccessRuleRepository::getInstance();
        $error = match (true) {
            !$repository->hasColumn($type) => 'error.column',
            $schedule?->isSet() && !$repository->hasSchedule($type) => 'schedule.column',
            (int) $ruleId > 0 && $repository->find((int) $ruleId) === null => 'error.gone',
            $ruleId !== null && $type === ContentWorkflow::TYPE_PAGE && $repository->isExemptPage((int) ($row['id'] ?? 0), (string) $row['slug']) => 'error.exempt',
            default => null,
        };

        return $error === null ? null : ['success' => false, 'error' => AccessText::get($error)];
    }

    /**
     * Zeitangabe aus dem Formular.
     *
     * @param array<string, mixed> $post
     * @return AccessSchedule|false|null null: Die Felder fehlen; false: kein gültiger Wert
     */
    private static function schedule(array $post, bool $loaded = false): AccessSchedule|false|null
    {
        [$after, $for] = $loaded ? [self::FIELD_AFTER_LOADED, self::FIELD_FOR_LOADED] : [self::FIELD_AFTER, self::FIELD_FOR];

        return array_key_exists($after, $post) && array_key_exists($for, $post) ? AccessSchedule::parse($post[$after], $post[$for]) ?? false : null;
    }

    /**
     * @param array<string, mixed>|null $post abgelehnte Eingaben
     * @return array{after: string, for: string, after_loaded: string, for_loaded: string, hint: string, example: string, note: string}
     */
    private static function scheduleFields(AccessSchedule $stored, ?AccessRule $rule, ?array $post): array
    {
        $value = static fn (string $name, string $stored): string => is_string($post[$name] ?? null) ? mb_substr($post[$name], 0, 10) : $stored;
        $after = $stored->after > 0 ? (string) $stored->after : '';
        $for = (string) $stored->for;
        $works = $rule !== null && $rule->valid && $rule->hasBegin();

        return [
            'after' => $value(self::FIELD_AFTER, $after),
            'for' => $value(self::FIELD_FOR, $for),
            'after_loaded' => $after,
            'for_loaded' => $for,
            'hint' => AccessText::get('schedule.hint') . ' ' . AccessText::get('schedule.immediate'),
            'example' => $stored->isSet() && $works ? self::example($stored, date('Y-m-d')) : '',
            'note' => match (true) {
                $works => '',
                $rule !== null && $rule->valid => AccessText::get('schedule.only_roles'),
                default => $stored->isSet() ? AccessText::get('schedule.needs_rule') : '',
            },
        ];
    }

    /** „Mitglied seit 01.03.2026: frei ab 08.03.2026, frei bis 06.04.2026.“ @param string $since `Y-m-d` */
    public static function example(AccessSchedule $schedule, string $since): string
    {
        $term = new MembershipTerm(MembershipTerm::ACCOUNT, 0, $since . ' 00:00:00', null);

        return AccessText::get($schedule->for === null ? 'schedule.example' : 'schedule.example_until', [
            'since' => AccessSchedule::date($since),
            'from' => AccessSchedule::date((string) $term->dateOfDay($schedule->after)),
            'until' => $schedule->for === null ? '' : AccessSchedule::date((string) $term->dateOfDay($schedule->after + $schedule->for - 1)),
        ]);
    }

    /** @param array<string, mixed> $result @return array<string, mixed> */
    private static function withNote(array $result, string $note): array
    {
        $key = !empty($result['success']) ? 'message' : 'error';

        return [$key => trim((string) ($result[$key] ?? '') . ' ' . $note)] + $result;
    }
}
