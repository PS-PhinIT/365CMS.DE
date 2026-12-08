<?php
/**
 * Audit 4.2.0 (AP-15, Punkt 15.3): Logdateien enthalten keine vollen Client-IP-Adressen. Die Ratenbegrenzung bei
 * Passwort-Reset und E-Mail-Bestätigung schreibt die Adresse gekürzt (wie Seitenaufrufe); volle Adressen stehen nur
 * im Sicherheitsprotokoll (7 Tage) und in der Ratenbegrenzung selbst. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Services\TrackingService;

T::run('AP-15 / 15.3: Rate-Limit-Meldungen loggen die Client-IP nur gekürzt', static function (): void {
    $root = dirname(__DIR__, 2) . '/CMS/';
    foreach (['core/Services/CmsAuthPageService.php' => 4, 'core/Services/EmailChangeService.php' => 1, 'core/Services/EmailVerificationService.php' => 1] as $file => $expected) {
        $source = (string) file_get_contents($root . $file);
        preg_match_all('/->logger->warning\([^;]*?\'ip\' => ([^,\]\n]+)/s', $source, $matches);
        T::same($expected, count($matches[1]), $file . ': erwartete Anzahl Rate-Limit-Meldungen mit IP');
        foreach ($matches[1] as $value) {
            T::same('TrackingService::anonymizeIp($clientIp)', trim($value), $file . ': IP im Log gekürzt');
        }
    }
    T::same(['203.0.113.0', '2001:db8:85a3::'], [TrackingService::anonymizeIp('203.0.113.77'), TrackingService::anonymizeIp('2001:db8:85a3:8d3:1319:8a2e:370:7348')], 'Kürzung: IPv4 letztes Oktett, IPv6 48 Bit');
});
