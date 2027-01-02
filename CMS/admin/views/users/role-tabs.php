<?php
/**
 * Reiter der Rollenverwaltung (4.6.1).
 *
 * @var string $tab `rights`, `areas` oder `check`
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$roleTabs = ['rights' => '/admin/roles', 'areas' => '/admin/roles?tab=areas', 'check' => '/admin/roles?tab=check'];
?>
<nav aria-label="<?= htmlspecialchars(__('content_rights.ui.tabs'), ENT_QUOTES, 'UTF-8') ?>">
    <ul class="nav nav-tabs mb-4">
        <?php foreach ($roleTabs as $roleTab => $roleTabUrl): ?>
            <li class="nav-item">
                <a class="nav-link<?= $roleTab === $tab ? ' active' : '' ?>"<?= $roleTab === $tab ? ' aria-current="page"' : '' ?> href="<?= htmlspecialchars($roleTabUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(__('content_rights.ui.tab_' . $roleTab), ENT_QUOTES, 'UTF-8') ?></a>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
