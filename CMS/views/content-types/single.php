<?php
/**
 * Einzelansicht eines Eintrags (4.4.0). Im Theme überschreibbar: `content-types/<schlüssel>/single.php` oder
 * `content-types/single.php`. Eigene Felder dort einzeln mit `cms_custom_field_html($entry, 'schluessel')` ausgeben.
 *
 * @var \CMS\Services\Content\Types\ContentTypeDefinition $type
 * @var array<string, mixed> $entry in der Sprache der Anfrage; `content` ist fertiges HTML, alles andere Rohtext
 * @var string $archiveUrl leer ohne Übersicht
 * @var string $homeUrl
 * @var string $contentLocale
 * @var bool $isPreview
 * @var array<string, string> $texts
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$ctE = static fn (mixed $value): string => htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES, 'UTF-8');
$ctImage = (string) $entry['featured_image'];
$ctUpdated = strtotime((string) ($entry['updated_at'] ?? ''));
?>
<article class="page-detail cms-entry cms-entry--<?php echo $ctE($type->key); ?>">
    <div class="breadcrumb-bar">
        <nav class="breadcrumb-inner" aria-label="<?php echo $ctE($texts['breadcrumb']); ?>">
            <a href="<?php echo $ctE($homeUrl); ?>"><?php echo $ctE($texts['home']); ?></a>
            <span class="sep" aria-hidden="true">›</span>
            <?php if ($archiveUrl !== ''): ?>
                <a href="<?php echo $ctE($archiveUrl); ?>"><?php echo $ctE($type->labelFor($contentLocale)); ?></a>
                <span class="sep" aria-hidden="true">›</span>
            <?php endif; ?>
            <span class="cur" aria-current="page"><?php echo $ctE($entry['title']); ?></span>
        </nav>
    </div>

    <div class="page-detail-shell">
        <header class="page-hero<?php echo $ctImage !== '' ? ' page-hero--with-media' : ''; ?>">
            <div class="page-hero__intro">
                <div class="page-hero__eyebrow"><?php echo $ctE($type->singularFor($contentLocale)); ?></div>
                <h1 class="page-hero__title"><?php echo $ctE($entry['title']); ?></h1>
                <?php if ($entry['excerpt'] !== ''): ?>
                    <p class="page-hero__excerpt"><?php echo nl2br($ctE($entry['excerpt'])); ?></p>
                <?php endif; ?>
                <?php if ($ctUpdated !== false): ?>
                    <div class="page-hero__meta"><span><strong><?php echo $ctE($texts['updated']); ?></strong> <time datetime="<?php echo date('Y-m-d', $ctUpdated); ?>"><?php echo date($contentLocale === 'de' ? 'd.m.Y' : 'Y-m-d', $ctUpdated); ?></time></span></div>
                <?php endif; ?>
            </div>
            <?php if ($ctImage !== ''): ?>
                <figure class="page-hero__media"><img src="<?php echo $ctE($ctImage); ?>" alt="" decoding="async" fetchpriority="high"></figure>
            <?php endif; ?>
        </header>

        <div class="page-content-wrap page-content-wrap--detail">
            <div class="page-article page-article--detail">
                <?php if ($entry['content'] !== ''): ?>
                    <div class="post-body page-content"><?php echo $entry['content']; // geprüftes Editor.js-HTML ?></div>
                <?php endif; ?>
                <?php echo cms_custom_fields_html($entry, $contentLocale); // eigene Felder, escaped ?>
            </div>
        </div>
    </div>
</article>
