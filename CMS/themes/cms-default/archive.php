<?php
/**
 * Meridian CMS Default – Generisches Archiv Template
 *
 * Wird als Fallback verwendet, wenn kein spezifisches Archiv-Template
 * (category.php, tag.php, author.php) für den aktuellen Kontext existiert.
 *
 * Vom Router bereitgestellte Variablen:
 *   $posts        – array of stdObjects
 *   $total        – int
 *   $currentPage  – int
 *   $totalPages   – int
 *   $archiveTitle – string, Archiv-Bezeichnung
 *   $archiveType  – string, z.B. 'date', 'search', etc.
 *
 * @package CMSv2\Themes\CmsDefault
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$posts        = $posts        ?? [];
// Audit 4.3.6 (CORE-04): Titel, Auszug und Slug in der Sprache der Seite (unter /en aus title_en, excerpt_en, slug_en).
$posts = meridian_localize_post_rows(is_array($posts) ? array_values($posts) : []);
$total        = $total        ?? 0;
$currentPage  = $currentPage  ?? 1;
$totalPages   = $totalPages   ?? 1;
$archiveTitle = htmlspecialchars($archiveTitle ?? meridian_t('theme.archive.default_title'), ENT_QUOTES, 'UTF-8');
$archiveType  = $archiveType  ?? 'archive';

$showSidebar   = meridian_show_sidebar();
$recentSidebar = meridian_get_recent_posts(5);
$sidebarCats   = meridian_get_categories(8);
$tagCloud      = meridian_get_tags(20); // [name, slug, count] – Links über den Slug
?>

<!-- Archiv-Header -->
<div class="archive-header" style="background:var(--surface-tint);border-bottom:1px solid var(--rule);padding:2.5rem 0 2rem;">
    <div class="container" style="max-width:var(--max);margin:0 auto;padding:0 1.5rem;">
        <nav class="breadcrumb" aria-label="<?php echo esc_attr(meridian_t('theme.aria.breadcrumb')); ?>" style="font-size:.8rem;color:var(--ink-muted);margin-bottom:.75rem;">
            <a href="<?php echo htmlspecialchars(meridian_localized_url('/'), ENT_QUOTES, 'UTF-8'); ?>" style="color:var(--ink-muted);text-decoration:none;"><?php echo esc_html(meridian_t('theme.nav.home')); ?></a>
            <span style="margin:0 .4rem;">›</span>
            <a href="<?php echo htmlspecialchars(meridian_localized_url('/blog'), ENT_QUOTES, 'UTF-8'); ?>" style="color:var(--ink-muted);text-decoration:none;"><?php echo esc_html(meridian_t('theme.nav.blog')); ?></a>
            <span style="margin:0 .4rem;">›</span>
            <span style="color:var(--ink);"><?php echo $archiveTitle; ?></span>
        </nav>
        <h1 style="font-family:var(--font-serif);font-size:clamp(1.6rem,4vw,2.4rem);font-weight:700;margin:0 0 .5rem;color:var(--ink);"><?php echo $archiveTitle; ?></h1>
        <p style="font-size:.82rem;color:var(--ink-ghost);">
            <?php echo esc_html(meridian_t($total === 1 ? 'theme.archive.articles_one' : 'theme.archive.articles', ['{count}' => meridian_number($total)])); ?>
        </p>
    </div>
</div>

<!-- Inhalt -->
<div class="container" style="max-width:var(--max);margin:0 auto;padding:2rem 1.5rem;">
    <div class="page-wrap<?php echo $showSidebar ? ' page-wrap--sidebar' : ' page-wrap--no-sidebar'; ?>">

        <div class="content-main">
            <?php if (!empty($posts)): ?>

            <?php
            $listPosts = array_slice($posts, 0, 4);
            $gridPosts = array_slice($posts, 4);
            require __DIR__ . '/partials/blog-list-cards.php';
            if (!empty($gridPosts)) {
                require __DIR__ . '/partials/blog-grid-cards.php';
            }
            ?>

            <!-- Paginierung -->
            <?php if ($totalPages > 1): ?>
            <nav class="pagination" aria-label="<?php echo esc_html(meridian_t('theme.pagination.label')); ?>">
                <?php
                $baseUrl = meridian_localized_url('/blog');
                $qBase   = '?page=';
                if ($currentPage > 1): ?>
                <a class="pagination-item pagination-item--prev"
                   href="<?php echo $baseUrl . $qBase . ($currentPage - 1); ?>"
                   aria-label="<?php echo esc_html(meridian_t('theme.pagination.prev')); ?>">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg>
                </a>
                <?php endif;
                for ($p = max(1, $currentPage - 2); $p <= min($totalPages, $currentPage + 2); $p++): ?>
                <a class="pagination-item<?php echo $p === $currentPage ? ' pagination-item--active' : ''; ?>"
                   href="<?php echo $baseUrl . $qBase . $p; ?>"
                   <?php echo $p === $currentPage ? 'aria-current="page"' : ''; ?>><?php echo $p; ?></a>
                <?php endfor;
                if ($currentPage < $totalPages): ?>
                <a class="pagination-item pagination-item--next"
                   href="<?php echo $baseUrl . $qBase . ($currentPage + 1); ?>"
                   aria-label="<?php echo esc_html(meridian_t('theme.pagination.next')); ?>">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>
                </a>
                <?php endif; ?>
            </nav>
            <?php endif; ?>

            <?php else: ?>
            <div class="empty-state" style="text-align:center;padding:4rem 2rem;">
                <p style="font-size:3rem;margin:0;">📂</p>
                <h2 style="margin:.75rem 0 .5rem;"><?php echo esc_html(meridian_t('theme.list.none_found')); ?></h2>
                <p style="color:var(--ink-muted);"><?php echo str_replace('{archive}', '<strong>' . $archiveTitle . '</strong>', esc_html(meridian_t('theme.archive.none_in'))); ?></p>
                <a href="<?php echo htmlspecialchars(meridian_localized_url('/blog'), ENT_QUOTES, 'UTF-8'); ?>" class="btn-solid" style="display:inline-block;margin-top:1rem;"><?php echo esc_html(meridian_t('theme.list.all_articles')); ?></a>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($showSidebar): ?>
        <?php require __DIR__ . '/partials/sidebar.php'; ?>
        <?php endif; ?>

    </div>
</div>
