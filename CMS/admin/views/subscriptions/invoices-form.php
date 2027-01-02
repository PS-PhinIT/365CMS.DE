<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Formular „Rechnung erstellen“ und „Stornieren und neu ausstellen“ mit den Angaben einer Bestellung (4.6.0). Ohne JavaScript bedienbar:
 * „Prüfen“ zeigt Format, Grund und fehlende Angaben, ohne etwas zu erstellen. Eingebunden von `invoices.php`.
 *
 * @var array<string, mixed> $invForm aus cms_admin_invoices_form()
 * @var array{available: bool, on: bool} $invEinvoice
 * @var array<string, string> $invSettings
 * @var \CMS\Services\AdminLists\ListState $listState
 * @var \Closure(mixed): string $invE
 * @var \Closure(float, string): string $invMoney
 * @var string $csrfToken
 * @var string $invHelp
 */

use CMS\Services\Payments\EInvoice\CountryCodes;
use CMS\Services\Payments\EInvoice\EInvoiceCustomer;
use CMS\Services\Payments\EInvoice\EInvoicePolicy;
use CMS\Services\Payments\EInvoice\EInvoiceProfile;
use CMS\Services\Payments\InvoiceService;

$invBack = $listState->url();
if ($invForm['problem'] !== '') {
    ?>
    <div class="alert alert-info mb-4" role="status"><?= $invE($invForm['problem']) ?></div>
    <?php
    return;
}
$invOriginal = $invForm['original'];
$invValues = $invForm['values'];
$invCustomer = $invValues['customer'];
$invPreview = $invForm['preview'];
$invSnapshot = $invPreview['snapshot'];
$invErrors = $invForm['field_errors'];
$invTitle = $invOriginal !== null ? 'Rechnung ' . $invOriginal['invoice_number'] . ' stornieren und neu ausstellen' : 'Rechnung für Bestellung ' . $invForm['order_number'];
$invInputs = [
    'company' => ['Firma', 150, 'col-md-6', ''],
    'name' => ['Name', 200, 'col-md-6', ''],
    'street' => ['Straße und Hausnummer', 200, 'col-md-6', ''],
    'zip' => ['PLZ', 20, 'col-md-2', ''],
    'city' => ['Ort', 100, 'col-md-4', ''],
    'country' => ['Land', 100, 'col-md-6', 'Name oder Kürzel, zum Beispiel Deutschland oder DE'],
    'email' => ['E-Mail', 150, 'col-md-6', 'Dorthin geht die Rechnung.'],
    'vat_id' => ['USt-IdNr.', 20, 'col-md-6', 'Pflicht bei Reverse Charge'],
    'buyer_reference' => ['Referenz des Kunden', EInvoiceCustomer::REFERENCE_MAX_LENGTH, 'col-md-6', 'Bei Behörden die Leitweg-ID, sonst zum Beispiel eine Bestellnummer. Bitte keine persönlichen Angaben.'],
];
$invAutomatic = $invForm['automatic'];
$invAutomaticText = match (true) {
    !$invEinvoice['on'] => 'PDF, weil E-Rechnungen ausgeschaltet sind',
    $invAutomatic['blocked'] => 'keine Rechnung, ' . (explode(', ', $invAutomatic['text'], 2)[1] ?? 'weil das Format nicht eindeutig ist'),
    default => $invAutomatic['text'] ?: 'PDF',
};
$invFormats = ['' => ['Automatisch', $invAutomaticText]];
if ($invEinvoice['available']) {
    $invFormats += [
        EInvoiceProfile::ZUGFERD => ['ZUGFeRD', 'PDF mit eingebetteten Rechnungsdaten'],
        EInvoiceProfile::XRECHNUNG => ['XRechnung', 'XML-Datei, braucht die Referenz des Kunden'],
    ];
}
if ($invEinvoice['on']) {
    $invFormats[EInvoicePolicy::PLAIN] = ['Als einfaches PDF', 'nur, wenn für diese Rechnung keine E-Rechnung nötig ist'];
}
?>
<form method="post" action="/admin/invoices" class="card mb-4" id="rechnung-angaben" aria-labelledby="invFormTitle">
    <input type="hidden" name="csrf_token" value="<?= $invE($csrfToken) ?>">
    <input type="hidden" name="action" value="<?= $invOriginal !== null ? 'reissue' : 'create' ?>">
    <input type="hidden" name="order_id" value="<?= (int) $invForm['order_id'] ?>">
    <?php if ($invOriginal !== null): ?><input type="hidden" name="invoice_id" value="<?= (int) $invOriginal['id'] ?>"><?php endif; ?>
    <?php // Eigene Angabe, sonst hängt admin.js `create=` dieser Seite an und öffnet das erledigte Formular wieder. ?>
    <input type="hidden" name="list_query" value="<?= $invE(http_build_query($listState->query())) ?>">
    <div class="card-header">
        <h2 class="card-title" id="invFormTitle"><?= $invE($invTitle) ?></h2>
        <div class="card-actions"><a class="btn btn-sm btn-outline-secondary" href="<?= $invE($invBack) ?>">Schließen</a></div>
    </div>
    <div class="card-body">
        <?php if ($invOriginal !== null): ?>
            <p>Zuerst entsteht eine Storno-Rechnung, dann eine neue Rechnung mit eigener Nummer. Die alte Rechnung bleibt gespeichert.</p>
            <?php if ($invOriginal['einvoice_format'] === ''): ?>
                <p class="form-hint">Für Leistungen aus 2025 und 2026 reicht laut Fachbeiträgen ein einfaches PDF, wenn die Rechnung bis zum 30.06.2027 beim Kunden ist. Für 2027 kommt es auf deinen Umsatz im Vorjahr an. Kläre deinen Fall mit deiner Steuerberatung. <a href="<?= $invE($invHelp) ?>">Fristen in der Hilfe</a></p>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($invPreview['error'] !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= $invE($invPreview['error']) ?></div>
        <?php elseif ($invPreview['missing'] !== []): ?>
            <div class="alert alert-warning" role="status">
                <div class="fw-semibold mb-1">Es fehlen noch Angaben:</div>
                <ul class="mb-0 ps-3">
                    <?php foreach ($invPreview['missing'] as $invMissing): ?>
                        <?php $invField = array_search($invMissing, $invErrors, true); ?>
                        <li><?php if ($invField !== false): ?><a href="#invCustomer_<?= $invE($invField) ?>"><?= $invE($invMissing) ?></a><?php else: ?><?= $invE($invMissing) ?><?php endif; ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($invSnapshot !== []): ?>
            <p class="mb-3"><?= $invE($invSnapshot['items'][0]['description'] ?? '') ?>, <?= $invE(InvoiceService::formatDate($invSnapshot['service_period']['start'])) ?><?= $invSnapshot['service_period']['end'] !== $invSnapshot['service_period']['start'] && $invOriginal === null ? ' bis ' . $invE(InvoiceService::formatDate($invSnapshot['service_period']['end'])) : '' ?>,
                <strong><?= $invE($invMoney((float) $invSnapshot['totals']['gross'], (string) $invSnapshot['totals']['currency'])) ?></strong>, <?= $invE(InvoiceService::TAX_MODES[$invSnapshot['tax_mode']] ?? '') ?></p>
        <?php endif; ?>

        <fieldset class="mb-3">
            <legend class="form-label">Empfänger</legend>
            <p class="form-hint">Änderungen gelten nur für diese Rechnung. Die Bestellung bleibt, wie sie ist.</p>
            <div class="mb-3" role="radiogroup" aria-labelledby="invTypeLabel">
                <span class="form-label" id="invTypeLabel">Kundentyp<?= $invForm['type_derived'] ? ' <span class="text-secondary fw-normal">(abgeleitet: Bestellungen mit Firma gelten als Unternehmen)</span>' : '' ?></span>
                <?php foreach ([EInvoiceCustomer::BUSINESS => 'Unternehmen', EInvoiceCustomer::PRIVATE => 'Privatperson'] as $invType => $invLabel): ?>
                    <label class="form-check form-check-inline"><input type="radio" class="form-check-input" name="customer[type]" value="<?= $invE($invType) ?>"<?= $invCustomer['type'] === $invType ? ' checked' : '' ?>><span class="form-check-label"><?= $invE($invLabel) ?></span></label>
                <?php endforeach; ?>
            </div>
            <div class="row g-3">
                <?php foreach ($invInputs as $invKey => [$invLabel, $invMax, $invClass, $invHintText]): ?>
                    <?php
                    $invFieldId = 'invCustomer_' . $invKey;
                    $invError = $invErrors[$invKey] ?? '';
                    $invDescribed = trim(($invError !== '' ? $invFieldId . '_error ' : '') . ($invHintText !== '' ? $invFieldId . '_hint' : ''));
                    ?>
                    <div class="<?= $invE($invClass) ?>">
                        <label class="form-label" for="<?= $invE($invFieldId) ?>"><?= $invE($invLabel) ?></label>
                        <input type="<?= $invKey === 'email' ? 'email' : 'text' ?>" class="form-control<?= $invError !== '' ? ' is-invalid' : '' ?>" id="<?= $invE($invFieldId) ?>" name="customer[<?= $invE($invKey) ?>]" maxlength="<?= (int) $invMax ?>" value="<?= $invE($invCustomer[$invKey]) ?>"<?= $invKey === 'country' ? ' list="invCountries"' : '' ?><?= $invDescribed !== '' ? ' aria-describedby="' . $invE($invDescribed) . '"' : '' ?><?= $invError !== '' ? ' aria-invalid="true"' : '' ?>>
                        <?php if ($invError !== ''): ?><div class="invalid-feedback d-block" id="<?= $invE($invFieldId) ?>_error"><?= $invE($invError) ?></div><?php endif; ?>
                        <?php if ($invHintText !== ''): ?><div class="form-hint" id="<?= $invE($invFieldId) ?>_hint"><?= $invE($invHintText) ?></div><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <datalist id="invCountries"><?php foreach (CountryCodes::options() as $invLabel): ?><option value="<?= $invE($invLabel) ?>"></option><?php endforeach; ?></datalist>
        </fieldset>

        <fieldset class="mb-3">
            <legend class="form-label">Format</legend>
            <?php foreach ($invFormats as $invFormat => [$invLabel, $invHintText]): ?>
                <label class="form-check mb-1"><input type="radio" class="form-check-input" name="invoice_format" value="<?= $invE($invFormat) ?>"<?= $invValues['format'] === $invFormat ? ' checked' : '' ?>><span class="form-check-label"><?= $invE($invLabel) ?>: <span class="text-secondary"><?= $invE($invHintText) ?></span></span></label>
            <?php endforeach; ?>
            <?php if (isset($invFormats[EInvoicePolicy::PLAIN])): ?>
                <label class="form-check ms-4"><input type="checkbox" class="form-check-input" name="confirm_plain" value="1"<?= $invValues['confirm_plain'] ? ' checked' : '' ?>><span class="form-check-label">Ich will diese Rechnung als einfaches PDF statt als E-Rechnung ausstellen. Der Schritt steht im Audit-Protokoll.</span></label>
            <?php endif; ?>
        </fieldset>

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label" for="invFormTaxMode">Steuermodus</label>
                <select class="form-select" id="invFormTaxMode" name="tax_mode">
                    <option value="">Wie eingestellt (<?= $invE(InvoiceService::TAX_MODES[$invSettings['tax_mode']] ?? '') ?>)</option>
                    <?php foreach (InvoiceService::TAX_MODES as $invMode => $invLabel): ?>
                        <option value="<?= $invE($invMode) ?>"<?= $invValues['tax_mode'] === $invMode ? ' selected' : '' ?>><?= $invE($invLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($invOriginal !== null): ?>
                <div class="col-md-6">
                    <label class="form-label" for="invFormReason">Grund (erscheint auf der Storno-Rechnung)</label>
                    <input type="text" class="form-control" id="invFormReason" name="reason" maxlength="300" value="<?= $invE($invValues['reason']) ?>">
                </div>
            <?php endif; ?>
        </div>
        <label class="form-check mt-3"><input type="checkbox" class="form-check-input" name="send_mail" value="1"<?= $invValues['send_mail'] ? ' checked' : '' ?>><span class="form-check-label"><?= $invOriginal !== null ? 'Storno und neue Rechnung per Mail senden' : 'Rechnung per Mail senden' ?></span></label>
    </div>
    <div class="card-footer d-flex flex-wrap gap-2">
        <button type="submit" class="btn <?= $invOriginal !== null ? 'btn-danger' : 'btn-primary' ?>"><?= $invOriginal !== null ? 'Stornieren und neu ausstellen' : 'Rechnung erstellen' ?></button>
        <button type="submit" class="btn btn-outline-secondary" name="action" value="preview">Prüfen</button>
    </div>
</form>
