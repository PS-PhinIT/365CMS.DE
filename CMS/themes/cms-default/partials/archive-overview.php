<?php
/**
 * Meridian CMS Default – Archiv-Übersicht (Tags / Kategorien)
 *
 * Erwartete Variablen:
 *   $overviewItems – array, Einträge mit title, slug, description, count, url
 *   $overviewType  – string, 'tag' oder 'category'
 *   $query         – string, optionaler Filter (?q=)
 *
 * @package CMSv2\Themes\CmsDefault\Partials
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$ovItems = is_array($overviewItems ?? null) ? $overviewItems : [];
$ovIsTag = ($overviewType ?? 'tag') === 'tag';
$ovParam = $ovIsTag ? 'tag' : 'category';
$ovNoun  = $ovIsTag ? meridian_t('theme.widget.tags') : meridian_t('theme.nav.categories');
$ovQuery = is_string($query ?? null) ? trim($query) : '';
?>
<?php if (!empty($ovItems)): ?>
<div class="section-label"><h2><?php echo str_replace('{items}', esc_html($ovNoun), esc_html(meridian_t('theme.archive.overview_all'))); ?></h2></div>

<div class="card-grid">
    <?php foreach ($ovItems as $ovItem):
        $ovItem  = (array) $ovItem;
        $ovSlug  = trim((string) ($ovItem['slug'] ?? ''));
        $ovTitle = trim((string) ($ovItem['title'] ?? ''));
        $ovTitle = $ovTitle !== '' ? $ovTitle : $ovSlug;
        if ($ovTitle === '') {
            continue;
        }
        $ovUrl   = trim((string) ($ovItem['url'] ?? ''));
        $ovUrl   = $ovUrl !== '' ? $ovUrl : meridian_localized_url('/blog?' . $ovParam . '=' . urlencode($ovSlug !== '' ? $ovSlug : $ovTitle));
        $ovHref  = htmlspecialchars($ovUrl, ENT_QUOTES, 'UTF-8');
        $ovDesc  = trim((string) ($ovItem['description'] ?? ''));
        $ovCount = (int) ($ovItem['count'] ?? 0);
    ?>
    <div class="card">
        <div class="card-body">
            <h3><a href="<?php echo $ovHref; ?>"><?php echo htmlspecialchars($ovTitle, ENT_QUOTES, 'UTF-8'); ?></a></h3>
            <?php if ($ovDesc !== ''): ?>
            <p><?php echo htmlspecialchars($ovDesc, ENT_QUOTES, 'UTF-8'); ?></p>
            <?php endif; ?>
            <div class="card-footer" style="margin-top:auto;">
                <span class="cat-count"><?php echo esc_html(meridian_t($ovCount === 1 ? 'theme.archive.articles_one' : 'theme.archive.articles', ['{count}' => meridian_number($ovCount)])); ?></span>
                <a href="<?php echo $ovHref; ?>" class="read-link"><?php echo esc_html(meridian_t('theme.archive.show')); ?></a>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php else: ?>
<div class="empty-state" style="text-align:center;padding:4rem 2rem;">
    <p style="font-size:3rem;margin:0;"><?php echo $ovIsTag ? '🏷️' : '📭'; ?></p>
    <h2 style="margin:.75rem 0 .5rem;"><?php echo str_replace('{items}', esc_html($ovNoun), esc_html(meridian_t('theme.archive.overview_none'))); ?></h2>
    <p style="color:var(--ink-muted);">
        <?php if ($ovQuery !== ''): ?>
        <?php echo strtr(esc_html(meridian_t('theme.archive.overview_no_match')), ['{query}' => htmlspecialchars($ovQuery, ENT_QUOTES, 'UTF-8'), '{items}' => esc_html($ovNoun)]); ?>
        <?php else: ?>
        <?php echo str_replace('{items}', esc_html($ovNoun), esc_html(meridian_t('theme.archive.overview_empty'))); ?>
        <?php endif; ?>
    </p>
    <a href="<?php echo htmlspecialchars(meridian_localized_url('/blog'), ENT_QUOTES, 'UTF-8'); ?>" class="btn-solid" style="display:inline-block;margin-top:1rem;"><?php echo esc_html(meridian_t('theme.list.all_articles')); ?></a>
</div>
<?php endif; ?>
