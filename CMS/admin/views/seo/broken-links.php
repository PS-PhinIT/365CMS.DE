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
$filters = ['broken' => 'Defekt', 'suspect' => 'Auffällig', 'redirect' => 'Umgezogen', 'mismatch' => 'Abweichend', 'unverifiable' => 'Nicht prüfbar', 'ok' => 'In Ordnung', 'new' => 'Noch nicht geprüft', 'ignored' => 'Ignoriert'];
$badges = ['broken' => 'bg-red-lt', 'suspect' => 'bg-yellow-lt', 'redirect' => 'bg-blue-lt', 'mismatch' => 'bg-yellow-lt', 'unverifiable' => 'bg-secondary-lt', 'ok' => 'bg-green-lt', 'new' => 'bg-secondary-lt'];
$kinds = ['internal' => 'Eigene Seite', 'file' => 'Eigene Datei', 'external' => 'Fremde Adresse', 'invalid' => 'Unvollständige Adresse'];
$empty = [
    'broken' => 'Unter den geprüften Adressen ist kein defekter Link.',
    'suspect' => 'Keine fremde Adresse ist zuletzt ausgefallen.',
    'redirect' => 'Kein Link führt über eine dauerhafte Weiterleitung.',
    'mismatch' => 'Keine eigene Adresse weicht vom heutigen Aufbau ab.',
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
$enabled = !empty($report['enabled']);
$open = $report['open'] ?? ['new_own' => 0, 'new_external' => 0, 'failed' => 0];
$running = (string) ($state['type'] ?? '') !== '';
$finishedAt = (string) ($state['finished_at'] ?? '');
$sources = array_keys(\CMS\Services\Links\LinkSources::TYPES);
$indexed = $state['indexed'] ?? [];
$skippedTotal = (int) ($state['skipped_total'] ?? 0);
$sourceName = static fn (array $entry): string => \CMS\Services\Links\LinkSources::label((string) $entry['type']);
// Der Cron läuft stündlich. Ohne Lebenszeichen seit drei Stunden steht der Durchgang.
$stalled = $running && (int) strtotime((string) ($state['beat_at'] ?? '')) < time() - 3 * 3600;
$overdue = $finishedAt !== '' && (int) strtotime($finishedAt) < time() - 48 * 3600 && (!$running || $stalled);
$checkFailed = (int) $open['failed'] > 0 || !empty($state['route_errors']);
$incomplete = !$enabled || $stalled || $overdue || $skippedTotal > 0 || $checkFailed;
$suggestion = \CMS\Services\Links\LinkCheckService::suggestion(...);
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="content-listing-header">
            <div>
                <div class="page-pretitle">SEO</div>
                <h1 class="page-title mb-1">Broken Link Checker</h1>
                <div class="content-listing-header__meta">
                    <?php if ($running): ?>
                        <span><?= $stalled ? 'Durchgang steht, begonnen' : 'Durchgang läuft seit' ?> <?= $e($date($state['started_at'] ?? '')) ?></span>
                    <?php endif; ?>
                    <?php if ($finishedAt !== ''): ?>
                        <span><?= $running ? 'Letzter vollständiger Durchgang' : 'Zuletzt geprüft' ?>: <?= $e($date($finishedAt)) ?></span>
                    <?php elseif (!$running): ?>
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

        <?php if (!$enabled): ?>
            <div class="alert alert-warning" role="alert">Die tägliche Link-Prüfung ist ausgeschaltet, der Bestand kann veraltet sein. Einschalten kannst du sie unten unter „Einstellungen“.</div>
        <?php elseif ($stalled): ?>
            <div class="alert alert-warning" role="alert">Der Durchgang kommt nicht weiter, letztes Lebenszeichen: <?= $e($date($state['beat_at'] ?? '')) ?>. Bitte Cron und Protokoll prüfen. „Jetzt prüfen“ macht an dieser Stelle weiter.</div>
        <?php elseif ($overdue): ?>
            <div class="alert alert-warning" role="alert">Seit <?= $e($date($finishedAt)) ?> ist kein Durchgang mehr fertig geworden. Bitte Cron und Protokoll prüfen.</div>
        <?php endif; ?>
        <?php if ($checkFailed): ?>
            <div class="alert alert-warning" role="alert">
                <?php if (!empty($state['route_errors'])): ?>Ein Plugin ist beim Nachschlagen seiner Adressen ausgefallen. Links auf seine Seiten lassen sich deshalb nicht beurteilen.<?php endif; ?>
                <?php if ((int) $open['failed'] > 0): ?><?= (int) $open['failed'] === 1 ? 'Bei einem eigenen Ziel' : 'Bei ' . (int) $open['failed'] . ' eigenen Zielen' ?> ist die Prüfung fehlgeschlagen. <a class="alert-link" href="<?= $baseUrl ?>?status=unverifiable">Nicht prüfbare Ziele ansehen</a>.<?php endif; ?>
                Die Ursache steht im Protokoll.
            </div>
        <?php endif; ?>
        <?php if ($skippedTotal > 0): ?>
            <div class="alert alert-warning" role="alert"><?= $skippedTotal === 1 ? 'Ein Inhalt ließ sich nicht vollständig lesen.' : $skippedTotal . ' Inhalte ließen sich nicht vollständig lesen.' ?> Defekte Links darin fehlen in der Liste. <a class="alert-link" href="#link-run">Übersprungene Inhalte ansehen</a></div>
        <?php endif; ?>

        <?php if (is_array($detail)): ?>
            <?php
            $target = $detail['target'];
            $targetId = (int) $target['id'];
            $preview = $detail['preview'];
            $canRedirect = $target['kind'] === 'internal' && $target['status'] === 'broken' && !str_contains((string) $target['url'], '?');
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
                        <?php if ($suggestion($target) !== '' && $detail['input'] === ''): ?><div class="form-hint mb-2" id="link-new-url-hint">Vorschlag der Prüfung. Bitte ansehen, bevor du ersetzt.</div><?php endif; ?>
                        <div class="row g-2">
                            <div class="col-md">
                                <input class="form-control" id="link-new-url" name="new_url" maxlength="2000" required placeholder="/neue-seite oder https://…" value="<?= $e($detail['input'] !== '' ? $detail['input'] : $suggestion($target)) ?>"<?= $suggestion($target) !== '' && $detail['input'] === '' ? ' aria-describedby="link-new-url-hint"' : '' ?>>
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
                            <?php if ($canRedirect): ?>
                                <?= $actionForm('redirect_link', $targetId, 'Stattdessen Weiterleitung anlegen', 'btn-outline-primary', ['new_url' => $detail['new_url']]) ?>
                            <?php endif; ?>
                        </div>
                        <p class="text-secondary small mt-2 mb-0">Jeder geänderte Inhalt bekommt eine Revision.<?php if ($canRedirect): ?> Eine Weiterleitung (301) hilft auch Besuchern, die über Suchmaschinen oder Lesezeichen kommen.<?php endif; ?></p>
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
                            <?php if (!$external && in_array($key, ['suspect', 'redirect', 'mismatch', 'unverifiable'], true) && ($counts[$key] ?? 0) === 0 && $filter !== $key) { continue; } ?>
                            <li class="nav-item">
                                <a class="nav-link<?= $filter === $key ? ' active' : '' ?>"<?= $filter === $key ? ' aria-current="page"' : '' ?> href="<?= $e($baseUrl . '?status=' . $key) ?>"><?= $e($label) ?> (<?= (int) ($counts[$key] ?? 0) ?>)</a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </nav>
            </div>
            <?php if ($filter === 'redirect'): ?>
                <div class="card-body border-bottom text-secondary">Diese Links kommen an, aber nur über eine Weiterleitung. Trage besser gleich die heutige Adresse ein.</div>
            <?php elseif ($filter === 'mismatch'): ?>
                <div class="card-body border-bottom text-secondary">Diese Links öffnen das Ziel, nennen aber eine falsche Sprache, einen falschen Archivpfad oder ein falsches Datum.</div>
            <?php elseif ($filter === 'new' && !$external && (int) $open['new_external'] > 0): ?>
                <div class="card-body border-bottom text-secondary">Fremde Adressen werden nicht abgerufen, solange du das unten nicht einschaltest.</div>
            <?php endif; ?>
            <?php
            // Was die Zahl der defekten Links nicht enthält.
            $notes = [];
            if ($filter === 'broken') {
                if ((int) $open['new_external'] > 0) {
                    $notes[] = ['Fremde Adressen, ' . ($external && $enabled ? 'noch nicht geprüft' : 'nicht geprüft, Abruf ausgeschaltet') . ': ' . (int) $open['new_external'], $baseUrl . '?status=new'];
                }
                if (($counts['suspect'] ?? 0) > 0) {
                    $notes[] = ['Auffällige fremde Adressen, noch nicht oft genug ausgefallen: ' . (int) $counts['suspect'], $baseUrl . '?status=suspect'];
                }
                if (($counts['unverifiable'] ?? 0) > 0) {
                    $notes[] = ['Ziele, die sich nicht prüfen lassen: ' . (int) $counts['unverifiable'], $baseUrl . '?status=unverifiable'];
                }
                if (($counts['ignored'] ?? 0) > 0) {
                    $notes[] = ['Von dir ignorierte Ziele: ' . (int) $counts['ignored'], $baseUrl . '?status=ignored'];
                }
                if ((int) ($report['not_found'] ?? 0) > 0) {
                    $notes[] = ['Offene Adressen im 404-Monitor, die Besucher vergeblich aufgerufen haben: ' . (int) $report['not_found'], '/admin/not-found-monitor'];
                }
            }
            ?>
            <?php if ($filter === 'broken' && $finishedAt === '' && ($report['findings'] ?? []) !== []): ?>
                <div class="card-body border-bottom text-secondary">Noch keine vollständige Prüfung. Die Liste enthält nur, was bisher erfasst ist.</div>
            <?php endif; ?>
            <?php if (($report['findings'] ?? []) === []): ?>
                <div class="card-body text-secondary">
                    <?php if ($filter !== 'broken'): ?>
                        <?= $e($empty[$filter]) ?>
                    <?php elseif ($finishedAt === ''): ?>
                        Noch keine vollständige Prüfung. Starte sie mit „Jetzt prüfen“<?= $enabled ? ' oder warte auf den Cron' : '' ?>.
                    <?php elseif ($incomplete): ?>
                        Zurzeit ist kein defekter Link bekannt. Das Ergebnis ist unvollständig oder veraltet, siehe Hinweis oben.
                    <?php elseif ($running && (int) $open['new_own'] > 0): ?>
                        Der Durchgang läuft noch, <?= (int) $open['new_own'] === 1 ? 'ein eigenes Ziel ist' : (int) $open['new_own'] . ' eigene Ziele sind' ?> noch nicht geprüft.
                    <?php else: ?>
                        <?= $e($empty['broken']) ?><?= $running ? ' Der laufende Durchgang ist noch nicht fertig.' : '' ?>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <?php
                $bulkBar = $report['bulk'];
                $bulkUrl = $baseUrl;
                $bulkAction = 'bulk_links';
                $bulkAll = 'd-md-none';
                $bulkOnly = $filter === 'ignored' ? ['unignore'] : ['recheck', 'ignore'];
                if ($filter !== 'ignored' && array_filter($report['findings'], static fn (array $finding): bool => $suggestion($finding) !== '') !== []) {
                    $bulkOnly[] = 'replace';
                }
                require dirname(__DIR__) . '/partials/bulk-bar.php';
                ?>
                <div class="table-responsive">
                    <table class="table table-vcenter table-mobile-md card-table">
                        <thead><tr><th class="w-1"><?= $bulkBar->headCheckbox() ?></th><th scope="col">Ziel</th><th scope="col">Befund</th><th scope="col">Fundstellen</th><th scope="col">Aktionen</th></tr></thead>
                        <tbody>
                            <?php foreach ($report['findings'] as $finding): ?>
                                <?php $id = (int) $finding['id']; ?>
                                <tr>
                                    <td><?= $bulkBar->checkbox((string) $id, (string) $finding['url']) ?></td>
                                    <td data-label="Ziel">
                                        <?php if ($finding['kind'] === 'invalid'): ?><span class="text-break"><?= $e($finding['url']) ?></span><?php else: ?><a class="text-break" href="<?= $e($openUrl($finding)) ?>" target="_blank" rel="noopener noreferrer"><?= $e($finding['url']) ?></a><?php endif; ?>
                                        <div class="text-secondary small"><?= $e($kinds[$finding['kind']] ?? '') ?></div>
                                    </td>
                                    <td data-label="Befund">
                                        <span class="badge <?= $badges[$finding['status']] ?? 'bg-secondary-lt' ?>"><?= $e($filters[$finding['status']] ?? '') ?></span>
                                        <?php if ((string) $finding['reason'] !== ''): ?><div class="mt-1"><?= $e($finding['reason']) ?><?= (int) $finding['http_status'] > 0 ? ' (HTTP ' . (int) $finding['http_status'] . ')' : '' ?></div><?php endif; ?>
                                        <?php if ($suggestion($finding) !== ''): ?><div class="mt-1 text-break"><?= $finding['status'] === 'redirect' ? 'Neu' : 'Vorschlag' ?>: <?= $e($suggestion($finding)) ?></div><?php endif; ?>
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
            <?php if ($notes !== []): ?>
                <div class="card-body border-top text-secondary">
                    <div>Hier nicht enthalten:</div>
                    <ul class="mb-0"><?php foreach ($notes as [$note, $noteUrl]): ?><li><a href="<?= $e($noteUrl) ?>"><?= $e($note) ?></a></li><?php endforeach; ?></ul>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($running || $finishedAt !== ''): ?>
        <div class="card mb-4" id="link-run">
            <div class="card-header"><h2 class="card-title"><?= $stalled ? 'Stehen gebliebener Durchgang' : ($running ? 'Laufender Durchgang' : 'Letzter Durchgang') ?></h2></div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-4">Begonnen</dt><dd class="col-sm-8"><?= $e($date($state['started_at'] ?? '')) ?></dd>
                    <?php if ($running): ?>
                        <?php $step = (int) array_search($state['type'], $sources, true); $evaluating = (int) $state['after_id'] === PHP_INT_MAX; ?>
                        <dt class="col-sm-4">Fortschritt</dt><dd class="col-sm-8"><?= $evaluating ? 'Alle Inhalte sind erfasst, die eigenen Ziele werden bewertet' : 'Quelle ' . ($step + 1) . ' von ' . count($sources) . ': ' . $e($sourceName($state)) ?></dd>
                        <dt class="col-sm-4">Letztes Lebenszeichen</dt><dd class="col-sm-8"><?= $e($date($state['beat_at'] ?? '')) ?></dd>
                    <?php endif; ?>
                    <dt class="col-sm-4">Letzter vollständiger Durchgang</dt><dd class="col-sm-8"><?= $finishedAt !== '' ? $e($date($finishedAt)) : 'Noch keiner' ?></dd>
                    <dt class="col-sm-4">Geprüfte Inhalte</dt>
                    <dd class="col-sm-8"><?= array_sum($indexed) ?><?php if ($indexed !== []): ?>
                        <div class="text-secondary small"><?= $e(implode(', ', array_map(static fn (string $type, int $count): string => \CMS\Services\Links\LinkSources::label($type) . ' ' . $count, array_keys($indexed), $indexed))) ?></div><?php endif; ?></dd>
                    <?php if (is_array($state['error'] ?? null)): ?>
                        <dt class="col-sm-4">Letzter Fehler</dt><dd class="col-sm-8 text-break"><?= $e($date($state['error']['at'])) ?>: <?= $e($state['error']['message']) ?></dd>
                    <?php endif; ?>
                </dl>
                <?php if ($skippedTotal > 0): ?>
                    <h3 class="h4 mt-3">Übersprungene Inhalte</h3>
                    <ul class="mb-0">
                        <?php foreach ($state['skipped'] as $entry): ?>
                            <li class="mb-1 text-break">
                                <?php if ((int) $entry['id'] <= 0): ?>Alle Inhalte der Art „<?= $e($sourceName($entry)) ?>“<?php elseif ($entry['type'] === 'menu_item'): ?><?= $e($sourceName($entry)) ?> <?= (int) $entry['id'] ?><?php else: ?><a href="<?= $e(\CMS\Services\Links\LinkSources::editUrl((string) $entry['type'], (int) $entry['id'])) ?>"><?= $e($sourceName($entry)) ?> <?= (int) $entry['id'] ?></a><?php endif; ?>
                                <div class="text-secondary small"><?= $e($entry['reason']) ?></div>
                            </li>
                        <?php endforeach; ?>
                        <?php if ($skippedTotal > count($state['skipped'])): ?><li>und <?= $skippedTotal - count($state['skipped']) ?> weitere, siehe Protokoll</li><?php endif; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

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
                        <span class="form-check-description">Dein Server ruft die verlinkten Adressen ab und überträgt dabei seine IP-Adresse. Je Stunde höchstens 40 Abrufe, mit Pausen je Server. Als defekt gilt eine Adresse nach drei Fehlschlägen in mindestens 24 Stunden. Wirkt nur zusammen mit der täglichen Prüfung.</span>
                    </label>
                    <button type="submit" class="btn btn-primary">Speichern</button>
                </form>
            </div>
        </div>

        <?php endif; ?>
    </div>
</div>
