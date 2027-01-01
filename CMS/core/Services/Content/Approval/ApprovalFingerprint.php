<?php
/**
 * Stand, den eine Freigabe prüft (4.5.1), als Prüfsumme mit 32 Zeichen.
 *
 * Grundlage sind die Felder der Arbeitsfassung ({@see DraftFields::version()}), auch bei Entwürfen ohne eine. Block-Kennungen und
 * Zeitstempel des Editors lässt schon deren Vergleich weg. Der Prüftermin zählt nicht. Der Veröffentlichungstermin zählt, solange er noch
 * nicht gilt, und der Text eingebundener Vorlagen zählt immer, denn eine Freigabe veröffentlicht ihn mit.
 *
 * @package CMSv2\Core\Services\Content\Approval
 */

declare(strict_types=1);

namespace CMS\Services\Content\Approval;

use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\DraftProvider;
use CMS\Services\ReusableBlocks\ReusableBlockService;

if (!defined('ABSPATH')) {
    exit;
}

final class ApprovalFingerprint
{
    /** Felder ohne Einfluss auf das, was Besucher sehen */
    private const IGNORED = ['review_due_date'];

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $fields alle Felder, wie sie veröffentlicht würden
     * @param string $publishAt Termin eines noch nicht veröffentlichten Inhalts
     */
    public static function of(DraftProvider $provider, DraftKey $key, array $fields, string $publishAt = ''): string
    {
        $fields = array_replace($fields, array_fill_keys(array_intersect(self::IGNORED, array_keys($fields)), ''));

        return substr(hash('sha256', implode('|', [
            DraftFields::version($provider, $key, $fields),
            $publishAt,
            ReusableBlockService::getInstance()->reviewState($key->type, $key->id),
        ])), 0, 32);
    }
}
