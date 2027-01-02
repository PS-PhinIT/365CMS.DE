<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Rechnungen: Liste mit Download, Storno und erneutem Versand; manuelle Rechnung für bezahlte Bestellungen;
 * Einstellungen (Nummernkreis, Steuermodus, Absender – leere Felder übernehmen das Rechtstexte-Profil). Seit 4.6.0 dazu die E-Rechnung:
 * `invoices-form.php` (Angaben einer Rechnung) und `invoices-einvoice.php` (Karte „E-Rechnung“).
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 * @var array|null $alert
 */

use CMS\Services\Payments\EInvoice\EInvoicePolicy;
use CMS\Services\Payments\EInvoice\EInvoiceProfile;
use CMS\Services\Payments\InvoiceService;

$invData = is_array($data ?? null) ? $data : [];
$invList = (array) ($invData['invoices'] ?? []);
$invOrders = (array) ($invData['orders'] ?? []);
$invSettings = (array) ($invData['settings'] ?? InvoiceService::SETTING_DEFAULTS);
$invSeller = (array) ($invData['seller']['data'] ?? []);
$invSources = (array) ($invData['seller']['sources'] ?? []);
$invSellerMissing = (array) ($invData['seller_missing'] ?? []);
$invNext = (array) ($invData['next_numbers'] ?? []);
$invQuery = (string) ($invData['query'] ?? '');
/** @var \CMS\Services\AdminLists\ListState $listState */
$listState = $invData['list_state'];
$invExtra = $listState->extraColumns(array_column($invList, 'id'));
// Audit 4.3.6 (ACCESS-06): Schreibformulare nur mit `invoices.manage` bzw. `manage_settings` (der post_handler prüft selbst).
$invCanManage = !empty($invData['can_manage']);
$invCanSettings = !empty($invData['can_settings']);
/** @var array{available: bool, on: bool, listed: bool, settings: array<string, string>, country: string, phone: string, checklist: list<array<string, mixed>>, open: list<string>, hint: bool} $invEinvoice */
$invEinvoice = $invData['einvoice'];
$invForm = is_array($invData['form'] ?? null) ? $invData['form'] : null;
$invFilter = $listState->filter('einvoice');
$invHelp = '/admin/documentation?doc=' . rawurlencode('admin/subscription/E-INVOICES.md');
$invE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$invMoney = static fn (float $amount, string $currency): string => InvoiceService::formatMoney($amount, $currency);
$invSenderFields = [
    'sender_name' => ['Name / Firma', 'name', 150],
    'sender_street' => ['Straße und Hausnummer', 'street', 150],
    'sender_zip' => ['PLZ', 'zip', 20],
    'sender_city' => ['Ort', 'city', 100],
    'sender_country' => ['Land', 'country', 100],
    'sender_email' => ['E-Mail', 'email', 150],
    'tax_number' => ['Steuernummer', 'tax_number', 40],
    'vat_id' => ['USt-IdNr.', 'vat_id', 20],
    'bank_name' => ['Bank', 'bank_name', 100],
    'iban' => ['IBAN', 'iban', 40],
    'bic' => ['BIC', 'bic', 11],
];
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle">Abos</div>
        <h1 class="page-title">Rechnungen</h1>
    </div>
</div>

<div class="page-body admin-redesign-page">
    <div class="container-xl admin-redesign-shell">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>

        <?php if ($invSellerMissing !== [] || !empty($invData['tax_id_missing'])): ?>
            <div class="alert alert-warning mb-4" role="status">
                <div class="fw-semibold mb-1">Absenderdaten unvollständig – Rechnungen werden erst mit allen Pflichtangaben erstellt.</div>
                Es fehlen: <?= $invE(implode(', ', array_merge($invSellerMissing, !empty($invData['tax_id_missing']) ? ['Steuernummer oder USt-IdNr.'] : []))) ?>.
                Ergänze sie unten oder im Rechtstexte-Profil (<a href="/admin/legal-sites">Einstellungen → Rechtstexte</a>).
            </div>
        <?php endif; ?>

        <?php if (!empty($invData['own_vat_id_hint'])): ?>
            <div class="alert alert-info mb-4" role="status">
                <div class="fw-semibold mb-1">Reverse Charge ohne eigene USt-IdNr.</div>
                Auf Rechnungen mit Reverse Charge fehlt deine USt-IdNr. Trage sie unten beim Absender oder im Rechtstexte-Profil ein. Für E-Rechnungen mit Reverse Charge ist sie Pflicht. Vorhandene Rechnungen bleiben unverändert.
            </div>
        <?php endif; ?>

        <?php if ($invEinvoice['open'] !== []): ?>
            <div class="alert alert-warning mb-4" role="status">
                <div class="fw-semibold mb-1">E-Rechnungen sind eingeschaltet, es fehlen aber Angaben.</div>
                Solange sie fehlen, entsteht keine E-Rechnung.
                <ul class="mb-0 ps-3"><?php foreach ($invEinvoice['open'] as $invOpen): ?><li><?= $invE($invOpen) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <?php if ($invEinvoice['hint']): ?>
            <div class="alert alert-info mb-4" role="status">
                <div class="fw-semibold mb-1">E-Rechnungen sind ausgeschaltet.</div>
                <p class="mb-2">Laut Fachbeiträgen gilt die Pflicht zur E-Rechnung an Geschäftskunden in Deutschland seit dem 01.01.2027 für Unternehmen mit mehr als 800.000 Euro Umsatz im Vorjahr, ab 2028 für fast alle.
                    Ausgenommen sind Rechnungen bis 250 Euro und Kleinunternehmer. Kläre mit deiner Steuerberatung, was für dich gilt.</p>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <a class="btn btn-sm btn-outline-primary" href="#e-rechnung">E-Rechnung einrichten</a>
                    <a href="<?= $invE($invHelp) ?>">Hilfe zu E-Rechnungen und Fristen</a>
                    <form method="post" action="/admin/invoices" class="ms-md-auto">
                        <input type="hidden" name="csrf_token" value="<?= $invE($csrfToken) ?>">
                        <input type="hidden" name="action" value="einvoice_hint">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">Hinweis ausblenden</button>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($invForm !== null) { require __DIR__ . '/invoices-form.php'; } ?>

        <div class="row g-4<?= $invEinvoice['listed'] ? ' cms-invoices-wide' : '' ?>">
            <?php // Mit der Spalte „Format“ braucht die Liste mehr Platz; die Karten stehen dann erst auf breiten Bildschirmen daneben. ?>
            <div class="<?= $invEinvoice['listed'] ? 'col-xxl-8' : 'col-xl-8' ?>">
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="card-title">Rechnungen</h2>
                        <div class="card-actions">
                            <form method="get" action="/admin/invoices" class="d-flex flex-wrap flex-sm-nowrap gap-2" role="search">
                                <?= $listState->hiddenFields($invEinvoice['listed'] ? ['q', 'einvoice'] : ['q']) ?>

                                <?php if ($invEinvoice['listed']): ?>
                                <label class="visually-hidden" for="invFormatFilter">Format</label>
                                <select class="form-select form-select-sm w-auto" id="invFormatFilter" name="einvoice">
                                    <option value="">Alle Formate</option>
                                    <?php foreach ([EInvoicePolicy::PLAIN => 'PDF', EInvoiceProfile::ZUGFERD => 'ZUGFeRD', EInvoiceProfile::XRECHNUNG => 'XRechnung'] as $invFormat => $invLabel): ?>
                                        <option value="<?= $invE($invFormat) ?>"<?= $invFilter === $invFormat ? ' selected' : '' ?>><?= $invE($invLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php endif; ?>
                                <label class="visually-hidden" for="invSearch">Rechnungsnummer suchen</label>
                                <input type="search" class="form-control form-control-sm" id="invSearch" name="q" maxlength="40" value="<?= $invE($invQuery) ?>" placeholder="Nummer suchen">
                                <button type="submit" class="btn btn-sm btn-outline-secondary flex-shrink-0">Suchen</button>
                            </form>
                        </div>
                    </div>
                    <?php
                    $listColumnLabels = ['date' => 'Datum', 'recipient' => 'Empfänger', 'gross' => 'Brutto', 'status' => 'Status', 'format' => 'Format'];
                    if (!$invEinvoice['listed']) {
                        $listDefaultColumns = ['date', 'recipient', 'gross', 'status'];
                    }
                    $invShowFormat = $listState->shows('format', $invEinvoice['listed']);
                    $listSortLabels = ['date' => 'Datum', 'number' => 'Nummer', 'gross' => 'Brutto'];
                    require __DIR__ . '/../partials/list-views.php';
                    ?>
                    <?php if ($invList === []): ?>
                        <div class="card-body"><p class="text-secondary mb-0"><?= $invFilter !== '' ? 'Keine Rechnung mit diesem Filter.' : ($invQuery !== '' ? 'Keine Rechnung mit dieser Nummer.' : 'Noch keine Rechnungen. Sie entstehen automatisch beim Zahlungseingang oder rechts für eine bezahlte Bestellung.') ?></p></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-vcenter card-table">
                                <thead><tr><?= $listState->header('number', 'Nummer') ?><?php foreach ($listColumnLabels as $listColumn => $listColumnLabel): ?><?= ($listColumn === 'format' ? $invShowFormat : $listState->shows($listColumn)) ? $listState->header($listColumn, $listColumnLabel, $listColumn === 'gross' ? 'text-end' : '') : '' ?><?php endforeach; ?><?= $listState::extraHeaders($invExtra) ?><th scope="col"><span class="visually-hidden">Aktionen</span></th></tr></thead>
                                <tbody>
                                    <?php foreach ($invList as $invItem): ?>
                                        <?php $invId = (int) $invItem['id']; $invIsCancellation = $invItem['type'] === InvoiceService::TYPE_CANCELLATION; ?>
                                        <tr>
                                            <td>
                                                <div class="fw-medium"><?= $invE($invItem['invoice_number']) ?></div>
                                                <div class="small text-secondary"><?= $invItem['order_id'] > 0 ? 'Bestellung #' . (int) $invItem['order_id'] : 'ohne Bestellung' ?> · <?= $invE(InvoiceService::TAX_MODES[$invItem['tax_mode']] ?? $invItem['tax_mode']) ?></div>
                                            </td>
                                            <?php if ($listState->shows('date')): ?><td class="text-nowrap"><?= $invE(InvoiceService::formatDate($invItem['issued_at'])) ?></td><?php endif; ?>

                                            <?php if ($listState->shows('recipient')): ?><td><?= $invE($invItem['customer_name']) ?></td><?php endif; ?>

                                            <?php if ($listState->shows('gross')): ?><td class="text-end text-nowrap"><?= $invE($invMoney((float) $invItem['gross_total'], (string) $invItem['currency'])) ?></td><?php endif; ?>

                                            <?php if ($listState->shows('status')): ?>
                                            <td>
                                                <?php if ($invIsCancellation): ?>
                                                    <span class="badge bg-red-lt text-red">Storno zu <?= $invE($invItem['cancels_number']) ?></span>
                                                <?php elseif (!empty($invItem['is_cancelled'])): ?>
                                                    <span class="badge bg-secondary-lt">Storniert</span>
                                                <?php else: ?>
                                                    <span class="badge bg-green-lt text-green">Gültig</span>
                                                <?php endif; ?>
                                                <?php if ($invItem['restricted_at'] !== ''): ?>
                                                    <span class="badge bg-yellow-lt text-yellow" title="DSGVO-Löschung: nur noch zur Erfüllung der Aufbewahrungspflicht">Gesperrt</span>
                                                <?php endif; ?>
                                            </td>
                                            <?php endif; ?>
                                            <?php if ($invShowFormat): ?>
                                            <td>
                                                <span class="badge <?= $invItem['einvoice_format'] === '' ? 'bg-secondary-lt' : 'bg-blue-lt text-blue' ?>"><?= $invE(EInvoiceProfile::label($invItem['einvoice_format']) ?: 'PDF') ?></span>
                                                <?php // Der Grund steht dabei, wenn es nicht das übliche Format ist. ?>
                                                <?php if ($invItem['einvoice_text'] !== '' && $invItem['einvoice_format'] !== EInvoiceProfile::ZUGFERD): ?>
                                                    <div class="small <?= EInvoicePolicy::needsAttention($invItem['einvoice_reason']) ? 'fw-semibold' : 'text-secondary' ?>"><?= $invE(explode(', ', $invItem['einvoice_text'], 2)[1] ?? '') ?></div>
                                                <?php endif; ?>
                                                <?php if ($invItem['einvoice_glyphs'] !== []): ?>
                                                    <div class="small text-secondary">Im PDF steht „?“ für Zeichen, die der Schrift fehlen.<?= $invItem['einvoice_format'] === EInvoiceProfile::ZUGFERD ? ' Das XML enthält sie.' : '' ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <?php endif; ?>
                                            <?= $listState::extraCells($invExtra, $invId) ?>

                                            <td class="text-end">
                                                <div class="d-flex flex-wrap gap-1 justify-content-end">
                                                    <a class="btn btn-sm btn-outline-primary" href="/admin/invoices?download=<?= $invId ?>">PDF</a>
                                                    <?php if ($invItem['xml_path'] !== ''): ?>
                                                    <a class="btn btn-sm btn-outline-primary" href="/admin/invoices?xml=<?= $invId ?>">XML<span class="visually-hidden"> herunterladen: <?= $invE($invItem['invoice_number']) ?></span></a>
                                                    <?php endif; ?>
                                                    <?php if ($invCanManage): ?>
                                                    <form method="post" action="/admin/invoices">
                                                        <input type="hidden" name="csrf_token" value="<?= $invE($csrfToken) ?>">
                                                        <input type="hidden" name="action" value="resend">
                                                        <input type="hidden" name="invoice_id" value="<?= $invId ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Mail</button>
                                                    </form>
                                                    <?php endif; ?>
                                                </div>
                                                <?php if ($invCanManage && !$invIsCancellation && empty($invItem['is_cancelled'])): ?>
                                                    <details class="mt-1 text-start">
                                                        <summary class="small text-danger">Stornieren …</summary>
                                                        <form method="post" action="/admin/invoices" class="mt-2">
                                                            <input type="hidden" name="csrf_token" value="<?= $invE($csrfToken) ?>">
                                                            <input type="hidden" name="action" value="cancel">
                                                            <input type="hidden" name="invoice_id" value="<?= $invId ?>">
                                                            <label class="form-label small" for="invReason<?= $invId ?>">Grund (erscheint auf der Storno-Rechnung)</label>
                                                            <input type="text" class="form-control form-control-sm mb-2" id="invReason<?= $invId ?>" name="reason" maxlength="300">
                                                            <label class="form-check small"><input type="checkbox" class="form-check-input" name="send_mail" value="1"<?= $invSettings['send_mail'] === '1' ? ' checked' : '' ?>><span class="form-check-label">Storno-Rechnung per Mail senden</span></label>
                                                            <?php if ($invEinvoice['listed'] && $invItem['einvoice_format'] === ''): ?>
                                                            <label class="form-check small"><input type="checkbox" class="form-check-input" name="as_zugferd" value="1"><span class="form-check-label">Storno als ZUGFeRD statt als PDF</span></label>
                                                            <?php endif; ?>
                                                            <button type="submit" class="btn btn-sm btn-danger mt-1">Storno-Rechnung erstellen</button>
                                                        </form>
                                                        <?php if ($invItem['order_id'] > 0): ?>
                                                            <a class="small d-inline-block mt-2" href="/admin/invoices?reissue=<?= $invId ?>">Stornieren und neu ausstellen<span class="visually-hidden">: <?= $invE($invItem['invoice_number']) ?></span></a>
                                                        <?php endif; ?>
                                                    </details>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                    <?php
                    $listPagination = $invData['pagination'] ?? \CMS\Http\ListPagination::resolve(count($invList), 1, \CMS\Http\ListPagination::PAGE_SIZES[0]);
                    $listPaginationUrl = '/admin/invoices';
                    $listPaginationQuery = $listState->paginationQuery();
                    $listPaginationDefaultSize = $listState->defaultPerPage();
                    $listPaginationSizes = \CMS\Http\ListPagination::PAGE_SIZES;
                    $listPaginationLabel = 'Rechnungen';
                    require __DIR__ . '/../partials/list-pagination.php';
                    ?>
                    <div class="card-footer small text-secondary">Rechnungen sind unveränderlich (PDF und Daten festgeschrieben, SHA-256 geprüft). Korrekturen nur per Storno-Rechnung und neuer Rechnung. Aufbewahrung <?= InvoiceService::RETENTION_YEARS ?> Jahre; DSGVO-Löschungen setzen einen Sperrvermerk.</div>
                </div>
                <?php if (($invData['orphan_files'] ?? []) !== []) { require __DIR__ . '/invoices-files.php'; } ?>
            </div>

            <div class="<?= $invEinvoice['listed'] ? 'col-xxl-4' : 'col-xl-4' ?>">
                <?php if (!$invCanManage || !$invCanSettings): ?>
                    <div class="alert alert-info mb-4" role="status">
                        <?php if (!$invCanManage): ?>Rechnungen erstellen, stornieren und erneut senden erfordert das Recht <code>invoices.manage</code>.<?php endif; ?>
                        <?php if (!$invCanSettings): ?>Die Rechnungseinstellungen erfordern das Recht <code>manage_settings</code>.<?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if ($invCanManage): ?>
                <form method="post" action="/admin/invoices" class="card mb-4">
                    <input type="hidden" name="csrf_token" value="<?= $invE($csrfToken) ?>">
                    <input type="hidden" name="action" value="create">
                    <div class="card-header"><h2 class="card-title">Rechnung für Bestellung erstellen</h2></div>
                    <div class="card-body">
                        <?php if ($invOrders === []): ?>
                            <p class="text-secondary mb-0">Keine bezahlte Bestellung ohne gültige Rechnung.</p>
                        <?php else: ?>
                            <div class="mb-3">
                                <label class="form-label" for="invOrder">Bezahlte Bestellung</label>
                                <select class="form-select" id="invOrder" name="order_id" required>
                                    <?php foreach ($invOrders as $invOrder): ?>
                                        <option value="<?= (int) $invOrder['id'] ?>"><?= $invE($invOrder['order_number'] . ' · ' . $invOrder['customer'] . ' · ' . $invMoney((float) $invOrder['total'], (string) $invOrder['currency'])) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php $invOrdersMissing = array_filter($invOrders, static fn (array $invOrder): bool => ($invOrder['missing'] ?? []) !== []); ?>
                                <?php if ($invOrdersMissing !== []): ?>
                                    <div class="alert alert-warning mt-2 mb-0" role="status">
                                        <div class="fw-semibold mb-1">Für diese Bestellungen fehlen Angaben:</div>
                                        <ul class="mb-0 ps-3">
                                            <?php foreach ($invOrdersMissing as $invOrder): ?>
                                                <li><?= $invE($invOrder['order_number']) ?>: <?= $invE(implode(', ', $invOrder['missing'])) ?>. <a href="/admin/invoices?create=<?= (int) $invOrder['id'] ?>">Angaben ergänzen<span class="visually-hidden">: <?= $invE($invOrder['order_number']) ?></span></a></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                <?php endif; ?>
                                <?php if (count($invOrders) >= CMS_ADMIN_INVOICES_ORDER_LIMIT): ?>
                                    <div class="form-hint">Die neuesten <?= CMS_ADMIN_INVOICES_ORDER_LIMIT ?> Bestellungen ohne Rechnung. Ältere erscheinen, sobald diese eine Rechnung haben.</div>
                                <?php endif; ?>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="invTaxMode">Steuermodus</label>
                                <select class="form-select" id="invTaxMode" name="tax_mode">
                                    <option value="">Wie eingestellt (<?= $invE(InvoiceService::TAX_MODES[$invSettings['tax_mode']] ?? '') ?>)</option>
                                    <?php foreach (InvoiceService::TAX_MODES as $invMode => $invLabel): ?>
                                        <option value="<?= $invE($invMode) ?>"><?= $invE($invLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="invCustomerVat">USt-IdNr. des Empfängers (optional)</label>
                                <input type="text" class="form-control" id="invCustomerVat" name="customer_vat_id" maxlength="20" placeholder="z. B. ATU12345678">
                                <div class="form-hint">Pflicht bei Reverse Charge.</div>
                            </div>
                            <label class="form-check"><input type="checkbox" class="form-check-input" name="send_mail" value="1"<?= $invSettings['send_mail'] === '1' ? ' checked' : '' ?>><span class="form-check-label">Rechnung per Mail senden</span></label>
                        <?php endif; ?>
                    </div>
                    <?php if ($invOrders !== []): ?>
                        <div class="card-footer d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-primary">Rechnung erstellen</button>
                            <button type="submit" class="btn btn-outline-secondary" name="action" value="prepare">Empfänger und Format ändern</button>
                        </div>
                    <?php endif; ?>
                </form>
                <?php endif; ?>

                <?php if ($invCanSettings) { require __DIR__ . '/invoices-einvoice.php'; } ?>

                <?php if ($invCanSettings): ?>
                <form method="post" action="/admin/invoices" class="card">
                    <input type="hidden" name="csrf_token" value="<?= $invE($csrfToken) ?>">
                    <input type="hidden" name="action" value="settings">
                    <div class="card-header"><h2 class="card-title">Einstellungen</h2></div>
                    <div class="card-body">
                        <fieldset class="mb-3">
                            <legend class="form-label">Nummernkreis</legend>
                            <label class="form-label" for="invFormat">Format Rechnungen</label>
                            <input type="text" class="form-control mb-1" id="invFormat" name="number_format" maxlength="40" required value="<?= $invE($invSettings['number_format']) ?>">
                            <div class="form-hint mb-2">Nächste Nummer: <code><?= $invE($invNext['invoice'] ?? '') ?></code></div>
                            <label class="form-label" for="invCancelFormat">Format Storno-Rechnungen</label>
                            <input type="text" class="form-control mb-1" id="invCancelFormat" name="cancellation_format" maxlength="40" required value="<?= $invE($invSettings['cancellation_format']) ?>">
                            <div class="form-hint mb-2">Nächste Nummer: <code><?= $invE($invNext['cancellation'] ?? '') ?></code>. Gleiches Format = gemeinsamer Nummernkreis.</div>
                            <label class="form-label" for="invStart">Startnummer neuer Nummernkreise</label>
                            <input type="number" class="form-control" id="invStart" name="start_number" min="1" max="999999999" value="<?= (int) $invSettings['start_number'] ?>">
                            <div class="form-hint">Platzhalter: <code>{YYYY}</code>, <code>{YY}</code>, <code>{MM}</code> und genau ein Zähler <code>{NNNNN}</code> (3–10 Stellen). Ein laufender Kreis zählt nie zurück.</div>
                        </fieldset>
                        <fieldset class="mb-3">
                            <legend class="form-label">Steuer</legend>
                            <label class="form-label" for="invMode">Steuermodus</label>
                            <select class="form-select mb-2" id="invMode" name="tax_mode">
                                <?php foreach (InvoiceService::TAX_MODES as $invMode => $invLabel): ?>
                                    <option value="<?= $invE($invMode) ?>"<?= $invSettings['tax_mode'] === $invMode ? ' selected' : '' ?>><?= $invE($invLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <label class="form-label" for="invExempt">Hinweis bei 0 % Umsatzsteuer (Regelbesteuerung)</label>
                            <input type="text" class="form-control" id="invExempt" name="exempt_note" maxlength="300" value="<?= $invE($invSettings['exempt_note']) ?>" placeholder="z. B. Steuerfreie Leistung nach § 4 Nr. … UStG">
                            <div class="form-hint">Reverse Charge wird bei EU-Kunden mit USt-IdNr. und 0 % Steuer automatisch gewählt. „Kleinunternehmer“ gilt auch für die Kasse: Sie rechnet dann ohne Mehrwertsteuer und nennt § 19 UStG.</div>
                        </fieldset>
                        <fieldset class="mb-3">
                            <legend class="form-label">Absender</legend>
                            <p class="form-hint">Leere Felder übernehmen das Rechtstexte-Profil. Aktuell wirksam steht jeweils darunter.</p>
                            <?php foreach ($invSenderFields as $invKey => [$invLabel, $invField, $invMax]): ?>
                                <label class="form-label" for="inv_<?= $invE($invKey) ?>"><?= $invE($invLabel) ?></label>
                                <input type="text" class="form-control" id="inv_<?= $invE($invKey) ?>" name="<?= $invE($invKey) ?>" maxlength="<?= (int) $invMax ?>" value="<?= $invE($invSettings[$invKey] ?? '') ?>">
                                <div class="form-hint mb-2">
                                    <?php if (($invSources[$invField] ?? '') === 'legal_profile'): ?>
                                        aus Rechtstexte-Profil: <?= $invE($invSeller[$invField] ?? '') ?>
                                    <?php elseif (($invSeller[$invField] ?? '') === ''): ?>
                                        nicht gesetzt
                                    <?php else: ?>
                                        &nbsp;
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <label class="form-label" for="invFooter">Fußzeile (optional)</label>
                            <input type="text" class="form-control" id="invFooter" name="footer_note" maxlength="300" value="<?= $invE($invSettings['footer_note']) ?>">
                        </fieldset>
                        <fieldset>
                            <legend class="form-label">Automatik</legend>
                            <label class="form-check"><input type="checkbox" class="form-check-input" name="auto_create" value="1"<?= $invSettings['auto_create'] === '1' ? ' checked' : '' ?>><span class="form-check-label">Rechnung bei Zahlungseingang und Verlängerung erstellen</span></label>
                            <label class="form-check"><input type="checkbox" class="form-check-input" name="send_mail" value="1"<?= $invSettings['send_mail'] === '1' ? ' checked' : '' ?>><span class="form-check-label">Rechnung per Mail (PDF-Anhang, Mail-Warteschlange) senden</span></label>
                        </fieldset>
                    </div>
                    <div class="card-footer"><button type="submit" class="btn btn-primary">Speichern</button></div>
                </form>
                <?php endif; ?>

                <div class="card mt-4">
                    <div class="card-header"><h2 class="card-title">DSGVO-Auskünfte (Rechnungen)</h2></div>
                    <div class="card-body small">
                        <p class="text-secondary">Entstehen beim Abschließen einer Auskunftsanfrage unter <a href="/admin/data-requests">Auskunft &amp; Löschen</a>; werden nach 30 Tagen gelöscht. Rechnungen selbst werden wegen der Aufbewahrungspflicht nicht gelöscht, sondern gesperrt.</p>
                        <?php $invExports = (array) ($data['privacy_exports'] ?? []); ?>
                        <?php if ($invExports === []): ?>
                            <p class="mb-0 text-secondary">Keine Exporte vorhanden.</p>
                        <?php else: ?>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($invExports as $invExport): ?>
                                    <li><a href="/admin/invoices?privacy_export=<?= rawurlencode((string) $invExport['name']) ?>"><?= $invE($invExport['name']) ?></a> <span class="text-secondary">(<?= $invE($invExport['created_at']) ?>)</span></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
