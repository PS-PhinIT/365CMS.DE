<?php
/**
 * KI-Funktionen für Rollen ohne Admin-Status (4.4.3, F8-8).
 *
 * Ein Recht `use_ai_*` allein genügt nicht: Standardrollen besitzen es seit Langem, ohne dass es wirkte. Offen ist eine Funktion
 * erst, wenn der Admin für die Rolle ein Kontingent gesetzt hat (`ai.quotas` → `roles`). Es gilt je Konto der Rolle und ersetzt das
 * allgemeine Tageskontingent. Die Rolle „admin“ braucht keines.
 */

declare(strict_types=1);

namespace CMS\Services\AI;

use CMS\Auth;
use CMS\Database;
use CMS\Services\CoreModuleService;

if (!defined('ABSPATH')) {
    exit;
}

final class AiRoleAccess
{
    /** Aufgabe => [Recht, Funktion des Anbieters] */
    public const TASKS = [
        'summary' => ['use_ai_summary', 'content_summary'],
        'rewrite' => ['use_ai_rewrite', 'content_rewrite'],
        'translate' => ['use_ai_translation', 'translation'],
    ];
    public const REQUESTS_MAX = 5000;
    public const CHARS_MIN = 500;
    public const CHARS_MAX = 2000000;

    /**
     * Kontingente je Rolle aus gespeicherten oder eingegebenen Werten. Ohne Anfragen (leer oder 0) hat eine Rolle keines.
     *
     * @return array<string, array{requests: int, chars: int}>
     */
    public static function normalizeRoles(mixed $roles): array
    {
        $result = [];
        foreach (is_array($roles) ? $roles : [] as $role => $limits) {
            $requests = is_array($limits) && is_numeric($limits['requests'] ?? null) ? (int) $limits['requests'] : 0;
            if (!is_string($role) || $role === 'admin' || preg_match('/^[a-z0-9_-]{1,50}\z/', $role) !== 1 || $requests < 1) {
                continue;
            }
            $chars = is_numeric($limits['chars'] ?? null) ? (int) $limits['chars'] : 0;
            $result[$role] = [
                'requests' => min(self::REQUESTS_MAX, $requests),
                'chars' => max(self::CHARS_MIN, min(self::CHARS_MAX, $chars > 0 ? $chars : 20000)),
            ];
        }
        ksort($result);

        return $result;
    }

    /** Darf das angemeldete Konto die Aufgabe nutzen? Ob ein Anbieter bereitsteht, sagt {@see tasks()}. */
    public static function allows(string $task): bool
    {
        $auth = Auth::instance();
        if (!isset(self::TASKS[$task]) || !$auth->isLoggedIn() || !CoreModuleService::getInstance()->isModuleEnabled('ai_services')) {
            return false;
        }

        return $auth->isAdmin() || ($auth->hasCapability(self::TASKS[$task][0])
            && isset(self::normalizeRoles(AiSettingsService::getInstance()->getQuotas()['roles'] ?? [])[(string) ($auth->getCurrentUser()->role ?? '')]));
    }

    /**
     * Aufgaben, die das angemeldete Konto jetzt nutzen kann: erlaubt, eingeschaltet und der aktive Anbieter ist dafür bereit.
     *
     * @return list<string>
     */
    public static function tasks(): array
    {
        $allowed = array_filter(array_keys(self::TASKS), self::allows(...));
        if ($allowed === []) {
            return [];
        }
        $configuration = AiSettingsService::getInstance()->getConfiguration();
        $active = (string) ($configuration['providers']['active_provider_id'] ?? '');
        $provider = array_find((array) ($configuration['providers']['entries'] ?? []), static fn (mixed $entry): bool => is_array($entry) && ($entry['id'] ?? '') === $active);

        return array_values(array_filter($allowed, static fn (string $task): bool => !empty($configuration['features']['ai_services_enabled'])
            && ($task !== 'translate' || !empty($configuration['features']['ai_editorjs_enabled']))
            && !empty($provider['readiness'][self::TASKS[$task][1]]['ready'])));
    }

    /**
     * Tageskontingent des Kontos: Werte der Rolle statt der allgemeinen, sofern gesetzt.
     *
     * @param array<string, mixed> $quotas
     * @return array<string, mixed>
     */
    public static function applyTo(array $quotas, int $userId): array
    {
        $roles = self::normalizeRoles($quotas['roles'] ?? []);
        if ($roles === [] || $userId <= 0) {
            return $quotas;
        }
        $db = Database::instance();
        $limits = $roles[(string) $db->get_var("SELECT role FROM {$db->getPrefix()}users WHERE id = ? LIMIT 1", [$userId])] ?? null;

        return $limits === null ? $quotas : array_replace($quotas, ['daily_requests_per_user' => $limits['requests'], 'daily_chars_per_user' => $limits['chars']]);
    }
}
