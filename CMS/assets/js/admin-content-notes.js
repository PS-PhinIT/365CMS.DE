/**
 * Notizen und Aufgaben im Editor (4.5.1, V50-08), Karte aus views/partials/content-notes.php.
 *
 * Ohne dieses Skript arbeiten dieselben Formulare mit Seitenwechsel. Mit ihm bleiben ungespeicherte Änderungen im Editor stehen, Notizen
 * hängen am Block im offenen Editor, und der Rand zeigt, wo es welche gibt. Texte von Personen kommen nur über `textContent` auf die Seite.
 * Die Markierungen liegen neben dem Editor, nicht darin: Eine Notiz gilt deshalb nie als Änderung am Inhalt.
 */
(function () {
    'use strict';

    var SEARCH_DELAY = 300;

    function plain(text) {
        return String(text || '').replace(/[\s\u00a0]+/g, ' ').trim();
    }

    function cut(text, length) {
        return text.length > length ? text.slice(0, length - 1) + '…' : text;
    }

    function json(panel, name) {
        try {
            return JSON.parse(panel.getAttribute(name) || '');
        } catch (_error) {
            return {};
        }
    }

    function setup(panel) {
        var texts = json(panel, 'data-texts');
        var blockTypes = json(panel, 'data-block-types');
        var notes = json(panel, 'data-notes');
        var me = panel.getAttribute('data-me');
        var selector = panel.getAttribute('data-editor');
        var form = panel.querySelector('[data-notes-composer]');
        var fields = form.elements;
        var status = panel.querySelector('[data-notes-status]');
        var opener = null;
        var holder = null;
        var editor = null;
        var markers = null;
        var observers = [];
        /** Notiz => Kennung ihres Blocks im offenen Editor; sie weicht bei älteren Inhalten von der gespeicherten ab */
        var live = {};
        var shown = '';
        var frame = 0;
        var searchTimer = 0;
        var searchNumber = 0;

        function part(root, name) {
            return root.querySelector('[data-f="' + name + '"]');
        }

        function fill(name, value) {
            return String(texts[name] || '').replace(/%[sd]/, function () { return value; });
        }

        function say(message, ok) {
            status.textContent = message;
            status.className = 'cms-notes__status' + (message ? ' alert alert-' + (ok ? 'success' : 'danger') : '');
        }

        // ── Blöcke im Editor ─────────────────────────────────────────────────

        function blocks() {
            var list = [];
            var count;
            var index;
            var block;

            if (!editor || !editor.blocks) {
                return list;
            }
            count = editor.blocks.getBlocksCount();
            for (index = 0; index < count; index++) {
                block = editor.blocks.getBlockByIndex(index);
                if (block && block.holder) {
                    list.push({ id: block.id, type: block.name, holder: block.holder, api: block, index: index, text: blockText(block.holder) });
                }
            }

            return list;
        }

        function blockText(element) {
            var parts = Array.prototype.filter.call(element.querySelectorAll('[contenteditable="true"]'), function (field) {
                return !field.closest('[data-cms-editor-ui]') && !field.querySelector('[contenteditable="true"]');
            }).map(function (field) { return field.textContent; });

            return plain(parts.join(' ')).slice(0, 300);
        }

        function blockLabel(block, withText) {
            var label = (block.index + 1) + '. ' + (blockTypes[block.type] || block.type);

            return withText && block.text ? label + ': ' + cut(block.text, 60) : label;
        }

        /** Block einer Notiz: über die Kennung, sonst über Art und Text, wenn es ihn genau einmal gibt. */
        function blockOf(note, list) {
            var found;

            if (!note.block_id) {
                return null;
            }
            found = list.filter(function (block) { return block.id === live[note.id]; })[0]
                || list.filter(function (block) { return block.id === note.block_id; })[0];
            if (!found && note.excerpt) {
                found = list.filter(function (block) { return block.type === note.block_type && block.text === note.excerpt; });
                found = found.length === 1 ? found[0] : null;
            }

            return found || null;
        }

        // ── Liste ────────────────────────────────────────────────────────────

        function noteElement(note, list, reply) {
            var element = panel.querySelector('[data-notes-template="' + (reply ? 'reply' : 'note') + '"]').content.firstElementChild.cloneNode(true);
            var edit = element.querySelector('[data-note-open="edit"]');

            element.id = 'contentNote-' + note.id;
            element.setAttribute('data-note', note.id);
            element.querySelectorAll('input[name="note_id"]').forEach(function (input) { input.value = note.id; });
            element.querySelectorAll('[data-note-open]').forEach(function (link) {
                link.href = link.getAttribute('href').replace('&note=0&', '&note=' + note.id + '&');
            });
            part(element, 'author').textContent = note.author;
            part(element, 'created').textContent = note.created;
            part(element, 'edited').hidden = !note.edited;
            part(element, 'body').textContent = note.body;
            part(element, 'mentions_row').hidden = note.mentions.length === 0;
            part(element, 'mentions').textContent = note.mentions.map(function (person) { return person.name; }).join(', ');
            part(element, 'notified').hidden = !note.notify;
            part(element, 'notified').textContent = note.notified ? fill('notified_at', note.notified) : texts.notify_on;
            part(element, 'delete').hidden = !note.can_edit;
            edit.textContent = note.can_edit ? texts.edit : texts.edit_task;
            if (reply) {
                edit.hidden = !note.can_edit;

                return element;
            }
            part(element, 'task').hidden = !note.assignee;
            part(element, 'assignee').textContent = note.assignee ? note.assignee.name : '';
            part(element, 'due_row').hidden = !note.due;
            part(element, 'due').textContent = note.due;
            part(element, 'overdue').hidden = !note.overdue;
            element.querySelector('[data-note-form="resolve"]').hidden = note.status === 'done';
            element.querySelector('[data-note-form="reopen"]').hidden = note.status !== 'done';
            note.replies.forEach(function (answer) { part(element, 'replies').append(noteElement(answer, list, true)); });
            part(element, 'replies').hidden = note.replies.length === 0;

            return element;
        }

        function groupOf(note, block) {
            return note.status === 'done' ? 'done' : (note.block_id && !(editor ? block : note.position !== null) ? 'unassigned' : 'open');
        }

        function render(force) {
            var list = blocks();
            var rows = notes.map(function (note) {
                var block = blockOf(note, list);

                return { note: note, block: block, group: groupOf(note, block), rank: !note.block_id ? -1 : (block ? block.index : (!editor && note.position !== null ? note.position : 1e9)) };
            }).sort(function (a, b) { return a.rank - b.rank || a.note.id - b.note.id; });
            var order = rows.map(function (row) { return row.group + row.note.id; }).join();
            var open = rows.filter(function (row) { return row.note.status !== 'done'; }).length;
            var count = panel.querySelector('[data-notes-count]');

            if (force || order !== shown) {
                shown = order;
                panel.querySelectorAll('[data-notes-group]').forEach(function (group) {
                    var members = rows.filter(function (row) { return row.group === group.getAttribute('data-notes-group'); });

                    group.querySelector('ol').replaceChildren.apply(group.querySelector('ol'), members.map(function (row) { return noteElement(row.note, list, false); }));
                    group.hidden = members.length === 0;
                });
            }
            rows.forEach(function (row) {
                var element = panel.querySelector('#contentNote-' + row.note.id);
                var jump = part(element, 'jump');

                jump.hidden = !row.block;
                part(element, 'block').hidden = !!row.block;
                jump.textContent = row.block ? blockLabel(row.block, true) : '';
                part(element, 'block').textContent = row.block ? '' : (!row.note.block_id ? texts.whole_content
                    : (row.group === 'unassigned' || editor ? texts.unassigned + (row.note.excerpt ? ': ' + cut(row.note.excerpt, 60) : '') : row.note.block_label));
            });
            panel.querySelector('[data-notes-empty]').hidden = notes.length > 0;
            count.hidden = open === 0;
            count.textContent = fill('open_count', open);
            renderOptions(list);
            renderMarkers(rows, list);
        }

        /** Auswahl „Gehört zu“ nach dem Stand im Editor; eine Zuordnung ohne Block bleibt wählbar. */
        function renderOptions(list) {
            var select = fields.block;
            var value = select.value;
            var kept = Array.prototype.find.call(select.options, function (option) { return option.value === value; });

            if (!editor || document.activeElement === select) {
                return;
            }
            select.replaceChildren(new Option(texts.whole_content, ''));
            list.forEach(function (block) { select.add(new Option(blockLabel(block, true), block.id)); });
            if (value && !list.some(function (block) { return block.id === value; }) && kept) {
                select.add(kept);
            }
            select.value = value;
        }

        // ── Markierungen am Rand ─────────────────────────────────────────────

        function renderMarkers(rows, list) {
            var host;
            var top;

            if (!holder || !editor) {
                return;
            }
            host = holder.parentElement;
            if (!markers) {
                markers = document.createElement('div');
                markers.className = 'cms-note-markers';
                markers.setAttribute('data-cms-editor-ui', '');
                host.classList.add('cms-note-host');
                host.append(markers);
            }
            top = host.getBoundingClientRect().top + host.clientTop;
            markers.replaceChildren.apply(markers, list.map(function (block) {
                var open = rows.filter(function (row) { return row.block && row.block.id === block.id && row.note.status !== 'done'; });
                var button;
                var label;

                if (open.length === 0) {
                    return null;
                }
                button = document.createElement('button');
                label = (open.length === 1 ? texts.marker_one : texts.marker_many.replace('%d', open.length)).replace('%s', function () { return blockLabel(block, false); });
                button.type = 'button';
                button.className = 'cms-note-marker';
                button.textContent = open.length;
                button.title = label;
                button.setAttribute('aria-label', label);
                button.style.top = Math.round(block.holder.getBoundingClientRect().top - top) + 'px';
                button.addEventListener('click', function () { showNote(open[0].note.id); });

                return button;
            }).filter(Boolean));
        }

        /** Beim Speichern des Inhalts mitschicken, welcher Block hier zu welcher Notiz gehört: Ältere Texte haben gespeichert noch keine Kennungen. */
        function shareBlocks() {
            var target = holder && holder.closest('form');
            var name = 'content_note_blocks_' + panel.getAttribute('data-locale');
            var input = target && target.elements[name];

            if (!target) {
                return;
            }
            if (!input) {
                input = document.createElement('input');
                input.type = 'hidden';
                input.name = name;
                target.append(input);
            }
            input.value = Object.keys(live).map(function (id) { return id + ':' + live[id]; }).join(',');
        }

        function refresh() {
            if (!frame) {
                frame = window.requestAnimationFrame(function () {
                    frame = 0;
                    render(false);
                });
            }
        }

        function showNote(id) {
            var element = panel.querySelector('#contentNote-' + id);
            var group = element && element.closest('details[data-notes-group]');

            if (!element) {
                return;
            }
            if (group) {
                group.open = true;
            }
            element.scrollIntoView({ block: 'center' });
            element.focus({ preventScroll: true });
        }

        function attach(target) {
            var redactor;
            var list;

            if (!selector || !target || !target.closest(selector) || !target.cmsEditorInstance) {
                return;
            }
            observers.forEach(function (observer) { observer.disconnect(); });
            if (markers) {
                markers.remove();
                markers = null;
            }
            holder = target;
            editor = target.cmsEditorInstance;
            list = blocks();
            notes.forEach(function (note) {
                var block = note.position !== null ? list[note.position] : null;

                if (!list.some(function (item) { return item.id === note.block_id; }) && block && block.type === note.block_type) {
                    live[note.id] = block.id;
                }
            });
            redactor = holder.querySelector('.codex-editor__redactor') || holder;
            observers = [new MutationObserver(refresh), new ResizeObserver(refresh)];
            observers[0].observe(redactor, { childList: true });
            observers[1].observe(redactor);
            holder.addEventListener('input', refresh);
            render(false);
            shareBlocks();
        }

        // ── Formular ─────────────────────────────────────────────────────────

        function personRow(value) {
            return form.querySelector('[data-person="' + value + '"]');
        }

        function addPerson(person) {
            var row = personRow(person.id);

            if (String(person.id) === me) {
                return null;
            }
            if (!row) {
                row = panel.querySelector('[data-notes-template="person"]').content.firstElementChild.cloneNode(true);
                row.setAttribute('data-person', person.id);
                row.querySelectorAll('[data-f="name"]').forEach(function (element, index) { element.textContent = (index ? ': ' : '') + person.name; });
                row.querySelectorAll('input').forEach(function (input) { input.value = person.id; });
                form.querySelector('.cms-notes__persons').append(row);
            }

            return row;
        }

        /** Personen ohne Auswahl entfernen, „Niemand“ und „Ich“ bleiben. */
        function clearPeople(all) {
            form.querySelectorAll('[data-person]').forEach(function (row) {
                var value = row.getAttribute('data-person');

                if (value !== '' && value !== me && (all || !row.querySelector('input:checked'))) {
                    row.remove();
                }
            });
        }

        function compose(mode, note, block) {
            var reply = mode === 'reply' || (mode === 'edit' && note.parent_id > 0);
            var own = mode !== 'edit' || note.can_edit;
            var people = mode === 'edit' ? note.mentions.concat(note.assignee ? [note.assignee] : []) : [];
            var assigned;
            var current;

            form.querySelector('[data-notes-form-title]').textContent = mode === 'reply' ? fill('reply_to', note.author)
                : (mode === 'edit' ? texts[reply ? 'edit_reply_heading' : (own ? 'edit_heading' : 'edit_task')] : texts.new);
            fields.mode.value = mode;
            fields.note_id.value = mode === 'edit' ? note.id : 0;
            fields.parent_id.value = mode === 'reply' ? note.id : 0;
            fields.body.value = mode === 'edit' ? note.body : '';
            fields.notify.checked = mode === 'edit' && note.notify;
            fields.due_on.value = mode === 'edit' && !reply ? note.due_on : '';
            fields.people_q.value = '';
            form.querySelector('[data-notes-people-status]').textContent = '';
            clearPeople(true);
            people.forEach(addPerson);
            form.querySelectorAll('input[name="mentions[]"]').forEach(function (input) {
                input.checked = mode === 'edit' && note.mentions.some(function (person) { return String(person.id) === input.value; });
            });
            assigned = mode === 'edit' && note.assignee ? String(note.assignee.id) : '';
            form.querySelectorAll('input[name="assignee"]').forEach(function (input) { input.checked = input.value === assigned; });
            fields.block.value = block || '';
            if (mode === 'edit' && !reply && note.block_id) {
                current = blockOf(note, blocks());
                fields.block.value = current ? current.id : note.block_id;
                if (fields.block.value === '' || fields.block.selectedIndex < 0) {
                    fields.block.add(new Option(texts.unassigned + (note.excerpt ? ': ' + cut(note.excerpt, 60) : ''), note.block_id, true, true));
                }
            }
            applyMode(reply, own);
            form.querySelector('[data-notes-submit]').value = { reply: 'reply', edit: 'update' }[mode] || 'create';
            form.querySelector('[data-notes-submit]').textContent = { reply: texts.reply, edit: texts.save }[mode] || texts.new;
            form.querySelector('[data-notes-cancel]').hidden = mode === 'new';
        }

        function applyMode(reply, own) {
            form.querySelectorAll('[data-notes-task]').forEach(function (element) {
                element.hidden = reply;
                element.querySelectorAll('input, select').forEach(function (field) { field.disabled = reply; });
            });
            form.querySelectorAll('[data-notes-own]').forEach(function (element) { element.hidden = !own; });
            form.querySelectorAll('[data-person]').forEach(function (row) {
                var value = row.getAttribute('data-person');
                var mention = own && value !== '' && value !== me;

                part(row, 'assign').hidden = reply;
                row.querySelector('input[name="assignee"]').disabled = reply;
                part(row, 'mention').hidden = !mention;
                row.querySelector('input[name="mentions[]"]').disabled = !mention;
                row.hidden = reply && !mention;
            });
        }

        function openForm(focus) {
            form.scrollIntoView({ block: 'nearest' });
            focus.focus();
        }

        function findNote(id) {
            var found = null;

            notes.forEach(function (note) {
                [note].concat(note.replies).forEach(function (candidate) {
                    found = candidate.id === id ? candidate : found;
                });
            });

            return found;
        }

        /** Gewählter Block, wie er jetzt im Editor steht; er muss noch nicht gespeichert sein. */
        function chosenBlock() {
            var block = !fields.block.disabled && fields.block.value ? blocks().filter(function (item) { return item.id === fields.block.value; })[0] : null;

            if (!block || block.type === 'stub') {
                return Promise.resolve('');
            }

            return Promise.resolve(block.api.save()).then(function (saved) {
                return saved && saved.data ? JSON.stringify({ id: block.id, type: block.type, data: saved.data }) : '';
            }, function () { return ''; });
        }

        function send(data) {
            return fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (response) {
                return response.json();
            }).then(function (answer) {
                if (!answer || typeof answer.success !== 'boolean') {
                    throw new Error('answer');
                }

                return answer;
            }).catch(function () {
                return { success: false, message: texts.error_network };
            });
        }

        function apply(answer, button) {
            button.disabled = false;
            say(answer.message, answer.success);
            if (!answer.success) {
                button.focus();

                return false;
            }
            notes = answer.notes;
            render(true);

            return true;
        }

        function search(typed) {
            var term = plain(fields.people_q.value);
            var number = ++searchNumber;
            var data;

            if (typed && term.length < 2) {
                clearPeople(false);

                return;
            }
            data = new FormData(form);
            data.set('action', 'people');
            send(data).then(function (answer) {
                if (number !== searchNumber) {
                    return;
                }
                clearPeople(false);
                (answer.people || []).forEach(addPerson);
                applyMode(fields.block.disabled, !form.querySelector('[data-notes-own]').hidden);
                form.querySelector('[data-notes-people-status]').textContent = answer.success && answer.people.length ? fill('people_found', answer.people.length) : answer.message;
            });
        }

        // ── Bedienung ────────────────────────────────────────────────────────

        panel.addEventListener('submit', function (event) {
            var target = event.target;
            var button = event.submitter || target.querySelector('button[type="submit"]');
            var id = Number(target.elements.note_id.value);
            var data;

            event.preventDefault();
            if (button.disabled) {
                return;
            }
            if (target === form && button.value === 'people') {
                window.clearTimeout(searchTimer);
                search(false);

                return;
            }
            button.disabled = true;
            if (target !== form) {
                send(new FormData(target)).then(function (answer) {
                    var editing = Number(fields.note_id.value) || Number(fields.parent_id.value);

                    if (apply(answer, button)) {
                        if (editing && !findNote(editing)) {
                            compose('new');
                        }
                        if (findNote(id)) {
                            showNote(id);
                        } else {
                            status.focus();
                        }
                    }
                });

                return;
            }
            chosenBlock().then(function (block) {
                data = new FormData(form);
                data.set('action', button.value);
                data.set('block_json', block);

                return send(data);
            }).then(function (answer) {
                var chosen = fields.block.value;

                if (answer.success) {
                    delete live[answer.note_id];
                    if (chosen) {
                        live[answer.note_id] = chosen;
                    }
                    shareBlocks();
                }
                if (apply(answer, button)) {
                    compose('new');
                    showNote(answer.note_id);
                }
            });
        });

        panel.addEventListener('click', function (event) {
            var link = event.target.closest('[data-note-open]');
            var jump = event.target.closest('[data-f="jump"]');
            var element = event.target.closest('[data-note]');
            var note = element ? findNote(Number(element.getAttribute('data-note'))) : null;
            var block;

            if (event.target.closest('[data-notes-cancel]')) {
                event.preventDefault();
                compose('new');
                if (opener && opener.isConnected) {
                    opener.focus();
                }
            } else if (link && note) {
                event.preventDefault();
                opener = link;
                compose(link.getAttribute('data-note-open'), note);
                openForm(form.querySelector('[data-notes-own]').hidden ? fields.block : fields.body);
            } else if (jump && note) {
                block = blockOf(note, blocks());
                if (block) {
                    block.holder.scrollIntoView({ block: 'center' });
                    try {
                        editor.caret.setToBlock(block.index, 'start');
                    } catch (_error) {
                        // Blöcke ohne Textfeld nehmen keinen Cursor an.
                    }
                }
            }
        });

        fields.people_q.addEventListener('input', function () {
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(function () { search(true); }, SEARCH_DELAY);
        });

        document.addEventListener('cms-editor-note', function (event) {
            if (!selector || !event.target.closest(selector)) {
                return;
            }
            if (fields.mode.value !== 'new') {
                compose('new');
            }
            fields.block.blur();
            renderOptions(blocks());
            fields.block.value = event.detail.id;
            // Das Blockmenü schließt erst nach dem Klick und gibt den Fokus dabei zurück.
            window.setTimeout(function () { openForm(fields.body); }, 0);
        });
        document.addEventListener('cms-editor-ready', function (event) { attach(event.target); });
        window.addEventListener('resize', refresh);

        status.tabIndex = -1;
        render(true);
        attach(selector ? document.querySelector(selector + ' .editorjs-holder') : null);
        if (/^#contentNote-\d+$/.test(window.location.hash)) {
            showNote(Number(window.location.hash.slice(13)));
        }
    }

    function start() {
        document.querySelectorAll('[data-content-notes]').forEach(setup);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
