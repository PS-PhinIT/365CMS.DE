/**
 * Editor.js-Block „Vorfallsanzeige“ (`incidents`): Zeitstrahl für Störungen, Ausfälle, Sicherheitsvorfälle,
 * Sicherheitslücken, Wartungen und Updates eines Anbieters (Cloud, On-Premises, hybrid).
 *
 * Blockdaten: { title, provider, layout: timeline|compact|cards, order: desc|asc|manual, timezone: Europe/Berlin|UTC,
 *   showFilter, items: [{ title, start, end, status, type, severity, environment, services[], regions, reference,
 *   impact, causeVendor, authority, causeAuthority, workaround, cves[], cvss, cvssVector, exploited, fixedIn,
 *   links: [{ label, url }], updates: [{ time, status, text }] }] }
 * Zeitpunkte: „YYYY-MM-DDTHH:MM“ oder nur „YYYY-MM-DD“ in der gewählten Zeitzone; „end“ leer = andauernd/offen.
 * Der Server bereinigt und rendert (IncidentBlock.php); die Vorschau kommt über window.CMSBlockPreview und nutzt
 * dieselben Frontend-Dateien (css/incidents.css, js/incidents.js).
 */
(function () {
    'use strict';

    var MAX_ITEMS = 50;
    var MAX_UPDATES = 20;
    var MAX_LINKS = 6;
    var SCRIPT_SRC = document.currentScript && document.currentScript.src ? document.currentScript.src : '';
    var SCRIPT_PATTERN = /js\/editor-blocks\/incident-block(?:\.min)?\.js.*$/;
    var LAYOUTS = [['timeline', 'Zeitstrahl (vertikal)'], ['compact', 'Kompakt (Liste)'], ['cards', 'Kacheln (Raster)']];
    var ORDERS = [['desc', 'Neueste zuerst'], ['asc', 'Älteste zuerst'], ['manual', 'Reihenfolge im Editor']];
    var TIMEZONES = [['Europe/Berlin', 'Deutschland (MEZ/MESZ)'], ['UTC', 'UTC']];
    var STATUSES = [
        ['investigating', 'Wird untersucht'],
        ['identified', 'Ursache erkannt'],
        ['monitoring', 'Behoben, wird beobachtet'],
        ['resolved', 'Behoben'],
        ['scheduled', 'Geplant']
    ];
    var TYPES = [
        ['outage', 'Ausfall'],
        ['degradation', 'Beeinträchtigung'],
        ['security', 'Sicherheitsvorfall'],
        ['vulnerability', 'Sicherheitslücke'],
        ['dataBreach', 'Datenschutzvorfall'],
        ['maintenance', 'Wartung'],
        ['update', 'Update / Patch'],
        ['change', 'Änderung / Ankündigung'],
        ['other', 'Sonstiges']
    ];
    var SEVERITIES = [['critical', 'Kritisch'], ['high', 'Hoch'], ['medium', 'Mittel'], ['low', 'Niedrig'], ['info', 'Information']];
    var ENVIRONMENTS = [['', '– nicht angegeben –'], ['cloud', 'Cloud'], ['onprem', 'On-Premises'], ['hybrid', 'Hybrid (Cloud und On-Premises)']];
    var RICH_FIELDS = [
        ['impact', 'Auswirkung', 'Was merken Nutzer? Welche Funktionen sind betroffen?'],
        ['causeVendor', 'Ursache laut Hersteller', 'Ursache, wie der Anbieter sie angibt …'],
        ['causeAuthority', 'Ursache / Bewertung laut Behörde', 'Einschätzung von BSI, CISA, ENISA … (optional)'],
        ['workaround', 'Workaround / Maßnahmen', 'Was können Betroffene tun? Welche Updates sind nötig?']
    ];
    var CVE_PATTERN = /^CVE-\d{4}-\d{4,7}$/;
    var INLINE_RULES = { b: true, strong: true, i: true, em: true, u: true, br: true };
    var ICON = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>';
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

    function label(options, value) {
        var found = options.filter(function (option) { return option[0] === value; })[0];
        return found ? found[1] : value;
    }

    function flag(value) {
        return value === true || value === 1 || value === '1' || value === 'true';
    }

    function pad(number) {
        return (number < 10 ? '0' : '') + number;
    }

    /** „YYYY-MM-DDTHH:MM“ bzw. „YYYY-MM-DD“; sonst leer. */
    function normalizeDateTime(value) {
        var match = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?/.exec(str(value).trim());
        if (!match) {
            return '';
        }
        var date = match[1] + '-' + match[2] + '-' + match[3];
        return match[4] !== undefined ? date + 'T' + match[4] + ':' + match[5] : date;
    }

    function nowValue() {
        var now = new Date();
        now.setMinutes(Math.floor(now.getMinutes() / 5) * 5);
        return now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate()) + 'T' + pad(now.getHours()) + ':' + pad(now.getMinutes());
    }

    function splitList(value, pattern, max, transform) {
        var list = [];
        (Array.isArray(value) ? value : str(value).split(pattern)).forEach(function (entry) {
            var clean = str(entry).trim();
            if (transform) {
                clean = transform(clean);
            }
            if (clean !== '' && list.indexOf(clean) === -1 && list.length < max) {
                list.push(clean);
            }
        });
        return list;
    }

    function normalizeItem(item) {
        item = item && typeof item === 'object' ? item : {};
        return {
            title: str(item.title, 180),
            start: normalizeDateTime(item.start),
            end: normalizeDateTime(item.end),
            status: pick(item.status, STATUSES, 'investigating'),
            type: pick(item.type, TYPES, 'outage'),
            severity: pick(item.severity, SEVERITIES, 'medium'),
            environment: pick(item.environment, ENVIRONMENTS, ''),
            services: splitList(item.services, /[,;\n]+/, 20),
            regions: str(item.regions, 180),
            reference: str(item.reference, 120),
            impact: cleanHtml(item.impact),
            causeVendor: cleanHtml(item.causeVendor),
            authority: str(item.authority, 120),
            causeAuthority: cleanHtml(item.causeAuthority),
            workaround: cleanHtml(item.workaround),
            cves: splitList(item.cves, /[\s,;]+/, 20, function (entry) { return entry.toUpperCase(); }),
            cvss: str(item.cvss, 4),
            cvssVector: str(item.cvssVector, 200),
            exploited: flag(item.exploited),
            fixedIn: str(item.fixedIn, 120),
            links: (Array.isArray(item.links) ? item.links : []).slice(0, MAX_LINKS).map(function (link) {
                link = link && typeof link === 'object' ? link : {};
                return { label: str(link.label, 120), url: str(link.url, 2000).trim() };
            }),
            updates: (Array.isArray(item.updates) ? item.updates : []).slice(0, MAX_UPDATES).map(function (update) {
                update = update && typeof update === 'object' ? update : {};
                return { time: normalizeDateTime(update.time), status: pick(update.status, [['', '']].concat(STATUSES), ''), text: cleanHtml(update.text) };
            })
        };
    }

    function normalize(data) {
        data = data && typeof data === 'object' ? data : {};
        return {
            title: str(data.title, 180),
            provider: str(data.provider, 120),
            layout: pick(data.layout, LAYOUTS, 'timeline'),
            order: pick(data.order, ORDERS, 'desc'),
            timezone: pick(data.timezone, TIMEZONES, 'Europe/Berlin'),
            showFilter: data.showFilter === undefined ? true : flag(data.showFilter),
            items: (Array.isArray(data.items) ? data.items : []).slice(0, MAX_ITEMS).map(normalizeItem)
        };
    }

    function formatDateTime(value) {
        if (!value) {
            return '';
        }
        var parts = value.split('T');
        var date = parts[0].split('-');
        return date[2] + '.' + date[1] + '.' + date[0] + (parts[1] ? ', ' + parts[1] : '');
    }

    function isEmptyHtml(html) {
        var probe = inertContainer();
        probe.innerHTML = String(html || '');
        return probe.textContent.replace(/ /g, ' ').trim() === '';
    }

    function assetBase() {
        return SCRIPT_SRC ? SCRIPT_SRC.replace(SCRIPT_PATTERN, '') : '/assets/';
    }

    /** Frontend-Stylesheet und -Skript einmalig im Editor laden (Vorschau). */
    function ensurePreviewAssets() {
        var base = assetBase();
        if (!document.querySelector('link[data-cms-incidents-styles]')) {
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = base + 'css/incidents.css';
            link.setAttribute('data-cms-incidents-styles', '');
            document.head.appendChild(link);
        }
        if (window.CmsIncidents || document.querySelector('script[data-cms-incidents-script]')) {
            return Promise.resolve();
        }
        return new Promise(function (resolve) {
            var script = document.createElement('script');
            script.src = base + 'js/incidents.js';
            script.setAttribute('data-cms-incidents-script', '');
            script.onload = function () { resolve(); };
            script.onerror = function () { resolve(); };
            document.head.appendChild(script);
        });
    }

    function ensureEditorStyles() {
        if (document.querySelector('link[data-cms-incidents-editor-styles]')) {
            return;
        }
        var link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = assetBase() + 'css/incidents-editor.css';
        link.setAttribute('data-cms-incidents-editor-styles', '');
        document.head.appendChild(link);
    }

    class CmsIncidentBlock {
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
            this.sortDescending = true;
            if (this.data.items.length === 0) {
                this.data.items.push(normalizeItem({ start: nowValue() }));
            }
            if (this.data.items.length <= 2) {
                this.data.items.forEach(function (item, index) {
                    this.open[index] = true;
                }, this);
            }
            ensureEditorStyles();
        }

        static get toolbox() {
            return { title: 'Vorfallsanzeige', icon: ICON };
        }

        static get isReadOnlySupported() {
            return true;
        }

        // Editor.js bereinigt jedes Feld: Texte mit Inline-Formatierung, alles andere bereinigt der Server.
        static get sanitize() {
            return {
                title: true,
                provider: true,
                layout: true,
                order: true,
                timezone: true,
                showFilter: true,
                items: {
                    title: true,
                    start: true,
                    end: true,
                    status: true,
                    type: true,
                    severity: true,
                    environment: true,
                    services: true,
                    regions: true,
                    reference: true,
                    impact: INLINE_RULES,
                    causeVendor: INLINE_RULES,
                    authority: true,
                    causeAuthority: INLINE_RULES,
                    workaround: INLINE_RULES,
                    cves: true,
                    cvss: true,
                    cvssVector: true,
                    exploited: true,
                    fixedIn: true,
                    links: { label: true, url: true },
                    updates: { time: true, status: true, text: INLINE_RULES }
                }
            };
        }

        render() {
            var self = this;
            var wrapper = el('div', 'cms-editorjs-tool cms-inc-editor');
            var head = el('div', 'cms-inc-editor__head');
            var badge = el('span', 'cms-inc-editor__icon');
            var count = el('span', 'cms-inc-editor__count');
            var settings = el('div', 'cms-inc-editor__settings');
            var list = el('ol', 'cms-inc-editor__items');
            var footer = el('div', 'cms-inc-editor__footer');
            var add = button('btn btn-sm btn-primary cms-inc-editor__add', '+ Vorfall hinzufügen');
            var sort = button('btn btn-sm btn-outline-secondary', 'Nach Beginn sortieren', 'Einträge nach Beginn sortieren (erneut klicken: umgekehrt)');
            var toggleAll = button('btn btn-sm btn-outline-secondary', 'Alle aufklappen');
            var previewToggle = button('btn btn-sm btn-outline-secondary cms-inc-editor__preview-toggle', 'Vorschau anzeigen');
            var status = el('div', 'cms-inc-editor__status form-hint');
            var preview = el('div', 'cms-inc-editor__preview');

            badge.innerHTML = ICON;
            badge.setAttribute('aria-hidden', 'true');
            status.setAttribute('role', 'status');
            preview.hidden = true;
            preview.setAttribute('aria-live', 'polite');
            preview.dataset.mutationFree = 'true';

            head.appendChild(badge);
            head.appendChild(el('strong', 'cms-inc-editor__name', 'Vorfallsanzeige'));
            head.appendChild(count);
            wrapper.appendChild(head);

            settings.appendChild(this.field('Überschrift (optional)', this.input('text', this.data.title, 'z. B. Störungen und Sicherheitsmeldungen', function (value) {
                self.data.title = value;
            }, 180), 'cms-inc-editor__field--wide'));
            settings.appendChild(this.field('Anbieter / Hersteller (optional)', this.input('text', this.data.provider, 'z. B. Microsoft 365', function (value) {
                self.data.provider = value;
            }, 120), 'cms-inc-editor__field--wide'));
            settings.appendChild(this.field('Darstellung', this.select(LAYOUTS, this.data.layout, function (value) {
                self.data.layout = value;
                self.refreshPreview();
            })));
            settings.appendChild(this.field('Reihenfolge', this.select(ORDERS, this.data.order, function (value) {
                self.data.order = value;
                self.refreshPreview();
            })));
            settings.appendChild(this.field('Zeitzone der Angaben', this.select(TIMEZONES, this.data.timezone, function (value) {
                self.data.timezone = value;
                self.refreshPreview();
            }), 'cms-inc-editor__field--wide'));
            settings.appendChild(this.checkbox('Filter im Frontend anzeigen', this.data.showFilter, function (checked) {
                self.data.showFilter = checked;
                self.refreshPreview();
            }));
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
            var entry = el('li', 'cms-inc-editor__entry');
            var bar = el('div', 'cms-inc-editor__entry-bar');
            var toggle = button('cms-inc-editor__entry-toggle');
            var number = el('span', 'cms-inc-editor__entry-number', String(index + 1));
            var summary = el('span', 'cms-inc-editor__entry-summary');
            var actions = el('div', 'cms-inc-editor__entry-actions');
            var body = el('div', 'cms-inc-editor__entry-body');
            var bodyId = 'cmsIncidentEntry' + (++uid);
            var isOpen = !!this.open[index];

            entry.classList.toggle('is-open', isOpen);
            toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            toggle.setAttribute('aria-controls', bodyId);
            body.id = bodyId;
            body.hidden = !isOpen;

            toggle.appendChild(number);
            toggle.appendChild(summary);
            bar.appendChild(toggle);

            var updateSummary = function () {
                var active = item.status !== 'resolved' && item.status !== 'scheduled';
                summary.textContent = '';
                summary.appendChild(el('strong', '', formatDateTime(item.start) || 'Ohne Beginn'));
                summary.appendChild(el('span', '', item.title ? ' · ' + item.title : ' · (ohne Titel)'));
                var chip = el('em', 'cms-inc-editor__entry-chip' + (active ? ' is-active' : ''), label(SEVERITIES, item.severity) + ' · ' + label(STATUSES, item.status));
                summary.appendChild(chip);
                SEVERITIES.forEach(function (option) {
                    entry.classList.toggle('is-severity-' + option[0], item.severity === option[0]);
                });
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
                var up = button('cms-inc-editor__action', '↑', 'Nach oben');
                var down = button('cms-inc-editor__action', '↓', 'Nach unten');
                var copy = button('cms-inc-editor__action', '⧉', 'Duplizieren');
                var remove = button('cms-inc-editor__action cms-inc-editor__action--danger', '✕', 'Eintrag löschen');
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

            // Vorfall
            var title = this.input('text', item.title, 'z. B. Exchange Online: verzögerte Zustellung', function (value) {
                item.title = value;
                updateSummary();
            }, 180);
            title.classList.add('cms-inc-editor__title-input');
            body.appendChild(this.field('Name des Vorfalls', title, 'cms-inc-editor__field--full'));

            var classify = el('div', 'cms-inc-editor__row');
            classify.appendChild(this.field('Art', this.select(TYPES, item.type, function (value) {
                item.type = value;
                self.refreshPreview();
            })));
            classify.appendChild(this.field('Schweregrad', this.select(SEVERITIES, item.severity, function (value) {
                item.severity = value;
                updateSummary();
                self.refreshPreview();
            })));
            classify.appendChild(this.field('Status', this.select(STATUSES, item.status, function (value) {
                item.status = value;
                updateSummary();
                self.refreshPreview();
            })));
            classify.appendChild(this.field('Betrieb', this.select(ENVIRONMENTS, item.environment, function (value) {
                item.environment = value;
                self.refreshPreview();
            })));
            body.appendChild(classify);

            // Zeitraum
            var period = this.section('Zeitraum');
            var times = el('div', 'cms-inc-editor__row');
            times.appendChild(this.dateTimeField('Beginn (von)', item.start, function (value) {
                item.start = value;
                updateSummary();
            }));
            times.appendChild(this.dateTimeField('Ende (bis)', item.end, function (value) {
                item.end = value;
            }));
            period.appendChild(times);
            period.appendChild(el('span', 'cms-inc-editor__hint', 'Uhrzeit optional. Ohne Ende gilt der Vorfall als andauernd (bzw. offen, wenn er behoben oder geplant ist); die Dauer berechnet die Anzeige.'));
            body.appendChild(period);

            // Betroffen
            var affected = this.section('Betroffen');
            var affectedRow = el('div', 'cms-inc-editor__row');
            affectedRow.appendChild(this.field('Betroffene Dienste', this.input('text', item.services.join(', '), 'z. B. Exchange Online, Teams, Outlook', function (value) {
                item.services = splitList(value, /[,;\n]+/, 20);
            }, 2000), 'cms-inc-editor__field--full'));
            affectedRow.appendChild(this.field('Regionen (optional)', this.input('text', item.regions, 'z. B. EU, Nordamerika', function (value) {
                item.regions = value;
            }, 180), 'cms-inc-editor__field--wide'));
            affectedRow.appendChild(this.field('Kennung des Anbieters (optional)', this.input('text', item.reference, 'z. B. EX123456, KB5034441', function (value) {
                item.reference = value;
            }, 120), 'cms-inc-editor__field--wide'));
            affected.appendChild(affectedRow);
            body.appendChild(affected);

            // Beschreibung und Ursache
            var cause = this.section('Auswirkung und Ursache');
            RICH_FIELDS.forEach(function (def) {
                if (def[0] === 'causeAuthority') {
                    cause.appendChild(self.field('Behörde (optional)', self.input('text', item.authority, 'z. B. BSI, CISA, ENISA, Datenschutzbehörde', function (value) {
                        item.authority = value;
                    }, 120), 'cms-inc-editor__field--wide'));
                }
                cause.appendChild(self.textField(item, def[0], def[1], def[2]));
            });
            body.appendChild(cause);

            // Sicherheit
            body.appendChild(this.securitySection(item));

            // Verlauf und Links
            body.appendChild(this.updatesSection(item));
            body.appendChild(this.linksSection(item));

            entry.appendChild(bar);
            entry.appendChild(body);

            return entry;
        }

        securitySection(item) {
            var self = this;
            var section = this.section('Sicherheit (CVE, CVSS, Patch)');
            var row = el('div', 'cms-inc-editor__row');
            var hint = el('span', 'cms-inc-editor__hint');
            var cves = this.input('text', item.cves.join(', '), 'z. B. CVE-2026-12345, CVE-2026-23456', function (value) {
                var raw = splitList(value, /[\s,;]+/, 20, function (entry) { return entry.toUpperCase(); });
                var invalid = raw.filter(function (entry) { return !CVE_PATTERN.test(entry); });
                item.cves = raw.filter(function (entry) { return CVE_PATTERN.test(entry); });
                cves.classList.toggle('cms-inc-editor__invalid', invalid.length > 0);
                hint.textContent = invalid.length ? 'Keine gültige CVE-Kennung (Format CVE-JJJJ-NNNN): ' + invalid.join(', ') : '';
            }, 2000);
            var cvss = this.input('text', item.cvss, 'z. B. 9.8', function (value) {
                var normalized = value.replace(',', '.').trim();
                var number = parseFloat(normalized);
                var valid = normalized === '' || (/^\d{1,2}(?:\.\d)?$/.test(normalized) && number >= 0 && number <= 10);
                item.cvss = valid ? normalized : '';
                cvss.classList.toggle('cms-inc-editor__invalid', !valid);
            }, 4);
            cvss.inputMode = 'decimal';
            cvss.classList.add('cms-inc-editor__cvss');

            row.appendChild(this.field('CVE-Kennungen', cves, 'cms-inc-editor__field--full'));
            row.appendChild(this.field('CVSS-Basiswert (0–10)', cvss));
            row.appendChild(this.field('CVSS-Vektor (optional)', this.input('text', item.cvssVector, 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H', function (value) {
                item.cvssVector = value.trim();
            }, 200), 'cms-inc-editor__field--wide'));
            row.appendChild(this.field('Behoben in (Version / Patch)', this.input('text', item.fixedIn, 'z. B. Build 15.2.1544.14, KB5034441', function (value) {
                item.fixedIn = value;
            }, 120), 'cms-inc-editor__field--wide'));
            row.appendChild(this.checkbox('Wird aktiv ausgenutzt', item.exploited, function (checked) {
                item.exploited = checked;
                self.refreshPreview();
            }));
            section.appendChild(row);
            section.appendChild(hint);
            hint.setAttribute('role', 'status');

            return section;
        }

        updatesSection(item) {
            var self = this;
            var section = this.section('Verlauf (Statusmeldungen)');
            var list = el('ol', 'cms-inc-editor__sublist');
            var add = button('btn btn-sm btn-outline-primary', '+ Meldung hinzufügen');

            var draw = function () {
                list.textContent = '';
                item.updates.forEach(function (update, index) {
                    var row = el('li', 'cms-inc-editor__subitem');
                    row.appendChild(self.dateTimeField('Zeitpunkt', update.time, function (value) {
                        update.time = value;
                    }));
                    row.appendChild(self.field('Status', self.select([['', '– unverändert –']].concat(STATUSES), update.status, function (value) {
                        update.status = value;
                    })));
                    if (!self.readOnly) {
                        var tools = el('div', 'cms-inc-editor__subitem-actions');
                        var up = button('cms-inc-editor__action', '↑', 'Meldung nach oben');
                        var remove = button('cms-inc-editor__action cms-inc-editor__action--danger', '✕', 'Meldung löschen');
                        up.disabled = index === 0;
                        up.addEventListener('click', function () {
                            item.updates.splice(index - 1, 0, item.updates.splice(index, 1)[0]);
                            draw();
                            self.notify();
                        });
                        remove.addEventListener('click', function () {
                            item.updates.splice(index, 1);
                            draw();
                            self.notify();
                        });
                        tools.appendChild(up);
                        tools.appendChild(remove);
                        row.appendChild(tools);
                    }
                    row.appendChild(self.textField(update, 'text', 'Meldung', 'Was hat der Anbieter mitgeteilt?'));
                    list.appendChild(row);
                });
                add.disabled = item.updates.length >= MAX_UPDATES;
            };

            add.addEventListener('click', function () {
                if (item.updates.length >= MAX_UPDATES) {
                    return;
                }
                item.updates.push({ time: nowValue(), status: '', text: '' });
                draw();
                self.notify();
            });

            section.appendChild(list);
            if (!this.readOnly) {
                section.appendChild(add);
            }
            draw();

            return section;
        }

        linksSection(item) {
            var self = this;
            var section = this.section('Weitere Informationen (externe Links)');
            var list = el('ul', 'cms-inc-editor__sublist');
            var add = button('btn btn-sm btn-outline-primary', '+ Link hinzufügen');

            var draw = function () {
                list.textContent = '';
                item.links.forEach(function (link, index) {
                    var row = el('li', 'cms-inc-editor__subitem');
                    row.appendChild(self.field('Bezeichnung', self.input('text', link.label, 'z. B. Statusseite, Advisory, BSI-Warnung', function (value) {
                        link.label = value;
                    }, 120), 'cms-inc-editor__field--wide'));
                    var url = self.input('url', link.url, 'https://…', function (value) {
                        link.url = value.trim();
                        url.classList.toggle('cms-inc-editor__invalid', link.url !== '' && !/^(https?:\/\/|\/(?!\/))/i.test(link.url));
                    }, 2000);
                    row.appendChild(self.field('URL', url, 'cms-inc-editor__field--wide'));
                    if (!self.readOnly) {
                        var tools = el('div', 'cms-inc-editor__subitem-actions');
                        var remove = button('cms-inc-editor__action cms-inc-editor__action--danger', '✕', 'Link löschen');
                        remove.addEventListener('click', function () {
                            item.links.splice(index, 1);
                            draw();
                            self.notify();
                        });
                        tools.appendChild(remove);
                        row.appendChild(tools);
                    }
                    list.appendChild(row);
                });
                add.disabled = item.links.length >= MAX_LINKS;
            };

            add.addEventListener('click', function () {
                if (item.links.length >= MAX_LINKS) {
                    return;
                }
                item.links.push({ label: '', url: '' });
                draw();
                self.notify();
            });

            section.appendChild(list);
            if (!this.readOnly) {
                section.appendChild(add);
            }
            draw();

            return section;
        }

        textField(target, key, labelText, placeholder) {
            var self = this;
            var wrap = el('div', 'cms-inc-editor__field cms-inc-editor__field--full');
            var labelId = 'cmsIncidentText' + (++uid);
            var labelNode = el('span', 'cms-inc-editor__label', labelText);
            var tools = el('div', 'cms-inc-editor__format');
            var editable = el('div', 'cms-inc-editor__text');

            labelNode.id = labelId;
            editable.contentEditable = this.readOnly ? 'false' : 'true';
            editable.setAttribute('role', 'textbox');
            editable.setAttribute('aria-multiline', 'true');
            editable.setAttribute('aria-labelledby', labelId);
            editable.dataset.placeholder = placeholder || '';
            editable.innerHTML = target[key] || '';
            editable.classList.toggle('is-empty', isEmptyHtml(target[key]));

            var sync = function () {
                target[key] = isEmptyHtml(editable.innerHTML) ? '' : editable.innerHTML.trim();
                editable.classList.toggle('is-empty', target[key] === '');
            };

            [['bold', 'B', 'Fett (Strg+B)'], ['italic', 'I', 'Kursiv (Strg+I)'], ['underline', 'U', 'Unterstrichen (Strg+U)']].forEach(function (def) {
                var b = button('cms-inc-editor__format-btn cms-inc-editor__format-btn--' + def[0], def[1], def[2]);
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

            wrap.appendChild(labelNode);
            if (!this.readOnly) {
                wrap.appendChild(tools);
            }
            wrap.appendChild(editable);

            return wrap;
        }

        /** Datum (Pflicht für einen Zeitpunkt) und Uhrzeit (optional) als getrennte Felder. */
        dateTimeField(labelText, value, onChange) {
            var wrap = el('div', 'cms-inc-editor__field cms-inc-editor__datetime');
            var labelId = 'cmsIncidentTime' + (++uid);
            var group = el('div', 'cms-inc-editor__row');
            var parts = String(value || '').split('T');
            var date = el('input', 'form-control form-control-sm');
            var time = el('input', 'form-control form-control-sm');
            var clear = button('cms-inc-editor__action', '✕', labelText + ' leeren');

            date.type = 'date';
            time.type = 'time';
            date.value = parts[0] || '';
            time.value = parts[1] || '';
            date.readOnly = this.readOnly;
            time.readOnly = this.readOnly;
            date.setAttribute('aria-labelledby', labelId);
            time.setAttribute('aria-label', labelText + ' – Uhrzeit');
            time.disabled = date.value === '';

            var sync = function () {
                time.disabled = date.value === '';
                onChange(date.value ? date.value + (time.value ? 'T' + time.value.slice(0, 5) : '') : '');
            };
            date.addEventListener('input', sync);
            date.addEventListener('change', sync);
            time.addEventListener('input', sync);
            time.addEventListener('change', sync);
            clear.addEventListener('click', function () {
                date.value = '';
                time.value = '';
                sync();
            });

            var labelNode = el('span', 'cms-inc-editor__label', labelText);
            labelNode.id = labelId;
            wrap.appendChild(labelNode);
            group.appendChild(date);
            group.appendChild(time);
            if (!this.readOnly) {
                group.appendChild(clear);
            }
            wrap.appendChild(group);

            return wrap;
        }

        section(titleText) {
            var section = el('fieldset', 'cms-inc-editor__section');
            section.appendChild(el('legend', 'cms-inc-editor__section-title', titleText));
            return section;
        }

        addItem() {
            if (this.data.items.length >= MAX_ITEMS) {
                this.setStatus('Maximal ' + MAX_ITEMS + ' Vorfälle je Anzeige.');
                return;
            }
            this.data.items.push(normalizeItem({ start: nowValue() }));
            this.open[this.data.items.length - 1] = true;
            this.renderItems();
            this.focusEntry(this.data.items.length - 1);
            this.notify();
        }

        duplicateItem(index) {
            if (this.data.items.length >= MAX_ITEMS) {
                this.setStatus('Maximal ' + MAX_ITEMS + ' Vorfälle je Anzeige.');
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
            var hasContent = item && (item.title || item.impact || item.causeVendor || item.cves.length || item.updates.length);
            if (hasContent && !window.confirm('Vorfall „' + (item.title || formatDateTime(item.start) || (index + 1)) + '“ wirklich löschen?')) {
                return;
            }
            this.data.items.splice(index, 1);
            this.shiftOpen(index, -1);
            this.renderItems();
            this.setStatus('Vorfall gelöscht.');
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
            var actions = this.nodes.list.children[target] ? this.nodes.list.children[target].querySelectorAll('.cms-inc-editor__entry-actions .cms-inc-editor__action') : [];
            var focusTarget = actions[delta < 0 ? 0 : 1];
            if (focusTarget && !focusTarget.disabled) {
                focusTarget.focus();
            }
            this.notify();
        }

        sortItems() {
            var descending = this.sortDescending;
            var indexed = this.data.items.map(function (item, index) { return { item: item, index: index, open: this.open[index] }; }, this);
            indexed.sort(function (a, b) {
                var ka = a.item.start;
                var kb = b.item.start;
                if (!ka || !kb) {
                    return ka === kb ? a.index - b.index : (!ka ? 1 : -1);
                }
                if (ka === kb) {
                    return a.index - b.index;
                }
                return (ka < kb ? -1 : 1) * (descending ? -1 : 1);
            });
            this.data.items = indexed.map(function (entry) { return entry.item; });
            this.open = {};
            indexed.forEach(function (entry, index) {
                this.open[index] = entry.open;
            }, this);
            this.sortDescending = !descending;
            this.renderItems();
            this.setStatus(descending ? 'Sortiert: neueste zuerst.' : 'Sortiert: älteste zuerst.');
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
            var input = entry ? entry.querySelector('.cms-inc-editor__title-input') : null;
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
            this.nodes.count.textContent = total + ' / ' + MAX_ITEMS + ' Vorfälle';
            this.nodes.count.classList.toggle('is-full', total >= MAX_ITEMS);
            this.nodes.add.disabled = total >= MAX_ITEMS;
            this.nodes.add.title = total >= MAX_ITEMS ? 'Maximal ' + MAX_ITEMS + ' Vorfälle je Anzeige' : '';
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
            Promise.all([window.CMSBlockPreview.render('incidents', this.save(), {}), ensurePreviewAssets()]).then(function (result) {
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
                if (window.CmsIncidents && typeof window.CmsIncidents.init === 'function') {
                    window.CmsIncidents.init(preview);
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
            var wrap = el('label', 'cms-inc-editor__field' + (modifier ? ' ' + modifier : ''));
            wrap.appendChild(el('span', 'cms-inc-editor__label', labelText));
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
            var labelNode = el('label', 'cms-inc-editor__check form-check mb-0');
            var input = el('input', 'form-check-input');
            input.type = 'checkbox';
            input.checked = !!checked;
            input.disabled = this.readOnly;
            input.addEventListener('change', function () {
                onChange(input.checked);
            });
            labelNode.appendChild(input);
            labelNode.appendChild(el('span', 'form-check-label', text));
            return labelNode;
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
                provider: this.data.provider.trim(),
                layout: this.data.layout,
                order: this.data.order,
                timezone: this.data.timezone,
                showFilter: !!this.data.showFilter,
                items: this.data.items.map(function (item) {
                    var clean = {
                        title: item.title.trim(),
                        start: item.start,
                        end: item.end,
                        status: item.status,
                        type: item.type,
                        severity: item.severity,
                        environment: item.environment,
                        services: item.services.slice(),
                        regions: item.regions.trim(),
                        reference: item.reference.trim(),
                        authority: item.authority.trim(),
                        cves: item.cves.slice(),
                        cvss: item.cvss,
                        cvssVector: item.cvssVector,
                        exploited: !!item.exploited,
                        fixedIn: item.fixedIn.trim(),
                        links: item.links.filter(function (link) { return link.url !== ''; }).map(function (link) {
                            return { label: link.label.trim(), url: link.url };
                        }),
                        updates: item.updates.filter(function (update) { return update.time || !isEmptyHtml(update.text); }).map(function (update) {
                            return { time: update.time, status: update.status, text: isEmptyHtml(update.text) ? '' : update.text };
                        })
                    };
                    RICH_FIELDS.forEach(function (def) {
                        clean[def[0]] = isEmptyHtml(item[def[0]]) ? '' : item[def[0]];
                    });
                    return clean;
                }).filter(function (item) {
                    return item.title || item.start || item.impact || item.causeVendor || item.services.length || item.cves.length || item.updates.length;
                })
            };
        }

        validate(savedData) {
            return !!(savedData && Array.isArray(savedData.items) && savedData.items.length > 0);
        }
    }

    window.CmsIncidentBlock = CmsIncidentBlock;
    window.CMS_EDITORJS_BLOCKS = Array.isArray(window.CMS_EDITORJS_BLOCKS) ? window.CMS_EDITORJS_BLOCKS : [];
    window.CMS_EDITORJS_BLOCKS.push({ name: 'incidents', toolClass: CmsIncidentBlock, definition: {}, normalize: normalize });
}());
