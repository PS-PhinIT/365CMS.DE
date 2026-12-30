<?php
/**
 * Audit 4.2.0 (AP-14), Nachtrag 13.12.2026: Seiten mit Inhalt (Beitrag mit allen Blocktypen, Downloads, Wissensdatenbank,
 * Community, Newsletter), weitere Admin- und Mitgliederseiten und Fokusrahmen außerhalb der Formulare. Die Befunde stammen
 * aus einem Browserlauf (axe-core, WCAG 2.0 bis 2.2 A/AA, 320 und 1280 px, hell und dunkel); hier stehen die
 * Quelltextverträge und Kontrastrechnungen, die ohne Browser und Datenbank laufen.
 * Nutzt a11yContrast() und a11yMixWithBlack() aus a11y-contrast.php. Wird von TESTS/functions/run.php eingebunden.
 */

declare(strict_types=1);

/** Datei unterhalb von CMS/ mit Unix-Zeilenenden. */
function a11yPagesRead(string $relative): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/' . $relative));
}

T::run('AP-14 Nachtrag: Theme-Fuß nur über .site-footer, Fokus von „Nach oben“ und Newsletter-Feld sichtbar (TMP-AP14-8, TMP-AP14-9)', static function (): void {
    $style = a11yPagesRead('themes/cms-default/style.css');
    // Kein nackter Elementselektor `footer` am Regelanfang: er färbte <footer> in Karten (Wissensdatenbank, Community) dunkel
    // und machte die Rechtslinks im Mitgliederbereich hellgrau auf Weiß (2,8:1).
    T::check(preg_match('/(^|[}\n,])\s*footer\s*[,{]/', $style) !== 1, 'style.css: kein nackter Selektor „footer“');
    T::check(str_contains(a11yPagesRead('themes/cms-default/footer.php'), '<footer class="site-footer">'), 'footer.php: Seitenfuß trägt die Klasse site-footer');
    $functions = a11yPagesRead('themes/cms-default/functions.php');
    T::check(!str_contains($functions, "'footer, .site-footer") && !str_contains($functions, "'footer a, "), 'functions.php: Customizer-Ausgabe ohne nackten Selektor „footer“');

    T::check(str_contains($style, '.scroll-top:focus-visible { outline: 2px solid var(--accent-text, var(--accent));'), '„Nach oben“: Fokusrahmen in --accent-text (#c0862a lag bei 2,9:1)');
    preg_match('/--accent-text:\s*(#[0-9a-fA-F]{6})/', $style, $accent);
    foreach (['#f7f6f2', '#ffffff'] as $surface) {
        T::check(isset($accent[1]) && a11yContrast($accent[1], $surface) >= 3.0, sprintf('Fokusrahmen %s auf %s: %.2f:1 (Soll 3:1)', $accent[1] ?? '?', $surface, isset($accent[1]) ? a11yContrast($accent[1], $surface) : 0.0));
    }
    T::check(!str_contains(a11yPagesRead('themes/cms-default/partials/newsletter.php'), 'outline:none'), 'Newsletter-Feld im Theme ohne outline:none');

    $editorCss = a11yPagesRead('assets/css/editorjs-content.css');
    T::check(preg_match('/\.editorjs-embed__frame:focus-within \{\s*outline: 2px solid var\(--accent-text/', $editorCss) === 1, 'Einbettung: Rahmen zeigt den Fokus, solange er im iframe liegt');
    T::check(preg_match('/\.editorjs-table:focus-visible \{\s*outline: 2px solid var\(--accent-text/', $editorCss) === 1, 'Tabellenbereich: sichtbarer Fokus');

    $theme = a11yPagesRead('themes/cms-default/js/theme.js');
    T::check(str_contains($theme, 'function setBackgroundInert(on)') && str_contains($theme, 'setBackgroundInert(true);') && str_contains($theme, 'if (mobileNavClose) mobileNavClose.focus();'), 'Mobiles Menü: Rest der Seite inert, Fokus springt in das Menü');
    T::check(str_contains($theme, 'setBackgroundInert(false);') && str_contains($theme, 'navToggle.focus()'), 'Mobiles Menü: beim Schließen wieder aktiv, Fokus zurück auf den Auslöser');
});

T::run('AP-14 Nachtrag: Editor.js-Ausgabe (Checkliste, Tabelle, Bildunterschrift) barrierearm (TMP-AP14-10)', static function (): void {
    $html = \CMS\Services\EditorJsRenderer::getInstance()->render(['blocks' => [
        ['type' => 'checklist', 'data' => ['items' => [['text' => 'Erledigt', 'checked' => true], ['text' => 'Offen', 'checked' => false]]]],
        ['type' => 'table', 'data' => ['withHeadings' => true, 'content' => [['Kopf', 'Wert'], ['a', 'b']]]],
        ['type' => 'table', 'data' => ['content' => [['c', 'd']]]],
    ]]);
    T::check(preg_match_all('#<label class="editorjs-checklist__label"><input type="checkbox" disabled( checked)?><span>#', $html) === 2, 'Checkliste: Kästchen im <label>, der Text benennt es');
    T::check(str_contains($html, '<div class="editorjs-block editorjs-table" tabindex="0" role="region" aria-label="Tabelle"><table>'), 'Tabelle: Scrollbereich fokussierbar und benannt');
    T::check(str_contains($html, 'aria-label="Tabelle 2"'), 'Zweite Tabelle mit eigenem Namen (Landmarken eindeutig)');

    $css = a11yPagesRead('assets/css/editorjs-content.css');
    T::check(preg_match('/(^|[\s;{])color:[^;]*#64748b/', $css) !== 1, 'editorjs-content.css: keine Schrift in #64748b mehr (4,4:1 auf #f7f6f2)');
    T::check(preg_match('/\.editorjs-table th \{[^}]*color: var\(--text-primary, var\(--ink, #1e293b\)\);/s', $css) === 1, 'Tabellenkopf mit eigener Textfarbe (Theme setzte Weiß auf #f8fafc, 1,03:1)');
    T::check(a11yContrast('#596373', '#f7f6f2') >= 4.5, 'Ersatzfarbe #596373 auf #f7f6f2 erreicht 4,5:1');

    $photoswipe = a11yPagesRead('assets/js/photoswipe-init.js');
    T::check(str_contains($photoswipe, "wrapper.setAttribute('aria-label',") && str_contains($photoswipe, "'Bild vergrößern'"), 'Lightbox-Link ohne Alternativtext erhält einen Namen');
});

T::run('AP-14 Nachtrag: Downloads und Wissensdatenbank erreichen 4,5:1, Namen passen zum sichtbaren Text (TMP-AP14-11)', static function (): void {
    $downloads = a11yPagesRead('assets/css/downloads.css');
    T::check(preg_match('/:is\(\.cms-dl, \.cms-dl-single\) a\.cms-dl__button,\s*:is\(\.cms-dl, \.cms-dl-single\) a\.cms-dl__button:hover,\s*:is\(\.cms-dl, \.cms-dl-single\) a\.cms-dl__button:focus-visible \{\s*color: var\(--cms-dl-accent-contrast\);/', $downloads) === 1, 'Download-Schaltfläche behält ihre Schriftfarbe gegen „.page-content a“ (1,1:1)');
    T::check(preg_match('/\.cms-dl__button-meta \{[^}]*opacity/s', $downloads) !== 1, 'Größenangabe auf der Schaltfläche ohne Transparenz (4,2:1)');

    $renderer = a11yPagesRead('core/Services/Downloads/DownloadRenderer.php');
    T::check(str_contains($renderer, "'aria_label_sized' =>") && str_contains($renderer, "TranslationService::forRequest('downloads.aria.download_sized')"), 'DownloadRenderer liefert einen Namen mit sichtbarer Größe');
    T::check(str_contains(a11yPagesRead('views/partials/download/featured.php'), "(string) \$dl['aria_label_sized']"), 'Große Schaltfläche nutzt den Namen mit Größe');
    T::check(str_contains(a11yPagesRead('views/partials/download/button.php'), "\$ariaLabel = \$meta !== []\n    ? (string) \$dl['button_label'] . ' ' . implode(' · ', \$meta)"), 'Schaltfläche mit Dateiname und Größe: Name beginnt mit dem sichtbaren Text');
    foreach (['de', 'en'] as $lang) {
        $yaml = a11yPagesRead('lang/' . $lang . '.yaml');
        T::check(str_contains($yaml, '"downloads.aria.download_sized":') && str_contains($yaml, '"editorjs.table.region":'), $lang . '.yaml: neue Schlüssel vorhanden');
    }

    $kbCss = a11yPagesRead('assets/css/knowledgebase-public.css') . a11yPagesRead('assets/css/knowledgebase-tooltip.css');
    T::check(preg_match('/(^|[\s;{])color: var\(--kb-accent, #0d9488\);/', $kbCss) !== 1, 'Wissensdatenbank: Akzent nicht mehr unverändert als Textfarbe (#0d9488 = 3,5:1)');
    T::check(substr_count($kbCss, 'color-mix(in srgb, var(--kb-accent, #0d9488) 78%, #000)') >= 5, 'Wissensdatenbank: Textfarbe aus 78 % Akzent und Schwarz');
    foreach (['#ffffff', '#f7f6f2', '#f0fdfa'] as $surface) {
        $mixed = a11yMixWithBlack('#0d9488', 78);
        T::check(a11yContrast($mixed, $surface) >= 4.5, sprintf('Akzent-Mischung %s auf %s: %.2f:1', $mixed, $surface, a11yContrast($mixed, $surface)));
    }
    $tooltip = a11yPagesRead('assets/js/knowledgebase-tooltip.js');
    T::check(substr_count($tooltip, 'tooltip.hidden = true;') === 2 && str_contains($tooltip, 'tooltip.hidden = false;'), 'Tooltip ist ohne Inhalt verborgen (aria-tooltip-name)');

    foreach (['views/knowledgebase/archive.php', 'views/knowledgebase/single.php', 'views/newsletter/page.php', 'views/newsletter/issue.php', 'views/newsletter/action.php'] as $view) {
        T::check(preg_match('/<main\s/', a11yPagesRead($view)) !== 1, $view . ': kein zweites <main> im Theme-Inhalt');
    }
    T::check(str_contains(a11yPagesRead('lang/de.yaml'), '"downloads.archive.categories": "Download-Kategorien"'), 'Navigation der Download-Kategorien unterscheidet sich von der Kategorieleiste des Themes');

    $community = a11yPagesRead('assets/css/community.css');
    T::check(str_contains($community, '.cms-community-posts { display: grid; grid-template-columns: minmax(0, 1fr);'), 'Community: Beitragsraster schrumpft bei 320 px (lange Codezeilen, +109 px)');
    T::check(str_contains($community, '.cms-community-post__body pre { overflow: auto; white-space: pre-wrap;'), 'Community: Codeblöcke brechen um');
});

T::run('AP-14 Nachtrag: Tabler-Statusfarben im Admin und Mitgliederbereich erreichen 4,5:1 (TMP-AP14-12)', static function (): void {
    $shared = a11yPagesRead('assets/css/a11y-contrast.css');
    // Tabler-Grundfarben (CMS/assets/tabler) und Anteil vor Schwarz; Text auf den hellsten und dunkelsten gemessenen Flächen,
    // gefüllte Flächen gegen weiße Schrift.
    $text = ['warning' => ['#f59f00', 55], 'orange' => ['#f76707', 62], 'azure' => ['#4299e1', 62], 'info' => ['#4299e1', 62], 'cyan' => ['#17a2b8', 62], 'teal' => ['#0ca678', 62], 'lime' => ['#74b816', 62], 'danger' => ['#d63939', 85]];
    foreach ($text as $variant => [$hex, $percent]) {
        T::check(preg_match('/\.text-' . $variant . '[^{]*\{\s*color: color-mix\(in srgb, var\(--tblr-' . $variant . '\) ' . $percent . '%, #000\) !important;/', $shared) === 1, '.text-' . $variant . ': ' . $percent . ' % Variante mit Schwarz');
        foreach (['#ffffff', '#f7f6f4', '#fbfaf9'] as $surface) {
            $mixed = a11yMixWithBlack($hex, $percent);
            T::check(a11yContrast($mixed, $surface) >= 4.5, sprintf('.text-%s %s auf %s: %.2f:1', $variant, $mixed, $surface, a11yContrast($mixed, $surface)));
        }
    }
    $fills = ['success' => ['#2fb344', 62], 'warning' => ['#f59f00', 55], 'info' => ['#4299e1', 62], 'orange' => ['#f76707', 62], 'danger' => ['#d63939', 85]];
    foreach ($fills as $variant => [$hex, $percent]) {
        T::check(preg_match('/:is\(\.badge, \.avatar\)[^{]*\.bg-' . $variant . '[^{]*:not\(\.text-dark\) \{ background-color: color-mix\(in srgb, var\(--tblr-' . $variant . '\) ' . $percent . '%, #000\) !important;( color: #fff !important;)? \}/', $shared) === 1, 'Abzeichen .bg-' . $variant . ': Fläche abgedunkelt');
        T::check(a11yContrast('#ffffff', a11yMixWithBlack($hex, $percent)) >= 4.5, sprintf('Weiß auf .bg-%s %s: %.2f:1', $variant, a11yMixWithBlack($hex, $percent), a11yContrast('#ffffff', a11yMixWithBlack($hex, $percent))));
    }
    // Tabler setzt auf Warnflächen dunkle Schrift; auf der abgedunkelten Fläche war „302“ bei den Weiterleitungen nicht lesbar.
    T::check(preg_match('/\.bg-warning, \.bg-yellow\):not\(\.text-dark\) \{[^}]*color: #fff !important; \}/', $shared) === 1, 'Abzeichen .bg-warning: Schrift weiß');
    T::check(str_contains($shared, '.btn-teal { --tblr-btn-variant: color-mix(in srgb, var(--tblr-teal) 62%, #000);'), 'Gefüllter Button btn-teal abgedunkelt (3,0:1)');
    T::check(a11yContrast('#ffffff', a11yMixWithBlack('#0ca678', 52)) >= 4.5, 'btn-teal im Hover (52 %) mit weißer Schrift über 4,5:1');
    T::check(preg_match('/\.btn-outline-success:not\(:hover\):not\(:focus\):not\(:active\):not\(\.active\) \{\s*color: color-mix\(in srgb, var\(--tblr-success\) 62%, #000\);/', $shared) === 1, 'btn-outline-success im Ruhezustand (2,4:1)');
    T::check(preg_match('/\.btn-ghost-danger:not\(:hover\):not\(:focus\):not\(:active\):not\(\.active\) \{\s*color: color-mix\(in srgb, var\(--tblr-danger\) 80%, #000\);/', $shared) === 1, 'btn-ghost-danger im Ruhezustand (4,5:1 knapp darunter)');
    T::check(preg_match('/:is\(\.alert-info, \.alert-azure[^)]*\) \{\s*--tblr-alert-color: color-mix\(in srgb, var\(--tblr-alert-variant-color\) 62%, #000\);/', $shared) === 1, 'Hinweisflächen info und azure: Text abgedunkelt (2,8:1)');
    T::check(preg_match('/\.subheader \{\s*color: var\(--cms-a11y-muted\);/', $shared) === 1, '.subheader in --cms-a11y-muted (4,4:1)');
    T::check(preg_match('/\.bg-light-lt \{ color: var\(--tblr-body-color\) !important; \}/', $shared) === 1, '.bg-light-lt mit dunkler Schrift (weiß auf weiß)');
    T::check(preg_match('/\.avatar:not\(\[class\*="bg-"\]\) \{\s*color: var\(--cms-a11y-muted\);/', $shared) === 1, 'Avatar ohne Farbklasse in --cms-a11y-muted');
    T::check(str_contains($shared, ':is(p, li, dd, .small, .form-hint, .text-secondary, .text-muted, .alert) > a:not([class]) {') && str_contains($shared, 'text-decoration: underline;'), 'Textlinks ohne Klasse unterstrichen (link-in-text-block)');
});

T::run('AP-14 Nachtrag: Admin-Hilfstexte, Editor und Autorenavatare erreichen 4,5:1 (TMP-AP14-12)', static function (): void {
    $admin = a11yPagesRead('assets/css/admin.css');
    foreach (['.content-entity-card-subtitle', '.admin-section-toolbar__meta', '.cms-editor-commandbar__title span', '.admin-request-kpi-grid .admin-request-kpi .subheader'] as $selector) {
        T::check(preg_match('/' . preg_quote($selector, '/') . ' \{[^}]*color: var\(--cms-a11y-muted, #596373\);/s', $admin) === 1, $selector . ' in --cms-a11y-muted');
    }
    T::check(preg_match('/\.content-listing-id-badge \{[^}]*color: #4b5563;/s', $admin) === 1 && a11yContrast('#4b5563', '#e5e7eb') >= 4.5, 'ID-Abzeichen #4b5563 auf #e5e7eb (vorher #6b7280, 3,9:1)');
    // Editor-Oberfläche seit 4.3.6 in editor-ui.css (lädt mit jedem Editor, auch im Mitgliederbereich; AJS-02).
    $editorUi = a11yPagesRead('assets/css/editor-ui.css');
    T::check(preg_match('/\.cms-editorjs-tool--gallery\) > \.cms-editorjs-floating-options \{[^}]*opacity: 1;/s', $editorUi) === 1, 'Editor: Optionen von Bild und Galerie im Ruhezustand deckend (0.2 = 1,4:1)');
    T::check(str_contains($editorUi, '.editorjs-holder .link-tool .link-tool__anchor {') && str_contains($editorUi, '.editorjs-holder .ce-stub__title,'), 'Editor: Link-Vorschau und Platzhalter in --cms-a11y-muted');
    T::check(str_contains(a11yPagesRead('assets/css/admin-tabler.css'), 'color: var(--cms-a11y-muted, #596373); /* #7b8ca4'), '.card-eyebrow in --cms-a11y-muted (3,2:1)');
    T::check(str_contains(a11yPagesRead('assets/css/admin-editorial-calendar.css'), ".cms-ecal__day.is-outside .cms-ecal__day-num {\n\tcolor: var(--cms-a11y-muted, #596373);"), 'Kalender: Tage außerhalb des Monats in --cms-a11y-muted');

    $customizer = a11yPagesRead('themes/cms-default/admin/customizer/partials/styles.php');
    T::check(str_contains($customizer, '.customizer-logo-preview-empty { color: #596373;') && str_contains($customizer, 'label.customizer-upload-button {') && str_contains($customizer, 'background: #1d4ed8; color: #fff;'), 'Customizer: Platzhalter und Upload-Schaltfläche über 4,5:1');
    T::check(a11yContrast('#ffffff', '#1d4ed8') >= 4.5 && a11yContrast('#596373', '#f8fafc') >= 4.5, 'Customizer-Farben rechnerisch über 4,5:1');

    // Autorenavatar: hsl(Farbton 45 % L) mit weißen Initialen, kleinster Kontrast über alle Farbtöne.
    foreach (['admin/views/posts/list.php', 'admin/views/pages/list.php'] as $view) {
        $source = a11yPagesRead($view);
        $found = preg_match('/background-color:hsl\(<\?(?:php echo|=) \$\w+Hue;? \?> 45% (\d+)%\)/', $source, $m) === 1;
        T::check($found, $view . ': Avatarfarbe gefunden');
        $lightness = $found ? (int) $m[1] : 100;
        $minimum = 21.0;
        for ($hue = 0; $hue < 360; $hue += 5) {
            $c = (1 - abs(2 * $lightness / 100 - 1)) * 0.45;
            $x = $c * (1 - abs(fmod($hue / 60, 2) - 1));
            $offset = $lightness / 100 - $c / 2;
            [$r, $g, $b] = match (intdiv($hue, 60)) { 0 => [$c, $x, 0], 1 => [$x, $c, 0], 2 => [0, $c, $x], 3 => [0, $x, $c], 4 => [$x, 0, $c], default => [$c, 0, $x] };
            $hex = sprintf('#%02x%02x%02x', (int) round(($r + $offset) * 255), (int) round(($g + $offset) * 255), (int) round(($b + $offset) * 255));
            $minimum = min($minimum, a11yContrast('#ffffff', $hex));
        }
        T::check($minimum >= 4.5, sprintf('%s: weiße Initialen auf allen Farbtönen mindestens %.2f:1 (Soll 4,5:1)', $view, $minimum));
    }
});

T::run('AP-14 Nachtrag: Admin-Bedienelemente mit Namen, Rollen und erreichbarem Fokus (TMP-AP14-13)', static function (): void {
    $login = a11yPagesRead('admin/views/themes/cms-loginpage.php');
    T::check(!str_contains($login, 'role="tablist"') && !str_contains($login, 'role="tabpanel"'), 'Login-Seite: Reiter ohne unvollständiges Tab-Muster (aria-required-children, listitem)');
    T::check(str_contains(a11yPagesRead('admin/views/plugins/list.php'), 'js-plugin-toggle-submit" type="checkbox" aria-label="'), 'Plugin-Schalter mit Namen');
    T::check(str_contains(a11yPagesRead('admin/views/users/roles.php'), 'title="Admin hat immer alle Rechte" aria-label="'), 'Rollenmatrix: Admin-Kästchen mit Namen');
    T::check(!str_contains(a11yPagesRead('admin/views/media/library.php'), 'media-row-quick-actions" aria-hidden="true"'), 'Medien: Schnellaktionen nicht vor Hilfsmitteln versteckt, obwohl fokussierbar');
    T::check(preg_match('/\.taxonomy-slide-panel \{[^}]*visibility: hidden;[^}]*\}\s*\.taxonomy-slide-panel\.is-open \{[^}]*visibility: visible;/s', a11yPagesRead('assets/css/admin.css')) === 1, 'Kategorien/Schlagwörter: geschlossenes Seitenpanel nicht per Tabulator erreichbar');
    foreach (['admin/views/partials/flash-alert.php', 'admin/views/dashboard/index.php'] as $view) {
        T::check(!str_contains(a11yPagesRead($view), '<a class="btn-close"'), $view . ': Schließen als <button> (aria-label auf Link ohne href)');
    }
    T::check(str_contains(a11yPagesRead('admin/views/seo/analytics.php'), "admin-cwv-hint-icon\"\n                                role=\"img\""), 'Hinweissymbol mit Rolle img');
    T::check(str_contains(a11yPagesRead('admin/views/settings/plugin-assignment.php'), 'aria-label="Keine Plugins in'), 'Plugin-Zuordnung: Name enthält den sichtbaren Text „Keine“');
    $builder = a11yPagesRead('assets/js/admin-form-builder.js');
    T::check(str_contains($builder, "summary.appendChild(document.createTextNode(' '));") && str_contains($builder, "(title + ' ' + metaNode.textContent).trim() + ', '"), 'Formular-Baukasten: Name beginnt mit dem sichtbaren Text');

    $editor = a11yPagesRead('assets/js/editor-init.js');
    foreach (["textarea.setAttribute('aria-label', 'Code');", "variant.setAttribute('aria-label', 'Art der Hinweisbox');", "upload.setAttribute('aria-label', 'Bilddatei hochladen');", "upload.setAttribute('aria-label', 'Bilddateien für die Galerie hochladen');"] as $needle) {
        T::check(str_contains($editor, $needle), 'Editor-Werkzeug: ' . $needle);
    }
    $content = a11yPagesRead('assets/js/admin-content-editor.js');
    T::check(!str_contains($content, "item.label + ' – ' + item.description"), 'Schnellleiste: kein aria-label abweichend vom sichtbaren „H2 Überschrift“');
    T::check(str_contains($content, 'function patchVendorBlockA11y(holder)') && str_contains($content, 'patchVendorBlockA11y(holder);'), 'Editor: Namen für iframe, Anhang und Akkordeon der Fremdpakete');

    // Ziehen ohne Alternative: Der Griff in der Tabellenverwaltung war fokussierbar, reagierte aber auf keine Taste (WCAG 2.1.1, 2.5.7).
    $tables = a11yPagesRead('assets/js/admin-site-tables.js');
    T::check(str_contains($tables, "tbody.addEventListener('keydown', function (event) {") && str_contains($tables, "event.key !== 'ArrowUp' && event.key !== 'ArrowDown'") && str_contains($tables, "onReorder(fromIndex, toIndex);\n            moved = tbody.children[toIndex];"), 'Tabellenverwaltung: Zeilen und Spalten per Pfeiltaste verschieben, Fokus folgt');
});

T::run('AP-14 Nachtrag: Scrollbereiche per Tastatur, Zielgröße, Speicherleiste und Reflow bei 320 px im Admin (TMP-AP14-13, TMP-AP14-14)', static function (): void {
    $script = a11yPagesRead('assets/js/a11y-scroll-regions.js');
    T::check(str_contains($script, "el.setAttribute('tabindex', '0');") && str_contains($script, "el.setAttribute('role', 'region');") && str_contains($script, 'uniqueName(regionName(el))'), 'Skript macht überlaufende Bereiche ohne Fokusziel fokussierbar und benennt sie eindeutig');
    T::check(str_contains(a11yPagesRead('admin/partials/footer.php'), "cms_asset_url('js/a11y-scroll-regions.js')"), 'Admin lädt a11y-scroll-regions.js');
    T::check(str_contains(a11yPagesRead('member/partials/footer.php'), "cms_asset_url('js/a11y-scroll-regions.js')"), 'Mitgliederbereich lädt a11y-scroll-regions.js');
    T::check(str_contains(a11yPagesRead('assets/css/a11y-contrast.css'), '[data-cms-scroll-region="1"]:focus-visible {'), 'Fokusrahmen für die Scrollbereiche');

    T::check(preg_match('/\.dashboard-context-detail-list a \{\s*display: inline-block;\s*min-height: 24px;/', a11yPagesRead('assets/css/admin-dashboard.css')) === 1, 'Dashboard: Prioritätenlinks mindestens 24 px hoch (WCAG 2.5.8)');

    $admin = a11yPagesRead('assets/css/admin.css');
    T::check(preg_match('/html:has\(\.sticky-footer, \.lp-card\.form-actions-card\) \{\s*scroll-padding-bottom: 7rem;/', $admin) === 1, 'Fokus verschwindet nicht hinter der klebenden Speicherleiste (WCAG 2.4.11)');
    T::check(preg_match('/@media \(max-width: 575\.98px\) \{\s*\.card-header \{\s*flex-wrap: wrap;/', $admin) === 1, 'Kartenköpfe brechen unter 576 px um');
    T::check(str_contains($admin, 'grid-template-columns: repeat(auto-fill, minmax(min(300px, 100%), 1fr));') && str_contains($admin, 'grid-template-columns: repeat(auto-fill, minmax(min(280px, 100%), 1fr));'), 'Gruppen- und Theme-Raster mit Spalten bis 100 % Breite');
    T::check(str_contains(a11yPagesRead('assets/css/admin-editorial-calendar.css'), "overflow-x: auto;\n\t/* Bezugsrahmen") && str_contains(a11yPagesRead('assets/css/admin-editorial-calendar.css'), "\tposition: relative;\n}"), 'Kalender: versteckte Tagestexte bleiben im Scrollbereich (776 px Seitenbreite)');
    T::check(str_contains(a11yPagesRead('themes/cms-default/admin/customizer/partials/styles.php'), '.customizer-content { flex: 1; min-width: 0; }'), 'Customizer: Inhalt schrumpft auf schmalen Schirmen');
});

T::run('AP-14 INFO-6: Rechtstexte-Ansicht mit Reitern nach WAI-ARIA und ohne Überbreite bei 320 px (Audit 4.2)', static function (): void {
    $view = a11yPagesRead('admin/views/legal/sites.php');
    preg_match_all('/<button\b[^>]*data-legal-profile-tab="(\w+)"[^>]*>/', $view, $tabs, PREG_SET_ORDER);
    T::same(['profile', 'contact', 'register', 'privacy', 'features'], array_column($tabs, 1), 'fünf Reiter im Rechtsprofil');
    foreach ($tabs as [$tag, $key]) {
        T::check(str_contains($tag, 'role="tab"') && str_contains($tag, 'id="legal-profile-tab-' . $key . '"') && preg_match('/aria-controls="legal-profile-panel-' . $key . '\b/', $tag) === 1 && str_contains($tag, 'aria-selected="'), 'Reiter „' . $key . '“: role=tab, id, aria-controls und aria-selected (aria-allowed-attr)');
        preg_match('/aria-controls="([^"]+)"/', $tag, $controls);
        foreach (explode(' ', $controls[1] ?? '') as $panelId) {
            T::check(preg_match('/<div [^>]*data-legal-profile-section="' . $key . '" id="' . preg_quote($panelId, '/') . '" role="tabpanel" aria-labelledby="legal-profile-tab-' . $key . '"/', $view) === 1, 'Bereich ' . $panelId . ' ist ein tabpanel mit Bezug auf seinen Reiter');
        }
    }
    T::same(substr_count($view, 'data-legal-profile-section="'), substr_count($view, 'role="tabpanel"'), 'jeder Bereich ist ein tabpanel');

    $script = a11yPagesRead('assets/js/admin-legal-sites.js');
    T::check(str_contains($script, "button.setAttribute('tabindex', isActive ? '0' : '-1');"), 'nur der aktive Reiter liegt in der Tab-Reihenfolge');
    foreach (["case 'ArrowRight':", "case 'ArrowLeft':", "case 'Home':", "case 'End':"] as $needle) {
        T::check(str_contains($script, $needle), 'Tastatur: ' . $needle);
    }

    $admin = a11yPagesRead('assets/css/admin.css');
    T::check(preg_match('/\.admin-legal-sites-global-save \.btn \{\s*white-space: normal;/', $admin) === 1, 'globaler Speichern-Button bricht um (scrollWidth 320 statt 352)');
    $editorUi = a11yPagesRead('assets/css/editor-ui.css'); // seit 4.3.6 (AJS-02)
    T::check(preg_match('/\.editorjs-holder \.cms-editorjs-tool > \* \{\s*min-width: 0;/', $editorUi) === 1 && preg_match('/\.editorjs-holder \.cms-editorjs-editable \{\s*overflow-wrap: anywhere;/', $editorUi) === 1, 'Editor.js-Grid: lange Wörter brechen um (Überschrift „Erklärung zur Barrierefreiheit“ bei 320 px)');
});

/** Regelblock eines Selektors (erster Treffer) aus einem Stylesheet, ohne Kommentare. */
function a11yPagesRule(string $css, string $selector): ?string
{
    $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
    return preg_match('/(?:^|\})\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/m', $css, $m) === 1 ? $m[1] : null;
}

T::run('NEW-AP14-01: Mitgliederkarten ohne Zeilenkürzung und Überlauf-Abschnitt aus dem Theme (Audit 4.2)', static function (): void {
    $member = a11yPagesRead('assets/css/member-dashboard.css');
    $p = a11yPagesRule($member, 'body.member-shell .card-body p') ?? '';
    T::check(str_contains($p, 'display: block;') && str_contains($p, '-webkit-line-clamp: unset;') && str_contains($p, 'line-clamp: none;') && str_contains($p, 'overflow: visible;'), 'Absätze in Karten: Theme-Kürzung auf drei Zeilen zurückgesetzt');
    T::check(str_contains(a11yPagesRule($member, 'body.member-shell .card') ?? '', 'overflow: visible;'), 'Karten schneiden keinen Inhalt ab (Theme: .card { overflow: hidden })');
    T::check(str_contains(a11yPagesRule($member, 'body.member-shell .card-footer') ?? '', 'display: block;'), 'Kartenfuß ohne Theme-Flexzeile (Hinweis unter dem Formular, text-end wirksam)');
    T::check(str_contains(a11yPagesRule($member, 'body.member-shell .table-responsive') ?? '', 'position: relative;'), 'Tabellen-Bildlauf hält versteckte Kopfzellentexte (kein Überlauf bei 320 px)');
    // Die Theme-Regeln, die zurückgesetzt werden, bestehen weiter (Beitragskarten).
    $theme = a11yPagesRead('themes/cms-default/style.css');
    T::check(str_contains($theme, '-webkit-line-clamp: 3') || str_contains($theme, '-webkit-line-clamp:3'), 'Theme kürzt Beitragskarten weiter auf drei Zeilen (Rücksetzung nötig)');
    $header = a11yPagesRead('member/partials/header.php');
    T::check(str_contains($header, "\$bodyClass = 'member-shell "), 'Mitglieder-Layout trägt die Klasse member-shell');
});

T::run('AP-14 WCAG 1.4.12: Textabstände ohne abgeschnittenen Text und ohne Überdeckung (Audit 4.2)', static function (): void {
    $member = a11yPagesRead('assets/css/member-dashboard.css');
    $nav = a11yPagesRule($member, 'body.member-shell .navbar-vertical[class*="navbar-expand"] .navbar-nav .nav-link-title') ?? '';
    T::check(str_contains($nav, 'white-space: normal;') && str_contains($nav, 'text-overflow: clip;') && str_contains($nav, 'overflow: visible;'), 'Mitglieder-Navigation: lange Einträge brechen um (Tabler: nowrap und …)');
    T::check(str_contains(a11yPagesRule($member, 'body.member-shell .card .btn') ?? '', 'white-space: normal;'), 'Mitgliederkarten: Buttons brechen um');

    $admin = a11yPagesRead('assets/css/admin.css');
    $col = a11yPagesRule($admin, '.page-header .row > .col') ?? '';
    T::check(str_contains($col, 'min-width: min-content;'), 'Admin-Seitenkopf: Titelspalte behält ihre Wortbreite, Aktionsbuttons rutschen darunter (/admin/forms bei 320 px)');
    T::check(preg_match('/@media \(max-width: 575\.98px\) \{\s*\.page-body \.card \.btn:not\(\.btn-icon\),\s*\.cms-main \.card \.btn:not\(\.btn-icon\) \{\s*white-space: normal;/', $admin) === 1, 'Admin bei schmalem Fenster: Buttons in Karten brechen um (/admin/seo-sitemap, /admin/roles; 4.3.5 auch Seiten ohne .page-body wie /admin/ai-translation, dort +4 px bei 320 px)');

    // 4.3.5: Menü-Editor, „Theme-Positionen“ bei 1.280 px – „Bearbeiten“ schrumpfte unter seine Textbreite und überdeckte den Positionsnamen.
    $location = a11yPagesRule($admin, '.menu-theme-location') ?? '';
    $locationText = a11yPagesRule($admin, '.menu-theme-location__text') ?? '';
    T::check(str_contains($location, 'flex-wrap: wrap;'), 'Menü-Editor: „Bearbeiten“ rutscht unter den Positionsnamen, wenn die Breite nicht reicht');
    T::check(str_contains($locationText, 'min-width: 0;') && str_contains($locationText, 'overflow-wrap: break-word;') && str_contains($locationText, 'min-content'), 'Menü-Editor: Positionsname mit dem längsten Wort als Basis, bricht notfalls um');
    $menuView = a11yPagesRead('admin/views/menus/editor.php');
    T::check(str_contains($menuView, 'menu-theme-location"') && str_contains($menuView, 'class="menu-theme-location__text"'), 'Menü-Editor: Positionszeilen tragen die Klassen');

    $shell = a11yPagesRead('assets/css/admin-shell.css');
    $crumb = a11yPagesRule($shell, '.cms-topbar__crumb.cms-topbar__crumb--current') ?? '';
    T::check(str_contains($crumb, 'white-space: normal;') && str_contains($crumb, 'text-overflow: clip;'), 'Topbar: Name der aktuellen Seite bricht um statt „…“');

    $dashboard = a11yPagesRead('assets/css/admin-dashboard.css');
    $line = a11yPagesRule($dashboard, '.dashboard-header-line') ?? '';
    T::check($line !== '' && !str_contains($line, 'nowrap') && !str_contains($line, 'ellipsis') && !str_contains($line, 'max-height'), 'Dashboard: Begrüßungszeile mit Datum ohne Kürzung');
});
