<?php
declare(strict_types=1);

/**
 * Release-Paket im Editor (4.5.1): Hinweis auf das offene Paket des Inhalts oder der Weg, ihn in eines aufzunehmen.
 *
 * Erwartet $releaseContent = [type (Typ aus ContentWorkflow), id, locale ('' = Deutsch und Englisch), offer (darf der Inhalt in ein Paket?)].
 * Auf Websites ohne Pakete gibt dieser Teil nichts aus und fragt nichts ab.
 */

use CMS\Services\Content\Releases\ReleaseRepository;
use CMS\Services\Content\Releases\ReleaseService;

if (!defined('ABSPATH')) {
    exit;
}

if (!ReleaseService::isUsed()) {
    return;
}
$rhE = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$rhRelease = ReleaseService::getInstance()->holding($releaseContent['type'], $releaseContent['id'], $releaseContent['locale']);
$rhManage = ReleaseService::canManage();
?>
<?php if ($rhRelease !== null): ?>
    <p class="form-hint my-2" data-release-hint><i class="ti ti-packages me-1" aria-hidden="true"></i><?= $rhE(ReleaseService::text('hint_held', $rhRelease['title']) . ($rhRelease['status'] === ReleaseRepository::SCHEDULED ? ' ' . ReleaseService::text('hint_planned') : '')) ?>
        <?php if ($rhManage): ?><a href="<?= $rhE(ReleaseService::ROUTE . '?id=' . $rhRelease['id']) ?>"><?= $rhE(ReleaseService::text('open')) ?></a><?php endif; ?></p>
<?php elseif ($rhManage && $releaseContent['offer']): ?>
    <p class="my-2"><a href="<?= $rhE(ReleaseService::addUrl($releaseContent['type'], [$releaseContent['id']], $releaseContent['locale'])) ?>" data-release-add><i class="ti ti-packages me-1" aria-hidden="true"></i><?= $rhE(ReleaseService::text('add_to')) ?></a></p>
<?php endif; ?>
