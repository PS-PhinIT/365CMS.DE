<?php
declare(strict_types=1);

/**
 * SEO → Sitemap & robots.txt: KI-Crawler und llms.txt (4.4.0, V50-41). Eingebunden von sitemap.php.
 */

if (!defined('ABSPATH') || !defined('CMS_ADMIN_SEO_VIEW')) {
    exit;
}

$aiData = (array) ($sitemap['ai'] ?? []);
$aiBlocked = (array) ($aiData['blocked'] ?? []);
$aiOwn = (array) ($aiData['own'] ?? []);
$aiEsc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<div class="card mb-4" id="ai-crawlers">
    <div class="card-header">
        <h3 class="card-title">KI-Crawler</h3>
    </div>
    <div class="card-body">
        <form method="post" action="/admin/seo-sitemap">
            <input type="hidden" name="csrf_token" value="<?= $aiEsc((string) $csrfToken) ?>">
            <input type="hidden" name="action" value="save_ai_crawlers">
            <p class="text-secondary">Angekreuzte Crawler sperrt die <code>robots.txt</code> für die ganze Website. Das ist eine Bitte, keine technische Sperre. Bereits gesammelte Inhalte löscht sie nicht.</p>
            <?php if (!empty($aiData['static_robots'])): ?>
                <div class="alert alert-warning">Im Webroot liegt eine <code>robots.txt</code>, die Vorrang hat. Hast Du sie von Hand geändert, wirken die Sperren erst nach <em>robots.txt schreiben</em> oder wenn Du die Datei löschst.</div>
            <?php endif; ?>
            <div class="row g-4">
                <?php foreach ((array) ($aiData['kinds'] ?? []) as $aiKind => $aiKindLabel): ?>
                    <fieldset class="col-md-4">
                        <legend class="form-label"><?= $aiEsc((string) $aiKindLabel) ?></legend>
                        <?php foreach ((array) ($aiData['crawlers'] ?? []) as $aiToken => $aiCrawler): ?>
                            <?php if (($aiCrawler['kind'] ?? '') !== $aiKind) { continue; } ?>
                            <?php $aiHasOwnRule = in_array(strtolower((string) $aiToken), $aiOwn, true); ?>
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="ai_blocked[]" value="<?= $aiEsc((string) $aiToken) ?>"<?= in_array($aiToken, $aiBlocked, true) ? ' checked' : '' ?>>
                                <span class="form-check-label"><?= $aiEsc((string) $aiToken) ?> <span class="text-secondary">(<?= $aiEsc((string) $aiCrawler['operator']) ?>)</span></span>
                                <?php if ($aiHasOwnRule || $aiCrawler['note'] !== ''): ?>
                                    <span class="form-check-description"><?= $aiEsc($aiHasOwnRule ? 'Es gilt Deine eigene Regel aus Einstellungen → Allgemein.' : (string) $aiCrawler['note']) ?></span>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                <?php endforeach; ?>
            </div>
            <hr>
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="llms_enabled" value="1"<?= !empty($aiData['llms_enabled']) ? ' checked' : '' ?>>
                <span class="form-check-label"><code>llms.txt</code> ausliefern</span>
                <span class="form-check-description">Übersicht für KI-Assistenten mit Links zu öffentlichen Seiten und den neuesten Beiträgen. Inhalte mit „noindex“ fehlen darin.</span>
            </label>
            <?php if (!empty($aiData['static_llms'])): ?>
                <div class="alert alert-warning">Im Webroot liegt eine <code>llms.txt</code>, die Vorrang hat.</div>
            <?php elseif (!empty($aiData['llms_enabled'])): ?>
                <p><a href="<?= $aiEsc($buildRuntimePublicUrl('llms.txt')) ?>" target="_blank" rel="noopener noreferrer"><?= $aiEsc($buildRuntimePublicUrl('llms.txt')) ?></a></p>
            <?php endif; ?>
            <div class="mb-3">
                <label class="form-label" for="aiLlmsIntro">Einleitung der llms.txt</label>
                <textarea class="form-control" id="aiLlmsIntro" name="llms_intro" rows="4" maxlength="2000" aria-describedby="aiLlmsIntroHint"><?= $aiEsc((string) ($aiData['llms_intro'] ?? '')) ?></textarea>
                <div class="form-hint" id="aiLlmsIntroHint">Freiwillig, in Markdown: worum es auf der Website geht und was wichtig ist. Name und Beschreibung der Website stehen schon darüber.</div>
            </div>
            <button class="btn btn-primary" type="submit">KI-Crawler speichern</button>
        </form>
    </div>
</div>
