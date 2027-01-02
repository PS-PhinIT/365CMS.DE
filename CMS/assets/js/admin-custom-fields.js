/**
 * Eigene Felder im Admin (4.4.0, V44-09).
 *
 * Editor-Karte (`#customFieldsCard`): bedingte Anzeige und Orte, Reiter, Auswahl aus der Mediathek, Suche nach Verweisen,
 * Schieberegler und Farbwähler. Feldformular (`[data-cf-field-form]`): blendet Angaben aus, die nicht zum Typ passen.
 * Maßgeblich ist immer die Prüfung auf dem Server.
 */
(function () {
    'use strict';

    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    function changed(input) {
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function isAddress(value) {
        return /^(?:\/(?!\/)|https?:\/\/)/i.test(value);
    }

    // ── Feldformular ────────────────────────────────────────────────────────

    function initFieldForm(form) {
        var type = form.querySelector('[data-cf-type]');
        if (!type) {
            return;
        }
        function update() {
            form.querySelectorAll('[data-cf-types]').forEach(function (block) {
                block.hidden = block.dataset.cfTypes.split(' ').indexOf(type.value) === -1;
            });
        }
        type.addEventListener('change', update);
        update();
    }

    // ── Editor-Karte ────────────────────────────────────────────────────────

    function initCard(card, config) {
        var form = card.closest('form') || document;

        function controls(key) {
            var name = 'custom_fields[' + key + ']';
            return Array.prototype.filter.call(card.querySelectorAll('[name]'), function (input) {
                return input.name === name || input.name === name + '[]';
            });
        }

        function fieldValue(key) {
            var inputs = controls(key);
            if (!inputs.length) {
                return Object.prototype.hasOwnProperty.call(config.fixed, key) ? config.fixed[key] : null;
            }
            var isList = inputs[0].name.slice(-2) === '[]';
            if (inputs[0].hasAttribute('data-cf-gallery')) {
                return inputs[0].value.split(/\r?\n/).filter(function (line) { return line.trim() !== ''; });
            }
            return window.CMSFieldConditions.readValue(inputs, isList);
        }

        function outerControls(name) {
            return Array.prototype.filter.call(form.querySelectorAll('[name="' + name + '"]'), function (input) {
                return !card.contains(input);
            });
        }

        function location() {
            var template = outerControls('post_template').concat(outerControls('page_template'))[0];
            var category = outerControls('category_id')[0];
            var categories = config.categories;
            if (category) {
                categories = [Number(category.value)];
                outerControls('additional_category_ids[]').forEach(function (select) {
                    Array.prototype.forEach.call(select.selectedOptions || [], function (option) { categories.push(Number(option.value)); });
                });
            }
            return { template: template ? (template.value || 'default') : config.template, categories: categories };
        }

        function update() {
            var place = location();
            var conditions = {};
            var hiddenFields = {};
            var shownGroups = 0;
            card.querySelectorAll('[data-cf-group]').forEach(function (group) {
                var rule = config.locations[group.dataset.cfGroup] || {};
                var fits = (!rule.templates || rule.templates.indexOf(place.template) !== -1)
                    && (!rule.categories || rule.categories.some(function (id) { return id > 0 && place.categories.indexOf(id) !== -1; }));
                group.hidden = !fits;
                shownGroups += fits ? 1 : 0;
                group.querySelectorAll('[data-cf-field]').forEach(function (field) {
                    var key = field.dataset.cfField;
                    if (fits) {
                        conditions[key] = config.conditions[key] || null;
                    } else {
                        hiddenFields[key] = true;
                    }
                });
            });
            var visible = window.CMSFieldConditions.visible(conditions, function (key) {
                return hiddenFields[key] ? null : fieldValue(key);
            });
            card.querySelectorAll('[data-cf-field]').forEach(function (field) {
                field.hidden = visible[field.dataset.cfField] === false;
            });
            card.querySelectorAll('[data-cf-section]').forEach(function (section) {
                var empty = !section.querySelector('[data-cf-field]:not([hidden])');
                var tab = section.id ? document.getElementById(section.getAttribute('aria-labelledby')) : null;
                section.classList.toggle('cms-cf-empty', empty);
                if (tab) {
                    tab.hidden = empty;
                }
            });
            var none = card.querySelector('[data-cf-none]');
            if (none) {
                none.hidden = shownGroups > 0;
            }
        }

        form.addEventListener('change', update);
        card.addEventListener('input', update);

        initTabs(card);
        initHelpers(card);
        initMedia(card, config);
        card.querySelectorAll('[data-cf-references]').forEach(function (root) {
            // Für die Rolle gesperrt (4.6.1): Die gewählten Einträge bleiben als Liste stehen.
            if (!root.closest('[data-cms-field-locked]')) {
                initReferences(root, config, update);
            }
        });
        update();
    }

    /** Aufeinanderfolgende Reiter einer Gruppe zu einer Reiterleiste zusammenfassen. */
    function initTabs(card) {
        card.querySelectorAll('[data-cf-group]').forEach(function (group) {
            var run = [];
            Array.prototype.slice.call(group.children).concat([null]).forEach(function (child) {
                if (child && child.hasAttribute('data-cf-tab')) {
                    run.push(child);
                    return;
                }
                if (run.length > 1) {
                    buildTabs(run, group.dataset.cfGroup);
                }
                run = [];
            });
        });
    }

    function buildTabs(panels, groupId) {
        var list = element('div', 'cms-cf-tabs');
        list.setAttribute('role', 'tablist');
        var buttons = panels.map(function (panel, index) {
            var id = 'cfTab' + groupId + '_' + Math.random().toString(36).slice(2, 8);
            var button = element('button', 'cms-cf-tabs__button', panel.dataset.cfTab);
            button.type = 'button';
            button.id = id;
            button.setAttribute('role', 'tab');
            button.setAttribute('aria-controls', id + 'Panel');
            panel.id = id + 'Panel';
            panel.setAttribute('role', 'tabpanel');
            panel.setAttribute('aria-labelledby', id);
            panel.classList.add('cms-cf-tab--panel');
            button.addEventListener('click', function () { select(index, false); });
            list.appendChild(button);
            return button;
        });
        function select(index, focus) {
            buttons.forEach(function (button, position) {
                button.setAttribute('aria-selected', position === index ? 'true' : 'false');
                button.tabIndex = position === index ? 0 : -1;
                panels[position].hidden = position !== index;
            });
            if (focus) {
                buttons[index].focus();
            }
        }
        list.addEventListener('keydown', function (event) {
            var current = buttons.indexOf(document.activeElement);
            var target = { ArrowRight: current + 1, ArrowLeft: current - 1, Home: 0, End: buttons.length - 1 }[event.key];
            if (current === -1 || target === undefined) {
                return;
            }
            event.preventDefault();
            select((target + buttons.length) % buttons.length, true);
        });
        panels[0].parentNode.insertBefore(list, panels[0]);
        select(0, false);
    }

    function initHelpers(card) {
        card.querySelectorAll('[data-cf-helper]').forEach(function (helper) { helper.hidden = false; });
        card.querySelectorAll('[data-cf-range], [data-cf-color]').forEach(function (helper) {
            var isRange = helper.hasAttribute('data-cf-range');
            var input = document.getElementById(isRange ? helper.dataset.cfRange : helper.dataset.cfColor);
            if (!input) {
                return;
            }
            helper.addEventListener('input', function (event) {
                event.stopPropagation();
                input.value = isRange ? helper.value.replace('.', ',') : helper.value;
                changed(input);
            });
            input.addEventListener('input', function () {
                var value = isRange ? input.value.replace(',', '.') : input.value;
                if (isRange ? value !== '' && !isNaN(Number(value)) : /^#[0-9a-f]{6}$/i.test(value)) {
                    helper.value = value;
                }
            });
        });
        card.querySelectorAll('[data-cf-thumbs]').forEach(function (thumbs) {
            var input = document.getElementById(thumbs.dataset.cfThumbs);
            if (!input) {
                return;
            }
            function show() {
                thumbs.textContent = '';
                input.value.split(/\r?\n/).map(function (line) { return line.trim(); }).filter(isAddress).slice(0, 30).forEach(function (address) {
                    var image = element('img');
                    image.src = address;
                    image.alt = '';
                    image.loading = 'lazy';
                    thumbs.appendChild(image);
                });
            }
            input.addEventListener('change', show);
            show();
        });
    }

    // ── Mediathek ───────────────────────────────────────────────────────────

    function initMedia(card, config) {
        if (!config.mediaUrl || typeof HTMLDialogElement === 'undefined') {
            return;
        }
        var cache = {};
        var target = null;
        var kind = 'image';
        var dialog = element('dialog', 'cms-cf-media');
        dialog.setAttribute('aria-label', 'Aus der Mediathek wählen');
        var head = element('div', 'cms-cf-media__head');
        var search = element('input', 'form-control');
        search.type = 'search';
        search.placeholder = 'Dateien filtern …';
        search.setAttribute('aria-label', 'Dateien filtern');
        var close = element('button', 'btn', 'Schließen');
        close.type = 'button';
        head.append(search, close);
        var status = element('p', 'text-secondary small');
        status.setAttribute('role', 'status');
        var grid = element('div', 'cms-cf-media__grid');
        dialog.append(head, status, grid);
        // Außerhalb des Formulars: Das Suchfeld gehört nicht zum Inhalt und löst mit Enter kein Speichern aus.
        document.body.appendChild(dialog);

        function render() {
            var query = search.value.trim().toLowerCase();
            var items = (cache[kind] || []).filter(function (item) {
                return !query || String(item.path || '').toLowerCase().indexOf(query) !== -1;
            });
            grid.textContent = '';
            items.slice(0, 120).forEach(function (item) {
                var button = element('button', 'cms-cf-media__item');
                button.type = 'button';
                if (/\.(?:jpe?g|png|gif|webp|avif|svg|bmp|ico)$/i.test(item.name)) {
                    var image = element('img');
                    image.src = item.url;
                    image.alt = '';
                    image.loading = 'lazy';
                    button.appendChild(image);
                }
                button.appendChild(element('span', '', item.path));
                button.addEventListener('click', function () { choose(item.url); });
                grid.appendChild(button);
            });
            status.textContent = items.length === 0 ? 'Keine passenden Dateien.' : (items.length > 120 ? 'Die ersten 120 von ' + items.length + ' Dateien. Bitte filtern.' : (items.length === 1 ? '1 Datei' : items.length + ' Dateien'));
        }

        function choose(url) {
            if (target.hasAttribute('data-cf-gallery')) {
                target.value = (target.value.trim() + '\n' + url).trim();
                status.textContent = 'Hinzugefügt: ' + url;
                changed(target);
                return;
            }
            target.value = url;
            changed(target);
            dialog.close();
        }

        function load() {
            var requested = kind;
            if (cache[kind]) {
                render();
                return;
            }
            grid.textContent = '';
            status.textContent = 'Lade Dateien …';
            fetch(config.mediaUrl + '?action=' + (kind === 'image' ? 'list_images' : 'list_files'), { headers: { 'X-CSRF-Token': config.mediaToken }, credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (payload) {
                    if (!payload || Number(payload.success) !== 1) {
                        throw new Error();
                    }
                    cache[requested] = payload.items || [];
                    if (requested === kind) {
                        render();
                    }
                })
                .catch(function () { status.textContent = 'Die Mediathek ließ sich nicht laden. Die Adresse lässt sich weiter von Hand eintragen.'; });
        }

        search.addEventListener('input', render);
        search.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
        });
        close.addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                dialog.close();
            }
        });
        card.querySelectorAll('[data-cf-media]').forEach(function (button) {
            button.hidden = false;
            button.addEventListener('click', function () {
                target = document.getElementById(button.dataset.cfTarget);
                kind = button.dataset.cfMedia;
                search.value = '';
                dialog.showModal();
                load();
            });
        });
    }

    // ── Verweise ────────────────────────────────────────────────────────────

    function initReferences(root, config, update) {
        var chosen = root.querySelector('[data-cf-chosen]');
        var search = root.querySelector('[data-cf-search]');
        var results = root.querySelector('[data-cf-results]');
        var status = root.querySelector('[data-cf-status]');
        var max = Number(root.dataset.cfMax) || 1;
        var timer = 0;
        var request = 0;
        var active = -1;

        function iconButton(label, symbol, action) {
            var button = element('button', 'btn btn-sm btn-ghost-secondary', symbol);
            button.type = 'button';
            button.setAttribute('aria-label', label);
            button.addEventListener('click', action);
            return button;
        }

        function notify() {
            search.dispatchEvent(new Event('change', { bubbles: true }));
            update();
        }

        function decorate(item) {
            var label = item.querySelector('.cms-cf-references__label').textContent;
            if (max > 1) {
                item.appendChild(iconButton('„' + label + '“ nach oben', '↑', function () {
                    if (item.previousElementSibling) {
                        chosen.insertBefore(item, item.previousElementSibling);
                        notify();
                    }
                }));
                item.appendChild(iconButton('„' + label + '“ nach unten', '↓', function () {
                    if (item.nextElementSibling) {
                        chosen.insertBefore(item.nextElementSibling, item);
                        notify();
                    }
                }));
            }
            item.appendChild(iconButton('„' + label + '“ entfernen', '×', function () {
                item.remove();
                status.textContent = 'Entfernt: ' + label;
                notify();
                search.focus();
            }));
        }

        function hide() {
            results.hidden = true;
            active = -1;
            search.setAttribute('aria-expanded', 'false');
            search.removeAttribute('aria-activedescendant');
        }

        function add(entry) {
            var values = Array.prototype.map.call(chosen.querySelectorAll('input'), function (input) { return input.value; });
            if (values.indexOf(entry.ref) !== -1) {
                status.textContent = 'Schon ausgewählt.';
                hide();
                return;
            }
            if (max === 1) {
                chosen.textContent = '';
            } else if (values.length >= max) {
                status.textContent = 'Höchstens ' + max + ' Einträge.';
                return;
            }
            var item = element('li');
            item.setAttribute('data-cf-item', '');
            var input = element('input');
            input.type = 'hidden';
            input.name = root.dataset.cfName;
            input.value = entry.ref;
            item.append(input, element('span', 'cms-cf-references__label', entry.label));
            chosen.appendChild(item);
            decorate(item);
            search.value = '';
            status.textContent = 'Ausgewählt: ' + entry.label;
            hide();
            notify();
        }

        function show(items) {
            results.textContent = '';
            items.forEach(function (entry, index) {
                var option = element('li', 'cms-cf-results__item', entry.label);
                option.id = results.id + index;
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                option.appendChild(element('small', 'text-secondary', ' ' + entry.kind));
                option.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                    add(entry);
                });
                option.cfEntry = entry;
                results.appendChild(option);
            });
            results.hidden = items.length === 0;
            active = -1;
            search.setAttribute('aria-expanded', items.length ? 'true' : 'false');
            status.textContent = items.length ? '' : 'Keine Treffer.';
        }

        function load() {
            var current = ++request;
            fetch(config.referencesUrl + '?field=' + encodeURIComponent(root.dataset.cfKey) + '&q=' + encodeURIComponent(search.value), { headers: { 'X-CSRF-Token': config.referencesToken }, credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (payload) {
                    if (current !== request) {
                        return;
                    }
                    if (!payload || !Array.isArray(payload.items)) {
                        throw new Error(payload && payload.error ? payload.error : '');
                    }
                    if (document.activeElement === search) {
                        show(payload.items);
                    }
                })
                .catch(function (error) { status.textContent = error.message || 'Die Suche ist gerade nicht möglich.'; });
        }

        function schedule(delay) {
            window.clearTimeout(timer);
            timer = window.setTimeout(load, delay);
        }

        search.addEventListener('input', function (event) {
            // Das Suchfeld gehört nicht zum Inhalt: kein „ungespeicherte Änderungen“ durch bloßes Suchen.
            event.stopPropagation();
            schedule(200);
        });
        search.addEventListener('focus', function () { schedule(0); });
        search.addEventListener('blur', hide);
        search.addEventListener('keydown', function (event) {
            var options = results.children;
            if (event.key === 'Enter') {
                event.preventDefault();
                if (active > -1 && options[active]) {
                    add(options[active].cfEntry);
                }
            } else if (event.key === 'Escape' && !results.hidden) {
                event.stopPropagation();
                hide();
            } else if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && options.length && !results.hidden) {
                event.preventDefault();
                active = (active + (event.key === 'ArrowDown' ? 1 : -1) + options.length) % options.length;
                Array.prototype.forEach.call(options, function (option, index) {
                    option.setAttribute('aria-selected', index === active ? 'true' : 'false');
                });
                search.setAttribute('aria-activedescendant', options[active].id);
                options[active].scrollIntoView({ block: 'nearest' });
            }
        });
        chosen.querySelectorAll('[data-cf-item]').forEach(decorate);
    }

    document.querySelectorAll('[data-cf-field-form]').forEach(initFieldForm);
    var card = document.getElementById('customFieldsCard');
    var configElement = document.getElementById('customFieldsConfig');
    if (card && configElement && window.CMSFieldConditions) {
        try {
            initCard(card, JSON.parse(configElement.textContent));
        } catch (error) {
            console.error('Eigene Felder:', error);
        }
    }
})();
