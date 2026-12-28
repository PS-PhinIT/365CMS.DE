<?php
/**
 * Meridian CMS Default – HTML-Sitemap (/sitemap, /en/sitemap)
 *
 * Seit 1.2.0 (THEME-02): Der Router (`ThemeRouter::renderHtmlSitemap()`) rendert die Vorlage `sitemap` ohne Daten. Bis 1.1.1
 * gab es keine eigene Datei; der Rückfall index.php band header.php und footer.php selbst noch einmal ein (zwei Kopf- und
 * Fußbereiche, doppelte IDs, kein h1). header.php und footer.php bindet ThemeManager::render() ein.
 *
 * @package CMSv2\Themes\CmsDefault
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$smPages = meridian_html_sitemap_pages();
$smCategories = meridian_get_categories();
$smTags = meridian_get_tags(100);
$smPosts = meridian_html_sitemap_posts(100);
$smHome = meridian_localized_site_path('');
?>

<article class="page-detail html-sitemap">
    <div class="breadcrumb-bar">
        <nav class="breadcrumb-inner" aria-label="<?php echo esc_attr(meridian_t('theme.aria.breadcrumb')); ?>">
            <a href="<?php echo htmlspecialchars($smHome, ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.nav.home')); ?></a>
            <span class="sep" aria-hidden="true">›</span>
            <span class="cur" aria-current="page"><?php echo esc_html(meridian_t('theme.sitemap.title')); ?></span>
        </nav>
    </div>

    <div class="page-detail-shell">
        <header class="page-hero">
            <div class="page-hero__intro">
                <h1 class="page-hero__title"><?php echo esc_html(meridian_t('theme.sitemap.title')); ?></h1>
                <p class="page-hero__excerpt"><?php echo esc_html(meridian_t('theme.sitemap.intro')); ?></p>
            </div>
        </header>

        <div class="page-content-wrap page-content-wrap--detail">
            <section class="html-sitemap__section" aria-labelledby="html-sitemap-pages">
                <h2 id="html-sitemap-pages"><?php echo esc_html(meridian_t('theme.sitemap.pages')); ?></h2>
                <ul class="html-sitemap__list">
                    <li><a href="<?php echo htmlspecialchars($smHome, ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.nav.home')); ?></a></li>
                    <li><a href="<?php echo htmlspecialchars(meridian_localized_site_path('blog'), ENT_QUOTES, 'UTF-8'); ?>">Blog</a></li>
                    <li><a href="<?php echo htmlspecialchars(meridian_localized_site_path('authors'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.authors.title')); ?></a></li>
                    <?php foreach ($smPages as $smPage): ?>
                    <li><a href="<?php echo htmlspecialchars($smPage['url'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($smPage['title'], ENT_QUOTES, 'UTF-8'); ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </section>

            <?php if ($smCategories !== []): ?>
            <section class="html-sitemap__section" aria-labelledby="html-sitemap-categories">
                <h2 id="html-sitemap-categories"><?php echo esc_html(meridian_t('theme.nav.categories')); ?></h2>
                <ul class="html-sitemap__list">
                    <?php foreach ($smCategories as $smCategory): $smCategorySlug = trim((string) ($smCategory['slug'] ?? '')); if ($smCategorySlug === '') { continue; } ?>
                    <li><a href="<?php echo htmlspecialchars(meridian_archive_url('category', $smCategorySlug), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string) ($smCategory['name'] ?? $smCategorySlug), ENT_QUOTES, 'UTF-8'); ?></a><span class="html-sitemap__meta">(<?php echo esc_html(meridian_number((int) ($smCategory['count'] ?? 0))); ?>)</span></li>
                    <?php endforeach; ?>
                </ul>
            </section>
            <?php endif; ?>

            <?php if ($smTags !== []): ?>
            <section class="html-sitemap__section" aria-labelledby="html-sitemap-tags">
                <h2 id="html-sitemap-tags"><?php echo esc_html(meridian_t('theme.widget.tags')); ?></h2>
                <ul class="html-sitemap__list">
                    <?php foreach ($smTags as $smTag): if (($smTag['slug'] ?? '') === '') { continue; } ?>
                    <li><a href="<?php echo htmlspecialchars(meridian_archive_url('tag', (string) $smTag['slug']), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string) $smTag['name'], ENT_QUOTES, 'UTF-8'); ?></a><span class="html-sitemap__meta">(<?php echo esc_html(meridian_number((int) ($smTag['count'] ?? 0))); ?>)</span></li>
                    <?php endforeach; ?>
                </ul>
            </section>
            <?php endif; ?>

            <?php if ($smPosts !== []): ?>
            <section class="html-sitemap__section" aria-labelledby="html-sitemap-posts">
                <h2 id="html-sitemap-posts"><?php echo esc_html(meridian_t('theme.sitemap.recent_posts')); ?></h2>
                <ul class="html-sitemap__list">
                    <?php foreach ($smPosts as $smPost): ?>
                    <li><a href="<?php echo htmlspecialchars($smPost['url'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($smPost['title'], ENT_QUOTES, 'UTF-8'); ?></a><?php if ($smPost['date'] !== ''): ?><time class="html-sitemap__meta"<?php echo meridian_time_datetime_attribute($smPost['date']); ?>><?php echo esc_html(meridian_format_date($smPost['date'])); ?></time><?php endif; ?></li>
                    <?php endforeach; ?>
                </ul>
                <p><a href="<?php echo htmlspecialchars(meridian_localized_site_path('blog'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.sitemap.all_posts')); ?></a></p>
            </section>
            <?php endif; ?>
        </div>
    </div>
</article>
