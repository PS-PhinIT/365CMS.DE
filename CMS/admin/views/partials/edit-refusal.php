<?php
/**
 * „Warum?“ an einer Listenzeile ohne „Bearbeiten“ (4.6.1).
 *
 * @var array{type: string, row: array<string, mixed>|object, title: string} $editRefusal
 */

declare(strict_types=1);

use CMS\Services\Content\Access\EditorActions;
use CMS\Services\Content\Access\RightsText;

if (!defined('ABSPATH')) {
    exit;
}

$refusalLines = EditorActions::editRefusal($editRefusal['type'], $editRefusal['row']);
if ($refusalLines === []) {
    return;
}
?>
<details class="cms-field-lock__why small">
    <summary aria-label="<?= htmlspecialchars(RightsText::get('locked.why_row', ['title' => $editRefusal['title']]), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(RightsText::get('locked.why'), ENT_QUOTES, 'UTF-8') ?></summary>
    <?php foreach ($refusalLines as $refusalLine): ?><p><?= htmlspecialchars($refusalLine, ENT_QUOTES, 'UTF-8') ?></p><?php endforeach; ?>
</details>
