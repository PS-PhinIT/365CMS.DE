<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Karten „Fachglossar“ und „Übersetzungsbüros (XLIFF)“ der Übersetzungsübersicht (4.4.2, V50-44).
 *
 * @var array<string, mixed> $data types, glossary_terms
 * @var callable $trsEsc
 * @var callable $trsT
 * @var string $trsCsrf
 */

use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationGlossary;
use CMS\Services\Content\Translation\XliffExchangeService;

$txTerms = (int) $data['glossary_terms'];
?>
<?php if (!empty($data['is_admin'])): ?>
<div class="card mt-4" id="translationGlossary">
    <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h2 class="card-title mb-1">Fachglossar</h2>
            <p class="text-secondary mb-0"><?= $txTerms === 0 ? 'Noch keine Begriffe.' : ($txTerms === 1 ? 'Ein Begriff.' : $txTerms . ' Begriffe.') ?> Hier legst Du fest, wie Fachwörter und Namen übersetzt werden.</p>
        </div>
        <a class="btn btn-outline-primary" href="<?= $trsEsc(TranslationsModule::glossaryUrl()) ?>">Glossar öffnen</a>
    </div>
</div>
<?php endif; ?>
<?php if ($data['types'] !== []): ?>
<details class="card cms-collapsible-card mt-4" id="translationXliff">
    <summary class="card-header cms-collapsible-card__summary"><span class="card-title">Übersetzungsbüros (XLIFF)</span><span class="cms-collapsible-card__chevron" aria-hidden="true"></span></summary>
    <div class="card-body border-bottom">
        <h3 class="h4">Texte ausgeben</h3>
        <form method="get" action="<?= $trsEsc(TranslationsModule::ROUTE) ?>" class="row g-3 align-items-end">
            <input type="hidden" name="action" value="xliff">
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="txType">Inhalt</label>
                <select class="form-select" id="txType" name="type">
                    <?php foreach ($data['types'] as $txType): ?><option value="<?= $trsEsc($txType) ?>"><?= $trsT('content_changes.type.' . $txType) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="txLocale">Sprache</label>
                <select class="form-select" id="txLocale" name="locale">
                    <?php foreach (TranslationGlossary::locales() as $txLocale): ?><option value="<?= $trsEsc($txLocale) ?>"><?= $trsEsc(LocaleRegistry::label($txLocale)) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="txScope">Auswahl</label>
                <select class="form-select" id="txScope" name="scope">
                    <option value="open">Fehlende und veraltete</option>
                    <option value="all">Alle</option>
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="txSearch">Titel enthält</label>
                <input class="form-control" type="search" id="txSearch" name="q" maxlength="100">
            </div>
            <div class="col-12"><button type="submit" class="btn btn-primary">XLIFF-Datei laden</button></div>
        </form>
        <p class="form-hint mb-0 mt-2">Eine Datei enthält höchstens <?= XliffExchangeService::MAX_CONTENTS ?> Inhalte, die zuletzt geänderten zuerst. Vorhandene Übersetzungen und passende Begriffe aus dem Glossar stehen dabei.</p>
    </div>
    <div class="card-body">
        <h3 class="h4">Übersetzungen einlesen</h3>
        <form method="post" action="<?= $trsEsc(TranslationsModule::ROUTE) ?>" enctype="multipart/form-data">
            <?= $trsCsrf ?>
            <input type="hidden" name="action" value="import_xliff">
            <div class="mb-3">
                <label class="form-label required" for="txFile">XLIFF-Datei</label>
                <input class="form-control" type="file" id="txFile" name="xliff_file" accept=".xlf,.xliff,.xml" required>
            </div>
            <label class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="live" value="1" aria-describedby="txLiveHint">
                <span class="form-check-label">Auch öffentliche Fassungen ersetzen</span>
                <span class="form-hint d-block" id="txLiveHint">Das betrifft veröffentlichte Übersetzungen und englische Texte veröffentlichter Beiträge, Seiten und Einträge. Besucher sehen die neuen Texte sofort. Ohne die Auswahl kommen sie in die Arbeitsfassung und warten dort auf die Veröffentlichung.</span>
            </label>
            <button type="submit" class="btn btn-primary">Einlesen</button>
        </form>
        <p class="form-hint mb-0 mt-2">Neue Fassungen werden als Entwurf angelegt. Wurde der deutsche Text nach der Ausgabe geändert, bleiben die geänderten Stellen ohne Übersetzung und werden gemeldet.</p>
    </div>
</details>
<?php endif; ?>
