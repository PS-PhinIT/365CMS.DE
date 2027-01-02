<?php
/**
 * Rechnungen (4.1.0, Bereich 5b): Rechnung bei Zahlungseingang und Abo-Verlängerung, Mitgliederrouten
 * (`/member/subscription/invoices`, `GET /member/invoices/{id}` und `…/{id}/xml` mit Eigentumsprüfung), Menüpunkt im
 * Mitgliederbereich, Sperrvermerk statt Löschung bei DSGVO-Löschungen und Aufbewahrungsregel (nur Anzeige).
 *
 * Vertrag mit Bereich 5a (Zahlungen):
 * - `cms_payment_succeeded(int $orderId, string $provider, array $event)` nach einer bezahlten Erstbestellung,
 * - `cms_subscription_renewed(int $subscriptionRowId, int $userId, int $renewalOrderId, int $periodEndTimestamp, bool $testMode)`
 *   nach einer Verlängerung (eigene bezahlte Zeile in `orders`).
 * Zahlungen im Testmodus (`$event['test_mode']` bzw. `$testMode`) erzeugen keine automatische Rechnung (Audit 4.2.0,
 * TMP-AP08-2): Testkäufe verbrauchten sonst Nummern im fortlaufenden Rechnungskreis, die nur per Storno zu bereinigen sind.
 *
 * Scheitert die Automatik bei eingeschalteter E-Rechnung, meldet sie einen Alarm (4.6.0, `InvoiceAlerts`).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Auth;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\DataRetentionService;
use CMS\Services\Payments\InvoiceAlerts;
use CMS\Services\Payments\InvoiceService;
use CMS\Services\Payments\UnpaidOrders;
use CMS\Services\Retention\RetentionRule;

if (!defined('ABSPATH')) {
    exit;
}

final class InvoiceHooks
{
    public const RETENTION_RULE = 'invoices.archive';
    public const UNPAID_ORDERS_RULE = 'orders.unpaid';
    public const MEMBER_LIST_ROUTE = '/member/subscription/invoices';
    public const MEMBER_DOWNLOAD_ROUTE = '/member/invoices/:id';
    public const MEMBER_XML_ROUTE = '/member/invoices/:id/xml';

    public static function register(): void
    {
        Hooks::addAction('cms_payment_succeeded', [self::class, 'onPaymentSucceeded'], 20);
        Hooks::addAction('cms_subscription_renewed', [self::class, 'onSubscriptionRenewed'], 20);

        Hooks::addAction('register_routes', static function (mixed $router = null): void {
            if (!is_object($router) || !method_exists($router, 'addRoute')) {
                return;
            }
            $router->addRoute('GET', self::MEMBER_LIST_ROUTE, static function (): void {
                require ABSPATH . 'member/invoices.php';
            });
            $router->addRoute('GET', self::MEMBER_DOWNLOAD_ROUTE, static function (string $id = '') use ($router): void {
                self::serveMemberDownload($router, $id);
            });
            $router->addRoute('GET', self::MEMBER_XML_ROUTE, static function (string $id = '') use ($router): void {
                self::serveMemberDownload($router, $id, true);
            });
        }, 20);

        // Entwarnung: Die Rechnung ist da, oder die Zahlung ist erstattet und braucht keine mehr.
        Hooks::addAction('cms_invoice_created', static function (mixed $invoiceId = 0, mixed $type = '', mixed $orderId = 0): void {
            InvoiceAlerts::resolve($type === InvoiceService::TYPE_CANCELLATION ? InvoiceAlerts::CANCELLATION_FAILED : InvoiceAlerts::INVOICE_FAILED, (int) $orderId, 'Der Beleg ist erstellt.');
        }, 20);
        Hooks::addAction('cms_payment_refunded', static function (mixed $orderId = 0): void {
            InvoiceAlerts::resolve(InvoiceAlerts::INVOICE_FAILED, (int) $orderId, 'Die Zahlung ist erstattet.');
        }, 20);

        Hooks::addFilter('member_menu_items', [self::class, 'addMemberMenuItem'], 20);

        // Rechnungen bleiben erhalten (Aufbewahrungspflicht); Löschungen setzen nur den Sperrvermerk.
        Hooks::addAction('dsgvo_delete_data', static function (mixed $userId = null, mixed $email = null): void {
            $id = is_numeric($userId) ? (int) $userId : 0;
            $address = is_string($email) ? $email : '';
            self::guard(static function () use ($id, $address): void {
                $count = InvoiceService::getInstance()->restrictForUser($id, $address);
                if ($count > 0) {
                    \CMS\AuditLogger::instance()->log(\CMS\AuditLogger::CAT_USER, 'invoices.privacy.restrict', 'DSGVO-Löschung: Rechnungen gesperrt statt gelöscht (Aufbewahrungspflicht)', 'invoice', null, ['count' => $count, 'user_id' => $id], 'warning');
                }
            });
            self::guard(static function () use ($id, $address): void {
                $count = UnpaidOrders::eraseForUser($id, $address);
                if ($count > 0) {
                    \CMS\AuditLogger::instance()->log(\CMS\AuditLogger::CAT_USER, 'orders.privacy.erase', 'DSGVO-Löschung: nie bezahlte Bestellungen gelöscht', 'order', null, ['count' => $count, 'user_id' => $id], 'warning');
                }
            });
        });
        Hooks::addAction('cms_user_deleted', static function (mixed $userId = null): void {
            self::guard(static fn () => InvoiceService::getInstance()->restrictForUser(is_numeric($userId) ? (int) $userId : 0));
        });

        // DSGVO-Auskunft (Art. 15): Rechnungen als JSON-Datei; Selbstauskunft im Mitgliederbereich.
        Hooks::addAction('dsgvo_export_data', static function (mixed $userId = null, mixed $email = null): void {
            self::guard(static fn () => \CMS\Services\Payments\InvoicePrivacy::handleExport($userId, $email));
        }, 10);
        Hooks::addFilter('cms_member_export_data', static function (mixed $export = [], mixed $userId = 0, mixed $email = ''): mixed {
            if (!is_array($export)) {
                return $export;
            }
            try {
                $invoices = InvoiceService::getInstance()->exportForPrivacy((int) $userId, is_string($email) ? $email : '');
                if ($invoices !== []) {
                    $export['invoices'] = \CMS\Services\Payments\InvoicePrivacy::document((int) $userId, (string) $email, $invoices);
                }
            } catch (\Throwable $e) {
                error_log('365CMS Rechnungen (Selbstauskunft): ' . $e->getMessage());
            }

            return $export;
        }, 20);

        Hooks::addAction('cms_init', [self::class, 'registerRetentionRule'], 20);
    }

    public static function onPaymentSucceeded(mixed $orderId = 0, mixed $provider = '', mixed $event = []): void
    {
        self::guard(static function () use ($orderId, $event): void {
            $service = InvoiceService::getInstance();
            if ($service->settings()['auto_create'] !== '1') {
                return;
            }
            if (is_array($event) && !empty($event['test_mode'])) {
                self::skipTestPayment((int) $orderId);
                return;
            }
            self::createAutomatically($service, (int) $orderId, ['source' => 'payment'], 'Automatische Rechnung nicht erstellt.');
        });
    }

    public static function onSubscriptionRenewed(mixed $subscriptionRowId = 0, mixed $userId = 0, mixed $renewalOrderId = 0, mixed $periodEnd = 0, mixed $testMode = false): void
    {
        self::guard(static function () use ($renewalOrderId, $periodEnd, $testMode): void {
            $service = InvoiceService::getInstance();
            if ($service->settings()['auto_create'] !== '1') {
                return;
            }
            if ($testMode === true) {
                self::skipTestPayment((int) $renewalOrderId);
                return;
            }
            $options = ['source' => 'renewal'];
            if ((int) $periodEnd > 0) {
                $options['period_end'] = (int) $periodEnd;
            }
            self::createAutomatically($service, (int) $renewalOrderId, $options, 'Rechnung zur Verlängerung nicht erstellt.');
        });
    }

    /** @param array<string, mixed> $options */
    private static function createAutomatically(InvoiceService $service, int $orderId, array $options, string $failure): void
    {
        $result = [];
        try {
            $result = $service->createForOrder($orderId, $options);
            if (!empty($result['success'])) {
                return;
            }
            Logger::instance()->withChannel('invoices')->warning($failure, ['order' => $orderId, 'error' => (string) ($result['error'] ?? '')]);
        } finally {
            // Ausgeschaltet bleibt es beim Eintrag im Protokoll wie in 4.5.4.
            if (empty($result['success']) && $service->settings()['einvoice_mode'] !== InvoiceService::EINVOICE_OFF) {
                InvoiceAlerts::invoiceFailed($orderId, $result);
            }
        }
    }

    private static function skipTestPayment(int $orderId): void
    {
        Logger::instance()->withChannel('invoices')->info('Keine automatische Rechnung: Zahlung im Testmodus.', ['order' => $orderId]);
    }

    /**
     * Unterpunkt „Rechnungen“ unter „Abo & Bestellungen“ (nur wenn der Abo-Bereich sichtbar ist).
     */
    public static function addMemberMenuItem(mixed $items = []): mixed
    {
        if (!is_array($items)) {
            return $items;
        }
        foreach ($items as $item) {
            if (is_array($item) && ($item['slug'] ?? '') === 'subscription') {
                $items[] = [
                    'slug' => 'invoices',
                    'label' => \CMS\Member\MemberI18n::t('member.nav.invoices'),
                    'icon' => '🧾',
                    'url' => self::MEMBER_LIST_ROUTE,
                    'category' => 'account',
                    'priority' => 21,
                    'parent_slug' => 'subscription',
                ];
                break;
            }
        }

        return $items;
    }

    public static function registerRetentionRule(): void
    {
        DataRetentionService::registerRule(new RetentionRule(
            self::RETENTION_RULE,
            // Audit 4.3.6 (REFS-09): Sprachschlüssel statt fester deutscher Texte.
            RetentionRule::text('retention.rule.' . self::RETENTION_RULE, 'Rechnungen'),
            RetentionRule::text(
                'retention.rule.' . self::RETENTION_RULE . '_desc',
                'Aufbewahrung 8 Jahre ab Ende des Ausstellungsjahres (§ 147 AO, § 14b UStG). Keine automatische Löschung; DSGVO-Löschungen setzen einen Sperrvermerk.'
            ),
            static fn (): int => 0,
            static fn (): int => 0,
            static fn (): int => 0,
            '/admin/invoices',
        ));
        DataRetentionService::registerRule(new RetentionRule(
            self::UNPAID_ORDERS_RULE,
            RetentionRule::text('retention.rule.' . self::UNPAID_ORDERS_RULE, 'Nie bezahlte Bestellungen'),
            RetentionRule::text(
                'retention.rule.' . self::UNPAID_ORDERS_RULE . '_desc',
                'Stornierte, fehlgeschlagene und abgebrochene Online-Bestellungen ohne Zahlung und ohne Rechnung. Offene Käufe auf Rechnung bleiben.'
            ),
            static fn (): int => UnpaidOrders::days(),
            static fn (): int => UnpaidOrders::countDue(),
            static fn (): int => UnpaidOrders::prune(),
            '/admin/packages',
        ));
    }

    /**
     * Rechnungs-PDF oder XML der E-Rechnung ausliefern (Mitgliederbereich). Fremde oder unbekannte Rechnungen und Rechnungen ohne XML
     * → 404, ohne die Existenz zu verraten.
     */
    public static function serveMemberDownload(object $router, string $id, bool $xml = false): void
    {
        $auth = Auth::instance();
        if (!$auth->isLoggedIn()) {
            $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? self::MEMBER_LIST_ROUTE);
            require_once ABSPATH . 'member/includes/class-member-controller.php';
            $router->redirect(\CMS\MemberArea\MemberController::loginRedirectPath($requestUri));

            return;
        }
        $userId = (int) ($auth->getCurrentUser()->id ?? 0);
        $canViewAll = $auth->isAdmin() && $auth->hasCapability('invoices.view');
        $service = InvoiceService::getInstance();
        $file = match (true) {
            !ctype_digit($id) => null,
            $xml => $service->xmlDownloadFor((int) $id, $userId, $canViewAll),
            default => $service->downloadFor((int) $id, $userId, $canViewAll),
        };
        if ($file === null) {
            $router->render404();

            return;
        }
        $xml ? self::sendXml($file['path'], $file['filename']) : self::sendPdf($file['path'], $file['filename']);
    }

    public static function sendPdf(string $path, string $filename): never
    {
        self::send($path, $filename, 'application/pdf');
    }

    /** XML der E-Rechnung immer als Anhang, nie zur Anzeige im Browser (4.6.0). */
    public static function sendXml(string $path, string $filename): never
    {
        self::send($path, $filename, 'application/xml');
    }

    private static function send(string $path, string $filename, string $type): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $type);
        header('Content-Disposition: attachment; filename="' . str_replace(['"', '\\', "\r", "\n"], '', $filename) . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');
        readfile($path);
        exit;
    }

    private static function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            try {
                Logger::instance()->withChannel('invoices')->warning('Rechnungs-Aktion fehlgeschlagen.', ['exception' => $e->getMessage()]);
            } catch (\Throwable) {
            }
        }
    }
}
