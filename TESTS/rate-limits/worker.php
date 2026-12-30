<?php
/**
 * Paralleler Prozess der Suite `TESTS/rate-limits`: eigene PHP-Instanz, eigene Datenbankverbindung, echte Core-Klassen.
 * Aufruf nur durch `run.php`:
 *
 *   php TESTS/rate-limits/worker.php <job.json>
 *
 * Ablauf: Auftrag lesen, Verbindung öffnen, Client-IP setzen, `ready`-Datei schreiben, auf die Startdatei warten, Aktion ausführen,
 * Ergebnis als JSON-Zeile `{"result": …}` auf STDOUT. Offene Reservierungen gibt das Ende der Anfrage frei (wie im Web).
 *
 * Aktionen: `check-record` (Prüfen, Arbeit, Zählen wie Registrierung, Suche, fehlgeschlagener Passkey-Login), `check-only`
 * (Prüfen ohne Zählen, erfolgreicher Passkey-Login: Reservierung verfällt am Ende), `consume`, `identifier`
 * (Kennung prüfen, Arbeit, zählen), `comment` (CommentService), `newsletter-rate`, `newsletter-claim`, `email-change`
 * (EmailChangeService::request mit Mail-Protokoll), `captcha-gate` (Standard-Schranke der Rechenaufgabe), `newsletter-subscribe`
 * (Anmeldung mit Bestätigungsmail über eine MailService-Attrappe), `forgot-request` / `reset-token` (CmsAuthPageService, Grenze je
 * Konto bzw. je Token), `verify-resend` (EmailVerificationService::resend()). Mails landen zeilenweise im Protokoll `mailLog`.
 */

declare(strict_types=1);

$jobFile = (string) ($argv[1] ?? '');
$job = json_decode((string) @file_get_contents($jobFile), true);
if (!is_array($job)) {
    fwrite(STDERR, 'Worker: Auftrag nicht lesbar: ' . $jobFile . PHP_EOL);
    exit(2);
}

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', dirname($jobFile) . '/log-' . getmypid() . '/');
define('SITE_URL', 'https://example.test');
define('NONCE_KEY', 'rate-limits-worker-nonce-key-0123456789abcdef');
date_default_timezone_set('Europe/Berlin');
ini_set('error_log', '/dev/null');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';

use CMS\Database;
use CMS\Security;

/** Mailversand der E-Mail-Änderung: Empfänger zeilenweise ins Protokoll des Auftrags. */
function cms_mail(string $to, string $subject, string $body, array $headers = []): bool
{
    global $job;
    file_put_contents((string) ($job['args']['mailLog'] ?? '/dev/null'), $to . "\n", FILE_APPEND | LOCK_EX);

    return true;
}

$db = new MariaDbTestDatabase(MariaDbTestDatabase::connect((string) $job['db']), (string) $job['db']);
(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);
$_SERVER['REMOTE_ADDR'] = (string) ($job['ip'] ?? '198.51.100.20');
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (rate-limits)';
$_SESSION = [];
$args = (array) ($job['args'] ?? []);

// Alles, was vor dem Start geladen werden kann, laden (sonst verzögert das Laden die ersten Prozesse ungleich).
class_exists(Security::class);
class_exists(\CMS\Services\CommentService::class);
Security::getClientIp();

touch((string) $job['ready']);
$deadline = microtime(true) + 60;
while (!is_file((string) $job['start']) && microtime(true) < $deadline) {
    usleep(500);
}

$ip = Security::getClientIp();
$result = match ((string) $job['action']) {
    'check-record' => (static function () use ($ip, $args): bool {
        if (!Security::checkDbRateLimit($ip, (string) $args['action'], (int) $args['max'], (int) $args['window'])) {
            return false;
        }
        usleep((int) ($args['sleep'] ?? 0) * 1000);
        Security::recordDbRateLimitAttempt($ip, (string) $args['action']);

        return true;
    })(),
    'check-only' => (static function () use ($ip, $args, $job): bool {
        $allowed = Security::checkDbRateLimit($ip, (string) $args['action'], (int) $args['max'], (int) $args['window']);
        // Reservierung halten, bis alle geprüft haben: Die Überschneidung hängt damit nicht von der Last des Rechners ab.
        touch($job['ready'] . '-checked');
        $deadline = microtime(true) + 30;
        while (count(glob(dirname((string) $job['ready']) . '/ready*-checked') ?: []) < (int) $args['hold_for']) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Nicht alle Prozesse haben geprüft.');
            }
            usleep(2000);
        }

        return $allowed;
    })(),
    'consume' => Security::consumeDbRateLimit($ip, (string) $args['action'], (int) $args['max'], (int) $args['window']),
    'identifier' => (static function () use ($ip, $args): bool {
        if (!Security::checkDbIdentifierRateLimit((string) $args['identifier'], (string) $args['action'], (int) $args['max'], (int) $args['window'])) {
            return false;
        }
        usleep((int) ($args['sleep'] ?? 0) * 1000);
        Security::recordDbRateLimitAttempt($ip, (string) $args['action'], (string) $args['identifier']);

        return true;
    })(),
    'comment' => (static function () use ($ip, $args): bool {
        $post = (int) $args['post'];
        $token = \CMS\Services\Forms\FormSpamGuard::timestampToken(\CMS\Services\CommentService::START_TOKEN_PREFIX . $post, time() - 60);
        $_POST = ['comment_started_at' => $token, 'comment_hp' => '', 'url' => ''];

        return \CMS\Services\CommentService::getInstance()->createPendingComment($post, 'Leser', (string) $args['email'], 'Ein ganz normaler Kommentar.', $ip) !== false;
    })(),
    'newsletter-rate' => \CMS\Services\Newsletter\NewsletterFrontendController::rateLimited(),
    // Jeder Prozess mit eigenem Zeitpunkt (Versatz in Sekunden): Sonst schrieben alle in derselben Sekunde denselben Wert, und
    // MySQL/MariaDB meldeten für die späteren UPDATEs 0 geänderte Zeilen, auch ohne die 10-Minuten-Bedingung.
    'newsletter-claim' => \CMS\Services\Newsletter\NewsletterRepository::instance()->claimConfirmationSend((int) $args['id'], false, time() + (int) ($args['offset'] ?? 0)) !== false,
    'newsletter-subscribe' => (static function () use ($args): bool {
        // Ablauf wie NewsletterFrontendController::handleSubscribe() (Double-Opt-In), Versand über eine MailService-Attrappe.
        $mailer = new class ((string) $args['mailLog']) extends \CMS\Services\MailService {
            public function __construct(private string $log)
            {
            }

            public function sendDetailed(string $to, string $subject, string $htmlBody, array $headers = []): array
            {
                preg_match('~/newsletter/confirm/([a-f0-9]+)~', $htmlBody, $m);
                file_put_contents($this->log, $to . ' ' . ($m[1] ?? '-') . "\n", FILE_APPEND | LOCK_EX);

                return ['success' => true];
            }
        };
        (new ReflectionProperty(\CMS\Services\MailService::class, 'instance'))->setValue(null, $mailer);
        $repo = \CMS\Services\Newsletter\NewsletterRepository::instance();
        $result = $repo->subscribe(['email' => (string) $args['email'], 'consent_text' => 'Ja'], true);
        if (empty($result['send_confirmation']) || ($subscriber = $repo->subscriber((int) $result['id'])) === null) {
            return false;
        }

        return \CMS\Services\Newsletter\NewsletterMailer::sendConfirmation($subscriber);
    })(),
    'forgot-request' => \CMS\Services\CmsAuthPageService::getInstance()->requestPasswordReset((string) $args['email'])['success'],
    'reset-token' => \CMS\Services\CmsAuthPageService::getInstance()->resetPassword((string) $args['token'], 'Aa1!aaaaaaaaaaaa', 'Bb2!bbbbbbbbbbbb')['message'],
    'verify-resend' => \CMS\Services\EmailVerificationService::getInstance()->resend((int) $args['user']),
    'email-change' => \CMS\Services\EmailChangeService::getInstance()->request((int) $args['user'], (string) $args['email']),
    'captcha-gate' => (\CMS\Services\Security\Captcha\MathChallenge::defaultAlternativeGate())(),
    default => throw new RuntimeException('unbekannte Aktion ' . $job['action']),
};

echo json_encode(['result' => $result]) . "\n";
