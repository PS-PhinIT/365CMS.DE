<?php
/**
 * Rollenverwaltung, Reiter „Bereiche“ (4.6.1): je Inhaltstyp eine Karte mit den Regeln der Rolle, das Formular einer Regel oder die
 * Rückfrage vor dem Löschen. Alles sind eigene Adressen und gewöhnliche Formulare, ohne Skript.
 *
 * @var RoleAreasModule $areas
 * @var array<string, mixed>|null $areaData nach einem abgelehnten Speichern
 * @var string $csrfToken
 */

declare(strict_types=1);

use CMS\Services\Content\Access\RightsText;
use CMS\Services\Content\Access\RuleSummary;

if (!defined('ABSPATH')) {
    exit;
}

$areaData ??= $areas->areas($_GET);
$raE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$raText = static fn (string $key, array $values = []): string => $raE(RightsText::get('ui.' . $key, $values));
$raRole = (string) $areaData['role'];
$raUrl = static fn (array $query = []): string => $raE(cms_admin_roles_areas_url(['role' => $raRole] + $query));
require __DIR__ . '/role-page-head.php';
?>
        <?php if ($areaData['form'] !== null): ?>
            <?php $raForm = $areaData['form']; require __DIR__ . '/role-area-form.php'; ?>
        <?php elseif ($areaData['delete'] !== null): ?>
            <?php $raRule = $areaData['delete']['rule']; ?>
            <form method="post" action="/admin/roles?tab=areas" class="card" id="areaRuleDelete">
                <input type="hidden" name="csrf_token" value="<?= $raE($csrfToken) ?>">
                <input type="hidden" name="action" value="delete_area_rule">
                <input type="hidden" name="role" value="<?= $raE($raRole) ?>">
                <input type="hidden" name="rule" value="<?= $raRule->id ?>">
                <input type="hidden" name="version" value="<?= $raRule->version ?>">
                <div class="card-header"><h2 class="card-title"><?= $raText('delete_title', ['rule' => $raRule->name]) ?></h2></div>
                <div class="card-body">
                    <p class="fw-medium"><?= $raE($areaData['delete']['text']) ?></p>
                    <dl class="cms-rule-details mb-0">
                        <?php foreach ($areaData['delete']['details'] as $raLabel => $raValue): ?>
                            <div><dt><?= $raE($raLabel) ?></dt><dd><?= $raE($raValue) ?></dd></div>
                        <?php endforeach; ?>
                    </dl>
                </div>
                <div class="card-footer d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-danger"><?= $raText('delete') ?></button>
                    <a class="btn btn-outline-secondary" href="<?= $raUrl() ?>"><?= $raText('cancel') ?></a>
                </div>
            </form>
        <?php else: ?>
            <form method="get" action="/admin/roles" class="d-flex flex-wrap align-items-end gap-2 mb-3">
                <input type="hidden" name="tab" value="areas">
                <div>
                    <label class="form-label" for="areaRole"><?= $raText('role') ?></label>
                    <select class="form-select" id="areaRole" name="role">
                        <?php foreach ($areaData['roles'] as $raKey => $raLabel): ?>
                            <option value="<?= $raE($raKey) ?>"<?= $raKey === $raRole ? ' selected' : '' ?>><?= $raE($raLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-outline-primary"><?= $raText('show') ?></button>
            </form>
            <?php if ($areaData['is_admin_role']): ?>
                <div class="alert alert-info" role="status"><?= $raE(RightsText::get('error.admin')) ?></div>
            <?php else: ?>
                <p class="text-secondary"><?= $raText('intro') ?></p>
                <?php foreach ($areaData['notes'] as $raNote): ?>
                    <div class="alert alert-warning" role="note"><?= $raE($raNote) ?></div>
                <?php endforeach; ?>
                <?php foreach ($areaData['cards'] as $raType => $raCard): ?>
                    <section class="card mb-4" aria-labelledby="area-<?= $raE($raType) ?>" data-area-type="<?= $raE($raType) ?>">
                        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <h2 class="card-title" id="area-<?= $raE($raType) ?>"><?= $raE($raCard['label']) ?></h2>
                            <a class="btn btn-sm btn-outline-primary" href="<?= $raUrl(['new' => $raType]) ?>"><?= $raText('new_rule') ?><span class="visually-hidden">: <?= $raE($raCard['label']) ?></span></a>
                        </div>
                        <div class="card-body">
                            <p class="<?= $raCard['rules'] === [] && $raCard['warnings'] === [] ? 'mb-0' : '' ?>" data-area-summary><?= $raE($raCard['summary']) ?></p>
                            <?php if ($raCard['warnings'] !== []): ?>
                                <ul class="alert alert-warning list-unstyled<?= $raCard['rules'] === [] ? ' mb-0' : '' ?>" data-area-warnings>
                                    <?php foreach ($raCard['warnings'] as $raWarning): ?>
                                        <li><?= $raE($raWarning['text']) ?><?php if ($raWarning['capability'] !== ''): ?> <a class="alert-link" href="/admin/roles#<?= $raE('recht-' . str_replace('.', '-', $raWarning['capability'])) ?>"><?= $raE(RightsText::get('area.to_matrix')) ?></a><?php endif; ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php if ($raCard['rules'] !== []): ?>
                                <ul class="list-unstyled cms-rule-list mb-0">
                                    <?php foreach ($raCard['rules'] as $raRule): ?>
                                        <li id="regel-<?= $raRule->id ?>">
                                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                                <h3 class="h4 mb-1"><?= $raE($raRule->name) ?></h3>
                                                <div class="btn-list">
                                                    <a class="btn btn-sm btn-outline-primary" href="<?= $raUrl(['rule' => $raRule->id]) ?>"><?= $raText('edit') ?><span class="visually-hidden">: <?= $raE($raRule->name) ?></span></a>
                                                    <a class="btn btn-sm btn-outline-danger" href="<?= $raUrl(['delete' => $raRule->id]) ?>"><?= $raText('delete') ?><span class="visually-hidden">: <?= $raE($raRule->name) ?></span></a>
                                                </div>
                                            </div>
                                            <?php if ($raRule->valid): ?>
                                                <dl class="cms-rule-details mb-0">
                                                    <?php foreach (RuleSummary::details($raRule) as $raLabel => $raValue): ?>
                                                        <div><dt><?= $raE($raLabel) ?></dt><dd><?= $raE($raValue) ?></dd></div>
                                                    <?php endforeach; ?>
                                                </dl>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
