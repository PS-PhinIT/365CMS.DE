<?php
/**
 * Audit 4.2.0 (AP-20.5, INFO-3), seit 4.3.4: Fehlertexte von Gegenstellen (SMTP, Azure/Entra, Stripe, Mollie,
 * Webhook-Empfänger) werden vor dem Speichern mit einer gemeinsamen Maske bereinigt (`Ops\Redactor::foreignText()`).
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Ops\Redactor;

/** Laborgeheimnisse, die in keinem gespeicherten Fremdtext stehen dürfen. */
const FT_SECRETS = ['Hunter2LAB', 'LAB-SECRET-42', 'LAB-SECRET-43', 'mailer@example.org', 'eyJhbGciOiJIUzI1NiJ9', 'MIIBOgIBAAJBAK', 'LAB-BEARER-44', '203.0.113.77', 'live_LAB123'];

/** @return array<string, string> */
function ftSamples(): array
{
    return [
        'smtp535' => 'Failed to authenticate on SMTP server with username "mailer@example.org" using the following authenticators: "LOGIN". '
            . 'Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 5.7.8 auth failed password=Hunter2LAB".".',
        'azure' => 'Azure OAuth2 Fehler (401): AADSTS7000215: Invalid client secret provided. client_secret=LAB-SECRET-42 Trace ID: abc',
        'json' => '{"error":"invalid_client","client_secret":"LAB-SECRET-43"}',
        'jwt' => 'token rejected eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NSJ9.c2lnbmF0dXJl',
        'pem' => "key -----BEGIN RSA PRIVATE KEY-----\nMIIBOgIBAAJBAKj34GkxFhD90vcNLYLInFEX6Ppy1tPf9Cnzj4p4WGeKLs1Pt8Qu\n-----END RSA PRIVATE KEY----- end",
        'bearer' => "Request failed\r\nAuthorization: Bearer LAB-BEARER-44\r\nHost: api.example.net",
        'ip' => 'connect() to 203.0.113.77:443 failed (Connection refused)',
        'mollie' => "Mollie: api_key=live_LAB123\r\nX",
    ];
}

T::run('AP-20.5 INFO-3: Fremdtexte werden vor dem Speichern einheitlich maskiert', static function (): void {
    // (a) Die Maske selbst.
    foreach (ftSamples() as $name => $sample) {
        $masked = Redactor::foreignText($sample);
        $leaks = array_values(array_filter(FT_SECRETS, static fn (string $secret): bool => str_contains($masked, $secret)));
        T::same([], $leaks, 'foreignText(' . $name . '): kein Geheimnis im Ergebnis', $masked);
        T::check(preg_match('/[\x00-\x1F\x7F]/', $masked) !== 1, 'foreignText(' . $name . '): eine Zeile ohne Steuerzeichen');
        T::same($masked, Redactor::foreignText($masked), 'foreignText(' . $name . '): idempotent');
    }
    T::check(str_contains(Redactor::foreignText(ftSamples()['azure']), 'AADSTS7000215: Invalid client secret provided. client_secret=[entfernt]'), 'Fehlercode und Text bleiben lesbar, das Geheimnis ist [entfernt]');
    T::same('Mollie: api_key=[entfernt] X', Redactor::foreignText(ftSamples()['mollie']), 'CR/LF werden zu Leerzeichen');
    T::same('a b [31m c d', Redactor::foreignText("a\x07b\x1b[31m c\u{202E}d"), 'BEL, ESC und Bidi-Steuerzeichen werden zu Leerzeichen');
    T::same('connect() to [entfernt]:443 failed', Redactor::foreignText('connect() to 203.0.113.77:443 failed'), 'IPv4 mit Port: Adresse maskiert, Port lesbar');
    T::check(mb_check_encoding(Redactor::foreignText("kaputt \xC3\x28 \xFF Text"), 'UTF-8'), 'ungültiges UTF-8 wird ersetzt');
    foreach (['HTTP 500', 'Speicher meldet AccessDenied (HTTP 403).', 'token_endpoint_unreachable', 'MariaDB 10.11.6 um 12:30:45', 'Die Empfänger-Adresse wurde vom Mail-Transport abgelehnt.'] as $plain) {
        T::same($plain, Redactor::foreignText($plain), 'unverändert: ' . $plain);
    }
    // Länge: gekürzt wird erst nach dem Maskieren; ein Geheimnis kurz vor der Grenze bleibt maskiert.
    $long = str_repeat('x', 290) . ' password=Hunter2LAB-und-noch-mehr ' . str_repeat('y', 500);
    $cut = Redactor::foreignText($long, 300);
    T::check(mb_strlen($cut) <= 300 && !str_contains($cut, 'Hunter') && !str_contains($cut, 'Hun'), 'Geheimnis an der Längengrenze bleibt maskiert, Ergebnis ≤ 300 Zeichen', $cut);
    T::same(500, mb_strlen(Redactor::foreignText(str_repeat('ä', 2000))), 'Standardlänge 500 Zeichen (Multibyte)');
    $huge = str_repeat('a', Redactor::FOREIGN_TEXT_INPUT_LIMIT * 4) . ' password=Hunter2LAB';
    $started = microtime(true);
    T::same(4000, strlen(Redactor::foreignText($huge, 4000)), 'sehr lange Eingabe wird vorab begrenzt');
    T::check(microtime(true) - $started < 1.0, 'Vorab-Begrenzung hält die Laufzeit klein');
    T::same('', Redactor::foreignText(" \r\n\t "), 'nur Leerraum ergibt einen leeren Text');

    // (b) Die Senken nutzen die Maske (Reflection wie im Repro).
    $mail = (new ReflectionClass(CMS\Services\MailService::class))->newInstanceWithoutConstructor();
    $queue = (new ReflectionClass(CMS\Services\MailQueueService::class))->newInstanceWithoutConstructor();
    $azure = (new ReflectionClass(CMS\Services\AzureMailTokenProvider::class))->newInstanceWithoutConstructor();
    $sinks = [
        'MailService::sanitizeErrorMessage (mail_log.error_message)' => static fn (string $s): string => (new ReflectionMethod($mail, 'sanitizeErrorMessage'))->invoke($mail, $s),
        'MailQueueService::truncateError (mail_queue.last_error)' => static fn (string $s): string => (new ReflectionMethod($queue, 'truncateError'))->invoke($queue, $s),
        'AzureMailTokenProvider::sanitizeRemoteMessage' => static fn (string $s): string => (new ReflectionMethod($azure, 'sanitizeRemoteMessage'))->invoke($azure, $s),
        'WebhookService::cleanError (webhook_deliveries.last_error)' => static fn (string $s): string => (new ReflectionMethod(CMS\Services\Webhooks\WebhookService::class, 'cleanError'))->invoke(null, $s),
    ];
    foreach ($sinks as $label => $sink) {
        $leaks = [];
        foreach (ftSamples() as $sample) {
            $out = $sink($sample);
            foreach (FT_SECRETS as $secret) {
                if (str_contains($out, $secret)) {
                    $leaks[] = $secret;
                }
            }
            T::check(preg_match('/[\x00-\x1F\x7F]/', $out) !== 1, $label . ': ohne Steuerzeichen');
        }
        T::same([], array_values(array_unique($leaks)), $label . ': keine Laborgeheimnisse');
    }
    T::same('Unbekannter Mail-Queue-Fehler', (new ReflectionMethod($queue, 'truncateError'))->invoke($queue, " \r\n"), 'leerer Queue-Fehler: Ersatztext wie bisher');
    T::same('Unbekannter Azure-Fehler', (new ReflectionMethod($azure, 'sanitizeRemoteMessage'))->invoke($azure, "\r\n"), 'leerer Azure-Fehler: Ersatztext wie bisher');
    T::check(mb_strlen((new ReflectionMethod($azure, 'sanitizeRemoteMessage'))->invoke($azure, str_repeat('z', 999))) <= 180, 'Azure-Fehlertext höchstens 180 Zeichen wie bisher');

    // (c) Audit-Log: Beschreibung wie Metadaten über maskInlineSecrets; Benutzernamen und Adressen bleiben.
    $audit = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/AuditLogger.php');
    T::check(str_contains($audit, '$description = $this->sanitizeLogText($this->maskInlineSecrets($description), 1000);'), 'AuditLogger::log maskiert Zugangsdaten in der Beschreibung');
    $logger = (new ReflectionClass(CMS\AuditLogger::class))->newInstanceWithoutConstructor();
    $maskInline = new ReflectionMethod($logger, 'maskInlineSecrets');
    T::check(!str_contains($maskInline->invoke($logger, 'Abruf fehlgeschlagen: client_secret=LAB-SECRET-42'), 'LAB-SECRET-42'), 'maskInlineSecrets entfernt client_secret=…');
    T::same('Anmeldung von erika@example.com fehlgeschlagen', $maskInline->invoke($logger, 'Anmeldung von erika@example.com fehlgeschlagen'), 'Audit-Beschreibung behält Benutzer-Adressen');

    // Azure: Fehlerobjekt ohne message ergibt den Code statt „Array“ und keine Warnung (NEW-AP20-MASK-2).
    $extract = new ReflectionMethod($azure, 'extractRemoteError');
    $warnings = [];
    set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });
    try {
        $results = [
            $extract->invoke($azure, ['error' => ['code' => 'invalid_client', 'detail' => 'x']]),
            $extract->invoke($azure, ['error' => ['message' => 'Bad client_secret=LAB-SECRET-42']]),
            $extract->invoke($azure, ['error' => 'invalid_grant']),
            $extract->invoke($azure, ['error_description' => 'AADSTS70011: scope', 'error' => 'invalid_scope']),
            $extract->invoke($azure, ['error' => ['nested' => ['x']]]),
            $extract->invoke($azure, ['error_description' => ['x'], 'error' => 7]),
        ];
    } finally {
        restore_error_handler();
    }
    T::same(['invalid_client', 'Bad client_secret=[entfernt]', 'invalid_grant', 'AADSTS70011: scope', 'Unbekannter Azure-Fehler', 'Unbekannter Azure-Fehler'], $results, 'Azure: nur Zeichenketten, Fehlercode als Ersatz, maskiert');
    T::same([], $warnings, 'Azure: keine PHP-Warnung bei Fehlerobjekten');
});
