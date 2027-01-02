/**
 * Prüfhilfe für Barrierefreiheit (4.5.4, V50-13).
 *
 * Im Editor (views/partials/accessibility-card.php): prüft den Text, wie er gerade im Formular steht, zeigt die Funde, springt zum Block
 * und blendet Funde aus. Im Bericht: lässt „Jetzt prüfen“ in kurzen Schritten mit Fortschrittsanzeige laufen.
 */
(function () {
    'use strict';

    function setupCard(card) {
        var form = document.getElementById(card.getAttribute('data-form'));
        var editors = JSON.parse(card.getAttribute('data-editors'));
        var texts = JSON.parse(card.getAttribute('data-texts'));
        var button = card.querySelector('[data-accessibility-check]');
        var status = card.querySelector('[data-accessibility-status]');
        var list = card.querySelector('[data-accessibility-list]');
        var template = card.querySelector('template');
        var busy = false;

        if (!form) {
            return;
        }

        function editorOf(locale) {
            var holder = document.querySelector(editors[locale] + ' .editorjs-holder');

            return holder && holder.cmsEditorInstance ? holder.cmsEditorInstance : null;
        }

        /** Felder des Formulars mit dem Text, der gerade im Editor steht. Das Formular selbst bleibt unverändert. */
        function collect() {
            var saved = {};
            var open = [];
            var plain = false;

            Object.keys(editors).forEach(function (locale) {
                var editor = editorOf(locale);

                if (!editor) {
                    plain = true;
                    return;
                }
                open.push(Promise.resolve(editor.isReady).then(function () { return editor.save(); }).then(function (output) {
                    saved[locale === 'de' ? 'content' : 'content_' + locale] = JSON.stringify(window.cmsNormalizeEditorJsData ? window.cmsNormalizeEditorJsData(output, true) : output);
                }));
            });
            // Ersatz-Editoren ohne Blöcke schreiben ihren Text selbst in das Formular.
            if (plain && window.cmsContentEditor && typeof window.cmsContentEditor.syncAll === 'function') {
                open.push(window.cmsContentEditor.syncAll());
            }

            return Promise.all(open).then(function () {
                var body = new FormData(form);

                Object.keys(saved).forEach(function (name) { body.set(name, saved[name]); });

                return body;
            });
        }

        function send(body) {
            body.set('accessibility_token', button.value);

            return fetch(card.getAttribute('data-url'), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: body })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (!data.success) {
                        throw new Error(data.message);
                    }

                    return data;
                });
        }

        function say(text) {
            status.textContent = text;
        }

        function fail(error) {
            // Meldungen des Servers stehen für sich; Netz- und Lesefehler bekommen einen verständlichen Text.
            say(error && error.constructor === Error && error.message ? error.message : texts.error_failed);
        }

        function jump(finding) {
            var editor = editorOf(finding.locale);
            var block = null;
            var index;
            var group;

            if (finding.field === 'custom_fields') {
                group = document.getElementById('customFieldsCard');
                if (group) {
                    group.open = true;
                    group.scrollIntoView({ block: 'start' });
                    group.querySelector('summary').focus({ preventScroll: true });
                }
                return;
            }
            if (editor) {
                // Die Nummer der Stelle kann sich seit der Prüfung verschoben haben; die Kennung des Blocks nicht.
                block = (finding.block_id ? editor.blocks.getById(finding.block_id) : editor.blocks.getBlockByIndex(finding.block_index)) || null;
            }
            if (!block) {
                say(texts.jump_gone);
                status.focus();
                return;
            }
            for (group = block.holder.closest('details'); group; group = group.parentElement.closest('details')) {
                group.open = true;
            }
            block.holder.scrollIntoView({ block: 'center' });
            index = editor.blocks.getBlockIndex(block.id);
            try {
                editor.caret.setToBlock(index, 'start');
            } catch (_error) {
                // Blöcke ohne Textfeld nehmen keinen Cursor an.
            }
            if (!block.holder.contains(document.activeElement)) {
                block.holder.tabIndex = -1;
                block.holder.addEventListener('blur', function () { block.holder.removeAttribute('tabindex'); }, { once: true });
                block.holder.focus({ preventScroll: true });
            }
        }

        function row(finding) {
            var element = template.content.firstElementChild.cloneNode(true);
            var known = finding.id !== null;
            var reason = element.querySelector('[data-accessibility-reason]');
            var values = {
                severity_label: finding.severity_label,
                label: finding.label,
                place: finding.place ? '· ' + finding.place : '',
                excerpt: finding.excerpt ? '„' + finding.excerpt + '“' : '',
                help: finding.help,
                state: finding.ignored ? texts.ignored_as.replace('%s', function () { return finding.reason_label; }) : (known ? '' : texts.hide_later)
            };

            Object.keys(values).forEach(function (name) {
                var target = element.querySelector('[data-f="' + name + '"]');

                target.textContent = values[name];
                target.hidden = values[name] === '';
            });
            element.querySelector('.badge').classList.add(finding.severity_class);
            element.querySelector('[data-accessibility-jump]').hidden = finding.block_index === null && finding.field !== 'custom_fields';
            element.querySelector('[data-accessibility-jump]').addEventListener('click', function () { jump(finding); });
            Array.from(reason.options).forEach(function (option) {
                if (finding.reasons.indexOf(option.value) === -1) {
                    option.remove();
                }
            });
            reason.hidden = !known || finding.ignored;
            reason.setAttribute('aria-label', texts.reason_for.replace('%s', function () { return finding.label; }));
            element.querySelectorAll('[data-accessibility-mark]').forEach(function (mark) {
                var action = mark.getAttribute('data-accessibility-mark');

                mark.hidden = !known || finding.ignored !== (action === 'restore');
                mark.addEventListener('click', function () {
                    var body = new FormData();

                    if (busy) {
                        return;
                    }
                    body.set('accessibility_action', action);
                    body.set('finding_id', finding.id);
                    body.set('reason', reason.value);
                    busy = true;
                    send(body).then(function (data) {
                        busy = false;
                        check(data.message);
                    }).catch(function (error) {
                        busy = false;
                        fail(error);
                    });
                });
            });

            return element;
        }

        /** Hinweise zu Zugriffsregeln; sie lassen sich nicht ausblenden. */
        function showAccess(notes) {
            var box = card.querySelector('[data-accessibility-access]');

            box.hidden = notes.length === 0;
            box.querySelector('ul').replaceChildren.apply(box.querySelector('ul'), notes.map(function (note) {
                var item = document.createElement('li');

                item.textContent = note;

                return item;
            }));
        }

        function check(before) {
            if (busy) {
                return;
            }
            busy = true;
            button.setAttribute('aria-disabled', 'true');
            say(texts.checking);
            collect().then(send).then(function (data) {
                var findings = data.result.findings;

                // Ausgeblendetes steht am Ende.
                findings = findings.filter(function (finding) { return !finding.ignored; }).concat(findings.filter(function (finding) { return finding.ignored; }));
                list.replaceChildren.apply(list, findings.map(row));
                list.hidden = findings.length === 0;
                showAccess(data.result.access || []);
                say((before ? before + ' ' : '') + data.message);
                if (before) {
                    // Die Schaltfläche, die den Fokus hatte, gibt es nicht mehr.
                    status.focus();
                }
            }).catch(fail).then(function () {
                busy = false;
                button.removeAttribute('aria-disabled');
            });
        }

        button.addEventListener('click', function (event) {
            event.preventDefault();
            check('');
        });

        // Aus dem Bericht: Karte öffnen und prüfen, sobald alle Editoren bereit sind.
        if (window.location.hash === '#' + card.id) {
            (function begin() {
                if (Object.keys(editors).every(editorOf)) {
                    // Beim Start klappt admin-content-editor.js alle Karten zu.
                    card.open = true;
                    card.scrollIntoView({ block: 'start' });
                    check('');
                } else {
                    document.addEventListener('cms-editor-ready', begin, { once: true });
                }
            })();
        }
    }

    function setupRun(form) {
        var config = JSON.parse(form.getAttribute('data-accessibility-run'));
        var progress = document.querySelector('[data-accessibility-progress]');

        if (!progress || !window.cmsBatchRunner) {
            return;
        }
        form.addEventListener('submit', function (event) {
            var button = form.querySelector('button[type="submit"]');
            var running = document.querySelector('[data-accessibility-running]');

            event.preventDefault();
            if (button.disabled) {
                return;
            }
            button.disabled = true;
            if (running) {
                running.remove();
            }
            progress.classList.remove('d-none');
            // Der Server kennt nur einen Durchgang und findet ihn selbst; die Nummer hier ist ein Platzhalter.
            window.cmsBatchRunner.create({
                container: progress.firstElementChild,
                endpoint: config.endpoint,
                token: config.token,
                stepAction: 'step',
                onDone: function () { window.location.reload(); },
                onError: function () { button.disabled = false; }
            }).start(1);
        });
    }

    document.querySelectorAll('[data-accessibility-card]').forEach(setupCard);
    document.querySelectorAll('[data-accessibility-run]').forEach(setupRun);
})();
