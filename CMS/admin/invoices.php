<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Rechnungen – Entry Point (4.1.0, Bereich 5b)
 * Route: /admin/invoices
 *
 * Liste und Download (`?download=<id>`, XML der E-Rechnung `?xml=<id>`), Rechnung für eine bezahlte Bestellung manuell erstellen (z. B. Rechnungskauf),
 * Storno-Rechnung erstellen, Mail erneut senden, Einstellungen (Nummernkreis, Absender, Steuermodus).
 * E-Rechnung (4.6.0): `?create=<Bestellung>` öffnet die Angaben einer Bestellung, `?reissue=<id>` dieselben zum Stornieren und neu Ausstellen,
 * `?sample=zugferd|zugferd-xml|xrechnung` liefert ein Muster ohne Nummer, Speicherung und Mail (`manage_settings`).
 * POST-Aktionen (Feld `action`): prepare, preview, create, reissue, cancel, resend, remove_files (Dateien ohne Rechnung), settings, einvoice_settings,
 * einvoice_check, einvoice_hint.
 * Rechte (Audit 4.3.6, ACCESS-06, Entscheidung F8-10): Seite, Liste und Download mit `invoices.view` (lesend);
 * Erstellen, Storno und Versand zusätzlich `invoices.manage`; Einstellungen zusätzlich `manage_settings`.
 */

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Http\ListPagination;
use CMS\Services\FeatureHooks\InvoiceHooks;
use CMS\Services\Payments\EInvoice\EInvoiceCustomer;
use CMS\Services\Payments\EInvoice\EInvoicePolicy;
use CMS\Services\Payments\EInvoice\EInvoiceProfile;
use CMS\Services\Payments\EInvoice\EInvoiceSetup;
use CMS\Services\Payments\InvoiceService;

/** Höchstzahl der Bestellungen im Formular „Rechnung für Bestellung erstellen“. */
const CMS_ADMIN_INVOICES_ORDER_LIMIT = 200;

function cms_admin_invoices_can_access(): bool
{
    // Release-Prüfung 4.1.0 (FUN-410-59): wie Bestellungen/Pakete nur bei aktivem Kernmodul (Menü blendet die Seite sonst aus).
    return Auth::instance()->hasCapability('invoices.view') && \CMS\Services\AdminMenu\DelegatedAdminAccess::canAccess('invoices', 'invoices.view')
        && \CMS\Services\CoreModuleService::getInstance()->isAdminPageEnabled('invoices');
}

/**
 * Audit 4.3.6 (ACCESS-06, F8-10): Recht je POST-Aktion. `invoices.view` öffnet die Seite (auch delegiert, ohne Admin-Rolle)
 * und erlaubt nur Lesen und Download; bisher führte der post_handler mit diesem Recht auch Anlegen, Storno, erneuten
 * Versand und das Speichern der Einstellungen (Nummernkreis, Absender) aus.
 */
function cms_admin_invoices_action_capability(string $action): ?string
{
    return match ($action) {
        'create', 'cancel', 'resend', 'prepare', 'preview', 'reissue', 'remove_files' => 'invoices.manage',
        'settings', 'einvoice_settings', 'einvoice_check', 'einvoice_hint' => 'manage_settings',
        default => null,
    };
}

function cms_admin_invoices_may(string $action): bool
{
    $capability = cms_admin_invoices_action_capability($action);

    return $capability !== null && Auth::instance()->hasCapability($capability);
}

if (!cms_admin_invoices_can_access()) {
    header('Location: /');
    exit;
}

// DSGVO-Auskunft: Export-Datei (Name streng geprüft, liegt im privaten Speicher).
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['privacy_export'])) {
    $cmsInvoiceExport = is_string($_GET['privacy_export']) ? \CMS\Services\Payments\InvoicePrivacy::exportPath($_GET['privacy_export']) : null;
    if ($cmsInvoiceExport !== null) {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . basename($cmsInvoiceExport) . '"');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- Pfad nur aus InvoicePrivacy::exportPath() (festes Namensmuster im privaten Speicher)
        readfile($cmsInvoiceExport);
        exit;
    }
    header('Location: /admin/invoices', true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['download'])) {
    $cmsInvoiceDownloadId = is_string($_GET['download']) && ctype_digit($_GET['download']) ? (int) $_GET['download'] : 0;
    $cmsInvoiceFile = $cmsInvoiceDownloadId > 0
        ? InvoiceService::getInstance()->downloadFor($cmsInvoiceDownloadId, (int) (Auth::instance()->currentUser()->id ?? 0), true)
        : null;
    if ($cmsInvoiceFile !== null) {
        InvoiceHooks::sendPdf($cmsInvoiceFile['path'], $cmsInvoiceFile['filename']);
    }
    $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => 'Rechnung nicht gefunden oder PDF beschädigt (Prüfsumme stimmt nicht).', 'details' => [], 'error_details' => [], 'report_payload' => []];
    header('Location: /admin/invoices', true, 303);
    exit;
}

// XML einer E-Rechnung (4.6.0), gleiche Prüfung wie beim PDF.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['xml'])) {
    $cmsInvoiceXmlId = is_string($_GET['xml']) && ctype_digit($_GET['xml']) ? (int) $_GET['xml'] : 0;
    $cmsInvoiceXml = $cmsInvoiceXmlId > 0
        ? InvoiceService::getInstance()->xmlDownloadFor($cmsInvoiceXmlId, (int) (Auth::instance()->currentUser()->id ?? 0), true)
        : null;
    if ($cmsInvoiceXml !== null) {
        InvoiceHooks::sendXml($cmsInvoiceXml['path'], $cmsInvoiceXml['filename']);
    }
    $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => 'Zu dieser Rechnung gibt es kein XML, oder die Datei ist beschädigt (Prüfsumme stimmt nicht).', 'details' => [], 'error_details' => [], 'report_payload' => []];
    header('Location: /admin/invoices', true, 303);
    exit;
}

// Muster einer E-Rechnung (4.6.0), nur im Arbeitsspeicher erzeugt.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['sample'])) {
    $cmsInvoiceSampleType = ['zugferd' => [EInvoiceProfile::ZUGFERD, 'pdf'], 'zugferd-xml' => [EInvoiceProfile::ZUGFERD, 'xml'], 'xrechnung' => [EInvoiceProfile::XRECHNUNG, 'xml']][is_string($_GET['sample']) ? $_GET['sample'] : ''] ?? ['', ''];
    $cmsInvoiceSample = cms_admin_invoices_may('einvoice_settings')
        ? (new EInvoiceSetup(InvoiceService::getInstance()))->sample(...$cmsInvoiceSampleType)
        : ['error' => 'Keine Berechtigung: Diese Aktion erfordert das Recht „manage_settings“.'];
    if ($cmsInvoiceSample['error'] === '') {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        // Ein PDF darf der Browser zeigen, XML nie (S460-13).
        header('Content-Type: ' . ($cmsInvoiceSampleType[1] === 'pdf' ? 'application/pdf' : 'application/xml'));
        header('Content-Disposition: ' . ($cmsInvoiceSampleType[1] === 'pdf' ? 'inline' : 'attachment') . '; filename="' . $cmsInvoiceSample['filename'] . '"');
        header('Content-Length: ' . strlen($cmsInvoiceSample['bytes']));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');
        echo $cmsInvoiceSample['bytes'];
        exit;
    }
    $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => $cmsInvoiceSample['error'], 'details' => [], 'error_details' => [], 'report_payload' => []];
    header('Location: /admin/invoices', true, 303);
    exit;
}

/** Eingaben für die folgende Seite merken, damit sie auch ohne JavaScript stehen bleiben. */
function cms_admin_invoices_keep_draft(string $form, array $fields): void
{
    $_SESSION['admin_invoices_draft'] = ['form' => $form, 'time' => time(), 'fields' => $fields];
}

/** @return array<string, mixed>|null gemerkte Eingaben dieses Formulars, genau einmal */
function cms_admin_invoices_pull_draft(string $form): ?array
{
    $draft = $_SESSION['admin_invoices_draft'] ?? null;
    if (!is_array($draft) || ($draft['form'] ?? '') !== $form) {
        return null;
    }
    unset($_SESSION['admin_invoices_draft']);

    return time() - (int) ($draft['time'] ?? 0) <= 600 && is_array($draft['fields'] ?? null) ? $draft['fields'] : null;
}

/**
 * Eingaben des Formulars „Rechnung erstellen“, nur bekannte Felder. Was fehlt, kommt aus `$recipient`.
 *
 * @param array<string, string> $recipient aus InvoiceService::recipientForOrder()
 * @return array{customer: array<string, string>, tax_mode: string, format: string, confirm_plain: bool, reason: string, send_mail: bool}
 */
function cms_admin_invoices_form_values(array $post, array $recipient): array
{
    $text = static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';
    $customer = $recipient;
    foreach ($recipient as $key => $value) {
        if (is_scalar($post['customer'][$key] ?? null)) {
            $customer[$key] = $text($post['customer'][$key]);
        }
    }
    if (!in_array($customer['type'], EInvoiceCustomer::TYPES, true)) {
        $customer['type'] = $recipient['type'];
    }
    if ($text($post['customer_vat_id'] ?? '') !== '') {
        $customer['vat_id'] = $text($post['customer_vat_id']);
    }

    return [
        'customer' => $customer,
        'tax_mode' => $text($post['tax_mode'] ?? ''),
        'format' => $text($post['invoice_format'] ?? ''),
        'confirm_plain' => !empty($post['confirm_plain']),
        'reason' => $text($post['reason'] ?? ''),
        'send_mail' => !empty($post['send_mail']),
    ];
}

/**
 * Optionen für createForOrder(): vom Empfänger nur, was von der Bestellung abweicht. So bleibt eine unveränderte Rechnung dieselbe wie
 * die der Automatik, und eine nur vorbelegte USt-IdNr. zählt nicht als Eingabe der Verwaltung (D46-17).
 *
 * @param array<string, mixed> $values aus cms_admin_invoices_form_values()
 * @param array<string, string> $recipient
 * @return array<string, mixed>
 */
function cms_admin_invoices_options(array $values, array $recipient): array
{
    $changed = array_filter($values['customer'], static fn (string $value, string $key): bool => $key === 'vat_id'
        ? EInvoiceCustomer::normalizeVatId($value) !== EInvoiceCustomer::normalizeVatId($recipient[$key]) : $value !== $recipient[$key], ARRAY_FILTER_USE_BOTH);
    if (isset($changed['company'])) {
        $changed['type'] = $values['customer']['type']; // sonst leitete der Dienst den Kundentyp neu aus der Firma ab
    }

    return ['tax_mode' => $values['tax_mode'], 'customer' => $changed, 'einvoice' => $values['format']];
}

/** Bezeichnungen aus der Prüfung (ohne den Zusatz in Klammern) → Feld im Formular. */
const CMS_ADMIN_INVOICES_FIELDS = ['Name des Leistungsempfängers' => 'name', 'Straße des Leistungsempfängers' => 'street', 'PLZ des Leistungsempfängers' => 'zip',
    'Ort des Leistungsempfängers' => 'city', 'Land des Leistungsempfängers' => 'country', 'USt-IdNr. des Leistungsempfängers' => 'vat_id',
    'E-Mail des Leistungsempfängers' => 'email', 'Referenz des Leistungsempfängers' => 'buyer_reference'];

/**
 * Angaben für das Formular einer Bestellung (`?create=`) oder einer Neuausstellung (`?reissue=`).
 *
 * @return array<string, mixed>|null null ohne Auswahl; sonst `problem` oder die Felder des Formulars
 */
function cms_admin_invoices_form(InvoiceService $service, array $query): ?array
{
    $id = static fn (string $key): int => is_string($query[$key] ?? null) && ctype_digit($query[$key]) ? (int) $query[$key] : 0;
    if (!cms_admin_invoices_may('create') || (!isset($query['create']) && !isset($query['reissue']))) {
        return null;
    }
    $original = null;
    $orderId = $id('create');
    if (isset($query['reissue'])) {
        $original = $service->invoice($id('reissue'));
        $orderId = (int) ($original['order_id'] ?? 0);
        if ($original === null || $original['type'] !== InvoiceService::TYPE_INVOICE || $service->activeInvoiceNumberForOrder($orderId) !== $original['invoice_number']) {
            return ['problem' => 'Diese Rechnung lässt sich nicht neu ausstellen. Sie ist schon storniert, oder die Bestellung fehlt.'];
        }
    }
    $recipient = $service->recipientForOrder($orderId);
    if ($recipient === null || !$recipient['paid']) {
        return ['problem' => 'Die Bestellung fehlt oder ist nicht bezahlt. Rechnungen gibt es nur für bezahlte Bestellungen.'];
    }
    if ($original === null && ($number = $service->activeInvoiceNumberForOrder($orderId)) !== null) {
        return ['problem' => 'Für diese Bestellung gibt es schon die Rechnung ' . $number . '.'];
    }

    $start = ['send_mail' => $service->settings()['send_mail'] === '1'];
    if ($original !== null) {
        // Vorbelegt wie die alte Rechnung, damit frühere Änderungen der Verwaltung nicht verloren gehen.
        $old = array_intersect_key(array_filter((array) ($original['snapshot']['customer'] ?? []), is_string(...)), $recipient['customer']);
        if (($old['company'] ?? '') === '' && $recipient['customer']['name'] === '' && ($old['name'] ?? '') === $recipient['customer']['company']) {
            $old = ['company' => $old['name'] ?? '', 'name' => ''] + $old; // ohne Person steht die Firma auf der Rechnung als Name
        }
        $start['customer'] = $old;
        $automatic = $service->previewForOrder($orderId, cms_admin_invoices_options(cms_admin_invoices_form_values($start, $recipient['customer']), $recipient['customer']));
        $start['tax_mode'] = ($automatic['snapshot']['tax_mode'] ?? '') === $original['tax_mode'] ? '' : $original['tax_mode'];
    }
    $draft = cms_admin_invoices_pull_draft($original === null ? 'create-' . $orderId : 'reissue-' . $original['id']);
    $values = cms_admin_invoices_form_values($draft ?? $start, $recipient['customer']);
    $options = cms_admin_invoices_options($values, $recipient['customer']);
    $automatic = $service->previewForOrder($orderId, ['einvoice' => ''] + $options);
    $preview = $values['format'] === '' || !EInvoicePolicy::isChoice($values['format']) ? $automatic : $service->previewForOrder($orderId, $options);
    $fieldErrors = [];
    foreach ($preview['missing'] as $missing) {
        $field = CMS_ADMIN_INVOICES_FIELDS[explode(' (', $missing)[0]] ?? '';
        if ($field !== '') {
            $fieldErrors[$field] = $missing;
        }
    }

    return [
        'problem' => '',
        'order_id' => $orderId,
        'order_number' => $recipient['order_number'],
        'original' => $original,
        'values' => $values,
        'type_derived' => $recipient['type_source'] === EInvoiceCustomer::SOURCE_DERIVED && $values['customer']['type'] === $recipient['customer']['type'],
        'automatic' => $automatic,
        'preview' => $preview,
        'field_errors' => $fieldErrors,
    ];
}

/**
 * „Prüfen“, „Rechnung erstellen“ und „Stornieren und neu ausstellen“.
 *
 * @return array<string, mixed>
 */
function cms_admin_invoices_issue(InvoiceService $service, string $action, array $post, int $actorId): array
{
    $invoiceId = max(0, (int) (is_scalar($post['invoice_id'] ?? null) ? $post['invoice_id'] : 0));
    $original = $invoiceId > 0 ? $service->invoice($invoiceId) : null;
    $orderId = $original !== null ? (int) $original['order_id'] : max(0, (int) (is_scalar($post['order_id'] ?? null) ? $post['order_id'] : 0));
    $recipient = $service->recipientForOrder($orderId);
    if ($recipient === null || ($action === 'reissue' && $original === null)) {
        return ['success' => false, 'error' => $recipient === null ? 'Bestellung nicht gefunden.' : 'Rechnung nicht gefunden.'];
    }
    $reissue = $original !== null;
    $values = cms_admin_invoices_form_values($post, $recipient['customer']);
    $options = cms_admin_invoices_options($values, $recipient['customer']);
    if (!isset($post['customer'])) {
        // Kurzes Formular ohne Angaben zum Empfänger: wie bis 4.5.4.
        $options = ['tax_mode' => $values['tax_mode'], 'customer_vat_id' => is_scalar($post['customer_vat_id'] ?? null) ? trim((string) $post['customer_vat_id']) : '', 'einvoice' => $values['format']];
    }
    $back = ['redirect' => $reissue ? '/admin/invoices?reissue=' . $invoiceId : '/admin/invoices?create=' . $orderId];
    $keep = static function (string $form) use ($post): void {
        cms_admin_invoices_keep_draft($form, array_intersect_key($post, array_flip(['customer', 'customer_vat_id', 'tax_mode', 'invoice_format', 'confirm_plain', 'reason', 'send_mail'])));
    };
    $form = $reissue ? 'reissue-' . $invoiceId : 'create-' . $orderId;
    $refuse = static function (string $error, array $details = []) use ($keep, $form, $back): array {
        $keep($form);

        return ['success' => false, 'error' => $error, 'details' => $details] + $back;
    };

    if ($action === 'prepare') {
        $keep($form);

        return ['success' => true, 'type' => 'info', 'message' => 'Prüfe die Angaben und erstelle dann die Rechnung.'] + $back;
    }
    // Vor der Vergabe prüfen: Für ein Neuausstellen wird sonst schon storniert, obwohl eine Angabe fehlt.
    if (!$recipient['paid']) {
        return ['success' => false, 'error' => 'Rechnungen werden nur für bezahlte Bestellungen erstellt.'];
    }
    $preview = $service->previewForOrder($orderId, $options);
    if ($action !== 'create' && $preview['error'] !== '') {
        return $refuse($preview['error']);
    }
    if ($values['format'] === EInvoicePolicy::PLAIN && !$values['confirm_plain']) {
        $automatic = $service->previewForOrder($orderId, ['einvoice' => ''] + $options);
        if ($automatic['format'] !== '' || $automatic['blocked']) {
            return $refuse('Bitte bestätige, dass du diese Rechnung als einfaches PDF ausstellen willst.');
        }
    }
    if ($action === 'preview') {
        $keep($form);

        return $preview['missing'] !== []
            ? ['success' => true, 'type' => 'warning', 'message' => 'Es fehlen noch Angaben:', 'details' => $preview['missing']] + $back
            : ['success' => true, 'message' => 'Die Angaben sind vollständig. Erstellt wurde noch nichts.'] + $back;
    }
    $options += ['send_mail' => $values['send_mail'], 'created_by' => $actorId, 'source' => 'admin'];
    if (!$reissue) {
        $result = $service->createForOrder($orderId, $options);
        if (empty($result['success'])) {
            $keep($form);

            return $result + $back;
        }

        return $result;
    }
    if ($preview['missing'] !== []) {
        return $refuse('Nichts storniert: Für die neue Rechnung fehlen noch Angaben.', $preview['missing']);
    }
    $result = $service->cancelAndReissue($invoiceId, $values['reason'], $options);
    if (empty($result['success'])) {
        // Ist schon storniert, geht es mit dem Formular der Bestellung weiter.
        $cancelled = isset($result['cancellation']);
        $keep($cancelled ? 'create-' . $orderId : $form);

        return $result + ($cancelled ? ['redirect' => '/admin/invoices?create=' . $orderId] : $back);
    }

    return $result;
}

/**
 * @param array<string, mixed> $result
 * @param array<string, mixed> $context
 * @return array<string, mixed>
 */
function cms_admin_invoices_audit(array $result, string $action, string $description, array $context = []): array
{
    if (!empty($result['success']) && empty($result['existing'])) {
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_SETTING, 'invoices.' . $action, $description, 'invoice', isset($result['invoice']['id']) ? (int) $result['invoice']['id'] : null, $context, 'info');
        } catch (\Throwable) {
        }
    }

    return $result;
}

/**
 * „Angaben prüfen“ in der Karte „E-Rechnung“: prüft die Eingaben samt Muster, ohne sie zu speichern.
 *
 * @return array<string, mixed>
 */
function cms_admin_invoices_check(InvoiceService $service, EInvoiceSetup $setup, array $post): array
{
    $input = $service->einvoiceInput($post);
    if ($input['error'] !== '') {
        return ['success' => false, 'error' => $input['error']];
    }
    $settings = $input['values'] + $service->settings();
    $open = EInvoiceSetup::open($setup->checklist($settings));
    if ($open !== []) {
        return ['success' => true, 'type' => 'warning', 'message' => 'Für E-Rechnungen sind noch nicht alle Angaben da. Gespeichert wurde nichts.', 'details' => $open];
    }
    $sample = $setup->sample(EInvoiceProfile::ZUGFERD, 'pdf', $settings);

    return $sample['error'] !== '' ? ['success' => false, 'error' => $sample['error']]
        : ['success' => true, 'message' => 'Alle Angaben sind da, und ein Muster ließ sich erzeugen. Gespeichert wurde noch nichts.'];
}

/**
 * Entfernt ausgewählte Dateien ohne Rechnung (4.6.0). Der Dienst prüft jede noch einmal; ins Audit-Protokoll kommen die Namen.
 *
 * @return array<string, mixed>
 */
function cms_admin_invoices_remove_files(InvoiceService $service, array $post): array
{
    $files = is_array($post['files'] ?? null) ? $post['files'] : [];
    if ($files === [] || empty($post['confirm'])) {
        return ['success' => false, 'error' => $files === [] ? 'Bitte wähle mindestens eine Datei aus.' : 'Bitte bestätige, dass die ausgewählten Dateien zu keiner Rechnung gehören. Nichts wurde entfernt.'];
    }
    $result = $service->removeOrphanFiles($files);
    if ($result['removed'] === []) {
        return ['success' => false, 'error' => 'Nichts entfernt. Die Dateien gehören zu einer Rechnung, sind noch zu neu oder fehlen schon.'];
    }

    return cms_admin_invoices_audit(
        ['success' => true, 'message' => count($result['removed']) . ' Datei(en) ohne Rechnung entfernt.' . ($result['kept'] !== [] ? ' ' . count($result['kept']) . ' blieben, weil sie die Prüfung nicht bestanden.' : '')],
        'remove_files',
        'Dateien ohne Rechnung entfernt',
        ['files' => $result['removed']]
    );
}

$sectionPageConfig = [
    'section' => 'invoices',
    'route_path' => '/admin/invoices',
    'view_file' => __DIR__ . '/views/subscriptions/invoices.php',
    'page_title' => 'Rechnungen',
    'active_page' => 'invoices',
    'csrf_action' => 'admin_invoices',
    'module_factory' => static fn (): InvoiceService => InvoiceService::getInstance(),
    'data_loader' => static function (InvoiceService $service): array {
        $listState = \CMS\Services\AdminLists\ListStateResolver::fromRequest('invoices');
        $query = $listState->filter('q');
        $filter = ['q' => $query, 'einvoice' => $listState->filter('einvoice')];
        // 4.4.6: seitenweise statt fest der neuesten 200; ältere Rechnungen waren nur über ihre Nummer zu finden.
        $paging = ListPagination::resolve($service->countInvoices($filter), ListPagination::page($_GET['page'] ?? 1), $listState->perPage);
        $settings = $service->settings();
        $seller = $service->seller($settings);
        $setup = new EInvoiceSetup($service);
        $available = $service->einvoiceAvailable();
        $einvoiceOn = $settings['einvoice_mode'] !== InvoiceService::EINVOICE_OFF;
        $einvoiceDraft = cms_admin_invoices_pull_draft('einvoice');
        $einvoiceSettings = ($einvoiceDraft !== null ? $service->einvoiceInput($einvoiceDraft)['values'] : []) + $settings;

        return [
            'form' => cms_admin_invoices_form($service, $_GET),
            'einvoice' => [
                'available' => $available,
                'on' => $einvoiceOn,
                // Format in der Liste erst, wenn es etwas zu unterscheiden gibt; sonst bleibt die Liste wie in 4.5.4.
                'listed' => $einvoiceOn || ($available && array_any(EInvoiceProfile::FORMATS, static fn (string $format): bool => $service->countInvoices(['einvoice' => $format]) > 0)),
                'settings' => $einvoiceSettings,
                'country' => $service->einvoiceSeller(['sender_country_code' => ''] + $einvoiceSettings)['country_code'],
                'phone' => $service->seller(['sender_phone' => ''] + $einvoiceSettings)['data']['phone'],
                'checklist' => $available && cms_admin_invoices_may('settings') ? $setup->checklist($einvoiceSettings) : [],
                'open' => $einvoiceOn ? EInvoiceSetup::open($setup->checklist($settings)) : [],
                'hint' => !$einvoiceOn && $settings['einvoice_hint_hidden'] !== '1' && cms_admin_invoices_may('settings'),
            ],
            'invoices' => $service->listInvoices($filter, $paging['per_page'], $paging['offset'], $listState->sort),
            'list_state' => $listState,
            'pagination' => $paging,
            // Liest den ganzen Rechnungsordner, deshalb nur auf der ersten Seite ohne Filter.
            'orphan_files' => $paging['offset'] === 0 && array_filter($filter) === [] ? $service->orphanFiles() : [],
            'orders' => $service->ordersWithoutInvoice(CMS_ADMIN_INVOICES_ORDER_LIMIT),
            'settings' => $settings,
            'seller' => $seller,
            'seller_missing' => array_values(array_filter(
                InvoiceService::missingMandatoryFields(['seller' => $seller['data'], 'small_amount' => true]),
                static fn (string $label): bool => str_contains($label, 'Leistenden')
            )),
            'tax_id_missing' => $seller['data']['tax_number'] === '' && $seller['data']['vat_id'] === '',
            'own_vat_id_hint' => $service->needsOwnVatIdHint($settings),
            'next_numbers' => $service->nextNumbers(),
            'query' => $query,
            'privacy_exports' => \CMS\Services\Payments\InvoicePrivacy::listExports(),
            'can_manage' => cms_admin_invoices_may('create'),
            'can_settings' => cms_admin_invoices_may('settings'),
        ];
    },
    'access_checker' => static fn (): bool => cms_admin_invoices_can_access(),
    'access_denied_route' => '/',
    'redirect_path_resolver' => static fn (mixed $module = null, string $section = '', mixed $result = null): string => is_array($result) && is_string($result['redirect'] ?? null) ? $result['redirect'] : '/admin/invoices',
    'post_handler' => static function (InvoiceService $service, string $section, array $post): array {
        $action = is_string($post['action'] ?? null) ? (string) $post['action'] : '';
        $capability = cms_admin_invoices_action_capability($action);
        if ($capability !== null && !Auth::instance()->hasCapability($capability)) {
            return ['success' => false, 'error' => 'Keine Berechtigung: Diese Aktion erfordert das Recht „' . $capability . '“.'];
        }
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? trim((string) $post[$key]) : '';
        $actorId = (int) (Auth::instance()->currentUser()->id ?? 0);
        $withNumber = static fn (array $result, string $message): array => !empty($result['success'])
            ? ['success' => true, 'message' => (!empty($result['existing']) ? 'Für diese Bestellung besteht bereits die Rechnung ' : $message) . (string) ($result['invoice']['invoice_number'] ?? '') . '.'
                . (InvoiceService::lacksOwnVatId((array) ($result['invoice']['snapshot'] ?? [])) ? ' Die Rechnung mit Reverse Charge nennt keine eigene USt-IdNr.; trage sie beim Absender ein.' : '')] + $result
            : $result;

        $setup = new EInvoiceSetup($service);
        // Nach „Angaben prüfen“ und nach einer Ablehnung stehen die Eingaben weiter in der Karte.
        $einvoice = static function (array $result, bool $keep = false) use ($post): array {
            if ($keep || empty($result['success'])) {
                cms_admin_invoices_keep_draft('einvoice', array_intersect_key($post, array_flip(['einvoice_mode', 'einvoice_allow_xrechnung', 'sender_country_code', 'sender_contact', 'sender_phone'])));
            }

            return $result;
        };
        // Angaben zur E-Rechnung laufen auch hier durch die Prüfung vor dem Einschalten.
        $settings = static function (array $post) use ($service, $setup): array {
            $einvoiceFields = $service->einvoiceInput($post);
            $result = $service->saveSettings(array_diff_key($post, $einvoiceFields['values']));

            return !empty($result['success']) && ($einvoiceFields['values'] !== [] || $einvoiceFields['error'] !== '') ? $setup->save($post) : $result;
        };
        $reissue = static function (array $result) use ($withNumber, $post): array {
            if (isset($result['cancellation'])) {
                cms_admin_invoices_audit(['success' => true, 'invoice' => $result['cancellation']], 'cancel', 'Storno-Rechnung erstellt', ['cancels_invoice_id' => (int) ($post['invoice_id'] ?? 0)]);
            }

            return cms_admin_invoices_audit($withNumber($result, 'Storniert mit ' . ($result['cancellation']['invoice_number'] ?? '') . ', neu ausgestellt: '), 'create', 'Rechnung nach Storno neu ausgestellt', ['replaces_invoice_id' => (int) ($post['invoice_id'] ?? 0)]);
        };

        return match ($action) {
            'prepare', 'preview' => cms_admin_invoices_issue($service, $action, $post, $actorId),
            'create' => cms_admin_invoices_audit($withNumber(cms_admin_invoices_issue($service, 'create', ['invoice_id' => 0] + $post, $actorId), 'Rechnung erstellt: '), 'create', 'Rechnung manuell erstellt', ['order_id' => (int) ($post['order_id'] ?? 0)]),
            'reissue' => $reissue(cms_admin_invoices_issue($service, 'reissue', $post, $actorId)),
            'cancel' => cms_admin_invoices_audit(
                $withNumber($service->createCancellation(max(0, (int) ($post['invoice_id'] ?? 0)), $text('reason'), $actorId, !empty($post['send_mail']),
                    !empty($post['as_zugferd']) ? EInvoiceProfile::ZUGFERD : ''), 'Storno-Rechnung erstellt: '),
                'cancel',
                'Storno-Rechnung erstellt',
                ['cancels_invoice_id' => (int) ($post['invoice_id'] ?? 0)]
            ),
            'resend' => $service->resendMail(max(0, (int) ($post['invoice_id'] ?? 0))),
            'remove_files' => cms_admin_invoices_remove_files($service, $post),
            'settings' => cms_admin_invoices_audit($settings($post), 'settings', 'Rechnungseinstellungen gespeichert'),
            'einvoice_settings' => cms_admin_invoices_audit($einvoice($setup->save($post)), 'einvoice_settings', 'Einstellungen der E-Rechnung gespeichert', ['mode' => $text('einvoice_mode')]),
            'einvoice_check' => $einvoice(cms_admin_invoices_check($service, $setup, $post), true),
            'einvoice_hint' => $service->storeSettings(['einvoice_hint_hidden' => '1'])
                ? ['success' => true, 'message' => 'Hinweis ausgeblendet. Die Fristen stehen weiter in der Karte „E-Rechnung“.']
                : ['success' => false, 'error' => 'Einstellungen konnten nicht gespeichert werden.'],
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
    },
];

require __DIR__ . '/partials/section-page-shell.php';
