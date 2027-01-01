<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Newsletter – Kampagne aus Beiträgen: Auswahl, gefundene Beiträge, Texte. Der erste Knopf ist die Vorschau, damit die Eingabetaste
 * nichts anlegt.
 *
 * @var array<string, mixed> $nlData
 * @var callable $nlE
 * @var callable $nlT
 * @var callable $nlDate
 * @var string $nlCsrf
 */

$nlTemplate = (string) $nlData['template'];
$nlConfig = (array) $nlData['config'];
$nlChosen = $nlTemplate === 'selected';
$nlAnnouncement = $nlTemplate === 'announcement';
$nlPosts = (array) $nlData['found']['posts'];
$nlShown = [...array_column($nlPosts, 'id'), ...array_column((array) $nlData['candidates'], 'id')];
$nlOptions = static function (array $values, string $prefix, string $current) use ($nlE, $nlT): void {
    foreach ($values as $value) {
        echo '<option value="' . $nlE($value) . '"' . ($value === $current ? ' selected' : '') . '>' . $nlT($prefix . $value) . '</option>';
    }
};
$nlSwitch = static function (string $name, string $label, bool $checked, string $hint = '') use ($nlE, $nlT): void {
    echo '<input type="hidden" name="' . $nlE($name) . '" value="0"><label class="form-check"><input class="form-check-input" type="checkbox" name="' . $nlE($name) . '" value="1"' . ($checked ? ' checked' : '') . '><span class="form-check-label">' . $nlT($label) . '</span>'
        . ($hint !== '' ? '<span class="form-check-description">' . $nlT($hint) . '</span>' : '') . '</label>';
};
$nlPostRow = static function (array $post, bool $checked) use ($nlE, $nlDate): void {
    echo '<label class="list-group-item d-flex gap-2"><input class="form-check-input flex-shrink-0 mt-1" type="checkbox" name="posts[]" value="' . (int) $post['id'] . '"' . ($checked ? ' checked' : '') . '><span class="text-break"><span class="d-block">' . $nlE($post['title']) . '</span><span class="d-block small text-secondary">'
        . $nlE(implode(' · ', array_filter([$nlDate($post['date']), (string) $post['category'], strtoupper((string) $post['locale'])]))) . '</span></span></label>';
};
?>
<form method="post" action="<?= $nlE(NewsletterModule::url(['section' => 'digest', 'template' => $nlTemplate])) ?>">
    <?= $nlCsrf ?>
    <input type="hidden" name="template" value="<?= $nlE($nlTemplate) ?>">
    <input type="hidden" name="options_hash" value="<?= $nlE($nlData['hash']) ?>">
    <input type="hidden" name="shown" value="<?= $nlE(implode(',', $nlShown)) ?>">
    <?php foreach ((array) $nlData['suggested'] as $nlField => $nlValue): ?><input type="hidden" name="suggested[<?= $nlE($nlField) ?>]" value="<?= $nlE($nlValue) ?>"><?php endforeach; ?>
    <?php if (!$nlAnnouncement): ?><button type="submit" name="action" value="preview_digest" class="visually-hidden" tabindex="-1" aria-hidden="true" formnovalidate><?= $nlT('newsletter.digest.preview_button') ?></button><?php endif; ?>

    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h2 class="mb-0"><?= $nlT('newsletter.digest.template_' . $nlTemplate) ?></h2>
        <a class="btn btn-sm ms-auto" href="<?= $nlE(NewsletterModule::url(['section' => 'campaigns'])) ?>"><?= $nlT('newsletter.digest.other_template') ?></a>
    </div>

    <div class="row g-4">
        <?php if (!$nlAnnouncement): ?>
        <div class="col-xl-5">
            <div class="card">
                <div class="card-header"><h3 class="card-title"><?= $nlT('newsletter.digest.options') ?></h3></div>
                <div class="card-body row g-3">
                    <?php if ($nlChosen): ?>
                        <div class="col-12"><label class="form-label" for="nlQ"><?= $nlT('newsletter.digest.search') ?></label><input type="search" class="form-control" id="nlQ" name="q" maxlength="100" value="<?= $nlE($nlData['search']) ?>"></div>
                    <?php else: ?>
                        <div class="col-12"><label class="form-label" for="nlPeriod"><?= $nlT('newsletter.digest.field_period') ?></label><select class="form-select" id="nlPeriod" name="period"><?php $nlOptions($nlData['periods'], 'newsletter.digest.period_', $nlConfig['period']); ?></select></div>
                        <div class="col-6"><label class="form-label" for="nlFrom"><?= $nlT('newsletter.digest.field_from') ?></label><input type="date" class="form-control" id="nlFrom" name="from" value="<?= $nlE($nlConfig['from']) ?>"></div>
                        <div class="col-6"><label class="form-label" for="nlTo"><?= $nlT('newsletter.digest.field_to') ?></label><input type="date" class="form-control" id="nlTo" name="to" value="<?= $nlE($nlConfig['to']) ?>"></div>
                        <div class="col-12 mt-1"><div class="form-hint"><?= $nlT('newsletter.digest.dates_hint') ?></div></div>
                    <?php endif; ?>
                    <?php foreach (['cats' => 'categories', 'tags' => 'tags'] as $nlField => $nlList): ?>
                        <?php if (!empty($nlData[$nlList])): ?>
                            <div class="col-12"><details<?= $nlConfig[$nlField] !== [] || ($nlTemplate === 'category' && $nlField === 'cats') || ($nlTemplate === 'tag' && $nlField === 'tags') ? ' open' : '' ?>>
                                <summary class="form-label"><?= $nlT('newsletter.digest.field_' . $nlList) ?><?= $nlConfig[$nlField] !== [] ? ' (' . count($nlConfig[$nlField]) . ')' : '' ?></summary>
                                <div class="admin-newsletter-choices" role="group" aria-label="<?= $nlT('newsletter.digest.field_' . $nlList) ?>">
                                    <?php foreach ((array) $nlData[$nlList] as $nlItem): ?><label class="form-check<?= ($nlItem['depth'] ?? 0) > 0 ? ' ms-' . (2 + (int) $nlItem['depth']) : '' ?>"><input class="form-check-input" type="checkbox" name="<?= $nlE($nlField) ?>[]" value="<?= (int) $nlItem['id'] ?>"<?= in_array($nlItem['id'], $nlConfig[$nlField], true) ? ' checked' : '' ?>><span class="form-check-label"><?= $nlE($nlItem['name']) ?></span></label><?php endforeach; ?>
                                </div>
                                <?php if ($nlField === 'cats'): ?><div class="mt-2"><?php $nlSwitch('sub', 'newsletter.digest.field_sub', $nlConfig['sub']); ?></div><?php endif; ?>
                                <?php if ($nlField === 'tags' && $nlData['tags_more']): ?><label class="form-label mt-2" for="nlTagNames"><?= $nlT('newsletter.digest.field_tag_names') ?></label><input type="text" class="form-control" id="nlTagNames" name="tag_names" maxlength="500"><?php endif; ?>
                            </details></div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if (count($nlData['languages']) > 1): ?>
                        <div class="col-12"><label class="form-label" for="nlLang"><?= $nlT('newsletter.admin.field_language') ?></label><select class="form-select mb-2" id="nlLang" name="lang" aria-describedby="nlLangHint"><?php $nlOptions($nlData['languages'], 'newsletter.digest.language_', $nlConfig['lang']); ?></select><div class="form-hint mb-2" id="nlLangHint"><?= $nlT('newsletter.digest.language_hint') ?></div><?php $nlSwitch('other', 'newsletter.digest.field_other', $nlConfig['other']); ?></div>
                    <?php endif; ?>
                    <div class="col-sm-7"><label class="form-label" for="nlSort"><?= $nlT('newsletter.digest.field_sort') ?></label><select class="form-select" id="nlSort" name="sort"><?php $nlOptions($nlData['sorts'], 'newsletter.digest.sort_', $nlConfig['sort']); ?></select></div>
                    <div class="col-sm-5"><label class="form-label" for="nlMax"><?= $nlT('newsletter.digest.field_max') ?></label><input type="number" class="form-control" id="nlMax" name="max" min="1" max="<?= \CMS\Services\Newsletter\NewsletterDigest::MAX_POSTS ?>" value="<?= (int) $nlConfig['max'] ?>"></div>
                    <div class="col-12"><label class="form-label" for="nlMode"><?= $nlT('newsletter.digest.field_mode') ?></label><select class="form-select" id="nlMode" name="mode"><?php $nlOptions(\CMS\Services\Newsletter\NewsletterDigest::MODES, 'newsletter.digest.mode_', $nlConfig['mode']); ?></select></div>
                    <div class="col-12"><?php $nlSwitch('images', 'newsletter.digest.field_images', $nlConfig['images'], 'newsletter.digest.images_hint'); $nlSwitch('group', 'newsletter.digest.field_group', $nlConfig['group']); ?></div>
                    <?php if ((array) $nlData['segments'] !== []): ?>
                        <div class="col-12"><label class="form-label" for="nlSegment"><?= $nlT('newsletter.admin.col_segment') ?></label><select class="form-select" id="nlSegment" name="segment"><option value=""><?= $nlT('newsletter.admin.all_segments') ?></option><?php foreach ((array) $nlData['segments'] as $nlSlug => $nlL): ?><option value="<?= $nlE($nlSlug) ?>"<?= $nlData['segment'] === (string) $nlSlug ? ' selected' : '' ?>><?= $nlE($nlL['de']) ?></option><?php endforeach; ?></select></div>
                    <?php endif; ?>
                </div>
                <div class="card-footer"><button type="submit" name="action" value="preview_digest" class="btn w-100" formnovalidate><i class="ti ti-refresh me-1" aria-hidden="true"></i><?= $nlT('newsletter.digest.preview_button') ?></button></div>
            </div>
        </div>
        <?php endif; ?>

        <div class="<?= $nlAnnouncement ? 'col-xl-8' : 'col-xl-7' ?>">
            <?php if (!$nlAnnouncement): ?>
                <div class="card mb-4" id="nlDigestPosts">
                    <div class="card-header"><h3 class="card-title"><?= $nlT('newsletter.digest.posts_title', (int) $nlData['chosen']) ?></h3></div>
                    <div class="card-body">
                        <?php if (!$nlChosen && $nlData['found']['label'] !== ''): ?><p class="mb-1"><?= $nlE($nlData['found']['label']) ?></p><?php endif; ?>
                        <?php if ($nlTemplate === 'category' && $nlConfig['cats'] === []): ?><p class="mb-0"><?= $nlT('newsletter.digest.need_category') ?></p>
                        <?php elseif ($nlTemplate === 'tag' && $nlConfig['tags'] === []): ?><p class="mb-0"><?= $nlT('newsletter.digest.need_tag') ?></p>
                        <?php elseif ($nlData['found']['period'] === null): ?><p class="mb-0"><?= $nlT('newsletter.digest.never_sent') ?></p>
                        <?php elseif ($nlShown === []): ?><p class="mb-0"><?= $nlT('newsletter.digest.nothing_found') ?></p>
                        <?php else: ?><p class="text-secondary mb-0"><?= $nlT($nlChosen ? 'newsletter.digest.choose_hint' : 'newsletter.digest.deselect_hint') ?><?php if ((int) $nlData['found']['total'] > (int) $nlData['chosen']): ?> <?= $nlT('newsletter.digest.limited', (int) $nlData['found']['total']) ?><?php endif; ?></p><?php endif; ?>
                    </div>
                    <?php if ($nlShown !== []): ?>
                        <div class="list-group list-group-flush admin-newsletter-posts">
                            <?php foreach ($nlPosts as $nlPost) { $nlPostRow($nlPost, empty($nlPost['excluded'])); } ?>
                            <?php foreach ((array) $nlData['candidates'] as $nlPost) { $nlPostRow($nlPost, false); } ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header"><h3 class="card-title"><?= $nlT('newsletter.digest.texts') ?></h3></div>
                <div class="card-body row g-3">
                    <div class="col-12"><label class="form-label required" for="nlName"><?= $nlT('newsletter.admin.field_name') ?></label><input type="text" class="form-control" id="nlName" name="name" maxlength="180" required value="<?= $nlE($nlData['texts']['name']) ?>"></div>
                    <div class="col-12"><label class="form-label required" for="nlSubject"><?= $nlT('newsletter.admin.field_subject') ?></label><input type="text" class="form-control" id="nlSubject" name="subject" maxlength="255" required value="<?= $nlE($nlData['texts']['subject']) ?>"></div>
                    <div class="col-12"><label class="form-label" for="nlPreviewText"><?= $nlT('newsletter.admin.field_preview_text') ?></label><input type="text" class="form-control" id="nlPreviewText" name="preview_text" maxlength="255" value="<?= $nlE($nlData['texts']['preview_text']) ?>"></div>
                    <?php if (!$nlAnnouncement && !$nlChosen): ?><div class="col-12"><?php $nlSwitch('refresh', 'newsletter.digest.field_refresh', $nlConfig['refresh'], 'newsletter.digest.refresh_hint'); ?></div><?php endif; ?>
                </div>
                <div class="card-footer"><p class="text-secondary"><?= $nlT('newsletter.digest.create_hint') ?></p><button type="submit" name="action" value="create_digest" class="btn btn-primary"><i class="ti ti-file-plus me-1" aria-hidden="true"></i><?= $nlT('newsletter.digest.create') ?></button></div>
            </div>
        </div>
    </div>
</form>
