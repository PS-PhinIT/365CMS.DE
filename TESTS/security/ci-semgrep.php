<?php
/**
 * Audit 4.2.0 (AP-15.7, 13.12.2026): bewertete Semgrep-Funde sind an der Fundstelle mit Regel und Begründung markiert.
 * Quelltext-Vertrag ohne Datenbank; eingebunden von TESTS/security/run.php.
 */

declare(strict_types=1);

// Prüfung „Semgrep-Job blockiert bei Funden“ entfernt: .github/workflows/security.yml wurde am 27.12.2026 (a48e4ba) gelöscht.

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
