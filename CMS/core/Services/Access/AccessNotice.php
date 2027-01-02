<?php
declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Routing\ContentVisibility;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Hinweis an der Stelle des gesperrten Textes (4.6.1): Text der Regel, ersatzweise ein allgemeiner Satz, dazu „Anmelden“ für Gäste und der
 * Knopf der Regel. Nur für die Einzelansicht; Listen, SEO, Feed und API verwenden ihn nicht.
 */
final class AccessNotice
{
    public const CSS_CLASS = 'cms-access-notice';

    private function __construct()
    {
    }

    /** @param array<string, mixed>|object $row Zeile aus ContentAccess::redact() */
    public static function html(array|object $row, string $locale): string
    {
        $row = is_object($row) ? get_object_vars($row) : $row;
        if (($row[ContentAccess::KEY_STATE] ?? AccessDecision::FULL) !== AccessDecision::TEASER) {
            return '';
        }
        $rule = AccessRuleRepository::getInstance()->find((int) ($row[ContentAccess::KEY_RULE] ?? 0));
        $guest = ContentAccess::isGuest();
        $text = $rule !== null && trim($rule->notice($locale)) !== '' ? $rule->notice($locale) : self::standard($rule, $locale);
        $html = '';
        foreach (preg_split('/\n\s*\n/', trim($text)) ?: [] as $paragraph) {
            $html .= '<p>' . nl2br(self::escape(trim($paragraph)), false) . '</p>';
        }
        $links = [];
        if ($guest) {
            $links[] = self::link(ContentVisibility::loginRedirectPath($locale), AccessText::get('notice.login', locale: $locale));
        }
        if ($rule !== null && $rule->buttonUrl !== '') {
            $links[] = self::link($rule->buttonUrl, AccessText::get(self::needsPlan($rule) ? 'notice.plans' : 'notice.more', locale: $locale));
        }

        return '<div class="' . self::CSS_CLASS . '" role="note">' . $html . ($links !== [] ? '<p class="' . self::CSS_CLASS . '__actions">' . implode(' ', $links) . '</p>' : '') . '</div>';
    }

    private static function standard(?AccessRule $rule, string $locale): string
    {
        $conditions = $rule !== null && $rule->valid ? $rule->conditions : [];
        if (count($conditions) === 1 && $conditions[0]['kind'] === AccessRule::PLAN && $conditions[0]['value'] !== AccessRule::ANY_PLAN) {
            try {
                $db = Database::instance();
                $name = trim((string) $db->get_var("SELECT name FROM {$db->getPrefix()}subscription_plans WHERE id = ?", [(int) $conditions[0]['value']]));
                if ($name !== '') {
                    return AccessText::get('notice.plan', ['name' => $name], $locale);
                }
            } catch (\Throwable) {
            }
        }

        return AccessText::get(array_any($conditions, static fn (array $condition): bool => $condition['kind'] === AccessRule::LOGGED_IN) ? 'notice.members' : 'notice.locked', locale: $locale);
    }

    private static function needsPlan(AccessRule $rule): bool
    {
        return array_any($rule->conditions, static fn (array $condition): bool => $condition['kind'] === AccessRule::PLAN);
    }

    private static function link(string $url, string $label): string
    {
        return '<a class="' . self::CSS_CLASS . '__button" href="' . self::escape($url) . '">' . self::escape($label) . '</a>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
