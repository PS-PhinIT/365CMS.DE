/**
 * Medienbibliothek: „Bild bearbeiten“ (Alternativtext, Fokuspunkt, Zuschnitt) und „Datei ersetzen“ (4.4.1).
 *
 * Alle Angaben lassen sich mit Maus, Finger, Tastatur und über Zahlenfelder setzen. Gespeichert wird über
 * `/admin/media-edit-api`; danach lädt die Bibliothek neu, damit Vorschau, Größe und Verwendung stimmen.
 */
(function () {
    'use strict';

    function init() {
        var configElement = document.getElementById('mediaEditConfig');
        var editModal = document.getElementById('mediaEditModal');
        var replaceModal = document.getElementById('mediaReplaceModal');
        if (!configElement || !editModal || !replaceModal || !window.bootstrap) {
            return;
        }
        var config = JSON.parse(configElement.textContent);
        var labels = config.labels;

        function format(template, value) {
            return String(template).replace('%s', String(value));
        }

        function post(values) {
            var data = new FormData();
            Object.keys(values).forEach(function (key) { data.append(key, values[key]); });
            data.append('csrf_token', config.token);
            return fetch(config.endpoint, { method: 'POST', body: data, credentials: 'same-origin' }).catch(function () {
                throw new Error(labels.network);
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (payload) {
                    if (!response.ok || !payload.success) {
                        throw new Error(payload.error || labels.error);
                    }
                    return payload;
                });
            });
        }

        function setMessage(element, message) {
            element.textContent = message || '';
            if (element.getAttribute('role') === 'alert') {
                element.hidden = !message;
            }
        }

        function setBusy(root, busy) {
            root.querySelectorAll('button, input, textarea, select').forEach(function (element) {
                if (busy) {
                    element.dataset.wasDisabled = element.disabled ? '1' : '';
                    element.disabled = true;
                } else if (element.dataset.wasDisabled !== undefined) {
                    element.disabled = element.dataset.wasDisabled === '1';
                    delete element.dataset.wasDisabled;
                }
            });
        }

        function reloadSoon(message) {
            if (typeof window.cmsToast === 'function') {
                window.cmsToast('success', message);
            }
            window.setTimeout(function () { window.location.reload(); }, 700);
        }

        function clamp(value, min, max) {
            return Math.min(max, Math.max(min, value));
        }

        initEdit();
        initReplace();

        function initEdit() {
            var find = function (selector) { return editModal.querySelector(selector); };
            var stage = find('[data-edit-stage]');
            var image = find('[data-edit-image]');
            var focusHandle = find('[data-edit-focus]');
            var cropBox = find('[data-edit-crop]');
            var focusForm = find('[data-edit-panel="focus"]');
            var cropForm = find('[data-edit-panel="crop"]');
            var altInput = find('#mediaEditAlt');
            var suggestButton = find('[data-edit-suggest]');
            var errorBox = find('[data-edit-error]');
            var status = find('[data-edit-status]');
            var ratioSelect = find('#mediaEditRatio');
            var focusInputs = { x: find('#mediaEditFocusX'), y: find('#mediaEditFocusY') };
            var cropInputs = { x: find('#mediaEditCropX'), y: find('#mediaEditCropY'), w: find('#mediaEditCropW'), h: find('#mediaEditCropH') };
            var state = { path: '', focus: { x: 50, y: 50 }, crop: { x: 10, y: 10, w: 80, h: 80 }, drag: null };

            function drawFocus(skipInputs) {
                focusHandle.style.left = state.focus.x + '%';
                focusHandle.style.top = state.focus.y + '%';
                if (!skipInputs) {
                    focusInputs.x.value = String(Math.round(state.focus.x));
                    focusInputs.y.value = String(Math.round(state.focus.y));
                }
            }

            function drawCrop(skipInputs) {
                var crop = state.crop;
                cropBox.style.left = crop.x + '%';
                cropBox.style.top = crop.y + '%';
                cropBox.style.width = crop.w + '%';
                cropBox.style.height = crop.h + '%';
                if (!skipInputs) {
                    Object.keys(cropInputs).forEach(function (key) { cropInputs[key].value = String(Math.round(crop[key] * 10) / 10); });
                }
                find('[data-edit-crop-size]').textContent = image.naturalWidth
                    ? format(labels.size, Math.round(image.naturalWidth * crop.w / 100) + ' × ' + Math.round(image.naturalHeight * crop.h / 100))
                    : '';
            }

            /** Verhältnis Breite zu Höhe in Prozentwerten; 0 = frei. */
            function percentRatio() {
                var parts = ratioSelect.value.split(':').map(Number);
                return parts.length === 2 && image.naturalWidth ? parts[0] / parts[1] * image.naturalHeight / image.naturalWidth : 0;
            }

            /** Rechteck aus einer festen Ecke und dem Zeiger, im gewählten Verhältnis und innerhalb des Bildes. */
            function cropFrom(anchor, point) {
                var right = point.x >= anchor.x;
                var down = point.y >= anchor.y;
                var maxWidth = right ? 100 - anchor.x : anchor.x;
                var maxHeight = down ? 100 - anchor.y : anchor.y;
                var width = clamp(Math.abs(point.x - anchor.x), 1, Math.max(1, maxWidth));
                var height = clamp(Math.abs(point.y - anchor.y), 1, Math.max(1, maxHeight));
                var ratio = percentRatio();
                if (ratio) {
                    width = Math.min(Math.max(width, height * ratio), maxWidth, maxHeight * ratio);
                    height = width / ratio;
                }
                state.crop = { x: right ? anchor.x : anchor.x - width, y: down ? anchor.y : anchor.y - height, w: width, h: height };
                drawCrop();
            }

            function applyRatio() {
                var ratio = percentRatio();
                if (ratio) {
                    var crop = state.crop;
                    var width = Math.min(crop.w, crop.h * ratio);
                    var height = width / ratio;
                    state.crop = { x: crop.x + (crop.w - width) / 2, y: crop.y + (crop.h - height) / 2, w: width, h: height };
                }
                drawCrop();
            }

            function pointer(event) {
                var box = image.getBoundingClientRect();
                return {
                    x: clamp((event.clientX - box.left) / box.width * 100, 0, 100),
                    y: clamp((event.clientY - box.top) / box.height * 100, 0, 100)
                };
            }

            function mode() {
                return stage.dataset.mode;
            }

            function setMode(value) {
                stage.dataset.mode = value;
                focusHandle.hidden = value !== 'focus';
                cropBox.hidden = value !== 'crop';
                focusForm.hidden = value !== 'focus';
                cropForm.hidden = value !== 'crop';
                setMessage(errorBox, '');
                drawCrop();
            }

            stage.addEventListener('pointerdown', function (event) {
                if (event.button !== 0 || !image.naturalWidth) {
                    return;
                }
                event.preventDefault();
                stage.setPointerCapture(event.pointerId);
                var point = pointer(event);
                if (mode() === 'focus') {
                    state.drag = { type: 'focus' };
                    state.focus = point;
                    drawFocus();
                    return;
                }
                var crop = state.crop;
                var corner = event.target.getAttribute && event.target.getAttribute('data-corner');
                if (corner) {
                    state.drag = { type: 'size', anchor: { x: corner.indexOf('w') >= 0 ? crop.x + crop.w : crop.x, y: corner.indexOf('n') >= 0 ? crop.y + crop.h : crop.y } };
                } else if (event.target === cropBox) {
                    state.drag = { type: 'move', dx: point.x - crop.x, dy: point.y - crop.y };
                } else {
                    state.drag = { type: 'size', anchor: point };
                }
            });
            stage.addEventListener('pointermove', function (event) {
                if (!state.drag) {
                    return;
                }
                var point = pointer(event);
                if (state.drag.type === 'focus') {
                    state.focus = point;
                    drawFocus();
                } else if (state.drag.type === 'move') {
                    state.crop.x = clamp(point.x - state.drag.dx, 0, 100 - state.crop.w);
                    state.crop.y = clamp(point.y - state.drag.dy, 0, 100 - state.crop.h);
                    drawCrop();
                } else {
                    cropFrom(state.drag.anchor, point);
                }
            });
            ['pointerup', 'pointercancel'].forEach(function (name) {
                stage.addEventListener(name, function () { state.drag = null; });
            });
            focusHandle.addEventListener('keydown', function (event) {
                var step = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[event.key];
                if (step) {
                    event.preventDefault();
                    var factor = event.shiftKey ? 10 : 1;
                    state.focus = { x: clamp(state.focus.x + step[0] * factor, 0, 100), y: clamp(state.focus.y + step[1] * factor, 0, 100) };
                    drawFocus();
                }
            });
            Object.keys(focusInputs).forEach(function (key) {
                focusInputs[key].addEventListener('input', function () {
                    state.focus[key] = clamp(Number(focusInputs[key].value) || 0, 0, 100);
                    drawFocus(true);
                });
            });
            Object.keys(cropInputs).forEach(function (key) {
                cropInputs[key].addEventListener('change', function () {
                    var crop = state.crop;
                    crop[key] = clamp(Number(cropInputs[key].value) || 0, 0, 100);
                    var ratio = percentRatio();
                    if (ratio && key === 'w') {
                        crop.h = crop.w / ratio;
                    } else if (ratio && key === 'h') {
                        crop.w = crop.h * ratio;
                    }
                    crop.x = Math.min(crop.x, 99);
                    crop.y = Math.min(crop.y, 99);
                    var scale = ratio ? Math.min(1, (100 - crop.x) / crop.w, (100 - crop.y) / crop.h) : 0;
                    crop.w = ratio ? crop.w * scale : clamp(crop.w, 1, 100 - crop.x);
                    crop.h = ratio ? crop.h * scale : clamp(crop.h, 1, 100 - crop.y);
                    drawCrop();
                });
            });
            ratioSelect.addEventListener('change', applyRatio);
            editModal.querySelectorAll('input[name="media_edit_mode"]').forEach(function (radio) {
                radio.addEventListener('change', function () { setMode(radio.value); });
            });
            find('[data-edit-focus-reset]').addEventListener('click', function () {
                state.focus = { x: 50, y: 50 };
                drawFocus();
            });
            cropForm.querySelectorAll('input[name="crop_target"]').forEach(function (radio) {
                radio.addEventListener('change', function () {
                    find('[data-edit-crop-hint]').textContent = radio.value === 'replace' ? labels.crop_replace_hint : labels.crop_copy_hint;
                });
            });
            image.addEventListener('load', function () {
                find('[data-edit-dimensions]').textContent = image.naturalWidth + ' × ' + image.naturalHeight;
                drawCrop();
            });

            function run(values, message) {
                setMessage(errorBox, '');
                setBusy(editModal, true);
                return post(values).then(function (payload) {
                    setMessage(status, format(message, payload.path || ''));
                    reloadSoon(format(message, payload.path || ''));
                }).catch(function (error) {
                    setMessage(errorBox, error.message);
                    setBusy(editModal, false);
                });
            }

            focusForm.addEventListener('submit', function (event) {
                event.preventDefault();
                run({
                    action: 'save', path: state.path, alt_text: altInput.value,
                    focus_x: String(Math.round(state.focus.x)), focus_y: String(Math.round(state.focus.y))
                }, labels.saved);
            });
            cropForm.addEventListener('submit', function (event) {
                event.preventDefault();
                var target = cropForm.querySelector('input[name="crop_target"]:checked').value;
                run({ action: 'crop', path: state.path, x: state.crop.x, y: state.crop.y, w: state.crop.w, h: state.crop.h, target: target }, labels.cropped);
            });
            if (suggestButton) {
                suggestButton.addEventListener('click', function () {
                    var path = state.path;
                    setMessage(errorBox, '');
                    setMessage(status, labels.suggesting);
                    suggestButton.disabled = true;
                    post({ action: 'suggest_alt', path: path }).then(function (payload) {
                        if (state.path === path) {
                            altInput.value = payload.text;
                            altInput.focus();
                            setMessage(status, labels.suggested);
                        }
                    }).catch(function (error) {
                        setMessage(status, '');
                        setMessage(errorBox, error.message);
                    }).finally(function () { suggestButton.disabled = false; });
                });
            }

            document.addEventListener('click', function (event) {
                var trigger = event.target.closest ? event.target.closest('.js-media-edit-open') : null;
                if (!trigger) {
                    return;
                }
                state.path = trigger.dataset.mediaPath;
                state.focus = { x: Number(trigger.dataset.mediaFocusX), y: Number(trigger.dataset.mediaFocusY) };
                state.crop = { x: 10, y: 10, w: 80, h: 80 };
                ratioSelect.value = '';
                altInput.value = trigger.dataset.mediaAlt;
                find('[data-edit-name]').textContent = trigger.dataset.mediaName;
                find('[data-edit-usage]').textContent = trigger.dataset.mediaUsage;
                find('[data-edit-dimensions]').textContent = '';
                image.src = trigger.dataset.mediaPreview;
                find('#mediaEditModeFocus').checked = true;
                setMessage(status, '');
                setMode('focus');
                drawFocus();
                window.bootstrap.Modal.getOrCreateInstance(editModal).show();
            });
        }

        function initReplace() {
            var find = function (selector) { return replaceModal.querySelector(selector); };
            var form = find('form');
            var input = find('#mediaReplaceFile');
            var errorBox = find('[data-replace-error]');
            var status = find('[data-replace-status]');
            var imageTypes = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico'];
            var path = '';
            var extension = '';

            document.addEventListener('click', function (event) {
                var trigger = event.target.closest ? event.target.closest('.js-media-replace-open') : null;
                if (!trigger) {
                    return;
                }
                path = trigger.dataset.mediaPath;
                extension = path.split('.').pop().toLowerCase();
                form.reset();
                input.accept = (imageTypes.indexOf(extension) >= 0 ? imageTypes : [extension]).map(function (type) { return '.' + type; }).join(',');
                find('[data-replace-type]').textContent = format(labels.extension, input.accept.replace(/,/g, ', '));
                find('[data-replace-name]').textContent = trigger.dataset.mediaName;
                find('[data-replace-usage]').textContent = trigger.dataset.mediaUsage;
                setMessage(errorBox, '');
                setMessage(status, '');
                window.bootstrap.Modal.getOrCreateInstance(replaceModal).show();
            });

            form.addEventListener('submit', function (event) {
                event.preventDefault();
                var file = input.files && input.files[0];
                if (!file) {
                    setMessage(errorBox, labels.no_file);
                    input.focus();
                    return;
                }
                setMessage(errorBox, '');
                setMessage(status, format(labels.uploading, '0'));
                setBusy(replaceModal, true);
                var transfer = file.size <= config.chunkSize ? Promise.resolve({ file: file }) : window.cmsUploadFile({
                    url: config.uploadUrl, file: file, path: path.indexOf('/') >= 0 ? path.slice(0, path.lastIndexOf('/')) : '',
                    token: config.uploadToken, chunkSize: config.chunkSize, purpose: 'replace',
                    onToken: function (token) { config.uploadToken = token; },
                    onProgress: function (part) { setMessage(status, format(labels.uploading, Math.floor(part * 100))); }
                });
                transfer.then(function (source) {
                    return post(Object.assign({ action: 'replace', path: path }, source));
                }).then(function () {
                    setMessage(status, labels.replaced);
                    reloadSoon(labels.replaced);
                }).catch(function (error) {
                    setMessage(status, '');
                    setMessage(errorBox, error.message);
                    setBusy(replaceModal, false);
                });
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
