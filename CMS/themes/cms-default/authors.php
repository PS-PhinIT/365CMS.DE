<?php
/**
 * Meridian CMS Default – Autorenübersicht (/authors, /autoren, /en/authors)
 *
 * Seit 1.2.0 (THEME-02): Der Router (`ThemeRouter::renderAuthorsIndex()`) rendert die Vorlage `authors` ohne Daten. Bis 1.1.1
 * fiel sie auf index.php zurück (doppelter Kopf- und Fußbereich, Startseiten-Inhalt statt Autorenliste). Gezeigt werden
 * Anzeigenamen (nie Login-Namen) und die Zahl der Beiträge; Profiltexte stehen auf /author/user-<id>, wo die
 * Profil-Sichtbarkeit geprüft wird.
 *
 * @package CMSv2\Themes\CmsDefault
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$authorsList = meridian_authors_index();
$authorsHome = meridian_localized_site_path('');
?>

<article class="page-detail authors-overview">
    <div class="breadcrumb-bar">
        <nav class="breadcrumb-inner" aria-label="<?php echo esc_attr(meridian_t('theme.aria.breadcrumb')); ?>">
            <a href="<?php echo htmlspecialchars($authorsHome, ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.nav.home')); ?></a>
            <span class="sep" aria-hidden="true">›</span>
            <span class="cur" aria-current="page"><?php echo esc_html(meridian_t('theme.authors.title')); ?></span>
        </nav>
    </div>

    <div class="page-detail-shell">
        <header class="page-hero">
            <div class="page-hero__intro">
                <h1 class="page-hero__title"><?php echo esc_html(meridian_t('theme.authors.title')); ?></h1>
                <p class="page-hero__excerpt"><?php echo esc_html(meridian_t('theme.authors.intro')); ?></p>
            </div>
        </header>

        <div class="page-content-wrap page-content-wrap--detail">
            <?php if ($authorsList === []): ?>
            <p><?php echo esc_html(meridian_t('theme.authors.none')); ?></p>
            <?php else: ?>
            <ul class="authors-index">
                <?php foreach ($authorsList as $authorItem): ?>
                <li class="authors-index__item">
                    <div class="avatar-sm" aria-hidden="true"><?php echo htmlspecialchars(meridian_author_initials($authorItem['name']), ENT_QUOTES, 'UTF-8'); ?></div>
                    <div>
                        <h2><a href="<?php echo htmlspecialchars($authorItem['url'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($authorItem['name'], ENT_QUOTES, 'UTF-8'); ?></a></h2>
                        <span class="authors-index__count"><?php echo esc_html(meridian_t($authorItem['count'] === 1 ? 'theme.archive.articles_one' : 'theme.archive.articles', ['{count}' => meridian_number($authorItem['count'])])); ?></span>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    </div>
</article>
