<?php
declare(strict_types=1);

/**
 * Bearbeitungssperre und Konfliktdialog (4.4.0, V50-07). Steht innerhalb des Editorformulars, damit „Meine Fassung speichern“ das
 * Formular ohne JavaScript absendet. Verhalten: assets/js/post-editor/edit-guard.js.
 *
 * Erwartet: $editGuard aus EditLockService::editorState() oder null (neuer Inhalt); $editGuardReloadUrl; $editGuardListUrl;
 * optional $editGuardTakeoverAction: Formularaktion, mit der die Übernahme auch ohne JavaScript geht. Inhalte ohne Bearbeitungssperre
 * (4.5.0) bekommen nur Version und Rückfrage.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!is_array($editGuard ?? null)) {
    return;
}

$editGuardService = \CMS\Services\Content\EditLockService::class;
$editGuardEscape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$editGuardThis = $editGuardService::nouns((string) $editGuard['type'])[2];
$editGuardLock = $editGuard['lock'];
$editGuardConflict = is_array($editGuard['conflict'] ?? null) ? $editGuard['conflict'] : null;
$editGuardForeign = $editGuardConflict === null && $editGuardLock['state'] === 'foreign';
$editGuardSegments = static function (array $segments) use ($editGuardEscape): string {
    $html = '';
    foreach ($segments as $segment) {
        $text = $editGuardEscape($segment['text'] ?? '');
        if ($text === '') {
            continue;
        }
        $html .= match ($segment['op'] ?? 'eq') {
            'ins' => '<ins class="cms-diff-ins"><span class="visually-hidden">[Nur bei dir: </span>' . $text . '<span class="visually-hidden">]</span></ins>',
            'del' => '<del class="cms-diff-del"><span class="visually-hidden">[Nur gespeichert: </span>' . $text . '<span class="visually-hidden">]</span></del>',
            default => $text,
        };
    }

    return $html !== '' ? $html : '<span class="cms-revision-diff__empty">(leer)</span>';
};
?>
<input type="hidden" name="<?php echo $editGuardService::FIELD_VERSION; ?>" value="<?php echo $editGuardEscape($editGuard['version']); ?>">
<input type="hidden" name="<?php echo $editGuardService::FIELD_SESSION; ?>" value="<?php echo $editGuardEscape($editGuard['session']); ?>">
<div
    class="cms-edit-guard"
    id="editGuard"
    data-content-type="<?php echo $editGuardEscape($editGuard['type']); ?>"
    data-content-id="<?php echo (int) $editGuard['id']; ?>"
    data-lock-state="<?php echo $editGuardEscape($editGuardLock['state']); ?>"
    data-content-noun="<?php echo $editGuardEscape($editGuardThis); ?>"
    data-ping-seconds="<?php echo $editGuardService::supports((string) $editGuard['type']) ? $editGuardService::PING_SECONDS : 0; ?>"
    data-reload-url="<?php echo $editGuardEscape($editGuardReloadUrl); ?>"
>
    <?php if ($editGuardConflict !== null): ?>
        <?php
        $editGuardComparison = $editGuardConflict['comparison'];
        $editGuardContent = $editGuardComparison['content'];
        $editGuardStatusLabels = ['added' => 'Nur bei dir', 'removed' => 'Nur gespeichert', 'changed' => 'Unterschiedlich'];
        ?>
        <?php // Eingabetaste im Titel: Standardschaltfläche des Formulars ist die erste – nicht „Meine Fassung speichern“. ?>
        <button type="submit" hidden tabindex="-1">Speichern</button>
        <section class="cms-edit-guard__panel is-conflict" aria-labelledby="editConflictTitle" data-edit-conflict>
            <h2 class="cms-edit-guard__title" id="editConflictTitle"><i class="ti ti-alert-triangle" aria-hidden="true"></i>
                <?php if ($editGuardConflict['reason'] === 'locked'): ?>
                    <?php echo $editGuardEscape($editGuardConflict['lock']['name']); ?> bearbeitet <?php echo $editGuardThis; ?> gerade
                <?php elseif ($editGuardConflict['changed_by'] !== ''): ?>
                    <?php echo $editGuardEscape($editGuardConflict['changed_by']); ?> hat um <?php echo $editGuardEscape($editGuardConflict['changed_at']); ?> Uhr gespeichert
                <?php else: ?>
                    Der gespeicherte Stand hat sich geändert
                <?php endif; ?>
            </h2>
            <p class="cms-edit-guard__text">
                Deine Eingaben stehen unverändert im Editor und sind noch nicht gespeichert.
                <?php if (!empty($editGuardConflict['revision_stored'])): ?>Sie liegen zusätzlich als Revision „Konflikt, nicht übernommen“ bereit.<?php endif; ?>
                <?php if ($editGuardConflict['reason'] === 'changed' && $editGuardConflict['lock']['state'] === 'foreign'): ?><?php echo $editGuardEscape($editGuardConflict['lock']['name']); ?> bearbeitet <?php echo $editGuardThis; ?> gerade.<?php endif; ?>
                <?php if (!empty($editGuardConflict['controls'])): ?>Speicherst du deine Fassung, gelten deine Angaben.<?php elseif ($editGuardConflict['reason'] === 'changed'): ?>Speicherst du deine Fassung, bleibt der andere Text als Revision erhalten.<?php endif; ?>
            </p>
            <?php if (($editGuardConflict['offline'] ?? '') !== ''): ?>
                <p class="cms-edit-guard__text"><strong><?php echo $editGuardEscape($editGuardConflict['offline']); ?></strong></p>
            <?php endif; ?>
            <?php if ($editGuardConflict['reason'] === 'changed'): ?>
                <?php if ($editGuardComparison['fields'] === [] && $editGuardContent === null): ?>
                    <p class="cms-edit-guard__text">Titel, Text und Beschreibungen stimmen überein. Unterschiede gibt es nur in anderen Einstellungen, zum Beispiel Kategorie, Datum oder SEO. Speicherst du deine Fassung, gelten auch dafür deine Angaben.</p>
                <?php else: ?>
                    <details class="cms-edit-guard__compare" open>
                        <summary>Unterschiede ansehen</summary>
                        <?php if ($editGuardComparison['fields'] !== []): ?>
                            <dl class="cms-revision-fields">
                                <?php foreach ($editGuardComparison['fields'] as $editGuardField): ?>
                                    <div class="cms-revision-fields__row">
                                        <dt class="cms-revision-fields__label"><?php echo $editGuardEscape($editGuardField['label']); ?></dt>
                                        <dd class="cms-revision-fields__value cms-revision-diff"><?php echo $editGuardSegments($editGuardField['segments']); ?></dd>
                                    </div>
                                <?php endforeach; ?>
                            </dl>
                        <?php endif; ?>
                        <?php if ($editGuardContent !== null): ?>
                            <ol class="cms-revision-blocks" aria-label="Unterschiede im Inhalt">
                                <?php foreach ($editGuardContent['blocks'] as $editGuardBlock): ?>
                                    <?php if (!isset($editGuardStatusLabels[$editGuardBlock['status']])) { continue; } ?>
                                    <li class="cms-revision-block is-<?php echo $editGuardEscape($editGuardBlock['status']); ?>">
                                        <div class="cms-revision-block__head">
                                            <span class="cms-revision-badge is-<?php echo $editGuardEscape($editGuardBlock['status']); ?>"><?php echo $editGuardStatusLabels[$editGuardBlock['status']]; ?></span>
                                            <span class="cms-revision-block__type"><?php echo $editGuardEscape($editGuardBlock['type_label']); ?></span>
                                        </div>
                                        <div class="cms-revision-block__text cms-revision-diff"><?php echo $editGuardSegments($editGuardBlock['segments']); ?></div>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>
                    </details>
                    <?php if (!$editGuardComparison['complete']): ?>
                        <p class="cms-edit-guard__text">Andere Einstellungen, zum Beispiel Kategorie oder SEO, können ebenfalls abweichen. Speicherst du deine Fassung, gelten auch dafür deine Angaben.</p>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (($editGuardConflict['intent'] ?? '') !== ''): ?>
                <input type="hidden" name="<?php echo \CMS\Services\Content\Drafts\DraftEditor::FIELD_INTENT; ?>" value="<?php echo $editGuardEscape($editGuardConflict['intent']); ?>">
            <?php endif; ?>
            <div class="cms-edit-guard__actions">
                <button type="submit" class="btn btn-primary" name="<?php echo $editGuardService::FIELD_CONFIRM; ?>" value="<?php echo $editGuardEscape($editGuardConflict['confirm'] ?? $editGuardConflict['current_version']); ?>">
                    <?php echo $editGuardConflict['reason'] === 'locked' ? 'Übernehmen und meine Fassung speichern' : 'Meine Fassung speichern'; ?>
                </button>
                <a class="btn btn-outline-secondary" href="<?php echo $editGuardEscape($editGuardReloadUrl); ?>" target="_blank" rel="noopener">Gespeicherten Stand in neuem Tab öffnen</a>
            </div>
        </section>
    <?php endif; ?>
    <section class="cms-edit-guard__panel" aria-label="Hinweis zur Bearbeitung" data-edit-guard-notice<?php echo $editGuardForeign ? '' : ' hidden'; ?>>
        <p class="cms-edit-guard__text" data-edit-guard-text><?php
            if ($editGuardForeign) {
                echo $editGuardEscape($editGuardLock['name']) . ' bearbeitet ' . $editGuardThis . ' seit ' . $editGuardEscape($editGuardLock['since']) . ' Uhr. Automatisches Speichern ist bei dir pausiert.';
            }
        ?></p>
        <div class="cms-edit-guard__actions">
            <button <?php echo isset($editGuardTakeoverAction) ? 'type="submit" name="_action" value="' . $editGuardEscape($editGuardTakeoverAction) . '" formnovalidate' : 'type="button"'; ?> class="btn btn-sm btn-primary" data-edit-guard-takeover<?php echo $editGuardForeign ? '' : ' hidden'; ?>>Bearbeitung übernehmen</button>
            <a class="btn btn-sm btn-outline-secondary" href="<?php echo $editGuardEscape($editGuardReloadUrl); ?>" data-edit-guard-reload hidden>Gespeicherten Stand laden</a>
            <a class="btn btn-sm btn-outline-secondary" href="<?php echo $editGuardEscape($editGuardListUrl); ?>" data-edit-guard-back<?php echo $editGuardForeign ? '' : ' hidden'; ?>>Zurück zur Liste</a>
        </div>
    </section>
</div>
