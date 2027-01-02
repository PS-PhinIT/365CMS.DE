<?php
/**
 * Meridian CMS Default – Single Post Template
 *
 * @package CMSv2\Themes\CmsDefault
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (empty($post)) {
    // THEME-28: Fehlende Beiträge beantwortet der Router (ThemeRouter: 404 bzw. 410) vor dem Rendern. Hier ist header.php
    // schon ausgegeben; ein header('Location: …') wirkte nicht mehr und exit brach die Seite ohne Fuß ab.
    if (!headers_sent()) {
        http_response_code(404);
    }
    echo '<div class="page-wrap page-wrap--full"><div class="content-main"><h1>' . esc_html(meridian_t('theme.404.title')) . '</h1><p>' . esc_html(meridian_t('theme.404.text')) . '</p></div></div>';
    return;
}

// Prepare variables
$pTitleRaw = trim((string) ($post->title ?? ''));
$pTitle = htmlspecialchars($pTitleRaw, ENT_QUOTES, 'UTF-8');
$pLink = meridian_post_url($post);
$pContent = (string) ($post->content ?? '');
$pExcerptRaw = trim((string) ($post->excerpt ?? ''));
$pExcerpt = $pExcerptRaw !== '' ? htmlspecialchars($pExcerptRaw, ENT_QUOTES, 'UTF-8') : '';
$pPublishedAt = (string) ($post->published_at ?? $post->created_at ?? '');
$pDate = $pPublishedAt !== '' ? meridian_format_date($pPublishedAt, false) : '';
$pDateAgo = $pPublishedAt !== '' ? time_ago($pPublishedAt, meridian_current_request_locale()) : '';
$pContentUpdatedAt = trim((string) ($post->content_updated_at ?? ''));
$pUpdatedDate = $pContentUpdatedAt !== '' ? meridian_format_date($pContentUpdatedAt, false) : '';
$pAuthor = trim((string) ($post->author_name ?? meridian_t('theme.post.default_author')));
$pAuthIni = meridian_author_initials($pAuthor);
// Audit 4.3.6 (THEME-06): Ohne Kategorie kein Link auf ein festes /kategorie/blog (404); Breadcrumb-Glied und Badge entfallen.
$pCatSlug = trim((string) ($post->category_slug ?? ''));
$pCatName = trim((string) ($post->category_name ?? ''));
$pHasCategory = $pCatSlug !== '' && $pCatName !== '';
$pCat = $pHasCategory ? $pCatName : meridian_t('theme.nav.blog');
$pReadMinutes = !empty($post->read_time) ? max(1, (int) $post->read_time) : meridian_reading_time($pContent);
$pRead = meridian_t('theme.post.reading_time', ['{minutes}' => $pReadMinutes]);
// Gesperrter Text: Der Hinweis zum Zugang hat keine Lesezeit.
$pShowRead = (bool) meridian_setting('blog', 'show_reading_time', true) && ($post->access_state ?? 'full') === 'full';
$pTags = $post->tags ?? [];
// THEME-15: Titelbild mit Breiten-srcset aus erzeugten Größen, Alternativtext aus der Mediathek statt Beitragstitel.
$pFeaturedImageHtml = meridian_hero_picture((string) ($post->featured_image ?? ''), '(max-width: 1180px) 100vw, 1140px', 1600, 900);
$pViews = max(0, (int) ($post->views ?? 0));
// Audit 4.3.6 (PERF-23): Mit Beitragsbild als Hero (fetchpriority="high") laden die Inhaltsbilder lazy, statt mit dem Hero
// um die Bandbreite zu konkurrieren. Ohne Beitragsbild bleibt das erste Inhaltsbild eager (perf_lazy_loading_eager_images).
if ($pFeaturedImageHtml !== '' && class_exists('\CMS\Services\EditorJsRenderer')) {
  $pContent = \CMS\Services\EditorJsRenderer::withoutEagerImages($pContent);
}

if (is_string($pTags)) {
  $pTags = meridian_post_tags($pTags);
} elseif (is_array($pTags)) {
  $pTags = array_values(array_filter(array_map(static fn(mixed $tag): string => trim((string) $tag), $pTags)));
} else {
  $pTags = [];
}

$showRelated  = (bool) meridian_setting('blog', 'show_related_posts', true);
$showComments = (bool) meridian_setting('blog', 'show_comments', true) && ($post->access_state ?? 'full') === 'full'; // Zugriffsregeln: wie CommentService
$showViews    = (bool) meridian_setting('blog', 'show_views', false);
$showAuthor   = meridian_show_author();

// THEME-21: Autorentext aus dem öffentlichen Profil (wie author.php), nicht der erfundene Sammeltext bis 1.1.1. Die
// Profil-Sichtbarkeit gilt: Gäste sehen nur öffentliche Profile, die Bio nur, wenn sie im Profil freigegeben ist. Trägt der
// Beitrag einen eigenen Autorennamen (author_display_name), gehört das Profil nicht zu diesem Namen: dann keine Bio.
$pAuthorBioHtml = '';
$pAuthorProfileUrl = '';
$pAuthorId = (int) ($post->author_id ?? 0);
if ($showAuthor && $pAuthorId > 0 && trim((string) ($post->author_display_name ?? '')) === '' && class_exists('\CMS\Services\MemberService')) {
  try {
    $pAuthorProfile = \CMS\Services\MemberService::getInstance()->getPublicAuthorProfile('user-' . $pAuthorId, meridian_is_logged_in());
  } catch (\Throwable) {
    $pAuthorProfile = null;
  }
  if (is_array($pAuthorProfile)) {
    $pAuthorBioRaw = trim((string) ($pAuthorProfile['bio'] ?? ''));
    $pAuthorBioHtml = $pAuthorBioRaw !== '' ? \CMS\Services\EditorService::getInstance()->renderContent($pAuthorBioRaw) : '';
    $pAuthorProfilePath = (string) ($pAuthorProfile['profile_url'] ?? '');
    if ($pAuthorProfilePath !== '' && str_starts_with($pAuthorProfilePath, '/')) {
      $pAuthorProfileUrl = meridian_localized_url($pAuthorProfilePath);
    }
  }
}
$postAllowsComments = (int) ($post->allow_comments ?? 1) === 1
  && (!class_exists('\CMS\Services\CommentService') || \CMS\Services\CommentService::getInstance()->areCommentsEnabledGlobally());
$currentUser = class_exists('\CMS\Auth') ? \CMS\Auth::getCurrentUser() : null;
$isLoggedInCommentAuthor = isset($currentUser->id) && (int) ($currentUser->id ?? 0) > 0;

$commentFormState = null;
if (isset($_SESSION['comment_form_state']) && is_array($_SESSION['comment_form_state'])) {
  $candidateCommentState = $_SESSION['comment_form_state'][(int) ($post->id ?? 0)] ?? null;
  if (is_array($candidateCommentState)) {
    $commentFormState = $candidateCommentState;
  }
  unset($_SESSION['comment_form_state'][(int) ($post->id ?? 0)]);
}

$commentFormValues = [
  'author' => '',
  'email' => '',
  'comment' => '',
  'comment_anonymous' => false,
];

if ($isLoggedInCommentAuthor) {
  $resolvedCommentAuthorName = trim((string) ($currentUser->display_name ?? $currentUser->username ?? ''));
  if ($resolvedCommentAuthorName === '') {
    $resolvedCommentAuthorName = trim((string) ($currentUser->username ?? ''));
  }

  $commentFormValues['author'] = $resolvedCommentAuthorName;
  $commentFormValues['email'] = trim((string) ($currentUser->email ?? ''));
}

if (is_array($commentFormState['values'] ?? null)) {
  $commentFormValues['author'] = trim((string) ($commentFormState['values']['author'] ?? $commentFormValues['author']));
  $commentFormValues['email'] = trim((string) ($commentFormState['values']['email'] ?? $commentFormValues['email']));
  $commentFormValues['comment'] = trim((string) ($commentFormState['values']['comment'] ?? ''));
  $commentFormValues['comment_anonymous'] = !empty($commentFormState['values']['comment_anonymous']);
}

// Audit 4.3.6 (PERF-07): Kommentare seitenweise (?cpage=N, CommentService::COMMENTS_PER_PAGE je Seite), Gesamtzahl separat.
$commentPageRequest = isset($_GET['cpage']) && is_scalar($_GET['cpage']) ? max(1, (int) $_GET['cpage']) : 1;
// ?comment=<id> (ohne ?cpage): die Seite, auf der der Kommentar steht, damit #comment-<id> auch hinter Seite 1 trifft.
if ($showComments && !isset($_GET['cpage']) && isset($_GET['comment']) && is_scalar($_GET['comment']) && (int) $_GET['comment'] > 0 && class_exists('\CMS\Services\CommentService')) {
  $commentPageRequest = max(1, \CMS\Services\CommentService::getInstance()->pageForComment((int) ($post->id ?? 0), (int) $_GET['comment']));
}
$commentPageData = ($showComments && class_exists('\CMS\Services\CommentService'))
  ? \CMS\Services\CommentService::getInstance()->getApprovedPageForPost((int) ($post->id ?? 0), $commentPageRequest)
  : ['comments' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'per_page' => 50];
$approvedComments = $commentPageData['comments'];
$approvedCommentCount = (int) $commentPageData['total'];
$commentPageUrl = static function (int $page) use ($pLink): string {
  $url = (string) preg_replace('/#.*$/', '', $pLink);
  if ($page > 1) {
    $url .= (str_contains($url, '?') ? '&' : '?') . 'cpage=' . $page;
  }

  return $url . '#comments';
};
$shouldRenderCommentsSection = $showComments && ($postAllowsComments || $approvedCommentCount > 0);

// Verwandte Posts: korrekte Signatur (categoryId, excludeId, limit)
$relatedPosts = ($showRelated && function_exists('meridian_get_related_posts'))
    ? meridian_get_related_posts((int)($post->category_id ?? 0), (int)($post->id ?? 0), 3)
    : [];
?>

<article class="post-detail">

  <div class="breadcrumb-bar">
    <nav class="breadcrumb-inner" aria-label="<?php echo esc_attr(meridian_t('theme.aria.breadcrumb')); ?>">
      <a href="<?php echo htmlspecialchars(meridian_localized_url('/'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.nav.home')); ?></a><span class="sep">›</span>
      <a href="<?php echo htmlspecialchars(meridian_localized_url('/blog'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.nav.blog')); ?></a><span class="sep">›</span>
      <?php if ($pHasCategory): ?>
      <a href="<?php echo htmlspecialchars(meridian_archive_url('category', $pCatSlug), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($pCat, ENT_QUOTES, 'UTF-8'); ?></a><span class="sep">›</span>
      <?php endif; ?>
      <span class="cur"><?php echo $pTitle; ?></span>
    </nav>
  </div>

  <div class="post-detail-shell">
    <header class="post-hero">
      <div class="post-hero__intro">
        <div class="post-hero__eyebrow">
          <?php echo meridian_post_sponsored_badge($post, 'single'); ?><?php if ($pHasCategory): ?><a href="<?php echo htmlspecialchars(meridian_archive_url('category', $pCatSlug), ENT_QUOTES, 'UTF-8'); ?>" class="post-hero__category"><?php echo htmlspecialchars($pCat, ENT_QUOTES, 'UTF-8'); ?></a><?php endif; ?>
          <?php if ($pShowRead): ?>
          <span class="post-hero__sep">•</span>
          <span class="post-hero__reading"><?php echo htmlspecialchars($pRead, ENT_QUOTES, 'UTF-8'); ?></span>
          <?php endif; ?>
        </div>

        <h1 class="post-hero__title"><?php echo $pTitle; ?></h1>

        <?php if ($pExcerpt !== ''): ?>
        <p class="post-hero__excerpt"><?php echo $pExcerpt; ?></p>
        <?php endif; ?>

        <div class="post-hero__meta">
          <?php if ($showAuthor): ?>
          <div class="author-chip">
            <div class="avatar-sm"><?php echo htmlspecialchars($pAuthIni, ENT_QUOTES, 'UTF-8'); ?></div>
            <div>
              <div class="name"><?php echo htmlspecialchars($pAuthor, ENT_QUOTES, 'UTF-8'); ?></div>
              <div class="role"><?php echo esc_html(meridian_t('theme.post.author_role')); ?></div>
            </div>
          </div>
          <?php endif; ?>

          <div class="post-hero__meta-list">
            <?php if ($pDate !== ''): ?>
            <span><strong><?php echo esc_html(meridian_t('theme.post.published')); ?></strong> <?php echo htmlspecialchars($pDate, ENT_QUOTES, 'UTF-8'); ?></span>
            <?php endif; ?>
            <?php if ($pDateAgo !== ''): ?>
            <span><?php echo htmlspecialchars($pDateAgo, ENT_QUOTES, 'UTF-8'); ?></span>
            <?php endif; ?>
            <?php if ($pUpdatedDate !== ''): ?>
            <span><strong><?php echo esc_html(meridian_t('theme.post.updated')); ?></strong> <?php echo htmlspecialchars($pUpdatedDate, ENT_QUOTES, 'UTF-8'); ?></span>
            <?php endif; ?>
            <?php if ($showViews && $pViews > 0): ?>
            <span><?php echo esc_html(meridian_t('theme.post.views', ['{count}' => meridian_number($pViews)])); ?></span>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <aside class="post-stat-card" aria-label="<?php echo esc_attr(meridian_t('theme.post.details_aria')); ?>">
        <div class="post-stat-card__item">
          <span class="post-stat-card__label"><?php echo esc_html(meridian_t('theme.post.category')); ?></span>
          <span class="post-stat-card__value"><?php echo htmlspecialchars($pCat, ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
        <?php if ($pShowRead): ?>
        <div class="post-stat-card__item">
          <span class="post-stat-card__label"><?php echo esc_html(meridian_t('theme.post.reading_label')); ?></span>
          <span class="post-stat-card__value"><?php echo htmlspecialchars($pRead, ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
        <?php endif; ?>
        <?php if ($pDate !== ''): ?>
        <div class="post-stat-card__item">
          <span class="post-stat-card__label"><?php echo esc_html(meridian_t('theme.post.as_of')); ?></span>
          <span class="post-stat-card__value"><?php echo htmlspecialchars($pDate, ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
        <?php endif; ?>
      </aside>
    </header>

    <?php if ($pFeaturedImageHtml !== ''): ?>
    <figure class="post-featured-figure">
      <?php echo $pFeaturedImageHtml; ?>
    </figure>
    <?php endif; ?>

    <?php // Release-Prüfung 4.1.0 (PERF, cwv:2): data-photoswipe, damit die für Beiträge geladene Lightbox den Inhalt auch findet. ?>
    <?php echo meridian_post_sponsored_badge($post, 'notice'); ?><div class="post-body post-body--detail" data-photoswipe>
      <?php echo $pContent; // Content is trusted ?>
    </div>
    <?php echo function_exists('cms_custom_fields_html') ? cms_custom_fields_html($post ?? []) : ''; // eigene Felder, escaped ?>

    <?php if (!empty($pTags)): ?>
    <div class="post-footer-bar post-footer-bar--detail">
      <span class="pf-label"><?php echo esc_html(meridian_t('theme.post.tags')); ?></span>
      <div class="pf-tags">
        <?php foreach ((is_array($post->tag_items ?? null) && $post->tag_items !== [] ? $post->tag_items : $pTags) as $tag): $tagLink = meridian_tag_link_data($tag); if ($tagLink['name'] === '') { continue; } ?>
        <a href="<?php echo htmlspecialchars(meridian_archive_url('tag', $tagLink['slug']), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($tagLink['name'], ENT_QUOTES, 'UTF-8'); ?></a>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($showAuthor): ?>
    <div class="author-box-wrap">
      <div class="author-box author-box--elevated">
        <div class="author-avatar-lg"><?php echo htmlspecialchars($pAuthIni, ENT_QUOTES, 'UTF-8'); ?></div>
        <div class="author-box-info">
          <div class="label"><?php echo esc_html(meridian_t('theme.post.about_author')); ?></div>
          <h2><?php echo htmlspecialchars($pAuthor, ENT_QUOTES, 'UTF-8'); ?></h2>
          <?php if ($pAuthorBioHtml !== ''): ?>
          <div class="author-box-bio"><?php echo $pAuthorBioHtml; // EditorService::renderContent() sanitisiert ?></div>
          <?php endif; ?>
          <?php if ($pAuthorProfileUrl !== ''): ?>
          <p class="author-box-link"><a href="<?php echo htmlspecialchars($pAuthorProfileUrl, ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.post.author_profile')); ?></a></p>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($showRelated && !empty($relatedPosts)): ?>
    <section class="related-section" aria-labelledby="related-posts-heading">
      <div class="section-label"><h2 id="related-posts-heading"><?php echo esc_html(meridian_t('theme.post.related')); ?></h2></div>
      <div class="related-grid">
        <?php foreach ($relatedPosts as $rp): $rp = (array) $rp;
            $rTitleRaw = trim((string) ($rp['title'] ?? ''));
            $rTitle = htmlspecialchars($rTitleRaw, ENT_QUOTES, 'UTF-8');
            $rLink = meridian_post_url($rp);
            $rCat = trim((string) ($rp['category_name'] ?? meridian_t('theme.post.related_fallback_category')));
            $rDate = !empty($rp['published_at'] ?? $rp['created_at'] ?? '')
                ? meridian_format_date((string) ($rp['published_at'] ?? $rp['created_at']), true)
                : '';
            $rExcerptRaw = trim((string) ($rp['excerpt'] ?? ''));
            $rExcerpt = $rExcerptRaw !== ''
                ? htmlspecialchars($rExcerptRaw, ENT_QUOTES, 'UTF-8')
                : esc_html(meridian_t('theme.post.related_more'));
            $rImageRef = (string) ($rp['featured_image'] ?? '');
            // Release-Prüfung 4.1.0 (PERF, cwv:8): Breiten-srcset aus vorhandenen Bildgrößen, sonst wie bisher.
            $rPicture = function_exists('meridian_get_responsive_picture_sources')
                ? meridian_get_responsive_picture_sources($rImageRef, null, 720, 405)
                : ['url' => '', 'avif_url' => '', 'webp_url' => '', 'width' => 720, 'height' => 405];
            $rImageDimensions = function_exists('meridian_image_dimension_attributes')
                ? meridian_image_dimension_attributes($rImageRef, 720, 405)
                : 'width="720" height="405"';
        ?>
        <article class="related-card related-card--detailed<?php echo meridian_post_sponsored_class($rp); ?>">
          <?php if ($rPicture['url'] !== ''): ?>
          <a href="<?php echo htmlspecialchars($rLink, ENT_QUOTES, 'UTF-8'); ?>" class="related-card__media">
            <picture>
              <?php if (($rPicture['avif_url'] ?? '') !== '' && meridian_picture_source_attributes($rPicture, 'avif', '(max-width: 520px) calc(100vw - 2rem), (max-width: 720px) 50vw, 300px') !== ''): ?>
              <source<?php echo meridian_picture_source_attributes($rPicture, 'avif', '(max-width: 520px) calc(100vw - 2rem), (max-width: 720px) 50vw, 300px'); ?> type="image/avif">
              <?php endif; ?>
              <?php if ($rPicture['webp_url'] !== '' && meridian_picture_source_attributes($rPicture, 'webp', '(max-width: 520px) calc(100vw - 2rem), (max-width: 720px) 50vw, 300px') !== ''): ?>
              <source<?php echo meridian_picture_source_attributes($rPicture, 'webp', '(max-width: 520px) calc(100vw - 2rem), (max-width: 720px) 50vw, 300px'); ?> type="image/webp">
              <?php endif; ?>
              <img src="<?php echo htmlspecialchars($rPicture['url'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo function_exists('meridian_picture_img_srcset_attributes') ? meridian_picture_img_srcset_attributes($rPicture, '(max-width: 520px) calc(100vw - 2rem), (max-width: 720px) 50vw, 300px') : ''; ?>
                   alt="<?php echo $rTitle; ?>"
                   <?php echo function_exists('meridian_image_loading_attributes') ? meridian_image_loading_attributes(false) : 'loading="lazy" decoding="async"'; ?>
                   <?php echo $rImageDimensions; ?>>
            </picture>
          </a>
          <?php else: ?>
          <a href="<?php echo htmlspecialchars($rLink, ENT_QUOTES, 'UTF-8'); ?>" class="related-card__media related-card__media--placeholder" aria-hidden="true" tabindex="-1">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
          </a>
          <?php endif; ?>
          <div class="rc-body">
            <div class="rc-cat"><?php echo htmlspecialchars($rCat, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php echo meridian_access_badge($rp), meridian_post_sponsored_badge($rp, 'compact'); ?><div class="rc-title"><a href="<?php echo htmlspecialchars($rLink, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $rTitle; ?></a></div>
            <p class="rc-excerpt"><?php echo $rExcerpt; ?></p>
            <?php if ($rDate !== ''): ?><div class="rc-meta"><?php echo htmlspecialchars($rDate, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($shouldRenderCommentsSection): ?>
    <section id="comments" class="comments-section" aria-labelledby="comments-heading">
      <div class="section-label"><h2 id="comments-heading"><?php echo esc_html(meridian_t('theme.comments.title')); ?><?php echo $approvedCommentCount > 0 ? ' (' . $approvedCommentCount . ')' : ''; ?></h2></div>

      <?php if ($approvedCommentCount > 0): ?>
      <div class="comment-thread" aria-label="<?php echo esc_attr(meridian_t('theme.comments.thread_aria')); ?>">
        <?php foreach ($approvedComments as $comment): ?>
          <?php
            $commentAuthor = trim((string) ($comment->author ?? meridian_t('theme.comments.guest')));
            $commentDateRaw = (string) ($comment->post_date ?? '');
            $commentDate = $commentDateRaw !== '' ? meridian_format_date($commentDateRaw, false) : '';
            $commentDateIso = $commentDateRaw !== '' ? date(DATE_ATOM, strtotime($commentDateRaw) ?: time()) : '';
            $commentText = nl2br(htmlspecialchars(\CMS\Services\CommentService::plainText((string) ($comment->content ?? '')), ENT_QUOTES, 'UTF-8'));
            $commentInitials = meridian_author_initials($commentAuthor !== '' ? $commentAuthor : meridian_t('theme.comments.guest'));
            $commentIsAnonymous = !empty($comment->is_anonymous);
          ?>
          <article class="comment-item" id="comment-<?php echo (int) ($comment->id ?? 0); ?>">
            <div class="comment-av"><?php echo htmlspecialchars($commentInitials, ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="comment-body">
              <div class="comment-meta-row">
                <span class="comment-name"><?php echo htmlspecialchars($commentAuthor !== '' ? $commentAuthor : meridian_t('theme.comments.guest'), ENT_QUOTES, 'UTF-8'); ?></span>
                <?php if ($commentIsAnonymous): ?>
                <span class="comment-author-tag"><?php echo esc_html(meridian_t('theme.comments.anonymous')); ?></span>
                <?php endif; ?>
                <?php if ($commentDate !== ''): ?>
                <time class="comment-date" datetime="<?php echo htmlspecialchars($commentDateIso, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($commentDate, ENT_QUOTES, 'UTF-8'); ?></time>
                <?php endif; ?>
              </div>
              <div class="comment-text"><?php echo $commentText; ?></div>
              <?php if (!empty($comment->edited_at)): ?>
              <p class="comment-edited-note"><?php echo esc_html(meridian_t('theme.comments.edited')); ?></p>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
      <?php if ($commentPageData['pages'] > 1): ?>
      <nav class="pagination comment-pagination" aria-label="<?php echo esc_attr(meridian_t('theme.comments.pagination_aria')); ?>">
        <?php if ($commentPageData['page'] > 1): ?>
        <a class="pagination-item pagination-item--prev" rel="prev" href="<?php echo htmlspecialchars($commentPageUrl($commentPageData['page'] - 1), ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.comments.previous')); ?></a>
        <?php endif; ?>
        <span class="pagination-gap"><?php echo esc_html(meridian_t('theme.comments.page_info', ['{page}' => $commentPageData['page'], '{pages}' => $commentPageData['pages']])); ?></span>
        <?php if ($commentPageData['page'] < $commentPageData['pages']): ?>
        <a class="pagination-item pagination-item--next" rel="next" href="<?php echo htmlspecialchars($commentPageUrl($commentPageData['page'] + 1), ENT_QUOTES, 'UTF-8'); ?>"><?php echo esc_html(meridian_t('theme.comments.more')); ?></a>
        <?php endif; ?>
      </nav>
      <?php endif; ?>
      <?php elseif ($postAllowsComments): ?>
      <p class="comments-empty"><?php echo esc_html(meridian_t('theme.comments.empty')); ?></p>
      <?php elseif (!$postAllowsComments): ?>
      <p class="comments-empty"><?php echo esc_html(meridian_t('theme.comments.none_published')); ?></p>
      <?php endif; ?>

      <?php if (is_array($commentFormState) && !empty($commentFormState['message'])): ?>
      <div class="alert alert-<?php echo !empty($commentFormState['type']) && $commentFormState['type'] === 'success' ? 'success' : 'error'; ?>">
        <?php echo htmlspecialchars((string) ($commentFormState['message'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
      </div>
      <?php endif; ?>

      <?php if ($postAllowsComments): ?>
      <div class="comment-form-wrap">
        <h3><?php echo esc_html(meridian_t('theme.comments.form_title')); ?></h3>
        <?php
          $commentCsrf = '';
          // Release-Prüfung 4.1.0 (PERF, cache:2): Anonyme Besucher erhalten ein zustandsloses, signiertes Token
          // (HMAC über Beitrags-ID und Ausgabezeit), damit die Beitragsansicht keine Session startet und öffentlich
          // cachebar bleibt. Angemeldete Nutzer behalten das sitzungsgebundene CSRF-Token.
          // Signierte Startzeit (Mindestzeit-Prüfung im CommentService); eine frei gesendete Zahl zählt dort nicht.
          $commentStartedAt = class_exists('\\CMS\\Services\\Forms\\FormSpamGuard')
              ? \CMS\Services\Forms\FormSpamGuard::timestampToken('comment-post|' . (int) ($post->id ?? 0))
              : '';
          if (!$isLoggedInCommentAuthor && $commentStartedAt !== '') {
              $commentCsrf = $commentStartedAt;
          } elseif (class_exists('\\CMS\\Security')) {
              $commentCsrf = \CMS\Security::instance()->generateToken('comment_' . ($post->id ?? 0));
          }
        ?>
        <?php // Audit 4.3.6 (THEME-05): Beschriftungen per for/id mit den Feldern verknüpft; die ID enthält die Beitrags-ID. ?>
        <?php $commentFieldSuffix = (int) ($post->id ?? 0); ?>
        <form method="post" action="<?php echo SITE_URL; ?>/comments/post">
           <input type="hidden" name="post_id" value="<?php echo (int) ($post->id ?? 0); ?>">
           <input type="hidden" name="lang" value="<?php echo htmlspecialchars(meridian_current_request_locale(), ENT_QUOTES, 'UTF-8'); ?>">
           <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($commentCsrf, ENT_QUOTES, 'UTF-8'); ?>">
           <input type="text" name="comment_hp" value="" tabindex="-1" autocomplete="off" aria-hidden="true" class="visually-hidden">
           <div class="visually-hidden" aria-hidden="true"><label>Website <input type="text" name="url" value="" tabindex="-1" autocomplete="off"></label></div>
           <input type="hidden" name="comment_started_at" value="<?php echo htmlspecialchars($commentStartedAt, ENT_QUOTES, 'UTF-8'); ?>">
           <div class="form-2col">
              <div class="form-field"><label for="comment-author-<?php echo $commentFieldSuffix; ?>"><?php echo esc_html(meridian_t('theme.comments.name')); ?> <span class="form-required" aria-hidden="true">*</span></label><input type="text" id="comment-author-<?php echo $commentFieldSuffix; ?>" name="author" placeholder="<?php echo esc_attr(meridian_t('theme.comments.name_placeholder')); ?>" required maxlength="100" autocomplete="name" value="<?php echo htmlspecialchars($commentFormValues['author'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo $isLoggedInCommentAuthor ? ' readonly' : ''; ?>></div>
              <div class="form-field"><label for="comment-email-<?php echo $commentFieldSuffix; ?>"><?php echo esc_html(meridian_t('theme.comments.email')); ?> <span class="form-required" aria-hidden="true">*</span></label><input type="email" id="comment-email-<?php echo $commentFieldSuffix; ?>" name="email" placeholder="<?php echo esc_attr(meridian_t('theme.comments.email_placeholder')); ?>" required maxlength="200" autocomplete="email" value="<?php echo htmlspecialchars($commentFormValues['email'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo $isLoggedInCommentAuthor ? ' readonly' : ''; ?>></div>
              <div class="form-field form-full"><label for="comment-text-<?php echo $commentFieldSuffix; ?>"><?php echo esc_html(meridian_t('theme.comments.comment')); ?> <span class="form-required" aria-hidden="true">*</span></label><textarea id="comment-text-<?php echo $commentFieldSuffix; ?>" name="comment" placeholder="<?php echo esc_attr(meridian_t('theme.comments.comment_placeholder')); ?>" required maxlength="5000"><?php echo htmlspecialchars($commentFormValues['comment'], ENT_QUOTES, 'UTF-8'); ?></textarea></div>
           </div>
           <?php if ($isLoggedInCommentAuthor): ?>
           <label class="checkbox-label" style="margin-bottom: .9rem;">
             <input type="checkbox" name="comment_anonymous" value="1" <?php echo !empty($commentFormValues['comment_anonymous']) ? 'checked' : ''; ?>>
             <span><?php echo esc_html(meridian_t('theme.comments.anonymous_label')); ?></span>
           </label>
           <?php endif; ?>
           <button type="submit" class="btn-submit"><?php echo esc_html(meridian_t('theme.comments.submit')); ?></button>
           <p class="form-text" style="margin-top: .75rem;"><?php echo esc_html(meridian_t('theme.comments.moderation_hint')); ?></p>
        </form>
      </div>
      <?php else: ?>
      <p class="comments-login-hint"><?php echo esc_html(meridian_t('theme.comments.closed')); ?></p>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </div>

</article>

