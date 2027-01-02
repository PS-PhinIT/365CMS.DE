<?php
/**
 * Inhalte, deren Prüfergebnis ein Konto sehen darf (4.5.4): nur solche, die es bearbeiten darf.
 *
 * @package CMSv2\Core\Services\Accessibility
 */

declare(strict_types=1);

namespace CMS\Services\Accessibility;

use CMS\Database;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentEditPermission;

if (!defined('ABSPATH')) {
    exit;
}

final readonly class AccessibilityScope
{
    /** Rechte der Arten ohne eigene Autoren. */
    private const CAPABILITIES = [
        'page' => 'manage_pages',
        'reusable_block' => 'blocks.reusable',
        'kb_entry' => 'manage_knowledgebase',
        'download' => 'manage_downloads',
    ];

    /**
     * @param string $sql Bedingung über `accessibility_checks c`
     * @param list<int|string> $params
     */
    private function __construct(public string $sql, public array $params, private bool $empty)
    {
    }

    /** Alle Inhalte, etwa für Cron und Systemstatus. */
    public static function all(): self
    {
        return new self('1 = 1', [], false);
    }

    /** @param callable(string): bool $can Rechteabfrage des Kontos, z. B. `Auth::instance()->hasCapability(...)` */
    public static function forUser(callable $can, int $userId, ?Database $db = null): self
    {
        $db ??= Database::instance();
        $prefix = $db->getPrefix();
        $parts = [];
        $params = [];
        if (ContentEditPermission::canEdit(ContentEditPermission::TYPE_POST, 0, $userId, $can)) {
            $parts[] = "c.source_type = 'post'";
        } elseif (ContentEditPermission::canEditAnyOfType(ContentEditPermission::TYPE_POST, $can) && $userId > 0) {
            $parts[] = "(c.source_type = 'post' AND EXISTS (SELECT 1 FROM {$prefix}posts p WHERE p.id = c.source_id AND p.author_id = ?))";
            $params[] = $userId;
        }
        foreach (self::CAPABILITIES as $type => $capability) {
            if ($can($capability)) {
                $parts[] = "c.source_type = '{$type}'";
            }
        }
        $all = [];
        $own = [];
        foreach ((new ContentTypeRepository($db))->all() as $type) {
            if ($can($type->manageCapability())) {
                $all[] = $type->id;
            } elseif ($userId > 0 && $can($type->editCapability())) {
                $own[] = $type->id;
            }
        }
        $entries = [];
        if ($all !== []) {
            $entries[] = 'e.content_type_id IN (' . implode(', ', $all) . ')';
        }
        if ($own !== []) {
            $entries[] = '(e.content_type_id IN (' . implode(', ', $own) . ') AND e.author_id = ?)';
            $params[] = $userId;
        }
        if ($entries !== []) {
            $parts[] = "(c.source_type = 'content_entry' AND EXISTS (SELECT 1 FROM {$prefix}content_entries e WHERE e.id = c.source_id AND (" . implode(' OR ', $entries) . ')))';
        }

        return $parts === [] ? new self('1 = 0', [], true) : new self('(' . implode(' OR ', $parts) . ')', $params, false);
    }

    /** Darf das Konto keinen einzigen Inhalt sehen? */
    public function isEmpty(): bool
    {
        return $this->empty;
    }
}
