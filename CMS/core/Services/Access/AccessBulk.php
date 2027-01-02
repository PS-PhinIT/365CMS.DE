<?php
/**
 * Sammelaktion „Zugriff setzen“ der Listen (4.6.1), ab 4.6.2 auch für die Zeitangabe: Nach der Auswahl der Inhalte folgt eine eigene
 * Seite mit der Wahl der Regel. Gesetzt wird erst dort, ohne Skript.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessBulk
{
    public const ACTION = 'set_access';

    /** Wert von AccessEditor::FIELD: Regel behalten, nur die Zeitangabe ändern (4.6.2) */
    public const KEEP = 'keep';

    /** Häkchen „Zeitangabe setzen“; ohne es bleibt die vorhandene (4.6.2) */
    public const FIELD_SCHEDULE = 'access_schedule_set';

    private function __construct()
    {
    }

    /** Ohne Regel gibt es nichts zu setzen; die Aktion fehlt dann in der Liste. */
    public static function isOffered(): bool
    {
        return RuleFlags::hasAccessRules() && AccessRuleRepository::getInstance()->all() !== [];
    }

    /**
     * Seite mit der Wahl der Regel, als Antwort auf die Sammelaktion.
     *
     * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
     * @param list<int> $ids gewählte Inhalte; was das Konto damit darf, prüft das Setzen
     * @param array{action: string, active_page: string, fields: array<string, string>, cancel: string} $form Ziel, Menüpunkt, versteckte Felder und Rückweg
     * @return array<string, mixed>
     */
    public static function choose(string $type, array $ids, array $form): array
    {
        $names = [];
        foreach (AccessRuleRepository::getInstance()->all() as $id => $rule) {
            $names[(string) $id] = ['label' => $rule->name, 'hint' => AccessSummary::sentence($rule->conditions, $rule->valid)];
        }

        return [
            'success' => true,
            'type' => 'info',
            'message' => AccessText::get(count($ids) === 1 ? 'bulk.selected_one' : 'bulk.selected', ['count' => count($ids)]),
            'render_inline' => true,
            'runtime_context' => [
                'section' => 'access',
                'view_file' => ABSPATH . 'admin/views/access/assign.php',
                'page_title' => AccessText::get('bulk.title'),
                'active_page' => $form['active_page'],
                'page_assets' => [],
                'data' => $form + [
                    'ids' => $ids,
                    'schedule' => AccessRuleRepository::getInstance()->hasSchedule($type),
                    'choices' => (AccessRuleRepository::getInstance()->hasSchedule($type) ? [self::KEEP => ['label' => AccessText::get('bulk.keep'), 'hint' => AccessText::get('bulk.keep_hint')]] : []) + [
                        '' => ['label' => AccessText::get(RightsSubject::hasCategories($type) ? 'card.inherit' : 'card.inherit_type'), 'hint' => ''],
                        '0' => ['label' => AccessText::get('option.public'), 'hint' => AccessText::get('bulk.public_hint')],
                    ] + $names,
                ],
            ],
        ];
    }

    /**
     * Gewählte Regel und Zeitangabe setzen.
     *
     * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
     * @param list<int> $ids Inhalte, die das Konto bearbeiten darf
     * @param array<string, mixed> $post Formular der Seite aus choose()
     * @return array{success: bool, type?: string, message?: string, error?: string, changed?: int}
     */
    public static function apply(string $type, array $ids, array $post, int $userId): array
    {
        $rule = AccessSummary::parse($post[AccessEditor::FIELD] ?? null);
        $keep = ($post[AccessEditor::FIELD] ?? null) === self::KEEP;
        if ($rule === false && !$keep) {
            return ['success' => false, 'error' => AccessText::get('bulk.choose')];
        }
        $schedule = null;
        $days = [$post[AccessEditor::FIELD_AFTER] ?? '', $post[AccessEditor::FIELD_FOR] ?? ''];
        // Auch ausgefüllte Felder ohne Häkchen sind gewollt; das Häkchen mit leeren Feldern entfernt die Zeitangabe.
        if (!empty($post[self::FIELD_SCHEDULE]) || array_any($days, static fn (mixed $value): bool => $value !== '')) {
            $schedule = AccessSchedule::parse(...$days);
            if ($schedule === null) {
                return ['success' => false, 'error' => AccessText::get('schedule.invalid', ['max' => AccessSchedule::MAX_DAYS])];
            }
        }
        if ($keep && $schedule === null) {
            return ['success' => false, 'error' => AccessText::get('bulk.choose_schedule')];
        }

        return AccessChange::assignMany($type, $ids, $rule, $userId, $schedule);
    }
}
