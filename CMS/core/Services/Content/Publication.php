<?php
declare(strict_types=1);

namespace CMS\Services\Content;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Ist ein Beitrag, eine Seite oder ein Eintrag veröffentlicht? (4.6.1, B46-05)
 *
 * Einzige Stelle für diese Bedingung, als SQL und für eine gelesene Zeile. `cms_post_publication_where()`,
 * `cms_post_is_publicly_visible()` und `cms_post_is_scheduled()` rufen sie auf und gelten für alle drei Inhaltsarten.
 *
 * `published_at` enthält Ortszeit der Website. Beide Formen vergleichen deshalb denselben Text mit der aktuellen Ortszeit: In der
 * doppelten Stunde der Zeitumstellung kämen SQL und PHP sonst zu verschiedenen Ergebnissen.
 */
final class Publication
{
    private const FORMAT = 'Y-m-d H:i:s';

    private function __construct()
    {
    }

    /** SQL-Bedingung „Status veröffentlicht und Termin erreicht“; ohne Platzhalter. */
    public static function sql(string $alias = ''): string
    {
        $alias = trim($alias);
        if ($alias !== '') {
            $alias = rtrim($alias, '.') . '.';
        }
        $now = date(self::FORMAT);

        return "({$alias}status = 'published' AND ({$alias}published_at IS NULL OR {$alias}published_at <= '{$now}'))";
    }

    /** SQL-Bedingung „veröffentlicht, Termin liegt noch in der Zukunft“; ohne Platzhalter. */
    public static function scheduledSql(string $alias = ''): string
    {
        $alias = trim($alias);
        if ($alias !== '') {
            $alias = rtrim($alias, '.') . '.';
        }
        $now = date(self::FORMAT);

        return "({$alias}status = 'published' AND {$alias}published_at > '{$now}')";
    }

    /**
     * Dieselbe Bedingung wie sql() für eine gelesene Zeile.
     *
     * @param array<string, mixed>|object $row mit `status` und `published_at`
     */
    public static function isPublic(array|object $row): bool
    {
        return self::field($row, 'status') === 'published' && self::isReached(self::field($row, 'published_at'));
    }

    /** @param array<string, mixed>|object $row mit `status` und `published_at` */
    public static function isScheduled(array|object $row): bool
    {
        return self::field($row, 'status') === 'published' && !self::isReached(self::field($row, 'published_at'));
    }

    /** Ist der Termin erreicht? Ohne Termin ja; ein Text, der kein Datum ist, sperrt. */
    public static function isReached(?string $publishedAt): bool
    {
        $publishedAt = trim((string) $publishedAt);
        if ($publishedAt === '') {
            return true;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(:\d{2})?(?:\.\d+)?$/', $publishedAt, $parts) === 1) {
            return $parts[1] . ' ' . $parts[2] . ($parts[3] ?? ':00') <= date(self::FORMAT);
        }
        $timestamp = strtotime($publishedAt);

        return $timestamp !== false && $timestamp <= time();
    }

    private static function field(array|object $row, string $name): string
    {
        return trim((string) (is_array($row) ? ($row[$name] ?? '') : ($row->{$name} ?? '')));
    }
}
