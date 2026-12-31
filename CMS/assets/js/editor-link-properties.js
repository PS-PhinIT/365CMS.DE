/**
 * Link-Eigenschaften im Editor.js-Editor (4.3.5, Pakete L-03 … L-06).
 *
 * Ein Eigenschaftsbereich (Panel) für Links in Inline-Texten: Adresse, Titel, Ziel (gleicher oder neuer Tab) und
 * Beziehung (`rel`: folgen, `nofollow`, `sponsored`, `ugc`, unter „Erweitert“ die übrigen erlaubten Werte).
 *
 * Auslöser:
 *   - Maus: etwa 300 ms über einem Link im Editor öffnet das Panel ohne Fokuswechsel; es schließt etwa 200 ms nachdem
 *     der Zeiger Link und Panel verlassen hat, solange der Fokus nicht im Panel liegt.
 *   - Tastatur: Steht der Cursor in einem Link, erscheint der Knopf „Link-Eigenschaften (Strg+K)“ (Bildschirmleser:
 *     Ansage über eine Live-Region). Strg+K bzw. Cmd+K öffnet das Panel bei Cursor im Link oder bei markiertem Text
 *     (dann für einen neuen Link) und setzt den Fokus in das Adressfeld. Ohne Link und ohne Auswahl bleibt die Taste
 *     unberührt.
 *   - Touch: Tippen auf einen Link setzt den Cursor; der Knopf „Link-Eigenschaften“ (mindestens 44 × 44 px) öffnet das Panel.
 *   - Auswahl-Leiste (Beiträge, Seiten) und Inline-Werkzeug `cmsLink` (Wissensdatenbank) über `openForSelection()`
 *     bzw. `openForRange()`.
 *
 * Sicherheit: Das Panel baut sein DOM nur mit createElement, textContent, setAttribute und value; kein innerHTML,
 * keine style-Attribute im Markup (Position über CSSOM), kein eval. Adressen prüft dieselbe Funktion wie der
 * Client-Sanitizer (`window.CmsEditorLinkRel.sanitizeUrl`), `rel` nur mit Werten aus der gemeinsamen Allowlist.
 * Verbindlich bleibt der Server-Sanitizer beim Speichern und Rendern.
 *
 * Texte sind fest deutsch wie die übrige Editor-Oberfläche (D435-22). Die Datei lädt vor editor-init.js; die
 * Bindung übernimmt createCmsEditor() (D435-10).
 */
'use strict';

(function () {
    var HOVER_OPEN_DELAY = 300;
    var HOVER_CLOSE_DELAY = 200;
    var SEO_TOKENS = ['nofollow', 'sponsored', 'ugc'];
    var BLANK_TOKENS = ['noopener', 'noreferrer'];
    var ADVANCED_TOKENS = ['noopener', 'noreferrer', 'external', 'author', 'bookmark', 'license', 'tag'];
    var FALLBACK_ALLOWED_REL = ['nofollow', 'sponsored', 'ugc', 'noopener', 'noreferrer', 'external', 'author', 'bookmark', 'license', 'tag'];
    var TOKEN_LABELS = {
        nofollow: 'nofollow – nicht folgen',
        sponsored: 'sponsored – bezahlt, Werbung, Affiliate',
        ugc: 'ugc – Inhalt von Nutzern',
        noopener: 'noopener',
        noreferrer: 'noreferrer',
        external: 'external',
        author: 'author',
        bookmark: 'bookmark',
        license: 'license',
        tag: 'tag'
    };
    var PRESETS = [
        { key: 'follow', label: 'Folgen', tokens: [] },
        { key: 'nofollow', label: 'Nicht folgen', tokens: ['nofollow'] },
        { key: 'sponsored', label: 'Bezahlt / Werbung', tokens: ['sponsored'] },
        { key: 'ugc', label: 'Nutzerinhalt', tokens: ['ugc'] }
    ];
    var IS_MAC = /Mac|iPhone|iPad|iPod/i.test(String((window.navigator && (window.navigator.platform || window.navigator.userAgent)) || ''));
    var SHORTCUT_LABEL = IS_MAC ? 'Cmd+K' : 'Strg+K';
    var instanceCounter = 0;
    var controllers = [];
    /** Links der letzten Kopie aus einem Editor (4.5.0), im Browser geteilt, damit auch ein anderer Beitrag sie wiedererkennt. */
    var OWN_COPY_KEY = 'cmsEditorCopiedLinks';
    var OWN_COPY_MAX_AGE = 86400000;
    var ownCopy = { time: 0, links: [] };

    function linkRelConfig() {
        var shared = window.CmsEditorLinkRel && typeof window.CmsEditorLinkRel === 'object' ? window.CmsEditorLinkRel : null;

        return {
            allowed: shared && Array.isArray(shared.allowed) ? shared.allowed.slice() : FALLBACK_ALLOWED_REL.slice(),
            sanitizeUrl: shared && typeof shared.sanitizeUrl === 'function' ? shared.sanitizeUrl : fallbackSanitizeUrl
        };
    }

    // Nur Rückfall, falls editor-init.js (window.CmsEditorLinkRel) fehlt; gleiche Regeln wie sanitizeEditableUrl()
    // in editor-init.js, einschließlich Entfernen von Tabulatoren („/<Tab>/host“ löst der Browser als „//host“ auf).
    function fallbackSanitizeUrl(value) {
        var url = String(value || '').replace(/\t/g, '').trim();
        var parser;

        if (url === '' || /[\u0000\r\n<>"']/.test(url)) {
            return '';
        }
        // „/\host“ und „\\host“ öffnen Browser wie „//host“ (protokollrelativ); so wird die Adresse auch gespeichert.
        url = url.replace(/^[\/\\]{2,}/, '//');
        if (/^(?:\/|\.\/|\.\.\/|#|\?)/.test(url)) {
            return url;
        }
        try {
            parser = new URL(url, window.location.origin);
        } catch (_error) {
            return '';
        }

        return /^(https?:|mailto:|tel:)$/i.test(parser.protocol) ? url : '';
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);

        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = String(text);
        }

        return node;
    }

    /**
     * Ergänzt Eingaben ohne Schema wie im früheren Link-Dialog (Audit 4.3.6, AJS-08):
     *   - „example.com/seite“ und „example.com:8080/x“ bzw. „localhost:3000“ (Host mit Port) → https://…,
     *   - eine reine E-Mail-Adresse „name@example.com“ → mailto:name@example.com.
     * Alles andere bleibt unverändert; ob es gültig ist, entscheidet isAcceptableUrl().
     */
    function completeUrl(value) {
        var url = String(value || '').trim();

        if (url === '') {
            return url;
        }
        // Vor der Schema-Prüfung: „example.com:8080“ sähe sonst wie ein Schema „example.com:“ aus.
        if (/^(?:localhost|\d{1,3}(?:\.\d{1,3}){3}|[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\.[a-z]{2,}):\d{1,5}(?:[\/?#]|$)/i.test(url)) {
            return 'https://' + url;
        }
        if (/^[^\s@\/?#:<>"']+@[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\.[a-z]{2,}$/i.test(url)) {
            return 'mailto:' + url;
        }
        if (/^[a-z][a-z0-9+.-]*:/i.test(url) || /^(?:\/|\\|\.\/|\.\.\/|#|\?)/.test(url)) {
            return url;
        }
        if (/^[^\s\/?#:@]+\.[a-z]{2,}(?:[\/?#]|$)/i.test(url)) {
            return 'https://' + url;
        }

        return url;
    }

    /**
     * Gültig im Panel: ohne Leerraum, mit Schema (http, https, mailto, tel – Prüfung über sanitizeUrl) oder als relative
     * Adresse mit führendem „/“, „./“, „../“, „#“ oder „?“. Ein bloßes Wort („seite“) oder Text mit Leerzeichen („foo bar“)
     * wäre sonst ein relativer Link auf /seite bzw. /foo%20bar (AJS-08).
     */
    function isAcceptableUrl(value, sanitizeUrl) {
        var url = String(value || '');

        if (url === '' || /\s/.test(url)) {
            return false;
        }
        if (!/^(?:[a-z][a-z0-9+.-]*:|\/|\\|\.\/|\.\.\/|#|\?)/i.test(url)) {
            return false;
        }

        return sanitizeUrl(url) !== '';
    }

    function comparableText(value) {
        return String(value || '').replace(/\s+/g, ' ').trim();
    }

    function relTokens(value) {
        var tokens = [];

        String(value || '').toLowerCase().split(/\s+/).forEach(function (token) {
            if (token !== '' && tokens.indexOf(token) === -1) {
                tokens.push(token);
            }
        });

        return tokens;
    }

    function elementOf(node) {
        if (!node) {
            return null;
        }

        return node.nodeType === 1 ? node : node.parentElement;
    }

    function siteHosts() {
        var hosts = [];
        var attribute = document.body ? String(document.body.getAttribute('data-cms-site-hosts') || '') : '';

        attribute.split(/\s+/).concat([String(window.location.hostname || '')]).forEach(function (host) {
            var normalized = host.trim().toLowerCase();
            if (normalized !== '' && hosts.indexOf(normalized) === -1) {
                hosts.push(normalized);
            }
        });

        return hosts;
    }

    /** Eigene Domain für die Vorauswahl (4.5.0): mit und ohne `www.` dieselbe Website. Die Ausgaberegel LinkRelPolicy bleibt strenger. */
    function isOwnHost(host) {
        var bare = function (name) {
            return name.replace(/^www\./, '');
        };

        return siteHosts().map(bare).indexOf(bare(host)) !== -1;
    }

    /**
     * Kennung eines kopierten Links aus vollständiger Adresse und Linktext. Nur der Hashwert wird gespeichert, damit im Browser
     * keine Texte aus unveröffentlichten Beiträgen zurückbleiben.
     */
    function copyKey(href, text) {
        var source;
        var hash = 0x811c9dc5;
        var index;

        try {
            source = new URL(href, window.location.href).href;
        } catch (_error) {
            source = String(href);
        }
        source += '\n' + comparableText(text);
        for (index = 0; index < source.length; index += 1) {
            hash = Math.imul(hash ^ source.charCodeAt(index), 0x01000193);
        }

        return (hash >>> 0).toString(36) + '-' + source.length;
    }

    function rememberCopy(links) {
        ownCopy = { time: Date.now(), links: links };
        try {
            window.localStorage.setItem(OWN_COPY_KEY, JSON.stringify(ownCopy));
        } catch (_error) {
            // Ohne Speicher gilt die Kopie nur auf dieser Seite.
        }
    }

    /** Zuletzt kopierte Links, höchstens einen Tag alt: [{ key, rel, target }]. */
    function copiedLinks() {
        var stored = null;

        try {
            stored = JSON.parse(window.localStorage.getItem(OWN_COPY_KEY) || 'null');
        } catch (_error) {
            stored = null;
        }
        if (!stored || !Array.isArray(stored.links) || !(stored.time >= ownCopy.time)) {
            stored = ownCopy;
        }

        return Date.now() - stored.time < OWN_COPY_MAX_AGE ? stored.links.filter(function (entry) {
            return entry && typeof entry === 'object';
        }) : [];
    }

    /**
     * Art des Links für die Anzeige (keine Sicherheitsentscheidung; verbindlich ist LinkRelPolicy::isExternal beim Rendern).
     * Protokollrelative Adressen gelten wie dort als extern, wenn der Host fremd ist.
     */
    function linkScope(href) {
        // Wie LinkRelPolicy::isExternal() und die Browser: Tab/CR/LF entfernen, „\“ wie „/“ behandeln (AJS-09).
        var value = String(href || '').replace(/[\t\r\n]/g, '').trim().replace(/\\/g, '/');
        var parsed;

        if (value === '') {
            return 'none';
        }
        if (/^mailto:/i.test(value)) {
            return 'mail';
        }
        if (/^tel:/i.test(value)) {
            return 'phone';
        }
        if (value.charAt(0) === '#') {
            return 'anchor';
        }
        if (!/^(?:https?:)?\/\//i.test(value)) {
            return 'internal';
        }
        try {
            parsed = new URL(value, window.location.href);
        } catch (_error) {
            return 'none';
        }

        return siteHosts().indexOf(String(parsed.hostname || '').toLowerCase()) === -1 ? 'external' : 'internal';
    }

    /**
     * Voreinstellungen aus „Beiträge & Sites“ (4.5.0, EditorDefaults::clientAttribute()); ohne Attribut die Werkseinstellung.
     */
    function editorDefaults() {
        var node = document.querySelector('[data-cms-editor-defaults]');
        var data = {};

        try {
            data = node ? JSON.parse(node.getAttribute('data-cms-editor-defaults')) || {} : {};
        } catch (_error) {
            data = {};
        }

        return {
            rel: SEO_TOKENS.indexOf(data.rel) !== -1 ? data.rel : '',
            sponsored: Array.isArray(data.sponsored) ? data.sponsored : [],
            untrusted: Array.isArray(data.untrusted) ? data.untrusted : [],
            newTab: data.newTab !== false,
            gap: ['tight', 'normal', 'wide'].indexOf(data.gap) !== -1 ? data.gap : '',
            blocks: data.blocks && typeof data.blocks === 'object' ? data.blocks : {}
        };
    }

    /** Host einer fremden Adresse; '' für die eigene Website (mit und ohne `www.`), E-Mail, Telefon und Sprungmarken. */
    function foreignHost(href) {
        var host = '';

        if (linkScope(href) !== 'external') {
            return '';
        }
        try {
            host = String(new URL(String(href).replace(/[\t\r\n]/g, '').trim(), window.location.href).hostname || '').toLowerCase().replace(/\.$/, '');
        } catch (_error) {
            return '';
        }

        return isOwnHost(host) ? '' : host;
    }

    /** Werte, die eine Domainliste der Voreinstellungen für diese Adresse verlangt; Unterdomains zählen mit. */
    function listedTokens(href, defaults) {
        var host = foreignHost(href);
        var listed = function (domains) {
            return domains.some(function (domain) {
                return host === domain || host.slice(-domain.length - 1) === '.' + domain;
            });
        };

        if (host === '') {
            return [];
        }

        return SEO_TOKENS.filter(function (token) {
            return (token === 'sponsored' && listed(defaults.sponsored)) || (token === 'nofollow' && listed(defaults.untrusted));
        });
    }

    /**
     * Vorauswahl für neue Links (4.5.0): intern, E-Mail, Telefon und Sprungmarken immer „Folgen“, sonst Domainlisten vor der
     * allgemeinen Vorgabe. Vorhandene Links behalten ihre Werte.
     */
    function defaultTokens(href) {
        var defaults = editorDefaults();
        var tokens = listedTokens(href, defaults);

        if (tokens.length === 0 && defaults.rel !== '' && foreignHost(href) !== '') {
            tokens = [defaults.rel];
        }

        return tokens;
    }

    var SCOPE_LABELS = {
        none: '',
        mail: 'E-Mail-Link',
        phone: 'Telefon-Link',
        anchor: 'Sprungmarke auf dieser Seite',
        internal: 'Interner Link',
        external: 'Externer Link'
    };

    function findEditable(node, holder) {
        var element = elementOf(node);
        var editable = element && element.closest ? element.closest('[contenteditable="true"]') : null;

        return editable && holder.contains(editable) ? editable : null;
    }

    function findLink(node, holder) {
        var element = elementOf(node);
        var link = element && element.closest ? element.closest('a[href]') : null;

        return link && holder.contains(link) && findEditable(link, holder) ? link : null;
    }

    function controllerFor(node) {
        var match = null;

        controllers.forEach(function (controller) {
            if (!match && node && controller.holder.contains(elementOf(node) || node)) {
                match = controller;
            }
        });

        return match;
    }

    function createController(holder, editor, config) {
        var options = config && typeof config === 'object' ? config : {};
        var rel = linkRelConfig();
        var allowed = Array.isArray(options.allowedRel) ? options.allowedRel.slice() : rel.allowed;
        var sanitizeUrl = typeof options.sanitizeUrl === 'function' ? options.sanitizeUrl : rel.sanitizeUrl;
        var notifyChanged = typeof options.notifyChanged === 'function' ? options.notifyChanged : dispatchChange;
        var id = 'cms-link-props-' + (++instanceCounter);
        var state = {
            open: false,
            mode: '',
            link: null,
            editable: null,
            range: null,
            originalTokens: [],
            // Eigene Wahl der Person: Danach führt eine geänderte Adresse Beziehung bzw. Ziel nicht mehr nach.
            relTouched: false,
            blankTouched: false,
            hintLink: null,
            openTimer: null,
            closeTimer: null,
            pendingLink: null,
            pointerType: ''
        };
        var ui = null;
        var hint = null;
        var live = null;
        var controller;

        function dispatchChange(element) {
            element.dispatchEvent(new Event('input', { bubbles: true }));
            element.dispatchEvent(new Event('change', { bubbles: true }));
            if (typeof window.CustomEvent === 'function') {
                element.dispatchEvent(new CustomEvent('cms-editorjs-tool-change', { bubbles: true }));
            }
        }

        function clearTimer(name) {
            if (state[name] !== null) {
                window.clearTimeout(state[name]);
                state[name] = null;
            }
        }

        function markUi(node) {
            node.setAttribute('data-cms-editor-ui', 'true');
            node.setAttribute('data-mutation-free', 'true');
            return node;
        }

        function checkbox(token, labelText) {
            var wrap = el('div', 'form-check cms-link-props__check');
            var input = el('input', 'form-check-input');
            var label = el('label', 'form-check-label', labelText);

            input.type = 'checkbox';
            input.id = id + '-rel-' + token;
            input.value = token;
            input.setAttribute('data-rel-token', token);
            label.setAttribute('for', input.id);
            wrap.appendChild(input);
            wrap.appendChild(label);

            return { wrap: wrap, input: input };
        }

        function buildUi() {
            var panel = markUi(el('div', 'cms-link-props'));
            var head = el('div', 'cms-link-props__head');
            var title = el('strong', 'cms-link-props__title', 'Link-Eigenschaften');
            var scope = el('span', 'cms-link-props__scope');
            var close = el('button', 'cms-link-props__close', '×');
            var text = el('p', 'cms-link-props__text');
            var urlLabel = el('label', 'form-label cms-link-props__label', 'Adresse (URL)');
            var url = el('input', 'form-control form-control-sm cms-link-props__url');
            var urlError = el('div', 'cms-link-props__error', 'Ungültige Adresse. Erlaubt sind http(s), mailto:, tel:, relative Pfade und #Sprungmarken.');
            var titleLabel = el('label', 'form-label cms-link-props__label', 'Titel (optional)');
            var titleInput = el('input', 'form-control form-control-sm cms-link-props__title-input');
            var blank = checkbox('_blank', 'In neuem Tab öffnen');
            var relSet = el('fieldset', 'cms-link-props__rel');
            var legend = el('legend', 'cms-link-props__legend', 'Beziehung (rel)');
            var presets = el('div', 'cms-link-props__presets');
            var seoChecks = {};
            var advanced = el('details', 'cms-link-props__advanced');
            var summary = el('summary', '', 'Erweitert');
            var advancedChecks = {};
            var notice = el('p', 'cms-link-props__notice');
            var actions = el('div', 'cms-link-props__actions');
            var apply = el('button', 'btn btn-primary btn-sm cms-link-props__apply', 'Übernehmen');
            var remove = el('button', 'btn btn-outline-danger btn-sm cms-link-props__remove', 'Link entfernen');
            var openLink = el('button', 'btn btn-outline-secondary btn-sm cms-link-props__open', 'Öffnen');
            var presetButtons = [];

            panel.id = id;
            panel.setAttribute('role', 'dialog');
            panel.setAttribute('aria-modal', 'false');
            panel.setAttribute('aria-labelledby', id + '-title');
            panel.setAttribute('hidden', 'hidden');
            title.id = id + '-title';
            close.type = 'button';
            close.setAttribute('aria-label', 'Link-Eigenschaften schließen');
            text.id = id + '-text';
            panel.setAttribute('aria-describedby', text.id);

            url.type = 'text';
            url.id = id + '-url';
            url.setAttribute('inputmode', 'url');
            url.setAttribute('autocomplete', 'off');
            url.setAttribute('spellcheck', 'false');
            url.setAttribute('aria-describedby', id + '-url-error');
            urlLabel.setAttribute('for', url.id);
            urlError.id = id + '-url-error';
            urlError.setAttribute('hidden', 'hidden');

            titleInput.type = 'text';
            titleInput.id = id + '-title-input';
            titleInput.maxLength = 160;
            titleInput.setAttribute('autocomplete', 'off');
            titleLabel.setAttribute('for', titleInput.id);
            blank.input.removeAttribute('data-rel-token');
            blank.input.id = id + '-blank';
            blank.wrap.lastChild.setAttribute('for', blank.input.id);
            blank.input.classList.add('cms-link-props__blank');

            presets.setAttribute('role', 'group');
            presets.setAttribute('aria-label', 'Schnellwahl Beziehung');
            PRESETS.forEach(function (preset) {
                var button = el('button', 'btn btn-sm cms-link-props__preset', preset.label);
                button.type = 'button';
                button.setAttribute('data-preset', preset.key);
                button.setAttribute('aria-pressed', 'false');
                button.addEventListener('click', function () {
                    state.relTouched = true;
                    SEO_TOKENS.forEach(function (token) {
                        seoChecks[token].input.checked = preset.tokens.indexOf(token) !== -1;
                    });
                    refresh();
                });
                presetButtons.push(button);
                presets.appendChild(button);
            });

            relSet.appendChild(legend);
            relSet.appendChild(presets);
            SEO_TOKENS.forEach(function (token) {
                seoChecks[token] = checkbox(token, TOKEN_LABELS[token]);
                relSet.appendChild(seoChecks[token].wrap);
            });

            advanced.appendChild(summary);
            ADVANCED_TOKENS.forEach(function (token) {
                if (allowed.indexOf(token) === -1) {
                    return;
                }
                advancedChecks[token] = checkbox(token, TOKEN_LABELS[token] || token);
                advanced.appendChild(advancedChecks[token].wrap);
            });

            notice.id = id + '-notice';
            notice.setAttribute('aria-live', 'polite');

            [apply, remove, openLink].forEach(function (button) {
                button.type = 'button';
            });

            head.appendChild(title);
            head.appendChild(scope);
            head.appendChild(close);
            actions.appendChild(apply);
            actions.appendChild(remove);
            actions.appendChild(openLink);

            panel.appendChild(head);
            panel.appendChild(text);
            panel.appendChild(urlLabel);
            panel.appendChild(url);
            panel.appendChild(urlError);
            panel.appendChild(titleLabel);
            panel.appendChild(titleInput);
            panel.appendChild(blank.wrap);
            panel.appendChild(relSet);
            panel.appendChild(advanced);
            panel.appendChild(notice);
            panel.appendChild(actions);

            url.addEventListener('input', refresh);
            blank.input.addEventListener('change', function () {
                state.blankTouched = true;
                refresh();
            });
            Object.keys(seoChecks).forEach(function (token) {
                seoChecks[token].input.addEventListener('change', function () {
                    state.relTouched = true;
                    refresh();
                });
            });
            Object.keys(advancedChecks).forEach(function (token) {
                advancedChecks[token].input.addEventListener('change', refresh);
            });
            close.addEventListener('click', function () {
                closePanel(true);
            });
            apply.addEventListener('click', applyChanges);
            remove.addEventListener('click', removeLink);
            openLink.addEventListener('click', openInNewTab);
            panel.addEventListener('mouseenter', function () {
                clearTimer('closeTimer');
            });
            panel.addEventListener('mouseleave', function () {
                scheduleHoverClose();
            });
            panel.addEventListener('focusin', function () {
                clearTimer('closeTimer');
                if (state.open) {
                    state.mode = 'focus';
                }
            });

            document.body.appendChild(panel);

            return {
                panel: panel,
                scope: scope,
                text: text,
                url: url,
                urlError: urlError,
                title: titleInput,
                blank: blank.input,
                seo: seoChecks,
                advanced: advancedChecks,
                advancedBox: advanced,
                presets: presetButtons,
                notice: notice,
                apply: apply,
                remove: remove,
                openLink: openLink,
                close: close
            };
        }

        function buildHint() {
            var box = markUi(el('div', 'cms-link-props-hint'));
            var button = el('button', 'cms-link-props-hint__button');
            var label = el('span', 'cms-link-props-hint__label', 'Link-Eigenschaften');
            var key = el('kbd', 'cms-link-props-hint__key', SHORTCUT_LABEL);

            box.setAttribute('hidden', 'hidden');
            button.type = 'button';
            button.setAttribute('aria-label', 'Link-Eigenschaften (' + SHORTCUT_LABEL + ')');
            button.appendChild(label);
            button.appendChild(key);
            // Cursor im Text behalten (Maus und Touch); erst der Klick öffnet das Panel.
            button.addEventListener('mousedown', function (event) {
                event.preventDefault();
            });
            button.addEventListener('click', function (event) {
                event.preventDefault();
                if (state.hintLink && state.hintLink.isConnected) {
                    openPanel(state.hintLink, 'focus', currentRange());
                }
            });
            box.appendChild(button);
            document.body.appendChild(box);

            // Ansage für Bildschirmleser: eigene, stets vorhandene Live-Region (ein eben sichtbar gewordener Bereich
            // wird nicht zuverlässig angesagt).
            live = markUi(el('div', 'cms-link-props-live visually-hidden'));
            live.setAttribute('aria-live', 'polite');
            live.setAttribute('role', 'status');
            document.body.appendChild(live);

            return { box: box, button: button };
        }

        function currentRange() {
            var selection = window.getSelection ? window.getSelection() : null;

            if (!selection || selection.rangeCount === 0) {
                return null;
            }

            return findEditable(selection.getRangeAt(0).commonAncestorContainer, holder) ? selection.getRangeAt(0).cloneRange() : null;
        }

        function position(target) {
            var rect;
            var width;
            var height;
            var left;
            var top;
            var anchor = target;

            if (!ui || !anchor) {
                return;
            }
            if (typeof anchor.getBoundingClientRect !== 'function') {
                return;
            }
            rect = anchor.getBoundingClientRect();
            width = ui.panel.offsetWidth || 320;
            height = ui.panel.offsetHeight || 0;
            left = rect.left + window.scrollX;
            top = rect.bottom + window.scrollY + 8;
            left = Math.max(window.scrollX + 8, Math.min(left, window.scrollX + document.documentElement.clientWidth - width - 8));
            if (height > 0 && rect.bottom + 8 + height > window.innerHeight && rect.top - 8 - height > 0) {
                top = rect.top + window.scrollY - height - 8;
            }
            // CSSOM statt style-Attribut (CSP style-src-attr).
            ui.panel.style.left = Math.round(left) + 'px';
            ui.panel.style.top = Math.round(top) + 'px';
        }

        function positionHint(link) {
            var rect = link.getBoundingClientRect();

            hint.box.style.left = Math.round(Math.max(window.scrollX + 4, rect.left + window.scrollX)) + 'px';
            hint.box.style.top = Math.round(rect.bottom + window.scrollY + 6) + 'px';
        }

        function selectedTokens() {
            var tokens = [];

            SEO_TOKENS.forEach(function (token) {
                if (ui.seo[token].input.checked) {
                    tokens.push(token);
                }
            });
            Object.keys(ui.advanced).forEach(function (token) {
                if (ui.advanced[token].input.checked) {
                    tokens.push(token);
                }
            });

            return tokens;
        }

        /**
         * Reihenfolge des vorhandenen `rel` bleibt, neue Werte folgen in der Reihenfolge der Allowlist. Bei _blank stehen
         * `noopener noreferrer` wie beim Server-Sanitizer am Ende (aus „noopener noreferrer“ + Bezahlt wird
         * „sponsored noopener noreferrer“).
         */
        function composeRel(selected, blankTarget) {
            var out = [];
            var keep = function (token) {
                return selected.indexOf(token) !== -1 && allowed.indexOf(token) !== -1 && out.indexOf(token) === -1
                    && !(blankTarget && BLANK_TOKENS.indexOf(token) !== -1);
            };

            state.originalTokens.forEach(function (token) {
                if (keep(token)) {
                    out.push(token);
                }
            });
            allowed.forEach(function (token) {
                if (keep(token)) {
                    out.push(token);
                }
            });
            if (blankTarget) {
                BLANK_TOKENS.forEach(function (token) {
                    if (out.indexOf(token) === -1) {
                        out.push(token);
                    }
                });
            }

            return out.join(' ');
        }

        function refresh() {
            var value = completeUrl(ui.url.value);
            var valid = isAcceptableUrl(value, sanitizeUrl);
            var scope = linkScope(valid ? sanitizeUrl(value) : '');
            var blankTarget;
            var selected;
            var listed;
            var messages = [];
            var unknown = state.originalTokens.filter(function (token) { return allowed.indexOf(token) === -1; });

            if (!state.link) {
                applyNewLinkDefaults(value, scope);
            }
            blankTarget = ui.blank.checked;
            selected = SEO_TOKENS.filter(function (token) { return ui.seo[token].input.checked; });

            ui.url.setAttribute('aria-invalid', valid ? 'false' : 'true');
            ui.url.classList.toggle('is-invalid', !valid);
            if (valid) {
                ui.urlError.setAttribute('hidden', 'hidden');
            } else {
                ui.urlError.removeAttribute('hidden');
            }
            ui.apply.disabled = !valid;
            ui.openLink.disabled = !valid;
            ui.scope.textContent = SCOPE_LABELS[scope] || '';
            ui.scope.setAttribute('data-scope', scope);

            BLANK_TOKENS.forEach(function (token) {
                var box = ui.advanced[token];
                if (!box) {
                    return;
                }
                if (blankTarget) {
                    box.input.checked = true;
                    box.input.disabled = true;
                    box.input.title = 'Bei „In neuem Tab öffnen“ immer gesetzt';
                } else if (box.input.disabled) {
                    // Zurück zum gleichen Tab: Zustand des Links statt der erzwungenen Werte.
                    box.input.disabled = false;
                    box.input.checked = state.originalTokens.indexOf(token) !== -1;
                    box.input.removeAttribute('title');
                }
            });

            ui.presets.forEach(function (button) {
                var preset = PRESETS.filter(function (item) { return item.key === button.getAttribute('data-preset'); })[0];
                var pressed = preset && preset.tokens.length === selected.length && preset.tokens.every(function (token) { return selected.indexOf(token) !== -1; });
                button.setAttribute('aria-pressed', pressed ? 'true' : 'false');
                button.classList.toggle('is-active', !!pressed);
            });

            if (scope === 'internal' && (selected.indexOf('nofollow') !== -1 || selected.indexOf('sponsored') !== -1)) {
                messages.push('Hinweis: „nofollow“ oder „sponsored“ an einem internen Link schwächt die interne Verlinkung.');
            }
            listed = listedTokens(valid ? sanitizeUrl(value) : '', editorDefaults());
            if (listed.length > 0 && listed.some(function (token) { return selected.indexOf(token) === -1; })) {
                messages.push('Hinweis: Diese Domain steht in den Voreinstellungen als „' + (listed.indexOf('sponsored') !== -1 ? 'Bezahlt / Werbung' : 'Nicht folgen') + '“.');
            }
            if (unknown.length > 0) {
                messages.push('Wird beim Speichern entfernt (nicht erlaubt): ' + unknown.join(', ') + '.');
            }
            ui.notice.textContent = messages.join(' ');
            if (messages.length > 0) {
                ui.notice.removeAttribute('hidden');
            } else {
                ui.notice.setAttribute('hidden', 'hidden');
            }
        }

        /** Vorauswahl eines neuen Links; ohne brauchbare Adresse zeigt das Panel die Vorgabe für externe Links. */
        function applyNewLinkDefaults(value, scope) {
            var defaults = editorDefaults();
            var tokens = scope === 'none' ? (defaults.rel === '' ? [] : [defaults.rel]) : defaultTokens(value);

            if (!state.relTouched) {
                SEO_TOKENS.forEach(function (token) {
                    ui.seo[token].input.checked = tokens.indexOf(token) !== -1;
                });
            }
            if (!state.blankTouched && !defaults.newTab) {
                ui.blank.checked = false;
            }
        }

        function fillFromLink(link) {
            var target = String(link ? link.getAttribute('target') || '' : '').toLowerCase();
            var href = link ? String(link.getAttribute('href') || '') : '';
            var linkText = link ? String(link.textContent || '').replace(/\s+/g, ' ').trim() : '';

            state.originalTokens = link ? relTokens(link.getAttribute('rel')) : [];
            state.relTouched = false;
            state.blankTouched = false;
            ui.url.value = link ? href : 'https://';
            ui.title.value = link ? String(link.getAttribute('title') || '') : '';
            // Ohne ausdrückliches Ziel öffnen http(s)-Links nach dem Speichern in einem neuen Tab (Sanitizer); das Panel zeigt das an.
            ui.blank.checked = target === '_blank' || (target === '' && /^https?:\/\//i.test(href)) || (!link);
            SEO_TOKENS.forEach(function (token) {
                ui.seo[token].input.checked = state.originalTokens.indexOf(token) !== -1;
            });
            Object.keys(ui.advanced).forEach(function (token) {
                ui.advanced[token].input.checked = state.originalTokens.indexOf(token) !== -1;
            });
            ui.advancedBox.open = Object.keys(ui.advanced).some(function (token) {
                return BLANK_TOKENS.indexOf(token) === -1 && state.originalTokens.indexOf(token) !== -1;
            });
            if (!link && state.range) {
                linkText = String(state.range.toString() || '').replace(/\s+/g, ' ').trim();
            }
            if (linkText.length > 80) {
                linkText = linkText.slice(0, 79) + '…';
            }
            ui.text.textContent = (link ? 'Linktext: „' : 'Neuer Link für die Auswahl: „') + linkText + '“';
            ui.remove.hidden = !link;
            refresh();
        }

        function rangeAtLinkEnd(link) {
            var range = document.createRange();

            range.selectNodeContents(link);
            range.collapse(false);

            return range;
        }

        function openPanel(link, mode, range) {
            var editable = link ? findEditable(link, holder) : (range ? findEditable(range.commonAncestorContainer, holder) : null);

            if (!editable) {
                return false;
            }
            if (!ui) {
                ui = buildUi();
            }
            clearTimer('openTimer');
            clearTimer('closeTimer');
            hideHint();
            state.open = true;
            state.mode = mode;
            state.link = link;
            state.editable = editable;
            state.range = range || (link ? rangeAtLinkEnd(link) : null);
            fillFromLink(link);
            ui.panel.removeAttribute('hidden');
            position(link || (state.range && state.range.getClientRects().length ? state.range : editable));
            window.addEventListener('scroll', handleViewportChange, true);
            window.addEventListener('resize', handleViewportChange);
            if (mode === 'focus') {
                ui.url.focus();
                ui.url.select();
            }

            return true;
        }

        function restoreFocus() {
            var selection = window.getSelection ? window.getSelection() : null;
            var range = state.range;

            if (!state.editable || !state.editable.isConnected) {
                return;
            }
            state.editable.focus({ preventScroll: true });
            if (selection && range && state.editable.contains(range.startContainer)) {
                selection.removeAllRanges();
                selection.addRange(range);
            } else if (selection && state.link && state.link.isConnected) {
                selection.removeAllRanges();
                selection.addRange(rangeAtLinkEnd(state.link));
            }
        }

        function closePanel(returnFocus) {
            clearTimer('openTimer');
            clearTimer('closeTimer');
            if (!state.open || !ui) {
                return;
            }
            state.open = false;
            ui.panel.setAttribute('hidden', 'hidden');
            window.removeEventListener('scroll', handleViewportChange, true);
            window.removeEventListener('resize', handleViewportChange);
            // Fokus nie an document.body verlieren: aus dem Panel zurück an den Link bzw. die Auswahl. Beim Klick
            // außerhalb (returnFocus = false) übernimmt das angeklickte Element den Fokus.
            if (returnFocus) {
                restoreFocus();
            }
            state.mode = '';
            state.link = null;
            state.range = null;
            state.editable = null;
        }

        function handleViewportChange() {
            if (state.open) {
                position(state.link && state.link.isConnected ? state.link : state.editable);
            }
        }

        function scheduleHoverClose() {
            clearTimer('closeTimer');
            if (!state.open || state.mode !== 'hover') {
                return;
            }
            state.closeTimer = window.setTimeout(function () {
                state.closeTimer = null;
                if (state.open && state.mode === 'hover' && !(ui && ui.panel.contains(document.activeElement))) {
                    closePanel(false);
                }
            }, HOVER_CLOSE_DELAY);
        }

        function writeAttributes(link, href, title, blankTarget, rel) {
            link.setAttribute('href', href);
            if (title !== '') {
                link.setAttribute('title', title.slice(0, 160));
            } else {
                link.removeAttribute('title');
            }
            // Ziel immer ausdrücklich setzen, damit „_self“ den _blank-Zwang für http(s)-Links nicht auslöst (D435-09).
            link.setAttribute('target', blankTarget ? '_blank' : '_self');
            if (rel !== '') {
                link.setAttribute('rel', rel);
            } else {
                link.removeAttribute('rel');
            }
        }

        function createLinks(href) {
            var selection = window.getSelection ? window.getSelection() : null;
            var range = state.range;
            var created = [];
            var anchor;

            if (!selection || !range || range.collapsed || !state.editable.contains(range.commonAncestorContainer)) {
                return created;
            }
            state.editable.focus({ preventScroll: true });
            selection.removeAllRanges();
            selection.addRange(range);
            if (typeof document.execCommand === 'function' && document.execCommand('createLink', false, href)) {
                range = selection.rangeCount > 0 ? selection.getRangeAt(0) : range;
                Array.prototype.slice.call(state.editable.querySelectorAll('a[href]')).forEach(function (link) {
                    if (link.getAttribute('href') === href && range.intersectsNode(link)) {
                        created.push(link);
                    }
                });
            }
            if (created.length === 0) {
                anchor = document.createElement('a');
                anchor.setAttribute('href', href);
                anchor.appendChild(range.extractContents());
                range.insertNode(anchor);
                created.push(anchor);
            }

            return created;
        }

        /** Adresse aus dem Feld, ergänzt und bereinigt; leer, wenn sie im Panel nicht gültig ist (AJS-08). */
        function acceptedHref() {
            var candidate = completeUrl(ui.url.value);

            return isAcceptableUrl(candidate, sanitizeUrl) ? sanitizeUrl(candidate) : '';
        }

        function applyChanges() {
            var href = acceptedHref();
            var title = String(ui.title.value || '').trim();
            var blankTarget = ui.blank.checked;
            var rel = composeRel(selectedTokens(), blankTarget);
            var editable = state.editable;
            var links;
            var selection;

            if (href === '' || !editable) {
                refresh();
                ui.url.focus();
                return;
            }
            links = state.link ? [state.link] : createLinks(href);
            if (links.length === 0) {
                return;
            }
            links.forEach(function (link) {
                writeAttributes(link, href, title, blankTarget, rel);
            });
            state.link = links[links.length - 1];
            state.range = rangeAtLinkEnd(state.link);
            closePanel(true);
            selection = window.getSelection ? window.getSelection() : null;
            if (selection && selection.rangeCount === 0 && links[0].isConnected) {
                selection.addRange(rangeAtLinkEnd(links[links.length - 1]));
            }
            notifyChanged(editable);
        }

        function removeLink() {
            var link = state.link;
            var editable = state.editable;
            var parent;
            var last;
            var range;

            if (!link || !editable || !link.parentNode) {
                return;
            }
            parent = link.parentNode;
            last = link.lastChild;
            while (link.firstChild) {
                parent.insertBefore(link.firstChild, link);
            }
            parent.removeChild(link);
            range = document.createRange();
            if (last) {
                range.setStartAfter(last);
            } else {
                range.setStart(parent, 0);
            }
            range.collapse(true);
            state.link = null;
            state.range = range;
            closePanel(true);
            notifyChanged(editable);
        }

        function openInNewTab() {
            var href = acceptedHref();
            var target;

            if (href === '') {
                refresh();
                return;
            }
            try {
                target = new URL(href, window.location.href).href;
            } catch (_error) {
                return;
            }
            if (!/^(https?:|mailto:|tel:)/i.test(target)) {
                return;
            }
            window.open(target, '_blank', 'noopener,noreferrer');
        }

        function focusables() {
            return Array.prototype.slice.call(ui.panel.querySelectorAll('button, input, summary, [tabindex]:not([tabindex="-1"])')).filter(function (node) {
                var hiddenAncestor = node.closest('[hidden]');
                var closedDetails = node.closest('details:not([open])');

                return !node.disabled && !hiddenAncestor && (!closedDetails || node.tagName === 'SUMMARY');
            });
        }

        // Tasten im Panel: am Fenster in der Capture-Phase, damit Editor.js (Capture-Listener am Dokument, z. B. Tab
        // springt zum nächsten Block, Rücktaste löscht markierte Blöcke) sie nicht zusätzlich auswertet.
        function handleWindowKeydown(event) {
            var target = event.target;

            if (!ui || !target || target.nodeType !== 1 || !ui.panel.contains(target)) {
                return;
            }
            event.stopPropagation();
            handlePanelKeydown(event);
        }

        function handlePanelKeydown(event) {
            var nodes;
            var index;

            if (event.key === 'Escape') {
                event.preventDefault();
                closePanel(true);
                return;
            }
            if (event.key === 'Enter' && event.target && event.target.tagName === 'INPUT' && event.target.type === 'text') {
                event.preventDefault();
                if (!ui.apply.disabled) {
                    applyChanges();
                }
                return;
            }
            if (event.key !== 'Tab') {
                return;
            }
            // Tab bleibt im Panel: vom letzten Element zum ersten und umgekehrt.
            nodes = focusables();
            if (nodes.length === 0) {
                return;
            }
            index = nodes.indexOf(document.activeElement);
            if (event.shiftKey && index <= 0) {
                event.preventDefault();
                nodes[nodes.length - 1].focus();
            } else if (!event.shiftKey && index === nodes.length - 1) {
                event.preventDefault();
                nodes[0].focus();
            }
        }

        function hideHint() {
            if (hint) {
                hint.box.setAttribute('hidden', 'hidden');
            }
            if (state.hintLink && live) {
                live.textContent = '';
            }
            state.hintLink = null;
        }

        function updateHint() {
            var selection = window.getSelection ? window.getSelection() : null;
            var link;

            if (state.open || !selection || selection.rangeCount === 0 || !selection.isCollapsed) {
                hideHint();
                return;
            }
            link = findLink(selection.anchorNode, holder);
            if (!link) {
                hideHint();
                return;
            }
            if (!hint) {
                hint = buildHint();
            }
            if (state.hintLink !== link) {
                state.hintLink = link;
                live.textContent = 'Link „' + String(link.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 60) + '“. Link-Eigenschaften mit ' + SHORTCUT_LABEL + ' öffnen.';
            }
            hint.box.removeAttribute('hidden');
            positionHint(link);
        }

        // Letzte Zeigerart merken: Mobile Browser lösen beim Tippen nachgebildete Mausereignisse aus und behalten
        // :hover am angetippten Element. Ein Tippen setzt nur den Cursor und zeigt den Knopf (L-04), öffnet aber kein
        // Panel über den Hover-Weg.
        function handlePointerType(event) {
            state.pointerType = String(event.pointerType || '');
            if (state.pointerType === 'touch') {
                clearTimer('openTimer');
                state.pendingLink = null;
            }
        }

        function handleMouseover(event) {
            var link = findLink(event.target, holder);

            if (!link || state.pointerType === 'touch') {
                return;
            }
            if (state.open && state.link === link) {
                clearTimer('closeTimer');
                return;
            }
            // Ein Panel, in dem gerade gearbeitet wird, wechselt nicht beim Überfahren eines anderen Links.
            if (state.open && state.mode === 'focus') {
                return;
            }
            clearTimer('openTimer');
            state.pendingLink = link;
            state.openTimer = window.setTimeout(function () {
                state.openTimer = null;
                if (state.pendingLink === link && state.pointerType !== 'touch' && link.isConnected && link.matches(':hover')) {
                    openPanel(link, 'hover', null);
                }
            }, HOVER_OPEN_DELAY);
        }

        function handleMouseout(event) {
            var link = findLink(event.target, holder);
            var next = event.relatedTarget;

            if (!link || (next && link.contains(next))) {
                return;
            }
            if (state.pendingLink === link) {
                clearTimer('openTimer');
                state.pendingLink = null;
            }
            if (state.open && state.link === link && !(next && ui && ui.panel.contains(next))) {
                scheduleHoverClose();
            }
        }

        function selectionLink(selection) {
            var range = selection.getRangeAt(0);
            var start = findLink(range.startContainer, holder);
            var end = findLink(range.endContainer, holder);

            return start && start === end ? start : null;
        }

        function handleKeydown(event) {
            var selection;
            var link;
            var range;

            if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey || String(event.key || '').toLowerCase() !== 'k') {
                return;
            }
            selection = window.getSelection ? window.getSelection() : null;
            if (!selection || selection.rangeCount === 0) {
                return;
            }
            range = selection.getRangeAt(0);
            if (!findEditable(range.commonAncestorContainer, holder)) {
                return;
            }
            link = selectionLink(selection);
            if (!link && selection.isCollapsed) {
                // Ohne Link und ohne Auswahl bleibt die Taste unberührt (D435-11).
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            openPanel(link, 'focus', range.cloneRange());
        }

        // Escape schließt das Panel überall (auch ein per Hover geöffnetes ohne Fokus, WCAG 1.4.13); im Panel selbst
        // übernimmt handlePanelKeydown. Fokus und Cursor kehren nur zurück, wenn die Taste im Editor gedrückt wurde und
        // das Panel per Tastatur oder Knopf geöffnet war: Ein Hover-Panel hat den Cursor nie übernommen, er bleibt,
        // wo geschrieben wird.
        function handleDocumentKeydown(event) {
            var target = event.target;

            if (event.key === 'Escape' && !state.open && state.hintLink) {
                // Der Hinweis verdeckt ggf. die nächste Zeile: Escape blendet ihn bis zur nächsten Cursorbewegung aus.
                hideHint();
                return;
            }
            if (event.key !== 'Escape' || !state.open || !ui || (target && target.nodeType === 1 && ui.panel.contains(target))) {
                return;
            }
            event.preventDefault();
            if (target && target.nodeType === 1 && holder.contains(target)) {
                event.stopPropagation();
                closePanel(state.mode === 'focus');
                return;
            }
            closePanel(false);
        }

        function handleDocumentPointerDown(event) {
            var target = event.target;

            if (!state.open || !ui) {
                return;
            }
            if (ui.panel.contains(target) || (state.link && state.link.contains(target)) || (hint && hint.box.contains(target))) {
                return;
            }
            closePanel(false);
        }

        /** Von der Auswahl erfasster Text eines Links; '' außerhalb der Auswahl. */
        function selectedLinkText(link, range) {
            var part;

            if (!range.intersectsNode(link)) {
                return '';
            }
            part = document.createRange();
            part.selectNodeContents(link);
            if (range.compareBoundaryPoints(Range.START_TO_START, part) > 0) {
                part.setStart(range.startContainer, range.startOffset);
            }
            if (range.compareBoundaryPoints(Range.END_TO_END, part) < 0) {
                part.setEnd(range.endContainer, range.endOffset);
            }

            return part.toString();
        }

        /**
         * Beim Kopieren und Ausschneiden Beziehung und Ziel der Links merken (4.5.0): Editor.js legt markierte Blöcke ohne beides in
         * die Zwischenablage, und einem Link ohne Angabe sieht man nicht an, ob „Folgen“ gewählt wurde. Am Dokument, weil bei
         * markierten Blöcken der Fokus außerhalb des Editors liegen kann.
         */
        function handleCopy() {
            var selection = window.getSelection ? window.getSelection() : null;
            var range = selection && selection.rangeCount > 0 && !selection.isCollapsed ? selection.getRangeAt(0) : null;
            var blocks = holder.querySelectorAll('.ce-block--selected');
            var links = [];

            if (blocks.length === 0 && (!range || !range.intersectsNode(holder))) {
                return;
            }
            Array.prototype.slice.call(holder.querySelectorAll('a[href]')).forEach(function (link) {
                var href = link.getAttribute('href') || '';
                var text = blocks.length === 0 ? selectedLinkText(link, range) : (link.closest('.ce-block--selected') ? link.textContent : '');

                if (comparableText(text) === '' || !findEditable(link, holder)) {
                    return;
                }
                links.push({
                    key: copyKey(href, text),
                    rel: relTokens(link.getAttribute('rel')).join(' '),
                    // Ein relativer Link ohne Ziel öffnet im selben Tab, wird beim Kopieren aber zur vollständigen Adresse.
                    target: link.getAttribute('target') || (/^(?:https?:)?\/\//i.test(href) ? '' : '_self')
                });
            });
            rememberCopy(links);
        }

        /**
         * Eingefügte Links (4.5.0) sind neue Links: Ohne eigene Angabe (`nofollow`, `sponsored`, `ugc`) in der Quelle bekommen sie die
         * Vorauswahl ihrer Adresse. Links einer Kopie aus dem Editor behalten Beziehung und Ziel. Editor.js setzt Blöcke zeitversetzt ein, daher mehrere Durchgänge.
         */
        function handlePaste(event) {
            var data = event.clipboardData || null;
            var html = data && typeof data.getData === 'function' ? data.getData('text/html') : '';
            var text = data && typeof data.getData === 'function' ? data.getData('text/plain') : '';
            var known = Array.prototype.slice.call(holder.querySelectorAll('a[href]'));
            var copied = copiedLinks();
            var pasted = {};

            if (!/<a\s/i.test(html) || text.indexOf('CMS_EDITORJS_BLOCKS_V1:') === 0) {
                return;
            }
            if (window.CmsEditorLinkRel && typeof window.CmsEditorLinkRel.linksIn === 'function') {
                window.CmsEditorLinkRel.linksIn(html).forEach(function (link) {
                    // Wert: Die Quelle nennt selbst ein Ziel (`target`).
                    pasted[sanitizeUrl(link.href)] = link.hasTarget;
                });
            }
            [0, 120, 600].forEach(function (delay) {
                window.setTimeout(function () {
                    applyPasteDefaults(known, pasted, copied);
                }, delay);
            });
        }

        function applyPasteDefaults(known, pasted, copied) {
            var openInTab = editorDefaults().newTab;

            Array.prototype.slice.call(holder.querySelectorAll('a[href]')).forEach(function (link) {
                var href = sanitizeUrl(link.getAttribute('href'));
                var tokens = relTokens(link.getAttribute('rel'));
                var rel = tokens.join(' ');
                var isWeb = /^(?:https?:)?\/\//i.test(href);
                var target = link.getAttribute('target') || '';
                var editable = findEditable(link, holder);
                var defaults;
                var original;
                var changed;

                if (known.indexOf(link) !== -1 || !editable || !Object.prototype.hasOwnProperty.call(pasted, href)) {
                    return;
                }
                known.push(link);
                original = copied.filter(function (entry) { return entry.key === copyKey(href, link.textContent); })[0] || null;
                if (!tokens.some(function (token) { return SEO_TOKENS.indexOf(token) !== -1; })) {
                    defaults = original
                        ? relTokens(original.rel).filter(function (token) { return allowed.indexOf(token) !== -1; })
                        : defaultTokens(href);
                    tokens = defaults.concat(tokens.filter(function (token) { return defaults.indexOf(token) === -1; }));
                }
                // Der Sanitizer setzt für http(s) ohne Ziel `_blank` samt `noopener noreferrer`, auch bei Adressen der eigenen Website.
                if (isWeb && original && ['_blank', '_self'].indexOf(original.target) !== -1) {
                    target = original.target;
                } else if (isWeb && !original && !openInTab && !pasted[href]) {
                    target = '_self';
                }
                changed = target !== (link.getAttribute('target') || '');
                if (changed) {
                    link.setAttribute('target', target);
                    if (target === '_self') {
                        tokens = tokens.filter(function (token) {
                            return BLANK_TOKENS.indexOf(token) === -1 || (original && relTokens(original.rel).indexOf(token) !== -1);
                        });
                    }
                }
                if (target === '_blank') {
                    tokens = tokens.concat(BLANK_TOKENS.filter(function (token) { return tokens.indexOf(token) === -1; }));
                }
                changed = changed || tokens.join(' ') !== rel;
                if (changed && tokens.length > 0) {
                    link.setAttribute('rel', tokens.join(' '));
                } else if (changed) {
                    link.removeAttribute('rel');
                }
                if (changed) {
                    notifyChanged(editable);
                }
            });
        }

        document.addEventListener('copy', handleCopy, true);
        document.addEventListener('cut', handleCopy, true);
        holder.addEventListener('paste', handlePaste, true);
        holder.addEventListener('pointerover', handlePointerType, true);
        holder.addEventListener('pointerdown', handlePointerType, true);
        holder.addEventListener('mouseover', handleMouseover);
        holder.addEventListener('mouseout', handleMouseout);
        // Capture vor den Tastenkürzeln von Editor.js am Redactor (das Core-Tool „link“ belegt ebenfalls Cmd+K).
        holder.addEventListener('keydown', handleKeydown, true);
        document.addEventListener('selectionchange', updateHint);
        document.addEventListener('keydown', handleDocumentKeydown, true);
        window.addEventListener('keydown', handleWindowKeydown, true);
        document.addEventListener('mousedown', handleDocumentPointerDown, true);
        document.addEventListener('touchstart', handleDocumentPointerDown, { capture: true, passive: true });

        controller = {
            holder: holder,
            editor: editor,
            openForLink: function (link) {
                return openPanel(link, 'focus', link ? rangeAtLinkEnd(link) : null);
            },
            openForRange: function (range) {
                var link;

                if (!range || !findEditable(range.commonAncestorContainer, holder)) {
                    return false;
                }
                link = findLink(range.startContainer, holder);
                if (link && link !== findLink(range.endContainer, holder)) {
                    link = null;
                }
                if (!link && range.collapsed) {
                    return false;
                }

                return openPanel(link, 'focus', range.cloneRange());
            },
            close: function () {
                closePanel(false);
            },
            isOpen: function () {
                return state.open;
            },
            destroy: function () {
                closePanel(false);
                hideHint();
                clearTimer('openTimer');
                clearTimer('closeTimer');
                document.removeEventListener('copy', handleCopy, true);
                document.removeEventListener('cut', handleCopy, true);
                holder.removeEventListener('paste', handlePaste, true);
                holder.removeEventListener('pointerover', handlePointerType, true);
                holder.removeEventListener('pointerdown', handlePointerType, true);
                holder.removeEventListener('mouseover', handleMouseover);
                holder.removeEventListener('mouseout', handleMouseout);
                holder.removeEventListener('keydown', handleKeydown, true);
                document.removeEventListener('selectionchange', updateHint);
                document.removeEventListener('keydown', handleDocumentKeydown, true);
                window.removeEventListener('keydown', handleWindowKeydown, true);
                document.removeEventListener('mousedown', handleDocumentPointerDown, true);
                document.removeEventListener('touchstart', handleDocumentPointerDown, { capture: true, passive: true });
                [ui && ui.panel, hint && hint.box, live].forEach(function (node) {
                    if (node && node.parentNode) {
                        node.parentNode.removeChild(node);
                    }
                });
                ui = null;
                hint = null;
                live = null;
                controllers = controllers.filter(function (entry) {
                    return entry !== controller;
                });
            }
        };

        return controller;
    }

    /**
     * Bindet das Panel an einen Editor-Holder. Gibt eine Aufräumfunktion zurück (createCmsEditor ruft sie in destroy()).
     *
     * @param {HTMLElement} holder
     * @param {object} editor     Editor.js-Instanz
     * @param {object} [config]   { notifyChanged(element), sanitizeUrl(url), allowedRel: string[] }
     * @returns {function}
     */
    function bindCmsLinkProperties(holder, editor, config) {
        var existing;
        var controller;

        if (!holder || typeof holder.addEventListener !== 'function') {
            return function () {};
        }
        existing = controllers.filter(function (entry) { return entry.holder === holder; })[0];
        if (existing) {
            existing.destroy();
        }
        controller = createController(holder, editor, config);
        controllers.push(controller);

        return function () {
            controller.destroy();
        };
    }

    /** Öffnet das Panel für die aktuelle Auswahl (neuer Link) bzw. den Link am Cursor. */
    function openForSelection(holder) {
        var selection = window.getSelection ? window.getSelection() : null;
        var range;
        var controller;

        if (!selection || selection.rangeCount === 0) {
            return false;
        }
        range = selection.getRangeAt(0);
        controller = controllerFor(range.commonAncestorContainer);
        if (!controller || (holder && controller.holder !== holder)) {
            return false;
        }

        return controller.openForRange(range);
    }

    function openForRange(range) {
        var controller = range ? controllerFor(range.commonAncestorContainer) : null;

        return controller ? controller.openForRange(range) : false;
    }

    function openForLink(link) {
        var controller = link ? controllerFor(link) : null;

        return controller ? controller.openForLink(link) : false;
    }

    /**
     * Inline-Werkzeug für Editor.js (Name `cmsLink`): öffnet das Panel für die Auswahl. Ersetzt in den KB-Editoren das
     * Core-Werkzeug `link`, dessen Regel `a: {target: "_blank", rel: "nofollow"}` beim Speichern jedes andere `rel`
     * und `target="_self"` entfernt (L-06). Seine Sanitizer-Regel lässt `rel` und `target` nur aus der Allowlist zu.
     */
    function CmsLinkInlineTool(options) {
        this.api = options && options.api ? options.api : null;
        this.button = null;
    }

    Object.defineProperty(CmsLinkInlineTool, 'isInline', { value: true });
    Object.defineProperty(CmsLinkInlineTool, 'title', { value: 'Link' });
    Object.defineProperty(CmsLinkInlineTool, 'sanitize', {
        get: function () {
            var shared = window.CmsEditorLinkRel;
            var rule = shared && typeof shared.sanitizeRule === 'function' ? shared.sanitizeRule() : null;

            return { a: rule || { href: true, title: true } };
        }
    });

    CmsLinkInlineTool.prototype.render = function () {
        var button = document.createElement('button');

        button.type = 'button';
        button.className = 'ce-inline-tool cms-link-inline-tool';
        button.textContent = 'Link';
        button.title = 'Link (' + SHORTCUT_LABEL + ')';
        button.setAttribute('aria-label', 'Link-Eigenschaften (' + SHORTCUT_LABEL + ')');
        this.button = button;

        return button;
    };

    CmsLinkInlineTool.prototype.surround = function (range) {
        if (range) {
            openForRange(range);
        }
    };

    CmsLinkInlineTool.prototype.checkState = function (selection) {
        var node = selection && selection.anchorNode ? elementOf(selection.anchorNode) : null;
        var active = !!(node && node.closest && node.closest('a[href]'));

        if (this.button) {
            this.button.classList.toggle('ce-inline-tool--active', active);
        }

        return active;
    };

    window.CmsLinkInlineTool = CmsLinkInlineTool;
    window.CmsEditorLinkProperties = Object.freeze({
        bind: bindCmsLinkProperties,
        openForSelection: openForSelection,
        openForRange: openForRange,
        openForLink: openForLink,
        linkScope: linkScope,
        // Voreinstellungen (4.5.0): defaults() für die Editor-Skripte, defaultRel(href) als Vorauswahl eines neuen Links.
        defaults: editorDefaults,
        defaultRel: function (href) {
            return defaultTokens(completeUrl(href)).join(' ');
        },
        completeUrl: completeUrl,
        // Bereinigung, die das Panel beim Übernehmen anwendet (geteilte Regel aus editor-init.js, sonst der Rückfall).
        sanitizeUrl: function (value) {
            return linkRelConfig().sanitizeUrl(value);
        },
        isAcceptableUrl: function (value) {
            return isAcceptableUrl(completeUrl(value), linkRelConfig().sanitizeUrl);
        }
    });
    window.bindCmsLinkProperties = bindCmsLinkProperties;
})();
