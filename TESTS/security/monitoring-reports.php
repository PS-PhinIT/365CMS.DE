<?php
/**
 * Audit 4.2.0 (AP-18, Punkt 18.5): Monitoring-, Status- und Fehlerberichte ohne Datenabfluss.
 * - Sicherheitsalarm-Mail: IP-Adressen gekürzt, auch in komprimierter IPv6-Schreibweise.
 * - Diagnosebericht (ZIP-Export): E-Mail-Adressen und IP-Adressen aus Logzeilen gekürzt, Geheimnisse weiter redigiert.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Services\SecurityAlertService;

T::run('AP-18 / 18.5: Sicherheitsalarm-Mail kürzt IP-Adressen (auch komprimiertes IPv6)', static function (): void {
    $service = (new ReflectionClass(SecurityAlertService::class))->newInstanceWithoutConstructor();
    $mask = static fn (string $ip): string => (string) (new ReflectionMethod(SecurityAlertService::class, 'maskIpAddress'))->invoke($service, $ip);

    T::same('203.0.113.0', $mask('203.0.113.77'), 'IPv4: letztes Oktett ersetzt (zentral über TrackingService::anonymizeIp)');
    T::same('2001:db8:85a3::', $mask('2001:db8:85a3:8d3:1319:8a2e:370:7348'), 'IPv6 ausgeschrieben: 48 Bit');
    foreach (['2001:db8::1', '2001:db8::abcd:1234', '2a02:8070::77', 'fe80::1:2:3:4'] as $ip) {
        $masked = $mask($ip);
        $tail = substr($ip, strrpos($ip, ':') + 1);
        T::check(!str_contains($masked, $ip) && !str_ends_with(rtrim($masked, ':x'), ':' . $tail), 'IPv6 komprimiert ' . $ip . ': Schnittstellenteil nicht in der Mail', $masked);
        T::check(str_ends_with($masked, '::'), 'IPv6 komprimiert ' . $ip . ': auf 48 Bit gekürzt', $masked);
    }
    T::same('unbekannt', $mask('kein-ip'), 'ungültige Adresse');
});

T::run('AP-18 / 18.5: Diagnosebericht kürzt E-Mail- und IP-Adressen aus Logzeilen', static function (): void {
    require_once ABSPATH . 'admin/modules/system/SystemInfoModule.php';
    $module = (new ReflectionClass(\SystemInfoModule::class))->newInstanceWithoutConstructor();
    $redact = static fn (mixed $value): mixed => (new ReflectionMethod(\SystemInfoModule::class, 'redactDiagnosticExportData'))->invoke($module, $value);

    $report = $redact([
        'logs' => [
            'recent_cms_logs' => [[
                'file' => 'auth-2026-12-08.log',
                'entries' => [
                    ['message' => 'Passwort-Reset wegen Rate-Limit geblockt. {"ip":"203.0.113.0","email":"anna.muster@example.org"}'],
                    ['message' => 'Legacy media-proxy route used; redirecting to member media. {"remote_addr":"198.51.100.23"}'],
                    ['message' => 'Web-Cron mit Query-Token ohne HTTPS. {"remote_addr":"2001:db8:85a3:8d3:1319:8a2e:370:7348"}'],
                    ['message' => 'Kurz: 2001:db8::1. Ende'],
                    ['message' => 'Cron-URL https://example.org/cron.php?task=all&token=geheim123'],
                ],
            ]],
        ],
        'system_info' => ['mysql_version' => '10.11.6-MariaDB', 'php' => '8.4.1', 'zeit' => '2026-12-08 14:30:00', 'klasse' => 'CMS\\Database::instance'],
        'cron_status' => ['smtp_password' => 'xyz'],
    ]);
    $json = (string) json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    foreach (['anna.muster@example.org', '198.51.100.23', '8a2e:370:7348', '2001:db8::1', 'geheim123', 'xyz'] as $leak) {
        T::check(!str_contains($json, $leak), 'nicht im Bericht: ' . $leak, $json);
    }
    T::check(str_contains($json, '***@example.org'), 'E-Mail: Domain bleibt für die Fehlersuche lesbar');
    T::check(str_contains($json, '198.51.100.0') && str_contains($json, '2001:db8:85a3::'), 'IP-Adressen wie in den Seitenaufrufen gekürzt');
    T::check(str_contains($json, '2001:db8::. Ende'), 'IPv6 am Satzende gekürzt, Satzzeichen bleibt');
    T::same(['mysql_version' => '10.11.6-MariaDB', 'php' => '8.4.1', 'zeit' => '2026-12-08 14:30:00', 'klasse' => 'CMS\\Database::instance'], $report['system_info'], 'Versionen, Zeitangaben und Klassennamen unverändert');
});
