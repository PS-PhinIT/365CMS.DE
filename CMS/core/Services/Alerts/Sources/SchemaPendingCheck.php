<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Database;
use CMS\DatabaseUpdateRunner;
use CMS\SchemaManager;
use CMS\Version;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `schema.pending` (warning): das Datenbank-Update steht länger als 1 h aus. Der Prüfer merkt sich den ersten Lauf, der
 * das ausstehende Update sieht (`alerts.schema_pending_since`, Unix-Zeit), und meldet erst eine Stunde danach; so
 * bleibt ein Deploy, das `update.php` gleich nach dem Core ausführt, ohne Alarm. Ein gelungenes Datenbank-Update
 * entwarnt sofort (`EventSources::schemaUpdated()`), sonst der nächste Lauf.
 *
 * Audit 4.3 CLI-06 (seit 4.3.3): Der Prüfer bewertet {@see DatabaseUpdateRunner::getStatus()} wie `status`,
 * `schema:status` und die Vorprüfung ({@see DatabaseUpdateRunner::updateState()}). Er meldet also auch, wenn nur die
 * gespeicherte Installationsversion (`installed_cms_version`) hinter dem Code liegt, wenn das Schema unvollständig ist
 * und wenn die Datenbank neuer ist als der Code (Downgrade, eigener Titel).
 */
final class SchemaPendingCheck implements AlertCheck
{
    public const KEY = 'schema.pending';
    public const SINCE_OPTION = 'alerts.schema_pending_since';
    public const GRACE_SECONDS = 3600;

    /**
     * @param \Closure(): array<string, mixed> $status Ergebnis von DatabaseUpdateRunner::getStatus()
     * @param \Closure(): int $clock
     */
    public function __construct(
        private readonly Database $db,
        private readonly \Closure $status,
        private readonly \Closure $clock,
    ) {
    }

    public static function create(Database $db): self
    {
        return new self($db, static fn (): array => (new DatabaseUpdateRunner($db))->getStatus(), static fn (): int => time());
    }

    public function name(): string
    {
        return 'schema';
    }

    public function run(AlertService $alerts): array
    {
        $settings = $this->db->getPrefix() . 'settings';
        $status = ($this->status)();
        $state = DatabaseUpdateRunner::updateState($status);
        if ($state === DatabaseUpdateRunner::STATE_CURRENT) {
            $this->db->execute("DELETE FROM {$settings} WHERE option_name = ?", [self::SINCE_OPTION]);
            $alerts->resolve(self::KEY, 'Datenbank-Schema und Installationsversion sind aktuell.');

            return [self::KEY => self::RESOLVED];
        }

        $now = ($this->clock)();
        $since = (int) $this->db->get_var("SELECT option_value FROM {$settings} WHERE option_name = ?", [self::SINCE_OPTION]);
        if ($since <= 0 || $since > $now) {
            $this->db->execute(
                "INSERT INTO {$settings} (option_name, option_value, autoload) VALUES (?, ?, 0)
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                [self::SINCE_OPTION, (string) $now]
            );
            $since = $now;
        }
        if ($now - $since < self::GRACE_SECONDS) {
            return [self::KEY => self::WAITING];
        }

        $minutes = intdiv($now - $since, 60);
        $schema = self::schemaValue($status['installed_schema_version'] ?? '');
        $version = self::versionValue($status['installed_version'] ?? '');
        $missing = array_values(array_filter((array) ($status['schema_missing'] ?? []), 'is_string'));
        if ($state === DatabaseUpdateRunner::STATE_DOWNGRADE) {
            $title = 'Datenbank neuer als der Code';
            $message = sprintf(
                'Die Datenbank (Version %s, Schema %s) ist seit %d Minuten neuer als dieser Core (Version %s, Schema %s). Ein Downgrade wird nicht ausgeführt, Funktionen können scheitern. Den Core auf die passende Version bringen oder die passende Sicherung zurückspielen.',
                $version,
                $schema,
                $minutes,
                Version::CURRENT,
                SchemaManager::SCHEMA_VERSION
            );
        } elseif ($schema !== SchemaManager::SCHEMA_VERSION) {
            $title = 'Datenbank-Update ausstehend';
            $message = sprintf(
                'Das Datenbank-Update auf %s steht seit %d Minuten aus (installiert: %s). Bis dahin fehlen neue Tabellen und Spalten, Funktionen der neuen Version können scheitern. Das Update unter System → Updates oder mit „php cli.php schema:update“ starten.',
                SchemaManager::SCHEMA_VERSION,
                $minutes,
                $schema
            );
        } elseif ($missing !== []) {
            $title = 'Datenbank-Update ausstehend';
            $message = sprintf(
                'Das Datenbank-Schema %s ist seit %d Minuten unvollständig (%d Element(e) fehlen, z. B. %s). Funktionen der neuen Version können scheitern. Das Update unter System → Updates oder mit „php cli.php schema:update“ starten.',
                SchemaManager::SCHEMA_VERSION,
                $minutes,
                count($missing),
                implode(', ', array_map(self::elementValue(...), array_slice($missing, 0, 3)))
            );
        } else {
            $title = 'Datenbank-Update ausstehend';
            $message = sprintf(
                'Das Datenbank-Update auf Version %s steht seit %d Minuten aus (installiert: %s, Schema %s). Das Schema ist bereits angehoben, offen ist der Abschluss des Updates. Das Update unter System → Updates oder mit „php cli.php schema:update“ abschließen.',
                Version::CURRENT,
                $minutes,
                $version,
                $schema
            );
        }

        $alerts->raise(new Alert(self::KEY, 'schema', 'warning', $title, $message, [
            'state' => $state,
            'installed_schema' => $schema,
            'target_schema' => SchemaManager::SCHEMA_VERSION,
            'installed_version' => $version,
            'target_version' => Version::CURRENT,
            'missing_count' => count($missing),
            'pending_minutes' => $minutes,
        ]));

        return [self::KEY => self::RAISED];
    }

    private static function schemaValue(mixed $value): string
    {
        return is_string($value) && preg_match('/^v?\d{1,4}\z/', $value) === 1 ? $value : 'unbekannt';
    }

    private static function versionValue(mixed $value): string
    {
        return is_string($value) && preg_match('/^\d{1,4}(?:\.\d{1,4}){1,3}(?:[-+][0-9A-Za-z.]{1,20})?\z/', $value) === 1 ? $value : 'unbekannt';
    }

    /** Fehlende Elemente kommen aus SchemaManager-Konstanten (`table:…`, `column:… (Kommentar/Kollation)`); nur harmlose Zeichen. */
    private static function elementValue(string $value): string
    {
        return preg_match('~^[A-Za-z0-9_:.()/ -]{1,120}\z~', $value) === 1 ? $value : 'unbekannt';
    }
}
