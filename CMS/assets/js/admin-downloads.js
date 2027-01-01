/**
 * Downloads (Admin): Auswahl in der Liste, Zusatzfelder der Sammelaktion (Kategorie, Zugriff) und Rückfrage
 * vor dem endgültigen Löschen per Sammelaktion.
 */
(function () {
    'use strict';

    var form = document.querySelector('[data-dl-bulk]');
    if (!form) {
        return;
    }
    var checks = Array.prototype.slice.call(document.querySelectorAll('[data-dl-check]'));
    var checkAll = document.querySelector('[data-dl-check-all]');
    var select = form.querySelector('[data-dl-bulk-select]');
    var extras = Array.prototype.slice.call(form.querySelectorAll('[data-dl-bulk-extra]'));
    var confirmed = false;

    function syncAll() {
        if (!checkAll) {
            return;
        }
        var count = checks.filter(function (check) { return check.checked; }).length;
        checkAll.checked = count > 0 && count === checks.length;
        checkAll.indeterminate = count > 0 && count < checks.length;
    }

    function syncExtras() {
        extras.forEach(function (extra) {
            extra.hidden = !select || extra.getAttribute('data-dl-bulk-extra') !== select.value;
        });
    }

    if (checkAll) {
        checkAll.addEventListener('change', function () {
            checks.forEach(function (check) { check.checked = checkAll.checked; });
        });
    }
    checks.forEach(function (check) { check.addEventListener('change', syncAll); });
    if (select) {
        select.addEventListener('change', syncExtras);
    }

    form.addEventListener('submit', function (event) {
        if (confirmed || !select || select.value !== 'delete' || typeof window.cmsConfirm !== 'function') {
            return;
        }
        event.preventDefault();
        window.cmsConfirm({
            title: form.getAttribute('data-delete-title') || '',
            message: form.getAttribute('data-delete-message') || '',
            confirmText: form.getAttribute('data-delete-text') || 'OK',
            confirmClass: 'btn-danger',
            onConfirm: function () {
                confirmed = true;
                form.submit();
            }
        });
    });

    syncExtras();
}());

/**
 * Bilder (4.5.3): Screenshots verschieben, gewählte Datei vor dem Hochladen zeigen. Ohne JavaScript gelten Nummer und Dateifeld.
 */
(function () {
    'use strict';

    Array.prototype.forEach.call(document.querySelectorAll('[data-dl-js]'), function (element) {
        element.hidden = false;
    });

    Array.prototype.forEach.call(document.querySelectorAll('input[type="file"][data-dl-preview]'), function (input) {
        input.addEventListener('change', function () {
            var preview = document.getElementById(input.getAttribute('data-dl-preview'));
            var empty = document.getElementById(input.getAttribute('data-dl-preview-empty') || '');
            var file = input.files && input.files[0];
            if (!preview || !file || !/^image\//.test(file.type)) {
                return;
            }
            var image = document.createElement('img');
            image.alt = '';
            image.src = URL.createObjectURL(file);
            image.addEventListener('load', function () { URL.revokeObjectURL(image.src); });
            preview.replaceChildren(image);
            preview.classList.remove('d-none');
            if (empty) {
                empty.classList.add('d-none');
            }
        });
    });

    // PHP nimmt nur eine begrenzte Zahl Dateien je Formular an und verwirft den Rest ohne Meldung. Mit der Zahl merkt es der Server.
    var imagesForm = document.querySelector('form[data-dl-images]');
    if (imagesForm) {
        imagesForm.addEventListener('submit', function () {
            var total = 0;
            Array.prototype.forEach.call(imagesForm.querySelectorAll('input[type="file"]'), function (input) {
                total += input.disabled || !input.files ? 0 : input.files.length;
            });
            imagesForm.querySelector('[data-dl-file-count]').value = String(total);
        });
    }

    var list = document.querySelector('[data-dl-shots]');
    if (!list) {
        return;
    }
    var status = document.querySelector('[data-dl-shot-status]');
    list.addEventListener('click', function (event) {
        var button = event.target.closest('[data-dl-shot-move]');
        if (!button) {
            return;
        }
        var row = button.closest('[data-dl-shot]');
        var up = button.getAttribute('data-dl-shot-move') === '-1';
        var other = up ? row.previousElementSibling : row.nextElementSibling;
        if (!other) {
            return;
        }
        list.insertBefore(up ? row : other, up ? other : row);
        var rows = Array.prototype.slice.call(list.querySelectorAll('[data-dl-shot]'));
        rows.forEach(function (item, index) { item.querySelector('[data-dl-shot-sort]').value = String(index + 1); });
        button.focus();
        if (status) {
            status.textContent = (status.getAttribute('data-text') || '').replace('{position}', String(rows.indexOf(row) + 1)).replace('{total}', String(rows.length));
        }
    });
})();

/**
 * GitHub (4.5.3): Auswahl zählen und begrenzen, Anlegen in Etappen ohne weiteres Klicken. Ohne JavaScript zählt der Server beim Absenden.
 */
(function () {
    'use strict';

    var form = document.querySelector('[data-dl-select]');
    if (form) {
        var checks = Array.prototype.slice.call(form.querySelectorAll('[data-dl-select-item]'));
        var all = form.querySelector('[data-dl-select-all]');
        var status = form.querySelector('[data-dl-select-count]');
        var base = parseInt(status.getAttribute('data-base') || '0', 10);
        var max = parseInt(form.getAttribute('data-max') || '200', 10);

        var count = function () {
            return checks.filter(function (check) { return check.checked; }).length;
        };
        var show = function () {
            var selected = count();
            var values = [base + selected, max];
            status.textContent = (status.getAttribute('data-text') || '').replace(/%d/g, function () { return String(values.shift()); });
            status.classList.toggle('text-danger', base + selected > max);
            if (all) {
                all.checked = selected > 0 && selected === checks.length;
                all.indeterminate = selected > 0 && selected < checks.length;
            }
        };
        if (all && checks.length > 0) {
            all.closest('[data-dl-js]').hidden = false;
            all.addEventListener('change', function () {
                checks.forEach(function (check) { check.checked = all.checked; });
                show();
            });
        }
        checks.forEach(function (check) { check.addEventListener('change', show); });
        show();
    }

    var container = document.querySelector('[data-dl-job]');
    if (container && window.cmsBatchRunner) {
        var config;
        try {
            config = JSON.parse(container.getAttribute('data-dl-job') || '');
        } catch (error) {
            return;
        }
        var reload = function () { window.location.reload(); };
        container.hidden = false;
        document.querySelector('[data-dl-job-text]').hidden = true;
        window.cmsBatchRunner.create({
            container: container,
            endpoint: config.endpoint,
            token: config.token,
            stepAction: 'source_step',
            cancelAction: 'source_cancel',
            extra: { source: String(config.source) },
            labels: config.labels,
            onDone: reload
        }).start(config.job.id, config.job);
    }
})();
