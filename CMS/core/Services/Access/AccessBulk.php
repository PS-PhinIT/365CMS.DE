<?php
/**
 * Sammelaktion „Zugriff setzen“ der Listen (4.6.1): Nach der Auswahl der Inhalte folgt eine eigene Seite mit der Wahl der Regel und der
 * Zahl der Inhalte, die damit für mehr Personen lesbar werden. Gesetzt wird erst dort, ohne Skript.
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
                    'choices' => [
                        '' => ['label' => AccessText::get(RightsSubject::hasCategories($type) ? 'card.inherit' : 'card.inherit_type'), 'hint' => ''],
                        '0' => ['label' => AccessText::get('option.public'), 'hint' => AccessText::get('bulk.public_hint')],
                    ] + $names,
                ],
            ],
        ];
    }
}
