<?php
declare(strict_types=1);
if (!defined('ABSPATH')) exit;
if (!defined('CMS_ADMIN_PERFORMANCE_VIEW')) exit;

/**
 * Karte „Ladeverhalten“ der Performance-Einstellungen (4.4.0, V44-08 und V50-64).
 *
 * @var array<string, string> $settings
 * @var string $csrfToken
 */

use CMS\Http\PublicPageOptimizer;
use CMS\Services\EditorJs\EmbedProviders;
use CMS\Services\Performance\CriticalCssService;

$ldEsc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$ldTheme = \CMS\ThemeManager::instance()->getActiveThemeSlug();
$ldOverview = CriticalCssService::getInstance()->overview();
$ldPending = CriticalCssService::getInstance()->hasPending();
$ldLinkOnly = explode(',', (string) ($settings['perf_embeds_link_only'] ?? ''));
$ldKb = static fn (int $bytes): string => number_format($bytes / 1024, 1, ',', '.') . ' KB';
?>
<form method="post" class="card mb-4 mt-4" id="ladeverhalten">
    <input type="hidden" name="csrf_token" value="<?php echo $ldEsc($csrfToken ?? ''); ?>">
    <input type="hidden" name="action" value="save_loading_settings">
    <div class="card-header"><h3 class="card-title">Ladeverhalten</h3></div>
    <div class="card-body">
        <fieldset class="mb-4">
            <legend class="h4">Kritisches CSS</legend>
            <label class="form-check form-switch">
                <input class="form-check-input" type="checkbox" name="perf_critical_css" value="1"<?php echo ($settings['perf_critical_css'] ?? '0') === '1' ? ' checked' : ''; ?>>
                <span class="form-check-label">Benötigte Regeln im Seitenkopf ausgeben, vollständige Stylesheets danach laden</span>
            </label>
            <div class="form-hint mb-3">Die Seite erscheint früher, das HTML wird dafür größer. Das CMS merkt sich beim Aufruf, welche Klassen eine Vorlage nutzt, und erzeugt daraus stündlich die Kurzfassungen.</div>
            <?php if ($ldTheme !== PublicPageOptimizer::RELEASED_THEME): ?>
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="perf_critical_css_release" value="1"<?php echo in_array($ldTheme, PublicPageOptimizer::lines((string) ($settings['perf_critical_css_themes'] ?? '')), true) ? ' checked' : ''; ?>>
                    <span class="form-check-label">Für das aktive Theme „<?php echo $ldEsc($ldTheme); ?>“ freigeben</span>
                </label>
                <div class="form-hint mb-3">Ohne Freigabe bleibt kritisches CSS bei diesem Theme aus. Nach dem Einschalten Startseite, Beitrag und Menü am Handy und am Rechner ansehen.</div>
            <?php endif; ?>
            <label class="form-label" for="fld-perf_critical_css_keep">Immer behalten</label>
            <textarea class="form-control font-monospace" id="fld-perf_critical_css_keep" name="perf_critical_css_keep" rows="3" spellcheck="false" placeholder=".menu-*&#10;#overlay"><?php echo $ldEsc($settings['perf_critical_css_keep'] ?? ''); ?></textarea>
            <div class="form-hint">Je Zeile eine Klasse, ID oder ein Element, das erst ein Skript einfügt; * ist ein Platzhalter. Übliche Zustände wie <code>.is-*</code>, <code>.active</code> oder <code>.open</code> bleiben ohnehin.</div>
        </fieldset>

        <fieldset class="mb-4">
            <legend class="h4">Skripte verzögern</legend>
            <label class="form-label" for="fld-perf_delay_js">Teile der Skriptadresse</label>
            <textarea class="form-control font-monospace" id="fld-perf_delay_js" name="perf_delay_js" rows="3" spellcheck="false" placeholder="plugins/mein-chat/"><?php echo $ldEsc($settings['perf_delay_js'] ?? ''); ?></textarea>
            <div class="form-hint mb-3">Je Zeile ein Skript. Es lädt erst bei der ersten Eingabe, beim Scrollen oder nach der Wartezeit. Nur für Skripte, die beim Aufbau der Seite nichts zeigen. Skripte, die auf eine Einwilligung warten, bleiben davon unberührt.</div>
            <label class="form-label" for="fld-perf_delay_js_timeout">Wartezeit nach dem Laden (Sekunden)</label>
            <input type="number" class="form-control" id="fld-perf_delay_js_timeout" name="perf_delay_js_timeout" min="1" max="30" required value="<?php echo (int) ($settings['perf_delay_js_timeout'] ?? 5); ?>">
        </fieldset>

        <fieldset class="mb-4">
            <legend class="h4">Einbettungen</legend>
            <label class="form-label" for="fld-perf_embeds_mode">Videos und Karten fremder Anbieter</label>
            <select class="form-select mb-2" id="fld-perf_embeds_mode" name="perf_embeds_mode">
                <option value="click">Zwei-Klick: Platzhalter, Laden nach Klick oder Einwilligung</option>
                <option value="link"<?php echo ($settings['perf_embeds_mode'] ?? 'click') === 'link' ? ' selected' : ''; ?>>Nur Link zum Anbieter</option>
            </select>
            <div class="form-label mt-3">Immer nur als Link</div>
            <?php foreach (EmbedProviders::CATALOG as $ldProvider => $ldInfo): ?>
                <label class="form-check form-check-inline">
                    <input class="form-check-input" type="checkbox" name="perf_embeds_link_only[]" value="<?php echo $ldEsc($ldProvider); ?>"<?php echo in_array($ldProvider, $ldLinkOnly, true) ? ' checked' : ''; ?>>
                    <span class="form-check-label"><?php echo $ldEsc($ldInfo['name']); ?></span>
                </label>
            <?php endforeach; ?>
            <div class="form-hint mb-3">Gespeicherte Inhalte ändern sich nicht. Eigene Videos sind nicht betroffen.</div>
            <div class="row g-3">
                <?php foreach (['peertube' => ['PeerTube-Server', 'video.example.org'], 'sharepoint' => ['SharePoint für Microsoft Stream', 'firma.sharepoint.com']] as $ldOwn => [$ldOwnLabel, $ldOwnExample]): $ldOwnKey = EmbedProviders::HOST_OPTIONS[$ldOwn]; ?>
                <div class="col-md-6">
                    <label class="form-label" for="fld-<?php echo $ldOwnKey; ?>"><?php echo $ldEsc($ldOwnLabel); ?></label>
                    <textarea class="form-control font-monospace" id="fld-<?php echo $ldOwnKey; ?>" name="<?php echo $ldOwnKey; ?>" rows="2" spellcheck="false" placeholder="<?php echo $ldEsc($ldOwnExample); ?>"><?php echo $ldEsc($settings[$ldOwnKey] ?? ''); ?></textarea>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="form-hint">Je Zeile ein Server, dessen Videos eingebettet werden dürfen. Videos aus Microsoft 365 sieht nur, wer dort die Berechtigung hat.</div>
        </fieldset>

        <fieldset>
            <legend class="h4">Seiten vorab laden</legend>
            <label class="form-check form-switch">
                <input class="form-check-input" type="checkbox" name="perf_prefetch" value="1"<?php echo ($settings['perf_prefetch'] ?? '0') === '1' ? ' checked' : ''; ?>>
                <span class="form-check-label">Verlinkte Seiten laden, sobald der Mauszeiger auf dem Link steht</span>
            </label>
            <div class="form-hint">Nur für Besucher ohne Anmeldung und nur in Browsern, die es unterstützen (Chrome, Edge). Konto, Bestellung, Downloads, Suche und Links mit Parametern sind ausgenommen. Vorabrufe zählen nicht als Aufruf; öffnet der Besucher die vorab geladene Seite, fehlt dieser Aufruf in der Statistik.</div>
        </fieldset>
    </div>
    <div class="card-footer"><button type="submit" class="btn btn-primary">Ladeverhalten speichern</button></div>
</form>

<?php if (($settings['perf_critical_css'] ?? '0') === '1'): ?>
<div class="card mb-4" id="kritisches-css">
    <div class="card-header"><h3 class="card-title">Kritisches CSS: Stand</h3></div>
    <div class="card-body">
        <?php if ($ldOverview === []): ?>
            <p class="text-secondary mb-0"><?php echo $ldPending ? 'Seiten sind erfasst. Die Kurzfassungen entstehen mit dem nächsten stündlichen Lauf oder sofort über den Knopf.' : 'Noch keine Seite erfasst. Die Website dafür einmal abgemeldet aufrufen.'; ?></p>
        <?php elseif ($ldPending): ?>
            <p class="text-secondary mb-0">Neue Seiten sind erfasst und fließen in den nächsten Lauf ein.</p>
        <?php else: ?>
            <p class="text-secondary mb-0">Alle erfassten Seiten sind verarbeitet.</p>
        <?php endif; ?>
    </div>
    <?php if ($ldOverview !== []): ?>
        <div class="table-responsive"><table class="table table-vcenter card-table">
            <thead><tr><th>Theme und Vorlage</th><th>Stylesheets</th><th>Im Seitenkopf</th><th>Vollständig</th><th>Stand</th></tr></thead>
            <tbody>
            <?php foreach ($ldOverview as $ldRow): ?>
                <tr>
                    <td><?php echo $ldEsc(str_replace('--', ' · ', $ldRow['key'])); ?></td>
                    <td><?php echo $ldRow['sheets']; ?></td>
                    <td><?php echo $ldKb($ldRow['critical']); ?></td>
                    <td><?php echo $ldKb($ldRow['full']); ?></td>
                    <td><?php echo $ldEsc(date('d.m.Y H:i', $ldRow['updated_at'])); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
    <div class="card-footer d-flex gap-2">
        <?php foreach (['generate_critical_css' => ['Jetzt erzeugen', 'btn-primary'], 'clear_critical_css' => ['Verwerfen', 'btn-outline-secondary']] as $ldAction => [$ldLabel, $ldClass]): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo $ldEsc($csrfToken ?? ''); ?>">
                <input type="hidden" name="action" value="<?php echo $ldAction; ?>">
                <button type="submit" class="btn <?php echo $ldClass; ?>"><?php echo $ldLabel; ?></button>
            </form>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
