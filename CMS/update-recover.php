<?php
/**
 * 365CMS – Wiederherstellung nach einem mitten im Tausch abgebrochenen Core-Update (4.3.4, Audit 4.2 AP-09.3 INFO-4)
 *
 *   php CMS/update-recover.php [--status]      Stand je Eintrag anzeigen (Standard, ändert nichts)
 *   php CMS/update-recover.php --rollback      alten Stand wiederherstellen (empfohlen)
 *   php CMS/update-recover.php --forward       neuen Stand fertig einsetzen
 *   Zusätzlich: --allow-root (wie cli.php und update.php), --json (Ausgabe als JSON)
 *
 * Grundlage ist das Tauschjournal `cache/.update-swap.json`, das UpdateService vor dem ersten rename() schreibt. Solange
 * es liegt, antworten index.php, cron.php, orders.php, cli.php und update.php mit 503 bzw. Exit 75; deshalb kann seit
 * dem Abbruch keine Migration gelaufen sein, und der Rückfall auf den alten Stand ist sicher.
 *
 * Bewusst ohne core/, Autoloader, Konfiguration und Datenbank: Beim Abbruch können Teile von core/ fehlen. Die Datei
 * liegt in jeder Version auf oberster Ebene und wird beim Core-Update als Datei atomar ersetzt. Nur für die
 * Kommandozeile; im Web antwortet sie mit 404, `.htaccess` und das nginx-Beispiel sperren sie zusätzlich.
 *
 * Exitcodes: 0 erledigt bzw. nichts zu tun, 1 Fehler (Journal bleibt liegen), 4 als root ohne --allow-root,
 * 64 unbekannte Option, 75 ein Update läuft noch (Sperre update-install belegt).
 *
 * Notausgang ohne Shell (nur FTP): Inhalt von `365cms_upd_backup_<hex>/root` (neben dem CMS-Verzeichnis; bei Updates von
 * Versionen bis 4.3.5 direkt im Ordner, ohne `root`) zurück nach CMS/ kopieren, danach `cache/.update-swap.json` und
 * `cache/.update.lock` löschen. Details: DOC/admin/system-settings/UPDATES.md.
 *
 * @package 365CMS
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    if (!isset($_SERVER['REQUEST_METHOD'])) {
        @file_put_contents('php://stderr', '365CMS: update-recover.php läuft nur mit dem CLI-Binary von PHP (aktiv: ' . PHP_SAPI . ').' . PHP_EOL);
        exit(1);
    }
    exit;
}

exit((static function (array $args): int {
    $root = rtrim(__DIR__, '/\\');
    $journalFile = $root . '/cache/.update-swap.json';
    $json = in_array('--json', $args, true);
    $known = ['--status', '--rollback', '--forward', '--allow-root', '--json', '--help', '-h'];
    $lines = [];
    $say = static function (string $line) use (&$lines, $json): void {
        $lines[] = $line;
        if (!$json) {
            fwrite(STDOUT, $line . PHP_EOL);
        }
    };
    $finish = static function (int $code, string $status, array $data = []) use (&$lines, $json): int {
        if ($json) {
            fwrite(STDOUT, (string) json_encode(['status' => $status, 'exit_code' => $code, 'messages' => $lines] + $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        }

        return $code;
    };

    foreach ($args as $arg) {
        if (!in_array($arg, $known, true)) {
            fwrite(STDERR, '365CMS: unbekannte Option ' . $arg . ' (erlaubt: --status, --rollback, --forward, --allow-root, --json)' . PHP_EOL);

            return 64;
        }
    }
    if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
        fwrite(STDOUT, "php update-recover.php [--status|--rollback|--forward] [--allow-root] [--json]\n");

        return 0;
    }
    $actions = array_values(array_intersect($args, ['--status', '--rollback', '--forward']));
    if (count($actions) > 1) {
        fwrite(STDERR, '365CMS: nur eine Aktion angeben (--status, --rollback oder --forward).' . PHP_EOL);

        return 64;
    }
    $action = $actions[0] ?? '--status';

    // root-Sperre wie cli.php und update.php: Als root angelegte Elternordner gehörten danach root.
    if (!in_array('--allow-root', $args, true)) {
        if (!function_exists('posix_geteuid')) {
            $say('Abgebrochen: Ohne die PHP-Erweiterung posix ist nicht feststellbar, ob das Skript als root läuft. Als Webserver-Benutzer mit --allow-root starten.');

            return $finish(4, 'root_unknown');
        }
        if (posix_geteuid() === 0) {
            $say('Abgebrochen: nicht als root ausführen (z. B. sudo -u www-data php CMS/update-recover.php), sonst --allow-root.');

            return $finish(4, 'root_denied');
        }
    }

    clearstatcache();
    if (!is_file($journalFile)) {
        $say('Kein unterbrochenes Core-Update gefunden (cache/.update-swap.json fehlt). Nichts zu tun.');
        if (is_file(__DIR__ . '/cache/.restore-journal.json')) {
            $say('Hinweis: Eine Wiederherstellung wurde mitten im Datenbank-Import abgebrochen. Stand: php CMS/cli.php status');
        }

        return $finish(0, 'clean');
    }
    $journal = json_decode((string) @file_get_contents($journalFile, false, null, 0, 1048576), true);

    // ---------------------------------------------------------------- Journal und Pfade streng prüfen
    $fail = static function (string $message) use ($say, $finish): int {
        $say('Fehler: ' . $message);
        $say('Nichts geändert; das Journal bleibt liegen. Notweg siehe DOC/admin/system-settings/UPDATES.md.');

        return $finish(1, 'error');
    };
    if (!is_array($journal) || ($journal['format'] ?? null) !== 1 || !is_array($journal['plan'] ?? null)) {
        return $fail('Tauschjournal unlesbar oder in unbekanntem Format.');
    }
    $realRoot = realpath($root);
    $parent = $realRoot === false ? '' : dirname($realRoot);
    $target = (string) ($journal['target'] ?? '');
    if ($realRoot === false || realpath($target) !== $realRoot) {
        return $fail('Das Journal gehört nicht zu diesem CMS-Verzeichnis.');
    }
    $sibling = static function (string $path, string $prefix) use ($parent): bool {
        // Nur direkte Geschwister des CMS-Verzeichnisses mit festem Präfix; kein Link, kein „..“.
        return dirname($path) === $parent && preg_match('/^' . preg_quote($prefix, '/') . '[0-9a-f]{16}\z/', basename($path)) === 1
            && !is_link($path);
    };
    $backup = (string) ($journal['backup'] ?? '');
    $stage = (string) ($journal['stage'] ?? '');
    $source = (string) ($journal['source'] ?? '');
    // Seit 4.3.6 (Audit FILES-08) liegen die alten Einträge in `<Rollback-Container>/root`; der Container trägt die Sperrdatei.
    // Journale bis 4.3.5 nennen den Container selbst.
    $backupContainer = basename($backup) === 'root' && !is_link($backup) ? dirname($backup) : $backup;
    if (!$sibling($backupContainer, '365cms_upd_backup_') || !$sibling($stage, '365cms_upd_stage_')) {
        return $fail('Rollback- oder Staging-Verzeichnis im Journal liegt nicht direkt neben dem CMS-Verzeichnis oder hat einen fremden Namen.');
    }
    $sourceRelative = $source === $stage ? '' : (str_starts_with($source, $stage . '/') ? substr($source, strlen($stage) + 1) : null);
    if ($sourceRelative === null || ($sourceRelative !== '' && preg_match('#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*\z#', $sourceRelative) !== 1)
        || in_array('..', explode('/', $sourceRelative), true) || in_array('.', explode('/', $sourceRelative), true)) {
        return $fail('Paketquelle im Journal liegt nicht im Staging-Verzeichnis.');
    }
    $runtime = ['backups', 'cache', 'config', 'config.php', 'logs', 'marketplace', 'private', 'uploads'];
    $validEntry = static function (mixed $entry) use ($runtime): bool {
        if (!is_string($entry) || $entry === '' || $entry === '.' || $entry === '..') {
            return false;
        }
        if (preg_match('#^(?:plugins|themes)/([A-Za-z0-9._-]+)\z#', $entry, $m) === 1) {
            return $m[1] !== '.' && $m[1] !== '..';
        }

        return preg_match('#^[A-Za-z0-9._-]+\z#', $entry) === 1 && !in_array($entry, $runtime, true);
    };
    $plan = [];
    foreach (['backup', 'copied', 'movein'] as $key) {
        $list = $journal['plan'][$key] ?? null;
        if (!is_array($list) || !array_is_list($list)) {
            return $fail('Plan im Journal unvollständig (' . $key . ').');
        }
        foreach ($list as $entry) {
            if (!$validEntry($entry)) {
                return $fail('Unzulässiger Eintrag im Plan: ' . (is_string($entry) ? $entry : gettype($entry)));
            }
        }
        $plan[$key] = array_values(array_unique($list));
    }
    if (array_diff($plan['copied'], $plan['movein']) !== []) {
        return $fail('Plan widersprüchlich (kopierte Datei ohne Einsetzen).');
    }
    $phase = (string) ($journal['phase'] ?? 'swapping');
    if (!in_array($phase, ['swapping', 'swapped'], true)) {
        return $fail('Unbekannte Phase im Journal: ' . $phase);
    }

    // ---------------------------------------------------------------- Sperre update-install muss frei sein
    $lockCandidates = array_unique(array_filter([
        (string) ($journal['lock_file'] ?? ''),
        $root . '/cache/locks/update-install.lock',
        $root . '/cache/.update-install.lock',
    ]));
    $held = [];
    foreach ($lockCandidates as $lockFile) {
        if (!in_array(basename($lockFile), ['update-install.lock', '.update-install.lock'], true) || !is_file($lockFile) || is_link($lockFile)) {
            continue;
        }
        $handle = @fopen($lockFile, 'r');
        if (!is_resource($handle)) {
            return $fail('Sperrdatei nicht lesbar: ' . $lockFile . ' (als Webserver-Benutzer ausführen).');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            $say('Ein Update-Prozess hält noch die Sperre update-install (PID laut Journal: ' . (int) ($journal['pid'] ?? 0) . '). Später erneut versuchen.');

            return $finish(75, 'busy');
        }
        $held[] = $handle;
    }

    // ---------------------------------------------------------------- Zustand je Eintrag
    $path = static fn (string $base, string $relative): string => $base . '/' . $relative;
    $exists = static fn (string $p): bool => file_exists($p) || is_link($p);
    $state = static function (string $entry) use ($plan, $target, $backup, $source, $path, $exists): string {
        $inTarget = $exists($path($target, $entry));
        $inBackup = $exists($path($backup, $entry));
        $inSource = $exists($path($source, $entry));
        if (in_array($entry, $plan['copied'], true)) {
            if ($inSource) {
                return 'alt (Kopie ' . ($inBackup ? 'gesichert' : 'fehlt') . ')';
            }

            return $inBackup || !$inTarget ? 'neu eingesetzt' : 'alt, Kopie schon zurückgeschoben (neue Fassung verworfen)';
        }
        $old = in_array($entry, $plan['backup'], true);
        $new = in_array($entry, $plan['movein'], true);

        return match (true) {
            $new && $inSource && $old && $inTarget && !$inBackup => 'alt, nicht angefasst',
            $new && $inSource && $old && !$inTarget && $inBackup => 'alt weggeschoben, neu nicht eingesetzt',
            $new && $inSource && !$old && !$inTarget => 'neu nicht eingesetzt',
            $new && !$inSource && $inTarget => 'neu eingesetzt',
            !$new && $old && $inTarget && !$inBackup => 'alt, nicht angefasst',
            !$new && $old && !$inTarget && $inBackup => 'alt weggeschoben',
            default => 'unklar (Ziel ' . ($inTarget ? 'ja' : 'nein') . ', Backup ' . ($inBackup ? 'ja' : 'nein') . ', Staging ' . ($inSource ? 'ja' : 'nein') . ')',
        };
    };
    $entries = array_values(array_unique([...$plan['backup'], ...$plan['movein']]));
    $states = [];
    foreach ($entries as $entry) {
        $states[$entry] = $state($entry);
    }

    $say('Unterbrochenes Core-Update ' . (string) ($journal['from_version'] ?? '?') . ' → ' . (string) ($journal['to_version'] ?? '?')
        . ', begonnen ' . (string) ($journal['started_at'] ?? '?') . ', Phase ' . $phase . '.');
    $say('Rollback-Verzeichnis: ' . $backup . (is_dir($backup) ? '' : ' (fehlt)'));
    $say('Staging-Verzeichnis: ' . $stage . (is_dir($stage) ? '' : ' (fehlt)'));
    if ($action === '--status') {
        foreach ($states as $entry => $text) {
            $say('  ' . $entry . ': ' . $text);
        }
        $say($phase === 'swapped'
            ? 'Der Tausch war vollständig; nur das Aufräumen fehlt. Weiter mit: php CMS/update-recover.php --forward'
            : 'Empfohlen: php CMS/update-recover.php --rollback (alter Stand). Alternativ --forward (neuer Stand, danach Datenbank-Update).');

        return $finish(0, 'pending', ['phase' => $phase, 'entries' => $states]);
    }
    if ($action === '--rollback' && $phase === 'swapped') {
        return $fail('Der Tausch war schon vollständig und das Rollback-Verzeichnis wird gerade gelöscht; nur --forward ist möglich.');
    }

    // ---------------------------------------------------------------- Ausführen
    $move = static function (string $from, string $to) use ($exists): bool {
        $parentDir = dirname($to);
        if (!is_dir($parentDir) && !@mkdir($parentDir, 0755, true) && !is_dir($parentDir)) {
            return false;
        }

        return !$exists($to) && @rename($from, $to);
    };
    $errors = [];
    if ($action === '--rollback') {
        // 1. Neue Einträge zurück ins Staging, ersetzte Einstiegsdateien aus der Kopie zurück.
        foreach (array_reverse($plan['movein']) as $entry) {
            $inTarget = $path($target, $entry);
            $inBackup = $path($backup, $entry);
            $inSource = $path($source, $entry);
            if (in_array($entry, $plan['copied'], true)) {
                if ($exists($inSource)) {
                    @unlink($inBackup);   // alte Datei noch im Ziel, Kopie (evtl. unvollständig) unnötig
                } elseif (is_file($inBackup)) {
                    if (!@rename($inBackup, $inTarget)) {
                        $errors[] = 'Einstiegsdatei nicht wiederherstellbar: ' . $entry;
                    }
                } elseif (!is_file($inTarget) || is_link($inTarget)) {
                    $errors[] = 'Einstiegsdatei nicht wiederherstellbar: ' . $entry;
                }
                // Weder Staging noch Kopie, Datei im Ziel: Die Kopie wurde schon zurückgeschoben (der Rückfall im Updater
                // scheiterte nur am Zurückschieben der neuen Datei ins Staging, oder ein früherer Lauf dieses Skripts brach
                // danach ab). Die Kopie entsteht vor dem rename() der neuen Datei; im Ziel steht damit die alte Fassung.
                continue;
            }
            $wasOld = in_array($entry, $plan['backup'], true);
            if ($exists($inTarget) && !$exists($inSource) && (!$wasOld || $exists($inBackup))) {
                if (!$move($inTarget, $inSource)) {
                    $errors[] = 'Neuer Eintrag nicht ins Staging zurückverschiebbar: ' . $entry;
                }
            }
        }
        // 2. Alte Einträge aus dem Rollback-Verzeichnis zurück.
        foreach (array_reverse($plan['backup']) as $entry) {
            $inBackup = $path($backup, $entry);
            if (!$exists($inBackup)) {
                continue;
            }
            if (!$move($inBackup, $path($target, $entry))) {
                $errors[] = 'Alter Eintrag nicht wiederherstellbar: ' . $entry;
            }
        }
    } else {
        // --forward: 1. Noch nicht weggeschobene alte Einträge wegschieben.
        foreach ($plan['backup'] as $entry) {
            $inTarget = $path($target, $entry);
            $isNew = in_array($entry, $plan['movein'], true);
            if ($exists($inTarget) && !$exists($path($backup, $entry)) && (!$isNew || $exists($path($source, $entry)))) {
                if (!$move($inTarget, $path($backup, $entry))) {
                    $errors[] = 'Alter Eintrag nicht wegschiebbar: ' . $entry;
                }
            }
        }
        // 2. Verbliebene neue Einträge einsetzen (Einstiegsdateien per rename() über die alte Datei).
        foreach ($plan['movein'] as $entry) {
            $inSource = $path($source, $entry);
            if (!$exists($inSource)) {
                continue;
            }
            // 4.5.1: Die alte Einstiegsdatei zuerst sichern (evtl. unvollständige Kopie ersetzen), sonst ginge eine angepasste verloren.
            if (in_array($entry, $plan['copied'], true) && is_file($path($target, $entry)) && !@copy($path($target, $entry), $path($backup, $entry))) {
                $errors[] = 'Alte Einstiegsdatei nicht sicherbar: ' . $entry;
                continue;
            }
            $ok = in_array($entry, $plan['copied'], true)
                ? @rename($inSource, $path($target, $entry))
                : $move($inSource, $path($target, $entry));
            if (!$ok) {
                $errors[] = 'Neuer Eintrag nicht einsetzbar: ' . $entry;
            }
        }
    }

    // Prüfen, ob der Zielstand vollständig ist.
    clearstatcache();
    foreach ($entries as $entry) {
        $expected = $action === '--rollback'
            ? (in_array($entry, $plan['backup'], true) || in_array($entry, $plan['copied'], true))
            : in_array($entry, $plan['movein'], true);
        if ($expected && !$exists($path($target, $entry))) {
            $errors[] = 'Fehlt danach im CMS-Verzeichnis: ' . $entry;
        } elseif (!$expected && $action === '--rollback' && $exists($path($target, $entry))) {
            $errors[] = 'Neuer Eintrag liegt danach noch im CMS-Verzeichnis: ' . $entry;
        }
    }
    if ($errors !== []) {
        foreach (array_unique($errors) as $error) {
            $say('Fehler: ' . $error);
        }
        $say('Nicht abgeschlossen; das Journal bleibt liegen (Website weiter gesperrt). Rechte prüfen (als Webserver-Benutzer ausführen) und erneut starten.');

        return $finish(1, 'error', ['errors' => array_values(array_unique($errors))]);
    }

    // Aufräumen: Journal und Wartungssperre, danach Rollback und Staging.
    $removeTree = static function (string $dir) use (&$removeTree): void {
        foreach (is_dir($dir) && !is_link($dir) ? (scandir($dir) ?: []) : [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $item = $dir . '/' . $entry;
            is_dir($item) && !is_link($item) ? $removeTree($item) : @unlink($item);
        }
        is_link($dir) ? @unlink($dir) : @rmdir($dir);
    };
    // 4.5.1: Eigene und geänderte Dateien aus dem alten Stand sichern, bevor er gelöscht wird (wie der Updater). Der neue Core ist
    // hier vollständig; die Klasse braucht weder Autoloader noch Datenbank. Gelingt es nicht, bleibt der alte Stand liegen.
    $ownFiles = null;
    $keepBackup = false;
    if ($action === '--forward' && is_dir($backup)) {
        try {
            defined('ABSPATH') || define('ABSPATH', $root . '/');
            require_once $root . '/core/Services/Update/OwnFileKeeper.php';
            $keeper = CMS\Services\Update\OwnFileKeeper::class;
            $list = $keeper::readList($backup);
            $ownFiles = $keeper::store($target, $backup, $keeper::collect($backup, $target, $list), '', [
                'label' => '365CMS-' . (string) ($journal['from_version'] ?? ''),
                'from_version' => (string) ($journal['from_version'] ?? ''),
                'to_version' => (string) ($journal['to_version'] ?? ''),
                'list' => $list !== [],
            ]);
            if ($ownFiles !== null) {
                $say($keeper::describe($ownFiles));
            }
        } catch (Throwable $e) {
            $keepBackup = true;
            $say('Hinweis: Eigene Dateien ließen sich nicht sichern (' . $e->getMessage() . '). Der alte Stand bleibt in ' . $backupContainer . '. Prüfe ihn und lösche ihn danach von Hand.');
        }
    }
    if (!@unlink($journalFile)) {
        return $fail('Tauschjournal konnte nicht gelöscht werden: ' . $journalFile);
    }
    @unlink($root . '/cache/.update.lock');
    if (!$keepBackup) {
        $removeTree($backupContainer);
    }
    $removeTree($stage);
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    foreach ($held as $handle) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
    $say($action === '--rollback'
        ? 'Alter Stand wiederhergestellt. Die Website ist wieder erreichbar; das Update kann erneut gestartet werden. Der OPcache des Webservers wird erst mit dessen Neustart (bzw. PHP-FPM-Reload) sicher geleert.'
        : 'Neuer Stand eingesetzt. Jetzt das Datenbank-Update ausführen (php CMS/cli.php schema:update) und den PHP-FPM-Dienst neu laden.');

    return $finish(0, $action === '--rollback' ? 'rolled_back' : 'forwarded', $ownFiles !== null ? ['own_files' => $ownFiles['path']] : []);
})(array_slice($_SERVER['argv'] ?? [], 1)));
