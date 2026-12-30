/**
 * KI-Hilfe im Editor eigener Inhaltstypen (4.4.3): Kurztext vorschlagen oder überarbeiten, Deutsch nach Englisch übersetzen.
 *
 * Das Ergebnis steht nur im Formular. Gespeichert wird erst mit dem Speichern des Eintrags, jeder Schritt lässt sich zurücknehmen.
 */
(function () {
    'use strict';

    var config = document.querySelector('[data-ai-assist]');
    if (!config) {
        return;
    }

    function field(name, suffix) {
        return config.form.elements[name + suffix] || null;
    }

    function editor(suffix) {
        var holder = document.querySelector('#entryContent' + suffix + ' .editorjs-holder');

        return holder ? holder.cmsEditorInstance || null : null;
    }

    function content(suffix) {
        var instance = editor(suffix);

        return instance ? instance.save().then(function (saved) {
            // Ein leerer Editor enthält einen leeren Absatz.
            saved.blocks = saved.blocks.filter(function (block) {
                return block.type !== 'paragraph' || String(block.data.text || '').replace(/<br\s*\/?>|&nbsp;/gi, '').trim() !== '';
            });

            return saved;
        }) : Promise.resolve({ blocks: [] });
    }

    function request(values) {
        var body = new URLSearchParams(values);
        body.set('csrf_token', config.getAttribute('data-token'));
        body.set('type', config.getAttribute('data-type'));

        return fetch('/admin/ai-assist', { method: 'POST', body: body, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (response) {
                return response.json().catch(function () {
                    throw new Error('Der KI-Dienst hat nicht geantwortet. Bitte später noch einmal versuchen.');
                });
            })
            .then(function (data) {
                if (!data.success) {
                    throw new Error(data.error);
                }

                return data;
            });
    }

    function setField(target, value) {
        if (target && value) {
            target.value = value;
            target.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    /** Titel und Kurztext zuerst, dann Block für Block: So bleibt jede Anfrage klein und zählt zusammen nur einmal. */
    function translate(status) {
        var target = editor('_en');

        return content('').then(function (source) {
            var steps = source.blocks.map(function (block) { return [block]; });
            var blocks = [];
            var session = '';
            var meta = { title: field('title', '').value, excerpt: (field('excerpt', '') || {}).value || '' };
            var texts = null;
            var chain = Promise.resolve();

            if (meta.title.trim() === '' && !steps.length) {
                throw new Error('Der deutsche Text ist noch leer.');
            }
            steps.unshift([]);
            steps.forEach(function (step, index) {
                chain = chain.then(function () {
                    var values = { task: 'translate', editor_data: JSON.stringify({ blocks: step }) };
                    status.textContent = 'Übersetzung läuft … ' + (index + 1) + ' von ' + steps.length;
                    if (index === 0) {
                        Object.assign(values, meta, { chunk_total: steps.length });
                    } else {
                        values.chunk_session = session;
                    }

                    return request(values).then(function (data) {
                        session = data.chunk ? data.chunk.session : session;
                        if (index === 0) {
                            texts = data.translation;
                        } else {
                            blocks = blocks.concat(data.translation.content_data.blocks);
                        }
                    });
                });
            });

            return chain.then(function () {
                return target && blocks.length ? target.render({ blocks: blocks }) : null;
            }).then(function () {
                setField(field('title', '_en'), texts.title);
                setField(field('excerpt', '_en'), texts.excerpt);
            });
        });
    }

    function snapshot(suffix) {
        return content(suffix).then(function (saved) {
            var values = ['title', 'excerpt'].map(function (name) {
                var element = field(name, suffix);

                return [element, element ? element.value : ''];
            });

            return {
                empty: !saved.blocks.length && values.every(function (pair) { return pair[1].trim() === ''; }),
                restore: function (withContent) {
                    values.forEach(function (pair) {
                        if (pair[0]) {
                            pair[0].value = pair[1];
                        }
                    });
                    if (withContent && editor(suffix)) {
                        return saved.blocks.length ? editor(suffix).render(saved) : editor(suffix).clear();
                    }

                    return null;
                }
            };
        });
    }

    document.querySelectorAll('[data-ai-task]').forEach(function (button) {
        var task = button.getAttribute('data-ai-task');
        var suffix = button.getAttribute('data-suffix');
        var group = button.closest('[data-ai-group]');
        var status = group.querySelector('[data-ai-status]');
        var undo = group.querySelector('[data-ai-undo]');

        button.addEventListener('click', function () {
            snapshot(suffix).then(function (before) {
                if (task === 'translate' && !before.empty && !window.confirm('Die englische Fassung ist schon ausgefüllt. Durch die Übersetzung ersetzen?')) {
                    return null;
                }
                document.querySelectorAll('[data-ai-task]').forEach(function (other) { other.disabled = true; });
                undo.hidden = true;
                status.textContent = 'Der KI-Dienst arbeitet …';

                return (task === 'translate' ? translate(status) : content(suffix).then(function (saved) {
                    return request({
                        task: task,
                        locale: suffix === '_en' ? 'en' : 'de',
                        title: field('title', suffix).value,
                        excerpt: field('excerpt', suffix).value,
                        editor_data: task === 'summary' ? JSON.stringify(saved) : ''
                    });
                }).then(function (data) {
                    setField(field('excerpt', suffix), data.text);
                })).then(function () {
                    status.textContent = 'Vorschlag eingesetzt. Bitte prüfen, gespeichert wird erst mit „Speichern“.';
                    undo.hidden = false;
                    undo.onclick = function () {
                        Promise.resolve(before.restore(task === 'translate')).then(function () {
                            undo.hidden = true;
                            status.textContent = 'Vorherigen Text wiederhergestellt.';
                            button.focus();
                        });
                    };
                });
            }).catch(function (error) {
                status.textContent = error.message;
            }).finally(function () {
                document.querySelectorAll('[data-ai-task]').forEach(function (other) { other.disabled = false; });
            });
        });
    });
}());
