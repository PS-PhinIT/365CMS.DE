<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Karte „Kategorien, Schlagwörter und Hub-Sites“ der Übersetzungsübersicht (4.4.0, V44-11).
 *
 * @var array<string, mixed> $data texts{Art => label, total, done}, hubs
 * @var callable $trsEsc
 */

use CMS\Services\Content\Translation\HubTranslationService;
use CMS\Services\Content\Translation\LocaleRegistry;

if ($data['texts'] === [] && $data['hubs'] === []) {
    return;
}
?>
<div class="card mt-4" id="translationTexts">
    <div class="card-header"><h2 class="card-title">Kategorien, Schlagwörter und Hub-Sites</h2></div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr><th>Bereich</th><th>Sprachen</th></tr></thead>
            <tbody>
                <?php foreach ($data['texts'] as $ttType => $ttRow): ?>
                    <tr>
                        <td><?= $trsEsc($ttRow['label']) ?></td>
                        <td>
                            <div class="d-flex flex-wrap gap-2">
                                <?php foreach ($ttRow['done'] as $ttLocale => $ttDone): ?>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= $trsEsc(TranslationsModule::termsUrl($ttType, $ttLocale)) ?>"><?= $trsEsc(LocaleRegistry::label($ttLocale)) ?>: <?= (int) $ttDone ?> von <?= (int) $ttRow['total'] ?></a>
                                <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php foreach ($data['hubs'] as $ttHub): ?>
                    <tr>
                        <td>Hub-Site „<?= $trsEsc($ttHub->table_name) ?>“</td>
                        <td>
                            <div class="d-flex flex-wrap gap-2">
                                <?php foreach (TranslationsModule::textLocales(HubTranslationService::TYPE) as $ttLocale): ?>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= $trsEsc(TranslationsModule::hubUrl((int) $ttHub->id, $ttLocale)) ?>"><?= $trsEsc(LocaleRegistry::label($ttLocale)) ?></a>
                                <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
