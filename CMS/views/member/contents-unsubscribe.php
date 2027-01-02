<?php
/**
 * Abmeldelink der Sammelnachricht über neu freie Inhalte (4.6.2): Rückfrage mit Knopf oder Ergebnis.
 *
 * @var array{state: string, title: string, text: string, button: string, action: string} $digest
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$dgE = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<div class="container">
    <div class="cms-access-notice cms-contents-unsubscribe">
        <h1><?= $dgE($digest['title']) ?></h1>
        <p<?= match ($digest['state']) { 'confirm' => '', 'done' => ' role="status"', default => ' role="alert"' } ?>><?= $dgE($digest['text']) ?></p>
        <?php if (in_array($digest['state'], ['confirm', 'failed'], true)): ?>
            <form method="post" action="<?= $dgE($digest['action']) ?>" class="cms-access-notice__actions">
                <button type="submit" class="cms-access-notice__button"><?= $dgE($digest['button']) ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>
