/**
 * Zugriffsregeln für einzelne Blöcke im Editor.js-Editor (4.6.1).
 *
 * Im Blockmenü steht „Sichtbar für“. Der Eintrag öffnet einen Dialog mit Regel und Wirkung („Nur für“, „Nicht für“), ganz mit der
 * Tastatur bedienbar. Ein Block mit Regel trägt ein Schloss mit dem Namen der Regel als Text; es öffnet denselben Dialog.
 *
 * Gespeichert wird `tunes.cmsAccess = {"rule": 3, "mode": "only"|"except"}`. Die Angabe geht im Editor nicht verloren: Enter in einem
 * Block mit Regel und „Umwandeln in“ geben sie weiter, und zwei Blöcke mit verschiedenen Regeln verbindet die Löschtaste nicht.
 * Was eine Regel bedeutet und wer sie lockern darf, entscheidet allein der Server.
 *
 * Regeln und Texte liefert der Server am Rahmen des Editors (`data-editorjs-access-rules`, CMS\Services\Access\BlockRules). Fehlt die
 * Angabe und hat der Text keine Blockregel, bleibt der Editor ohne dieses Modul. Die Datei lädt vor editor-init.js.
 */
'use strict';

(function () {
    var NAME = 'cmsAccess';
    var ONLY = 'only';
    var EXCEPT = 'except';
    /** Arten, die mit der Löschtaste einen Nachbarn aufnehmen; bei den übrigen springt nur der Cursor. */
    var MERGING_TYPES = ['list'];
    /** Behälter: Ihre Regel gilt auch für die Blöcke darin. */
    var CONTAINERS = ['accordion', 'columns'];
    var TEXTS = {
        menu: 'Sichtbar für', all: 'Alle', only: 'Nur für: {name}', except: 'Nicht für: {name}',
        missing: 'Regel fehlt oder ist ungültig. Der Block bleibt für Besucher verborgen.',
        title: 'Wer sieht diesen Block?', rule: 'Zugriffsregel', mode: 'Wirkung',
        mode_only: 'Nur für Personen, auf die die Regel passt', mode_except: 'Nicht für Personen, auf die die Regel passt',
        apply: 'Übernehmen', cancel: 'Abbrechen', changed: 'Block sichtbar für: {state}',
        removed: 'Der Block ist für alle sichtbar, die den Inhalt lesen dürfen.',
        inside: 'Die Regel gilt auch für die Blöcke in diesem Behälter.', contains: 'Enthält Blöcke mit Zugriffsregel',
        merge: 'Diese Blöcke haben verschiedene Zugriffsregeln und lassen sich nicht verbinden.',
        hint: 'Ohne Regel sehen den Block alle, die den Inhalt lesen dürfen.',
        preserved: 'Hier lassen sich keine neuen Zugriffsregeln setzen. Vorhandene kannst du entfernen.'
    };
    var ICON = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="5" y="11" width="14" height="9" rx="2" stroke="currentColor" stroke-width="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';
    var counter = 0;

    /** Angabe eines Blocks; eine unlesbare bleibt als Regel 0 stehen, damit der Block verborgen bleibt (wie EditorJsSanitizer). */
    function read(value) {
        var valid;

        if (value === undefined) {
            return null;
        }
        valid = !!value && typeof value === 'object' && Number.isInteger(value.rule) && value.rule > 0 && (value.mode === ONLY || value.mode === EXCEPT);

        return valid ? { rule: value.rule, mode: value.mode } : { rule: 0, mode: ONLY };
    }

    /** `{cmsAccess: …}` zum Übernehmen in gespeicherte Zusatzangaben; leer ohne Regel. */
    function carry(tunes) {
        var data = tunes && typeof tunes === 'object' ? read(tunes[NAME]) : null;
        var carried = {};

        if (data) {
            carried[NAME] = data;
        }

        return carried;
    }

    function same(a, b) {
        return (a ? a.mode + ':' + a.rule : '') === (b ? b.mode + ':' + b.rule : '');
    }

    function mentions(value) {
        try {
            return JSON.stringify(value || null).indexOf('"' + NAME + '"') !== -1;
        } catch (_error) {
            return false;
        }
    }

    function element(tag, className, text) {
        var node = document.createElement(tag);

        if (className) {
            node.className = className;
        }
        if (text) {
            node.textContent = text;
        }

        return node;
    }

    /** Schloss am Block, ohne HTML-Text gebaut. */
    function lockIcon() {
        var space = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(space, 'svg');
        var path = document.createElementNS(space, 'path');

        svg.setAttribute('class', 'cms-access-badge__icon');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        path.setAttribute('d', 'M7 11h10a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2zM8 11V8a4 4 0 0 1 8 0v3');
        svg.appendChild(path);

        return svg;
    }

    /** Regeln und Zustand eines Editors. */
    function createState(holder, settings, helpers) {
        var state = {
            holder: holder,
            rules: Array.isArray(settings.rules) ? settings.rules : [],
            assign: settings.assign === true,
            tunes: {},
            births: {},
            live: null
        };

        state.text = function (key, values) {
            var text = (settings.texts && typeof settings.texts[key] === 'string' && settings.texts[key]) || TEXTS[key] || '';

            Object.keys(values || {}).forEach(function (name) {
                text = text.split('{' + name + '}').join(String(values[name]));
            });

            return text;
        };
        state.rule = function (data) {
            return data ? state.rules.filter(function (rule) { return rule.id === data.rule && rule.valid !== false; })[0] || null : null;
        };
        state.describe = function (data) {
            var rule = state.rule(data);

            if (!data) {
                return state.text('all');
            }

            return rule ? state.text(data.mode === EXCEPT ? 'except' : 'only', { name: rule.name }) : state.text('missing');
        };
        state.announce = function (text) {
            if (!state.live) {
                state.live = element('div', 'cms-access-live');
                state.live.setAttribute('role', 'status');
                state.live.setAttribute('aria-live', 'polite');
                (holder.parentNode || document.body).insertBefore(state.live, holder.nextSibling);
            }
            state.live.textContent = text;
        };
        state.accessOf = function (block) {
            var tune = block ? state.tunes[block.id] : null;

            return tune ? tune.data : null;
        };
        state.helpers = helpers;

        return state;
    }

    class CmsAccessTune {
        constructor(options, state) {
            this.api = options.api || null;
            this.block = options.block || null;
            this.state = state;
            this.data = read(options.data);
            this.badge = null;
            this.contains = false;
            if (this.block) {
                this.state.tunes[this.block.id] = this;
                this.state.births[this.block.id] = (this.state.births[this.block.id] || 0) + 1;
            }
        }

        static get isTune() {
            return true;
        }

        /** Platzhalter für Blöcke ohne Werkzeug, etwa Spalten: Ihre Zusatzangaben führt editor-init.js neben dem Editor. */
        get isStub() {
            return !!this.block && this.block.name === 'stub';
        }

        wrap(content) {
            var self = this;
            var wrapper = element('div', 'cms-access-block');

            this.badge = element(this.state.helpers.readOnly ? 'div' : 'button', 'cms-access-badge');
            this.badge.setAttribute('data-mutation-free', 'true');
            this.badge.setAttribute('contenteditable', 'false');
            this.badge.hidden = true;
            if (!this.state.helpers.readOnly) {
                this.badge.type = 'button';
                this.badge.setAttribute('aria-haspopup', 'dialog');
                this.badge.addEventListener('click', function () { self.open(); });
                // Sonst teilte Enter auf dem Knopf den Block.
                this.badge.addEventListener('keydown', function (event) { event.stopPropagation(); });
            }
            wrapper.appendChild(this.badge);
            wrapper.appendChild(content);
            this.paint();
            if (this.isStub || (this.block && this.block.name === 'accordion')) {
                window.setTimeout(function () { self.inspect(); }, 0);
            }

            return wrapper;
        }

        /** Regeln im Inneren eines Behälters und die eigene Regel eines Platzhalters nachlesen. */
        inspect() {
            var self = this;

            return this.state.helpers.savedBlock(this.block).then(function (saved) {
                self.type = saved.type || '';
                if (self.isStub) {
                    self.data = read(saved.tunes ? saved.tunes[NAME] : undefined);
                }
                self.contains = mentions(saved.data);
                self.paint();
            }).catch(function () {});
        }

        isContainer() {
            return CONTAINERS.indexOf(this.isStub ? this.type : this.block && this.block.name) !== -1;
        }

        paint() {
            var parts = [];
            var icon;

            if (!this.badge) {
                return;
            }
            if (this.data) {
                parts.push(this.state.describe(this.data));
                if (this.isContainer() && this.state.rule(this.data)) {
                    parts.push(this.state.text('inside'));
                }
            }
            if (this.contains) {
                parts.push(this.state.text('contains'));
            }
            this.badge.textContent = '';
            this.badge.hidden = parts.length === 0;
            this.badge.classList.toggle('cms-access-badge--missing', !!this.data && !this.state.rule(this.data));
            if (parts.length > 0) {
                icon = lockIcon();
                this.badge.appendChild(icon);
                this.badge.appendChild(element('span', 'cms-access-badge__text', parts.join(' · ')));
            }
        }

        render() {
            var self = this;

            if (this.state.helpers.readOnly || (!this.state.assign && !this.data)) {
                return [];
            }

            return {
                icon: ICON,
                label: this.state.text('menu') + ': ' + (this.data && !this.state.rule(this.data) ? '–' : this.state.describe(this.data)),
                name: NAME,
                closeOnActivate: true,
                onActivate: function () {
                    window.setTimeout(function () { self.open(); }, 0);
                }
            };
        }

        open() {
            openDialog(this);
        }

        /** @param {{rule: number, mode: string}|null} data @param {boolean} quiet ohne Ansage */
        assign(data, quiet) {
            var self = this;

            if (same(this.data, data)) {
                return Promise.resolve();
            }
            this.data = data;
            this.paint();

            return Promise.resolve(this.isStub ? this.keep() : null).then(function () {
                if (self.block && typeof self.block.dispatchChange === 'function') {
                    self.block.dispatchChange();
                }
                self.state.helpers.notifyChanged(self.state.holder);
                if (!quiet) {
                    self.state.announce(data ? self.state.text('changed', { state: self.state.describe(data) }) : self.state.text('removed'));
                }
            });
        }

        keep() {
            var self = this;

            return this.state.helpers.savedBlock(this.block).then(function (saved) {
                var tunes = Object.assign({}, saved.tunes || {});

                delete tunes[NAME];
                if (self.data) {
                    tunes[NAME] = { rule: self.data.rule, mode: self.data.mode };
                }
                self.state.helpers.keepTunes(saved, Object.keys(tunes).length > 0 ? tunes : null);
            });
        }

        save() {
            return this.data && !this.isStub ? { rule: this.data.rule, mode: this.data.mode } : undefined;
        }
    }

    function focusBlock(tune) {
        var index = tune.api && tune.api.blocks ? tune.api.blocks.getBlockIndex(tune.block.id) : undefined;
        var node = tune.block.holder;

        if (node && !node.contains(document.activeElement) && typeof index === 'number' && index >= 0) {
            try {
                tune.api.caret.setToBlock(index, 'default');
            } catch (_error) {
                // Der Block hat kein Textfeld.
            }
        }
        if (node && !node.contains(document.activeElement)) {
            node.tabIndex = -1;
            node.focus();
        }
    }

    function openDialog(tune) {
        var state = tune.state;
        var id = 'cmsAccessDialog' + (counter += 1);
        var dialog = element('dialog', 'cms-access-dialog');
        var form = element('form', 'cms-access-dialog__form');
        var title = element('h2', 'h3', state.text('title'));
        var ruleLabel = element('label', 'form-label', state.text('rule'));
        var select = element('select', 'form-select');
        var modes = element('fieldset', 'cms-access-dialog__modes');
        var hint = element('p', 'form-hint');
        var buttons = element('div', 'cms-access-dialog__buttons');
        var cancel = element('button', 'btn', state.text('cancel'));
        var apply = element('button', 'btn btn-primary', state.text('apply'));
        var radios = {};
        var option = function (value, text) {
            var node = element('option', '', text);

            node.value = String(value);
            select.appendChild(node);
        };
        var update = function () {
            var chosen = select.value !== '';
            var hints = [];

            modes.disabled = !chosen || select.value === '0' || !state.assign;
            if (!state.assign) {
                hints.push(state.text('preserved'));
            }
            if (select.value === '0') {
                hints.push(state.text('missing'));
            } else if (!chosen) {
                hints.push(state.text('hint'));
            } else if (tune.isContainer()) {
                hints.push(state.text('inside'));
            }
            hint.textContent = hints.join(' ');
        };

        title.id = id + 'Title';
        hint.id = id + 'Hint';
        select.id = id + 'Rule';
        ruleLabel.htmlFor = select.id;
        select.setAttribute('aria-describedby', hint.id);
        dialog.setAttribute('aria-labelledby', title.id);

        option('', state.text('all'));
        if (tune.data && !state.rule(tune.data)) {
            option(0, '–');
        }
        state.rules.forEach(function (rule) {
            if (rule.valid !== false && (state.assign || (tune.data && tune.data.rule === rule.id))) {
                option(rule.id, rule.name);
            }
        });
        select.value = !tune.data ? '' : (state.rule(tune.data) ? String(tune.data.rule) : '0');

        modes.appendChild(element('legend', 'form-label', state.text('mode')));
        [ONLY, EXCEPT].forEach(function (mode) {
            var label = element('label', 'form-check');
            var input = element('input', 'form-check-input');

            input.type = 'radio';
            input.name = id + 'Mode';
            input.value = mode;
            input.checked = (tune.data ? tune.data.mode : ONLY) === mode;
            radios[mode] = input;
            label.appendChild(input);
            label.appendChild(element('span', 'form-check-label', state.text('mode_' + mode)));
            modes.appendChild(label);
        });
        cancel.type = 'button';
        apply.type = 'submit';
        buttons.appendChild(cancel);
        buttons.appendChild(apply);
        [title, ruleLabel, select, modes, hint, buttons].forEach(function (node) { form.appendChild(node); });
        dialog.appendChild(form);
        select.addEventListener('change', update);
        update();

        cancel.addEventListener('click', function () { dialog.close(); });
        form.addEventListener('submit', function (event) {
            var rule = parseInt(select.value, 10) || 0;

            event.preventDefault();
            // „–“ steht für eine fehlende Regel: Sie bleibt, bis jemand eine andere wählt.
            if (select.value !== '0') {
                tune.assign(rule > 0 ? { rule: rule, mode: radios[EXCEPT].checked ? EXCEPT : ONLY } : null);
            }
            dialog.close();
        });
        dialog.addEventListener('close', function () {
            dialog.remove();
            focusBlock(tune);
        });
        document.body.appendChild(dialog);
        dialog.showModal();
        select.focus();
    }

    // ── Regel weitergeben ───────────────────────────────────────────────────────────────────────────────────────

    /** Steht der Cursor ohne Auswahl ganz am Anfang bzw. Ende des Blocks? */
    function caretAt(blockNode, atStart) {
        var selection = window.getSelection();
        var fields = blockNode.querySelectorAll('[contenteditable="true"]');
        var field = fields[atStart ? 0 : fields.length - 1];
        var range;
        var rest;

        if (!field || !selection || selection.rangeCount === 0 || !selection.isCollapsed || !field.contains(selection.anchorNode)) {
            return false;
        }
        range = selection.getRangeAt(0);
        rest = document.createRange();
        rest.selectNodeContents(field);
        if (atStart) {
            rest.setEnd(range.startContainer, range.startOffset);
        } else {
            rest.setStart(range.endContainer, range.endOffset);
        }

        return rest.toString().replace(/\u200b/g, '') === '';
    }

    function blockIds(editor) {
        var ids = [];
        var index;

        for (index = 0; index < editor.blocks.getBlocksCount(); index += 1) {
            ids.push(editor.blocks.getBlockByIndex(index).id);
        }

        return ids;
    }

    function bindKeys(state, editor) {
        var holder = state.holder;
        var handler = function (event) {
            var target = event.target;
            var node = target && target.closest && !target.closest('.cms-access-badge') ? target.closest('.ce-block') : null;
            var index = node && holder.contains(node) ? editor.blocks.getBlockIndex(node.dataset.id) : undefined;
            var block = typeof index === 'number' && index >= 0 ? editor.blocks.getBlockByIndex(index) : null;
            var backwards = event.key === 'Backspace';
            var access;
            var known;
            var other;

            if (!block || event.isComposing || event.keyCode === 229) {
                return;
            }
            access = state.accessOf(block);
            if (access && ((event.key === 'Enter' && !event.shiftKey) || backwards || event.key === 'Delete')) {
                // Ein Block, der dabei entsteht, setzt den Text fort, auch ein Absatz aus einem Listenpunkt. Ohne die Regel stünde er offen da.
                known = blockIds(editor);
                window.setTimeout(function () {
                    blockIds(editor).forEach(function (id) {
                        var tune = known.indexOf(id) === -1 ? state.tunes[id] : null;

                        if (tune && !tune.data) {
                            tune.assign({ rule: access.rule, mode: access.mode }, true);
                        }
                    });
                }, 0);
            }
            if ((!backwards && event.key !== 'Delete') || event.defaultPrevented) {
                return;
            }
            other = editor.blocks.getBlockByIndex(index + (backwards ? -1 : 1));
            if (!other || (backwards && (index === 0 || block.name === 'list')) || same(access, state.accessOf(other)) || block.isEmpty || other.isEmpty
                || MERGING_TYPES.indexOf((backwards ? other : block).name) === -1 || !caretAt(node, backwards)) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            state.helpers.notice(editor, state.text('merge'));
            state.announce('');
            state.announce(state.text('merge'));
        };

        holder.addEventListener('keydown', handler, true);

        return function () {
            holder.removeEventListener('keydown', handler, true);
            if (state.live) {
                state.live.remove();
                state.live = null;
            }
        };
    }

    /** „Umwandeln in“ ersetzt den Block durch einen neuen an derselben Stelle. Rückgängig legt Blöcke mit bekannter Kennung neu an. */
    function inherit(state, events) {
        var removed = [];
        var added = [];

        (Array.isArray(events) ? events : [events]).forEach(function (event) {
            if (event && event.detail && event.detail.target) {
                if (event.type === 'block-removed') {
                    removed.push(event.detail);
                } else if (event.type === 'block-added') {
                    added.push(event.detail);
                }
            }
        });
        if (removed.length === 1 && added.length === 1 && removed[0].index === added[0].index && removed[0].target.id !== added[0].target.id) {
            var before = state.tunes[removed[0].target.id];
            var after = state.tunes[added[0].target.id];

            // Wer den einzigen Block löscht, bekommt einen leeren ohne Regel.
            if (before && before.data && after && !after.data && state.births[added[0].target.id] === 1 && !(before.api.blocks.getBlocksCount() === 1 && added[0].target.isEmpty)) {
                after.assign({ rule: before.data.rule, mode: before.data.mode }, true);
            }
        }
    }

    /**
     * Blockregeln für einen Editor; null, wenn er keine braucht.
     *
     * @param {HTMLElement} holder
     * @param {object} data geladener Text
     * @param {{readOnly: boolean, savedBlock: Function, keepTunes: Function, notifyChanged: Function, notice: Function}} helpers
     */
    function create(holder, data, helpers) {
        var frame = holder.closest('[data-editorjs-access-rules]');
        var settings = null;
        var state;
        var tune;

        if (frame) {
            try {
                settings = JSON.parse(frame.getAttribute('data-editorjs-access-rules'));
            } catch (_error) {
                settings = null;
            }
        }
        if (!settings && !mentions(data)) {
            return null;
        }
        state = createState(holder, settings || {}, helpers);
        // Editor.js kopiert die Einstellungen eines Werkzeugs; der gemeinsame Zustand kommt deshalb über die Klasse.
        tune = class extends CmsAccessTune {
            constructor(options) {
                super(options, state);
            }
        };

        return {
            name: NAME,
            tool: { class: tune },
            bind: function (editor) { return bindKeys(state, editor); },
            changed: function (events) { inherit(state, events); }
        };
    }

    window.CmsEditorAccessRules = { create: create, carry: carry };
}());
