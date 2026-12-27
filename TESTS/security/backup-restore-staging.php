<?php
/**
 * Audit 4.3 F7-4 (AP-433-04): Arbeitsverzeichnisse der Datei-Wiederherstellung in `BackupService`. Sie liegen im
 * CMS-Verzeichnis (rename() nur auf demselben Dateisystem), heißen seit 4.3.3 `.365cms_restore_stage_*` bzw.
 * `.365cms_restore_rollback_*`, haben 0700 und ab dem Anlegen `.htaccess` (jeder Zugriff verweigert) und `index.html`.
 * Reste abgebrochener Läufe: alte Staging-Verzeichnisse werden gelöscht, Rückfall-Verzeichnisse mit Inhalt nie (gesperrt
 * und gemeldet), leere alte Rückfall-Verzeichnisse gelöscht. Den Durchlauf gegen MariaDB prüft `TESTS/backup-restore`, die
 * Webserver-Regeln `webserver-rules.php`. Ohne Datenbank. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('Audit 4.3 F7-4: Restore-Arbeitsverzeichnisse geschützt angelegt, Reste aufgeräumt und gemeldet', static function (): void {
    $service = (new \ReflectionClass(\CMS\Services\BackupService::class))->newInstanceWithoutConstructor();
    $call = static fn (string $method, mixed ...$arguments): mixed => (new \ReflectionMethod($service, $method))->invoke($service, ...$arguments);
    $denyAll = (string) (new \ReflectionClassConstant(\CMS\Services\BackupService::class, 'BACKUP_HTACCESS_CONTENT'))->getValue();
    $dir = sys_get_temp_dir() . '/cms-restore-stage-' . bin2hex(random_bytes(4));
    mkdir($dir, 0755);
    $hex = static fn (): string => bin2hex(random_bytes(8));
    $old = time() - 7 * 3600;

    try {
        // Anlegen: Punkt-Name, 0700, Sperrdatei und index.html.
        foreach (['.365cms_restore_stage_', '.365cms_restore_rollback_'] as $prefix) {
            $path = (string) $call('createProtectedRestoreDirectory', $dir, $prefix);
            $label = rtrim($prefix, '_');
            T::check(preg_match('/^\.365cms_restore_(stage|rollback)_[a-f0-9]{16}$/', basename($path)) === 1 && dirname($path) === $dir, $label . ': versteckter Name im übergebenen Verzeichnis', $path);
            T::same(0700, fileperms($path) & 0777, $label . ': Rechte 0700');
            T::check((string) @file_get_contents($path . '/.htaccess') === $denyAll && str_contains($denyAll, 'Require all denied'), $label . ': .htaccess verweigert jeden Zugriff');
            T::check(is_file($path . '/index.html'), $label . ': leere index.html');
            $call('removeDirectory', $path);
        }

        // Reste: alte und frische Staging-Verzeichnisse (mit und ohne Punkt), Rückfall-Verzeichnisse mit und ohne Inhalt,
        // ein fremder Name und ein symbolischer Link mit passendem Namen.
        $mk = static function (string $name, array $files = [], bool $aged = true) use ($dir, $old): string {
            $path = $dir . '/' . $name;
            mkdir($path, 0755, true);
            foreach ($files as $relative => $content) {
                @mkdir(dirname($path . '/' . $relative), 0755, true);
                file_put_contents($path . '/' . $relative, $content);
            }
            if ($aged) {
                touch($path, $old);
            }

            return $name;
        };
        $legacyStage = $mk('365cms_restore_stage_' . $hex(), ['uploads/member/a.pdf' => 'privat']);
        $oldStage = $mk('.365cms_restore_stage_' . $hex(), ['archive/uploads/b.jpg' => 'b']);
        $freshStage = $mk('.365cms_restore_stage_' . $hex(), ['archive/uploads/c.jpg' => 'c'], false);
        $legacyRollback = $mk('365cms_restore_rollback_' . $hex(), ['uploads/a.jpg' => 'einzige Kopie']);
        $emptyRollback = $mk('365cms_restore_rollback_' . $hex(), ['.htaccess' => $denyAll]);
        $freshEmptyRollback = $mk('.365cms_restore_rollback_' . $hex(), [], false);
        $foreign = $mk('365cms_restore_notes', ['notiz.txt' => 'fremd']);
        $target = $mk('ziel', ['datei.txt' => 'bleibt']);
        $link = '.365cms_restore_stage_' . $hex();
        symlink($dir . '/' . $target, $dir . '/' . $link);
        // touch() oben hat die Verzeichniszeit gesetzt; Dateien darin ändern sie nicht mehr.
        clearstatcache();

        T::same(3, $call('countRestoreLeftovers', $dir), 'Zählung vorher: zwei alte Staging-Verzeichnisse und ein Rückfall-Verzeichnis mit Inhalt');

        $result = (array) $call('cleanupStaleRestoreDirectories', $dir);
        clearstatcache();
        $exists = static fn (string $name): bool => is_dir($dir . '/' . $name) && !is_link($dir . '/' . $name);
        T::same([false, false, true], [$exists($legacyStage), $exists($oldStage), $exists($freshStage)], 'alte Staging-Verzeichnisse (mit und ohne Punkt) gelöscht, frisches bleibt');
        T::same('einzige Kopie', (string) @file_get_contents($dir . '/' . $legacyRollback . '/uploads/a.jpg'), 'Rückfall-Verzeichnis mit Inhalt bleibt byte-gleich');
        T::check((string) @file_get_contents($dir . '/' . $legacyRollback . '/.htaccess') === $denyAll && is_file($dir . '/' . $legacyRollback . '/index.html'), 'Rückfall-Verzeichnis aus 4.3.2 nachträglich gesperrt (.htaccess, index.html)');
        T::same(0700, fileperms($dir . '/' . $legacyRollback) & 0777, 'Rückfall-Verzeichnis auf 0700 gesetzt');
        T::same([$legacyRollback], $result['rollback'] ?? null, 'Ergebnis meldet das Rückfall-Verzeichnis');
        T::same([false, true], [$exists($emptyRollback), $exists($freshEmptyRollback)], 'altes leeres Rückfall-Verzeichnis gelöscht, frisches bleibt');
        T::check($exists($foreign) && is_file($dir . '/' . $foreign . '/notiz.txt'), 'fremder Name bleibt unberührt');
        T::check(is_link($dir . '/' . $link) && is_file($dir . '/' . $target . '/datei.txt'), 'symbolischer Link und sein Ziel bleiben unberührt');
        T::same(1, $call('countRestoreLeftovers', $dir), 'Zählung danach: nur das Rückfall-Verzeichnis mit Inhalt');
        T::same([], $call('cleanupStaleRestoreDirectories', $dir . '/gibt-es-nicht')['removed'] ?? null, 'fehlendes Verzeichnis: nichts zu tun, keine Ausnahme');
    } finally {
        $call('removeDirectory', $dir);
        @unlink($dir . '/' . ($link ?? ''));
        @rmdir($dir);
    }

    // Gescheitertes Zurückverschieben: das Rückfall-Verzeichnis wird nur gelöscht, wenn keines der verschobenen Live-Verzeichnisse
    // mehr darin liegt (Quelltext; den Ablauf selbst erzwingt nur ein Fehler des Dateisystems).
    $source = (string) file_get_contents(ABSPATH . 'core/Services/BackupService.php');
    T::check(
        preg_match('/\$stranded = array_values\(array_filter\(\$backedUpTargets, [^;]*file_exists\(\$rollbackRoot[^;]*;\s*if \(\$stranded === \[\]\) \{\s*\$this->removeDirectory\(\$rollbackRoot\);/', $source) === 1,
        'Rückfall-Verzeichnis mit verbliebenen Live-Daten wird nach einem Fehler nicht gelöscht'
    );
    $start = strpos($source, 'foreach (array_reverse($restoredTargets) as $entry)');
    $end = $start === false ? false : strpos($source, "\n    }\n", $start);
    $tail = $start === false || $end === false ? '' : substr($source, $start, $end - $start);
    T::same(2, substr_count($tail, '$this->removeDirectory($rollbackRoot);'), 'ab dem Fehlerpfad des Verschiebens nur zwei Löschaufrufe: der geprüfte und der nach Erfolg');
});
