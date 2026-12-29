<?php
/**
 * Meridian CMS Default – Statische Seite Template
 *
 * Vom Router bereitgestellte Variable:
 *   $page – array: id, title, slug, content, meta_description, content_updated_at
 *
 * @package CMSv2\Themes\CmsDefault
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$pageTitleRaw = trim((string) ($page['title'] ?? ''));
$pageTitle = htmlspecialchars($pageTitleRaw, ENT_QUOTES, 'UTF-8');
$pageContent = (string) ($page['content'] ?? '');
$pageUpdated = (string) ($page['content_updated_at'] ?? '');
$pageUpdatedLabel = $pageUpdated !== '' ? meridian_format_date($pageUpdated, false) : '';
$pageUpdatedAgo = $pageUpdated !== '' ? time_ago($pageUpdated, meridian_current_request_locale()) : '';
$pageExcerptRaw = trim((string) ($page['meta_description'] ?? ''));
$pageExcerpt = $pageExcerptRaw !== '' ? htmlspecialchars($pageExcerptRaw, ENT_QUOTES, 'UTF-8') : '';
// THEME-15: Titelbild mit Breiten-srcset, Alternativtext aus der Mediathek statt Seitentitel.
$pageImageHtml = meridian_hero_picture((string) ($page['featured_image'] ?? ''), '(max-width: 900px) 100vw, 420px', 1600, 900);
$pageId = (int) ($page['id'] ?? 0);
// Audit 4.3.6 (PERF-23): Mit Seitenbild als Hero (fetchpriority="high") laden die Inhaltsbilder lazy, statt mit dem Hero
// um die Bandbreite zu konkurrieren (wie blog-single.php). Ohne Seitenbild gilt perf_lazy_loading_eager_images.
if ($pageImageHtml !== '' && class_exists('\CMS\Services\EditorJsRenderer')) {
    $pageContent = \CMS\Services\EditorJsRenderer::withoutEagerImages($pageContent);
}
?>

<article class="page-detail">
    <div class="breadcrumb-bar">
        <nav class="breadcrumb-inner" aria-label="<?php echo esc_attr(meridian_t('theme.aria.breadcrumb')); ?>">
            <a href="<?php echo htmlspecialchars(meridian_localized_url('/'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.nav.home')); ?></a>
            <span class="sep" aria-hidden="true">›</span>
            <span class="cur" aria-current="page"><?php echo $pageTitle; ?></span>
        </nav>
    </div>

    <div class="page-detail-shell">
        <header class="page-hero<?php echo $pageImageHtml !== '' ? ' page-hero--with-media' : ''; ?>">
            <div class="page-hero__intro">
                <div class="page-hero__eyebrow"><?php echo esc_html(meridian_t('theme.page.eyebrow')); ?></div>
                <h1 class="page-hero__title"><?php echo $pageTitle; ?></h1>
                <?php if ($pageExcerpt !== ''): ?>
                <p class="page-hero__excerpt"><?php echo $pageExcerpt; ?></p>
                <?php endif; ?>

                <?php if ((int) ($page['id'] ?? 0) > 0): /* virtuelle Seiten (z. B. Feed-Übersicht) ohne Meta-Zeile */ ?>
                <div class="page-hero__meta">
                    <?php if ($pageUpdatedLabel !== ''): ?>
                    <span><strong><?php echo esc_html(meridian_t('theme.post.updated')); ?></strong> <?php echo htmlspecialchars($pageUpdatedLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php endif; ?>
                    <?php if ($pageUpdatedAgo !== ''): ?>
                    <span><?php echo htmlspecialchars($pageUpdatedAgo, ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($pageImageHtml !== ''): ?>
            <figure class="page-hero__media">
                <?php echo $pageImageHtml; ?>
            </figure>
            <?php endif; ?>
        </header>

        <div class="page-content-wrap page-content-wrap--detail">
            <article class="page-article page-article--detail">
                <div class="post-body page-content">
                    <?php echo $pageContent; // Kommt aus DB, bereits sanitiert ?>
                </div>
                <?php echo function_exists('cms_custom_fields_html') ? cms_custom_fields_html($page ?? []) : ''; // eigene Felder, escaped ?>
            </article>
        </div>
    </div>
</article>
