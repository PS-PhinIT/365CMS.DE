<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('CMS_ADMIN_SEO_VIEW')) {
    exit;
}

/** 4.4.2 (V50-39): SEO → Interne Links. Inhalte ohne eingehenden Link und Stellen, die auf sie verweisen könnten. */

$report = is_array($data['internal_links'] ?? null) ? $data['internal_links'] : [];
$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$baseUrl = '/admin/seo-internal-links';
$locale = (string) ($report['locale'] ?? 'de');
$detail = $report['detail'] ?? null;
$pageNumber = (int) ($report['pagination']['page'] ?? 1);
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="content-listing-header">
            <div>
                <div class="page-pretitle">SEO</div>
                <h1 class="page-title mb-1">Interne Links</h1>
                <div class="content-listing-header__meta">
                    <?php if (!empty($report['available'])): ?>
                        <span>Veröffentlicht: <?= (int) $report['total'] ?></span>
                        <span>Ohne eingehenden Link: <?= (int) $report['orphans'] ?></span>
                        <span>Bestand vom <?= $e(date('d.m.Y H:i', (int) strtotime((string) $report['finished_at']))) ?></span>
                    <?php endif; ?>
                </div>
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
            <div class="alert alert-info" role="alert">Die Liste entsteht aus dem Bestand des Broken Link Checkers. Er hat noch keinen vollständigen Durchgang beendet. <a href="/admin/seo-broken-links">Zum Broken Link Checker</a></div>
        <?php else: ?>
            <?php if (!$report['enabled']): ?>
                <div class="alert alert-warning" role="alert">Die tägliche Link-Prüfung ist ausgeschaltet, der Bestand kann veraltet sein. <a href="/admin/seo-broken-links">Zum Broken Link Checker</a></div>
            <?php endif; ?>

            <?php if (is_array($detail)): ?>
                <div class="card mb-4" id="link-places">
                    <div class="card-header">
                        <h2 class="card-title text-break">Stellen für einen Link auf „<?= $e($detail['content']['title']) ?>“</h2>
                        <div class="card-actions"><a class="btn btn-outline-secondary btn-sm" href="<?= $e($baseUrl . '?' . http_build_query(['locale' => $locale, 'page' => $pageNumber])) ?>">Zurück zur Liste</a></div>
                    </div>
                    <div class="card-body">
                        <p>Adresse für den Link: <code class="user-select-all"><?= $e($detail['content']['path']) ?></code></p>
                        <?php if (!$detail['complete']): ?><p class="text-secondary">Es gibt sehr viele Inhalte. Durchsucht ist nur ein Teil davon.</p><?php endif; ?>
                        <?php if ($detail['places'] === []): ?>
                            <p class="mb-0">Kein anderer Text erwähnt dieses Thema. Oft hilft ein Hinweis unter einem verwandten Beitrag oder ein Menüpunkt.</p>
                        <?php endif; ?>
                    </div>
                    <?php if ($detail['places'] !== []): ?>
                        <div class="table-responsive">
                            <table class="table table-vcenter card-table">
                                <thead><tr><th scope="col">Inhalt</th><th scope="col">Stelle im Text</th><th scope="col">Linktext</th></tr></thead>
                                <tbody>
                                    <?php foreach ($detail['places'] as $place): ?>
                                        <tr>
                                            <td><a href="<?= $e($place['edit_url']) ?>"><?= $e($place['title']) ?></a> <span class="text-secondary"><?= $e($place['type']) ?></span></td>
                                            <td class="text-secondary text-break"><?= $e($place['context']) ?></td>
                                            <td><mark><?= $e($place['anchor']) ?></mark></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header">
                    <div>
                        <h2 class="card-title">Inhalte ohne eingehenden Link</h2>
                        <p class="card-subtitle mb-0">Auf diese Inhalte verweist kein anderer Text und kein Menü. Automatische Listen wie Blog und Archive zählen nicht.</p>
                    </div>
                    <?php if (count($report['locales']) > 1): ?>
                        <form method="get" action="<?= $baseUrl ?>" class="card-actions d-flex gap-2">
                            <label class="visually-hidden" for="linkLocale">Sprache</label>
                            <select class="form-select form-select-sm" id="linkLocale" name="locale">
                                <?php foreach ($report['locales'] as $code => $label): ?>
                                    <option value="<?= $e($code) ?>"<?= $code === $locale ? ' selected' : '' ?>><?= $e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-outline-secondary btn-sm flex-shrink-0">Anzeigen</button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php if ($report['rows'] === []): ?>
                    <div class="card-body"><p class="mb-0"><?= (int) $report['total'] === 0 ? 'In dieser Sprache ist noch nichts veröffentlicht.' : 'Auf jeden Inhalt verweist mindestens ein Link.' ?></p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead><tr><th scope="col">Inhalt</th><th scope="col">Art</th><th scope="col">Adresse</th><th scope="col"><span class="visually-hidden">Aktion</span></th></tr></thead>
                            <tbody>
                                <?php foreach ($report['rows'] as $row): ?>
                                    <tr>
                                        <td><a href="<?= $e($row['edit_url']) ?>"><?= $e($row['title']) ?></a></td>
                                        <td><?= $e(\CMS\Services\Links\LinkSources::label($row['type'])) ?></td>
                                        <td class="text-break"><a href="<?= $e(rtrim((string) SITE_URL, '/') . $row['path']) ?>" target="_blank" rel="noopener"><?= $e($row['path']) ?></a></td>
                                        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= $e($baseUrl . '?' . http_build_query(['locale' => $locale, 'page' => $pageNumber, 'find' => $row['type'] . ':' . $row['id']]) . '#link-places') ?>" aria-label="Stellen für einen Link auf „<?= $e($row['title']) ?>“ suchen">Stellen suchen</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php
                    $listPagination = $report['pagination'];
                    $listPaginationUrl = $baseUrl;
                    $listPaginationQuery = ['locale' => $locale];
                    $listPaginationSizes = [];
                    $listPaginationLabel = 'Inhalte';
                    require dirname(__DIR__) . '/partials/list-pagination.php';
                    ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
