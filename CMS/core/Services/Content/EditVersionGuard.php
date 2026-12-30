<?php
/**
 * Konfliktprüfung für Tabellen, Menüs, Hub-Sites, Wissensdatenbank, Vorlagen und Einträge eigener Inhaltstypen (4.4.6).
 *
 * Gleiches Verfahren wie bei Beiträgen und Seiten (EditLockService), aber ohne Sperre und Gegenüberstellung: Das Formular trägt den
 * Fingerabdruck des geladenen Stands. Weicht der gespeicherte beim Absenden ab, wird nichts überschrieben, sondern gefragt.
 * Formulare und Aufrufe ohne `edit_base_version` (Plugins, Import) speichern wie bisher.
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

final class EditVersionGuard
{
    public const FIELD_VERSION = EditLockService::FIELD_VERSION;
    public const FIELD_SESSION = EditLockService::FIELD_SESSION;
    public const FIELD_CONFIRM = EditLockService::FIELD_CONFIRM;
    /** Schlüssel im Ergebnis und in den gemerkten Eingaben: der Stand, den „Trotzdem speichern“ überschreiben darf. */
    public const CONFLICT = 'edit_conflict_version';

    private const SESSION_KEY = 'edit_version_saves';
    private const WAIT_SECONDS = 10;

    /** @param array<array-key, mixed> $values nur Inhalte: keine Zeitstempel, Zähler oder IDs, die sich ohne Bearbeitung ändern */
    public static function fingerprint(array $values): string
    {
        array_walk_recursive($values, static function (mixed &$value): void {
            $value = (string) (is_scalar($value) ? $value : '');
        });

        return substr(hash('sha256', (string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 32);
    }

    /**
     * Führt $save nur aus, wenn seit dem Laden des Formulars niemand anderes gespeichert hat. Prüfen und Schreiben laufen unter
     * einer Datenbanksperre, damit zwei gleichzeitige Anfragen nicht beide „unverändert“ sehen.
     *
     * @param string $key Art und Schlüssel des Inhalts, z. B. „table:12“
     * @param array<string, mixed> $post
     * @param \Closure(): string $version Fingerabdruck des gespeicherten Stands, leer ohne Datensatz
     * @param \Closure(): array<string, mixed> $save
     * @return array<string, mixed>
     */
    public static function guardedSave(string $key, array $post, \Closure $version, \Closure $save): array
    {
        $base = self::text($post, self::FIELD_VERSION);
        if ($base === '') {
            return $save();
        }

        return self::locked($key, static function () use ($base, $post, $version, $save): array {
            $current = $version();
            $session = self::text($post, self::FIELD_SESSION);
            $session = preg_match('/^[a-f0-9]{32}$/', $session) === 1 ? $session : '';
            // Dasselbe Formular ein zweites Mal abgesendet (Doppelklick, Zurück-Taste): Der andere Stand stammt von ihm selbst.
            $ownSave = $session !== '' && ($_SESSION[self::SESSION_KEY][$session] ?? '') === $current;
            if ($current !== '' && $current !== $base && !$ownSave && self::text($post, self::FIELD_CONFIRM) !== $current) {
                return [
                    'success' => false,
                    'error' => 'Nicht gespeichert: Der Inhalt wurde inzwischen an anderer Stelle geändert. Deine Eingaben stehen noch im Formular.',
                    self::CONFLICT => $current,
                ];
            }

            $result = $save();
            if (!empty($result['success']) && $session !== '') {
                $saves = is_array($_SESSION[self::SESSION_KEY] ?? null) ? $_SESSION[self::SESSION_KEY] : [];
                unset($saves[$session]);
                $_SESSION[self::SESSION_KEY] = array_slice($saves + [$session => $version()], -20, null, true);
            }

            return $result;
        });
    }

    /**
     * Freigabe nur für den Stand, den die prüfende Person geöffnet hat (4.4.6). Anders als beim Speichern zählt jede Änderung,
     * auch eine eigene oder eine in der anderen Sprache: Die Freigabe veröffentlicht den ganzen Inhalt.
     *
     * @param string $key bei Beiträgen und Seiten Typ und ID ohne Trenner („post12“), damit EditLockService dieselbe Sperre nimmt
     * @param string $base Fingerabdruck aus dem Formular; leer (Liste, Plugins) heißt: ohne Prüfung wie bisher
     * @param \Closure(): string $version Fingerabdruck des gespeicherten Stands; leer, wenn es nichts zu vergleichen gibt
     * @param \Closure(): array<string, mixed> $then
     * @return array<string, mixed>
     */
    public static function ifUnchanged(string $key, string $base, \Closure $version, \Closure $then): array
    {
        if ($base === '') {
            return $then();
        }

        return self::locked($key, static function () use ($base, $version, $then): array {
            $current = $version();

            return $current === '' || $current === $base ? $then() : [
                'success' => false,
                'error' => 'Nicht freigegeben: Der Inhalt wurde seit dem Öffnen geändert. Hier steht jetzt der aktuelle Stand, bitte prüfe ihn erneut.',
            ];
        });
    }

    /** @param \Closure(): array<string, mixed> $work @return array<string, mixed> */
    private static function locked(string $key, \Closure $work): array
    {
        $db = Database::instance();
        $lockName = substr('365cms_edit_' . hash('sha256', DB_NAME . $db->getPrefix() . $key), 0, 60);
        if ((int) $db->get_var('SELECT GET_LOCK(?, ?)', [$lockName, self::WAIT_SECONDS]) !== 1) {
            return ['success' => false, 'error' => 'Der Inhalt wird gerade von einer anderen Anfrage gespeichert. Bitte gleich noch einmal versuchen. Deine Eingaben sind noch da.'];
        }
        try {
            return $work();
        } finally {
            $db->get_var('SELECT RELEASE_LOCK(?)', [$lockName]);
        }
    }

    /**
     * Versteckte Felder für das Formular und nach einer Ablehnung die Rückfrage.
     *
     * @param string $version Fingerabdruck der gerade geladenen Daten; leer bei neuen Inhalten
     * @param array<string, mixed> $form abgelehnte Eingaben: Ihre Version gilt weiter, sonst wäre der Konflikt beim nächsten Absenden weg
     * @param string $url Adresse, unter der der gespeicherte Stand steht
     */
    public static function fields(string $version, array $form = [], string $url = ''): string
    {
        $posted = self::text($form, self::FIELD_VERSION);
        $version = $version !== '' && $posted !== '' ? $posted : $version;
        if ($version === '') {
            return '';
        }

        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $session = self::text($form, self::FIELD_SESSION);
        $html = '<input type="hidden" name="' . self::FIELD_VERSION . '" value="' . $escape($version) . '">'
            . '<input type="hidden" name="' . self::FIELD_SESSION . '" value="' . $escape($session !== '' ? $session : EditLockService::newSession()) . '">';
        $conflict = self::text($form, self::CONFLICT);
        if ($conflict === '') {
            return $html;
        }

        // Eingabetaste: Standardschaltfläche des Formulars ist die erste, nicht „Trotzdem speichern“.
        return $html . '<button type="submit" hidden tabindex="-1">Speichern</button>'
            . '<div class="alert alert-warning" role="group" aria-label="Fremde Änderung" data-edit-conflict><div>'
            . '<p class="mb-2">Speicherst du trotzdem, ersetzt dein Formular die fremde Änderung vollständig. Sieh dir vorher den gespeicherten Stand an und übernimm, was fehlt.</p>'
            . '<div class="d-flex flex-wrap gap-2">'
            . '<button type="submit" class="btn btn-warning btn-sm" name="' . self::FIELD_CONFIRM . '" value="' . $escape($conflict) . '">Trotzdem speichern</button>'
            . ($url !== '' ? '<a class="btn btn-outline-secondary btn-sm" href="' . $escape($url) . '" target="_blank" rel="noopener">Gespeicherten Stand in neuem Tab öffnen</a>' : '')
            . '</div></div></div>';
    }

    /**
     * Abgelehnte Eingaben für das erneut gezeigte Formular, samt Stand für „Trotzdem speichern“.
     *
     * @param array<string, mixed> $post @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function rejectedForm(array $post, array $result): array
    {
        unset($post[self::CONFLICT], $post[self::FIELD_CONFIRM]);

        return isset($result[self::CONFLICT]) ? $post + [self::CONFLICT => $result[self::CONFLICT]] : $post;
    }

    /** @param array<string, mixed> $values */
    private static function text(array $values, string $key): string
    {
        return is_string($values[$key] ?? null) ? $values[$key] : '';
    }
}
