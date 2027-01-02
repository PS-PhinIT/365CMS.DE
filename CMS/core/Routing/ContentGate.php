<?php
declare(strict_types=1);

namespace CMS\Routing;

use CMS\Services\Access\AccessDecision;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\Publication;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Einzelansicht von Beitrag, Seite und eigenem Eintrag (4.6.1, K461-29): zuerst Status und Termin ({@see ContentVisibility}), danach die
 * Zugriffsregel ({@see ContentAccess}). Gefragt wird vor jeder Umleitung, denn schon die richtige Adresse verrät den Inhalt.
 *
 * Ein Teaser bleibt `PUBLIC` bzw. `MEMBER`; den Text nimmt danach `ContentAccess::redact()` heraus. Ohne Zugriffsregeln ist das Ergebnis
 * das von `ContentVisibility::decide()`, ohne Abfrage.
 */
final class ContentGate
{
    /** Angemeldet, aber ohne Leserecht an einem verborgenen Inhalt: 403 ohne Titel, {@see \CMS\Router::renderAccessDenied()} */
    public const FORBIDDEN = 'forbidden';

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed>|object $row Zeile aus `posts`, `pages` oder `content_entries`
     * @param string $capability Recht für die Vorschau unveröffentlichter Inhalte
     * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
     * @return string Konstante aus ContentVisibility oder FORBIDDEN
     */
    public static function decide(array|object $row, string $capability, string $type): string
    {
        $visibility = ContentVisibility::decide($row, $capability);
        if ($visibility === ContentVisibility::DENY || $visibility === ContentVisibility::PREVIEW) {
            return $visibility;
        }
        $access = ContentAccess::decide($row, $type);
        if ($access->reason === AccessDecision::NO_RULES || $access->reason === AccessDecision::NO_RULE) {
            return $visibility;
        }
        // „Privat“ mit Regel ist für Berechtigte veröffentlicht. Dann zählt auch der Termin, außer für Autor und Redaktion.
        if ($visibility !== ContentVisibility::PUBLIC && !in_array($access->reason, [AccessDecision::ADMIN, AccessDecision::AUTHOR, AccessDecision::EDITOR], true)
            && !Publication::isReached((string) (is_array($row) ? ($row['published_at'] ?? '') : ($row->published_at ?? '')))) {
            return $visibility === ContentVisibility::LOGIN ? $visibility : ContentVisibility::DENY;
        }
        if (!$access->isHidden()) {
            return $visibility;
        }

        return ContentAccess::isGuest() ? ContentVisibility::LOGIN : self::FORBIDDEN;
    }
}
