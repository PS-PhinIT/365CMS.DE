<?php
/**
 * Funde des Audits zu 4.4.6, je Bereich eine Datei unter `teile/`. Jeder Teil startet bei Bedarf eine eigene Website.
 *
 *   php TESTS/release-4.4.6/run.php              alle Teile
 *   php TESTS/release-4.4.6/run.php anmeldung    nur dieser Teil
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
$only = array_values(array_filter(array_slice($argv ?? [], 1), static fn (string $arg): bool => !str_starts_with($arg, '-')));

$assertCleanLogs = static function (LiveSite $site): void {
    $errors = preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: [];
    T::same('', trim(implode("\n", $errors)), 'Protokolle ohne Fehler');
};

foreach (glob(__DIR__ . '/teile/*.php') ?: [] as $partFile) {
    if ($only === [] || in_array(basename($partFile, '.php'), $only, true)) {
        // Eigener Gültigkeitsbereich je Teil: Die Website eines Teils endet mit ihm nicht, ihre Variablen aber schon.
        (static function (string $partFile) use ($assertCleanLogs): void {
            require $partFile;
        })($partFile);
    }
}

T::finish();
