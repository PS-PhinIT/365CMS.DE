<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Ops\JobLock;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `ops.lock_overdue:<name>` (warning, Audit 4.3 OPS-07, seit 4.3.3): Ein Lauf hält seine Sperre deutlich länger als
 * vorgesehen. Grenze: `ttl_seconds × alerts.lock_overdue_percent / 100` (Standard 200 %, also das Doppelte der
 * vorgesehenen Laufzeit; 0 schaltet die Prüfung ab und entwarnt offene Alarme). Sperren ohne Startzeit oder Laufzeit
 * (4.2-Dateien) zählen nicht. Entwarnung, sobald die Sperre frei oder nicht mehr überfällig ist (neuer Lauf).
 *
 * Der stündliche Lauf im Cron hält selbst die Sperre `cron`; die ist gerade erst genommen und nie überfällig. Hängt
 * der Cron selbst, meldet das nur ein externes `alerts:check` (und `cron.stale`). Gebrochen wird eine Sperre nie.
 * Namen über 60 Zeichen werden im Schlüssel gekürzt (51 Zeichen, Bindestrich, 8 Zeichen Prüfsumme); der volle Name
 * steht im Kontext.
 */
final class LockOverdueCheck implements AlertCheck
{
    public const KEY_PREFIX = 'ops.lock_overdue';
    /** Längster Suffix, den {@see AlertService::KEY_PATTERN} erlaubt. */
    public const MAX_SUFFIX = 60;

    /**
     * @param \Closure(): ?list<array<string, mixed>> $holders gehaltene Sperren ({@see JobLock::heldLocks()}); null = unbekannt
     * @param \Closure(): int $percent Grenze in Prozent, 0 = aus
     * @param \Closure(): int $clock
     */
    public function __construct(
        private readonly \Closure $holders,
        private readonly \Closure $percent,
        private readonly \Closure $clock,
    ) {
    }

    public static function create(AlertSettings $settings): self
    {
        return new self(
            static fn (): ?array => JobLock::heldLocks(),
            static fn (): int => $settings->lockOverduePercent(),
            static fn (): int => time()
        );
    }

    public function name(): string
    {
        return 'locks';
    }

    /** Alarmschlüssel einer Sperre; Namen über 60 Zeichen gekürzt mit Prüfsumme. */
    public static function key(string $name): string
    {
        if (strlen($name) > self::MAX_SUFFIX) {
            $name = substr($name, 0, self::MAX_SUFFIX - 9) . '-' . substr(hash('sha256', $name), 0, 8);
        }

        return self::KEY_PREFIX . ':' . $name;
    }

    public function run(AlertService $alerts): array
    {
        $open = $alerts->openKeys(self::KEY_PREFIX . ':');
        $percent = ($this->percent)();
        if ($percent <= 0) {
            $results = [];
            foreach ($open as $key) {
                $alerts->resolve($key, 'Die Prüfung überfälliger Sperren ist abgeschaltet (alerts.lock_overdue_percent = 0).');
                $results[$key] = self::RESOLVED;
            }

            return $results + [self::KEY_PREFIX => self::SKIPPED];
        }

        $holders = ($this->holders)();
        if ($holders === null) {
            return [self::KEY_PREFIX => self::SKIPPED];
        }

        $now = ($this->clock)();
        $results = [];
        foreach ($holders as $holder) {
            $name = (string) ($holder['name'] ?? '');
            $startedAt = (int) ($holder['started_at'] ?? 0);
            $ttl = (int) ($holder['ttl_seconds'] ?? 0);
            if ($name === '' || $startedAt <= 0 || $ttl <= 0) {
                continue;
            }
            $threshold = intdiv($ttl * $percent, 100);
            $held = $now - $startedAt;
            if ($held <= $threshold) {
                continue;
            }
            $key = self::key($name);
            $source = (string) ($holder['source'] ?? '');
            $host = (string) ($holder['host'] ?? '');
            $pid = (int) ($holder['pid'] ?? 0);
            $alerts->raise(new Alert(
                $key,
                'system',
                'warning',
                'Sperre „' . $name . '“ überfällig',
                sprintf(
                    'Der Lauf „%s“ hält seine Sperre seit %d Minuten (gestartet %s UTC, vorgesehen %d Minuten, Alarmgrenze %d Minuten; Quelle %s, PID %d%s). Sperren werden nie nach Zeit gebrochen: Prozess prüfen und bei einem Hänger beenden, die Sperre wird mit dem Prozessende frei. Stand mit „php CMS/cli.php check“ (Zeile „Laufende Sperren“); Grenze unter Website-Zustand → Alarme.',
                    $name,
                    intdiv($held, 60),
                    gmdate('Y-m-d H:i:s', $startedAt),
                    intdiv($ttl, 60),
                    intdiv($threshold, 60),
                    $source !== '' ? $source : 'unbekannt',
                    $pid,
                    $host !== '' ? ', Host ' . $host : ''
                ),
                [
                    'lock' => $name,
                    'source' => $source,
                    'pid' => $pid,
                    'host' => $host,
                    'started_at' => gmdate('Y-m-d H:i:s', $startedAt),
                    'held_minutes' => intdiv($held, 60),
                    'ttl_minutes' => intdiv($ttl, 60),
                    'threshold_minutes' => intdiv($threshold, 60),
                ]
            ));
            $results[$key] = self::RAISED;
        }

        foreach ($open as $key) {
            if (!isset($results[$key])) {
                $alerts->resolve($key, 'Die Sperre „' . substr($key, strlen(self::KEY_PREFIX) + 1) . '“ ist wieder frei oder nicht mehr überfällig.');
                $results[$key] = self::RESOLVED;
            }
        }
        if (!in_array(self::RAISED, $results, true)) {
            $results[self::KEY_PREFIX] = self::RESOLVED;
        }

        return $results;
    }
}
