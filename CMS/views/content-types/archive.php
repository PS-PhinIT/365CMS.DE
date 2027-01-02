<?php
/**
 * Übersicht eines eigenen Inhaltstyps (4.4.0). Im Theme überschreibbar: `content-types/<schlüssel>/archive.php` oder
 * `content-types/archive.php`.
 *
 * @var \CMS\Services\Content\Types\ContentTypeDefinition $type
 * @var list<array<string, mixed>> $entries öffentliche Einträge in der Sprache der Anfrage, mit `url`
 * @var int $total
 * @var int $currentPage
 * @var int $totalPages
 * @var string $archiveUrl
 * @var string $homeUrl
 * @var string $contentLocale
 * @var array<string, string> $texts
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$ctE = static fn (mixed $value): string => htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES, 'UTF-8');
$ctIntro = $type->descriptionFor($contentLocale);
$ctPageUrl = static fn (int $page): string => $archiveUrl . ($page > 1 ? '?page=' . $page : '');
?>
<div class="page-detail cms-entries cms-entries--<?php echo $ctE($type->key); ?>">
    <div class="breadcrumb-bar">
        <nav class="breadcrumb-inner" aria-label="<?php echo $ctE($texts['breadcrumb']); ?>">
            <a href="<?php echo $ctE($homeUrl); ?>"><?php echo $ctE($texts['home']); ?></a>
            <span class="sep" aria-hidden="true">›</span>
            <span class="cur" aria-current="page"><?php echo $ctE($type->labelFor($contentLocale)); ?></span>
        </nav>
    </div>

    <div class="page-detail-shell">
        <header class="cms-entries__header">
            <h1 class="page-hero__title"><?php echo $ctE($type->labelFor($contentLocale)); ?></h1>
            <?php if ($ctIntro !== ''): ?>
                <p class="page-hero__excerpt"><?php echo $ctE($ctIntro); ?></p>
            <?php endif; ?>
        </header>

        <?php if ($entries === []): ?>
            <p class="cms-entries__empty"><?php echo $ctE($texts['empty']); ?></p>
        <?php else: ?>
            <ul class="cms-entries__list">
                <?php foreach ($entries as $ctEntry): ?>
                    <?php $ctImage = $type->hasImage ? trim((string) ($ctEntry['featured_image'] ?? '')) : ''; ?>
                    <li class="cms-entries__item">
                        <?php if ($ctImage !== ''): ?>
                            <a class="cms-entries__media" href="<?php echo $ctE($ctEntry['url']); ?>" tabindex="-1" aria-hidden="true"><img src="<?php echo $ctE($ctImage); ?>" alt="" loading="lazy" decoding="async"></a>
                        <?php endif; ?>
                        <div class="cms-entries__body">
                            <?php echo cms_content_access_badge($ctEntry, $contentLocale); ?><h2 class="cms-entries__title"><a href="<?php echo $ctE($ctEntry['url']); ?>"><?php echo $ctE($ctEntry['title']); ?></a></h2>
                            <?php if ($type->hasExcerpt && trim((string) ($ctEntry['excerpt'] ?? '')) !== ''): ?>
                                <p class="cms-entries__excerpt"><?php echo $ctE($ctEntry['excerpt']); ?></p>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($totalPages > 1): ?>
            <nav class="pagination" aria-label="<?php echo $ctE($texts['pages']); ?>">
                <?php if ($currentPage > 1): ?>
                    <a class="pagination-item pagination-item--prev" rel="prev" href="<?php echo $ctE($ctPageUrl($currentPage - 1)); ?>"><?php echo $ctE($texts['previous']); ?></a>
                <?php endif; ?>
                <span class="pagination-gap"><?php echo $ctE($texts['page'] . ' ' . $currentPage . ' / ' . $totalPages); ?></span>
                <?php if ($currentPage < $totalPages): ?>
                    <a class="pagination-item pagination-item--next" rel="next" href="<?php echo $ctE($ctPageUrl($currentPage + 1)); ?>"><?php echo $ctE($texts['next']); ?></a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    </div>
</div>
