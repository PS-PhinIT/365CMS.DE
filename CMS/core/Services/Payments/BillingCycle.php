<?php
declare(strict_types=1);

namespace CMS\Services\Payments;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Abrechnungszeiträume (4.3.0, W4.2, AP-08 INFO-6): Monats- und Jahresschritte, die am Monatsende bleiben statt in den
 * Folgemonat zu laufen. PHP rechnet `31.01. +1 month` als 03.03.; hier wird daraus der 28.02. (29.02. im Schaltjahr),
 * ebenso `29.02. +1 year` → 28.02. und `31.03. −1 month` → 28./29.02. Uhrzeit und Zeitzone bleiben erhalten.
 *
 * Jeder Schritt geht vom übergebenen Datum aus: Nach einem kurzen Monat bleibt der Tag kleiner (31.01. → 28.02. →
 * 28.03.). Verlängerungen nehmen deshalb, wo vorhanden, das Periodenende des Anbieters.
 */
final class BillingCycle
{
    public const MONTHS = ['monthly' => 1, 'yearly' => 12];

    /**
     * Zeitpunkt einen Zeitraum (`monthly`, `yearly`) weiter bzw. mit `$steps = -1` zurück; null für Zeiträume ohne Ende
     * (z. B. `lifetime`).
     */
    public static function shift(int $timestamp, string $cycle, int $steps = 1, ?\DateTimeZone $zone = null): ?int
    {
        $months = self::MONTHS[$cycle] ?? null;
        if ($months === null) {
            return null;
        }
        $date = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($zone ?? new \DateTimeZone('UTC'));

        return self::addMonths($date, $months * $steps)->getTimestamp();
    }

    /** Monate addieren (auch negativ) und den Tag auf den letzten des Zielmonats begrenzen. */
    public static function addMonths(\DateTimeImmutable $date, int $months): \DateTimeImmutable
    {
        $index = (int) $date->format('Y') * 12 + (int) $date->format('n') - 1 + $months;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;
        $lastDay = (int) $date->setDate($year, $month, 1)->format('t');

        return $date->setDate($year, $month, min((int) $date->format('j'), $lastDay));
    }
}
