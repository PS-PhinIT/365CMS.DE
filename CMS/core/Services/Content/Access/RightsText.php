<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Translation\LocaleRegistry;

if (!defined('ABSPATH')) {
    exit;
}

/** Texte der Bereichsregeln aus der Sprachdatei, Abschnitt `content_rights` (4.6.1). */
final class RightsText
{
    private function __construct()
    {
    }

    /** @param array<string, string|int> $values Platzhalter `{name}` => Wert */
    public static function get(string $key, array $values = []): string
    {
        $text = (string) __('content_rights.' . $key);

        return strtr($text, array_combine(array_map(static fn (string $name): string => '{' . $name . '}', array_keys($values)), array_map(strval(...), $values)));
    }

    /** Rolle, wie die Rollenverwaltung sie nennt. */
    public static function role(string $role): string
    {
        return ['admin' => 'Administrator', 'editor' => 'Editor', 'author' => 'Autor', 'member' => 'Mitglied', 'moderator' => 'Moderator'][$role]
            ?? ucwords(str_replace(['-', '_'], ' ', $role));
    }

    public static function action(string $action): string
    {
        return in_array($action, ContentRights::ACTIONS, true) ? self::get('action.' . $action) : $action;
    }

    /** Name einer Feldgruppe; bei `custom:<slug>` mit dem Kürzel der Gruppe. */
    public static function fieldGroup(string $group): string
    {
        [$name, $slug] = explode(':', $group, 2) + [1 => ''];

        return (in_array($name, ContentRights::FIELD_GROUPS, true) ? self::get('field.' . $name) : $name) . ($slug !== '' ? ' (' . $slug . ')' : '');
    }

    public static function reason(RightsDecision $decision): string
    {
        $params = $decision->params;
        $repository = static fn (): ContentRuleRepository => ContentRuleRepository::getInstance();
        $category = static fn (int $id): string => $repository()->categoryName($id) ?: '#' . $id;

        return self::get('reason.' . $decision->reason, [
            'capability' => (string) ($params['capability'] ?? ''),
            'category' => isset($params['category_id']) ? $category((int) $params['category_id']) : '',
            'areas' => ($params['areas'] ?? []) === [] ? self::get('areas_none') : implode(', ', array_map($category, $params['areas'])),
            'rule' => (string) ($params['rule'] ?? ''),
            'action' => self::action((string) ($params['action'] ?? '')),
            'locales' => implode(', ', array_map(LocaleRegistry::label(...), $params['locales'] ?? [])) ?: '–',
            'field' => self::fieldGroup((string) ($params['field'] ?? '')),
            'type' => isset($params['type']) ? ContentWorkflow::typeLabel((string) $params['type']) : '',
            'detail' => (string) ($params['detail'] ?? ''),
        ]);
    }
}
