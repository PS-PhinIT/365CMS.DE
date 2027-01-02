<?php
declare(strict_types=1);

/**
 * Mitgliedschaft und Testphase für Themes und Plugins (4.6.2). Ob jemand einen Inhalt lesen darf, beantwortet weiter
 * `cms_content_access()`; diese Funktionen sind für die Anzeige. Beschreibung: DOC/core/CONTENT-ACCESS.md.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('cms_memberships')) {
/**
 * Pakete und Gruppen eines Kontos mit Beginn, Ende und Zustand, auch pausierte; `grantsAccess()` sagt, ob ein Eintrag Zugang gibt.
 * Eine Abfrage je Konto und Anfrage, für Gäste keine.
 *
 * @param int $userId 0 = angemeldete Person
 * @return list<\CMS\Services\Access\MembershipTerm>
 */
function cms_memberships(int $userId = 0): array {
    return \CMS\Services\Access\Membership::forUser($userId > 0 ? $userId : (int) (\CMS\Auth::instance()->currentUser()->id ?? 0));
}
}

if (!function_exists('cms_trial_offer')) {
/**
 * Testphase eines Pakets für eine Preistabelle oder null, wenn das Paket keine anbietet (dann ohne Abfrage). Beginnen kann sie nur die
 * Person selbst auf der Bestellseite (`url`).
 *
 * `reason` ist '' (darf testen), `login` (Gast) oder ein Grund aus `CMS\Services\Access\TrialService`, etwa `used` oder `unverified`.
 *
 * @param array<string,mixed>|object $plan Zeile aus `subscription_plans`
 * @param int $userId 0 = angemeldete Person
 * @return array{days: int, ends_at: string, allowed: bool, reason: string, url: string}|null `ends_at` bei Beginn heute, `Y-m-d H:i:s`
 */
function cms_trial_offer(array|object $plan, int $userId = 0): ?array {
    $trials = \CMS\Services\Access\TrialService::getInstance();
    $days = $trials->days($plan);
    $planId = (int) (((array) $plan)['id'] ?? 0);
    if ($days === 0 || $planId <= 0) {
        return null;
    }
    $userId = $userId > 0 ? $userId : (int) (\CMS\Auth::instance()->currentUser()->id ?? 0);
    $modules = \CMS\Services\CoreModuleService::getInstance();
    $reason = match (true) {
        !$modules->isModuleEnabled('subscriptions') || !$modules->isModuleEnabled('subscription_ordering') => \CMS\Services\Access\TrialService::UNAVAILABLE,
        $userId === 0 => 'login',
        default => $trials->check($userId, [$plan])[$planId] ?? \CMS\Services\Access\TrialService::UNAVAILABLE,
    };

    return ['days' => $days, 'ends_at' => $trials->endOf($days), 'allowed' => $reason === '', 'reason' => $reason, 'url' => '/order?plan=' . $planId];
}
}
