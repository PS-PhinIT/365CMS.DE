<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('CMS_ADMIN_SEO_VIEW')) {
    exit;
}

/** 4.4.0 (V44-15): SEO → Broken Link Checker. Alle Schritte sind Links und Formulare, ohne JavaScript. */

$report = is_array($data['broken_links'] ?? null) ? $data['broken_links'] : [];
$counts = $report['counts'] ?? [];
$filter = (string) ($report['filter'] ?? 'broken');
$state = $report['state'] ?? [];
$detail = $report['detail'] ?? null;
$external = !empty($report['external']);
$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$date = static fn (mixed $value): string => (string) $value !== '' ? date('d.m.Y H:i', (int) strtotime((string) $value)) : '';
$baseUrl = '/admin/seo-broken-links';
$filters = ['broken' => 'Defekt', 'suspect' => 'Auffällig', 'redirect' => 'Umgezogen', 'unverifiable' => 'Nicht prüfbar', 'ok' => 'In Ordnung', 'new' => 'Noch nicht geprüft', 'ignored' => 'Ignoriert'];
$badges = ['broken' => 'bg-red-lt', 'suspect' => 'bg-yellow-lt', 'redirect' => 'bg-blue-lt', 'unverifiable' => 'bg-secondary-lt', 'ok' => 'bg-green-lt', 'new' => 'bg-secondary-lt'];
$kinds = ['internal' => 'Eigene Seite', 'file' => 'Eigene Datei', 'external' => 'Fremde Adresse'];
$empty = [
    'broken' => 'Keine defekten Links gefunden.',
    'suspect' => 'Keine fremde Adresse ist zuletzt ausgefallen.',
    'redirect' => 'Keine fremde Adresse ist dauerhaft umgezogen.',
    'unverifiable' => 'Alle geprüften Adressen haben eine klare Antwort geliefert.',
    'ok' => 'Noch keine erreichbaren Ziele erfasst.',
    'new' => 'Alle gefundenen Links sind geprüft.',
    'ignored' => 'Du ignorierst keine Ziele.',
];
$actionForm = static function (string $action, int $targetId, string $label, string $class = 'btn-outline-secondary', array $fields = []) use ($csrfToken, $e): string {
    $hidden = '';
    foreach (['csrf_token' => $csrfToken, 'action' => $action, 'target_id' => $targetId] + $fields as $name => $value) {
        $hidden .= '<input type="hidden" name="' . $e($name) . '" value="' . $e($value) . '">';
    }

    return '<form method="post" action="/admin/seo-broken-links" class="d-inline">' . $hidden . '<button type="submit" class="btn btn-sm ' . $class . '">' . $e($label) . '</button></form>';
};
$usageLine = static function (array $usage) use ($e): string {
    $locale = (string) $usage['locale'];

    return '<a href="' . $e($usage['edit_url']) . '">' . $e($usage['source_title']) . '</a> <span class="text-secondary">' . $e(\CMS\Services\Links\LinkSources::label((string) $usage['source_type']))
        . ($locale !== '' && $locale !== 'de' ? ', ' . $e(strtoupper($locale)) : '')
        . (in_array($usage['source_status'], ['draft', 'pending'], true) ? ', Entwurf' : '')
        . ((int) $usage['occurrences'] > 1 ? ', ' . (int) $usage['occurrences'] . ' Links' : '') . '</span>'
        . ((string) $usage['link_text'] !== '' ? '<div class="text-secondary small text-break">Linktext: ' . $e($usage['link_text']) . '</div>' : '');
};
$openUrl = static fn (array $target): string => $target['kind'] === 'external' ? (string) $target['url'] : rtrim((string) SITE_URL, '/') . (string) $target['url'];
$running = (string) ($state['type'] ?? '') !== '';
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="content-listing-header">
            <div>
                <div class="page-pretitle">SEO</div>
                <h1 class="page-title mb-1">Broken Link Checker</h1>
                <div class="content-listing-header__meta">
                    <?php if ($running): ?>
                        <span>Durchgang läuft seit <?= $e($date($state['started_at'] ?? '')) ?></span>
                    <?php elseif ((string) ($state['finished_at'] ?? '') !== ''): ?>
                        <span>Zuletzt geprüft: <?= $e($date($state['finished_at'])) ?></span>
                    <?php else: ?>
                        <span>Noch nicht geprüft</span>
                    <?php endif; ?>
                    <span>Ziele: <?= (int) ($counts['total'] ?? 0) ?></span>
                </div>
            </div>
            <div class="admin-section-toolbar__actions">
                <form method="post" action="<?= $baseUrl ?>">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                    <input type="hidden" name="action" value="run_link_check">
                    <button type="submit" class="btn btn-primary">Jetzt prüfen</button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="page-body admin-redesign-page">
    <div class="container-xl admin-redesign-shell">
        <?php if (!empty($alert)): ?>
            <?php $alertData = is_array($alert) ? $alert : []; require dirname(__DIR__) . '/partials/flash-alert.php'; ?>
        <?php endif; ?>

        <?php require __DIR__ . '/subnav.php'; ?>

        <?php if (empty($report['available'])): ?>
            <div class="alert alert-warning" role="alert">Die Tabellen der Link-Prüfung fehlen noch. Führe unter <a href="/admin/updates">Updates</a> die Datenbank-Aktualisierung aus.</div>
        <?php else: ?>

        <?php if (is_array($detail)): ?>
            <?php
            $target = $detail['target'];
            $targetId = (int) $target['id'];
            $preview = $detail['preview'];
            ?>
            <div class="card mb-4" id="link-detail">
                <div class="card-header">
                    <h2 class="card-title text-break">Link ändern: <?= $e($target['url']) ?></h2>
                    <div class="card-actions"><a class="btn btn-outline-secondary btn-sm" href="<?= $e($baseUrl . '?status=' . $filter) ?>">Zurück zur Liste</a></div>
                </div>
                <div class="card-body">
                    <?php if ((string) $target['reason'] !== ''): ?>
                        <p class="mb-3"><span class="badge <?= $badges[$target['status']] ?? 'bg-secondary-lt' ?>"><?= $e($filters[$target['status']] ?? '') ?></span> <?= $e($target['reason']) ?></p>
                    <?php endif; ?>
                    <form method="get" action="<?= $baseUrl ?>">
                        <input type="hidden" name="status" value="<?= $e($filter) ?>">
                        <input type="hidden" name="link" value="<?= $targetId ?>">
                        <label class="form-label" for="link-new-url">Neue Adresse</label>
                        <div class="row g-2">
                            <div class="col-md">
                                <input class="form-control" id="link-new-url" name="new_url" maxlength="2000" required placeholder="/neue-seite oder https://…" value="<?= $e($detail['input'] !== '' ? $detail['input'] : ($target['status'] === 'redirect' ? (string) $target['final_url'] : '')) ?>">
                            </div>
                            <div class="col-md-auto"><button class="btn btn-primary" type="submit">Vorschau</button></div>
                        </div>
                    </form>

                    <?php if ($detail['input'] !== '' && $detail['new_url'] === ''): ?>
                        <div class="alert alert-danger mt-3 mb-0" role="alert">Bitte eine vollständige Adresse mit https:// oder einen Pfad dieser Website angeben.</div>
                    <?php elseif (is_array($preview)): ?>
                        <?php if ($detail['new_problem'] !== ''): ?>
                            <div class="alert alert-warning mt-3 mb-0" role="alert">Auch die neue Adresse ist nicht erreichbar: <?= $e($detail['new_problem']) ?>.</div>
                        <?php endif; ?>
                        <h3 class="h4 mt-4">Das würde ersetzt</h3>
                        <?php if ($preview['rows'] === []): ?>
                            <p class="text-secondary">Kein Vorkommen lässt sich automatisch ersetzen. Öffne die Inhalte unten im Editor.</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-vcenter">
                                    <thead><tr><th scope="col">Inhalt</th><th scope="col">Art</th><th scope="col">Sprache</th><th scope="col" class="text-end">Links</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($preview['rows'] as $row): ?>
                                            <tr>
                                                <td><a href="<?= $e($row['edit_url']) ?>"><?= $e($row['title']) ?></a></td>
                                                <td><?= $e($row['label']) ?></td>
                                                <td><?= $e(strtoupper($row['locale'])) ?></td>
                                                <td class="text-end"><?= (int) $row['count'] ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <?php if ($preview['rows'] !== []): ?>
                                <?= $actionForm('replace_link', $targetId, $preview['total'] === 1 ? 'Einen Link ersetzen' : $preview['total'] . ' Links ersetzen', 'btn-primary', ['new_url' => $detail['new_url']]) ?>
                            <?php endif; ?>
                            <?php if ($target['kind'] === 'internal' && $target['status'] === 'broken'): ?>
                                <?= $actionForm('redirect_link', $targetId, 'Stattdessen Weiterleitung anlegen', 'btn-outline-primary', ['new_url' => $detail['new_url']]) ?>
                            <?php endif; ?>
                        </div>
                        <p class="text-secondary small mt-2 mb-0">Jeder geänderte Inhalt bekommt eine Revision.<?php if ($target['kind'] === 'internal' && $target['status'] === 'broken'): ?> Eine Weiterleitung (301) hilft auch Besuchern, die über Suchmaschinen oder Lesezeichen kommen.<?php endif; ?></p>
                    <?php endif; ?>

                    <?php $manual = is_array($preview) ? $preview['manual'] : $detail['usages']; ?>
                    <?php if ($manual !== []): ?>
                        <h3 class="h4 mt-4"><?= is_array($preview) ? 'Bitte im Editor ändern' : 'Fundstellen' ?></h3>
                        <ul class="mb-0">
                            <?php foreach ($manual as $usage): ?><li class="mb-1"><?= $usageLine($usage) ?></li><?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="card mb-4">
            <div class="card-header">
                <nav aria-label="Stand der Links">
                    <ul class="nav nav-pills card-header-pills">
                        <?php foreach ($filters as $key => $label): ?>
                            <?php if (!$external && in_array($key, ['suspect', 'redirect', 'unverifiable'], true) && ($counts[$key] ?? 0) === 0 && $filter !== $key) { continue; } ?>
                            <li class="nav-item">
                                <a class="nav-link<?= $filter === $key ? ' active' : '' ?>"<?= $filter === $key ? ' aria-current="page"' : '' ?> href="<?= $e($baseUrl . '?status=' . $key) ?>"><?= $e($label) ?> (<?= (int) ($counts[$key] ?? 0) ?>)</a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </nav>
            </div>
            <?php if ($filter === 'new' && !$external && ($counts['new'] ?? 0) > 0): ?>
                <div class="card-body border-bottom text-secondary">Fremde Adressen werden nicht abgerufen, solange du das unten nicht einschaltest.</div>
            <?php endif; ?>
            <?php if (($report['findings'] ?? []) === []): ?>
                <div class="card-body text-secondary"><?= $e((string) ($state['finished_at'] ?? '') === '' && $filter === 'broken' ? 'Noch keine vollständige Prüfung. Starte sie mit „Jetzt prüfen“ oder warte auf den Cron.' : $empty[$filter]) ?></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter table-mobile-md card-table">
                        <thead><tr><th scope="col">Ziel</th><th scope="col">Befund</th><th scope="col">Fundstellen</th><th scope="col">Aktionen</th></tr></thead>
                        <tbody>
                            <?php foreach ($report['findings'] as $finding): ?>
                                <?php $id = (int) $finding['id']; ?>
                                <tr>
                                    <td data-label="Ziel">
                                        <a class="text-break" href="<?= $e($openUrl($finding)) ?>" target="_blank" rel="noopener noreferrer"><?= $e($finding['url']) ?></a>
                                        <div class="text-secondary small"><?= $e($kinds[$finding['kind']] ?? '') ?></div>
                                    </td>
                                    <td data-label="Befund">
                                        <span class="badge <?= $badges[$finding['status']] ?? 'bg-secondary-lt' ?>"><?= $e($filters[$finding['status']] ?? '') ?></span>
                                        <?php if ((string) $finding['reason'] !== ''): ?><div class="mt-1"><?= $e($finding['reason']) ?><?= (int) $finding['http_status'] > 0 ? ' (HTTP ' . (int) $finding['http_status'] . ')' : '' ?></div><?php endif; ?>
                                        <?php if ($finding['status'] === 'redirect'): ?><div class="mt-1 text-break">Neu: <?= $e($finding['final_url']) ?></div><?php endif; ?>
                                        <?php if ($finding['status'] === 'suspect'): ?><div class="text-secondary small"><?= (int) $finding['fail_count'] ?> von 3 Fehlschlägen</div><?php endif; ?>
                                        <?php if ((string) $finding['checked_at'] !== ''): ?><div class="text-secondary small">Geprüft: <?= $e($date($finding['checked_at'])) ?></div><?php endif; ?>
                                    </td>
                                    <td data-label="Fundstellen">
                                        <?php foreach ($finding['usages'] as $usage): ?><div class="mb-1"><?= $usageLine($usage) ?></div><?php endforeach; ?>
                                        <?php if ((int) $finding['usage_count'] > count($finding['usages'])): ?>
                                            <a href="<?= $e($baseUrl . '?status=' . $filter . '&link=' . $id) ?>">Alle <?= (int) $finding['usage_count'] ?> Fundstellen</a>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Aktionen">
                                        <div class="btn-list">
                                            <?php if ($filter === 'ignored'): ?>
                                                <?= $actionForm('unignore_link', $id, 'Wieder melden') ?>
                                            <?php else: ?>
                                                <a class="btn btn-sm btn-outline-primary" href="<?= $e($baseUrl . '?status=' . $filter . '&link=' . $id) ?>">Ändern</a>
                                                <?php if ($finding['kind'] !== 'external' || $external): ?><?= $actionForm('recheck_link', $id, 'Prüfen') ?><?php endif; ?>
                                                <?= $actionForm('ignore_link', $id, 'Ignorieren') ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                $listPagination = $report['pagination'];
                $listPaginationUrl = $baseUrl;
                $listPaginationQuery = ['status' => $filter];
                $listPaginationSizes = [];
                $listPaginationLabel = 'Ziele';
                require dirname(__DIR__) . '/partials/list-pagination.php';
                ?>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="card-title">Einstellungen</h2></div>
            <div class="card-body">
                <form method="post" action="<?= $baseUrl ?>">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_link_check_settings">
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="enabled" value="1" <?= !empty($report['enabled']) ? 'checked' : '' ?>>
                        <span class="form-check-label">Links täglich im Hintergrund prüfen</span>
                        <span class="form-check-description">Eigene Seiten und Dateien werden in der Datenbank und im Dateisystem nachgeschlagen, ohne Abruf der Website.</span>
                    </label>
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="external" value="1" <?= $external ? 'checked' : '' ?>>
                        <span class="form-check-label">Auch fremde Adressen abrufen</span>
                        <span class="form-check-description">Dein Server ruft die verlinkten Adressen ab und überträgt dabei seine IP-Adresse. Je Stunde höchstens 40 Abrufe, mit Pausen je Server. Als defekt gilt eine Adresse nach drei Fehlschlägen in mindestens 24 Stunden.</span>
                    </label>
                    <button type="submit" class="btn btn-primary">Speichern</button>
                </form>
            </div>
        </div>

        <?php endif; ?>
    </div>
</div>
