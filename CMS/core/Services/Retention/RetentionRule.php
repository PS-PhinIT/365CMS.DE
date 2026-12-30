<?php
/**
 * Eine Aufbewahrungsregel: Frist, Trockenlauf-Zählung und Löschung/Anonymisierung.
 *
 * Funktionsbereiche registrieren Regeln über `DataRetentionService::registerRule()` (typisch in ihrer
 * Klasse unter `CMS\Services\FeatureHooks`). Der tägliche Cron ruft `prune()` auf, die Übersicht
 * *Einstellungen → Löschfristen* zeigt Frist, Trockenlauf und letzten Lauf.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Retention;

if (!defined('ABSPATH')) {
    exit;
}

final class RetentionRule
{
    public const ACTION_DELETE = 'delete';
    public const ACTION_ANONYMIZE = 'anonymize';

    /**
     * @param string   $key         eindeutiger Schlüssel `[a-z0-9_.-]`, z. B. `form_submissions`
     * @param string   $label       übersetzte Bezeichnung
     * @param string   $description übersetzte Erläuterung (z. B. „je Formular einstellbar“), darf leer sein
     * @param \Closure $days        `fn(): int` wirksame Frist in Tagen, 0 = nie
     * @param \Closure $countDue    `fn(): int` Trockenlauf: Einträge, die jetzt gelöscht/anonymisiert würden
     * @param \Closure $prune       `fn(): int` löscht bzw. anonymisiert in Blöcken, liefert die Anzahl
     * @param string   $settingsUrl Admin-Pfad, unter dem sich die Frist ändern lässt
     * @param string   $action      `delete` oder `anonymize`
     * @param \Closure|null $limitText `fn(): string` Anzeige der Grenze, wenn `$days` keine Tage meint (z. B. eine Anzahl)
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $description,
        private readonly \Closure $days,
        private readonly \Closure $countDue,
        private readonly \Closure $prune,
        public readonly string $settingsUrl = '',
        public readonly string $action = self::ACTION_DELETE,
        private readonly ?\Closure $limitText = null,
    ) {
        if (preg_match('/^[a-z0-9_.-]{1,64}$/', $key) !== 1) {
            throw new \InvalidArgumentException('Ungültiger Schlüssel für Aufbewahrungsregel: ' . $key);
        }
    }

    /**
     * Übersetzter Text eines eingebauten Regel-Schlüssels (`retention.rule.<regel>` bzw. `retention.rule.<regel>_desc`) oder
     * `$fallback`, wenn der Übersetzungsdienst fehlt oder den Schlüssel nicht kennt (Audit 4.3.6, REFS-09).
     */
    public static function text(string $key, string $fallback): string
    {
        if (!function_exists('__')) {
            return $fallback;
        }
        try {
            $translated = (string) __($key);
        } catch (\Throwable) {
            return $fallback;
        }

        return $translated === '' || $translated === $key ? $fallback : $translated;
    }

    public function days(): int
    {
        return max(0, (int) ($this->days)());
    }

    /** Anzeige der Grenze, falls sie nicht in Tagen gilt; leer = Frist in Tagen oder Regel aus. */
    public function limitText(): string
    {
        return $this->limitText !== null && $this->days() > 0 ? (string) ($this->limitText)() : '';
    }

    public function countDue(): int
    {
        return $this->days() > 0 ? max(0, (int) ($this->countDue)()) : 0;
    }

    public function prune(): int
    {
        return $this->days() > 0 ? max(0, (int) ($this->prune)()) : 0;
    }
}
