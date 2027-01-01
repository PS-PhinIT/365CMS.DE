/**
 * Öffentliche Upload-Seite (4.5.2): Hineinziehen, Fortschritt je Datei, Abbrechen und Fortsetzen. Ohne dieses Skript sendet das Formular alles in
 * einer Anfrage.
 *
 * Jede Datei geht in Teilstücken an den Server, eine nach der anderen. Reißt die Verbindung ab, versucht es das Skript von selbst wieder; danach
 * bietet es „Fortsetzen“ an. Nach einem Neuladen zeigt die Liste, was schon übertragen ist; eine unterbrochene Datei muss noch einmal gewählt werden.
 * Gemerkt werden dafür in sessionStorage nur die Kennung des Vorgangs und die Dateien. Texte stehen in `data-texts`.
 */
(function () {
    'use strict';

    var form = document.querySelector('[data-upload-form]');
    if (!form || !window.FormData || !window.Promise || !window.XMLHttpRequest || !Blob.prototype.slice) {
        return;
    }

    var RETRIES = 6;
    var STORE = 'cms-upload';
    var texts = JSON.parse(form.getAttribute('data-texts') || '{}');
    var url = form.getAttribute('action');
    var limits = { file: Number(form.dataset.maxFile), files: Number(form.dataset.maxFiles), total: Number(form.dataset.maxTotal) };
    var allowed = (form.dataset.extensions || '').split(',');
    var input = form.querySelector('input[type="file"]');
    var drop = form.querySelector('[data-upload-drop]');
    var list = form.querySelector('[data-upload-list]');
    var submit = form.querySelector('[data-upload-submit]');
    var cancel = form.querySelector('[data-upload-cancel]');
    var errorBox = form.querySelector('[data-upload-error]');
    var status = form.querySelector('[data-upload-status]');
    var submitLabel = submit.textContent;
    var token = form.elements.csrf_token.value;

    var items = [];
    var abandoned = [];
    var draft = '';
    var running = false;
    var cancelled = false;
    var request = null;
    var wake = null;

    // ── Hilfen ───────────────────────────────────────────────────────────────

    function text(name, values) {
        return Object.keys(values || {}).reduce(function (result, key) {
            return result.split('{' + key + '}').join(String(values[key]));
        }, String(texts[name] || ''));
    }

    function size(bytes) {
        var units = ['Byte', 'KB', 'MB', 'GB'];
        var unit = 0;
        while (bytes >= 1024 && unit < units.length - 1) {
            bytes /= 1024;
            unit += 1;
        }
        return bytes.toLocaleString(form.dataset.locale || 'de', { maximumFractionDigits: 1 }) + ' ' + units[unit];
    }

    function percent(item) {
        return item.size > 0 ? Math.min(100, Math.floor(item.sent / item.size * 100)) : 0;
    }

    function hash(blob) {
        if (!window.crypto || !window.crypto.subtle) {
            return Promise.resolve('');
        }
        return blob.arrayBuffer().then(function (buffer) {
            return window.crypto.subtle.digest('SHA-256', buffer);
        }).then(function (digest) {
            return Array.prototype.map.call(new Uint8Array(digest), function (byte) { return byte.toString(16).padStart(2, '0'); }).join('');
        }).catch(function () { return ''; });
    }

    /** Kennung derselben Datei, damit der Server einen offenen Upload wiederfindet. */
    function fingerprint(file) {
        return hash(new Blob([file.name, '|', String(file.size), '|', String(file.lastModified || 0)])).then(function (value) {
            return value || [file.size, file.lastModified || 0].join('-');
        });
    }

    function wait(ms) {
        return new Promise(function (resolve) {
            var timer = window.setTimeout(resolve, ms);
            wake = function () {
                window.clearTimeout(timer);
                resolve();
            };
        });
    }

    function Failure(payload, temporary) {
        this.payload = payload || {};
        this.temporary = temporary;
    }

    function showError(message, field) {
        errorBox.textContent = message;
        errorBox.hidden = message === '';
        Array.prototype.forEach.call(form.querySelectorAll('[aria-invalid]'), function (element) { element.removeAttribute('aria-invalid'); });
        if (message === '') {
            return;
        }
        var element = field === 'files' ? input : (field && field !== 'captcha' ? form.elements[field] : null);
        if (element && element.focus) {
            element.setAttribute('aria-invalid', 'true');
            element.focus();
        } else {
            errorBox.focus();
        }
    }

    // ── Liste ────────────────────────────────────────────────────────────────

    function remember() {
        try {
            if (draft === '') {
                window.sessionStorage.removeItem(STORE);
                return;
            }
            window.sessionStorage.setItem(STORE, JSON.stringify({
                draft: draft,
                files: items.filter(function (item) { return item.id !== ''; }).map(function (item) {
                    return { id: item.id, name: item.name, size: item.size, print: item.print, sent: item.sent };
                })
            }));
        } catch (error) {
            // Ohne Speicher (etwa im privaten Modus) geht nur das Fortsetzen nach einem Neuladen verloren.
        }
    }

    function build(item) {
        var row = document.createElement('li');
        row.className = 'cms-upload__item';
        var name = document.createElement('span');
        name.className = 'cms-upload__name';
        name.textContent = item.name + ' (' + size(item.size) + ')';
        item.bar = document.createElement('progress');
        item.bar.max = 100;
        item.bar.setAttribute('aria-label', item.name);
        item.label = document.createElement('span');
        item.label.className = 'cms-upload__state';
        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'cms-upload__remove';
        remove.textContent = '×';
        remove.setAttribute('aria-label', text('remove', { file: item.name }));
        remove.addEventListener('click', function () { removeItem(item); });
        item.remove = remove;
        [name, item.bar, item.label, remove].forEach(function (element) { row.appendChild(element); });
        item.row = row;
        list.appendChild(row);
        list.hidden = false;
        paint(item);
    }

    function paint(item) {
        item.row.dataset.state = item.state;
        item.bar.value = percent(item);
        item.bar.hidden = item.state === 'rejected' || (item.state === 'waiting' && item.sent === 0);
        item.label.textContent = {
            waiting: item.sent > 0 ? text('interrupted', { percent: percent(item) }) : text('waiting'),
            uploading: text('uploading', { percent: percent(item) }),
            uploaded: text('uploaded'),
            missing: text('choose_again'),
            rejected: text('rejected') + ': ' + item.error
        }[item.state];
    }

    function reject(item, message) {
        item.state = 'rejected';
        item.error = message;
        paint(item);
    }

    function removeItem(item) {
        var position = items.indexOf(item);
        if (position < 0) {
            return;
        }
        items.splice(position, 1);
        item.removed = true;
        if (item.id !== '') {
            abandoned.push(item.id);
        }
        // Erst den Fokus retten, dann die Zeile entfernen.
        var next = items[position] || items[position - 1];
        (next ? next.remove : input).focus();
        list.removeChild(item.row);
        list.hidden = items.length === 0;
        remember();
        if (running && item.current && request) {
            request.abort();
        }
    }

    function problem(file) {
        var dot = file.name.lastIndexOf('.');
        if (dot < 1 || allowed.indexOf(file.name.slice(dot + 1).toLowerCase()) < 0) {
            return text('unknown_type');
        }
        if (file.size === 0) {
            return text('empty', { file: file.name });
        }
        return file.size > limits.file ? text('file_too_large', { limit: size(limits.file) }) : '';
    }

    function addFiles(files) {
        var messages = [];
        showError('');
        Array.prototype.forEach.call(files, function (file) {
            var known = items.filter(function (item) { return item.name === file.name && item.size === file.size && item.state !== 'rejected'; })[0];
            if (known && known.state !== 'missing') {
                messages.push(text('duplicate', { file: file.name }));
                return;
            }
            var item = known || { name: file.name, size: file.size, id: '', print: '', sent: 0, state: 'waiting', error: '' };
            item.file = file;
            item.state = 'waiting';
            if (!known) {
                items.push(item);
                build(item);
            }
            var wrong = problem(file);
            wrong ? reject(item, wrong) : paint(item);
        });
        if (countable().length > limits.files) {
            messages.push(text('too_many_files', { files: limits.files }));
        }
        if (messages.length) {
            showError(messages.join(' '), 'files');
        }
    }

    function countable() {
        return items.filter(function (item) { return item.state !== 'rejected'; });
    }

    // ── Anfragen ─────────────────────────────────────────────────────────────

    function post(values, onProgress) {
        return new Promise(function (resolve, reject) {
            var data = new FormData();
            Object.keys(values).forEach(function (key) {
                values[key] instanceof Blob ? data.append(key, values[key], 'chunk') : data.append(key, values[key]);
            });
            data.append('csrf_token', token);
            var xhr = new XMLHttpRequest();
            request = xhr;
            xhr.open('POST', url);
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            xhr.setRequestHeader('Accept', 'application/json');
            if (onProgress) {
                xhr.upload.addEventListener('progress', function (event) { onProgress(event.loaded); });
            }
            xhr.onload = function () {
                var payload = {};
                try {
                    payload = JSON.parse(xhr.responseText) || {};
                } catch (error) {
                    // Eine Fehlerseite des Webservers ist kein JSON; der Status entscheidet.
                }
                request = null;
                if (payload.new_token) {
                    token = String(payload.new_token);
                }
                if (xhr.status === 200 && payload.success) {
                    resolve(payload);
                } else {
                    reject(new Failure(payload, !payload.code || ['csrf', 'busy', 'chunk', 'offset', 'write'].indexOf(payload.code) >= 0));
                }
            };
            xhr.onerror = xhr.ontimeout = function () {
                request = null;
                reject(new Failure({}, true));
            };
            xhr.onabort = function () {
                request = null;
                reject(new Failure({ code: 'aborted' }, false));
            };
            xhr.send(data);
        });
    }

    /** Vorübergehende Fehler noch einmal versuchen; `offset` gibt der Aufrufer selbst weiter. */
    function send(values, failures) {
        failures = failures || 0;
        return post(values).catch(function (error) {
            if (cancelled || !error.temporary || failures >= RETRIES) {
                throw error;
            }
            return pause(error, failures).then(function () { return send(values, failures + 1); });
        });
    }

    function pause(error, failures) {
        if (error.payload.code === 'csrf' && failures === 0) {
            return Promise.resolve();
        }
        var seconds = Math.min(15, Math.pow(2, failures));
        status.textContent = text('retrying', { seconds: seconds });
        return wait(seconds * 1000).then(function () {
            if (cancelled) {
                throw new Failure({ code: 'aborted' }, false);
            }
        });
    }

    // ── Ablauf ───────────────────────────────────────────────────────────────

    function values() {
        var result = { action: 'begin', draft: draft };
        Array.prototype.forEach.call(form.elements, function (element) {
            if (element.name && element.type !== 'file' && element.name !== 'csrf_token' && !(element.type === 'checkbox' && !element.checked)) {
                result[element.name] = element.value;
            }
        });
        return result;
    }

    function begin(secondTry) {
        return send(values()).catch(function (error) {
            if (error.payload.code !== 'too_fast' || secondTry) {
                throw error;
            }
            return wait(3000).then(function () { return begin(true); });
        }).then(function (answer) {
            var open = {};
            (answer.files || []).forEach(function (file) { open[file.id] = file; });
            draft = String(answer.draft);
            items.forEach(function (item) {
                var file = open[item.id];
                item.sent = file ? file.offset : 0;
                if (!file) {
                    item.id = '';
                }
                delete open[item.id];
                if (item.state !== 'rejected') {
                    item.state = file && file.offset >= file.size ? 'uploaded' : (item.file ? 'waiting' : 'missing');
                    paint(item);
                }
            });
            // Was der Server noch hat, aber niemand mehr in der Liste sieht, soll nicht mitgehen.
            Object.keys(open).forEach(function (id) { abandoned.push(id); });
            remember();
        });
    }

    function clean() {
        var id = abandoned.shift();
        return id === undefined ? Promise.resolve() : send({ action: 'abort', draft: draft, id: id }).then(clean);
    }

    function announce(item) {
        var total = countable();
        var all = total.reduce(function (sum, entry) { return sum + entry.size; }, 0);
        var sent = total.reduce(function (sum, entry) { return sum + Math.min(entry.size, entry.sent); }, 0);
        var share = all > 0 ? Math.floor(sent / all * 100) : 0;
        var message = text('progress', { percent: share, number: total.indexOf(item) + 1, count: total.length });
        // In Viertelschritten: Ein Screenreader liest sonst ununterbrochen Zahlen vor.
        var step = item.name + Math.floor(share / 25);
        if (announce.step !== step) {
            announce.step = step;
            status.textContent = message;
        }
    }

    function append(item, upload, failures) {
        if (item.sent >= item.size) {
            return Promise.resolve();
        }
        var offset = item.sent;
        var blob = item.file.slice(offset, offset + upload.chunk_size);
        return hash(blob).then(function (sum) {
            if (item.removed || cancelled) {
                throw new Failure({ code: 'aborted' }, false);
            }
            return post({ action: 'append', draft: draft, id: item.id, offset: String(offset), sha256: sum, chunk: blob }, function (loaded) {
                item.sent = Math.min(offset + blob.size, offset + loaded);
                paint(item);
                announce(item);
            });
        }).then(function (answer) {
            item.sent = answer.offset;
            paint(item);
            remember();
            return append(item, upload, 0);
        }, function (error) {
            item.sent = offset;
            if (error.payload.code === 'offset' && typeof error.payload.offset === 'number') {
                // Das Teilstück kam an, nur die Antwort nicht: Der Server nennt die richtige Stelle.
                item.sent = error.payload.offset;
            }
            if (cancelled || item.removed || !error.temporary || failures >= RETRIES) {
                throw error;
            }
            return pause(error, failures).then(function () { return append(item, upload, failures + 1); });
        });
    }

    function upload(item, secondTry) {
        item.current = true;
        item.state = 'uploading';
        paint(item);
        announce(item);
        return fingerprint(item.file).then(function (print) {
            if (item.id !== '' && item.print !== print) {
                // Gleicher Name und gleiche Größe, aber seitdem geändert: von vorn.
                abandoned.push(item.id);
                item.id = '';
            }
            item.print = print;
            return clean();
        }).then(function () {
            return send({ action: 'start', draft: draft, name: item.name, size: String(item.size), fingerprint: item.print });
        }).then(function (answer) {
            item.id = answer.id;
            item.sent = answer.offset;
            remember();
            return append(item, answer, 0);
        }).then(function () {
            item.state = 'uploaded';
            paint(item);
        }).catch(function (error) {
            var code = error.payload && error.payload.code;
            if (item.removed && !cancelled) {
                return undefined;
            }
            if (code === 'unknown' && !secondTry) {
                item.id = '';
                item.sent = 0;
                return upload(item, true);
            }
            if (error.payload && error.payload.field === 'files') {
                // Nur diese Datei passt nicht; die anderen gehen weiter.
                item.id = '';
                item.sent = 0;
                reject(item, String(error.payload.error || ''));
                remember();
                return 'rejected';
            }
            item.state = 'waiting';
            paint(item);
            throw error;
        }).finally(function () { item.current = false; });
    }

    function uploadAll() {
        var refused = false;
        function next() {
            var item = items.filter(function (entry) { return entry.state === 'waiting'; })[0];
            if (!item) {
                return clean().then(function () { return refused; });
            }
            return upload(item).then(function (result) {
                refused = refused || result === 'rejected';
                return next();
            });
        }
        return next();
    }

    function start() {
        var chosen = countable();
        showError('');
        if (chosen.length === 0) {
            showError(text('no_files'), 'files');
            return;
        }
        var missing = chosen.filter(function (item) { return item.state === 'missing'; })[0];
        if (missing) {
            showError(missing.name + ': ' + text('choose_again'), 'files');
            return;
        }
        if (chosen.length > limits.files) {
            showError(text('too_many_files', { files: limits.files }), 'files');
            return;
        }
        if (chosen.reduce(function (sum, item) { return sum + item.size; }, 0) > limits.total) {
            showError(text('submission_too_large', { limit: size(limits.total) }), 'files');
            return;
        }
        setRunning(true);
        begin().then(uploadAll).then(function (refused) {
            if (refused || countable().length === 0) {
                setRunning(false);
                submit.textContent = text('resume');
                showError(text('check_list'));
                return undefined;
            }
            status.textContent = text('finishing');
            return send({ action: 'complete', draft: draft }).then(function (answer) {
                draft = '';
                remember();
                status.textContent = text('sent');
                running = false;
                window.location.assign(url + '?done=' + encodeURIComponent(answer.reference || '1'));
            });
        }).catch(stop);
    }

    /** @param {*} error Failure oder ein unerwarteter Fehler */
    function stop(error) {
        var payload = error.payload || {};
        setRunning(false);
        status.textContent = '';
        if (cancelled) {
            discard();
            return;
        }
        if (error.temporary || !error.payload) {
            submit.textContent = text('resume');
            showError(text('failed'));
            return;
        }
        if (['access', 'invitation', 'unknown', 'inbox_full', 'disabled'].indexOf(payload.code) >= 0) {
            forget();
        }
        showError(String(payload.error || text('failed')), payload.field);
        if (draft === '') {
            renewCheck();
        } else {
            submit.textContent = text('resume');
        }
    }

    function setRunning(value) {
        running = value;
        cancel.hidden = !value;
        // aria-disabled statt disabled: Der Knopf behält den Fokus.
        value ? submit.setAttribute('aria-disabled', 'true') : submit.removeAttribute('aria-disabled');
        input.disabled = value;
        form.setAttribute('aria-busy', value ? 'true' : 'false');
        if (value) {
            cancelled = false;
            announce.step = '';
        }
    }

    /** Der Server hat den Vorgang nicht mehr: alles wieder auf Anfang. */
    function forget() {
        draft = '';
        abandoned = [];
        submit.textContent = submitLabel;
        items.slice().forEach(function (item) {
            item.id = '';
            item.sent = 0;
            if (item.state !== 'rejected') {
                item.state = item.file ? 'waiting' : 'missing';
            }
            paint(item);
        });
        remember();
    }

    function discard() {
        var old = draft;
        forget();
        status.textContent = text('cancelled');
        submit.focus();
        if (old !== '') {
            post({ action: 'abort', draft: old, id: '' }).catch(function (error) {
                // Nach dem Abbruch kann der Prüfwert schon verbraucht sein; die Antwort bringt einen neuen.
                return error.payload.code === 'csrf' ? post({ action: 'abort', draft: old, id: '' }) : null;
            }).catch(function () { return null; }).then(renewCheck);
        } else {
            renewCheck();
        }
    }

    /** Ein CAPTCHA gilt nur einmal. Die neue Aufgabe kommt einzeln; das Formular bleibt, wie es ist. */
    function renewCheck() {
        var box = form.querySelector('[data-upload-captcha]');
        if (!box) {
            return;
        }
        var xhr = new XMLHttpRequest();
        xhr.open('GET', url + '?check=1');
        xhr.responseType = 'document';
        xhr.onload = function () {
            var fresh = xhr.response && xhr.response.querySelector('[data-upload-captcha]');
            if (!fresh) {
                return;
            }
            var time = xhr.response.querySelector('[name="_ts"]');
            if (time && form.elements._ts) {
                form.elements._ts.value = time.value;
            }
            box.replaceChildren.apply(box, Array.prototype.map.call(fresh.childNodes, function (node) { return document.importNode(node, true); }));
            var script = document.querySelector('script[type="module"][src*="captcha"]');
            if (script) {
                import(script.src).then(function (module) { module.init(box); }).catch(function () { return null; });
            }
        };
        xhr.send();
    }

    // ── Einrichten ───────────────────────────────────────────────────────────

    Array.prototype.forEach.call(form.querySelectorAll('[data-upload-script-only]'), function (element) { element.hidden = false; });
    input.required = false;
    input.addEventListener('change', function () {
        addFiles(input.files);
        input.value = '';
    });
    ['dragenter', 'dragover'].forEach(function (name) {
        drop.addEventListener(name, function (event) {
            event.preventDefault();
            drop.classList.toggle('is-over', !running);
        });
    });
    ['dragleave', 'drop'].forEach(function (name) {
        drop.addEventListener(name, function (event) {
            event.preventDefault();
            drop.classList.remove('is-over');
        });
    });
    drop.addEventListener('drop', function (event) {
        if (!running && event.dataTransfer) {
            addFiles(event.dataTransfer.files);
        }
    });
    // Am Dokument: Das CAPTCHA hält das Absenden zuerst auf, solange es noch rechnet.
    document.addEventListener('submit', function (event) {
        if (event.target !== form || event.defaultPrevented) {
            return;
        }
        event.preventDefault();
        if (!running) {
            start();
        }
    });
    cancel.addEventListener('click', function () {
        cancelled = true;
        if (wake) {
            wake();
        }
        if (request) {
            request.abort();
        }
    });
    window.addEventListener('beforeunload', function (event) {
        if (running) {
            event.preventDefault();
        }
    });

    try {
        var stored = JSON.parse(window.sessionStorage.getItem(STORE) || 'null');
        if (stored && stored.draft && Array.isArray(stored.files)) {
            draft = String(stored.draft);
            stored.files.forEach(function (file) {
                var item = { name: String(file.name), size: Number(file.size), id: String(file.id), print: String(file.print), sent: Number(file.sent), error: '', file: null };
                item.state = item.sent >= item.size ? 'uploaded' : 'missing';
                items.push(item);
                build(item);
            });
            if (items.length) {
                submit.textContent = text('resume');
            }
        }
    } catch (error) {
        draft = '';
    }
    form.dataset.ready = '1';
}());
