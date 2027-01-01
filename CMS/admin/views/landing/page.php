<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Landingpage: Kopf, Inhalt mit Karten, Fuß, Gestaltung, Plugins und „Leeren“.
 *
 * Felder zeigen nur gespeicherte Werte. Was bei leerem Feld gilt, steht als Hinweis darunter, nie im Feld.
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 * @var array|null $alert
 */

$lpE = static fn (mixed $value): string => htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES, 'UTF-8');
$lpTab = (string) ($data['activeTab'] ?? 'header');
$lpTabs = (array) ($data['tabs'] ?? []);
$lpHome = (array) ($data['homepage'] ?? []) + ['theme' => '', 'state' => 'none', 'settings_url' => ''];
$lpHidden = static fn (string $action, array $more = []): string => implode('', array_map(
    static fn (string $name, mixed $value): string => '<input type="hidden" name="' . $lpE($name) . '" value="' . $lpE($value) . '">',
    array_keys($fields = ['csrf_token' => $csrfToken, 'action' => $action, 'active_tab' => $lpTab] + $more),
    $fields
));
/** Beschriftung, Feld und Hinweis; `$attributes` sind feste Attribute aus dieser Ansicht. */
$lpInput = static function (string $name, string $label, mixed $value, string $hint = '', string $attributes = '', string $type = 'text') use ($lpE): string {
    $id = 'landing-' . trim((string) preg_replace('/[^a-z0-9]+/i', '-', $name), '-');

    return '<label class="form-label" for="' . $id . '">' . $lpE($label) . '</label>'
        . '<input class="form-control" type="' . $type . '" id="' . $id . '" name="' . $lpE($name) . '" value="' . $lpE($value) . '"' . ($hint !== '' ? ' aria-describedby="' . $id . '-hint"' : '') . ($attributes !== '' ? ' ' . $attributes : '') . '>'
        . ($hint !== '' ? '<div class="form-hint" id="' . $id . '-hint">' . $lpE($hint) . '</div>' : '');
};
$lpTextarea = static function (string $name, string $label, mixed $value, int $rows, string $hint = '') use ($lpE): string {
    $id = 'landing-' . str_replace('_', '-', $name);

    return '<label class="form-label" for="' . $id . '">' . $lpE($label) . '</label>'
        . '<textarea class="form-control" id="' . $id . '" name="' . $lpE($name) . '" rows="' . $rows . '"' . ($hint !== '' ? ' aria-describedby="' . $id . '-hint"' : '') . '>' . $lpE($value) . '</textarea>'
        . ($hint !== '' ? '<div class="form-hint" id="' . $id . '-hint">' . $lpE($hint) . '</div>' : '');
};
?>

<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="row g-2 align-items-center">
            <div class="col">
                <div class="page-pretitle">Design</div>
                <h1 class="page-title">Landingpage</h1>
            </div>
            <?php if ($lpHome['state'] !== 'none'): ?>
                <div class="col-auto ms-auto">
                    <a class="btn" href="/" target="_blank" rel="noopener"><i class="ti ti-external-link me-1" aria-hidden="true"></i>Startseite ansehen</a>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="page-body admin-redesign-page">
    <div class="container-xl admin-redesign-shell">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>

        <div class="alert <?= $lpHome['state'] === 'shown' ? 'alert-success' : 'alert-info' ?> mb-4" role="status">
            <div>
                <?php if ($lpHome['state'] === 'shown'): ?>
                    Die Landingpage ist deine Startseite. Das Theme „<?= $lpE($lpHome['theme']) ?>“ gibt sie aus.
                <?php elseif ($lpHome['state'] === 'off'): ?>
                    Deine Startseite zeigt gerade Beiträge, nicht die Landingpage. Das änderst du in den
                    <a href="<?= $lpE($lpHome['settings_url']) ?>">Einstellungen des Themes „<?= $lpE($lpHome['theme']) ?>“</a> unter „Startseiten-Modus“.
                <?php elseif ($lpHome['state'] === 'theme'): ?>
                    Das Theme „<?= $lpE($lpHome['theme']) ?>“ übernimmt Inhalte der Landingpage auf die Startseite. Welche Angaben es zeigt, legt das Theme fest.
                <?php else: ?>
                    Das Theme „<?= $lpE($lpHome['theme']) ?>“ gibt die Landingpage nicht aus. Was du hier einträgst, bleibt für einen Theme-Wechsel gespeichert.
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <ul class="nav nav-tabs card-header-tabs flex-nowrap overflow-x-auto overflow-y-hidden">
                    <?php foreach ($lpTabs as $lpKey => $lpLabel): ?>
                        <li class="nav-item">
                            <a class="nav-link<?= $lpTab === $lpKey ? ' active' : '' ?>"<?= $lpTab === $lpKey ? ' aria-current="page"' : '' ?> href="/admin/landing-page?tab=<?= $lpE($lpKey) ?>"><?= $lpE($lpLabel) ?></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <?php if ($lpTab === 'header'): ?>
                <?php $lpHeader = (array) ($data['header'] ?? []); ?>
                <form method="post">
                    <div class="card-body">
                        <?= $lpHidden('save_header') ?>
                        <div class="row g-3">
                            <div class="col-md-8"><?= $lpInput('title', 'Titel', $lpHeader['title'], 'Leer: Name der Website.', 'maxlength="150"') ?></div>
                            <div class="col-md-4"><?= $lpInput('badge_text', 'Abzeichen', $lpHeader['badge_text'], 'Kurzer Text am Titel. Leer: kein Abzeichen.', 'maxlength="60"') ?></div>
                            <div class="col-12"><?= $lpInput('subtitle', 'Untertitel', $lpHeader['subtitle'], '', 'maxlength="200"') ?></div>
                            <div class="col-12"><?= $lpTextarea('description', 'Beschreibung', $lpHeader['description'], 4, 'Einfaches HTML ist erlaubt, etwa für Absätze und Links.') ?></div>
                            <div class="col-12"><?= $lpInput('bg_image', 'Hintergrundbild', $lpHeader['bg_image'], 'Adresse oder Pfad eines Bildes aus der Mediathek. Leer: nur der Farbverlauf.') ?></div>
                        </div>

                        <fieldset class="mt-4">
                            <legend class="h3 mb-1">Schaltflächen</legend>
                            <p class="text-secondary">Eine Schaltfläche erscheint, wenn Text und Adresse ausgefüllt sind. Interne Ziele beginnen mit „/“.</p>
                            <?php foreach ($lpHeader['buttons'] as $lpIndex => $lpButton): ?>
                                <div class="row g-2 mb-3">
                                    <div class="col-sm-5"><?= $lpInput("buttons[$lpIndex][text]", 'Text ' . ($lpIndex + 1), $lpButton['text'] ?? '', '', 'maxlength="40"') ?></div>
                                    <div class="col-sm-7"><?= $lpInput("buttons[$lpIndex][url]", 'Adresse ' . ($lpIndex + 1), $lpButton['url'] ?? '', !empty($lpButton['moved']) ? 'Aus dem früheren Feld für GitHub oder GitLab. Nach dem Speichern steht die Schaltfläche auf der Startseite.' : '') ?></div>
                                </div>
                            <?php endforeach; ?>
                        </fieldset>
                    </div>
                    <div class="card-footer"><button type="submit" class="btn btn-primary">Speichern</button></div>
                </form>

            <?php elseif ($lpTab === 'content'): ?>
                <?php $lpContent = (array) ($data['content'] ?? []); $lpCards = (array) ($data['cards'] ?? []); ?>
                <form method="post">
                    <div class="card-body">
                        <?= $lpHidden('save_content') ?>
                        <div class="row g-3">
                            <div class="col-md-8">
                                <label class="form-label" for="landing-content-type">Was unter dem Kopf steht</label>
                                <select class="form-select" id="landing-content-type" name="content_type" aria-describedby="landing-content-type-hint">
                                    <?php foreach (['' => 'Standard', 'text' => 'Text', 'posts' => 'Neueste Beiträge'] as $lpValue => $lpLabel): ?>
                                        <option value="<?= $lpE($lpValue) ?>"<?= $lpContent['content_type'] === $lpValue ? ' selected' : '' ?>><?= $lpE($lpLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-hint" id="landing-content-type-hint">Standard: deine Karten. Ohne Karten oder Text stehen hier die neuesten Beiträge.</div>
                            </div>
                            <div class="col-md-4"><?= $lpInput('posts_count', 'Anzahl der Beiträge', $lpContent['posts_count'], 'Leer: 5.', 'min="1" max="50"', 'number') ?></div>
                            <div class="col-12"><?= $lpTextarea('content_text', 'Text', $lpContent['content_text'], 6, 'Erscheint nur mit der Auswahl „Text“. Einfaches HTML ist erlaubt.') ?></div>
                        </div>
                    </div>
                    <div class="card-footer"><button type="submit" class="btn btn-primary">Speichern</button></div>
                </form>

            <?php elseif ($lpTab === 'footer'): ?>
                <?php $lpFooter = (array) ($data['footer'] ?? []); ?>
                <form method="post">
                    <div class="card-body">
                        <?= $lpHidden('save_footer') ?>
                        <label class="form-check form-switch mb-3">
                            <input type="checkbox" name="show_footer" class="form-check-input" value="1" aria-describedby="landing-show-footer-hint"<?= $lpFooter['show_footer'] ? ' checked' : '' ?>>
                            <span class="form-check-label">Fuß der Landingpage anzeigen</span>
                            <span class="form-hint d-block" id="landing-show-footer-hint">Der Bereich steht über dem Fuß der Website. Ohne Inhalt erscheint er nicht.</span>
                        </label>
                        <div class="row g-3">
                            <div class="col-12"><?= $lpTextarea('footer_content', 'Text', $lpFooter['content'], 5, 'Einfaches HTML ist erlaubt.') ?></div>
                            <div class="col-sm-5"><?= $lpInput('footer_button_text', 'Text der Schaltfläche', $lpFooter['button_text'], '', 'maxlength="60"') ?></div>
                            <div class="col-sm-7"><?= $lpInput('footer_button_url', 'Adresse der Schaltfläche', $lpFooter['button_url'], 'Die Schaltfläche erscheint nur mit Text und Adresse.') ?></div>
                            <div class="col-12"><?= $lpInput('footer_copyright', 'Copyright', $lpFooter['copyright'], 'Aus {year} wird das laufende Jahr. Leer: keine Zeile.', 'maxlength="255"') ?></div>
                        </div>
                    </div>
                    <div class="card-footer"><button type="submit" class="btn btn-primary">Speichern</button></div>
                </form>

            <?php elseif ($lpTab === 'design'): ?>
                <?php
                $lpDesign = (array) ($data['design'] ?? []);
                $lpGroups = [];
                foreach (LandingPageModule::designFields() as $lpName => $lpField) {
                    $lpGroups[$lpField['group']][$lpName] = $lpField;
                }
                ?>
                <form method="post">
                    <div class="card-body">
                        <?= $lpHidden('save_design') ?>
                        <p class="text-secondary">Ein leeres Feld heißt: Es gilt der Standard. Farben schreibst du als # mit sechs Stellen.</p>
                        <?php foreach ($lpGroups as $lpGroup => $lpFields): ?>
                            <fieldset class="mb-4">
                                <legend class="h3"><?= $lpE($lpGroup) ?></legend>
                                <div class="row g-3">
                                    <?php foreach ($lpFields as $lpName => $lpField): $lpId = 'landing-' . str_replace('_', '-', $lpName); ?>
                                        <div class="col-sm-6 col-lg-4">
                                            <?php if (isset($lpField['options'])): ?>
                                                <label class="form-label" for="<?= $lpId ?>"><?= $lpE($lpField['label']) ?></label>
                                                <select class="form-select" id="<?= $lpId ?>" name="<?= $lpE($lpName) ?>" aria-describedby="<?= $lpId ?>-hint">
                                                    <option value="">Standard</option>
                                                    <?php foreach ($lpField['options'] as $lpValue => $lpLabel): ?>
                                                        <option value="<?= $lpE($lpValue) ?>"<?= $lpDesign[$lpName] === (string) $lpValue ? ' selected' : '' ?>><?= $lpE($lpLabel) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <div class="form-hint" id="<?= $lpId ?>-hint">Standard: <?= $lpE($lpField['default']) ?>.</div>
                                            <?php elseif (isset($lpField['max'])): ?>
                                                <?= $lpInput($lpName, $lpField['label'], $lpDesign[$lpName], 'Leer: ' . $lpField['default'] . '. Höchstens ' . $lpField['max'] . '.', 'min="0" max="' . $lpField['max'] . '"', 'number') ?>
                                            <?php else: ?>
                                                <label class="form-label" for="<?= $lpId ?>"><?= $lpE($lpField['label']) ?></label>
                                                <div class="d-flex gap-2">
                                                    <input class="form-control" type="text" id="<?= $lpId ?>" name="<?= $lpE($lpName) ?>" value="<?= $lpE($lpDesign[$lpName]) ?>" maxlength="7" pattern="#[0-9a-fA-F]{6}" title="# und sechs Stellen aus 0 bis 9 und a bis f" spellcheck="false" autocomplete="off" data-color-field="<?= $lpE($lpField['label']) ?>" aria-describedby="<?= $lpId ?>-hint">
                                                </div>
                                                <div class="form-hint" id="<?= $lpId ?>-hint">Leer: <?= $lpE($lpField['default']) ?>.</div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </fieldset>
                        <?php endforeach; ?>
                    </div>
                    <div class="card-footer"><button type="submit" class="btn btn-primary">Speichern</button></div>
                </form>

            <?php elseif ($lpTab === 'plugins'): ?>
                <div class="card-body border-bottom">
                    <p class="mb-0">Ein Plugin kann einen Bereich der Landingpage ersetzen. Je Bereich gilt ein Plugin; eine neue Zuordnung löst die bisherige ab.</p>
                </div>
                <?php foreach ((array) ($data['pluginCards'] ?? []) as $lpPlugin): ?>
                    <form method="post" class="card-body border-bottom">
                        <?= $lpHidden('save_plugin', ['plugin_id' => $lpPlugin['id']]) ?>
                        <h2 class="h3 mb-1"><?= $lpE($lpPlugin['title']) ?></h2>
                        <?php if ($lpPlugin['description'] !== ''): ?><p class="text-secondary"><?= $lpE($lpPlugin['description']) ?></p><?php endif; ?>
                        <?php if (!$lpPlugin['ready']): ?>
                            <p class="mb-0">Das Plugin ist angemeldet, liefert aber keinen Inhalt für die Landingpage.</p>
                        <?php else: ?>
                            <fieldset class="mb-3">
                                <legend class="form-label">Ersetzt</legend>
                                <?php foreach ($lpPlugin['targets'] as $lpTarget): ?>
                                    <label class="form-check">
                                        <input type="checkbox" name="areas[]" class="form-check-input" value="<?= $lpE($lpTarget['slug']) ?>"<?= $lpTarget['assigned'] ? ' checked' : '' ?>>
                                        <span class="form-check-label"><?= $lpE($lpTarget['label']) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                            <button type="submit" class="btn btn-primary">Speichern</button>
                        <?php endif; ?>
                    </form>
                <?php endforeach; ?>

            <?php elseif ($lpTab === 'reset'): ?>
                <?php
                $lpBackup = is_array($data['backup'] ?? null) ? $data['backup'] : null;
                $lpPreview = (array) ($data['preview'] ?? []);
                $lpDesignCount = (int) ($lpPreview['design'] ?? 0);
                $lpContentCount = array_sum($lpPreview) - $lpDesignCount;
                $lpParts = [];
                foreach (['header' => ['ein Feld im Kopf', '%d Felder im Kopf'], 'cards' => ['eine Karte', '%d Karten'], 'content' => ['ein Feld im Inhalt', '%d Felder im Inhalt'], 'footer' => ['ein Feld im Fuß', '%d Felder im Fuß']] as $lpKey => [$lpOne, $lpMany]) {
                    if (($lpPreview[$lpKey] ?? 0) > 0) {
                        $lpParts[] = $lpPreview[$lpKey] === 1 ? $lpOne : sprintf($lpMany, $lpPreview[$lpKey]);
                    }
                }
                ?>
                <?php if ($lpBackup !== null): ?>
                    <div class="card-body border-bottom">
                        <h2 class="h3">Entferntes zurückholen</h2>
                        <p><?= $lpBackup['reason'] === 'update'
                            ? 'Das Datenbank-Update hat mitgelieferte Texte, Karten und Gestaltungswerte früherer Versionen entfernt, die du nie geändert hattest.'
                            : 'Der letzte entfernte Inhalt ist noch gesichert.' ?>
                            Stand <?= $lpE(date('d.m.Y, H:i', (int) strtotime($lpBackup['created_at']))) ?> Uhr, <?= $lpBackup['count'] === 1 ? 'eine Angabe' : (int) $lpBackup['count'] . ' Angaben' ?>.
                            Felder, die du inzwischen neu ausgefüllt hast, bleiben. Das geht einmal.</p>
                        <div class="d-flex flex-wrap gap-2">
                            <form method="post"><?= $lpHidden('restore') ?><button type="submit" class="btn">Zurückholen</button></form>
                            <form method="post"><?= $lpHidden('discard_backup') ?><button type="submit" class="btn btn-outline-danger">Sicherung löschen</button></form>
                        </div>
                    </div>
                <?php endif; ?>
                <form method="post" class="card-body">
                    <?= $lpHidden('clear') ?>
                    <?php if ($lpContentCount + $lpDesignCount === 0): ?>
                        <p class="mb-0">Die Landingpage ist leer. Es gibt nichts zu entfernen.</p>
                    <?php else: ?>
                        <h2 class="h3">Landingpage leeren?</h2>
                        <p><?= $lpParts === [] ? 'Inhalte sind keine gespeichert.' : 'Entfernt ' . ($lpContentCount === 1 ? 'wird ' : 'werden ') . $lpE(implode(', ', $lpParts)) . ', auch deine eigenen Eingaben.' ?>
                            Vorher wird alles gesichert und lässt sich hier einmal zurückholen.<?= $lpBackup !== null ? ' Die vorhandene Sicherung wird dabei ersetzt.' : '' ?></p>
                        <?php if ($lpDesignCount > 0): ?>
                            <label class="form-check mb-3">
                                <input type="checkbox" class="form-check-input" name="with_design" value="1"<?= $lpContentCount === 0 ? ' required' : '' ?>>
                                <span class="form-check-label">Auch die Gestaltung entfernen (<?= $lpDesignCount === 1 ? 'eine Angabe' : $lpDesignCount . ' Angaben' ?>)</span>
                            </label>
                        <?php endif; ?>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-danger">Landingpage leeren</button>
                            <a class="btn" href="/admin/landing-page">Abbrechen</a>
                        </div>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($lpTab === 'content'): ?>
            <?php
            // Dasselbe Formular für neue und vorhandene Karten.
            $lpCardForm = static function (array $card) use ($lpE, $lpHidden): void {
                $id = (int) ($card['id'] ?? 0);
                $field = 'landing-card-' . $id;
                ?>
                <form method="post" class="mt-3">
                    <?= $lpHidden('save_feature', $id > 0 ? ['feature_id' => $id] : []) ?>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label required" for="<?= $field ?>-title">Titel</label>
                            <input class="form-control" type="text" id="<?= $field ?>-title" name="title" required maxlength="80" value="<?= $lpE($card['title'] ?? '') ?>">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label" for="<?= $field ?>-icon">Symbol</label>
                            <input class="form-control" type="text" id="<?= $field ?>-icon" name="icon" maxlength="16" value="<?= $lpE($card['icon'] ?? '') ?>" aria-describedby="<?= $field ?>-icon-hint">
                            <div class="form-hint" id="<?= $field ?>-icon-hint">Ein Zeichen. Leer: keins.</div>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label" for="<?= $field ?>-order">Reihenfolge</label>
                            <input class="form-control" type="number" id="<?= $field ?>-order" name="sort_order" min="1" max="999" value="<?= $lpE($card['sort_order'] ?? '') ?>" aria-describedby="<?= $field ?>-order-hint">
                            <div class="form-hint" id="<?= $field ?>-order-hint"><?= $id > 0 ? 'Leer: bleibt.' : 'Leer: ans Ende.' ?></div>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="<?= $field ?>-text">Beschreibung</label>
                            <textarea class="form-control" id="<?= $field ?>-text" name="description" rows="3" maxlength="500"><?= $lpE($card['description'] ?? '') ?></textarea>
                        </div>
                        <div class="col-12"><button type="submit" class="btn btn-primary"><?= $id > 0 ? 'Karte speichern' : 'Karte anlegen' ?></button></div>
                    </div>
                </form>
                <?php
            };
            ?>
            <div class="card mt-4">
                <div class="card-header"><h2 class="card-title">Karten</h2></div>
                <?php if ($lpCards === []): ?>
                    <div class="card-body"><p class="text-secondary mb-0">Noch keine Karten.</p></div>
                <?php else: ?>
                    <?php
                    $bulkBar = $data['bulk'];
                    $bulkUrl = '/admin/landing-page';
                    $bulkAll = '';
                    require __DIR__ . '/../partials/bulk-bar.php';
                    ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($lpCards as $lpCard): $lpCardId = (int) $lpCard['id']; $lpCardName = $lpCard['title'] !== '' ? $lpCard['title'] : 'Karte ohne Titel'; ?>
                            <div class="list-group-item">
                                <div class="d-flex gap-3">
                                    <div><?= $bulkBar->checkbox((string) $lpCardId, $lpCardName) ?></div>
                                    <div class="flex-fill text-break">
                                        <h3 class="h4 mb-1"><?= $lpE(trim($lpCard['icon'] . ' ' . $lpCardName)) ?></h3>
                                        <?php if (trim(strip_tags($lpCard['description'])) !== ''): ?><p class="text-secondary mb-2"><?= $lpE(strip_tags($lpCard['description'])) ?></p><?php endif; ?>
                                        <details>
                                            <summary>Bearbeiten</summary>
                                            <?php $lpCardForm($lpCard); ?>
                                            <form method="post" class="mt-3" data-confirm-title="Karte löschen?" data-confirm-message="<?= $lpE('„' . $lpCardName . '“ wird gelöscht. Das lässt sich nicht rückgängig machen.') ?>" data-confirm-text="Löschen" data-confirm-class="btn-danger">
                                                <?= $lpHidden('delete_feature', ['feature_id' => $lpCardId]) ?>
                                                <button type="submit" class="btn btn-outline-danger btn-sm">Karte löschen</button>
                                            </form>
                                        </details>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="card-body<?= $lpCards === [] ? '' : ' border-top' ?>">
                    <details>
                        <summary class="btn"><?= $lpCards === [] ? 'Erste Karte anlegen' : 'Karte hinzufügen' ?></summary>
                        <?php $lpCardForm([]); ?>
                    </details>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
