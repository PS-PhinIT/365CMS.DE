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
        // 4.5.1: „Freigaben und Aufgaben“; welche Inhalte offenstehen, prüft die Seite selbst.
        'content-reviews' => 'content.review',
        // 4.5.1: Release-Pakete; das Recht am einzelnen Inhalt gilt zusätzlich.
        'content-releases' => 'content.releases',
        // 4.5.2: Eingang der Upload-Seite; zum Übernehmen gilt das Recht des Ziels zusätzlich.
        'upload-inbox' => 'uploads.inbox',
    ];

    /** 4.4.0 (V44-01): Seite der eigenen Inhaltstypen; welcher Typ offensteht, prüft die Seite selbst. */
    public const CONTENT_ENTRIES_PAGE = 'content-entries';
    public const AI_ASSIST_PAGE = 'ai-assist';
    /** 4.5.0: Editor-Schnittstelle; delegierte Rollen öffnen damit nur die Vorschau einer Arbeitsfassung. */
    public const EDITOR_API_PAGE = 'post-editor-api';
    public const ADMIN_UI_PAGE = 'admin-ui';
    /** 4.5.2: Upload-Seite; Einstellungen und Einladungen haben je ein eigenes Recht, eines davon öffnet die Seite. */
    public const UPLOAD_PAGE = 'upload-page';
    public const UPLOAD_PAGE_CAPABILITIES = ['uploads.settings', 'uploads.invite'];
    /** 4.5.1: Notizen im Editor eigener Inhaltstypen und auf der Arbeitsseite; das Recht am Inhalt prüft der Endpunkt. */
    public const NOTES_API_PAGE = 'content-notes-api';
    /** 4.5.4: Ansichten der Listen, die auch delegierte Rollen öffnen; das Recht an der Liste prüft der Endpunkt. */
    public const LIST_VIEWS_PAGE = 'list-views';
    /** 4.5.4: Prüfhilfe für Barrierefreiheit, Karte im Editor und Bericht; das Recht am Inhalt prüfen beide selbst. */
    public const ACCESSIBILITY_CHECK_PAGE = 'accessibility-check';
    public const ACCESSIBILITY_REPORT_PAGE = 'accessibility-report';
    /** Lesende Aktionen der Befehlspalette (4.5.0); sie liefern nur, was das Konto selbst öffnen darf. */
    public const COMMAND_ACTIONS = ['commands', 'command_search'];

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

        if ($page === self::EDITOR_API_PAGE) {
            return self::opensDraftPreview() && self::routerAllows(self::CONTENT_ENTRIES_PAGE);
        }

        if ($page === self::UPLOAD_PAGE) {
            return array_any(self::UPLOAD_PAGE_CAPABILITIES, static fn (string $capability): bool => Auth::instance()->hasCapability($capability));
        }

        if ($page === self::NOTES_API_PAGE) {
            return self::routerAllows('content-reviews') || self::routerAllows(self::CONTENT_ENTRIES_PAGE);
        }

        if ($page === self::LIST_VIEWS_PAGE) {
            return self::routerAllows('invoices') || self::routerAllows(self::CONTENT_ENTRIES_PAGE);
        }

        if ($page === self::ACCESSIBILITY_CHECK_PAGE) {
            return self::routerAllows(self::CONTENT_ENTRIES_PAGE);
        }

        if ($page === self::ACCESSIBILITY_REPORT_PAGE) {
            return self::routerAllows('reusable-blocks') || self::routerAllows(self::CONTENT_ENTRIES_PAGE);
        }

        // 4.4.6: Auch Seiten delegierter Rollen verlängern ihre Formular-Tokens, seit 4.5.0 laden sie die Befehlspalette; alles andere an
        // diesem Endpunkt bleibt Admins vorbehalten.
        if ($page === self::ADMIN_UI_PAGE) {
            return match ($_SERVER['REQUEST_METHOD'] ?? 'GET') {
                'POST' => Auth::instance()->isLoggedIn() && ($_POST['action'] ?? '') === 'renew_tokens',
                'GET' => in_array($_GET['action'] ?? '', self::COMMAND_ACTIONS, true) && self::hasDelegatedPage(),
                default => false,
            };
        }

        return isset(self::PAGES[$page]) && self::canAccess($page);
    }

    /** Schaltfläche „Vorschau“ im Editor eines Eintrags; das Recht am Eintrag prüft DraftEditor::preview(). */
    public static function opensDraftPreview(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'draft_preview' && ($_POST['content_type'] ?? '') === 'content_entry' && ($_POST['content_locale'] ?? '') === '';
    }

    /** Darf das Konto wenigstens eine delegierte Seite der Verwaltung öffnen? */
    public static function hasDelegatedPage(): bool
    {
        return array_any(array_keys(self::PAGES), self::routerAllows(...)) || self::routerAllows(self::UPLOAD_PAGE) || self::routerAllows(self::CONTENT_ENTRIES_PAGE);
    }
}
