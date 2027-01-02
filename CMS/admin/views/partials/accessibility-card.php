<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Karte „Barrierefreiheit“ in den Editoren (4.5.4, V50-13). Steht hinter dem Editor-Formular: Dort wäre ihr Knopf die Vorgabe der
 * Eingabetaste. Ohne JavaScript schickt er das ganze Formular an admin/accessibility-check.php und öffnet das Ergebnis in einem neuen
 * Fenster; mit JavaScript zeigt js/admin-accessibility.js die Funde hier.
 *
 * @var array{type: string, id: int, form: string, editors: array<string, string>} $accessibilityCard `type`: post, page oder Schlüssel
 *      des Inhaltstyps; `id` 0: noch nicht gespeichert; `form`: id des Editor-Formulars; `editors`: Sprache => CSS-Auswahl des Bereichs
 *      mit dem Editor
 */

use CMS\Security;
use CMS\Services\Access\AccessText;
use CMS\Services\Accessibility\AccessibilityRules;

require_once dirname(__DIR__, 2) . '/modules/content/AccessibilityModule.php';

$acE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$acT = static fn (string $name, string|int ...$args): string => $acE(AccessibilityModule::text($name, ...$args));
$acToken = Security::instance()->generateToken(AccessibilityModule::CHECK_CSRF);
$acUrl = AccessibilityModule::checkUrl($accessibilityCard['type'], $accessibilityCard['id'], implode(',', array_keys($accessibilityCard['editors'])));
?>
<details class="card cms-collapsible-card my-4" id="<?= AccessibilityModule::CARD_ID ?>" data-accessibility-card data-url="<?= $acE($acUrl) ?>" data-form="<?= $acE($accessibilityCard['form']) ?>"
    data-editors="<?= $acE(json_encode($accessibilityCard['editors'], JSON_THROW_ON_ERROR)) ?>"
    data-texts="<?= $acE(json_encode(array_combine($acKeys = ['checking', 'error_failed', 'jump_gone', 'ignored_as', 'hide_later', 'reason_for'], array_map(AccessibilityModule::text(...), $acKeys)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>">
    <summary class="card-header cms-collapsible-card__summary">
        <h2 class="card-title mb-0"><?= $acT('card_title') ?></h2>
        <span class="cms-collapsible-card__chevron" aria-hidden="true"></span>
    </summary>
    <div class="card-body">
        <p class="text-secondary"><?= $acT('card_intro') ?></p>
        <input type="hidden" name="csrf_token" value="<?= $acE($acToken) ?>">
        <button type="submit" class="btn btn-outline-primary" form="<?= $acE($accessibilityCard['form']) ?>" formaction="<?= $acE($acUrl) ?>" formtarget="_blank" formnovalidate name="accessibility_token" value="<?= $acE($acToken) ?>" data-accessibility-check><?= $acT('card_check') ?></button>
        <p class="mt-3 mb-0" role="status" tabindex="-1" data-accessibility-status></p>
        <div class="mt-3" data-accessibility-access hidden>
            <h3 class="h4 mb-1"><?= $acE(AccessText::get('block.findings')) ?></h3>
            <ul class="mb-0"></ul>
        </div>
        <ul class="list-group mt-3" data-accessibility-list hidden></ul>
        <template>
            <li class="list-group-item">
                <div><span class="badge me-1" data-f="severity_label"></span><strong data-f="label"></strong> <span class="text-secondary" data-f="place"></span></div>
                <div class="text-break" data-f="excerpt"></div>
                <div class="small text-secondary" data-f="help"></div>
                <div class="small" data-f="state"></div>
                <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                    <button type="button" class="btn btn-sm" data-accessibility-jump><?= $acT('jump') ?></button>
                    <select class="form-select form-select-sm w-auto" data-accessibility-reason>
                        <?php foreach (AccessibilityRules::ignoreReasons() as $acReason => $acLabel): ?><option value="<?= $acE($acReason) ?>"><?= $acE($acLabel) ?></option><?php endforeach; ?>
                    </select>
                    <button type="button" class="btn btn-sm" data-accessibility-mark="ignore"><?= $acT('hide') ?></button>
                    <button type="button" class="btn btn-sm" data-accessibility-mark="restore"><?= $acT('restore') ?></button>
                </div>
            </li>
        </template>
        <p class="text-secondary small mt-3 mb-0" data-accessibility-notice><?= $acE(AccessibilityRules::notice()) ?> <a href="<?= AccessibilityModule::ROUTE ?>"><?= $acT('to_report') ?></a></p>
    </div>
</details>
