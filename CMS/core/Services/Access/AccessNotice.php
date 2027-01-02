<?php
declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Routing\ContentVisibility;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\CoreModuleService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Hinweis an der Stelle des gesperrten Textes (4.6.1): Text der Regel, ersatzweise ein allgemeiner Satz, dazu „Anmelden“ für Gäste und der
 * Knopf der Regel. Ist der Inhalt für ein Mitglied noch nicht oder nicht mehr frei (4.6.2), steht dort nur das Datum: Kaufen hilft ihm nicht.
 * Nur für die Einzelansicht; SEO, Feed und API verwenden ihn nicht. Listen zeigen das Kennzeichen aus badge().
 */
final class AccessNotice
{
    public const CSS_CLASS = 'cms-access-notice';
    public const BADGE_CLASS = 'cms-access-badge';
    /** Übersicht der Pakete für Angemeldete, wenn die Regel kein eigenes Ziel nennt. */
    private const PLANS_PATH = '/member/subscription';
    /** Schloss ohne eigene Bedeutung, der Text steht daneben. Maße im Element, damit es auch ohne Stylesheet klein bleibt. */
    private const LOCK = '<svg class="%s" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>';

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
        $date = self::dated($row, 'notice', $locale);
        if ($date !== '') {
            return '<div class="' . self::CSS_CLASS . '" role="note">' . sprintf(self::LOCK, self::CSS_CLASS . '__icon') . '<p>' . self::escape($date) . '</p></div>';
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
        $plans = $rule !== null && self::needsPlan($rule);
        $target = $rule !== null && $rule->buttonUrl !== '' ? $rule->buttonUrl : (!$guest && $plans && self::hasPlansPage() ? self::PLANS_PATH : '');
        if ($target !== '') {
            $links[] = self::link($target, AccessText::get($plans ? 'notice.plans' : 'notice.more', locale: $locale), $links !== []);
        }

        return '<div class="' . self::CSS_CLASS . '" role="note">' . sprintf(self::LOCK, self::CSS_CLASS . '__icon') . $html . ($links !== [] ? '<p class="' . self::CSS_CLASS . '__actions">' . implode(' ', $links) . '</p>' : '') . '</div>';
    }

    /**
     * Kennzeichen „Für Mitglieder“, „Ab {Datum}“ oder „Nicht mehr frei“ mit Schloss für Karten und Listen; leer, wenn die Person alles lesen darf.
     *
     * @param array<string, mixed>|object $row Zeile aus ContentAccess::redactRows()
     */
    public static function badge(array|object $row, string $locale): string
    {
        $row = is_object($row) ? get_object_vars($row) : $row;

        return ($row[ContentAccess::KEY_STATE] ?? AccessDecision::FULL) === AccessDecision::FULL
            ? ''
            : '<span class="' . self::BADGE_CLASS . '">' . sprintf(self::LOCK, self::BADGE_CLASS . '__icon') . self::escape(self::dated($row, 'badge', $locale) ?: AccessText::get('badge', locale: $locale)) . '</span>';
    }

    /**
     * Satz zur Zeitangabe; leer, wenn der Inhalt aus einem anderen Grund gesperrt ist.
     *
     * @param array<string, mixed> $row
     * @param string $place `notice` oder `badge`
     */
    private static function dated(array $row, string $place, string $locale): string
    {
        $date = (string) ($row[ContentAccess::KEY_OPENS] ?? '');

        return match ($row[ContentAccess::KEY_REASON] ?? '') {
            AccessDecision::SCHEDULED => AccessText::get($place . ($date === '' ? '_undated' : '_scheduled'), ['date' => AccessSchedule::date($date, locale: $locale)], $locale),
            // Der letzte offene Tag, nicht der erste gesperrte.
            AccessDecision::EXPIRED => AccessText::get($place . '_expired', ['date' => AccessSchedule::date((string) ($row[ContentAccess::KEY_CLOSES] ?? ''), -1, $locale)], $locale),
            default => '',
        };
    }

    /** Stylesheet für Hinweis und Kennzeichen im `<head>`, nur auf Websites mit Zugriffsregeln. Themes überschreiben es in ihrer eigenen Datei. */
    public static function printStyles(): void
    {
        if (RuleFlags::hasAccessRules()) {
            echo '<link rel="stylesheet" href="' . self::escape(cms_asset_url('css/content-access.css')) . '">' . "\n";
        }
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

    /** Zeigt der Mitgliederbereich die Pakete? */
    private static function hasPlansPage(): bool
    {
        try {
            return CoreModuleService::getInstance()->isModuleEnabled('subscription_member_area');
        } catch (\Throwable) {
            return false;
        }
    }

    private static function link(string $url, string $label, bool $secondary = false): string
    {
        // Eine Website im Unterverzeichnis: Pfade gelten ab der Startseite.
        $base = rtrim((string) parse_url((string) SITE_URL, PHP_URL_PATH), '/');
        if ($base !== '' && str_starts_with($url, '/') && !str_starts_with($url, '//') && $url !== $base && !str_starts_with($url, $base . '/')) {
            $url = $base . $url;
        }
        $class = self::CSS_CLASS . '__button';

        return '<a class="' . $class . ($secondary ? ' ' . $class . '--secondary' : '') . '" href="' . self::escape($url) . '">' . self::escape($label) . '</a>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
