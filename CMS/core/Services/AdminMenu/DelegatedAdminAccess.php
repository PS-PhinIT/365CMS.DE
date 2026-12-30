<?php
/**
 * Release-Prüfung 4.1.0 (SEC-410-26): Admin-Seiten, die sich über ihre eigene Capability an Rollen ohne
 * Admin-Status delegieren lassen. Alle übrigen Admin-Seiten verlangen weiter die Rolle „admin“.
 *
 * Bewusst klein gehalten: nur die Seiten der 4.1.0-Funktionen, deren Capability genau diesen Bereich abgrenzt.
 * Systemweite Bereiche (Backups, Einstellungen, Benutzer, Plugins, Updates) bleiben Admins vorbehalten.
 */

declare(strict_types=1);

namespace CMS\Services\AdminMenu;

use CMS\Auth;
use CMS\Services\AI\AiRoleAccess;
use CMS\Services\Content\Types\ContentTypeRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class DelegatedAdminAccess
{
    /** @var array<string, string> Seiten-Slug => Capability */
    public const PAGES = [
        'payments' => 'payments.manage',
        'invoices' => 'invoices.view',
        'reusable-blocks' => 'blocks.reusable',
        'webhooks' => 'webhooks.manage',
        'api-integrations' => 'api.manage',
    ];

    /** 4.4.0 (V44-01): Seite der eigenen Inhaltstypen; welcher Typ offensteht, prüft die Seite selbst. */
    public const CONTENT_ENTRIES_PAGE = 'content-entries';
    public const AI_ASSIST_PAGE = 'ai-assist';
    public const ADMIN_UI_PAGE = 'admin-ui';

    public static function capabilityFor(string $page): ?string
    {
        return self::PAGES[$page] ?? null;
    }

    /** Darf das aktuelle Konto die Seite öffnen: Admin mit Capability oder delegierte Rolle mit Capability. */
    public static function canAccess(string $page, ?string $capability = null): bool
    {
        $auth = Auth::instance();
        $capability ??= self::capabilityFor($page);
        if ($capability === null || !$auth->isLoggedIn() || !$auth->hasCapability($capability)) {
            return false;
        }

        return $auth->isAdmin() || isset(self::PAGES[$page]);
    }

    /** Nur der Router: delegierte Seite und Capability vorhanden (die Seite prüft danach selbst). */
    public static function routerAllows(string $page): bool
    {
        if ($page === self::CONTENT_ENTRIES_PAGE) {
            foreach (Auth::instance()->isLoggedIn() ? ContentTypeRepository::getInstance()->all() : [] as $type) {
                if (Auth::instance()->hasCapability($type->manageCapability()) || Auth::instance()->hasCapability($type->editCapability())) {
                    return true;
                }
            }

            return false;
        }

        // 4.4.3 (F8-8): KI-Hilfe im Editor eigener Inhaltstypen; Typ und Aufgabe prüft der Endpunkt.
        if ($page === self::AI_ASSIST_PAGE) {
            return array_any(array_keys(AiRoleAccess::TASKS), AiRoleAccess::allows(...)) && self::routerAllows(self::CONTENT_ENTRIES_PAGE);
        }

        // 4.4.6: Auch Seiten delegierter Rollen verlängern ihre Formular-Tokens; alles andere an diesem Endpunkt bleibt Admins vorbehalten.
        if ($page === self::ADMIN_UI_PAGE) {
            return Auth::instance()->isLoggedIn() && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'renew_tokens';
        }

        return isset(self::PAGES[$page]) && self::canAccess($page);
    }
}
