<?php
/**
 * Meridian CMS Default – Autoren-Archiv Template
 *
 * Vom Router bereitgestellte Variablen:
 *   $posts        – array of stdObjects (Beiträge des Autors)
 *   $total        – int
 *   $currentPage  – int
 *   $totalPages   – int
 *   $author       – array|stdObject|null (id, username, display_name, bio, avatar_url)
 *   $authorBioHtml – string (Profiltext als HTML, vor dem Kopf gerendert)
 *
 * @package CMSv2\Themes\CmsDefault
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$posts       = $posts       ?? [];
// Audit 4.3.6 (CORE-04): Titel, Auszug und Slug in der Sprache der Seite (unter /en aus title_en, excerpt_en, slug_en).
$posts = meridian_localize_post_rows(is_array($posts) ? array_values($posts) : []);
$total       = $total       ?? 0;
$currentPage = $currentPage ?? 1;
$totalPages  = $totalPages  ?? 1;

// Autor-Daten normalisieren
$a            = (array)($author ?? []);
// THEME-16: nie der Login-Name; den Anzeigenamen liefert der Core (ohne Anzeigenamen „Redaktion“).
$authorName   = htmlspecialchars(trim((string) ($a['display_name'] ?? '')) ?: meridian_t('theme.post.default_author'), ENT_QUOTES, 'UTF-8');
$authorBioRaw = (string)($a['bio'] ?? $a['description'] ?? '');
// Der Router rendert den Profiltext vor dem Kopf ($authorBioHtml, PERF-25); ältere Aufrufer ohne diese Variable rendern hier.
$authorBio    = isset($authorBioHtml) && is_string($authorBioHtml)
    ? $authorBioHtml
    : ($authorBioRaw !== '' ? \CMS\Services\EditorService::getInstance()->renderContent($authorBioRaw) : '');
$authorAvatar = $a['avatar_url'] ?? '';
$authorSlug   = $a['slug'] ?? $a['username'] ?? '';
$authorInitials = meridian_author_initials($authorName);

$showSidebar   = meridian_show_sidebar();
$recentSidebar = meridian_get_recent_posts(5);
$sidebarCats   = meridian_get_categories(8);
$tagCloud      = meridian_get_tags(20); // [name, slug, count] – Links über den Slug
?>

<!-- Autoren-Header -->
<div class="archive-header author-header" style="background:var(--surface-tint);border-bottom:1px solid var(--rule);padding:2.5rem 0 2rem;">
    <div class="container" style="max-width:var(--max);margin:0 auto;padding:0 1.5rem;">
        <nav class="breadcrumb" aria-label="<?php echo esc_attr(meridian_t('theme.aria.breadcrumb')); ?>" style="font-size:.8rem;color:var(--ink-muted);margin-bottom:1.25rem;">
            <a href="<?php echo htmlspecialchars(meridian_localized_url('/'), ENT_QUOTES, 'UTF-8'); ?>" style="color:var(--ink-muted);text-decoration:none;"><?php echo esc_html(meridian_t('theme.nav.home')); ?></a>
            <span style="margin:0 .4rem;">›</span>
            <a href="<?php echo htmlspecialchars(meridian_localized_url('/blog'), ENT_QUOTES, 'UTF-8'); ?>" style="color:var(--ink-muted);text-decoration:none;"><?php echo esc_html(meridian_t('theme.nav.blog')); ?></a>
            <span style="margin:0 .4rem;">›</span>
            <span style="color:var(--ink);"><?php echo esc_html(meridian_t('theme.author.label')); ?></span>
        </nav>
        <div style="display:flex;align-items:center;gap:1.25rem;flex-wrap:wrap;">
            <!-- Avatar -->
            <?php if ($authorAvatar): ?>
            <img src="<?php echo htmlspecialchars($authorAvatar, ENT_QUOTES, 'UTF-8'); ?>"
                 alt="<?php echo $authorName; ?>"
                 style="width:64px;height:64px;border-radius:50%;object-fit:cover;border:2px solid var(--rule);">
            <?php else: ?>
            <div style="width:64px;height:64px;border-radius:50%;background:var(--accent-dark, #a06b18);color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.3rem;font-weight:700;flex-shrink:0;">
                <?php echo $authorInitials; ?>
            </div>
            <?php endif; ?>
            <!-- Info -->
            <div>
                <p style="font-size:.72rem;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:var(--accent-text, var(--accent));margin:0 0 .25rem;"><?php echo esc_html(meridian_t('theme.author.label')); ?></p>
                <h1 style="font-family:var(--font-serif);font-size:clamp(1.4rem,3.5vw,2rem);font-weight:700;margin:0 0 .3rem;color:var(--ink);"><?php echo $authorName; ?></h1>
                <?php if ($authorBio !== ''): ?>
                <div class="author-bio editorjs-content" style="font-size:.9rem;color:var(--ink-muted);margin:.25rem 0 0;">
                    <?php echo $authorBio; ?>
                </div>
                <?php endif; ?>
                <p style="font-size:.8rem;color:var(--ink-ghost);margin:.35rem 0 0;">
                    <?php echo esc_html(meridian_t($total === 1 ? 'theme.author.published_one' : 'theme.author.published', ['{count}' => meridian_number($total)])); ?>
                </p>
            </div>
        </div>
    </div>
</div>

<!-- Beiträge des Autors -->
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
                $baseUrl = meridian_localized_url('/author/' . urlencode((string) $authorSlug));
                if ($currentPage > 1): ?>
                <a class="pagination-item pagination-item--prev"
                   href="<?php echo $baseUrl . '?page=' . ($currentPage - 1); ?>"
                   aria-label="<?php echo esc_html(meridian_t('theme.pagination.prev')); ?>">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg>
                </a>
                <?php endif;
                for ($p = max(1, $currentPage - 2); $p <= min($totalPages, $currentPage + 2); $p++): ?>
                <a class="pagination-item<?php echo $p === $currentPage ? ' pagination-item--active' : ''; ?>"
                   href="<?php echo $baseUrl . '?page=' . $p; ?>"
                   <?php echo $p === $currentPage ? 'aria-current="page"' : ''; ?>><?php echo $p; ?></a>
                <?php endfor;
                if ($currentPage < $totalPages): ?>
                <a class="pagination-item pagination-item--next"
                   href="<?php echo $baseUrl . '?page=' . ($currentPage + 1); ?>"
                   aria-label="<?php echo esc_html(meridian_t('theme.pagination.next')); ?>">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>
                </a>
                <?php endif; ?>
            </nav>
            <?php endif; ?>

            <?php else: ?>
            <div class="empty-state" style="text-align:center;padding:4rem 2rem;">
                <p style="font-size:3rem;margin:0;">✍️</p>
                <h2 style="margin:.75rem 0 .5rem;"><?php echo esc_html(meridian_t('theme.author.none_title')); ?></h2>
                <p style="color:var(--ink-muted);"><?php echo str_replace('{name}', '<strong>' . $authorName . '</strong>', esc_html(meridian_t('theme.author.none_text'))); ?></p>
                <a href="<?php echo htmlspecialchars(meridian_localized_url('/blog'), ENT_QUOTES, 'UTF-8'); ?>" class="btn-solid" style="display:inline-block;margin-top:1rem;"><?php echo esc_html(meridian_t('theme.list.all_articles')); ?></a>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($showSidebar): ?>
        <?php require __DIR__ . '/partials/sidebar.php'; ?>
        <?php endif; ?>

    </div>
</div>
