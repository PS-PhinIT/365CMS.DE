<?php
/**
 * Kopf der Reiter „Bereiche“ und „Rechte prüfen“ (4.6.1), bis einschließlich Meldung und Reiterleiste.
 *
 * @var array<string, mixed>|null $alert
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="page-header d-print-none">
    <div class="container-xl">
        <div class="page-pretitle">Benutzer &amp; Gruppen</div>
        <h1 class="page-title">Rollen &amp; Rechte</h1>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <?php require __DIR__ . '/role-tabs.php'; ?>
