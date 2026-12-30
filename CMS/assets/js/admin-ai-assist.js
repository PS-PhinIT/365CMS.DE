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
                    return { error: 'Der KI-Dienst hat nicht geantwortet. Bitte später noch einmal versuchen.' };
                }).then(function (data) {
                    if (!data.success) {
                        throw Object.assign(new Error(data.error), { code: data.error_code || '', status: response.status });
                    }

                    return data;
                });
            });
    }

    function setField(target, value) {
        if (target && value) {
            target.value = value;
            target.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    /** Beginnt ein Hinweis mit einer Zahl („3 Textstelle(n) …“), zählen gleiche Hinweise mehrerer Blöcke zusammen. */
    function collectWarnings(answers) {
        var counts = {};
        var texts = [];
        var skipped = [];

        answers.forEach(function (data) {
            var stats = data.stats || {};
            (stats.skipped_block_types || []).forEach(function (type) {
                if (['delimiter', 'spacer', 'code', 'drawingTool'].indexOf(type) === -1 && skipped.indexOf(type) === -1) {
                    skipped.push(type);
                }
            });
            // „Keine Textsegmente“ gilt nur für diesen einen Block, etwa ein Bild oder einen Trenner: kein Mangel der ganzen Übersetzung.
            if (!stats.translated_segments) {
                return;
            }
            (data.warnings || []).forEach(function (warning) {
                var parts = /^(\d+) ([^]*)$/.exec(String(warning)) || ['', '', String(warning)];
                if (!Object.prototype.hasOwnProperty.call(counts, parts[2])) {
                    counts[parts[2]] = 0;
                    texts.push(parts[2]);
                }
                counts[parts[2]] += Number(parts[1]);
            });
        });

        return texts.map(function (text) { return (counts[text] ? counts[text] + ' ' : '') + text; })
            .concat(skipped.length ? ['Nicht übersetzt wurden Blöcke der Art: ' + skipped.join(', ') + '.'] : []);
    }

    /** Fertige Teile eines abgebrochenen Laufs, Schlüssel ist der deutsche Text samt Block: Nach einer Änderung gilt ein Teil nicht mehr. */
    var finished = {};

    /**
     * Titel und Kurztext zuerst, dann Block für Block: So bleibt jede Anfrage klein und zählt zusammen nur einmal. Ein gescheiterter
     * Teil wird einmal wiederholt. Ist die Sitzung verbraucht (sie fasst rund 130 Teile), beginnt für den Rest eine neue.
     */
    function translate(status) {
        var target = editor('_en');

        return content('').then(function (source) {
            var steps = source.blocks.map(function (block) { return [block]; });
            var session = '';
            var meta = { title: field('title', '').value, excerpt: (field('excerpt', '') || {}).value || '' };
            var chain = Promise.resolve();
            var keys;

            if (meta.title.trim() === '' && !steps.length) {
                throw new Error('Der deutsche Text ist noch leer.');
            }
            steps.unshift([]);
            keys = steps.map(function (step, index) { return JSON.stringify(index === 0 ? meta : step); });

            function open(from) {
                return keys.slice(from).filter(function (key) { return !finished[key]; }).length;
            }

            function send(index, repeated) {
                var values = Object.assign({ task: 'translate', editor_data: JSON.stringify({ blocks: steps[index] }) }, index === 0 ? meta : {});

                if (session === '') {
                    values.chunk_total = open(index);
                } else {
                    values.chunk_session = session;
                }

                return request(values).catch(function (error) {
                    if (error.code === 'chunk_session_invalid' && session !== '') {
                        session = '';

                        return send(index, repeated);
                    }
                    if (repeated || error.code === 'not_retryable' || error.status === 401 || error.status === 403) {
                        throw error;
                    }

                    return new Promise(function (resolve) { window.setTimeout(resolve, 1500); }).then(function () { return send(index, true); });
                });
            }

            steps.forEach(function (step, index) {
                chain = chain.then(function () {
                    if (finished[keys[index]]) {
                        return null;
                    }
                    status.textContent = 'Übersetzung läuft … ' + (index + 1) + ' von ' + steps.length;

                    return send(index, false).then(function (data) {
                        session = data.chunk && data.chunk.remaining > 0 ? data.chunk.session : '';
                        finished[keys[index]] = data;
                    });
                });
            });

            return chain.catch(function (error) {
                var done = steps.length - open(0);

                throw done ? new Error(error.message + ' ' + done + ' von ' + steps.length + ' Teilen sind fertig, ein neuer Versuch setzt dort fort.') : error;
            }).then(function () {
                var answers = keys.map(function (key) { return finished[key]; });
                var blocks = answers.slice(1).reduce(function (all, data) { return all.concat(data.translation.content_data.blocks); }, []);

                return Promise.resolve(target && blocks.length ? target.render({ blocks: blocks }) : null).then(function () {
                    setField(field('title', '_en'), answers[0].translation.title);
                    setField(field('excerpt', '_en'), answers[0].translation.excerpt);
                    finished = {};

                    return collectWarnings(answers);
                });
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

                    return [];
                })).then(function (warnings) {
                    status.textContent = ['Vorschlag eingesetzt. Bitte prüfen, gespeichert wird erst mit „Speichern“.'].concat(warnings).join(' ');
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
