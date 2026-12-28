<?php
/**
 * Seitenweise Admin-Listen (Audit 4.3.6, PERF-03 und CORE-13): Seitenzahl und Seitengröße aus der Anfrage lesen und auf die
 * vorhandenen Seiten begrenzen, bevor ein OFFSET entsteht.
 *
 * `?page=` darf beliebig groß sein (`?page=99999999999999999999`, `?page=1e20`). Ohne Obergrenze lief `($page - 1) * $perPage`
 * in eine Gleitkommazahl über, und der spätere `(int)`-Cast meldete unter PHP 8.5 eine Warnung. Deshalb gilt zuerst eine feste
 * Obergrenze (MAX_PAGE) und, sobald die Gesamtzahl bekannt ist, die letzte Seite.
 *
 * @package CMSv2\Core\Http
 */

declare(strict_types=1);

namespace CMS\Http;

if (!defined('ABSPATH')) {
    exit;
}

final class ListPagination
{
    /** Höchste Seite, die aus der Anfrage übernommen wird (vor dem Abgleich mit der Gesamtzahl). */
    public const MAX_PAGE = 1000000;

    /** Erlaubte Seitengrößen der Admin-Listen; die erste ist der Standard. */
    public const PAGE_SIZES = [50, 100, 200];

    private function __construct()
    {
    }

    /**
     * Seitenzahl aus einem Anfragewert: Ganzzahl zwischen 1 und MAX_PAGE, alles andere (Text, Arrays, negative Werte) ist 1.
     * Sehr große Werte (auch in Exponentenschreibweise) werden auf MAX_PAGE begrenzt, ohne Gleitkommazahl.
     */
    public static function page(mixed $raw): int
    {
        if (is_int($raw)) {
            return max(1, min(self::MAX_PAGE, $raw));
        }
        if (!is_string($raw)) {
            return 1;
        }
        $raw = trim($raw);
        if ($raw === '' || !is_numeric($raw)) {
            return 1;
        }
        // Als Gleitkommazahl vergleichen, aber erst unterhalb der Obergrenze in int umwandeln (kein Überlauf, keine Warnung).
        $value = (float) $raw;
        if (is_nan($value) || $value < 1.0) {
            return 1;
        }

        return $value >= self::MAX_PAGE ? self::MAX_PAGE : (int) floor($value);
    }

    /**
     * Seitengröße aus einem Anfragewert; nur Werte aus `$allowed`, sonst der erste Eintrag.
     *
     * @param list<int> $allowed
     */
    public static function perPage(mixed $raw, array $allowed = self::PAGE_SIZES): int
    {
        $default = $allowed[0] ?? 50;
        if (!is_string($raw) && !is_int($raw)) {
            return $default;
        }
        $value = is_int($raw) ? $raw : (ctype_digit(trim($raw)) ? (int) trim($raw) : 0);

        return in_array($value, $allowed, true) ? $value : $default;
    }

    /**
     * Gültige Seite, Seitenzahl und OFFSET für eine bekannte Gesamtzahl. Eine Seite hinter der letzten zeigt die letzte.
     *
     * @return array{page: int, pages: int, per_page: int, offset: int, total: int}
     */
    public static function resolve(int $total, int $page, int $perPage): array
    {
        $perPage = max(1, $perPage);
        $total = max(0, $total);
        $pages = max(1, intdiv($total + $perPage - 1, $perPage));
        $page = max(1, min($pages, $page));

        return ['page' => $page, 'pages' => $pages, 'per_page' => $perPage, 'offset' => ($page - 1) * $perPage, 'total' => $total];
    }

    /**
     * Seitennummern für die Seitenleiste: erste, letzte und die Nachbarn der aktuellen Seite; Lücken als null.
     *
     * @return list<int|null>
     */
    public static function window(int $page, int $pages, int $radius = 2): array
    {
        $pages = max(1, $pages);
        $page = max(1, min($pages, $page));
        $wanted = [1 => true, $pages => true];
        for ($i = max(1, $page - $radius); $i <= min($pages, $page + $radius); $i++) {
            $wanted[$i] = true;
        }
        ksort($wanted);
        $numbers = [];
        $last = 0;
        foreach (array_keys($wanted) as $number) {
            if ($last !== 0 && $number > $last + 1) {
                $numbers[] = null;
            }
            $numbers[] = $number;
            $last = $number;
        }

        return $numbers;
    }
}
