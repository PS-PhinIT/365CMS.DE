/**
 * Editor.js-Block „Video“ (`video`, 4.4.0, V44-14).
 *
 * Blockdaten: { source: "url" | "file", url, start (Sekunden), file, ratio: "auto" | "16:9" | "9:16" | "1:1", title, caption,
 *               poster, tracks: [{ url, lang, label }] }
 *
 * Der Server prüft jede Adresse (Services\Video\VideoBlock, Katalog in Services\EditorJs\EmbedProviders) und liefert die
 * Vorschau. Sie zeigt bei fremden Videos nur den Platzhalter: Auch im Editor gibt es keine Verbindung zum Anbieter.
 * Upload und Mediathek kommen über config.fileUploader / config.imageUploader / config.openImageLibrary (media: true).
 */
(function () {
    'use strict';

    var RATIOS = [['auto', 'Automatisch'], ['16:9', 'Quer (16:9)'], ['9:16', 'Hoch (9:16)'], ['1:1', 'Quadrat (1:1)']];
    var VIDEO_PATTERN = /\.(?:mp4|webm|ogg|ogv|m4v|mov)$/i;
    var MAX_TRACKS = 10;
    // Eingefügte Adressen, die ein Video-Block werden. Die verbindliche Prüfung macht der Server.
    var URL_PATTERN = new RegExp('^https?://(?:(?:www|m)\\.)?(?:'
        + 'youtube\\.com/(?:watch\\?|shorts/|live/|playlist\\?|embed/)|youtu\\.be/|(?:player\\.)?vimeo\\.com/(?:[^\\s?#]*/)?\\d+'
        + '|dailymotion\\.com/(?:video|embed)/|dai\\.ly/|twitch\\.tv/(?:videos/|[A-Za-z0-9_]+/clip/)|clips\\.twitch\\.tv/'
        + '|[a-z0-9-]+\\.wistia\\.(?:com|net)/(?:medias|embed)/|loom\\.com/(?:share|embed)/|tiktok\\.com/@[^/\\s]+/video/'
        + '|facebook\\.com/(?:watch/?\\?|reel/|[^/\\s]+/videos/))\\S*$', 'i');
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

    function button(text, className) {
        var node = el('button', className || 'btn btn-sm btn-outline-primary', text);
        node.type = 'button';
        return node;
    }

    function string(value) {
        return typeof value === 'string' ? value : (typeof value === 'number' ? String(value) : '');
    }

    function normalize(data) {
        data = data && typeof data === 'object' ? data : {};
        var ratio = string(data.ratio);
        return {
            source: data.source === 'file' ? 'file' : 'url',
            url: string(data.url),
            start: string(data.start) === '0' ? '' : string(data.start),
            file: string(data.file),
            ratio: RATIOS.some(function (item) { return item[0] === ratio; }) ? ratio : 'auto',
            title: string(data.title),
            caption: string(data.caption),
            poster: string(data.poster),
            tracks: (Array.isArray(data.tracks) ? data.tracks : []).filter(function (track) {
                return track && typeof track === 'object';
            }).slice(0, MAX_TRACKS).map(function (track) {
                return { url: string(track.url), lang: string(track.lang) || 'de', label: string(track.label) };
            })
        };
    }

    // Sekunden aus dem Bestand lesbar zeigen: 90 wird „1:30“.
    function startText(value) {
        if (!/^\d+$/.test(value)) {
            return value;
        }
        var seconds = parseInt(value, 10);
        var rest = String(seconds % 60).padStart(2, '0');
        var minutes = Math.floor(seconds / 60);
        return minutes >= 60 ? Math.floor(minutes / 60) + ':' + String(minutes % 60).padStart(2, '0') + ':' + rest : minutes + ':' + rest;
    }

    class CmsVideoBlock {
        constructor(options) {
            options = options || {};
            this.readOnly = !!options.readOnly;
            this.config = options.config || {};
            this.block = options.block || null;
            this.data = normalize(options.data);
            this.data.start = startText(this.data.start);
            this.nodes = {};
            this.previewRequest = 0;
            this.previewTimer = 0;
        }

        static get toolbox() {
            return {
                title: 'Video',
                icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="M10 9l5 3l-5 3z"/></svg>'
            };
        }

        static get isReadOnlySupported() {
            return true;
        }

        static get sanitize() {
            return { source: false, url: false, start: false, file: false, ratio: false, title: false, caption: { a: true, b: true, strong: true, i: true, em: true }, poster: false, tracks: false };
        }

        static get pasteConfig() {
            return { patterns: { video: URL_PATTERN } };
        }

        static isVideoUrl(value) {
            return URL_PATTERN.test(String(value || ''));
        }

        onPaste(event) {
            if (event && event.type === 'pattern' && event.detail) {
                this.data = normalize({ url: event.detail.data });
                this.draw();
                this.schedulePreview(0);
            }
        }

        render() {
            var wrapper = el('div', 'cms-editorjs-tool cms-video-block');
            var form = el('div', 'cms-video-block__form');
            var preview = el('div', 'cms-video-block__preview');
            form.dataset.cmsEditorUi = 'true';
            // Server-Vorschau: Änderungen am Markup sind keine Inhaltsänderung des Blocks.
            preview.dataset.mutationFree = 'true';
            preview.addEventListener('click', function (event) {
                if (event.target && event.target.closest && event.target.closest('a, button')) {
                    event.preventDefault();
                }
            });
            this.nodes = { wrapper: wrapper, form: form, preview: preview };
            if (!this.readOnly) {
                wrapper.appendChild(form);
                this.isolateKeyboard(wrapper);
            }
            wrapper.appendChild(preview);
            this.draw();
            this.schedulePreview(0);
            return wrapper;
        }

        draw() {
            var self = this;
            var form = this.nodes.form;
            if (!form) {
                return;
            }
            var data = this.data;
            var group = 'cmsVideoSource' + (++uid);
            form.textContent = '';

            var sources = el('div', 'cms-video-block__row');
            sources.setAttribute('role', 'radiogroup');
            sources.setAttribute('aria-label', 'Quelle des Videos');
            [['url', 'Adresse (YouTube, Vimeo, Twitch …)'], ['file', 'Eigene Datei']].forEach(function (source) {
                var label = el('label', 'form-check mb-0');
                var radio = el('input', 'form-check-input');
                radio.type = 'radio';
                radio.name = group;
                radio.checked = data.source === source[0];
                radio.addEventListener('change', function () {
                    data.source = source[0];
                    self.draw();
                    self.changed();
                    var active = self.nodes.form.querySelector('input[type="radio"]:checked');
                    if (active) {
                        active.focus();
                    }
                });
                label.append(radio, el('span', 'form-check-label', source[1]));
                sources.appendChild(label);
            });
            form.appendChild(sources);

            var status = el('p', 'cms-video-block__status');
            status.setAttribute('role', 'status');
            this.nodes.status = status;

            var main = el('div', 'cms-video-block__row');
            if (data.source === 'file') {
                main.append(this.field('Videodatei', this.input(data, 'file', '/uploads/video.mp4')),
                    this.pick('Mediathek', 'video', function (url) { data.file = url; }),
                    this.upload('Hochladen', 'video/mp4,video/webm,video/ogg,.mp4,.webm,.ogv,.m4v,.mov', this.config.fileUploader, VIDEO_PATTERN, function (url) { data.file = url; }));
            } else {
                main.appendChild(this.field('Adresse oder Einbettungscode', this.input(data, 'url', 'https://www.youtube.com/watch?v=…')));
            }
            main.append(this.field('Start bei', this.input(data, 'start', '1:30'), true), this.field('Format', this.select(), true));
            form.append(main, status);

            var texts = el('div', 'cms-video-block__row');
            texts.append(this.field('Titel (für Screenreader)', this.input(data, 'title', 'Worum geht es im Video?', 200)),
                this.field('Bildunterschrift', this.input(data, 'caption', 'Optional', 500)));
            form.appendChild(texts);

            var poster = el('div', 'cms-video-block__row');
            var library = button('Mediathek');
            library.classList.add('cms-editorjs-library-button');
            library.setAttribute('aria-label', 'Vorschaubild aus der Mediathek wählen');
            library.addEventListener('click', function () {
                if (typeof self.config.openImageLibrary !== 'function') {
                    self.setStatus('Die Mediathek ist in diesem Editor nicht verfügbar.');
                    return;
                }
                self.config.openImageLibrary({
                    multiple: false,
                    title: 'Vorschaubild auswählen',
                    selectedUrls: data.poster ? [data.poster] : [],
                    onSelect: function (items) {
                        var picked = Array.isArray(items) && items[0] ? items[0] : null;
                        if (picked && picked.file && picked.file.url) {
                            data.poster = picked.file.url;
                            self.draw();
                            self.changed();
                        }
                    }
                });
            });
            poster.append(this.field('Vorschaubild', this.input(data, 'poster', '/uploads/vorschau.jpg')), library);
            form.appendChild(poster);

            if (data.source === 'file') {
                this.drawTracks(form);
            }
        }

        drawTracks(form) {
            var self = this;
            var data = this.data;
            data.tracks.forEach(function (track, index) {
                var row = el('div', 'cms-video-block__row');
                var remove = button('Entfernen', 'btn btn-sm btn-outline-danger');
                remove.setAttribute('aria-label', 'Untertitel ' + (index + 1) + ' entfernen');
                remove.addEventListener('click', function () {
                    data.tracks.splice(index, 1);
                    self.draw();
                    self.changed();
                });
                row.append(self.field('Untertitel (WebVTT)', self.input(track, 'url', '/uploads/untertitel.vtt')),
                    self.field('Sprache', self.input(track, 'lang', 'de', 12), true),
                    self.field('Name', self.input(track, 'label', 'Deutsch', 60), true),
                    self.pick('Mediathek', 'captions', function (url) { track.url = url; }),
                    self.upload('Hochladen', '.vtt,text/vtt', self.config.fileUploader, /\.vtt$/i, function (url) { track.url = url; }),
                    remove);
                form.appendChild(row);
            });
            if (data.tracks.length < MAX_TRACKS) {
                var add = button('Untertitel hinzufügen');
                add.addEventListener('click', function () {
                    data.tracks.push({ url: '', lang: 'de', label: '' });
                    self.draw();
                    var inputs = self.nodes.form.querySelectorAll('input[placeholder="/uploads/untertitel.vtt"]');
                    if (inputs.length > 0) {
                        inputs[inputs.length - 1].focus();
                    }
                });
                form.appendChild(add);
            }
        }

        field(text, control, small) {
            var wrap = el('label', 'cms-video-block__field' + (small ? ' cms-video-block__field--small' : ''));
            wrap.append(el('span', 'cms-video-block__label', text), control);
            return wrap;
        }

        input(target, key, placeholder, maxLength) {
            var self = this;
            var input = el('input', 'form-control form-control-sm');
            input.type = 'text';
            input.value = target[key];
            input.placeholder = placeholder;
            input.maxLength = maxLength || 4000;
            input.addEventListener('input', function () {
                target[key] = input.value;
                self.schedulePreview(600);
            });
            return input;
        }

        select() {
            var self = this;
            var select = el('select', 'form-select form-select-sm');
            RATIOS.forEach(function (ratio) {
                select.appendChild(new Option(ratio[1], ratio[0]));
            });
            select.value = this.data.ratio;
            select.addEventListener('change', function () {
                self.data.ratio = select.value;
                self.schedulePreview(0);
            });
            return select;
        }

        upload(text, accept, uploader, pattern, use) {
            var self = this;
            var wrap = el('span');
            var trigger = button(text);
            var file = el('input');
            file.type = 'file';
            file.hidden = true;
            file.accept = accept;
            trigger.addEventListener('click', function () { file.click(); });
            file.addEventListener('change', function () {
                var selected = file.files && file.files[0] ? file.files[0] : null;
                file.value = '';
                if (!selected) {
                    return;
                }
                if (!pattern.test(selected.name)) {
                    self.setStatus('Dieses Dateiformat passt hier nicht.');
                    return;
                }
                if (!uploader || typeof uploader.uploadByFile !== 'function') {
                    self.setStatus('Der Upload ist in diesem Editor nicht verfügbar.');
                    return;
                }
                self.setStatus('Upload läuft …');
                uploader.uploadByFile(selected).then(function (payload) {
                    var url = payload && payload.file && payload.file.url ? String(payload.file.url) : '';
                    if (url === '') {
                        throw new Error('Upload fehlgeschlagen.');
                    }
                    use(url);
                    self.draw();
                    self.setStatus('Upload abgeschlossen.');
                    self.changed();
                }).catch(function (error) {
                    self.setStatus((error && error.message) || 'Upload fehlgeschlagen.');
                });
            });
            wrap.append(trigger, file);
            return wrap;
        }

        pick(text, type, use) {
            var self = this;
            var trigger = button(text);
            trigger.classList.add('cms-editorjs-library-button');
            trigger.setAttribute('aria-label', type === 'video' ? 'Video aus der Mediathek wählen' : 'Untertitel aus der Mediathek wählen');
            trigger.addEventListener('click', function () {
                self.openPicker(type, trigger, function (url) {
                    use(url);
                    self.draw();
                    self.changed();
                });
            });
            return trigger;
        }

        openPicker(type, opener, use) {
            var dialog = el('dialog', 'cms-video-picker');
            var search = el('input', 'form-control');
            var list = el('div', 'cms-video-picker__list');
            var note = el('p', 'cms-video-block__status', 'Lade Dateien …');
            var close = button('Schließen', 'btn btn-sm');
            var items = [];
            var base = this.config.uploadUrl || '/api/media';
            dialog.setAttribute('aria-label', type === 'video' ? 'Video wählen' : 'Untertitel wählen');
            search.type = 'search';
            search.placeholder = 'Dateien filtern …';
            search.setAttribute('aria-label', 'Dateien filtern');
            note.setAttribute('role', 'status');

            function show() {
                var query = search.value.trim().toLowerCase();
                var found = items.filter(function (item) {
                    return query === '' || String(item.path || '').toLowerCase().indexOf(query) !== -1;
                });
                list.textContent = '';
                found.slice(0, 100).forEach(function (item) {
                    var entry = button(item.path, 'btn btn-sm cms-video-picker__item');
                    entry.addEventListener('click', function () {
                        dialog.close();
                        use(String(item.url || ''));
                    });
                    list.appendChild(entry);
                });
                note.textContent = found.length === 0 ? 'Keine passenden Dateien.' : (found.length > 100 ? 'Die ersten 100 von ' + found.length + ' Dateien. Bitte filtern.' : (found.length === 1 ? '1 Datei' : found.length + ' Dateien'));
            }

            search.addEventListener('input', show);
            close.addEventListener('click', function () { dialog.close(); });
            dialog.addEventListener('close', function () {
                dialog.remove();
                if (opener.isConnected) {
                    opener.focus();
                }
            });
            dialog.append(search, note, list, close);
            document.body.appendChild(dialog);
            dialog.showModal();
            fetch(base + (base.indexOf('?') === -1 ? '?' : '&') + 'action=list_files&type=' + type, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-Token': this.config.csrfToken || '' }
            }).then(function (response) {
                return response.json();
            }).then(function (payload) {
                if (!payload || Number(payload.success) !== 1) {
                    throw new Error();
                }
                items = Array.isArray(payload.items) ? payload.items : [];
                show();
            }).catch(function () {
                note.textContent = 'Die Mediathek ließ sich nicht laden. Die Adresse lässt sich von Hand eintragen.';
            });
        }

        setStatus(text) {
            if (this.nodes.status) {
                this.nodes.status.textContent = text;
            }
        }

        changed() {
            if (this.nodes.wrapper) {
                this.nodes.wrapper.dispatchEvent(new Event('input', { bubbles: true }));
                this.nodes.wrapper.dispatchEvent(new CustomEvent('cms-editorjs-tool-change', { bubbles: true }));
            }
            if (this.block && typeof this.block.dispatchChange === 'function') {
                this.block.dispatchChange();
            }
            this.schedulePreview(0);
        }

        schedulePreview(delay) {
            window.clearTimeout(this.previewTimer);
            this.previewTimer = window.setTimeout(this.refreshPreview.bind(this), delay);
        }

        refreshPreview() {
            var self = this;
            var preview = this.nodes.preview;
            var request = ++this.previewRequest;
            if (!preview) {
                return;
            }
            if (!window.CMSBlockPreview || typeof window.CMSBlockPreview.render !== 'function') {
                preview.textContent = 'Die Vorschau ist in diesem Editor nicht verfügbar.';
                return;
            }
            window.CMSBlockPreview.render('video', this.save(), {}).then(function (html) {
                if (request === self.previewRequest) {
                    // HTML stammt vom Server-Renderer des Blocks (vollständig bereinigt).
                    preview.innerHTML = html;
                }
            }).catch(function (error) {
                if (request === self.previewRequest) {
                    preview.textContent = (error && error.message) || 'Die Vorschau ließ sich nicht laden.';
                }
            });
        }

        /** Tasten in den Feldern gehören dem Feld: Enter legt keinen neuen Block an, Rücktaste löscht ihn nicht. */
        isolateKeyboard(wrapper) {
            wrapper.addEventListener('keydown', function (event) {
                if (!event.target || !/^(?:INPUT|SELECT|BUTTON)$/.test(event.target.tagName)
                    || ((event.ctrlKey || event.metaKey) && String(event.key).toLowerCase() !== 'a')) {
                    return;
                }
                if (event.key === 'Enter' && event.target.tagName === 'INPUT') {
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
            var data = this.data;
            return {
                source: data.source,
                url: data.url.trim(),
                start: data.start.trim(),
                file: data.file.trim(),
                ratio: data.ratio,
                title: data.title.trim(),
                caption: data.caption.trim(),
                poster: data.poster.trim(),
                tracks: data.tracks.filter(function (track) {
                    return track.url.trim() !== '';
                }).map(function (track) {
                    return { url: track.url.trim(), lang: track.lang.trim(), label: track.label.trim() };
                })
            };
        }

        validate(data) {
            return !!(data && (data.url || data.file));
        }
    }

    window.CMS_EDITORJS_BLOCKS = Array.isArray(window.CMS_EDITORJS_BLOCKS) ? window.CMS_EDITORJS_BLOCKS : [];
    window.CMS_EDITORJS_BLOCKS.push({ name: 'video', toolClass: CmsVideoBlock, definition: {}, media: true, normalize: normalize });
}());
