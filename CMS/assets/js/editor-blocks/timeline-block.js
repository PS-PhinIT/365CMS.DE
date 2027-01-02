/**
 * Editor.js-Block „Zeitleiste“ (`timeline`): bis zu 25 Einträge (Jahr/Monat) mit Titel, Text und Medium.
 *
 * Blockdaten: { title, layout: alternating|left|horizontal|compact|cards|story, accent: theme|blue|green|violet|red|gray,
 *   items: [{ year, month, label, title, text, media: { type: image|video, url, alt, caption }, link, highlight, outlook }] }
 * „outlook“ (Ausblick) zeigt das Jahr als „2027+“ und setzt den Eintrag als Blick in die Zukunft ab.
 * Der Server bereinigt und rendert (TimelineBlock.php); die Vorschau kommt über window.CMSBlockPreview und nutzt
 * dieselben Frontend-Dateien (css/timeline.css, js/timeline.js).
 *
 * Upload und Mediathek kommen aus dem Editor (editor-init.js, Registrierung mit `media: true`):
 * config.imageUploader / config.fileUploader / config.openImageLibrary.
 */
(function () {
    'use strict';

    var MAX_ITEMS = 25;
    var SCRIPT_SRC = document.currentScript && document.currentScript.src ? document.currentScript.src : '';
    var MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    var LAYOUTS = [
        ['alternating', 'Vertikal, abwechselnd'],
        ['left', 'Vertikal, linksbündig'],
        ['horizontal', 'Horizontal (Zeitachse)'],
        ['compact', 'Kompakt (Liste)'],
        ['cards', 'Kacheln (Raster)'],
        ['story', 'Großformat (Story)']
    ];
    var ACCENTS = [['theme', 'Theme-Farbe'], ['blue', 'Blau'], ['green', 'Grün'], ['violet', 'Violett'], ['red', 'Rot'], ['gray', 'Grau']];
    var VIDEO_PATTERN = /\.(?:mp4|webm|ogg|ogv|m4v|mov)(?:[?#].*)?$/i;
    var ICON = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12h16"/><circle cx="7" cy="12" r="2"/><circle cx="17" cy="12" r="2"/><path d="M7 10V5h4"/><path d="M17 14v5h-4"/></svg>';
    var uid = 0;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    function button(className, text, title) {
        var node = el('button', className, text);
        node.type = 'button';
        if (title) {
            node.title = title;
            node.setAttribute('aria-label', title);
        }
        return node;
    }

    function str(value, max) {
        var text = typeof value === 'string' ? value : (typeof value === 'number' ? String(value) : '');
        return max ? text.slice(0, max) : text;
    }

    var inertDocument = null;

    /** Container in einem Dokument ohne Browsing-Kontext: Bilder laden nicht, on*-Handler laufen nicht (AJS-01). */
    function inertContainer() {
        if (!inertDocument && document.implementation && typeof document.implementation.createHTMLDocument === 'function') {
            inertDocument = document.implementation.createHTMLDocument('');
        }
        return (inertDocument || document).createElement('div');
    }

    /**
     * HTML-Feld bereinigen, bevor es per innerHTML in ein contenteditable kommt: dieselbe Inline-Bereinigung wie Absätze
     * (window.CmsEditorSanitize aus editor-init.js). Ohne editor-init.js bleibt nur der Text (Audit 4.3.6, AJS-01).
     */
    function cleanHtml(value) {
        var html = str(value);
        if (html === '') {
            return '';
        }
        if (window.CmsEditorSanitize && typeof window.CmsEditorSanitize.html === 'function') {
            return window.CmsEditorSanitize.html(html, false);
        }
        var probe = inertContainer();
        probe.innerHTML = html;
        return String(probe.textContent || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    function pick(value, options, fallback) {
        return options.some(function (option) { return option[0] === value; }) ? value : fallback;
    }

    function flag(value) {
        return value === true || value === 1 || value === '1' || value === 'true';
    }

    function normalizeItem(item) {
        item = item && typeof item === 'object' ? item : {};
        var media = item.media && typeof item.media === 'object' ? item.media : {};
        var year = str(item.year).replace(/\D/g, '').slice(0, 4);
        var month = parseInt(item.month, 10);
        var type = media.type === 'video' ? 'video' : (media.type === 'image' ? 'image' : '');
        var url = str(media.url, 2000).trim();

        return {
            year: year,
            month: month >= 1 && month <= 12 ? month : 0,
            label: str(item.label, 60),
            title: str(item.title, 180),
            text: cleanHtml(item.text),
            media: { type: url ? (type || 'image') : type, url: url, alt: str(media.alt, 250), caption: str(media.caption, 250) },
            link: str(item.link, 2000).trim(),
            highlight: flag(item.highlight),
            outlook: flag(item.outlook)
        };
    }

    function normalize(data) {
        data = data && typeof data === 'object' ? data : {};
        return {
            title: str(data.title, 180),
            layout: pick(data.layout, LAYOUTS, 'alternating'),
            accent: pick(data.accent, ACCENTS, 'theme'),
            items: (Array.isArray(data.items) ? data.items : []).slice(0, MAX_ITEMS).map(normalizeItem)
        };
    }

    function dateLabel(item) {
        if (item.label) {
            return item.label;
        }
        var suffix = item.outlook && item.year ? '+' : '';
        if (item.year && item.month) {
            return MONTHS[item.month - 1] + ' ' + item.year + suffix;
        }
        return item.year + suffix;
    }

    function isEmptyHtml(html) {
        var probe = inertContainer();
        probe.innerHTML = String(html || '');
        return probe.textContent.replace(/ /g, ' ').trim() === '';
    }

    /** Frontend-Stylesheet und -Skript einmalig im Editor laden (Vorschau). */
    function ensurePreviewAssets() {
        var base = SCRIPT_SRC ? SCRIPT_SRC.replace(/js\/editor-blocks\/timeline-block(?:\.min)?\.js.*$/, '') : '/assets/';
        if (!document.querySelector('link[data-cms-timeline-styles]')) {
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = base + 'css/timeline.css';
            link.setAttribute('data-cms-timeline-styles', '');
            document.head.appendChild(link);
        }
        if (window.CmsTimeline || document.querySelector('script[data-cms-timeline-script]')) {
            return Promise.resolve();
        }
        return new Promise(function (resolve) {
            var script = document.createElement('script');
            script.src = base + 'js/timeline.js';
            script.setAttribute('data-cms-timeline-script', '');
            script.onload = function () { resolve(); };
            script.onerror = function () { resolve(); };
            document.head.appendChild(script);
        });
    }

    function ensureEditorStyles() {
        if (document.querySelector('link[data-cms-timeline-editor-styles]')) {
            return;
        }
        var base = SCRIPT_SRC ? SCRIPT_SRC.replace(/js\/editor-blocks\/timeline-block(?:\.min)?\.js.*$/, '') : '/assets/';
        var link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = base + 'css/timeline-editor.css';
        link.setAttribute('data-cms-timeline-editor-styles', '');
        document.head.appendChild(link);
    }

    class CmsTimelineBlock {
        constructor(options) {
            options = options || {};
            this.api = options.api || null;
            this.block = options.block || null;
            this.config = options.config || {};
            this.readOnly = !!options.readOnly;
            this.data = normalize(options.data);
            this.nodes = {};
            this.open = {};
            this.previewRequest = 0;
            this.sortDescending = false;
            if (this.data.items.length === 0) {
                this.data.items.push(normalizeItem({ year: String(new Date().getFullYear()) }));
            }
            // Wenige Einträge aufgeklappt anzeigen, längere Zeitleisten kompakt.
            if (this.data.items.length <= 2) {
                this.data.items.forEach(function (item, index) {
                    this.open[index] = true;
                }, this);
            }
            ensureEditorStyles();
        }

        static get toolbox() {
            return { title: 'Zeitleiste', icon: ICON };
        }

        static get isReadOnlySupported() {
            return true;
        }

        // Editor.js bereinigt jedes Feld: Text mit Inline-Formatierung, alles andere bereinigt der Server.
        static get sanitize() {
            return {
                title: true,
                layout: true,
                accent: true,
                items: {
                    year: true,
                    month: true,
                    label: true,
                    title: true,
                    text: { b: true, strong: true, i: true, em: true, u: true, br: true },
                    media: { type: true, url: true, alt: true, caption: true },
                    link: true,
                    highlight: true,
                    outlook: true
                }
            };
        }

        render() {
            var self = this;
            var wrapper = el('div', 'cms-editorjs-tool cms-tl-editor');
            var head = el('div', 'cms-tl-editor__head');
            var badge = el('span', 'cms-tl-editor__icon');
            var heading = el('strong', 'cms-tl-editor__name', 'Zeitleiste');
            var count = el('span', 'cms-tl-editor__count');
            var settings = el('div', 'cms-tl-editor__settings');
            var list = el('ol', 'cms-tl-editor__items');
            var footer = el('div', 'cms-tl-editor__footer');
            var add = button('btn btn-sm btn-primary cms-tl-editor__add', '+ Eintrag hinzufügen');
            var sort = button('btn btn-sm btn-outline-secondary', 'Nach Datum sortieren', 'Einträge nach Jahr und Monat sortieren (erneut klicken: absteigend)');
            var toggleAll = button('btn btn-sm btn-outline-secondary', 'Alle aufklappen');
            var previewToggle = button('btn btn-sm btn-outline-secondary cms-tl-editor__preview-toggle', 'Vorschau anzeigen');
            var status = el('div', 'cms-tl-editor__status form-hint');
            var preview = el('div', 'cms-tl-editor__preview');

            badge.innerHTML = ICON;
            badge.setAttribute('aria-hidden', 'true');
            status.setAttribute('role', 'status');
            preview.hidden = true;
            preview.setAttribute('aria-live', 'polite');
            preview.dataset.mutationFree = 'true';

            head.appendChild(badge);
            head.appendChild(heading);
            head.appendChild(count);
            wrapper.appendChild(head);

            settings.appendChild(this.field('Überschrift (optional)', this.input('text', this.data.title, 'z. B. Unsere Geschichte', function (value) {
                self.data.title = value;
            }, 180), 'cms-tl-editor__field--wide'));
            settings.appendChild(this.field('Darstellung', this.select(LAYOUTS, this.data.layout, function (value) {
                self.data.layout = value;
                self.refreshPreview();
            })));
            settings.appendChild(this.field('Akzentfarbe', this.select(ACCENTS, this.data.accent, function (value) {
                self.data.accent = value;
                self.refreshPreview();
            })));
            wrapper.appendChild(settings);
            wrapper.appendChild(list);

            if (!this.readOnly) {
                footer.appendChild(add);
                footer.appendChild(sort);
                footer.appendChild(toggleAll);
            }
            footer.appendChild(previewToggle);
            wrapper.appendChild(footer);
            wrapper.appendChild(status);
            wrapper.appendChild(preview);

            this.nodes = { wrapper: wrapper, list: list, count: count, add: add, toggleAll: toggleAll, status: status, preview: preview, previewToggle: previewToggle };

            add.addEventListener('click', function () {
                self.addItem();
            });
            sort.addEventListener('click', function () {
                self.sortItems();
            });
            toggleAll.addEventListener('click', function () {
                var openAll = !self.allOpen();
                self.data.items.forEach(function (item, index) {
                    self.open[index] = openAll;
                });
                self.renderItems();
            });
            previewToggle.addEventListener('click', function () {
                preview.hidden = !preview.hidden;
                previewToggle.textContent = preview.hidden ? 'Vorschau anzeigen' : 'Vorschau ausblenden';
                previewToggle.setAttribute('aria-expanded', preview.hidden ? 'false' : 'true');
                self.refreshPreview();
            });
            previewToggle.setAttribute('aria-expanded', 'false');

            this.bindKeyboardIsolation(wrapper);
            this.renderItems();

            return wrapper;
        }

        /* ── Einträge ─────────────────────────────────────────────────────────────────────────── */

        renderItems() {
            var self = this;
            var list = this.nodes.list;
            list.textContent = '';
            this.data.items.forEach(function (item, index) {
                list.appendChild(self.renderItem(item, index));
            });
            this.updateCount();
            this.refreshPreview();
        }

        renderItem(item, index) {
            var self = this;
            var total = this.data.items.length;
            var entry = el('li', 'cms-tl-editor__entry');
            var bar = el('div', 'cms-tl-editor__entry-bar');
            var toggle = button('cms-tl-editor__entry-toggle');
            var number = el('span', 'cms-tl-editor__entry-number', String(index + 1));
            var summary = el('span', 'cms-tl-editor__entry-summary');
            var thumb = el('span', 'cms-tl-editor__entry-thumb');
            var actions = el('div', 'cms-tl-editor__entry-actions');
            var body = el('div', 'cms-tl-editor__entry-body');
            var bodyId = 'cmsTimelineEntry' + (++uid);
            var isOpen = !!this.open[index];

            entry.classList.toggle('is-open', isOpen);
            entry.classList.toggle('is-highlight', item.highlight);
            toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            toggle.setAttribute('aria-controls', bodyId);
            body.id = bodyId;
            body.hidden = !isOpen;
            thumb.setAttribute('aria-hidden', 'true');

            toggle.appendChild(number);
            toggle.appendChild(thumb);
            toggle.appendChild(summary);
            bar.appendChild(toggle);

            var updateSummary = function () {
                var date = dateLabel(item);
                summary.textContent = '';
                summary.appendChild(el('strong', '', date || 'Ohne Datum'));
                summary.appendChild(el('span', '', item.title ? ' · ' + item.title : ' · (ohne Titel)'));
                thumb.textContent = '';
                thumb.className = 'cms-tl-editor__entry-thumb';
                if (item.media.url && item.media.type === 'image') {
                    var img = el('img');
                    img.src = item.media.url;
                    img.alt = '';
                    thumb.appendChild(img);
                } else if (item.media.url && item.media.type === 'video') {
                    thumb.classList.add('is-video');
                    thumb.textContent = '▶';
                }
                entry.classList.toggle('is-highlight', item.highlight);
                entry.classList.toggle('is-outlook', item.outlook);
                if (item.outlook) {
                    summary.appendChild(el('em', 'cms-tl-editor__entry-flag', 'Ausblick'));
                }
            };
            updateSummary();

            toggle.addEventListener('click', function () {
                self.open[index] = !self.open[index];
                entry.classList.toggle('is-open', self.open[index]);
                body.hidden = !self.open[index];
                toggle.setAttribute('aria-expanded', self.open[index] ? 'true' : 'false');
                self.updateToggleAll();
            });

            if (!this.readOnly) {
                var up = button('cms-tl-editor__action', '↑', 'Nach oben');
                var down = button('cms-tl-editor__action', '↓', 'Nach unten');
                var copy = button('cms-tl-editor__action', '⧉', 'Duplizieren');
                var remove = button('cms-tl-editor__action cms-tl-editor__action--danger', '✕', 'Eintrag löschen');
                up.disabled = index === 0;
                down.disabled = index === total - 1;
                copy.disabled = total >= MAX_ITEMS;
                up.addEventListener('click', function () { self.moveItem(index, -1); });
                down.addEventListener('click', function () { self.moveItem(index, 1); });
                copy.addEventListener('click', function () { self.duplicateItem(index); });
                remove.addEventListener('click', function () { self.removeItem(index); });
                actions.appendChild(up);
                actions.appendChild(down);
                actions.appendChild(copy);
                actions.appendChild(remove);
                bar.appendChild(actions);
            }

            // Zeitpunkt
            var when = el('div', 'cms-tl-editor__row');
            var year = this.input('text', item.year, 'z. B. 2019', function (value) {
                item.year = value.replace(/\D/g, '').slice(0, 4);
                if (year.value !== item.year) {
                    year.value = item.year;
                }
                updateSummary();
            }, 4);
            year.inputMode = 'numeric';
            year.classList.add('cms-tl-editor__year');
            var monthOptions = [['0', '– ohne Monat –']].concat(MONTHS.map(function (name, i) { return [String(i + 1), name]; }));
            var month = this.select(monthOptions, String(item.month || 0), function (value) {
                item.month = parseInt(value, 10) || 0;
                updateSummary();
            });
            var label = this.input('text', item.label, 'statt Jahr/Monat, z. B. „Frühjahr 2020“', function (value) {
                item.label = value;
                updateSummary();
            }, 60);
            var highlight = this.checkbox('Meilenstein hervorheben', item.highlight, function (checked) {
                item.highlight = checked;
                updateSummary();
            });
            when.appendChild(this.field('Jahr', year));
            when.appendChild(this.field('Monat', month));
            when.appendChild(this.field('Eigene Bezeichnung', label, 'cms-tl-editor__field--wide'));
            var outlook = this.checkbox('Als Ausblick (Zukunft) anzeigen', item.outlook, function (checked) {
                item.outlook = checked;
                updateSummary();
            });
            outlook.title = 'Zeigt das Jahr mit „+“ (z. B. „2030+“) und setzt den Eintrag als Blick in die Zukunft ab';
            when.appendChild(highlight);
            when.appendChild(outlook);
            body.appendChild(when);

            body.appendChild(this.field('Titel', this.input('text', item.title, 'Was ist passiert?', function (value) {
                item.title = value;
                updateSummary();
            }, 180), 'cms-tl-editor__field--full'));
            body.appendChild(this.textField(item));
            body.appendChild(this.mediaField(item, updateSummary));
            body.appendChild(this.field('Link „Mehr erfahren“ (optional)', this.input('url', item.link, 'https://… oder /seite', function (value) {
                item.link = value.trim();
            }, 2000), 'cms-tl-editor__field--full'));

            entry.appendChild(bar);
            entry.appendChild(body);

            return entry;
        }

        textField(item) {
            var self = this;
            var wrap = el('div', 'cms-tl-editor__field cms-tl-editor__field--full');
            var labelId = 'cmsTimelineText' + (++uid);
            var label = el('span', 'cms-tl-editor__label', 'Text');
            var tools = el('div', 'cms-tl-editor__format');
            var editable = el('div', 'cms-tl-editor__text');

            label.id = labelId;
            editable.contentEditable = this.readOnly ? 'false' : 'true';
            editable.setAttribute('role', 'textbox');
            editable.setAttribute('aria-multiline', 'true');
            editable.setAttribute('aria-labelledby', labelId);
            editable.dataset.placeholder = 'Beschreibung des Ereignisses …';
            editable.innerHTML = item.text;
            editable.classList.toggle('is-empty', isEmptyHtml(item.text));

            [['bold', 'B', 'Fett (Strg+B)'], ['italic', 'I', 'Kursiv (Strg+I)'], ['underline', 'U', 'Unterstrichen (Strg+U)']].forEach(function (def) {
                var b = button('cms-tl-editor__format-btn cms-tl-editor__format-btn--' + def[0], def[1], def[2]);
                b.disabled = self.readOnly;
                // mousedown statt click: die Auswahl im Textfeld bleibt erhalten.
                b.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                    editable.focus();
                    document.execCommand(def[0], false);
                    sync();
                });
                tools.appendChild(b);
            });

            var sync = function () {
                item.text = isEmptyHtml(editable.innerHTML) ? '' : editable.innerHTML.trim();
                editable.classList.toggle('is-empty', item.text === '');
            };
            editable.addEventListener('input', sync);
            editable.addEventListener('blur', function () {
                self.refreshPreview();
            });
            editable.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    // Zeilenumbruch statt neuem <div>/Block.
                    event.preventDefault();
                    document.execCommand('insertLineBreak');
                    sync();
                }
            });
            editable.addEventListener('paste', function (event) {
                // Nur Text übernehmen; Editor.js soll den Inhalt nicht als neue Blöcke einfügen.
                event.preventDefault();
                event.stopPropagation();
                var text = event.clipboardData ? event.clipboardData.getData('text/plain') : '';
                document.execCommand('insertText', false, text);
                sync();
            });

            wrap.appendChild(label);
            if (!this.readOnly) {
                wrap.appendChild(tools);
            }
            wrap.appendChild(editable);

            return wrap;
        }

        mediaField(item, onChange) {
            var self = this;
            var wrap = el('div', 'cms-tl-editor__media');
            var typeRow = el('div', 'cms-tl-editor__media-types');
            var panel = el('div', 'cms-tl-editor__media-panel');
            var previewBox = el('div', 'cms-tl-editor__media-preview');
            var controls = el('div', 'cms-tl-editor__media-controls');
            var upload = button('btn btn-sm btn-outline-primary', 'Hochladen');
            var library = button('btn btn-sm btn-outline-primary cms-editorjs-library-button', 'Aus Mediathek');
            var clear = button('btn btn-sm btn-outline-danger', 'Entfernen');
            var file = el('input');
            var mediaStatus = el('span', 'cms-tl-editor__media-status');
            var url = this.input('text', item.media.url, '/uploads/… oder https://…', function (value) {
                item.media.url = value.trim();
                draw();
            }, 2000);
            var alt = this.input('text', item.media.alt, 'Beschreibung für Screenreader', function (value) {
                item.media.alt = value;
            }, 250);
            var caption = this.input('text', item.media.caption, 'Optional', function (value) {
                item.media.caption = value;
            }, 250);
            var typeName = 'cmsTimelineMedia' + (++uid);
            var currentType = item.media.type || '';

            file.type = 'file';
            file.hidden = true;
            mediaStatus.setAttribute('role', 'status');

            [['', 'Kein Medium'], ['image', 'Bild'], ['video', 'Video']].forEach(function (def) {
                var label = el('label', 'cms-tl-editor__media-type');
                var radio = el('input');
                radio.type = 'radio';
                radio.name = typeName;
                radio.value = def[0];
                radio.checked = currentType === def[0];
                radio.disabled = self.readOnly;
                radio.addEventListener('change', function () {
                    if (!radio.checked) {
                        return;
                    }
                    currentType = def[0];
                    if (currentType === '') {
                        item.media = { type: '', url: '', alt: '', caption: '' };
                        url.value = '';
                        alt.value = '';
                        caption.value = '';
                    } else {
                        item.media.type = currentType;
                    }
                    draw();
                });
                label.appendChild(radio);
                label.appendChild(el('span', '', def[1]));
                typeRow.appendChild(label);
            });

            var setUrl = function (value, altText) {
                item.media.url = String(value || '').trim();
                url.value = item.media.url;
                if (altText && !item.media.alt) {
                    item.media.alt = altText;
                    alt.value = altText;
                }
                draw();
                url.dispatchEvent(new Event('change', { bubbles: true }));
            };

            upload.addEventListener('click', function () {
                file.accept = currentType === 'video' ? 'video/mp4,video/webm,video/ogg,.mp4,.webm,.ogv,.m4v,.mov' : 'image/*';
                file.click();
            });
            file.addEventListener('change', function () {
                var selected = file.files && file.files[0] ? file.files[0] : null;
                file.value = '';
                if (selected) {
                    self.upload(selected, currentType, mediaStatus).then(function (uploadedUrl) {
                        setUrl(uploadedUrl, '');
                    }, function () {});
                }
            });
            library.addEventListener('click', function () {
                if (typeof self.config.openImageLibrary !== 'function') {
                    mediaStatus.textContent = 'Mediathek ist in diesem Editor nicht verfügbar.';
                    return;
                }
                self.config.openImageLibrary({
                    multiple: false,
                    title: 'Bild für den Zeitleisten-Eintrag auswählen',
                    selectedUrls: item.media.url ? [item.media.url] : [],
                    onSelect: function (items) {
                        var picked = Array.isArray(items) && items[0] ? items[0] : null;
                        if (picked && picked.file && picked.file.url) {
                            setUrl(picked.file.url, picked.caption || '');
                            mediaStatus.textContent = 'Bild übernommen.';
                        }
                    }
                });
            });
            clear.addEventListener('click', function () {
                setUrl('', '');
                mediaStatus.textContent = '';
            });

            function draw() {
                var hasType = currentType !== '';
                panel.hidden = !hasType;
                library.hidden = currentType !== 'image';
                clear.hidden = !item.media.url;
                previewBox.textContent = '';
                previewBox.classList.toggle('is-empty', !item.media.url);
                if (item.media.url && currentType === 'image') {
                    var img = el('img');
                    img.src = item.media.url;
                    img.alt = '';
                    previewBox.appendChild(img);
                } else if (item.media.url && currentType === 'video') {
                    var video = el('video');
                    video.src = item.media.url;
                    video.controls = true;
                    video.preload = 'metadata';
                    previewBox.appendChild(video);
                    if (!VIDEO_PATTERN.test(item.media.url) && item.media.url.indexOf('/media-file') !== 0) {
                        mediaStatus.textContent = 'Hinweis: erwartet wird eine Videodatei (MP4, WebM, OGG, MOV).';
                    }
                } else if (hasType) {
                    previewBox.appendChild(el('span', '', currentType === 'video' ? 'Noch kein Video gewählt' : 'Noch kein Bild gewählt'));
                }
                if (typeof onChange === 'function') {
                    onChange();
                }
            }

            controls.appendChild(upload);
            controls.appendChild(library);
            controls.appendChild(clear);
            controls.appendChild(file);
            controls.appendChild(mediaStatus);
            panel.appendChild(previewBox);
            var fields = el('div', 'cms-tl-editor__media-fields');
            if (!this.readOnly) {
                fields.appendChild(controls);
            }
            fields.appendChild(this.field('URL', url, 'cms-tl-editor__field--full'));
            fields.appendChild(this.field('Alternativtext', alt));
            fields.appendChild(this.field('Bildunterschrift', caption));
            panel.appendChild(fields);

            wrap.appendChild(el('span', 'cms-tl-editor__label', 'Medium'));
            wrap.appendChild(typeRow);
            wrap.appendChild(panel);
            draw();

            return wrap;
        }

        upload(file, type, status) {
            var uploader = type === 'video' ? this.config.fileUploader : this.config.imageUploader;
            if (type !== 'video' && typeof this.config.validateImageFile === 'function') {
                var error = this.config.validateImageFile(file);
                if (error) {
                    status.textContent = error;
                    return Promise.reject(new Error(error));
                }
            }
            if (type === 'video' && !/^video\//i.test(String(file.type || '')) && !VIDEO_PATTERN.test(String(file.name || ''))) {
                status.textContent = 'Bitte eine Videodatei (MP4, WebM, OGG, MOV) wählen.';
                return Promise.reject(new Error('type'));
            }
            if (!uploader || typeof uploader.uploadByFile !== 'function') {
                status.textContent = 'Upload ist in diesem Editor nicht verfügbar.';
                return Promise.reject(new Error('upload'));
            }
            status.textContent = 'Upload läuft …';
            return uploader.uploadByFile(file).then(function (payload) {
                var url = payload && payload.file && payload.file.url ? String(payload.file.url) : '';
                if (!url) {
                    throw new Error('Upload fehlgeschlagen.');
                }
                status.textContent = 'Upload abgeschlossen.';
                return url;
            }).catch(function (error) {
                status.textContent = (error && error.message) || 'Upload fehlgeschlagen.';
                throw error;
            });
        }

        addItem() {
            if (this.data.items.length >= MAX_ITEMS) {
                this.setStatus('Maximal ' + MAX_ITEMS + ' Einträge je Zeitleiste.');
                return;
            }
            var last = this.data.items[this.data.items.length - 1];
            var year = last && last.year ? String(Math.min(9999, parseInt(last.year, 10) + 1)) : String(new Date().getFullYear());
            this.data.items.push(normalizeItem({ year: year }));
            this.open[this.data.items.length - 1] = true;
            this.renderItems();
            this.focusEntry(this.data.items.length - 1);
            this.notify();
        }

        duplicateItem(index) {
            if (this.data.items.length >= MAX_ITEMS) {
                this.setStatus('Maximal ' + MAX_ITEMS + ' Einträge je Zeitleiste.');
                return;
            }
            var copy = normalizeItem(JSON.parse(JSON.stringify(this.data.items[index])));
            this.data.items.splice(index + 1, 0, copy);
            this.shiftOpen(index + 1, 1);
            this.open[index + 1] = true;
            this.renderItems();
            this.focusEntry(index + 1);
            this.notify();
        }

        removeItem(index) {
            var item = this.data.items[index];
            var hasContent = item && (item.title || item.text || item.media.url);
            if (hasContent && !window.confirm('Eintrag „' + (dateLabel(item) || item.title || (index + 1)) + '“ wirklich löschen?')) {
                return;
            }
            this.data.items.splice(index, 1);
            this.shiftOpen(index, -1);
            this.renderItems();
            this.setStatus('Eintrag gelöscht.');
            this.notify();
        }

        moveItem(index, delta) {
            var target = index + delta;
            if (target < 0 || target >= this.data.items.length) {
                return;
            }
            var moved = this.data.items.splice(index, 1)[0];
            this.data.items.splice(target, 0, moved);
            var open = this.open[index];
            this.open[index] = this.open[target];
            this.open[target] = open;
            this.renderItems();
            var actions = this.nodes.list.children[target] ? this.nodes.list.children[target].querySelectorAll('.cms-tl-editor__action') : [];
            var focusTarget = actions[delta < 0 ? 0 : 1];
            if (focusTarget && !focusTarget.disabled) {
                focusTarget.focus();
            }
            this.notify();
        }

        sortItems() {
            var descending = this.sortDescending;
            var key = function (item) {
                return item.year ? parseInt(item.year, 10) * 100 + (item.month || 0) : null;
            };
            var indexed = this.data.items.map(function (item, index) { return { item: item, index: index, open: this.open[index] }; }, this);
            indexed.sort(function (a, b) {
                var ka = key(a.item);
                var kb = key(b.item);
                if (ka === null || kb === null) {
                    return ka === kb ? a.index - b.index : (ka === null ? 1 : -1);
                }
                return ka === kb ? a.index - b.index : (descending ? kb - ka : ka - kb);
            });
            this.data.items = indexed.map(function (entry) { return entry.item; });
            this.open = {};
            indexed.forEach(function (entry, index) {
                this.open[index] = entry.open;
            }, this);
            this.sortDescending = !descending;
            this.renderItems();
            this.setStatus(descending ? 'Absteigend sortiert (neueste zuerst).' : 'Aufsteigend sortiert (älteste zuerst).');
            this.notify();
        }

        shiftOpen(from, delta) {
            var next = {};
            Object.keys(this.open).forEach(function (key) {
                var index = parseInt(key, 10);
                if (delta < 0 && index === from) {
                    return;
                }
                next[index >= from ? index + delta : index] = this.open[key];
            }, this);
            this.open = next;
        }

        focusEntry(index) {
            var entry = this.nodes.list.children[index];
            var input = entry ? entry.querySelector('.cms-tl-editor__year') : null;
            if (input) {
                input.focus();
            }
        }

        allOpen() {
            return this.data.items.length > 0 && this.data.items.every(function (item, index) {
                return !!this.open[index];
            }, this);
        }

        updateToggleAll() {
            if (this.nodes.toggleAll) {
                this.nodes.toggleAll.textContent = this.allOpen() ? 'Alle zuklappen' : 'Alle aufklappen';
            }
        }

        updateCount() {
            var total = this.data.items.length;
            this.nodes.count.textContent = total + ' / ' + MAX_ITEMS + ' Einträge';
            this.nodes.count.classList.toggle('is-full', total >= MAX_ITEMS);
            this.nodes.add.disabled = total >= MAX_ITEMS;
            this.nodes.add.title = total >= MAX_ITEMS ? 'Maximal ' + MAX_ITEMS + ' Einträge je Zeitleiste' : '';
            this.updateToggleAll();
        }

        setStatus(text) {
            if (this.nodes.status) {
                this.nodes.status.textContent = text;
            }
        }

        notify() {
            var wrapper = this.nodes.wrapper;
            if (!wrapper) {
                return;
            }
            wrapper.dispatchEvent(new Event('input', { bubbles: true }));
            wrapper.dispatchEvent(new Event('change', { bubbles: true }));
            if (typeof window.CustomEvent === 'function') {
                wrapper.dispatchEvent(new CustomEvent('cms-editorjs-tool-change', { bubbles: true }));
            }
            if (this.block && typeof this.block.dispatchChange === 'function') {
                this.block.dispatchChange();
            }
        }

        /* ── Vorschau ─────────────────────────────────────────────────────────────────────────── */

        refreshPreview() {
            var self = this;
            var preview = this.nodes.preview;
            if (!preview || preview.hidden) {
                return;
            }
            var request = ++this.previewRequest;
            if (!window.CMSBlockPreview || typeof window.CMSBlockPreview.render !== 'function') {
                preview.textContent = 'Vorschau ist in diesem Editor nicht verfügbar.';
                return;
            }
            preview.classList.add('is-loading');
            Promise.all([window.CMSBlockPreview.render('timeline', this.save(), {}), ensurePreviewAssets()]).then(function (result) {
                if (request !== self.previewRequest) {
                    return;
                }
                preview.classList.remove('is-loading');
                // HTML stammt vom Server-Renderer des Blocks (vollständig bereinigt).
                preview.innerHTML = result[0];
                Array.prototype.forEach.call(preview.querySelectorAll('a'), function (link) {
                    link.addEventListener('click', function (event) {
                        event.preventDefault();
                    });
                });
                if (window.CmsTimeline && typeof window.CmsTimeline.init === 'function') {
                    window.CmsTimeline.init(preview);
                }
            }).catch(function (error) {
                if (request !== self.previewRequest) {
                    return;
                }
                preview.classList.remove('is-loading');
                preview.textContent = (error && error.message) || 'Vorschau konnte nicht geladen werden.';
            });
        }

        /* ── Formularbausteine ────────────────────────────────────────────────────────────────── */

        field(labelText, control, modifier) {
            var wrap = el('label', 'cms-tl-editor__field' + (modifier ? ' ' + modifier : ''));
            wrap.appendChild(el('span', 'cms-tl-editor__label', labelText));
            wrap.appendChild(control);
            return wrap;
        }

        input(type, value, placeholder, onInput, maxLength) {
            var input = el('input', 'form-control form-control-sm');
            input.type = type;
            input.value = value || '';
            input.placeholder = placeholder || '';
            input.readOnly = this.readOnly;
            if (maxLength) {
                input.maxLength = maxLength;
            }
            input.addEventListener('input', function () {
                onInput(input.value);
            });
            return input;
        }

        select(options, value, onChange) {
            var select = el('select', 'form-select form-select-sm');
            options.forEach(function (option) {
                select.appendChild(new Option(option[1], option[0]));
            });
            select.value = value;
            select.disabled = this.readOnly;
            select.addEventListener('change', function () {
                onChange(select.value);
            });
            return select;
        }

        checkbox(text, checked, onChange) {
            var label = el('label', 'cms-tl-editor__check form-check mb-0');
            var input = el('input', 'form-check-input');
            input.type = 'checkbox';
            input.checked = !!checked;
            input.disabled = this.readOnly;
            input.addEventListener('change', function () {
                onChange(input.checked);
            });
            label.appendChild(input);
            label.appendChild(el('span', 'form-check-label', text));
            return label;
        }

        /**
         * Tastatureingaben in den Feldern gehören dem Feld: Editor.js soll bei Enter keinen neuen Block anlegen,
         * bei Rücktaste den Block nicht löschen, bei Tab nicht die Werkzeugliste öffnen. Strg-/Cmd-Kürzel
         * (Speichern, Rückgängig) bleiben beim Editor; nur Strg+A markiert den Feldinhalt.
         */
        bindKeyboardIsolation(wrapper) {
            wrapper.addEventListener('keydown', function (event) {
                var target = event.target;
                var isField = target && (target.isContentEditable || /^(INPUT|SELECT|TEXTAREA|BUTTON)$/.test(target.tagName));
                if (!isField) {
                    return;
                }
                if ((event.ctrlKey || event.metaKey) && String(event.key).toLowerCase() !== 'a') {
                    return;
                }
                if (event.key === 'Enter' && target.tagName === 'INPUT') {
                    event.preventDefault();
                }
                event.stopPropagation();
            });
            wrapper.addEventListener('paste', function (event) {
                if (event.target && event.target.tagName === 'INPUT') {
                    event.stopPropagation();
                }
            });
        }

        save() {
            return {
                title: this.data.title.trim(),
                layout: this.data.layout,
                accent: this.data.accent,
                items: this.data.items.map(function (item) {
                    var media = item.media.url ? {
                        type: item.media.type || 'image',
                        url: item.media.url,
                        alt: item.media.alt.trim(),
                        caption: item.media.caption.trim()
                    } : { type: '', url: '', alt: '', caption: '' };
                    return {
                        year: item.year,
                        month: item.year ? item.month : 0,
                        label: item.label.trim(),
                        title: item.title.trim(),
                        text: isEmptyHtml(item.text) ? '' : item.text,
                        media: media,
                        link: item.link,
                        highlight: !!item.highlight,
                        outlook: !!item.outlook
                    };
                }).filter(function (item) {
                    return item.year || item.label || item.title || item.text || item.media.url;
                })
            };
        }

        validate(savedData) {
            return !!(savedData && Array.isArray(savedData.items) && savedData.items.length > 0);
        }
    }

    window.CmsTimelineBlock = CmsTimelineBlock;
    window.CMS_EDITORJS_BLOCKS = Array.isArray(window.CMS_EDITORJS_BLOCKS) ? window.CMS_EDITORJS_BLOCKS : [];
    window.CMS_EDITORJS_BLOCKS.push({ name: 'timeline', toolClass: CmsTimelineBlock, definition: {}, media: true, normalize: normalize });
}());
