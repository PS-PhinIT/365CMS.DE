<?php
/**
 * 4.3.4 (NEW-UM-03): Der Installer nimmt in Schritt 5 die Betriebssperre `schema`, bevor er config/app.php schreibt, und gibt
 * sie in `finally` frei. Sonst bootet ein gleichzeitiger Request den Core gegen die halb angelegte Datenbank und legt neben
 * dem Installer-Konto ein Konto „admin“ mit Zufallspasswort an. Das Verhalten mit echter Datenbank prüft die Suite
 * schema-upgrade (Fall „NEW-UM-03“). Quelltextprüfung, wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('NEW-UM-03: Installer Schritt 5 unter der Sperre schema (Quelltext)', static function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/install/InstallerController.php');
    $start = (int) strpos($source, 'private function handleAdminStep(): void');
    $step = substr($source, $start, (int) strpos($source, 'private function renderSuccess()', $start) - $start);
    $lockAt = strpos($step, '$schemaLock = $this->acquireInstallSchemaLock();');
    T::check($lockAt !== false && $lockAt < (int) strpos($step, '$this->service->createConfigFile('), 'Sperre vor createConfigFile()');
    T::check($lockAt !== false && $lockAt < (int) strpos($step, '$this->service->createDatabaseTables(') && $lockAt < (int) strpos($step, '$this->service->createAdminUser('), 'Sperre vor Tabellen und Admin');
    T::check(str_contains($step, "} finally {\n                    \$schemaLock?->release();"), 'Freigabe in finally');
    T::check(strpos($step, 'clearSchemaManagerFlagFile();') < strpos($step, '$schemaLock?->release();'), 'Flag-Datei vor der Freigabe gelöscht');
    T::check(str_contains($step, 'läuft bereits'), 'zweiter Lauf meldet „läuft bereits“');
    $helper = substr($source, (int) strpos($source, 'private function acquireInstallSchemaLock()'), 1500);
    T::check(str_contains($helper, "JobLock::acquire('schema'"), 'Sperrname schema wie Datenbank-Update und Start-Migration');
    foreach (['JobLockException', 'OpsContext', 'JobLock'] as $class) {
        T::check(str_contains($helper, "'" . $class . "'") && is_file(dirname(__DIR__, 2) . '/CMS/core/Ops/' . $class . '.php'), "lädt core/Ops/{$class}.php (Installer ohne Autoloader)");
    }
});
