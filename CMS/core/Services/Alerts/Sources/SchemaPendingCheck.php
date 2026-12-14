<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Database;
use CMS\DatabaseUpdateRunner;
use CMS\SchemaManager;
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
 */
final class SchemaPendingCheck implements AlertCheck
{
    public const KEY = 'schema.pending';
    public const SINCE_OPTION = 'alerts.schema_pending_since';
    public const GRACE_SECONDS = 3600;

    /**
     * @param \Closure(): ?string $pendingSchema installierter Stand, wenn er hinter dem Ziel liegt, sonst null
     * @param \Closure(): int $clock
     */
    public function __construct(
        private readonly Database $db,
        private readonly \Closure $pendingSchema,
        private readonly \Closure $clock,
    ) {
    }

    public static function create(Database $db): self
    {
        return new self($db, static fn (): ?string => (new DatabaseUpdateRunner($db))->pendingSchemaVersion(), static fn (): int => time());
    }

    public function name(): string
    {
        return 'schema';
    }

    public function run(AlertService $alerts): array
    {
        $settings = $this->db->getPrefix() . 'settings';
        $installed = ($this->pendingSchema)();
        if ($installed === null) {
            $this->db->execute("DELETE FROM {$settings} WHERE option_name = ?", [self::SINCE_OPTION]);
            $alerts->resolve(self::KEY, 'Das Datenbank-Schema ist aktuell.');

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

        $installed = preg_match('/^v?\d{1,4}\z/', $installed) === 1 ? $installed : 'unbekannt';
        $alerts->raise(new Alert(
            self::KEY,
            'schema',
            'warning',
            'Datenbank-Update ausstehend',
            sprintf(
                'Das Datenbank-Update auf %s steht seit %d Minuten aus (installiert: %s). Bis dahin fehlen neue Tabellen und Spalten, Funktionen der neuen Version können scheitern. Das Update unter System → Updates oder mit „php cli.php schema:update“ starten.',
                SchemaManager::SCHEMA_VERSION,
                intdiv($now - $since, 60),
                $installed
            ),
            ['installed_schema' => $installed, 'target_schema' => SchemaManager::SCHEMA_VERSION, 'pending_minutes' => intdiv($now - $since, 60)]
        ));

        return [self::KEY => self::RAISED];
    }
}
