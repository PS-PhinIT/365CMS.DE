/**
 * Karte „Passende interne Links“ in den Editoren (4.4.2, V50-39).
 *
 * Gelesen und geändert wird der sichtbare Text im Editor. Editor.js und SunEditor übernehmen ihn beim Speichern aus dem DOM,
 * deshalb gilt dasselbe Vorgehen für beide.
 */
(function () {
    'use strict';

    var SKIP = 'a, code, pre, kbd, h1, h2, h3, h4, h5, h6, .ce-header, .ce-code';
    var BLOCKS = 'p, li, td, th, div, blockquote';

    function editables(card) {
        var root = document.querySelector(card.getAttribute('data-editor'));

        return root ? Array.prototype.filter.call(root.querySelectorAll('[contenteditable="true"]'), function (element) {
            return !element.closest('.ce-header, .ce-code, [data-cms-editor-ui]') && !element.matches(SKIP) && !element.querySelector('[contenteditable="true"]');
        }) : [];
    }

    /** Zusammenhängende Textstücke: Ein Absatz oder das Stück zwischen zwei Links. Je Stück die Textknoten. */
    function runs(element) {
        var walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
        var result = [];
        var current = [];
        var block = null;
        var node;

        function flush() {
            if (current.length) {
                result.push(current);
            }
            current = [];
        }

        while ((node = walker.nextNode())) {
            if (node.nodeType === Node.ELEMENT_NODE) {
                if (node.tagName === 'BR' || node.matches(SKIP)) {
                    flush();
                }
                continue;
            }
            var skipped = node.parentElement.closest(SKIP);
            if (skipped && element.contains(skipped)) {
                flush();
                continue;
            }
            var owner = node.parentElement.closest(BLOCKS) || element;
            if (owner !== block) {
                flush();
                block = owner;
            }
            current.push(node);
        }
        flush();

        return result;
    }

    function textOf(nodes) {
        return nodes.map(function (node) { return node.data; }).join('');
    }

    function plain(text) {
        return text.replace(/\s+/g, ' ').trim();
    }

    function collect(card) {
        var segments = [];
        var links = [];

        editables(card).forEach(function (element) {
            runs(element).forEach(function (nodes) {
                var text = plain(textOf(nodes));
                if (text !== '') {
                    segments.push(text);
                }
            });
            element.querySelectorAll('a[href]').forEach(function (link) {
                links.push(link.getAttribute('href'));
            });
        });

        return { segments: segments, links: links };
    }

    /** Stelle im Editor als Bereich, sonst null. Leerraum im Editor kann breiter sein als im Vorschlag. */
    function find(card, anchor) {
        var pattern = new RegExp('(^|[^\\p{L}\\p{N}])(' + anchor.split(' ').map(function (word) {
            return word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }).join('\\s+') + ')(?![\\p{L}\\p{N}])', 'u');
        var result = null;

        editables(card).some(function (element) {
            return runs(element).some(function (nodes) {
                var match = pattern.exec(textOf(nodes));
                if (!match) {
                    return false;
                }
                var start = match.index + match[1].length;
                var end = start + match[2].length;
                var range = document.createRange();
                var offset = 0;
                nodes.forEach(function (node) {
                    var next = offset + node.data.length;
                    if (start >= offset && start < next) {
                        range.setStart(node, start - offset);
                    }
                    if (end > offset && end <= next) {
                        range.setEnd(node, end - offset);
                    }
                    offset = next;
                });
                result = { range: range, element: element };

                return true;
            });
        });

        return result;
    }

    function setLink(card, suggestion) {
        var hit = find(card, suggestion.anchor);
        if (!hit) {
            return null;
        }
        var link = document.createElement('a');
        link.setAttribute('href', suggestion.path);
        // Gleiche Vorauswahl wie im Link-Panel (4.5.0); Vorschläge sind intern und bleiben damit „Folgen“.
        var rel = window.CmsEditorLinkProperties && typeof window.CmsEditorLinkProperties.defaultRel === 'function'
            ? window.CmsEditorLinkProperties.defaultRel(suggestion.path)
            : '';
        if (rel !== '') {
            link.setAttribute('rel', rel);
        }
        link.appendChild(hit.range.extractContents());
        hit.range.insertNode(link);
        // Beim Ausschneiden bleiben leere Hüllen wie <b></b> neben dem Link stehen.
        [link.previousSibling, link.nextSibling].forEach(function (sibling) {
            if (sibling && sibling.textContent === '' && !sibling.firstElementChild && !/^(BR|IMG)$/.test(sibling.nodeName)) {
                sibling.remove();
            }
        });
        ['input', 'change'].forEach(function (name) {
            hit.element.dispatchEvent(new Event(name, { bubbles: true }));
        });
        hit.element.dispatchEvent(new CustomEvent('cms-editorjs-tool-change', { bubbles: true }));

        return link;
    }

    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text) {
            node.textContent = text;
        }

        return node;
    }

    function row(card, suggestion, status) {
        var item = element('li', 'list-group-item px-0');
        var title = element('a', 'fw-semibold', suggestion.title);
        var context = element('p', 'small text-secondary mb-2 text-break');
        var button = element('button', 'btn btn-sm btn-outline-primary', 'Link setzen');
        var at = suggestion.context.indexOf(suggestion.anchor);

        title.href = suggestion.path;
        title.target = '_blank';
        title.rel = 'noopener';
        context.append(suggestion.context.slice(0, at), element('mark', '', suggestion.anchor), suggestion.context.slice(at + suggestion.anchor.length));
        button.type = 'button';
        button.setAttribute('aria-label', 'Link auf „' + suggestion.title + '“ setzen');
        button.addEventListener('click', function () {
            var link = setLink(card, suggestion);
            if (!link) {
                status.textContent = 'Die Stelle steht nicht mehr im Text. Bitte neu suchen.';
                return;
            }
            item.remove();
            status.textContent = 'Link auf „' + suggestion.title + '“ gesetzt. Speichern übernimmt ihn.';
            link.scrollIntoView({ block: 'center' });
        });
        item.append(title, ' ', element('span', 'text-secondary small', suggestion.type), context, button);

        return item;
    }

    document.querySelectorAll('[data-link-suggestions]').forEach(function (card) {
        var status = card.querySelector('[data-link-suggestions-status]');
        var list = card.querySelector('[data-link-suggestions-list]');
        var button = card.querySelector('[data-link-suggestions-run]');

        button.addEventListener('click', function () {
            var text = collect(card);
            var body = new URLSearchParams({
                csrf_token: card.getAttribute('data-token'),
                content_type: card.getAttribute('data-type'),
                content_id: card.getAttribute('data-id'),
                locale: card.getAttribute('data-locale'),
                segments: JSON.stringify(text.segments),
                links: JSON.stringify(text.links)
            });

            list.replaceChildren();
            if (!text.segments.length) {
                status.textContent = 'Der Text ist noch leer.';
                return;
            }
            button.disabled = true;
            status.textContent = 'Suche läuft …';
            fetch('/admin/link-suggestions', { method: 'POST', body: body, credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (!data.success) {
                        status.textContent = data.error;
                        return;
                    }
                    status.textContent = data.suggestions.length === 0 ? 'Keine passende Stelle gefunden.'
                        : (data.suggestions.length === 1 ? 'Ein Vorschlag' : data.suggestions.length + ' Vorschläge');
                    data.suggestions.forEach(function (suggestion) {
                        list.append(row(card, suggestion, status));
                    });
                })
                .catch(function () {
                    status.textContent = 'Die Suche hat nicht geklappt. Bitte noch einmal versuchen.';
                })
                .finally(function () {
                    button.disabled = false;
                });
        });
    });
}());
