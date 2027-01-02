<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$pageAssets = $pageAssets ?? [];
$pageAssets['js'] = is_array($pageAssets['js'] ?? null) ? $pageAssets['js'] : [];
$pageAssets['js'][] = cms_asset_url('js/admin-subscriptions.js');

$ordersBaseUrl = '/admin/orders';
$orders       = $data['orders'] ?? [];
$stats        = $data['stats'] ?? [];
$statusFilter = $data['filter'] ?? '';
/** @var \CMS\Services\AdminLists\ListState $listState */
$listState    = $data['list_state'];
$extraColumns = $listState->extraColumns(array_column($orders, 'id'));
$ordersPagination = is_array($data['pagination'] ?? null) ? $data['pagination'] : \CMS\Http\ListPagination::resolve(count($orders), 1, \CMS\Http\ListPagination::PAGE_SIZES[0]);
$ordersExportUrl = $ordersBaseUrl . '?export=orders' . ($statusFilter !== '' ? '&status=' . rawurlencode((string) $statusFilter) : '');
$usageExportUrl = $ordersBaseUrl . '?export=usage';
$assignments  = $data['assignments'] ?? [];
$plans        = $data['plans'] ?? [];
$users        = $data['users'] ?? [];
$usersTotal   = max(count($users), (int) ($data['users_total'] ?? 0));
$assignmentsPagination = is_array($data['assignments_pagination'] ?? null) && $data['assignments_pagination'] !== []
    ? $data['assignments_pagination']
    : \CMS\Http\ListPagination::resolve(count($assignments), 1, max(1, count($assignments)));
$renewalInsights = is_array($data['renewal_insights'] ?? null) ? $data['renewal_insights'] : [];
$renewalItems = is_array($renewalInsights['items'] ?? null) ? $renewalInsights['items'] : [];
$renewalCounts = is_array($renewalInsights['counts'] ?? null) ? $renewalInsights['counts'] : [];
$renewalWindowDays = max(0, (int) ($renewalInsights['warning_days'] ?? 0));
$renewalBasisNote = (string) ($renewalInsights['basis_note'] ?? '');
$renewalAutoRenewalEnabled = !empty($renewalInsights['auto_renewal_enabled']);
$historyState = is_array($data['history'] ?? null) ? $data['history'] : [];
$historyEvents = is_array($historyState['events'] ?? null) ? $historyState['events'] : [];
$historyUnavailable = !empty($historyState['unavailable']);
$alertData    = is_array($alert ?? null) ? $alert : [];
$statusLabels = [
    'pending'   => ['label' => 'Offen',       'class' => 'bg-warning'],
    'paid'      => ['label' => 'Bezahlt',     'class' => 'bg-success'],
    'cancelled' => ['label' => 'Storniert',   'class' => 'bg-secondary'],
    'refunded'  => ['label' => 'Erstattet',   'class' => 'bg-info'],
    'failed'    => ['label' => 'Fehlgeschl.',  'class' => 'bg-danger'],
];

$resolveStatusMeta = static function (string $status) use ($statusLabels): array {
    return $statusLabels[$status] ?? ['label' => $status !== '' ? $status : 'unbekannt', 'class' => 'bg-secondary'];
};

$formatDateTime = static function (?string $dateValue): string {
    $timestamp = $dateValue !== null ? strtotime($dateValue) : false;

    return $timestamp !== false ? date('d.m.Y H:i', $timestamp) : '–';
};

$formatDate = static function (?string $dateValue): string {
    $timestamp = $dateValue !== null ? strtotime($dateValue) : false;

    return $timestamp !== false ? date('d.m.Y', $timestamp) : '–';
};

$formatAmount = static function ($amount): string {
    return number_format((float) $amount, 2, ',', '.');
};
$filterButtonClass = static fn (string $filterValue) => $statusFilter === $filterValue ? 'btn-primary' : 'btn-ghost-secondary';
$orderNumberLabel = static fn (array $order): string => (string) ($order['order_number'] ?? '#' . ($order['id'] ?? '0'));
$customerName = static fn (array $order): string => (string) ($order['customer_name'] ?? $order['username'] ?? '–');
$customerEmail = static fn (array $order): string => (string) ($order['customer_email'] ?? $order['user_email'] ?? '');
$renderMetricCard = static function (string $label, string $value, string $valueClass = ''): void {
    ?>
    <div class="col-sm-6 col-lg-3">
        <div class="card">
            <div class="card-body">
                <div class="subheader"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></div>
                <div class="h1 mb-0<?= $valueClass !== '' ? ' ' . htmlspecialchars($valueClass, ENT_QUOTES, 'UTF-8') : '' ?>"><?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </div>
    </div>
    <?php
};
$renderEmptyTableRow = static function (int $colspan, string $message): void {
    ?>
    <tr>
        <td colspan="<?= $colspan ?>" class="text-center text-secondary py-4"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></td>
    </tr>
    <?php
};
$renderStatusBadge = static function (string $label, string $class): void {
    ?>
    <span class="badge <?= htmlspecialchars($class, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
    <?php
};
$renderPrimarySecondaryText = static function (string $primary, string $secondary = ''): void {
    ?>
    <div><?= htmlspecialchars($primary, ENT_QUOTES, 'UTF-8') ?></div>
    <?php if ($secondary !== ''): ?>
        <div class="text-secondary small"><?= htmlspecialchars($secondary, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php
};
$renderSelectField = static function (string $wrapperClass, string $label, string $name, string $id, array $options, bool $required = false): void {
    ?>
    <div class="<?= htmlspecialchars($wrapperClass, ENT_QUOTES, 'UTF-8') ?>">
        <label class="form-label" for="<?= htmlspecialchars($id, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></label>
        <select name="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>" id="<?= htmlspecialchars($id, ENT_QUOTES, 'UTF-8') ?>" class="form-select"<?= $required ? ' required' : '' ?>>
            <?php foreach ($options as $option): ?>
                <option value="<?= htmlspecialchars((string) ($option['value'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($option['label'] ?? ''), ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php
};
$renderOrderFormContext = static function (string $csrfToken, string $action, ?int $orderId = null): void {
    ?>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="<?= htmlspecialchars($action, ENT_QUOTES, 'UTF-8') ?>">
    <?php if ($orderId !== null): ?>
        <input type="hidden" name="id" value="<?= $orderId ?>">
    <?php endif; ?>
    <?php
};
$renderOrderStatusAction = static function (string $csrfToken, int $orderId, string $statusValue, string $label) use ($renderOrderFormContext): void {
    ?>
    <form method="post" class="d-inline">
        <?php $renderOrderFormContext($csrfToken, 'update_status', $orderId); ?>
        <input type="hidden" name="status" value="<?= htmlspecialchars($statusValue, ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit" class="dropdown-item">→ <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></button>
    </form>
    <?php
};
$renderOrderDeleteForm = static function (string $csrfToken, int $orderId, string $formId) use ($renderOrderFormContext): void {
    ?>
    <form id="<?= htmlspecialchars($formId, ENT_QUOTES, 'UTF-8') ?>" method="post" class="d-none">
        <?php $renderOrderFormContext($csrfToken, 'delete', $orderId); ?>
    </form>
    <?php
};
// Audit 4.3.6 (PERF-13): nur die Felder, die admin-subscriptions.js für „Paket zuweisen“ liest (vorher die ganze Bestellung samt
// Kontaktdaten je Zeile im HTML).
$userOptionLabel = static function (array $user): string {
    $primary = (string) ($user['username'] ?: ($user['display_name'] ?: $user['email']));
    $email = !empty($user['email']) ? ' (' . (string) $user['email'] . ')' : '';

    return $primary . $email;
};
$orderAssignPayload = static fn (array $order): string => htmlspecialchars((string) json_encode([
    'user_id' => (int) ($order['user_id'] ?? 0),
    'user_label' => $userOptionLabel(['username' => $order['username'] ?? '', 'display_name' => '', 'email' => $order['user_email'] ?? '']),
    'plan_id' => (int) ($order['plan_id'] ?? 0),
    'package_id' => (int) ($order['package_id'] ?? 0),
    'linked_plan_id' => (int) ($order['linked_plan_id'] ?? 0),
], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
$renderOrderActionsMenu = static function (
    string $csrfToken,
    array $order,
    array $availableTransitions,
    array $statusLabels,
    string $deleteFormId
) use ($renderOrderStatusAction, $orderAssignPayload): void {
    $orderId = (int) ($order['id'] ?? 0);
    ?>
    <div class="dropdown">
        <a href="#" class="btn-action" role="button" data-bs-toggle="dropdown" aria-label="Aktionen öffnen"><?= \CMS\Services\AdminListIcons::icon('dots') ?></a>
        <div class="dropdown-menu dropdown-menu-end">
            <?php foreach ($availableTransitions as $statusTransition): ?>
                <?php $renderOrderStatusAction($csrfToken, $orderId, $statusTransition, (string) $statusLabels[$statusTransition]['label']); ?>
            <?php endforeach; ?>
            <?php if (!empty($order['user_id'])): ?>
                <button type="button" class="dropdown-item" data-assign-order="<?= $orderAssignPayload($order) ?>">Paket zuweisen</button>
            <?php endif; ?>
            <div class="dropdown-divider"></div>
            <button type="button" class="dropdown-item text-danger" data-delete-order-form="<?= htmlspecialchars($deleteFormId, ENT_QUOTES, 'UTF-8') ?>" data-delete-order-number="#<?= htmlspecialchars((string) ($order['order_number'] ?? '#' . $orderId), ENT_QUOTES, 'UTF-8') ?>">Löschen</button>
        </div>
    </div>
    <?php
};
$statusOptions = static function (array $currentOrder) use ($statusLabels): array {
    $transitions = $currentOrder['available_transitions'] ?? [];

    if (!is_array($transitions)) {
        return [];
    }

    return array_values(array_filter(
        array_map('strval', $transitions),
        static fn (string $candidate): bool => isset($statusLabels[$candidate])
    ));
};
$assignmentUserLabel = static fn (array $assignment): string => (string) ($assignment['username'] ?? $assignment['email'] ?? '–');
$assignmentEmailLabel = static fn (array $assignment): string => (string) ($assignment['email'] ?? '');
$assignmentPlanLabel = static fn (array $assignment): string => (string) ($assignment['plan_name'] ?? '–');
$assignmentStatusClass = static fn (array $assignment): string => ((string) ($assignment['status'] ?? 'active')) === 'active' ? 'bg-success' : 'bg-secondary';
$assignmentStatusLabel = static fn (array $assignment): string => match (strtolower((string) ($assignment['status'] ?? 'active'))) {
    'active' => 'Aktiv',
    'trial' => 'Testphase',
    'cancelled' => 'Gekündigt',
    'expired' => 'Abgelaufen',
    'suspended' => 'Pausiert',
    default => (string) $assignment['status'],
};
$assignmentBillingLabel = static fn (array $assignment): string => match (strtolower((string) ($assignment['billing_cycle'] ?? 'monthly'))) {
    'monthly' => 'Monatlich',
    'yearly' => 'Jährlich',
    'lifetime' => 'Einmalig',
    default => (string) $assignment['billing_cycle'],
};
$assignmentRangeLabel = static function (array $assignment) use ($formatDate): array {
    $startDate = $formatDate(isset($assignment['start_date']) ? (string) $assignment['start_date'] : null);
    $endDate = !empty($assignment['end_date']) ? 'bis ' . $formatDate((string) $assignment['end_date']) : '';

    return ['start' => $startDate, 'end' => $endDate];
};
$planOptionLabel = static function (array $plan) use ($formatAmount): string {
    $label = (string) ($plan['name'] ?? '–');

    if (isset($plan['price_monthly'])) {
        $label .= ' – ' . $formatAmount($plan['price_monthly']) . ' €/Monat';
    }

    return $label;
};
$resolveRenewalSeverityMeta = static function (string $severity): array {
    return match ($severity) {
        'danger' => ['label' => 'Überfällig', 'class' => 'bg-danger'],
        'warning' => ['label' => 'Hinweis', 'class' => 'bg-warning'],
        default => ['label' => 'Info', 'class' => 'bg-info'],
    };
};
$renewalStatusLabel = static function (array $item): string {
    $status = strtolower(trim((string) ($item['status'] ?? 'active')));

    return match ($status) {
        'trial' => 'Testphase',
        'cancelled' => 'Gekündigt',
        'expired' => 'Abgelaufen',
        'suspended' => 'Pausiert',
        default => 'Aktiv',
    };
};
$renewalSummaryValue = static fn (string $value): string => number_format((float) $value, 0, ',', '.');
$historySeverityMeta = static function (string $severity): array {
    return match ($severity) {
        'critical', 'error' => ['label' => 'Fehler', 'class' => 'bg-danger'],
        'warning' => ['label' => 'Warnung', 'class' => 'bg-warning'],
        default => ['label' => 'Info', 'class' => 'bg-info'],
    };
};
$billingCycleOptions = [
    'monthly' => 'Monatlich',
    'yearly' => 'Jährlich',
    'lifetime' => 'Lifetime',
];
$filterStatuses = ['pending', 'paid', 'cancelled', 'refunded', 'failed'];

$metricCards = [
    ['label' => 'Gesamt', 'value' => (string) ((int) ($stats['total'] ?? 0)), 'class' => ''],
    ['label' => 'Offen', 'value' => (string) ((int) ($stats['pending'] ?? 0)), 'class' => 'text-warning'],
    ['label' => 'Bezahlt', 'value' => (string) ((int) ($stats['paid'] ?? 0)), 'class' => 'text-success'],
    ['label' => 'Umsatz', 'value' => $formatAmount($stats['revenue'] ?? 0) . ' €', 'class' => ''],
];
$assignUserOptions = array_merge(
    [['value' => '', 'label' => '– Benutzer wählen –']],
    array_map(
        static fn (array $user): array => [
            'value' => (string) ((int) ($user['id'] ?? 0)),
            'label' => $userOptionLabel($user),
        ],
        $users
    )
);
$assignPlanOptions = array_merge(
    [['value' => '', 'label' => '– Paket wählen –']],
    array_map(
        static fn (array $plan): array => [
            'value' => (string) ((int) ($plan['id'] ?? 0)),
            'label' => $planOptionLabel($plan),
        ],
        $plans
    )
);
$assignCycleOptions = array_map(
    static fn (string $label, string $value): array => ['value' => $value, 'label' => $label],
    $billingCycleOptions,
    array_keys($billingCycleOptions)
);
?>

<div class="page-header d-print-none">
    <div class="container-xl">
        <div class="row g-2 align-items-center">
            <div class="col">
                <div class="page-pretitle">Aboverwaltung</div>
                <h1 class="page-title">Bestellungen &amp; Zuweisung</h1>
            </div>
            <div class="col-auto ms-auto">
                <div class="btn-list">
                    <a class="btn btn-outline-secondary" href="<?= htmlspecialchars($ordersExportUrl, ENT_QUOTES, 'UTF-8') ?>">
                        Orders CSV<?= $statusFilter !== '' ? ' (Filter)' : '' ?>
                    </a>
                    <a class="btn btn-outline-secondary" href="<?= htmlspecialchars($usageExportUrl, ENT_QUOTES, 'UTF-8') ?>">Paketnutzung CSV</a>
                    <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#assignModal" data-assign-reset="true">Zuweisen</button>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">

        <?php
        $alertMarginClass = 'mb-4';
        include __DIR__ . '/../partials/flash-alert.php';
        ?>

        <!-- KPI Cards -->
        <div class="row row-deck row-cards mb-4">
            <?php foreach ($metricCards as $metricCard): ?>
                <?php $renderMetricCard($metricCard['label'], $metricCard['value'], $metricCard['class']); ?>
            <?php endforeach; ?>
        </div>

        <div class="card mb-3">
            <div class="card-body py-2">
                <div class="d-flex gap-2 flex-wrap">
                    <a href="<?= htmlspecialchars($listState->url(['status' => '']), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-sm <?= $filterButtonClass('') ?>">Alle</a>
                    <?php foreach ($filterStatuses as $key): ?>
                        <?php $s = $statusLabels[$key] ?? ['label' => $key, 'class' => 'bg-secondary']; ?>
                        <a href="<?= htmlspecialchars($listState->url(['status' => $key]), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-sm <?= $filterButtonClass($key) ?>">
                            <?= htmlspecialchars($s['label'], ENT_QUOTES, 'UTF-8') ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header">
                <h2 class="card-title">Ablaufwarnungen &amp; Renewal-Hinweise</h2>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-sm-6 col-lg-4">
                        <div class="subheader">Hinweisfenster</div>
                        <div class="h2 mb-0"><?= htmlspecialchars((string) $renewalWindowDays, ENT_QUOTES, 'UTF-8') ?> Tage</div>
                    </div>
                    <div class="col-sm-6 col-lg-4">
                        <div class="subheader">Fällig / sichtbar</div>
                        <div class="h2 mb-0 text-warning"><?= htmlspecialchars($renewalSummaryValue((string) ($renewalCounts['total'] ?? 0)), ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="col-sm-6 col-lg-4">
                        <div class="subheader">Überfällig</div>
                        <div class="h2 mb-0 <?= (int) ($renewalCounts['overdue'] ?? 0) > 0 ? 'text-danger' : 'text-success' ?>">
                            <?= htmlspecialchars($renewalSummaryValue((string) ($renewalCounts['overdue'] ?? 0)), ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    </div>
                </div>
                <?php if ($renewalBasisNote !== ''): ?>
                    <p class="text-secondary small mt-3 mb-0"><?= htmlspecialchars($renewalBasisNote, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <div class="text-secondary small mt-2">
                    Auto-Verlängerung global: <strong><?= htmlspecialchars($renewalAutoRenewalEnabled ? 'aktiv' : 'deaktiviert', ENT_QUOTES, 'UTF-8') ?></strong>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th>Benutzer</th>
                            <th>Paket</th>
                            <th>Hinweis</th>
                            <th>Fällig am</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($renewalItems === []): ?>
                            <?php $renderEmptyTableRow(5, 'Aktuell keine Abos im konfigurierten Hinweisfenster.'); ?>
                        <?php else: ?>
                            <?php foreach ($renewalItems as $renewalItem): ?>
                                <?php
                                $renewalSeverity = $resolveRenewalSeverityMeta((string) ($renewalItem['severity'] ?? 'info'));
                                $renewalUserPrimary = trim((string) ($renewalItem['username'] ?? ''));
                                if ($renewalUserPrimary === '') {
                                    $renewalUserPrimary = trim((string) ($renewalItem['email'] ?? '–'));
                                }
                                $renewalUserSecondary = trim((string) ($renewalItem['email'] ?? ''));
                                if ($renewalUserSecondary === $renewalUserPrimary) {
                                    $renewalUserSecondary = '';
                                }
                                ?>
                                <tr>
                                    <td><?php $renderPrimarySecondaryText($renewalUserPrimary !== '' ? $renewalUserPrimary : '–', $renewalUserSecondary); ?></td>
                                    <td><strong><?= htmlspecialchars((string) ($renewalItem['plan_name'] ?? '–'), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td>
                                        <?php $renderStatusBadge((string) $renewalSeverity['label'], (string) $renewalSeverity['class']); ?>
                                        <?php if (!empty($renewalItem['summary'])): ?>
                                            <div class="text-secondary small mt-1"><?= htmlspecialchars((string) $renewalItem['summary'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-secondary"><?= htmlspecialchars((string) ($renewalItem['due_label'] ?? '–'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <div><?= htmlspecialchars($renewalStatusLabel($renewalItem), ENT_QUOTES, 'UTF-8') ?></div>
                                        <div class="text-secondary small"><?= htmlspecialchars(!empty($renewalItem['is_auto_renewal']) ? 'Auto-Renewal' : 'Laufzeitende', ENT_QUOTES, 'UTF-8') ?></div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header">
                <h2 class="card-title">Historie für Bestellungen &amp; Zuweisungen</h2>
            </div>
            <div class="card-body">
                <p class="text-secondary mb-0">Read-only Auszug aus dem Audit-Log für sichtbare Bestellungen, Paketzuweisungen und Exporte. Es werden keine rohen Metadaten, Tokens oder Kontakt-Payloads ausgegeben.</p>
                <?php if ($historyUnavailable): ?>
                    <div class="alert alert-warning mt-3 mb-0" role="alert">Die Historie konnte aktuell nicht geladen werden. Die Bestellverwaltung bleibt weiter nutzbar.</div>
                <?php endif; ?>
            </div>
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th>Zeitpunkt</th>
                            <th>Ereignis</th>
                            <th>Bezug</th>
                            <th>Hinweis</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($historyEvents === []): ?>
                            <?php $renderEmptyTableRow(5, $historyUnavailable ? 'Keine Historie verfügbar.' : 'Noch keine passenden Historieneinträge vorhanden.'); ?>
                        <?php else: ?>
                            <?php foreach ($historyEvents as $historyEvent): ?>
                                <?php $historyMeta = $historySeverityMeta((string) ($historyEvent['severity'] ?? 'info')); ?>
                                <tr>
                                    <td class="text-secondary"><?= htmlspecialchars($formatDateTime((string) ($historyEvent['created_at'] ?? '')), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><strong><?= htmlspecialchars((string) ($historyEvent['action'] ?? 'Ereignis'), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td><?= htmlspecialchars((string) ($historyEvent['subject'] ?? 'Aboverwaltung'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-secondary"><?= htmlspecialchars((string) ($historyEvent['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?php $renderStatusBadge((string) $historyMeta['label'], (string) $historyMeta['class']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card mb-4">
            <?php // Audit 4.3.6 (PERF-13): Zeilensymbol aus dem Sprite statt je Zeile als Inline-SVG. ?>
            <?= \CMS\Services\AdminListIcons::sprite(['dots']) ?>
            <?php
            $bulkBar = OrdersModule::bulkAction();
            $bulkUrl = '/admin/orders';
            if (array_diff(array_column($orders, 'status'), ['paid', 'refunded', 'cancelled']) !== []) {
                require __DIR__ . '/../partials/bulk-bar.php';
            }
            $listColumnLabels = ['customer' => 'Kunde', 'amount' => 'Betrag', 'status' => 'Status', 'payment' => 'Zahlung', 'date' => 'Datum'];
            $listSortLabels = ['created' => 'Datum', 'amount' => 'Betrag', 'status' => 'Status'];
            require __DIR__ . '/../partials/list-views.php';
            ?>
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th class="w-1"><?= $bulkBar->headCheckbox() ?></th>
                            <th>Bestellung</th>
                            <?php foreach ($listColumnLabels as $listColumn => $listColumnLabel): ?>
                                <?= $listState->shows($listColumn) ? $listState->header($listColumn === 'date' ? 'created' : $listColumn, $listColumnLabel) : '' ?>

                            <?php endforeach; ?>
                            <?= $listState::extraHeaders($extraColumns) ?>

                            <th class="w-1"><span class="visually-hidden">Aktionen</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($orders)): ?>
                            <?php $renderEmptyTableRow(3 + count(array_filter($listState->list->columns, $listState->shows(...))) + count($extraColumns), 'Keine Bestellungen gefunden.'); ?>
                        <?php else: ?>
                            <?php foreach ($orders as $order): ?>
                                <?php
                                $statusMeta = $resolveStatusMeta((string) ($order['status'] ?? ''));
                                $availableTransitions = $statusOptions($order);
                                $deleteFormId = 'delOrder-' . (int) ($order['id'] ?? 0);
                                ?>
                                <tr data-order-id="<?= (int) ($order['id'] ?? 0) ?>">
                                    <td><?= $bulkBar->checkbox((string) (int) ($order['id'] ?? 0), $orderNumberLabel($order), match ((string) ($order['status'] ?? '')) {
                                        'paid' => 'Bezahlte Bestellungen änderst du einzeln.',
                                        'refunded', 'cancelled' => 'Für diesen Status gibt es hier keine Aktion.',
                                        default => '',
                                    }) ?></td>
                                    <td>
                                        <?php if (!empty($order['plan_name'])): ?>
                                            <div><?= htmlspecialchars((string) $order['plan_name'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <?php endif; ?>
                                        <strong><?= htmlspecialchars($orderNumberLabel($order), ENT_QUOTES, 'UTF-8') ?></strong>
                                    </td>
                                    <?php if ($listState->shows('customer')): ?>
                                    <td>
                                        <?php $renderPrimarySecondaryText($customerName($order), $customerEmail($order)); ?>
                                    </td>
                                    <?php endif; ?>
                                    <?php if ($listState->shows('amount')): ?>
                                    <td>
                                        <strong><?= $formatAmount($order['total_amount'] ?? 0) ?> <?= htmlspecialchars((string) ($order['currency'] ?? 'EUR'), ENT_QUOTES, 'UTF-8') ?></strong>
                                        <?php if ((float)($order['tax_amount'] ?? 0) > 0): ?>
                                            <div class="text-secondary small">inkl. <?= $formatAmount($order['tax_amount']) ?> MwSt.</div>
                                        <?php endif; ?>
                                    </td>
                                    <?php endif; ?>
                                    <?php if ($listState->shows('status')): ?>
                                    <td>
                                        <?php $renderStatusBadge((string) $statusMeta['label'], (string) $statusMeta['class']); ?>
                                    </td>
                                    <?php endif; ?>
                                    <?php if ($listState->shows('payment')): ?>
                                    <td class="text-secondary"><?= htmlspecialchars((string) ($order['payment_method'] ?? '–'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <?php endif; ?>
                                    <?php if ($listState->shows('date')): ?>
                                    <td class="text-secondary"><?= htmlspecialchars($formatDateTime(isset($order['created_at']) ? (string) $order['created_at'] : null), ENT_QUOTES, 'UTF-8') ?></td>
                                    <?php endif; ?>
                                    <?= $listState::extraCells($extraColumns, (int) ($order['id'] ?? 0)) ?>

                                    <td>
                                        <?php $renderOrderActionsMenu($csrfToken, $order, $availableTransitions, $statusLabels, $deleteFormId); ?>
                                        <?php $renderOrderDeleteForm($csrfToken, (int) ($order['id'] ?? 0), $deleteFormId); ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
            // Audit 4.3.6 (PERF-03, PERF-13): serverseitig blättern statt fest der neuesten 200 Bestellungen.
            $listPagination = $ordersPagination;
            $listPaginationUrl = $ordersBaseUrl;
            $listPaginationQuery = $listState->paginationQuery() + ((int) $assignmentsPagination['page'] > 1 ? ['assignments_page' => (int) $assignmentsPagination['page']] : []);
            $listPaginationDefaultSize = $listState->defaultPerPage();
            $listPaginationSizes = \CMS\Http\ListPagination::PAGE_SIZES;
            $listPaginationLabel = 'Bestellungen';
            require __DIR__ . '/../partials/list-pagination.php';
            ?>
        </div>

        <div class="card" id="assignments">
            <div class="card-header">
                <h2 class="card-title">Aktive Zuweisungen</h2>
            </div>
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th>Benutzer</th>
                            <th>Paket</th>
                            <th>Status</th>
                            <th>Abrechnung</th>
                            <th>Laufzeit</th>
                            <th class="w-1"><span class="visually-hidden">Aktionen</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($assignments)): ?>
                            <?php $renderEmptyTableRow(6, 'Noch keine Zuweisungen vorhanden.'); ?>
                        <?php else: ?>
                            <?php foreach ($assignments as $assignment): ?>
<?php $assignmentRange = $assignmentRangeLabel($assignment); ?>
<tr>
<td>
<?php $renderPrimarySecondaryText($assignmentUserLabel($assignment), $assignmentEmailLabel($assignment)); ?>
</td>
<td><strong><?= htmlspecialchars($assignmentPlanLabel($assignment), ENT_QUOTES, 'UTF-8') ?></strong></td>
<td><?php $renderStatusBadge($assignmentStatusLabel($assignment), $assignmentStatusClass($assignment)); ?></td>
<td><?= (string) ($assignment['status'] ?? '') === 'trial' ? '–' : htmlspecialchars($assignmentBillingLabel($assignment), ENT_QUOTES, 'UTF-8') ?></td>
<td class="text-secondary">
<?= htmlspecialchars($assignmentRange['start'], ENT_QUOTES, 'UTF-8') ?>
<?php if ($assignmentRange['end'] !== ''): ?>
<div class="small"><?= htmlspecialchars($assignmentRange['end'], ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
<?php if ((string) ($assignment['status'] ?? '') === 'suspended' && (string) ($assignment['paused_at'] ?? '') !== ''): ?>
<div class="small">Pausiert seit <?= htmlspecialchars(date('d.m.Y', (int) strtotime((string) $assignment['paused_at'])), ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
</td>
<td>
<?php if ((string) ($assignment['status'] ?? '') === 'trial'): $trialId = (int) ($assignment['id'] ?? 0); ?>
<div class="d-flex flex-wrap gap-2 justify-content-end">
<?php if ((string) ($assignment['end_date'] ?? '') > date('Y-m-d H:i:s')): ?>
<form method="post" class="d-flex gap-1">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) $csrfToken, ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="action" value="extend_trial">
<input type="hidden" name="id" value="<?= $trialId ?>">
<label class="visually-hidden" for="trial-days-<?= $trialId ?>">Testphase von <?= htmlspecialchars($assignmentUserLabel($assignment), ENT_QUOTES, 'UTF-8') ?> verlängern, Tage</label>
<div class="input-group input-group-sm flex-nowrap">
<input type="number" class="form-control flex-grow-0 flex-shrink-0 w-auto" id="trial-days-<?= $trialId ?>" name="days" min="1" max="<?= \CMS\Services\Access\TrialService::MAX_DAYS ?>" value="7" required>
<span class="input-group-text">Tage</span>
<button type="submit" class="btn btn-outline-primary">Verlängern</button>
</div>
</form>
<?php endif; ?>
<button type="submit" form="endTrialForm" name="id" value="<?= $trialId ?>" class="btn btn-sm btn-outline-danger text-nowrap">Testphase beenden</button>
</div>
<?php elseif (in_array((string) ($assignment['status'] ?? ''), ['active', 'suspended'], true)): ?>
<div class="d-flex flex-wrap gap-2 justify-content-end">
<?php if ((string) $assignment['status'] === 'suspended'): ?>
<button type="submit" form="resumeSubscriptionForm" name="id" value="<?= (int) ($assignment['id'] ?? 0) ?>" class="btn btn-sm btn-outline-primary text-nowrap">Fortsetzen</button>
<?php elseif ((string) ($assignment['provider_subscription_id'] ?? '') !== ''): ?>
<span class="text-secondary small text-end">Keine Pause möglich: Der Zahlungsanbieter bucht ab.</span>
<?php elseif ((string) ($assignment['end_date'] ?? '') === '' || (string) $assignment['end_date'] > date('Y-m-d H:i:s')): ?>
<button type="submit" form="pauseSubscriptionForm" name="id" value="<?= (int) ($assignment['id'] ?? 0) ?>" class="btn btn-sm btn-outline-secondary text-nowrap">Pausieren</button>
<?php endif; ?>
<button type="submit" form="endSubscriptionForm" name="id" value="<?= (int) ($assignment['id'] ?? 0) ?>" class="btn btn-sm btn-outline-danger text-nowrap">Abo beenden</button>
</div>
<?php endif; ?>
</td>
</tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $listPagination = $assignmentsPagination;
            $listPaginationUrl = $ordersBaseUrl;
            $listPaginationQuery = $listState->query() + ((int) $ordersPagination['page'] > 1 ? ['page' => (int) $ordersPagination['page']] : []);
            $listPaginationSizes = [];
            $listPaginationLabel = 'Zuweisungen';
            $listPaginationParam = 'assignments_page';
            $listPaginationAnchor = 'assignments';
            require __DIR__ . '/../partials/list-pagination.php';
            ?>
            <form method="post" id="endSubscriptionForm" data-confirm-title="Abo beenden" data-confirm-message="Das Abo endet sofort, eine wiederkehrende Zahlung beim Anbieter ebenfalls. Bereits bezahlte Beträge werden nicht erstattet." data-confirm-text="Abo beenden" data-confirm-class="btn-danger">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) $csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="end_subscription">
            </form>
            <form method="post" id="pauseSubscriptionForm" data-confirm-title="Abo pausieren" data-confirm-message="Das Konto hat bis zum Fortsetzen keinen Zugang über dieses Paket. Laufzeit und gezählte Tage stehen still und laufen danach weiter." data-confirm-text="Pausieren" data-confirm-class="btn-primary">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) $csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="pause_subscription">
            </form>
            <form method="post" id="resumeSubscriptionForm">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) $csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="resume_subscription">
            </form>
            <form method="post" id="endTrialForm" data-confirm-title="Testphase beenden" data-confirm-message="Die Testphase endet sofort. Danach gilt wieder, was vorher galt. Ein zweites Mal testen kann dieses Konto nicht." data-confirm-text="Testphase beenden" data-confirm-class="btn-danger">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) $csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="end_subscription">
            </form>
        </div>

    </div>
</div>

<div class="modal modal-blur fade" id="assignModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="post" id="assignForm" data-subscription-submit-lock="1">
                <?php $renderOrderFormContext($csrfToken, 'assign_subscription'); ?>
                <div class="modal-header">
                    <h5 class="modal-title">Paket zuweisen</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
                </div>
                <div class="modal-body">
                    <?php if ($usersTotal > count($users)): ?>
                        <div class="mb-3">
                            <label class="form-label" for="assign-user-search">Benutzer suchen</label>
                            <input type="search" class="form-control" id="assign-user-search" maxlength="100" autocomplete="off" data-url="<?= htmlspecialchars($ordersBaseUrl, ENT_QUOTES, 'UTF-8') ?>" aria-describedby="assign-user-search-status">
                            <div class="form-hint" id="assign-user-search-status" role="status">Die Auswahl zeigt <?= count($users) ?> von <?= $usersTotal ?> Konten. Alle anderen findest Du über Benutzername, Anzeigename oder E-Mail-Adresse.</div>
                        </div>
                    <?php endif; ?>
                    <?php $renderSelectField('mb-3', 'Benutzer', 'user_id', 'assign-user', $assignUserOptions, true); ?>
                    <?php $renderSelectField('mb-3', 'Paket', 'plan_id', 'assign-plan', $assignPlanOptions, true); ?>
                    <?php $renderSelectField('mb-0', 'Abrechnungsintervall', 'billing_cycle', 'assign-cycle', $assignCycleOptions); ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn me-auto" data-bs-dismiss="modal">Abbrechen</button>
                    <button type="submit" class="btn btn-primary">Zuweisen</button>
                </div>
            </form>
        </div>
    </div>
</div>
