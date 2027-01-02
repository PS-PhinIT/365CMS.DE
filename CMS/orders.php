<?php
/**
 * Public Order / Checkout Page
 * 
 * @package 365CMS
 */

declare(strict_types=1);

// Update-Sperre (Core-Update/FTP-Deployment): bewusst inline ohne core/, Autoloader, Datenbank und Session,
// weil die Installation währenddessen unvollständig sein kann. cache/.update.lock enthält die Ablaufzeit
// (Unix-Zeit); eine leere, manuell angelegte Datei gilt 60 Minuten. Höchstalter 60 Minuten ab Änderungszeit.
(static function (): void {
    // 4.3.4 (Audit 4.2 AP-09.3 INFO-4): Liegt das Tauschjournal eines mitten im Tausch abgebrochenen Core-Updates vor,
    // ist die Installation halb getauscht. Sperre ohne Ablauf, bis `php CMS/update-recover.php` sie auflöst; so bootet
    // nie ein halber Core und migriert nichts. Notausgang: cache/.update-swap.json von Hand löschen (nicht empfohlen).
    if (is_file(__DIR__ . '/cache/.update-swap.json')) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "365CMS: Update unterbrochen – Wiederherstellung erforderlich: php CMS/update-recover.php\n");
            exit(75);
        }
        http_response_code(503);
        header('Retry-After: 120');
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex');
        $swapPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
        if (preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2})?/)?api(?:/|$)#i', $swapPath) === 1 || basename(__FILE__) === 'cron.php') {
            header('Content-Type: application/json; charset=utf-8');
            echo '{"success":false,"error":"update_interrupted","retry_after":120}';
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex"><title>Wartung</title></head><body><h1>Wartung</h1><p>Update unterbrochen – Wiederherstellung erforderlich. Die Website ist vorübergehend nicht erreichbar.</p></body></html>';
        }
        exit;
    }
    // 4.4.6: Merker eines mitten im Datenbank-Import abgebrochenen `backup:restore`: Die Datenbank ist unvollständig. Sperre ohne
    // Ablauf, bis die Wiederherstellung durchgelaufen ist. Notausgang ohne Konsole: cache/.restore-journal.json löschen.
    $restorePending = is_file(__DIR__ . '/cache/.restore-journal.json');
    $lockFile = __DIR__ . '/cache/.update.lock';
    $lockMtime = is_file($lockFile) ? (int) @filemtime($lockFile) : 0;
    if ($lockMtime <= 0 && !$restorePending) {
        return;
    }
    $lockUntil = (int) trim((string) @file_get_contents($lockFile, false, null, 0, 32));
    $lockUntil = $lockUntil > 0 ? min($lockUntil, $lockMtime + 3600) : $lockMtime + 3600;
    if ($lockUntil <= time() && !$restorePending) {
        return; // abgelaufene bzw. hängen gebliebene Sperre ignorieren
    }
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $restorePending
            ? "365CMS: Wiederherstellung läuft oder wurde abgebrochen; Stand mit: php CMS/cli.php status\n"
            : "365CMS: Update läuft, bitte später erneut versuchen.\n");
        exit(75);
    }
    $retryAfter = (string) ($restorePending ? 120 : max(5, min(120, $lockUntil - time())));
    http_response_code(503);
    header('Retry-After: ' . $retryAfter);
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex');
    $lockPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
    if (preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2})?/)?api(?:/|$)#i', $lockPath) === 1 || basename(__FILE__) === 'cron.php') {
        header('Content-Type: application/json; charset=utf-8');
        echo '{"success":false,"error":"' . ($restorePending ? 'restore_pending' : 'maintenance') . '","retry_after":' . $retryAfter . '}';
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex"><title>Wartung</title></head><body><h1>Wartung</h1><p>' . ($restorePending
            ? 'Eine Sicherung wird wiederhergestellt. Die Website ist vorübergehend nicht erreichbar.'
            : 'Die Website wird gerade aktualisiert. Bitte in wenigen Augenblicken erneut versuchen.') . '</p></body></html>';
    }
    exit;
})();

// Load configuration
if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
} else {
    // If config doesn't exist, redirect to install
    if (!defined('ABSPATH')) {
        define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
    }

    if (PHP_SAPI !== 'cli') {
        require_once __DIR__ . '/core/Contracts/CacheInterface.php';
        require_once __DIR__ . '/core/CacheManager.php';

        \CMS\CacheManager::instance()->sendResponseHeaders('private');
    }

    header('Location: install.php');
    exit;
}

// Load autoloader
require_once CORE_PATH . 'autoload.php';

// Audit 4.3.6 (RACE-01): Der Webserver liefert orders.php direkt aus, nicht über index.php. Ohne Bootstrap gab es keine
// Sitzung (das CSRF-Token des Formulars ließ sich nie prüfen, niemand konnte bestellen), keine Sicherheits-Header und keine
// globalen Hilfsfunktionen (esc_html() im Theme → Fatal Error). Bootstrap im Modus „web“ wie index.php: Migrationen,
// Security::init() mit Sitzung und Headern, Auth, Plugins, Theme, includes/functions.php.
// Die Sitzungsbereinigung (GC) überlässt diese Datei index.php: nur dort ist die Lebensdauer aus den Einstellungen bekannt,
// mit dem PHP-Standard (24 Minuten) würde ein Checkout-Aufruf länger ruhende Sitzungen anderer Konten löschen.
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_probability', '0');
}
try {
    \CMS\Bootstrap::instance();
} catch (\Throwable $e) {
    if (!\CMS\Database::isConnectionFailure($e) || PHP_SAPI === 'cli') {
        throw $e;
    }
    // 4.4.6: Datenbank nicht erreichbar, wie index.php.
    error_log('365CMS orders.php: Datenbank nicht erreichbar.');
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    http_response_code(503);
    header('Retry-After: 120');
    header('Cache-Control: private, no-store');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex"><title>Vorübergehend nicht verfügbar</title></head><body><h1>Vorübergehend nicht verfügbar</h1><p>Bitte in einigen Minuten erneut versuchen.</p></body></html>';
    exit;
}

// Audit 4.3.6 (RACE-01): Wartungsmodus wie bei allen Seiten über index.php. Router::dispatch() läuft hier nicht, also vor
// jeder Bestelllogik selbst prüfen (gleiche Regel und Ausnahmen über den Router): Besucher erhalten 503 mit der
// Wartungsseite, Admins bestellen weiter. `/order` ist der Routing-Pfad des Checkouts (PublicRouter leitet ihn hierher).
if (\CMS\Router::maintenanceResponseFor('/order')) {
    exit;
}

use CMS\Auth;
use CMS\CacheManager;
use CMS\Database;
use CMS\Logger;
use CMS\Member\MemberI18n;
use CMS\Security;
use CMS\Services\Access\TrialService;
use CMS\Services\CoreModuleService;
use CMS\Services\Payments\EInvoice\EInvoiceCustomer;
use CMS\SubscriptionManager;
use CMS\ThemeManager;

/** @return array<string, string> */
function cms_checkout_load_settings(Database $db, array $keys): array
{
    if ($keys === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $rows = $db->get_results(
        "SELECT option_name, option_value FROM {$db->getPrefix()}settings WHERE option_name IN ({$placeholders})",
        $keys
    ) ?: [];

    $settings = [];
    foreach ($rows as $row) {
        $settings[(string) ($row->option_name ?? '')] = (string) ($row->option_value ?? '');
    }

    return $settings;
}

function cms_checkout_bool_setting(array $settings, string $key, string $default = '0'): bool
{
    $value = strtolower(trim((string) ($settings[$key] ?? $default)));

    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

/**
 * Audit 4.3.6 (ACCESS-07): Kundenname für die Anrede der Bestätigungsmail. Die Mail geht an eine frei eingegebene,
 * unbestätigte Adresse; ein Name wie „Ihre Zahlung ist fehlgeschlagen, bitte unter 0123 … anrufen: https://…“ machte sie
 * zum Werkzeug für Phishing im Namen der Website. Erlaubt sind nur Buchstaben (auch Umlaute und Akzente), Leerzeichen,
 * Bindestrich und Apostroph, höchstens 60 Zeichen. Ohne Buchstaben bleibt die Anrede ohne Namen.
 * Gegen Buchstaben, die wie Satzzeichen aussehen: zuerst NFKC (z. B. „․“ U+2024 → „.“, Vollbreite → ASCII), dann keine
 * Modifikatorbuchstaben (\p{Lm}, z. B. „ꓸ“ U+A4F8, „ˑ“ U+02D1; die Apostrophe „ʻ“/„ʼ“ werden zu „’“), Wörter aus mehreren
 * Schriften (z. B. lateinisch mit „ᐟ“ U+141F) fallen weg, höchstens drei kombinierende Zeichen hintereinander.
 */
function cms_checkout_mail_name(string $name, int $maxLength = 60): string
{
    // Ränder ohne Leerzeichen, Bindestrich und Apostroph (per Regex: trim() arbeitet byteweise und zerlegte Mehrbyte-Zeichen).
    $edges = static fn (string $value): string => (string) preg_replace("/^[ '’-]+|[ '’-]+$/u", '', $value);
    if (class_exists(\Normalizer::class)) {
        $name = (string) (\Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name);
    }
    $name = str_replace(["\u{02BB}", "\u{02BC}"], '’', $name);
    $name = (string) preg_replace("/[^\\p{Lu}\\p{Ll}\\p{Lt}\\p{Lo}\\p{M} '’-]+/u", ' ', $name);
    // Zalgo begrenzen; echte Namen brauchen nach NFKC höchstens drei kombinierende Zeichen in Folge (Thai, Devanagari).
    $name = (string) preg_replace('/(\\p{M}{3})\\p{M}+/u', '$1', $name);
    // Jedes Wort in einer Schrift (PCRE-Script-Run; Han/Hiragana/Katakana und Hangul/Han gelten als eine Schrift).
    $parts = preg_split("/([ '’-]+)/u", $name, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    foreach ($parts as $index => $part) {
        if ($index % 2 === 0 && $part !== '' && @preg_match('/^(*sr:[\\p{L}\\p{M}]+)$/u', $part) === 0) {
            $parts[$index] = ' ';
        }
    }
    $name = implode('', $parts);
    $name = $edges((string) preg_replace('/ {2,}/', ' ', $name));
    if (preg_match('/\\p{L}/u', $name) !== 1) {
        return '';
    }
    if (mb_strlen($name) > $maxLength) {
        $name = $edges(mb_substr($name, 0, $maxLength));
    }

    return $name;
}

/**
 * Audit 4.3.6 (ACCESS-07): Reserviert eine Bestellbestätigung für die Empfängeradresse, höchstens `$limit` je `$window`
 * Sekunden (Standard 3 je 24 Stunden) über alle IPs und Sitzungen. Zählt vor dem Versand und prüft danach erneut
 * (gleichzeitige Bestellungen), wie FormSpamGuard::claimConfirmation(). Adressvarianten desselben Postfachs zählen
 * gemeinsam (Security::mailboxIdentifier()).
 */
function cms_checkout_claim_confirmation(string $email, int $limit = 3, int $window = 86400): bool
{
    $identifier = trim($email) === '' ? '' : Security::mailboxIdentifier($email);
    if ($identifier === '' || $identifier === '@') {
        return false;
    }
    if (!Security::checkDbIdentifierRateLimit($identifier, 'checkout_confirm', $limit, $window)) {
        return false;
    }
    Security::recordDbRateLimitAttempt(Security::getClientIp(), 'checkout_confirm', $identifier);

    return Security::checkDbIdentifierRateLimit($identifier, 'checkout_confirm', $limit + 1, $window);
}

/**
 * Bestellbestätigung an Kunde und Kopie an ADMIN_EMAIL. Fehler brechen die Bestellung nicht ab.
 * Audit 4.3.6 (ACCESS-07): Name in der Anrede bereinigt (cms_checkout_mail_name()), höchstens drei Bestätigungen je
 * Empfängeradresse und Tag (cms_checkout_claim_confirmation()); die Kopie an ADMIN_EMAIL geht immer.
 *
 * @param array<string, float> $totals
 */
function cms_checkout_send_confirmation(string $email, string $orderNumber, string $planName, string $billing, array $totals, string $paymentMethod, string $customerName): bool
{
    $customerName = cms_checkout_mail_name($customerName);
    $siteName = defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
    $cycleLabels = ['monthly' => 'monatlich', 'yearly' => 'jährlich', 'lifetime' => 'einmalig'];
    $paymentLabels = ['invoice' => 'Rechnung', 'stripe' => 'Kreditkarte (Stripe)', 'mollie' => 'Online-Zahlung (Mollie)', 'paypal' => 'PayPal'];
    $online = isset(\CMS\Services\Payments\PaymentService::METHOD_PROVIDER[$paymentMethod]);
    $amount = number_format((float) ($totals['total_amount'] ?? 0), 2, ',', '.') . ' EUR';
    $lines = [
        'Guten Tag' . ($customerName !== '' ? ' ' . $customerName : '') . ',',
        '',
        'vielen Dank für Ihre Bestellung bei ' . $siteName . '.',
        '',
        'Bestellnummer: ' . $orderNumber,
        'Paket: ' . ($planName !== '' ? $planName : '-') . ' (' . ($cycleLabels[$billing] ?? $billing) . ')',
        'Gesamtbetrag: ' . $amount,
        'Zahlungsart: ' . ($paymentLabels[$paymentMethod] ?? $paymentMethod),
        '',
        $online ? 'Die Rechnung folgt, sobald der Zahlungsanbieter den Eingang der Zahlung bestätigt hat.' : 'Wir melden uns, sobald die Bestellung bearbeitet ist.',
        '',
        $siteName,
    ];

    $sent = false;
    try {
        // Release-Prüfung 4.1.0 (PERF, blocking:5): Versand über cms_mail(), damit die Mails bei aktiver
        // Mail-Queue (Standard) eingereiht werden, statt den Checkout mit zwei SMTP-Sitzungen zu blockieren.
        // Ohne Queue versendet cms_mail() wie bisher direkt.
        $plainHeaders = ['Content-Type' => 'text/plain; charset=UTF-8'];
        $sendPlain = static function (string $to, string $subject, string $body) use ($plainHeaders): bool {
            return function_exists('cms_mail')
                ? cms_mail($to, $subject, $body, $plainHeaders)
                : \CMS\Services\MailService::getInstance()->sendPlain($to, $subject, $body);
        };
        if (cms_checkout_claim_confirmation($email)) {
            $sent = $sendPlain($email, 'Ihre Bestellung ' . $orderNumber, implode("\n", $lines));
        } else {
            Logger::instance()->withChannel('orders.checkout')->notice('Bestellbestätigung nicht versendet: Grenze je Empfängeradresse erreicht.', [
                'order_number' => $orderNumber,
            ]);
        }
        if (defined('ADMIN_EMAIL') && filter_var((string) ADMIN_EMAIL, FILTER_VALIDATE_EMAIL)) {
            $sendPlain((string) ADMIN_EMAIL, 'Neue Bestellung ' . $orderNumber, implode("\n", array_merge(['Neue Bestellung über den Checkout:', '', 'Kunde: ' . $email], array_slice($lines, 4, 4))));
        }
    } catch (\Throwable $e) {
        Logger::instance()->withChannel('orders.checkout')->warning('Bestellbestätigung konnte nicht versendet werden.', [
            'order_number' => $orderNumber,
            'exception' => $e::class,
        ]);
    }

    return $sent;
}

/**
 * Audit 4.2.0 (SEC-420-01): Formularfeld als Zeichenkette (Arrays wie `first_name[]=x` ergaben unter strict_types einen
 * TypeError und eine Fehlerseite), ohne Steuerzeichen, auf `$maxLength` Zeichen gekürzt.
 */
function cms_checkout_post_string(string $key, int $maxLength = 190): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) {
        return '';
    }
    $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));

    return mb_substr($value, 0, $maxLength);
}

/**
 * 4.6.0: Meldung zu einem Feld samt der Attribute, die das Feld mit ihr verbinden. Ohne Fehler leer bzw. nur der Verweis auf die Hilfe.
 *
 * @param array<string, string> $errors Feld → Meldung
 */
function cms_checkout_field_error(array $errors, string $field): string
{
    return isset($errors[$field])
        ? '<p class="checkout-field-error" id="checkout-error-' . $field . '">' . htmlspecialchars($errors[$field]) . '</p>'
        : '';
}

/** @param array<string, string> $errors Feld → Meldung */
function cms_checkout_field_attributes(array $errors, string $field, string $helpId = ''): string
{
    $described = trim((isset($errors[$field]) ? 'checkout-error-' . $field : '') . ' ' . $helpId);

    return (isset($errors[$field]) ? ' aria-invalid="true"' : '') . ($described !== '' ? ' aria-describedby="' . $described . '"' : '');
}

/** @return list<string> */
function cms_checkout_available_payment_methods(string $setting): array
{
    return match (strtolower(trim($setting))) {
        'stripe' => ['stripe'],
        'mollie' => ['mollie'],
        'paypal' => ['paypal'],
        'all' => ['invoice', 'stripe', 'mollie', 'paypal'],
        default => ['invoice'],
    };
}

function cms_checkout_normalize_payment_method(mixed $value, array $allowedMethods, string $fallback): string
{
    $method = is_string($value) ? strtolower(trim($value)) : '';

    return in_array($method, $allowedMethods, true) ? $method : $fallback;
}

function cms_checkout_payment_method_label(string $method): string
{
    return match ($method) {
        'stripe' => 'Kreditkarte (Stripe)',
        'mollie' => 'Online-Zahlung (Mollie)',
        'paypal' => 'PayPal',
        default => 'Rechnung',
    };
}

/** @return array{net_amount:float,tax_amount:float,total_amount:float} */
function cms_checkout_calculate_totals(float $basePrice, float $taxRate, bool $taxIncluded): array
{
    $basePrice = max(0.0, round($basePrice, 2));
    $taxRate = max(0.0, min(100.0, $taxRate));

    if ($taxRate <= 0.0) {
        return [
            'net_amount' => $basePrice,
            'tax_amount' => 0.0,
            'total_amount' => $basePrice,
        ];
    }

    if ($taxIncluded) {
        $totalAmount = $basePrice;
        $netAmount = round($totalAmount / (1 + ($taxRate / 100)), 2);
        $taxAmount = max(0.0, round($totalAmount - $netAmount, 2));

        return [
            'net_amount' => $netAmount,
            'tax_amount' => $taxAmount,
            'total_amount' => $totalAmount,
        ];
    }

    $netAmount = $basePrice;
    $taxAmount = round($netAmount * ($taxRate / 100), 2);
    $totalAmount = round($netAmount + $taxAmount, 2);

    return [
        'net_amount' => $netAmount,
        'tax_amount' => $taxAmount,
        'total_amount' => $totalAmount,
    ];
}

/** @return array{url:string,title:string} */
function cms_checkout_resolve_page_link(Database $db, int $pageId, string $fallbackTitle): array
{
    if ($pageId <= 0) {
        return ['url' => '', 'title' => $fallbackTitle];
    }

    try {
        $page = $db->get_row(
            "SELECT slug, title FROM {$db->getPrefix()}pages WHERE id = ? AND " . \CMS\Services\Content\Publication::sql() . ' LIMIT 1',
            [$pageId]
        );
    } catch (\Throwable) {
        return ['url' => '', 'title' => $fallbackTitle];
    }

    $slug = trim((string) ($page->slug ?? ''));
    if ($slug === '') {
        return ['url' => '', 'title' => $fallbackTitle];
    }

    $title = trim((string) ($page->title ?? ''));

    return [
        'url' => '/' . ltrim($slug, '/'),
        'title' => $title !== '' ? $title : $fallbackTitle,
    ];
}

function cms_checkout_fallback_path(bool $isLoggedIn, bool $publicPricingEnabled): string
{
    if ($isLoggedIn) {
        return '/member/subscription';
    }

    return $publicPricingEnabled ? '/#pricing' : '/';
}

CacheManager::instance()->sendResponseHeaders('private');

// Get parameters
$planId = isset($_GET['plan']) ? (int)$_GET['plan'] : 0;
$billing = isset($_GET['billing']) ? $_GET['billing'] : 'monthly';
// Pläne haben nur Monats-/Jahrespreise. „lifetime“ wird ausschließlich im Admin vergeben,
// sonst ließe sich ein dauerhaftes Abo zum Monatspreis bestellen.
$billing = in_array($billing, ['monthly', 'yearly'], true) ? $billing : 'monthly';

// Services
$db = Database::instance();
$auth = Auth::instance();
// SEC-410-08: Direkt ausgeliefert, also ohne Router – MFA-Zwang und Passwort-Ablauf hier selbst prüfen.
\CMS\Services\Security\MfaEnforcementService::enforceOnEntryPoint('/order');
$subManager = SubscriptionManager::instance();
$coreModuleService = CoreModuleService::getInstance();
$checkoutSettings = cms_checkout_load_settings($db, [
    'payment_methods',
    'tax_rate',
    'tax_included',
    'terms_page_id',
    'cancellation_page_id',
]);
$subscriptionsEnabled = $coreModuleService->isModuleEnabled('subscriptions');
$orderingEnabled = $coreModuleService->isModuleEnabled('subscription_ordering');
$publicPricingEnabled = $coreModuleService->isModuleEnabled('subscription_public_pricing');
$paymentMethods = cms_checkout_available_payment_methods((string) ($checkoutSettings['payment_methods'] ?? 'invoice'));
// 4.1.0 (5a): Online-Zahlarten nur anbieten, wenn der Anbieter eingerichtet ist; sonst bleibt „Rechnung“.
try {
    $paymentMethods = \CMS\Services\Payments\PaymentService::getInstance()->filterMethods($paymentMethods);
} catch (\Throwable) {
    $paymentMethods = array_values(array_intersect($paymentMethods, ['invoice']));
}
if ($paymentMethods === []) {
    $paymentMethods = ['invoice'];
}
$defaultPaymentMethod = $paymentMethods[0] ?? 'invoice';
$taxRate = max(0.0, min(100.0, (float) ($checkoutSettings['tax_rate'] ?? '19')));
// 4.4.6: Als Kleinunternehmer (§ 19 UStG, Rechnungseinstellungen) keine Mehrwertsteuer ausweisen oder aufschlagen; die Rechnung tut es auch nicht.
$invoiceSettings = \CMS\Services\Payments\InvoiceService::getInstance()->settings();
$smallBusiness = $invoiceSettings['tax_mode'] === \CMS\Services\Payments\InvoiceService::TAX_SMALL_BUSINESS;
// 4.6.0: „Ich bestelle als“ nur bei eingeschalteter E-Rechnung; sonst bleiben Formular, Prüfung und Bestellung wie in 4.5.4.
$einvoiceOn = $invoiceSettings['einvoice_mode'] !== \CMS\Services\Payments\InvoiceService::EINVOICE_OFF;
$xrechnungOffered = $einvoiceOn && EInvoiceCustomer::offersXrechnung($invoiceSettings);
if ($smallBusiness) {
    $taxRate = 0.0;
}
$taxIncluded = cms_checkout_bool_setting($checkoutSettings, 'tax_included', '1');
$termsLink = cms_checkout_resolve_page_link($db, (int) ($checkoutSettings['terms_page_id'] ?? 0), 'AGB');
$cancellationLink = cms_checkout_resolve_page_link($db, (int) ($checkoutSettings['cancellation_page_id'] ?? 0), 'Widerruf');

if (!$subscriptionsEnabled || !$orderingEnabled) {
    header('Location: /');
    exit;
}

// Fetch Plan
$plan = $db->execute("SELECT * FROM {$db->getPrefix()}subscription_plans WHERE id = ? AND is_active = 1", [$planId])->fetch(\PDO::FETCH_ASSOC);

$user = $auth->isLoggedIn() ? $auth->currentUser() : null;
$checkoutFallbackPath = cms_checkout_fallback_path($user !== null, $publicPricingEnabled);

if (!$plan) {
    header('Location: ' . $checkoutFallbackPath);
    exit;
}

// 4.4.4: Hat ein kostenpflichtiges Paket für den gewählten Zeitraum keinen Preis, gilt der andere Zeitraum; sonst ließe es sich für 0 € bestellen.
$otherBilling = $billing === 'yearly' ? 'monthly' : 'yearly';
if ((float) ($plan['price_' . $billing] ?? 0) <= 0 && (float) ($plan['price_' . $otherBilling] ?? 0) > 0) {
    header('Location: /order?plan=' . $planId . '&billing=' . $otherBilling);
    exit;
}

$planBasePrice = (float) (($billing === 'yearly') ? ($plan['price_yearly'] ?? 0) : ($plan['price_monthly'] ?? 0));
$pricingTotals = cms_checkout_calculate_totals($planBasePrice, $taxRate, $taxIncluded);
$selectedPaymentMethod = cms_checkout_normalize_payment_method($_POST['payment_method'] ?? $defaultPaymentMethod, $paymentMethods, $defaultPaymentMethod);
$countryOptions = ['DE' => 'Deutschland', 'AT' => 'Österreich', 'CH' => 'Schweiz'];
$selectedCountry = strtoupper(cms_checkout_post_string('country', 10) ?: 'DE');
if (!isset($countryOptions[$selectedCountry])) {
    $selectedCountry = 'DE';
}

// Handle Form Submission
$error = '';
/** @var array<string, string> $fieldErrors Feld → Meldung, nur bei eingeschalteter E-Rechnung */
$fieldErrors = [];
$success = false;
$orderId = 0;
$confirmationSent = false;
$clientIp = Security::getClientIp();

// 4.6.2: Testphase ohne Zahlungsmittel. Eigenes Formular mit eigenem Token; es entsteht keine Bestellung. Ohne Testtage keine Abfrage.
$trials = TrialService::getInstance();
$trialText = static fn (string $key, array $values = []): string => MemberI18n::t('checkout.trial.' . $key, $values);
$trialRequest = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start_trial';
if ($trialRequest) {
    if (!Security::instance()->verifyToken(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '', 'checkout_trial')) {
        $error = $trialText('csrf');
    } elseif ($user === null) {
        $error = $trialText('login');
    } else {
        $trialStarted = $trials->start((int) $user->id, $planId);
        if ($trialStarted['success']) {
            header('Location: /order?plan=' . $planId . '&billing=' . $billing . '&trial=started', true, 303);
            exit;
        }
        $error = $trialText('error.' . $trialStarted['error']);
    }
}
$trialDays = $trials->days($plan);
// '' = darf testen, sonst der Grund; null ohne Testtage und für Gäste.
$trialCheck = $trialDays > 0 && $user !== null ? ($trials->check((int) $user->id, [$plan])[$planId] ?? null) : null;
$trialRunning = $trialCheck === TrialService::RUNNING ? $trials->current((int) $user->id) : null;
$trialUntil = $trialRunning !== null ? MemberI18n::formatDate((string) $trialRunning->end_date, false) : '';
$trialJustStarted = $trialRunning !== null && (int) $trialRunning->plan_id === $planId && ($_GET['trial'] ?? '') === 'started' && $_SERVER['REQUEST_METHOD'] !== 'POST';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$trialRequest) {
    if (!Security::instance()->verifyToken(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '', 'checkout_process')) {
        $error = 'Sicherheitsüberprüfung fehlgeschlagen. Bitte versuchen Sie es erneut.';
    } elseif (!Security::checkDbRateLimit($clientIp, 'checkout_order', 5, 3600)) {
        // Öffentlicher Checkout ohne Limit erlaubte beliebig viele Bestellungen (DB-Wachstum, Spam).
        $error = 'Zu viele Bestellversuche. Bitte versuchen Sie es in einer Stunde erneut.';
    } else {
        // Validate inputs
        $contactData = [
            'first_name' => cms_checkout_post_string('first_name', 100),
            'last_name' => cms_checkout_post_string('last_name', 100),
            'company' => cms_checkout_post_string('company', 150),
            'address' => cms_checkout_post_string('address', 190),
            'zip' => cms_checkout_post_string('zip', 20),
            'city' => cms_checkout_post_string('city', 100),
            'country' => $selectedCountry,
            'email' => cms_checkout_post_string('email', 190),
            'phone' => cms_checkout_post_string('phone', 50),
        ];

        $missingFields = array_filter(['last_name', 'email', 'address', 'zip', 'city'], static fn (string $field): bool => $contactData[$field] === '');
        if ($einvoiceOn) {
            $checked = EInvoiceCustomer::fromInput([
                'customer_type' => cms_checkout_post_string('customer_type', 20),
                'company' => $contactData['company'],
                'vat_id' => cms_checkout_post_string('vat_id', 60),
                // Länger als erlaubt lesen, damit eine zu lange Referenz gemeldet statt still gekürzt wird.
                'buyer_reference' => cms_checkout_post_string('buyer_reference', 500),
                'xrechnung' => cms_checkout_post_string('xrechnung', 5),
            ], $selectedCountry, $xrechnungOffered);
            $contactData = array_merge($contactData, $checked['contact']);
            foreach ($checked['errors'] as $field => [$message, $values]) {
                $fieldErrors[$field] = \CMS\Services\TranslationService::getInstance()->translate($message, 'default', $values);
            }
            foreach ($missingFields as $field) {
                $fieldErrors[$field] = __('checkout.einvoice.error.required');
            }
            if ($contactData['email'] !== '' && !filter_var($contactData['email'], FILTER_VALIDATE_EMAIL)) {
                $fieldErrors['email'] = __('checkout.einvoice.error.email');
            }
        }
        if ($fieldErrors !== []) {
            $error = __('checkout.einvoice.error.summary');
        } elseif ($missingFields !== []) {
            $error = 'Bitte füllen Sie alle Pflichtfelder aus (*).';
        } elseif (!filter_var($contactData['email'], FILTER_VALIDATE_EMAIL)) {
            $error = 'Bitte geben Sie eine gültige E-Mail-Adresse ein.';
        } elseif ($termsLink['url'] !== '' && empty($_POST['accept_terms'])) {
            $error = 'Bitte akzeptieren Sie die AGB, um die Bestellung abzuschließen.';
        } elseif (!in_array($selectedPaymentMethod, $paymentMethods, true)) {
            $error = 'Bitte wählen Sie eine gültige Zahlungsmethode.';
        } else {
            // Audit 4.2.0 (DB-420-01): Bestellnummer aus der echten ID der Zeile. Früher aus information_schema.AUTO_INCREMENT
            // (MySQL 8: bis zu 24 h zwischengespeichert, unter Last doppelt): die eindeutige Spalte order_number ließ jede
            // weitere Bestellung scheitern. Zuerst mit vorläufiger Nummer einfügen, dann die endgültige setzen.
            $format = (string) ($db->get_var("SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = 'setting_order_number_format'") ?: 'BST{Y}{M}-{ID}');
            $orderNumber = \CMS\Services\Payments\PaymentService::provisionalOrderNumber();

            // Price calculation
            $totals = cms_checkout_calculate_totals($planBasePrice, $taxRate, $taxIncluded);
            $customerName = trim($contactData['first_name'] . ' ' . $contactData['last_name']);

            // Audit 4.3.6 RACE-02: vor dem INSERT zählen (bestätigt die Reservierung aus checkDbRateLimit()), nicht erst danach –
            // auch ein Versuch, dessen INSERT scheitert, verbraucht Kontingent.
            Security::recordDbRateLimitAttempt($clientIp, 'checkout_order');

            // Insert Order
            try {
                $orderId = $db->insert('orders', [
                    'order_number' => $orderNumber,
                    'user_id' => $user ? $user->id : null,
                    'plan_id' => $plan['id'],
                    'billing_cycle' => $billing,
                    'customer_name' => $customerName !== '' ? $customerName : null,
                    'customer_email' => $contactData['email'],
                    'amount' => $totals['net_amount'],
                    'tax_amount' => $totals['tax_amount'],
                    'total_amount' => $totals['total_amount'],
                    'currency' => 'EUR',
                    'status' => 'pending',
                    'forename' => $contactData['first_name'],
                    'lastname' => $contactData['last_name'],
                    'company' => $contactData['company'],
                    'email' => $contactData['email'],
                    'phone' => $contactData['phone'],
                    'street' => $contactData['address'],
                    'zip' => $contactData['zip'],
                    'city' => $contactData['city'],
                    'country' => $contactData['country'],
                    'contact_data' => json_encode($contactData),
                    'payment_method' => $selectedPaymentMethod,
                    'created_at' => date('Y-m-d H:i:s')
                ]);

                if ($orderId) {
                    $finalNumber = \CMS\Services\Payments\PaymentService::formatOrderNumber($format, (int) $orderId, time());
                    if ($db->update('orders', ['order_number' => $finalNumber], ['id' => (int) $orderId])) {
                        $orderNumber = $finalNumber;
                    } else {
                        Logger::instance()->withChannel('orders.checkout')->warning('Bestellnummer konnte nicht gesetzt werden; vorläufige Nummer bleibt.', [
                            'order_id' => (int) $orderId,
                        ]);
                    }
                }

                $success = (bool) $orderId;
                if (!$success) {
                    // Früher ohne Meldung: das Formular erschien erneut, als wäre nichts geschehen.
                    $error = 'Die Bestellung konnte gerade nicht abgeschlossen werden. Bitte versuchen Sie es erneut.';
                }

                // 4.1.0 (5a): Online-Zahlung → gehosteter Checkout des Anbieters. Bezahlt ist erst nach dem Webhook.
                if ($success && isset(\CMS\Services\Payments\PaymentService::METHOD_PROVIDER[$selectedPaymentMethod])) {
                    $checkout = \CMS\Services\Payments\PaymentService::getInstance()->startCheckout(
                        (int) $orderId,
                        $selectedPaymentMethod,
                        rtrim((string) SITE_URL, '/'),
                        trim((string) ($plan['name'] ?? '') . ' (' . ($billing === 'yearly' ? 'jährlich' : 'monatlich') . ')')
                    );
                    if (!empty($checkout['success'])) {
                        // 4.4.4: vor der Weiterleitung zum Anbieter, sonst erhielte bei Online-Zahlung niemand eine Bestellmail.
                        cms_checkout_send_confirmation($contactData['email'], (string) $orderNumber, (string) ($plan['name'] ?? ''), $billing, $totals, $selectedPaymentMethod, $customerName);
                        header('Location: ' . (string) $checkout['redirect_url'], true, 303);
                        exit;
                    }
                    $success = false;
                    $error = (string) ($checkout['error'] ?? 'Die Zahlung konnte nicht gestartet werden.')
                        . ' Ihre Bestellung ' . $orderNumber . ' ist gespeichert; bitte wählen Sie „Rechnung“ oder versuchen Sie es später erneut.';
                }

                if ($success) {
                    $confirmationSent = cms_checkout_send_confirmation(
                        $contactData['email'],
                        (string) $orderNumber,
                        (string) ($plan['name'] ?? ''),
                        $billing,
                        $totals,
                        $selectedPaymentMethod,
                        $customerName
                    );
                }

            } catch (\Throwable $e) {
                Logger::instance()->withChannel('orders.checkout')->error('Bestellung konnte nicht erstellt werden.', [
                    'plan_id' => (int) ($plan['id'] ?? 0),
                    'billing_cycle' => $billing,
                    'exception' => $e::class,
                ]);

                $error = 'Die Bestellung konnte gerade nicht abgeschlossen werden. Bitte versuchen Sie es erneut.';
            }
        }
    }
}

// Audit 4.3.6 (RACE-01): style-Attribute der Kassenseite wie bei Seiten über index.php (Bootstrap::run) in
// nonce-geschützte Klassen überführen; die CSP aus Security::init() blockiert sie sonst (style-src-attr).
if (class_exists(\CMS\Http\InlineStyleRewriter::class)) {
    \CMS\Http\InlineStyleRewriter::startBuffer(Security::instance()->getNonce());
}

// Render Page
ob_start();
?>

<div class="checkout-container" style="max-width: 1000px; margin: 40px auto; padding: 20px;">
    
    <?php if ($success): ?>
        <div class="checkout-success" style="background: white; padding: 40px; border-radius: 8px; text-align: center; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
            <div style="font-size: 60px; color: #10b981; margin-bottom: 20px;">✓</div>
            <h1>Vielen Dank für Ihre Bestellung!</h1>
            <p class="lead">Ihre Bestellnummer lautet: <strong><?php echo htmlspecialchars($orderNumber); ?></strong></p>
            <?php if ($confirmationSent): ?>
            <p>Wir haben Ihnen eine Bestätigung an <strong><?php echo htmlspecialchars($contactData['email']); ?></strong> gesendet.</p>
            <?php else: ?>
            <p>Ihre Bestellung ist eingegangen. Die Bestätigung an <strong><?php echo htmlspecialchars($contactData['email']); ?></strong> konnte gerade nicht versendet werden – bitte notieren Sie Ihre Bestellnummer.</p>
            <?php endif; ?>
            
            <div class="order-actions" style="margin-top: 30px; display: flex; gap: 10px; justify-content: center;">
                <button type="button" class="btn btn-secondary" data-cms-print><span aria-hidden="true">🖨️</span> Drucken / PDF</button>
            </div>
            
            <div style="margin-top: 40px;">
                <a href="/" class="btn btn-primary">Zurück zur Startseite</a>
            </div>
        </div>
    <?php elseif ($trialJustStarted): ?>
        <div class="checkout-trial" role="status">
            <h1><?php echo htmlspecialchars((string) $plan['name']); ?></h1>
            <p><?php echo htmlspecialchars($trialText('started', ['date' => $trialUntil])); ?></p>
            <p><a href="<?php echo $coreModuleService->isModuleEnabled('subscription_member_area') ? '/member/subscription' : '/'; ?>" class="btn btn-primary"><?php echo htmlspecialchars($trialText($coreModuleService->isModuleEnabled('subscription_member_area') ? 'to_account' : 'to_site')); ?></a></p>
        </div>
    <?php else: ?>
    
    <h1 style="margin-bottom: 30px;">Bestellung abschließen</h1>
    
    <?php if ($error): ?>
        <div class="alert alert-danger" role="alert" style="background: #fee2e2; color: #991b1b; padding: 15px; border-radius: 6px; margin-bottom: 20px;">
            <?php echo htmlspecialchars($error); ?>
        </div>
    <?php endif; ?>

<?php if ($trialDays > 0 && ($user === null || in_array($trialCheck, ['', TrialService::UNVERIFIED], true) || $trialRunning !== null)): ?>
        <section class="checkout-trial" aria-labelledby="checkout-trial-title">
            <h2 id="checkout-trial-title"><?php echo htmlspecialchars($trialText('title')); ?></h2>
            <?php if ($trialRunning !== null): ?>
                <p><?php echo htmlspecialchars($trialText('running', ['date' => $trialUntil])); ?></p>
            <?php elseif ($trialCheck === TrialService::UNVERIFIED): ?>
                <p><?php echo htmlspecialchars($trialText('error.unverified')); ?></p>
            <?php else: ?>
                <p id="checkout-trial-end"><?php echo htmlspecialchars($trialText('ends', ['date' => MemberI18n::formatDate($trials->endOf($trialDays), false)]) . ' ' . $trialText('no_payment')); ?></p>
                <?php if ($user === null): ?>
                    <p><a href="/login?redirect=<?php echo urlencode('/order?plan=' . $planId . '&billing=' . $billing); ?>"><?php echo htmlspecialchars($trialText('login')); ?></a></p>
                <?php else: ?>
                    <form method="post" action="">
                        <input type="hidden" name="action" value="start_trial">
                        <input type="hidden" name="csrf_token" value="<?php echo Security::instance()->generateToken('checkout_trial'); ?>">
                        <button type="submit" class="btn btn-secondary" aria-describedby="checkout-trial-end"><?php echo htmlspecialchars($trialText('button')); ?></button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
<?php endif; ?>
    <div class="checkout-grid">
        
        <!-- Left: Form -->
        <div class="checkout-form-section">
            <div class="card" style="background: white; padding: 25px; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.1);">
                <h3 style="margin-top: 0; border-bottom: 1px solid #f1f5f9; padding-bottom: 15px; margin-bottom: 20px;">Rechnungsdaten</h3>
                
                <?php if (!$user): ?>
                    <div class="alert alert-info" style="background: #eff6ff; color: #1e40af; padding: 10px; border-radius: 6px; margin-bottom: 20px; font-size: 0.9rem;">
                        <a href="/login?redirect=<?php echo urlencode((string) ($_SERVER['REQUEST_URI'] ?? '/orders.php')); ?>" style="color: inherit; font-weight: bold;">Melden Sie sich an</a>, um Ihre gespeicherten Daten zu verwenden.
                    </div>
                <?php endif; ?>

                <form method="post" action="">
                    <input type="hidden" name="csrf_token" value="<?php echo Security::instance()->generateToken('checkout_process'); ?>">
                    
<?php if ($einvoiceOn): $selectedCustomerType = cms_checkout_post_string('customer_type', 20); ?>
                    <fieldset class="checkout-fieldset" role="radiogroup" aria-required="true"<?php echo cms_checkout_field_attributes($fieldErrors, 'customer_type'); ?>>
                        <legend><?php echo htmlspecialchars(__('checkout.einvoice.type')); ?> *</legend>
                        <div class="checkout-choices">
                            <?php foreach (EInvoiceCustomer::TYPES as $customerType): ?>
                            <label class="checkout-choice">
                                <input type="radio" name="customer_type" value="<?php echo $customerType; ?>" required data-checkout-type<?php echo $selectedCustomerType === $customerType ? ' checked' : ''; ?>>
                                <span><?php echo htmlspecialchars(__('checkout.einvoice.type.' . $customerType)); ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <?php echo cms_checkout_field_error($fieldErrors, 'customer_type'); ?>

                    </fieldset>
<?php endif; ?>
                    <div class="form-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 15px;">
                        <div class="form-group">
                            <label for="checkout-first-name" style="display: block; margin-bottom: 5px; font-weight: 500;">Vorname</label>
                            <input id="checkout-first-name" autocomplete="given-name" type="text" name="first_name" class="form-control" value="<?php echo htmlspecialchars(isset($_POST['first_name']) ? cms_checkout_post_string('first_name') : (string) ($user->first_name ?? '')); ?>" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                        </div>
                        <div class="form-group">
                            <label for="checkout-last-name" style="display: block; margin-bottom: 5px; font-weight: 500;">Nachname *</label>
                            <input id="checkout-last-name" autocomplete="family-name" type="text" name="last_name" class="form-control" required<?php echo cms_checkout_field_attributes($fieldErrors, 'last_name'); ?> value="<?php echo htmlspecialchars(isset($_POST['last_name']) ? cms_checkout_post_string('last_name') : (string) ($user->last_name ?? '')); ?>" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                        <?php echo cms_checkout_field_error($fieldErrors, 'last_name'); ?></div>
                    </div>

<?php if ($einvoiceOn): ?>
                    <fieldset class="checkout-fieldset checkout-business" data-checkout-business>
                        <legend><?php echo htmlspecialchars(__('checkout.einvoice.business')); ?></legend>
                        <p class="checkout-help" data-checkout-business-note><?php echo htmlspecialchars(__('checkout.einvoice.business_note')); ?></p>
                        <div class="checkout-field">
                            <label for="checkout-company"><?php echo htmlspecialchars(__('checkout.einvoice.company')); ?> *</label>
                            <input id="checkout-company" autocomplete="organization" type="text" name="company" class="form-control" data-checkout-company value="<?php echo htmlspecialchars(cms_checkout_post_string('company', 150)); ?>"<?php echo cms_checkout_field_attributes($fieldErrors, 'company'); ?>>
                            <?php echo cms_checkout_field_error($fieldErrors, 'company'); ?>

                        </div>
                        <div class="checkout-field">
                            <label for="checkout-vat-id"><?php echo htmlspecialchars(__('checkout.einvoice.vat_id')); ?></label>
                            <input id="checkout-vat-id" type="text" name="vat_id" class="form-control" autocomplete="off" autocapitalize="characters" spellcheck="false" value="<?php echo htmlspecialchars(cms_checkout_post_string('vat_id', 60)); ?>"<?php echo cms_checkout_field_attributes($fieldErrors, 'vat_id', 'checkout-help-vat-id'); ?>>
                            <p class="checkout-help" id="checkout-help-vat-id"><?php echo htmlspecialchars(__('checkout.einvoice.vat_id_help')); ?></p>
                            <?php echo cms_checkout_field_error($fieldErrors, 'vat_id'); ?>

                        </div>
                        <div class="checkout-field">
                            <label for="checkout-buyer-reference"><?php echo htmlspecialchars(__('checkout.einvoice.reference')); ?></label>
                            <input id="checkout-buyer-reference" type="text" name="buyer_reference" class="form-control" autocomplete="off" spellcheck="false" data-checkout-reference value="<?php echo htmlspecialchars(cms_checkout_post_string('buyer_reference', 500)); ?>"<?php echo cms_checkout_field_attributes($fieldErrors, 'buyer_reference', 'checkout-help-buyer-reference'); ?>>
                            <p class="checkout-help" id="checkout-help-buyer-reference"><?php echo htmlspecialchars(__('checkout.einvoice.reference_help')); ?></p>
                            <?php echo cms_checkout_field_error($fieldErrors, 'buyer_reference'); ?>

                        </div>
                        <?php if ($xrechnungOffered): ?>
                        <div class="checkout-field" data-checkout-xrechnung>
                            <label class="checkout-choice">
                                <input type="checkbox" name="xrechnung" value="1"<?php echo cms_checkout_post_string('xrechnung', 5) !== '' ? ' checked' : ''; ?><?php echo cms_checkout_field_attributes($fieldErrors, 'xrechnung', 'checkout-help-xrechnung'); ?>>
                                <span><?php echo htmlspecialchars(__('checkout.einvoice.xrechnung')); ?></span>
                            </label>
                            <p class="checkout-help" id="checkout-help-xrechnung"><?php echo htmlspecialchars(__('checkout.einvoice.xrechnung_help')); ?></p>
                            <?php echo cms_checkout_field_error($fieldErrors, 'xrechnung'); ?>

                        </div>
                        <?php else: echo cms_checkout_field_error($fieldErrors, 'xrechnung'); endif; ?>
                    </fieldset>
<?php else: ?>
                    <div class="form-group" style="margin-bottom: 15px;">
                        <label for="checkout-company" style="display: block; margin-bottom: 5px; font-weight: 500;">Firma</label>
                        <input id="checkout-company" autocomplete="organization" type="text" name="company" class="form-control" value="<?php echo htmlspecialchars(isset($_POST['company']) ? cms_checkout_post_string('company') : (string) ''); ?>" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                    </div>
<?php endif; ?>

                    <div class="form-group" style="margin-bottom: 15px;">
                        <label for="checkout-address" style="display: block; margin-bottom: 5px; font-weight: 500;">Adresse *</label>
                        <input id="checkout-address" autocomplete="street-address" type="text" name="address" class="form-control" required<?php echo cms_checkout_field_attributes($fieldErrors, 'address'); ?> value="<?php echo htmlspecialchars(isset($_POST['address']) ? cms_checkout_post_string('address') : (string) ''); ?>" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                    <?php echo cms_checkout_field_error($fieldErrors, 'address'); ?></div>

                    <div class="form-row" style="display: grid; grid-template-columns: 1fr 2fr; gap: 20px; margin-bottom: 15px;">
                        <div class="form-group">
                            <label for="checkout-zip" style="display: block; margin-bottom: 5px; font-weight: 500;">PLZ *</label>
                            <input id="checkout-zip" autocomplete="postal-code" type="text" name="zip" class="form-control" required<?php echo cms_checkout_field_attributes($fieldErrors, 'zip'); ?> value="<?php echo htmlspecialchars(isset($_POST['zip']) ? cms_checkout_post_string('zip') : (string) ''); ?>" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                        <?php echo cms_checkout_field_error($fieldErrors, 'zip'); ?></div>
                        <div class="form-group">
                            <label for="checkout-city" style="display: block; margin-bottom: 5px; font-weight: 500;">Stadt *</label>
                            <input id="checkout-city" autocomplete="address-level2" type="text" name="city" class="form-control" required<?php echo cms_checkout_field_attributes($fieldErrors, 'city'); ?> value="<?php echo htmlspecialchars(isset($_POST['city']) ? cms_checkout_post_string('city') : (string) ''); ?>" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                        <?php echo cms_checkout_field_error($fieldErrors, 'city'); ?></div>
                    </div>

                    <div class="form-group" style="margin-bottom: 15px;">
                        <label for="checkout-country" style="display: block; margin-bottom: 5px; font-weight: 500;">Land</label>
                        <select id="checkout-country" autocomplete="country" name="country" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                            <?php foreach ($countryOptions as $countryCode => $countryLabel): ?>
                                <option value="<?php echo htmlspecialchars($countryCode); ?>" <?php echo $selectedCountry === $countryCode ? 'selected' : ''; ?>><?php echo htmlspecialchars($countryLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group" style="margin-bottom: 15px;">
                        <label for="checkout-email" style="display: block; margin-bottom: 5px; font-weight: 500;">E-Mail Adresse *</label>
                        <input id="checkout-email" autocomplete="email" type="email" name="email" class="form-control" required<?php echo cms_checkout_field_attributes($fieldErrors, 'email'); ?> value="<?php echo htmlspecialchars(isset($_POST['email']) ? cms_checkout_post_string('email') : (string) ($user->email ?? '')); ?>" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                    <?php echo cms_checkout_field_error($fieldErrors, 'email'); ?></div>

                    <div class="form-group" style="margin-bottom: 15px;">
                        <label for="checkout-payment-method" style="display: block; margin-bottom: 5px; font-weight: 500;">Zahlungsmethode</label>
                        <?php if (count($paymentMethods) > 1): ?>
                            <select id="checkout-payment-method" name="payment_method" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                                <?php foreach ($paymentMethods as $paymentMethod): ?>
                                    <option value="<?php echo htmlspecialchars($paymentMethod); ?>" <?php echo $selectedPaymentMethod === $paymentMethod ? 'selected' : ''; ?>><?php echo htmlspecialchars(cms_checkout_payment_method_label($paymentMethod)); ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input type="hidden" name="payment_method" value="<?php echo htmlspecialchars($defaultPaymentMethod); ?>">
                            <div class="form-control" style="background: #f8fafc;"><?php echo htmlspecialchars(cms_checkout_payment_method_label($defaultPaymentMethod)); ?></div>
                        <?php endif; ?>
                    </div>

                    <?php if ($termsLink['url'] !== ''): ?>
                        <div class="form-group" style="margin-bottom: 15px;">
                            <label style="display: flex; gap: 10px; align-items: flex-start; font-size: 0.95rem;">
                                <input type="checkbox" name="accept_terms" value="1" required <?php echo !empty($_POST['accept_terms']) ? 'checked' : ''; ?> style="margin-top: 3px;">
                                <span>
                                    Ich akzeptiere die <a href="<?php echo htmlspecialchars($termsLink['url']); ?>" target="_blank" rel="noopener">&nbsp;<?php echo htmlspecialchars($termsLink['title']); ?>&nbsp;</a>.
                                </span>
                            </label>
                        </div>
                    <?php endif; ?>
                    
                    <div style="margin-top: 30px;">
                        <button type="submit" class="btn btn-primary" style="background: #2563eb; color: white; border: none; padding: 12px 24px; border-radius: 6px; font-size: 1rem; font-weight: 600; cursor: pointer; width: 100%;">Zahlungspflichtig bestellen</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Right: Summary -->
        <div class="checkout-summary-section">
            <div class="card" style="background: #f8fafc; padding: 25px; border-radius: 8px; border: 1px solid #e2e8f0; position: sticky; top: 20px;">
                <h3 style="margin-top: 0; margin-bottom: 20px;">Bestellübersicht</h3>
                
                <div class="summary-item" style="margin-bottom: 15px;">
                    <strong style="display: block; color: #64748b; font-size: 0.9rem;">Paket</strong>
                    <div style="font-size: 1.1rem; font-weight: 600;"><?php echo htmlspecialchars($plan['name']); ?></div>
                </div>

                <div class="summary-item" style="margin-bottom: 15px;">
                    <strong style="display: block; color: #64748b; font-size: 0.9rem;">Abrechnungszeitraum</strong>
                    <div><?php echo $billing === 'yearly' ? 'Jährlich' : ($billing === 'lifetime' ? 'Lifetime' : 'Monatlich'); ?></div>
                </div>

                <div class="summary-item" style="margin-bottom: 15px;">
                    <strong style="display: block; color: #64748b; font-size: 0.9rem;">Zahlungsmethode</strong>
                    <div><?php echo htmlspecialchars(cms_checkout_payment_method_label($selectedPaymentMethod)); ?></div>
                </div>

                <hr style="border-color: #cbd5e1; margin: 20px 0;">

                <div class="total" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px; color: #64748b;">
                    <span>Netto:</span>
                    <span><?php echo number_format($pricingTotals['net_amount'], 2, ',', '.'); /* nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- Zahl über number_format() */ ?> €</span>
                </div>

                <?php if ($pricingTotals['tax_amount'] > 0): ?>
                    <div class="total" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px; color: #64748b;">
                        <span>MwSt. (<?php echo number_format($taxRate, 0, ',', '.'); ?> %):</span>
                        <span><?php echo number_format($pricingTotals['tax_amount'], 2, ',', '.'); /* nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- Zahl über number_format() */ ?> €</span>
                    </div>
                <?php endif; ?>

                <div class="total" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px;">
                    <span style="font-weight: 600;">Gesamtbetrag:</span>
                    <span style="font-size: 1.5rem; font-weight: bold; color: #2563eb;">
                        <?php echo number_format($pricingTotals['total_amount'], 2, ',', '.'); /* nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- Zahl über number_format() */ ?> €
                    </span>
                </div>
                <div style="text-align: right; color: #64748b; font-size: 0.85rem;">
                    <?php echo $smallBusiness ? htmlspecialchars(\CMS\Services\Payments\InvoiceService::SMALL_BUSINESS_NOTE) : ($taxIncluded ? 'inkl.' : 'zzgl.') . ' MwSt.'; ?>
                </div>

                <?php if ($termsLink['url'] !== '' || $cancellationLink['url'] !== ''): ?>
                    <hr style="border-color: #cbd5e1; margin: 20px 0;">
                    <div style="font-size: 0.9rem; color: #64748b; display: grid; gap: 6px;">
                        <?php if ($termsLink['url'] !== ''): ?>
                            <a href="<?php echo htmlspecialchars($termsLink['url']); ?>" target="_blank" rel="noopener"><?php echo htmlspecialchars($termsLink['title']); ?></a>
                        <?php endif; ?>
                        <?php if ($cancellationLink['url'] !== ''): ?>
                            <a href="<?php echo htmlspecialchars($cancellationLink['url']); ?>" target="_blank" rel="noopener"><?php echo htmlspecialchars($cancellationLink['title']); ?></a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

    </div>
    <?php endif; ?>
</div>

<?php
$content = ob_get_clean();

// Inline-Handler (onclick) blockiert die CSP; Drucken-Button per Nonce-Skript verdrahten.
\CMS\Hooks::addAction('body_end', static function (): void {
    echo '<script ' . Security::instance()->nonceAttr() . '>document.querySelectorAll("[data-cms-print]").forEach(function(b){b.addEventListener("click",function(){window.print();});});</script>' . "\n";
}, 50);

if (!$success) {
    // 4.6.0: Spalten der Kasse. Bis 4.5.4 standen hier feste 350 Pixel für die Übersicht; im Standard-Theme blieben dem Formular rund 200
    // Pixel, auf dem Handy noch weniger. Der Umbruch richtet sich nach der Breite, die das Theme dem Inhalt gibt, nicht nach dem Fenster.
    // Die dreifache Klasse wiegt so viel wie vorher das umgeschriebene style-Attribut: Regeln eines Themes wirken wie bisher mit !important.
    \CMS\Hooks::addAction('head', static function (): void {
        echo '<style ' . Security::instance()->nonceAttr() . '>'
            . '.checkout-grid.checkout-grid.checkout-grid{display:flex;flex-wrap:wrap;gap:24px 40px}'
            . '.checkout-form-section.checkout-form-section.checkout-form-section{flex:999 1 420px;min-width:0}'
            . '.checkout-summary-section.checkout-summary-section.checkout-summary-section{flex:1 1 300px;min-width:0}'
            . '.checkout-grid input,.checkout-grid select{box-sizing:border-box;max-width:100%}'
            . '</style>' . "\n";
    }, 30);
}

if ($trialDays > 0) {
    \CMS\Hooks::addAction('head', static function (): void {
        echo '<style ' . Security::instance()->nonceAttr() . '>'
            . '.checkout-trial{margin:0 0 24px;padding:20px 25px;background:#f8fafc;color:#1e293b;border:1px solid #cbd5e1;border-radius:8px}.checkout-trial h1,.checkout-trial h2{margin:0 0 8px;font-size:1.25rem;color:inherit}'
            . '.checkout-trial p{margin:0 0 12px}.checkout-trial form{margin:0}.checkout-trial button{min-height:44px;padding:10px 20px;border:1px solid #1d4ed8;border-radius:6px;background:#fff;color:#1d4ed8;font:inherit;font-weight:600;cursor:pointer}'
            . '</style>' . "\n";
    }, 30);
}

if ($einvoiceOn && !$success) {
    // 4.6.0: Regeln der Kasse mit Kundentyp. Ohne JavaScript bleiben alle Felder sichtbar, geprüft wird immer auf dem Server.
    \CMS\Hooks::addAction('head', static function (): void {
        echo '<style ' . Security::instance()->nonceAttr() . '>'
            . '.checkout-fieldset{min-width:0;margin:0 0 20px;padding:0;border:0}.checkout-fieldset[hidden],.checkout-field[hidden]{display:none}'
            . '.checkout-fieldset legend{padding:0;margin-bottom:5px;font-weight:600}'
            . '.checkout-business{padding:15px;border:1px solid #cbd5e1;border-radius:6px}.checkout-business legend{padding:0 6px;margin:0}'
            . '.checkout-choices{display:flex;flex-wrap:wrap;gap:4px 24px}.checkout-choice{display:flex;gap:10px;align-items:center;min-height:32px}.checkout-choice input{flex:none;width:18px;height:18px;margin:0}'
            . '.checkout-field{margin-bottom:15px}.checkout-field:last-child{margin-bottom:0}.checkout-field>label:not(.checkout-choice){display:block;margin-bottom:5px;font-weight:500}'
            . '.checkout-field .form-control{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:6px}'
            . '.checkout-fieldset .checkout-help{margin:5px 0 0;font-size:.875rem;color:#475569}.checkout-grid .checkout-field-error{margin:5px 0 0;font-size:.875rem;font-weight:600;color:#991b1b}'
            . '.checkout-grid .form-control[aria-invalid="true"]{border-color:#991b1b}'
            . '</style>' . "\n";
    }, 30);
    \CMS\Hooks::addAction('body_end', static function (): void {
        echo '<script ' . Security::instance()->nonceAttr() . '>' . <<<'JS'
(function () {
    var business = document.querySelector("[data-checkout-business]");
    if (!business) { return; }
    var form = business.form;
    var company = form.querySelector("[data-checkout-company]");
    var reference = form.querySelector("[data-checkout-reference]");
    var wish = form.querySelector("[data-checkout-xrechnung]");
    var wishBox = wish ? wish.querySelector("input") : null;
    var country = form.elements.country;
    form.querySelector("[data-checkout-business-note]").hidden = true;
    // Ausgeblendete Felder sind gesperrt: Der Browser schickt sie nicht mit, die Eingaben bleiben beim Umschalten stehen.
    function update() {
        var type = form.querySelector("[data-checkout-type]:checked");
        var active = !!type && type.value === "business";
        business.hidden = !active;
        business.disabled = !active;
        company.required = active;
        if (wish) {
            wish.hidden = country.value !== "DE";
            wishBox.disabled = wish.hidden;
        }
        reference.required = active && !!wishBox && wishBox.checked && !wishBox.disabled;
    }
    form.addEventListener("change", update);
    window.addEventListener("pageshow", update);
    update();
    var invalid = form.querySelector(".form-control[aria-invalid=true], [role=radiogroup][aria-invalid=true] input");
    if (invalid) { invalid.focus(); }
})();
JS
            . '</script>' . "\n";
    }, 50);
}

// Render with Theme
ThemeManager::instance()->render('page', [
    'page' => [
        'title' => 'Kasse',
        'content' => $content
    ]
]);
?>