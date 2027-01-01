<?php
declare(strict_types=1);

namespace CMS\Http;

use CMS\Hooks;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Vorabrufe des Browsers (4.4.0, V50-64): erkennen, nicht zählen und nur für Adressen zulassen, die nichts auslösen.
 *
 * Dieselbe Liste gilt beim Ausgeben der Adressen ({@see PublicPageOptimizer}) und im Router, der einen Vorabruf anderer Adressen
 * ablehnt. Der Browser lädt eine abgelehnte Adresse beim Klick normal.
 */
final class PrefetchRequest
{
    /** Adressteile, hinter denen Konten, Bestellungen, Dateien oder Aktionen liegen. */
    private const BLOCKED_SEGMENTS = [
        'admin', 'member', 'dashboard', 'login', 'logout', 'register', 'forgot-password', 'reset-password', 'account', 'konto',
        'order', 'orders', 'bestellung', 'bestellen', 'checkout', 'cart', 'warenkorb', 'kasse', 'payment',
        'api', 'cron', 'preview', 'vorschau', 'search', 'suche', 'feed', 'embed', 'export', 'comments', 'media-file', 'uploads', 'upload',
        'download', 'file', 'attachment', 'anhang', 'unread', 'ungelesen', 'reply', 'antworten', 'edit', 'bearbeiten', 'new-topic',
        'neues-thema', 'confirm', 'unsubscribe', 'cms-community-unsubscribe', 'cookie-einstellungen', 'cookie-settings', 'cookies', 'delete', 'install',
    ];
    private const BLOCKED_PREFIXES = ['cms-', 'mfa-'];

    /** @param array<string, mixed>|null $server */
    public static function isPrefetch(?array $server = null): bool
    {
        $server ??= $_SERVER;
        $purpose = strtolower((string) ($server['HTTP_SEC_PURPOSE'] ?? $server['HTTP_PURPOSE'] ?? $server['HTTP_X_MOZ'] ?? ''));

        return $purpose !== '' && str_contains($purpose, 'prefetch');
    }

    /** Darf der Browser diesen Pfad vorab laden? Pfad ohne Installationsordner und ohne Query. */
    public static function isSafePath(string $path): bool
    {
        $segments = array_values(array_filter(explode('/', strtolower(rawurldecode($path))), static fn (string $part): bool => $part !== ''));
        $blocked = self::BLOCKED_SEGMENTS;
        if (class_exists(Hooks::class)) {
            $filtered = Hooks::applyFilters('cms_prefetch_blocked_segments', $blocked);
            // Der Filter ergänzt; die Core-Liste lässt sich nicht kürzen.
            $blocked = array_merge($blocked, array_map(static fn (mixed $value): string => strtolower((string) $value), is_array($filtered) ? $filtered : []));
        }
        foreach ($segments as $segment) {
            if (in_array($segment, $blocked, true)) {
                return false;
            }
            foreach (self::BLOCKED_PREFIXES as $prefix) {
                if (str_starts_with($segment, $prefix)) {
                    return false;
                }
            }
        }

        // Dateien (`orders.php`, `sitemap.xml`, Bilder) sind keine Seiten.
        return $segments === [] || !str_contains((string) end($segments), '.');
    }
}
