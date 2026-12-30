/**
 * Datei hochladen, bei Bedarf in Teilstücken (4.4.1). Stellt `window.cmsUploadFile()` für Mediathek und Mitgliederbereich bereit.
 *
 * Dateien bis zur Teilstückgröße gehen in einer Anfrage. Größere zerlegt der Browser; der Server nennt nach jedem Teil, wie weit
 * er ist. Reißt die Verbindung ab, wird ab dieser Stelle weitergesendet. Dieselbe Datei noch einmal zu wählen, setzt einen
 * unterbrochenen Upload bis zu 24 Stunden lang fort.
 */
(function () {
    'use strict';

    var RETRIES = 6;

    function wait(ms) {
        return new Promise(function (resolve) { window.setTimeout(resolve, ms); });
    }

    /** SHA-256 als Hex; ohne https bietet der Browser keine Prüfsumme, dann bleibt sie leer. */
    function sha256(blob) {
        if (!window.crypto || !window.crypto.subtle) {
            return Promise.resolve('');
        }
        return blob.arrayBuffer().then(function (buffer) {
            return window.crypto.subtle.digest('SHA-256', buffer);
        }).then(function (hash) {
            return Array.prototype.map.call(new Uint8Array(hash), function (byte) {
                return byte.toString(16).padStart(2, '0');
            }).join('');
        }).catch(function () { return ''; });
    }

    /** Kennung derselben Datei am selben Ziel, damit der Server einen offenen Upload wiederfindet. */
    function fingerprint(file) {
        return sha256(new Blob([file.name, '|', String(file.size), '|', String(file.lastModified || 0)])).then(function (hash) {
            return hash || [file.size, file.lastModified || 0].join('-');
        });
    }

    /**
     * @param {{url: string, file: File, path: string, token: string, chunkSize: number, onToken?: function(string),
     *          onProgress?: function(number), fields?: Object, purpose?: string}} options
     *        `purpose: 'replace'` überträgt nur die Daten und liefert `{upload_id}`.
     * @returns {Promise<Object>}
     */
    window.cmsUploadFile = function (options) {
        var file = options.file;
        var token = options.token;
        var progress = options.onProgress || function () {};

        function send(values) {
            var data = new FormData();
            Object.keys(options.fields || {}).forEach(function (key) { data.append(key, options.fields[key]); });
            Object.keys(values).forEach(function (key) {
                if (values[key] instanceof Blob) {
                    data.append(key, values[key], values[key].name || 'chunk');
                } else {
                    data.append(key, values[key]);
                }
            });
            data.append('path', options.path);
            data.append('csrf_token', token);

            return fetch(options.url, { method: 'POST', body: data, credentials: 'same-origin' }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (payload) {
                    if (payload.new_token) {
                        token = String(payload.new_token);
                        if (options.onToken) {
                            options.onToken(token);
                        }
                    }
                    if (!response.ok || payload.success === false) {
                        var error = new Error(payload.error || ('HTTP ' + response.status));
                        error.payload = payload;
                        error.status = response.status;
                        throw error;
                    }
                    return payload;
                });
            });
        }

        /** Verbindungsfehler und überlastete Server sind vorübergehend; auf 403 folgt ein neues Token. */
        function temporary(error) {
            return !error.status || error.status === 403 || error.status === 408 || error.status === 429 || error.status >= 500 && error.status !== 507;
        }

        function start(print, attempt) {
            return send({
                chunk_action: 'start', name: file.name, size: String(file.size), fingerprint: print, purpose: options.purpose || 'upload'
            }).catch(function (error) {
                if (attempt >= 2 || !temporary(error)) {
                    throw error;
                }
                return wait(1000 * (attempt + 1)).then(function () { return start(print, attempt + 1); });
            });
        }

        function append(upload, offset, failures) {
            progress(Math.min(1, offset / file.size));
            if (offset >= file.size) {
                return Promise.resolve();
            }
            var blob = file.slice(offset, offset + upload.chunk_size);

            return sha256(blob).then(function (hash) {
                return send({ chunk_action: 'append', upload_id: upload.id, offset: String(offset), sha256: hash, chunk: blob });
            }).then(function (payload) {
                return append(upload, payload.offset, 0);
            }, function (error) {
                var code = error.payload && error.payload.code;
                if (failures >= RETRIES) {
                    throw error;
                }
                // Kam ein Teil an, aber die Antwort nicht, nennt der Server hier die richtige Stelle.
                if (code === 'chunk_offset') {
                    return append(upload, error.payload.offset, failures + 1);
                }
                if (code !== 'chunk_hash' && !temporary(error)) {
                    throw error;
                }
                return wait(Math.min(15000, 1000 * Math.pow(2, failures))).then(function () {
                    return append(upload, offset, failures + 1);
                });
            });
        }

        if (options.purpose !== 'replace' && (!options.chunkSize || file.size <= options.chunkSize)) {
            return send({ file: file });
        }

        return fingerprint(file).then(function (print) {
            return start(print, 0);
        }).then(function (upload) {
            return append(upload, upload.offset, 0).catch(function (error) {
                if (temporary(error)) {
                    throw error;
                }
                // Endgültig abgelehnt: Platz auf dem Server gleich freigeben.
                return send({ chunk_action: 'abort', upload_id: upload.id }).catch(function () {}).then(function () { throw error; });
            }).then(function () {
                return options.purpose === 'replace' ? { upload_id: upload.id } : send({ chunk_action: 'finish', upload_id: upload.id });
            });
        });
    };
}());
