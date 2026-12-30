<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('CMS_ADMIN_SEO_VIEW')) {
    exit;
}

$technical = $data['technical'] ?? [];
$settings = $technical['settings'] ?? [];
$missingAltRows = $technical['missing_alt_rows'] ?? [];
$noindexCandidates = $technical['noindex_candidates'] ?? [];
$hreflangGroups = $technical['hreflang_groups'] ?? [];
$redirectStats = $technical['redirect_stats'] ?? [];
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="row g-2 align-items-center">
            <div class="col">
                <div class="page-pretitle">SEO</div>
                <h1 class="page-title">Technisches SEO</h1>
            </div>
        </div>
    </div>
</div>

<div class="page-body admin-redesign-page">
    <div class="container-xl admin-redesign-shell">
    <?php if (!empty($alert)): ?>
        <?php
        $alertData = is_array($alert ?? null) ? $alert : [];
        require dirname(__DIR__) . '/partials/flash-alert.php';
        ?>
    <?php endif; ?>
    <?php require __DIR__ . '/subnav.php'; ?>
    <div class="row row-deck row-cards mb-4">
        <div class="col-sm-6 col-lg-4">
            <div class="card">
                <div class="card-body">
                    <div class="subheader">Bilder ohne Alt</div>
                    <div class="h1 mb-0 text-warning"><?= count($missingAltRows) ?></div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-lg-4">
            <div class="card">
                <div class="card-body">
                    <div class="subheader">noindex-Kandidaten</div>
                    <div class="h1 mb-0"><?= count($noindexCandidates) ?></div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-lg-4">
            <div class="card">
                <div class="card-body">
                    <div class="subheader">404-Hits</div>
                    <div class="h1 mb-0"><?= (int)($redirectStats['not_found_hits'] ?? 0) ?></div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card h-100">
                <div class="card-header">
                    <h2 class="card-title">Technische Standards</h2>
                </div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="save_technical_settings">

                        <div class="col-12">
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="auto_redirect_slug" value="1" <?= !empty($settings['seo_technical_auto_redirect_slug']) ? 'checked' : '' ?>>
                                <span class="form-check-label">Weiterleitung bei Slug-Änderung automatisch</span>
                            </label>
                        </div>
                        <div class="col-12">
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="hreflang_enabled" value="1" <?= !empty($settings['seo_technical_hreflang_enabled']) ? 'checked' : '' ?>>
                                <span class="form-check-label">hreflang-Gruppen pflegen</span>
                            </label>
                        </div>
                        <div class="col-12">
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="noindex_archives" value="1" <?= !empty($settings['seo_technical_noindex_archives']) ? 'checked' : '' ?>>
                                <span class="form-check-label">Archive noindex</span>
                            </label>
                        </div>
                        <div class="col-12">
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="noindex_tags" value="1" <?= !empty($settings['seo_technical_noindex_tags']) ? 'checked' : '' ?>>
                                <span class="form-check-label">Tags noindex</span>
                            </label>
                        </div>
                        <div class="col-12">
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="pagination_rel" value="1" <?= !empty($settings['seo_technical_pagination_rel']) ? 'checked' : '' ?>>
                                <span class="form-check-label">Pagination-SEO aktiv</span>
                            </label>
                        </div>
                        <div class="col-12">
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="sponsored_add_nofollow" value="1" <?= !empty($settings['seo_sponsored_add_nofollow']) ? 'checked' : '' ?>>
                                <span class="form-check-label">Als Anzeige gekennzeichnete Beiträge: externe Links zusätzlich mit <code>nofollow</code></span>
                            </label>
                            <div class="form-hint">Externe Links gekennzeichneter Beiträge erhalten beim Ausgeben immer <code>rel="sponsored"</code>. <code>nofollow</code> ergänzt den älteren, von mehr Suchmaschinen ausgewerteten Wert.</div>
                        </div>
                        <div class="col-12">
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="sponsored_link_marker" value="1" <?= !empty($settings['seo_sponsored_link_marker']) ? 'checked' : '' ?>>
                                <span class="form-check-label">Sichtbaren Hinweis „(Werbung)“ hinter Werbelinks anzeigen</span>
                            </label>
                            <div class="form-hint">Gilt für Links mit <code>rel="sponsored"</code> in Inhalten, die nicht als Anzeige gekennzeichnet sind; der Text entsteht beim Ausgeben und verschwindet beim Abschalten. Gekennzeichnete Beiträge tragen ihren Hinweis schon am Anfang. Information, keine Rechtsberatung.</div>
                        </div>

                        <?php $legacyHeaderCode = (string)($settings['seo_custom_header_code'] ?? ''); ?>
                        <?php if (trim($legacyHeaderCode) !== ''): ?>
                            <div class="col-12">
                                <div class="alert alert-warning mb-2" role="alert">
                                    <strong>Eigener Header-Code (Altbestand):</strong> Dieser Code wird weiterhin unverändert in den <code>&lt;head&gt;</code> aller Seiten ausgegeben.
                                    Neuer Head-Code wird im Theme-Customizer unter <em>Erweitert</em> gepflegt. Inline-Skripte ohne Nonce blockiert die Content-Security-Policy.
                                </div>
                                <label class="form-label" for="seo-legacy-header-code">Aktueller Inhalt (nur Anzeige)</label>
                                <textarea class="form-control font-monospace" id="seo-legacy-header-code" rows="4" readonly><?= htmlspecialchars($legacyHeaderCode) ?></textarea>
                                <label class="form-check mt-2">
                                    <input class="form-check-input" type="checkbox" name="clear_legacy_header_code" value="1">
                                    <span class="form-check-label">Diesen Header-Code beim Speichern entfernen</span>
                                </label>
                            </div>
                        <?php endif; ?>

                        <div class="col-12">
                            <button class="btn btn-primary" type="submit">Technische SEO speichern</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="card mb-4">
                <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
                    <div>
                        <div class="fw-semibold">IndexNow, Google &amp; Webmaster-Verifizierung</div>
                        <div class="text-secondary small">API-Keys, Keydatei, automatische Meldung und Verifizierungscodes werden im Bereich „Suchmaschinen“ gepflegt.</div>
                    </div>
                    <a class="btn btn-outline-primary" href="/admin/seo-search-engines">Zu den Suchmaschinen</a>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h2 class="card-title">hreflang &amp; Bild-SEO</h2>
                </div>
                <div class="card-body">
                    <div class="mb-3"><strong>hreflang-Gruppen:</strong> <?= count($hreflangGroups) ?></div>
                    <div class="mb-3"><strong>404-Weiterleitungen:</strong> <?= (int)($redirectStats['redirects_total'] ?? 0) ?> Regeln, <?= (int)($redirectStats['redirects_active'] ?? 0) ?> aktiv</div>
                    <div class="text-secondary small">Inhalte mit fehlenden Bild-Alt-Texten: <?= count($missingAltRows) ?> · Inhalte mit noindex: <?= count($noindexCandidates) ?></div>
                </div>
            </div>
        </div>
    </div>
    </div>
</div>
