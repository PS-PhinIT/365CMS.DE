<?php
/**
 * Audit 4.2.0 (AP-17, Punkt 17.3): Das Sicherheitsprotokoll (`security_log`, IP und Browserkennung von Abweisungen)
 * hat eine Löschfrist im täglichen Löschlauf. Vorher löschte nur die Firewall nach 7 Tagen, und nur solange sie
 * eingeschaltet war; Antispam, Formulare und Community schreiben aber auch ohne Firewall hinein.
 * Ohne Datenbank. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-17 / 17.3: Sicherheitsprotokoll hat eine Löschfrist unabhängig von der Firewall', static function (): void {
    $class = \CMS\Services\DataRetentionService::class;
    T::same(7, $class::DEFAULT_RETENTION_DAYS['security_log'] ?? null, 'Standardfrist 7 Tage (wie bisher die Firewall)');
    $columns = (new ReflectionClassConstant($class, 'TABLE_DATE_COLUMNS'))->getValue();
    T::same('created_at', $columns['security_log'] ?? null, 'run() löscht die Tabelle über created_at');

    $service = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    T::check(array_key_exists('security_log', $service->getRetentionDays()), 'Frist über cms_data_retention_days einstellbar');
    T::check(array_key_exists('security_log', $service->getRules()), 'Regel erscheint unter Rechtliches → Löschfristen');

    // Schreiber ohne Firewall-Bezug: daher darf die Löschung nicht an der Firewall hängen
    foreach (['core/Services/AntispamService.php', 'core/Services/Forms/FormSpamGuard.php', 'core/Services/Community/Service/ContentGuard.php'] as $writer) {
        $source = (string) file_get_contents(ABSPATH . $writer);
        T::check(str_contains($source, "insert('security_log'") || str_contains($source, "security_log ("), $writer . ' schreibt ins Sicherheitsprotokoll');
    }
});
