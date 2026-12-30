<?php
/**
 * Farbton eines Symbols im Adminbereich (4.4.6).
 *
 * Jeder Bereich hat einen festen Ton: am Symbol in der Seitenleiste, über dem Seitentitel und auf Kacheln. Die Zuordnung hängt
 * am Symbol, weil Menüprofile und eigene Menüs Einträge umbenennen und verschieben, das Symbol aber meist behalten. Die Farben
 * stehen in `admin-tabler.css` (`.cms-tone-*`); sie sind Zusatz, keine Information trägt sie allein.
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS\Services\AdminMenu;

if (!defined('ABSPATH')) {
    exit;
}

final class IconTone
{
    /** @var array<string, list<string>> */
    private const TONES = [
        'blue' => ['layout-dashboard', 'article', 'file-text', 'file-plus', 'file', 'clipboard-list', 'folders', 'calendar-event', 'notes', 'pencil-plus'],
        'teal' => ['photo', 'photo-star', 'photo-cog', 'photo-check', 'photo-edit', 'download', 'forms', 'inbox', 'cloud-upload', 'upload', 'heart-rate-monitor', 'heartbeat', 'server'],
        'violet' => ['puzzle', 'sparkles', 'robot', 'wand', 'plug', 'plug-connected', 'apps', 'building-store', 'template', 'world-www'],
        'rose' => ['messages', 'message-circle', 'palette', 'brush', 'typography', 'bug', 'shield-x', 'flag'],
        'green' => ['chart-line', 'chart-bar', 'refresh', 'credit-card', 'cash', 'receipt', 'package', 'shopping-cart', 'currency-euro', 'file-invoice', 'checklist', 'shield-check'],
        'amber' => ['users', 'users-group', 'user-circle', 'id-badge-2', 'id', 'medal', 'alert-triangle', 'bell', 'mail', 'mail-forward', 'mail-exclamation', 'scale'],
        'cyan' => ['activity', 'gauge', 'stopwatch', 'clock-play', 'calendar-time', 'language', 'world', 'link', 'api', 'webhook', 'database', 'database-export', 'fingerprint'],
    ];

    /** CSS-Klasse `cms-tone-<ton>` zu einem Tabler-Symbol; ohne Zuordnung leer (neutrale Farbe). */
    public static function cssClass(string $icon): string
    {
        static $byIcon = null;
        if ($byIcon === null) {
            $byIcon = [];
            foreach (self::TONES as $tone => $icons) {
                $byIcon += array_fill_keys($icons, 'cms-tone-' . $tone);
            }
        }

        return $byIcon[$icon] ?? '';
    }
}
