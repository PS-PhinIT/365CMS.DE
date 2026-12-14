<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Ops\Preflight;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;
use CMS\Services\BackupService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `disk.low`: freier Speicher des CMS- oder Backup-Volumes unter 2 GB (warning) bzw. 1 GB (critical), dieselben Grenzen
 * wie die Vorprüfung (`Preflight::WARN_FREE_BYTES`, `Preflight::MIN_FREE_BYTES`). Gemeldet wird das knappere Volume;
 * ist kein Wert lesbar, meldet der Prüfer nichts. Fällt der Speicher unter 1 GB, steigt die Schwere sofort.
 */
final class DiskSpaceCheck implements AlertCheck
{
    public const KEY = 'disk.low';

    /** @param \Closure(): array<string, int|false|null> $freeBytes Bezeichnung des Volumes => freie Bytes */
    public function __construct(private readonly \Closure $freeBytes)
    {
    }

    public static function create(): self
    {
        return new self(static function (): array {
            $volumes = ['cms' => @disk_free_space(ABSPATH)];
            $backups = BackupService::resolveConfiguredBackupRoot();
            if ($backups !== '' && is_dir($backups)) {
                $volumes['backups'] = @disk_free_space($backups);
            }

            return $volumes;
        });
    }

    public function name(): string
    {
        return 'disk';
    }

    public function run(AlertService $alerts): array
    {
        $known = [];
        foreach (($this->freeBytes)() as $volume => $bytes) {
            if (is_int($bytes) || is_float($bytes)) {
                $known[(string) $volume] = (int) $bytes;
            }
        }
        if ($known === []) {
            return [self::KEY => self::SKIPPED];
        }
        asort($known);
        $volume = (string) array_key_first($known);
        $free = $known[$volume];
        if ($free >= Preflight::WARN_FREE_BYTES) {
            $alerts->resolve(self::KEY, 'Es ist wieder genug Speicher frei.');

            return [self::KEY => self::RESOLVED];
        }

        $critical = $free < Preflight::MIN_FREE_BYTES;
        $threshold = $critical ? Preflight::MIN_FREE_BYTES : Preflight::WARN_FREE_BYTES;
        $alerts->raise(new Alert(
            self::KEY,
            'system',
            $critical ? 'critical' : 'warning',
            'Speicher fast voll',
            sprintf(
                'Auf dem Volume „%s“ sind nur noch %s frei (Grenze %s). Updates, Sicherungen und Uploads können scheitern; alte Sicherungen, Logs oder Caches entfernen oder das Volume vergrößern.',
                $volume,
                Preflight::formatBytes($free),
                Preflight::formatBytes($threshold)
            ),
            ['volume' => $volume, 'free_bytes' => $free, 'threshold_bytes' => $threshold]
        ));

        return [self::KEY => self::RAISED];
    }
}
