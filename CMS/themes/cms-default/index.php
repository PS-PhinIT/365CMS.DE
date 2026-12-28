<?php
/**
 * Meridian CMS Default – Index / Home Template
 *
 * Rückfallvorlage: ThemeManager::render() bindet header.php davor und footer.php danach ein (THEME-02, seit 1.2.0; bis 1.1.1
 * band die Vorlage beide selbst ein, die Seite hatte dadurch zwei Kopf- und Fußbereiche).
 *
 * @package CMSv2\Themes\CmsDefault
 */

if (!defined('ABSPATH')) {
    exit;
}

// Data fetching
$heroPost     = [];
$latestPosts  = [];
$featurePosts = []; // For card grid

// Example fetch logic (adjust to actual CMS API)
if (function_exists('meridian_get_posts')) {
    // 1. Hero: Sticky or latest
    $heroResults = meridian_get_posts(['limit' => 1, 'sticky' => true]); 
    if (empty($heroResults)) {
        $heroResults = meridian_get_posts(['limit' => 1]);
    }
    $heroPost = $heroResults[0] ?? null;

    // 2. Main List: Next 4 posts
    $offset = $heroPost ? 1 : 0;
    $latestPosts = meridian_get_posts(['limit' => 4, 'offset' => $offset]);

    // 3. Card Grid: Next 3 posts
    $offset += 4;
    $featurePosts = meridian_get_posts(['limit' => 3, 'offset' => $offset]);
}
?>

<div class="page-wrap">
    <div class="content-main">
        <h1 class="sr-only"><?php echo htmlspecialchars(defined('SITE_NAME') ? (string) SITE_NAME : '365CMS', ENT_QUOTES, 'UTF-8'); ?></h1>

        <!-- Featured Post -->
        <?php if ($heroPost): ?>
            <?php
            $hTitle   = htmlspecialchars($heroPost['title'] ?? '');
            $hLink    = isset($heroPost['slug']) ? htmlspecialchars(meridian_post_url($heroPost), ENT_QUOTES, 'UTF-8') : '#';
            $hExcerpt = htmlspecialchars($heroPost['excerpt'] ?? '');
            $hDate    = meridian_format_date((string) ($heroPost['published_at'] ?? $heroPost['created_at'] ?? ''));
            $hCat     = $heroPost['category_name'] ?? meridian_t('theme.list.default_category');
            $hAuthor  = $heroPost['author_name'] ?? meridian_t('theme.post.default_author');
            ?>
            <div class="hero-post">
                <div class="hero-image">
                    <div class="hero-image-icon">
                        <svg viewBox="0 0 24 24"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                    </div>
                    <div class="hero-cat-badge"><?php echo htmlspecialchars($hCat); ?></div>
                </div>
                <div class="hero-body">
                    <div class="post-cat"><?php echo htmlspecialchars($hCat); ?></div>
                    <h2><a href="<?php echo $hLink; ?>"><?php echo $hTitle; ?></a></h2>
                    <p class="excerpt"><?php echo $hExcerpt; ?></p>
                    <div class="post-meta">
                        <?php if (meridian_show_author()): ?>
                        <div class="meta-author">
                            <div class="avatar-xs"><?php echo htmlspecialchars(meridian_author_initials((string) $hAuthor), ENT_QUOTES, 'UTF-8'); ?></div>
                            <?php echo htmlspecialchars($hAuthor); ?>
                        </div>
                        <span class="meta-sep">·</span>
                        <?php endif; ?>
                        <time class="meta-date"<?php echo meridian_time_datetime_attribute((string) ($heroPost['published_at'] ?? $heroPost['created_at'] ?? '')); ?>><?php echo $hDate; ?></time>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Aktuelle Artikel -->
        <div class="section-label"><h3><?php echo esc_html(meridian_t('theme.list.current_articles')); ?></h3></div>

        <div class="article-list">
            <?php if (!empty($latestPosts)): ?>
                <?php foreach ($latestPosts as $post): 
                    $pTitle  = htmlspecialchars($post['title'] ?? '');
                    $pLink   = isset($post['slug']) ? htmlspecialchars(meridian_post_url($post), ENT_QUOTES, 'UTF-8') : '#';
                    $pExcerpt= htmlspecialchars($post['excerpt'] ?? '');
                    $pDate   = meridian_format_date((string) ($post['published_at'] ?? $post['created_at'] ?? ''));
                    $pCat    = $post['category_name'] ?? 'Blog';
                ?>
                <div class="article-row">
                    <div class="art-thumb">
                        <svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    </div>
                    <div class="art-body">
                        <div class="art-cat"><?php echo htmlspecialchars($pCat); ?></div>
                        <h3 class="art-title"><a href="<?php echo $pLink; ?>"><?php echo $pTitle; ?></a></h3>
                        <div class="art-excerpt"><?php echo $pExcerpt; ?></div>
                        <div class="art-meta">
                            <time<?php echo meridian_time_datetime_attribute((string) ($post['published_at'] ?? $post['created_at'] ?? '')); ?>><?php echo $pDate; ?></time>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="empty-state" style="padding:2rem 0; text-align:center;">
                    <p style="color:var(--ink-muted);"><?php echo esc_html(meridian_t('theme.list.no_more')); ?></p>
                </div>
            <?php endif; ?>
        </div>

        <!-- Feature Boxes (Static/Widget Area) -->
        <div class="section-label"><h3><?php echo esc_html(meridian_t('theme.list.focus')); ?></h3></div>
        <div class="feature-row">
            <div class="feature-box">
                <h3><?php echo esc_html(meridian_t('theme.feature.m365_title')); ?></h3>
                <p><?php echo esc_html(meridian_t('theme.feature.m365_text')); ?></p>
                <a href="<?php echo htmlspecialchars(meridian_archive_url('category', 'm365'), ENT_QUOTES, 'UTF-8'); ?>" class="feature-link"><?php echo esc_html(meridian_t('theme.feature.m365_link')); ?></a>
            </div>
            <div class="feature-box">
                <h3><?php echo esc_html(meridian_t('theme.feature.scripts_title')); ?></h3>
                <p><?php echo esc_html(meridian_t('theme.feature.scripts_text')); ?></p>
                <a href="https://github.com/phinit" target="_blank" rel="noopener" class="feature-link"><?php echo esc_html(meridian_t('theme.feature.scripts_link')); ?></a>
            </div>
        </div>

        <!-- Card Grid (More Articles) -->
        <?php if (!empty($featurePosts)): ?>
        <div class="section-label"><h3><?php echo esc_html(meridian_t('theme.list.more_articles')); ?></h3></div>
        <div class="card-grid">
            <?php foreach ($featurePosts as $post): 
                $cTitle = htmlspecialchars($post['title'] ?? '');
                $cLink  = isset($post['slug']) ? htmlspecialchars(meridian_post_url($post), ENT_QUOTES, 'UTF-8') : '#';
                $cExcerpt = htmlspecialchars($post['excerpt'] ?? '');
                $cDate  = meridian_format_date((string) ($post['published_at'] ?? $post['created_at'] ?? ''));
                $cCat   = $post['category_name'] ?? meridian_t('theme.post.related_fallback_category');
            ?>
            <div class="card">
                <div class="card-thumb" style="background:linear-gradient(135deg,#1a2a3a,#1a1a18);">
                    <svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>
                    <span class="card-cat"><?php echo htmlspecialchars($cCat); ?></span>
                </div>
                <div class="card-body">
                    <h4><a href="<?php echo $cLink; ?>"><?php echo $cTitle; ?></a></h4>
                    <p><?php echo $cExcerpt; ?></p>
                    <div class="card-footer">
                        <time<?php echo meridian_time_datetime_attribute((string) ($post['published_at'] ?? $post['created_at'] ?? '')); ?>><?php echo $cDate; ?></time>
                        <a href="<?php echo $cLink; ?>" class="read-link"><?php echo esc_html(meridian_t('theme.list.read')); ?></a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

    </div>

    <!-- Sidebar -->
    <aside class="sidebar" aria-label="<?php echo esc_attr(meridian_t('theme.aria.sidebar')); ?>">

        <!-- Newsletter Widget (THEME-20) -->
        <?php require __DIR__ . '/partials/newsletter.php'; ?>

        <!-- Categories Widget -->
        <div>
            <div class="widget-title"><?php echo esc_html(meridian_t('theme.nav.categories')); ?></div>
            <?php 
            $cats = function_exists('meridian_get_categories') ? meridian_get_categories(8) : [];
            foreach ($cats as $cat): 
            ?>
            <div class="cat-row">
                <a href="<?php echo htmlspecialchars(meridian_archive_url('category', (string) ($cat['slug'])), ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo htmlspecialchars($cat['name']); ?>
                </a>
                <span class="cat-count"><?php echo (int) ($cat['count'] ?? 0); ?></span>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Recent/Sticky Widget -->
        <div>
            <div class="widget-title"><?php echo esc_html(meridian_t('theme.widget.latest')); ?></div>
            <?php 
            // Reuse latest posts or fetch new small list
            $recentWidgetParams = ['limit' => 4];
            $recentWidget = function_exists('meridian_get_posts') ? meridian_get_posts($recentWidgetParams) : [];
            $i = 1;
            foreach ($recentWidget as $rp): ?>
            <div class="recent-item">
                <div class="recent-num"><?php echo str_pad((string)$i++, 2, '0', STR_PAD_LEFT); ?></div>
                <div class="recent-body">
                    <div class="rcat"><?php echo htmlspecialchars($rp['category_name'] ?? 'Blog'); ?></div>
                    <a href="<?php echo htmlspecialchars(meridian_post_url($rp), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string) ($rp['title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></a>
                    <time<?php echo meridian_time_datetime_attribute((string) ($rp['published_at'] ?? $rp['created_at'] ?? '')); ?>><?php echo meridian_format_date((string) ($rp['published_at'] ?? $rp['created_at'] ?? '')); ?></time>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Tags Widget -->
        <div>
            <div class="widget-title"><?php echo esc_html(meridian_t('theme.widget.tags')); ?></div>
            <div class="tag-cloud">
               <?php 
               $tags = function_exists('meridian_get_tags') ? meridian_get_tags(15) : [];
               foreach ($tags as $tag): ?>
               <a href="<?php echo htmlspecialchars(meridian_archive_url('tag', (string) ($tag['slug'])), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($tag['name']); ?></a>
               <?php endforeach; ?>
            </div>
        </div>

    </aside>
</div>
