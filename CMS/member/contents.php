<?php
/** „Deine Inhalte“ (4.6.2): Inhalte mit Zugriffsregel, die für das Mitglied frei sind oder es später werden. Nur lesend. */

declare(strict_types=1);

use CMS\Member\MemberI18n;
use CMS\Services\Access\MemberContents;

if (!defined('ABSPATH')) {
    exit;
}

require __DIR__ . '/includes/bootstrap.php';

$pageTitle = $t('member.nav.contents');
$pageKey = 'contents';
$pageAssets = [];
$contentsUpcoming = ($_GET['view'] ?? '') === 'upcoming';
$contentsList = MemberContents::page($contentsUpcoming, is_scalar($_GET['page'] ?? null) ? (int) $_GET['page'] : 1, MemberI18n::locale());
$contentsUrl = static fn (bool $upcoming, int $page = 1): string => MemberI18n::path('/member/contents')
    . (($query = http_build_query(($upcoming ? ['view' => 'upcoming'] : []) + ($page > 1 ? ['page' => $page] : []))) !== '' ? '?' . $query : '');
$contentsKinds = ['post' => $t('member.contents.post'), 'page' => $t('member.contents.page')];

include __DIR__ . '/partials/header.php';
?>
<section class="card" aria-labelledby="member-contents-title">
    <div class="card-header">
        <h2 class="card-title visually-hidden" id="member-contents-title"><?= $e($t($contentsUpcoming ? 'member.contents.upcoming' : 'member.contents.open')) ?></h2>
        <nav aria-label="<?= $e($t('member.contents.views')) ?>">
            <ul class="nav nav-tabs card-header-tabs">
                <?php foreach ([false => 'member.contents.open', true => 'member.contents.upcoming'] as $contentsTab => $contentsLabel): ?>
                    <li class="nav-item"><a class="nav-link<?= (bool) $contentsTab === $contentsUpcoming ? ' active' : '' ?>" href="<?= $e($contentsUrl((bool) $contentsTab)) ?>"<?= (bool) $contentsTab === $contentsUpcoming ? ' aria-current="page"' : '' ?>><?= $e($t($contentsLabel)) ?></a></li>
                <?php endforeach; ?>
            </ul>
        </nav>
    </div>
    <?php if ($contentsList['total'] === 0): ?>
        <div class="card-body">
            <div class="member-empty">
                <p class="member-empty__text mb-0"><?= $e($t($contentsUpcoming ? 'member.contents.empty_upcoming' : 'member.contents.empty_open')) ?></p>
            </div>
        </div>
    <?php else: ?>
        <ul class="list-group list-group-flush" id="memberContentsList">
            <?php foreach ($contentsList['items'] as $contentsItem): ?>
                <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <a class="fw-medium text-break" href="<?= $e($contentsItem['url']) ?>"><?= $e($contentsItem['title']) ?></a>
                        <div class="text-secondary small"><?= $e($contentsKinds[$contentsItem['type']] ?? $contentsItem['type']) ?></div>
                    </div>
                    <span class="small"><?= $e(match (true) {
                        $contentsItem['opens'] !== '' => $t('member.contents.from', ['date' => MemberI18n::formatDate($contentsItem['opens'], false)]),
                        $contentsItem['closes'] !== '' => $t('member.contents.until', ['date' => MemberI18n::formatDate($contentsItem['closes'], false)]),
                        default => $t('member.contents.now'),
                    }) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($contentsList['pages'] > 1): ?>
            <nav class="card-footer d-flex justify-content-between align-items-center gap-2" aria-label="<?= $e($t('member.contents.pages')) ?>">
                <?php if ($contentsList['page'] > 1): ?><a class="btn btn-sm btn-outline-secondary" rel="prev" href="<?= $e($contentsUrl($contentsUpcoming, $contentsList['page'] - 1)) ?>"><?= $e($t('member.contents.previous')) ?></a><?php else: ?><span></span><?php endif; ?>
                <span class="small"><?= $e($t('member.contents.page_of', ['page' => $contentsList['page'], 'pages' => $contentsList['pages']])) ?></span>
                <?php if ($contentsList['page'] < $contentsList['pages']): ?><a class="btn btn-sm btn-outline-secondary" rel="next" href="<?= $e($contentsUrl($contentsUpcoming, $contentsList['page'] + 1)) ?>"><?= $e($t('member.contents.next')) ?></a><?php else: ?><span></span><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php include __DIR__ . '/partials/footer.php';
