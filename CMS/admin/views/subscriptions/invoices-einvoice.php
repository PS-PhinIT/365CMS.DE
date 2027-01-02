<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Karte „E-Rechnung“ unter „Rechnungen“ (4.6.0): einschalten, Angaben des Absenders, Prüfung und Muster. Eingebunden von `invoices.php`.
 *
 * @var array{available: bool, on: bool, settings: array<string, string>, country: string, phone: string, checklist: list<array{field: string, label: string, ok: bool, kind: string, xrechnung: bool, place: string}>} $invEinvoice
 * @var \Closure(mixed): string $invE
 * @var string $csrfToken
 * @var string $invHelp
 */

use CMS\Services\Payments\EInvoice\CountryCodes;
use CMS\Services\Payments\EInvoice\EInvoiceRules;
use CMS\Services\Payments\InvoiceService;

$invEs = $invEinvoice['settings'];
/** Feld der Prüfung → ID des Eingabefelds */
$invTargets = ['seller.country_code' => 'invCountryCode', 'seller.contact_name' => 'invContact', 'seller.phone' => 'invPhone', 'seller.tax_number' => 'inv_tax_number', 'seller.vat_id' => 'inv_vat_id',
    'seller.iban' => 'inv_iban', 'seller.bic' => 'inv_bic', 'tax_note' => 'invExempt'];
?>
<form method="post" action="/admin/invoices" class="card mb-4" id="e-rechnung">
    <input type="hidden" name="csrf_token" value="<?= $invE($csrfToken) ?>">
    <input type="hidden" name="action" value="einvoice_settings">
    <div class="card-header"><h2 class="card-title">E-Rechnung</h2></div>
    <div class="card-body">
        <?php if (!$invEinvoice['available']): ?>
            <div class="alert alert-warning" role="status">E-Rechnungen lassen sich erst nach dem Datenbank-Update einschalten. Starte es unter <a href="/admin/updates">Updates</a>.</div>
        <?php endif; ?>
        <div class="mb-3">
            <label class="form-label" for="invEinvoiceMode">E-Rechnungen ausstellen</label>
            <select class="form-select" id="invEinvoiceMode" name="einvoice_mode" aria-describedby="invEinvoiceModeHint"<?= $invEinvoice['available'] ? '' : ' disabled' ?>>
                <?php foreach (InvoiceService::EINVOICE_MODES as $invMode => $invLabel): ?>
                    <option value="<?= $invE($invMode) ?>"<?= $invEs['einvoice_mode'] === $invMode ? ' selected' : '' ?>><?= $invE($invLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="form-hint" id="invEinvoiceModeHint">E-Rechnungen entstehen als ZUGFeRD: ein PDF mit eingebetteten Rechnungsdaten. Die Kasse fragt dann, ob jemand als Unternehmen oder als Privatperson bestellt.</div>
        </div>
        <div class="mb-3">
            <label class="form-check mb-0"><input type="checkbox" class="form-check-input" name="einvoice_allow_xrechnung" value="1" aria-describedby="invXrechnungHint"<?= $invEs['einvoice_allow_xrechnung'] === '1' ? ' checked' : '' ?><?= $invEinvoice['available'] ? '' : ' disabled' ?>><span class="form-check-label">XRechnung auf Wunsch anbieten</span></label>
            <div class="form-hint" id="invXrechnungHint">Behörden verlangen meist XRechnung und nennen dir eine Leitweg-ID. Dafür brauchst du Ansprechpartner, Telefon und E-Mail.</div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="invCountryCode">Land des Absenders</label>
            <select class="form-select" id="invCountryCode" name="sender_country_code">
                <option value="">Aus der Anschrift (<?= $invE($invEinvoice['country'] !== '' ? CountryCodes::name($invEinvoice['country']) : 'nicht erkannt') ?>)</option>
                <?php foreach (CountryCodes::options() as $invCode => $invLabel): ?>
                    <option value="<?= $invE($invCode) ?>"<?= $invEs['sender_country_code'] === $invCode ? ' selected' : '' ?>><?= $invE($invLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label" for="invContact">Ansprechpartner</label>
            <input type="text" class="form-control" id="invContact" name="sender_contact" maxlength="100" value="<?= $invE($invEs['sender_contact']) ?>" aria-describedby="invContactHint">
            <div class="form-hint" id="invContactHint">Erscheint auf jeder E-Rechnung. Eine Abteilung wie „Buchhaltung“ genügt.</div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="invPhone">Telefon</label>
            <input type="tel" class="form-control" id="invPhone" name="sender_phone" maxlength="50" value="<?= $invE($invEs['sender_phone']) ?>" aria-describedby="invPhoneHint">
            <div class="form-hint" id="invPhoneHint"><?= $invEinvoice['phone'] !== '' ? 'Leer: ' . $invE($invEinvoice['phone']) . ' aus dem Rechtstexte-Profil' : 'Nur für XRechnung Pflicht' ?></div>
        </div>

        <?php if ($invEinvoice['checklist'] !== []): ?>
            <h3 class="h4 mb-2" id="invChecklist">Angaben für E-Rechnungen</h3>
            <ul class="list-unstyled mb-3" aria-labelledby="invChecklist">
                <?php foreach ($invEinvoice['checklist'] as $invRow): ?>
                    <?php $invTarget = $invTargets[$invRow['field']] ?? 'inv_sender_' . substr($invRow['field'], 7); ?>
                    <li class="mb-1">
                        <span class="badge <?= $invRow['ok'] ? 'bg-green-lt text-green' : 'bg-red-lt text-red' ?>"><?= $invRow['ok'] ? 'erledigt' : ($invRow['kind'] === EInvoiceRules::MISSING ? 'fehlt' : 'ungültig') ?></span>
                        <a href="#<?= $invE($invTarget) ?>"><?= $invE($invRow['label']) ?></a><?= $invRow['xrechnung'] ? ' <span class="text-secondary">für XRechnung</span>' : '' ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="mb-3">
                Muster ansehen: <a href="/admin/invoices?sample=zugferd">ZUGFeRD als PDF</a>, <a href="/admin/invoices?sample=zugferd-xml">dazu das XML</a><?php if ($invEs['einvoice_allow_xrechnung'] === '1'): ?>, <a href="/admin/invoices?sample=xrechnung">XRechnung als XML</a><?php endif; ?>.
                <span class="d-block form-hint">Das Muster nutzt die gespeicherten Angaben und einen erfundenen Kunden. Es verbraucht keine Nummer und wird weder gespeichert noch verschickt.</span>
            </p>
        <?php endif; ?>
        <p class="form-hint mb-0">Laut Fachbeiträgen gilt die Pflicht zur E-Rechnung an Geschäftskunden in Deutschland seit dem 01.01.2027 für Unternehmen mit mehr als 800.000 Euro Umsatz im Vorjahr, ab 2028 für fast alle.
            Ausgenommen sind Rechnungen bis 250 Euro und Kleinunternehmer. Kläre mit deiner Steuerberatung, was für dich gilt. <a href="<?= $invE($invHelp) ?>">Hilfe zu E-Rechnungen</a></p>
    </div>
    <div class="card-footer d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary">Speichern</button>
        <?php if ($invEinvoice['available']): ?>
            <button type="submit" class="btn btn-outline-secondary" name="action" value="einvoice_check">Angaben prüfen</button>
        <?php endif; ?>
    </div>
</form>
