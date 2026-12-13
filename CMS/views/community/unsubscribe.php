<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Community – Abmeldelink aus einer Mail (Rückfrage, Ergebnis).
 * Variablen: $state (`confirm`, `done`, `failed`), $scope (`topic`, `forum`, `all`), $action (Formularziel), $e (Maskierung).
 */
$t = static fn (string $key): string => \CMS\Services\Community\Support\I18n::t($key);
$scopeKey = in_array($scope ?? '', ['topic', 'forum', 'all'], true) ? (string) $scope : 'all';
?>
<div id="main" class="cms-community cms-community--empty">
    <h1><?= $e($t('community.unsubscribe.heading')) ?></h1>
    <?php if (($state ?? '') === 'confirm'): ?>
        <p><?= $e($t('community.unsubscribe.question.' . $scopeKey)) ?></p>
        <form method="post" action="<?= $e($action ?? '') ?>">
            <button type="submit" class="cms-community-button"><?= $e($t('community.unsubscribe.submit')) ?></button>
        </form>
    <?php elseif (($state ?? '') === 'done'): ?>
        <p role="status"><?= $e($t('community.unsubscribe.done.' . $scopeKey)) ?></p>
    <?php else: ?>
        <p role="alert"><?= $e($t('community.unsubscribe.failed')) ?></p>
    <?php endif; ?>
    <p><a href="<?= $e(\CMS\Services\Community\Support\Urls::index()) ?>"><?= $e($t('community.view.not_found.back')) ?></a></p>
</div>
