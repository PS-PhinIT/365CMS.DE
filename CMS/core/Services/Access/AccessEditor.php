<?php
/**
 * Karte „Zugriff“ in den Editoren von Beitrag, Seite und Eintrag (4.6.1).
 *
 * Die Regel gilt sofort und gehört nicht zur Arbeitsfassung. Das Formular schickt die gewählte Angabe und die, mit der es geladen wurde;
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
        if ($id <= 0) {
            $refused = $chosen === null || $chosen === false ? null : self::newRefusal($type, $post, $userId, $chosen);

            return $refused ?? $save($post);
        }
        $loaded = AccessSummary::parse($post[self::FIELD_LOADED] ?? null);
        $form = array_diff_key($post, [self::FIELD => 1, self::FIELD_LOADED => 1]);
        if ($chosen === false || $loaded === false || $chosen === $loaded) {
            return $save($form);
        }
        $row = AccessChange::row($type, $id);
        if ($row === null || $row['status'] === ContentStatus::TRASH || !$mayEdit()) {
            return $save($form);
        }
        $current = $row['access_rule_id'] === null ? null : (int) $row['access_rule_id'];
        if ($current === $chosen) {
            return $save($form);
        }
        if ($current !== $loaded) {
            return ['success' => false, 'error' => AccessText::get('card.conflict')];
        }
        $refused = AccessChange::assignRefusal($userId, $type, $row, $chosen) ?? self::targetRefusal($type, $row, $chosen);
        if ($refused !== null) {
            return $refused;
        }
        if (!self::opens($type, $row, $chosen)) {
            $assigned = AccessRuleRepository::getInstance()->assign($type, [$id], $chosen, $userId);

            return $assigned['success'] ? self::withNote($save($form), AccessText::get('card.saved', ['rule' => AccessSummary::optionLabel($chosen)])) : $assigned;
        }
        $result = $save($form);
        if (empty($result['success'])) {
            return $result;
        }
        // Das Speichern kann Kategorie und Person geändert haben: am neuen Stand noch einmal prüfen.
        $row = AccessChange::row($type, $id) ?? $row;
        $assigned = AccessChange::assignRefusal($userId, $type, $row, $chosen) ?? AccessRuleRepository::getInstance()->assign($type, [$id], $chosen, $userId);

        return $assigned['success']
            ? self::withNote($result, AccessText::get('card.saved', ['rule' => AccessSummary::optionLabel($chosen)]))
            : ['type' => 'warning'] + self::withNote($result, (string) $assigned['error']);
    }

    /**
     * Regel an einem eben angelegten Inhalt setzen, in der Transaktion des Anlegens.
     *
     * @param array<string, mixed> $post Formular
     * @throws AccessRefused wenn das Konto sie nicht setzen darf; nichts bleibt angelegt
     */
    public static function applyNew(string $type, int $id, array $post, int $userId): void
    {
        $chosen = array_key_exists(self::FIELD, $post) ? AccessSummary::parse($post[self::FIELD]) : null;
        if ($chosen === null || $chosen === false || $id <= 0) {
            return;
        }
        $row = AccessChange::row($type, $id);
        $refused = $row === null ? null : AccessChange::assignRefusal($userId, $type, $row, $chosen);
        $result = $refused ?? AccessRuleRepository::getInstance()->assign($type, [$id], $chosen, $userId);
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
     * @return array{state: string, source: string, lines: list<string>, hints: list<string>, options: array<array-key, string>, blocked: list<string>, selected: string, loaded: string, locked: string, teaser: array{title: string, excerpt: string, image: string, notice: string}|null, manage: bool}
     */
    public static function card(string $type, int $id, int $userId, ?array $post = null): array
    {
        $card = ['state' => AccessText::get('option.public'), 'source' => '', 'lines' => [], 'hints' => [], 'options' => [], 'blocked' => [], 'selected' => '', 'loaded' => '', 'locked' => '', 'teaser' => null, 'manage' => AccessChange::canManagePage()];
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
            if ($value !== $loaded && AccessChange::assignRefusal($userId, $type, $row, $value === '' ? null : (int) $value) !== null) {
                $card['blocked'][] = $value;
            }
        }
        $stages = ApprovalStages::isActive($type);
        if ($card['blocked'] !== []) {
            $card['hints'][] = AccessText::get($stages ? 'refused.rule_stages' : 'refused.rule');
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
    private static function newRefusal(string $type, array $post, int $userId, int $ruleId): ?array
    {
        $number = static fn (mixed $value): int => is_scalar($value) ? max(0, (int) $value) : 0;
        $category = $number($post['category_id'] ?? 0);
        if ($category === 0 && is_array($post['additional_category_ids'] ?? null)) {
            $category = $number(array_values($post['additional_category_ids'])[0] ?? 0);
        }
        $row = ['author_id' => $userId, 'category_id' => $category, 'slug' => is_string($post['slug'] ?? null) ? $post['slug'] : '', 'access_rule_id' => null];

        return AccessChange::assignRefusal($userId, $type, $row, $ruleId) ?? self::targetRefusal($type, $row, $ruleId);
    }

    /** @param array<string, mixed> $row @return array{success: false, error: string}|null */
    private static function targetRefusal(string $type, array $row, ?int $ruleId): ?array
    {
        $repository = AccessRuleRepository::getInstance();
        $error = match (true) {
            !$repository->hasColumn($type) => 'error.column',
            (int) $ruleId > 0 && $repository->find((int) $ruleId) === null => 'error.gone',
            $ruleId !== null && $type === ContentWorkflow::TYPE_PAGE && $repository->isExemptPage((int) ($row['id'] ?? 0), (string) $row['slug']) => 'error.exempt',
            default => null,
        };

        return $error === null ? null : ['success' => false, 'error' => AccessText::get($error)];
    }

    /** @param array<string, mixed> $row */
    private static function opens(string $type, array $row, ?int $ruleId): bool
    {
        return ContentAccess::isLoosening(AccessChange::origin($type, $row)['rule'], AccessChange::origin($type, ['access_rule_id' => $ruleId] + $row)['rule']);
    }

    /** @param array<string, mixed> $result @return array<string, mixed> */
    private static function withNote(array $result, string $note): array
    {
        $key = !empty($result['success']) ? 'message' : 'error';

        return [$key => trim((string) ($result[$key] ?? '') . ' ' . $note)] + $result;
    }
}
