<?php
/**
 * Audit 4.2.0 (AP-15.7, 13.12.2026): Semgrep ist in der CI blockierend, bewertete Funde sind an der Fundstelle
 * mit Regel und Begründung markiert. Quelltext-Vertrag ohne Datenbank; eingebunden von TESTS/security/run.php.
 */

declare(strict_types=1);

T::run('AP-15.7: Semgrep-Job blockiert bei Funden', static function (): void {
    $workflow = (string) file_get_contents(dirname(ABSPATH) . '/.github/workflows/security.yml');
    $job = '';
    if (preg_match('/^  semgrep:\n(.*?)(?=^  [a-z][a-z0-9-]*:\n)/ms', $workflow, $m) === 1) {
        $job = $m[1];
    }
    T::check($job !== '', 'Job „semgrep“ gefunden');
    T::check(preg_match('/semgrep scan[^\n]*--error/', $job) === 1, 'semgrep scan läuft mit --error (Funde lassen den Job scheitern)');
    T::check(preg_match('/image:\s*semgrep\/semgrep:[0-9.]+@sha256:[0-9a-f]{64}/', $job) === 1, 'Semgrep-Image per Digest festgelegt');
    T::check(!str_contains($job, 'continue-on-error'), 'Job ohne continue-on-error');
    foreach (['p/php', 'p/javascript', 'p/secrets'] as $pack) {
        T::check(str_contains($job, '--config ' . $pack), 'Regelpaket ' . $pack);
    }
});

T::run('AP-15.7: Jede nosemgrep-Markierung nennt Regel und Begründung', static function (): void {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH, FilesystemIterator::SKIP_DOTS));
    $count = 0;
    $bad = [];
    foreach ($iterator as $file) {
        $path = $file->getPathname();
        if (!preg_match('/\.(php|js)$/', $path) || preg_match('#/(?:vendor|assets/(?!js/)[^/]+|uploads|cache|logs)/#', $path) === 1) {
            continue;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $no => $line) {
            if (!str_contains($line, 'nosemgrep')) {
                continue;
            }
            $count++;
            if (preg_match('/nosemgrep:\s*[a-z0-9]+(?:\.[a-z0-9-]+){3,}\s+--\s+\S.{8,}/', $line) !== 1) {
                $bad[] = substr($path, strlen(ABSPATH)) . ':' . ($no + 1);
            }
        }
    }
    T::check($count >= 54, 'bewertete Funde markiert (' . $count . ' Markierungen, erster blockierender Lauf: 54 Zeilen)');
    T::same([], $bad, 'keine Markierung ohne Regel-ID oder Begründung');
});
