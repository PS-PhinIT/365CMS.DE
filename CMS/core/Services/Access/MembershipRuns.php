<?php
declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Letzter Lauf der Testphasen und der Nachricht über neu freie Inhalte im Cron (4.6.2), für Cron-Status, Health-Check und Alarm.
 *
 * Gespeichert werden Zeitpunkt, Zahlen und ob der Lauf sauber war, keine Konten und keine Fehlertexte. Ohne Testphasen und ohne
 * eingeschaltete Nachricht gibt es keinen Eintrag und damit weder Anzeige noch Prüfung.
 */
final class MembershipRuns
{
    public const TRIALS = 'trials';
    public const CONTENTS = 'contents';
    /** So viele Tage darf die Nachricht im Rückstand sein, bevor der Alarm kommt. */
    public const LATE_DAYS = 3;

    private const GROUP = 'membership';
    private const LABELS = [self::TRIALS => 'Testphasen', self::CONTENTS => 'Nachricht über neu freie Inhalte'];

    private function __construct()
    {
    }

    /** @param array<string, int> $counts Zahlen des Laufs */
    public static function record(string $run, array $counts, int $failed): void
    {
        SettingsService::getInstance()->set(self::GROUP, 'run_' . $run, ['at' => time(), 'failed' => $failed, 'counts' => $counts]);
    }

    /** Eintrag entfernen, wenn eine Funktion ausgeschaltet wird. */
    public static function forget(string $run): void
    {
        SettingsService::getInstance()->forget(self::GROUP, 'run_' . $run);
    }

    /**
     * @return array<string, array{label: string, at: int, failed: int, late: string, counts: array<string, int>, ok: bool}> Lauf => Stand;
     *     `late` ist der Tag, ab dem die Nachricht im Rückstand ist, oder ''
     */
    public static function all(): array
    {
        $runs = [];
        foreach (self::LABELS as $run => $label) {
            $data = SettingsService::getInstance()->get(self::GROUP, 'run_' . $run);
            if (!is_array($data) || (int) ($data['at'] ?? 0) <= 0 || ($run === self::CONTENTS && !MemberDigest::isEnabled())) {
                continue;
            }
            $open = $run === self::CONTENTS ? MemberDigest::openSince() : '';
            $late = $open !== '' && $open <= date('Y-m-d', strtotime('-' . self::LATE_DAYS . ' days')) ? $open : '';
            $failed = max(0, (int) ($data['failed'] ?? 0));
            $runs[$run] = ['label' => $label, 'at' => (int) $data['at'], 'failed' => $failed, 'late' => $late, 'counts' => array_map(intval(...), (array) ($data['counts'] ?? [])), 'ok' => $failed === 0 && $late === ''];
        }

        return $runs;
    }

    /** Ergebnis in einem Satz für die Verwaltung. @param array{failed: int, late: string, counts: array<string, int>} $run */
    public static function describe(string $name, array $run): string
    {
        $count = static fn (string $key): int => $run['counts'][$key] ?? 0;
        $text = $name === self::TRIALS
            ? sprintf('%d abgelaufen, %d vorzeitig beendet, %d erinnert', $count('expired'), $count('closed'), $count('reminded'))
            : ($count('messages') === 1 ? '1 Person benachrichtigt' : $count('messages') . ' Personen benachrichtigt');
        if ($run['failed'] > 0) {
            $text .= $name === self::CONTENTS ? ', Lauf abgebrochen' : ', ' . $run['failed'] . ($run['failed'] === 1 ? ' Fehler' : ' Fehler insgesamt');
        }

        return $text . ($run['late'] !== '' ? ', im Rückstand seit ' . date('d.m.Y', (int) strtotime($run['late'])) : '') . '.';
    }
}
