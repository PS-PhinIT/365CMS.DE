<?php
/**
 * Karte „Zugriff“ in den Editoren von Beitrag, Seite und Eintrag (4.6.1), im Formular unter dem Status. Zugeklappt nennt sie die geltende
 * Regel; ohne Skript und mit der Tastatur bedienbar. Was sie zeigt, bestimmt CMS\Services\Access\AccessEditor::card().
 *
 * Erwartet $accessCard = [type => post|page|Schlüssel eines Inhaltstyps, id => 0 für neue Inhalte, variant => 'panel' für die
 * Seitenleiste des Beitragseditors].
 */

declare(strict_types=1);

use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessEditor;
use CMS\Services\Access\AccessText;
use CMS\Services\ContentEditPermission;

if (!defined('ABSPATH')) {
    exit;
}

$acE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$acCard = AccessEditor::card((string) $accessCard['type'], (int) $accessCard['id'], ContentEditPermission::currentUserId(), ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : null);
$acOpen = $acCard['selected'] !== $acCard['loaded'] ? ' open' : '';
?>
<?php if (($accessCard['variant'] ?? '') === 'panel'): ?>
<details class="cms-editor-panel" id="contentAccessCard"<?= $acOpen ?>>
    <summary class="cms-editor-panel__summary">
        <h2 class="h3 cms-editor-panel__title"><i class="ti ti-lock-access" aria-hidden="true"></i><span><?= $acE(AccessText::get('card.title')) ?>: <span class="fw-normal" data-access-state><?= $acE($acCard['state']) ?></span></span></h2>
        <span class="cms-editor-panel__chevron" aria-hidden="true"></span>
    </summary>
    <div class="cms-editor-panel__body">
<?php else: ?>
<details class="border rounded p-2 mb-3" id="contentAccessCard"<?= $acOpen ?>>
    <summary class="fw-medium"><?= $acE(AccessText::get('card.title')) ?>: <span class="fw-normal" data-access-state><?= $acE($acCard['state']) ?></span></summary>
    <div class="pt-2">
<?php endif; ?>
        <?php foreach ($acCard['lines'] as $acLine): ?>
            <p class="small mb-2"><?= $acE($acLine) ?></p>
        <?php endforeach; ?>
        <?php if ($acCard['teaser'] !== null): ?>
            <details class="mb-3">
                <summary><?= $acE(AccessText::get('card.show_teaser')) ?></summary>
                <div class="border rounded p-2 mt-2">
                    <?php if ($acCard['teaser']['image'] !== ''): ?><img class="img-fluid rounded mb-2" src="<?= $acE($acCard['teaser']['image']) ?>" alt="" loading="lazy"><?php endif; ?>
                    <p class="fw-medium mb-1"><?= $acE($acCard['teaser']['title']) ?></p>
                    <?php if ($acCard['teaser']['excerpt'] !== ''): ?><p class="small mb-2"><?= $acE($acCard['teaser']['excerpt']) ?></p><?php endif; ?>
                    <p class="small text-secondary mb-0"><?= $acE($acCard['teaser']['notice']) ?></p>
                </div>
            </details>
        <?php endif; ?>
        <?php if ($acCard['locked'] !== ''): ?>
            <p class="small text-secondary mb-0"><?= $acE($acCard['locked']) ?></p>
        <?php elseif ($acCard['options'] !== []): ?>
            <input type="hidden" name="<?= AccessEditor::FIELD_LOADED ?>" value="<?= $acE($acCard['loaded']) ?>">
            <label class="form-label" for="contentAccessRule"><?= $acE(AccessText::get('ui.rule')) ?></label>
            <select class="form-select" id="contentAccessRule" name="<?= AccessEditor::FIELD ?>" aria-describedby="contentAccessHint">
                <?php foreach ($acCard['options'] as $acValue => $acLabel): ?>
                    <option value="<?= $acE($acValue) ?>"<?= (string) $acValue === $acCard['selected'] ? ' selected' : '' ?><?= in_array((string) $acValue, $acCard['blocked'], true) ? ' disabled' : '' ?>><?= $acE($acLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="form-hint" id="contentAccessHint">
                <?php foreach ($acCard['hints'] as $acHint): ?><p class="mb-1"><?= $acE($acHint) ?></p><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($acCard['manage']): ?>
            <p class="small mb-0 mt-2"><a href="<?= $acE(AccessChange::ROUTE . ($acCard['options'] === [] && $acCard['locked'] === '' ? '?new=empty' : '')) ?>"><?= $acE(AccessText::get($acCard['options'] === [] && $acCard['locked'] === '' ? 'card.create' : 'card.manage')) ?></a></p>
        <?php endif; ?>
    </div>
</details>
