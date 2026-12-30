/*!
 * 365CMS Einbettungen mit Einwilligung (Zwei-Klick-Lösung)
 *
 * Audit 4.2.0 (AP-17, INFO-4): Der Server gibt für Einbettungen nur einen Platzhalter aus (Services\EditorJs\EmbedConsent). Dieses Skript setzt das <iframe> erst
 *  - nach einem Klick auf „… laden“ (nur diese eine Einbettung) oder
 *  - wenn im Cookie-Banner die Kategorie „external_media“ bzw. der Dienst gewählt ist (alle Einbettungen).
 * Ein Widerruf im Banner entfernt per Einwilligung geladene iframes wieder.
 *
 * Trusted Types: keine HTML-Senke (kein innerHTML, insertAdjacentHTML, outerHTML, document.write), nur createElement,
 * setAttribute und textContent. Die Adresse wird vor dem Setzen erneut gegen die Freigabeliste geprüft; sie steht im Attribut
 * data-cms-embed-allowed dieses Skripts (EmbedProviders::allowedFrames(): Origin und Pfadmuster).
 */
(function () {
    'use strict';

    var ALLOWED = readAllowed();
    var CATEGORY = 'external_media';

    function readAllowed() {
        var script = document.currentScript || document.querySelector('script[data-cms-embed-allowed]');
        var list;
        try {
            list = JSON.parse((script && script.getAttribute('data-cms-embed-allowed')) || '[]');
        } catch (error) {
            list = [];
        }
        return (Array.isArray(list) ? list : []).filter(function (entry) {
            return Array.isArray(entry) && /^https:\/\/[a-z0-9.-]+$/.test(entry[0]) && /^\^.*\$$/.test(entry[1]);
        }).map(function (entry) {
            return { origin: entry[0], path: new RegExp(entry[1]) };
        });
    }

    function allowedSrc(value) {
        var url;
        try {
            url = new URL(String(value || ''));
        } catch (error) {
            return '';
        }
        for (var i = 0; i < ALLOWED.length; i++) {
            if (url.origin === ALLOWED[i].origin && ALLOWED[i].path.test(url.pathname) && url.username === '' && url.password === '') {
                return url.href;
            }
        }
        return '';
    }

    function readConsentCookie() {
        var parts = document.cookie ? document.cookie.split('; ') : [];
        for (var i = 0; i < parts.length; i++) {
            if (parts[i].indexOf('cc_cookie=') === 0) {
                var raw = parts[i].slice('cc_cookie='.length);
                try {
                    return JSON.parse(decodeURIComponent(raw));
                } catch (error) {
                    try {
                        return JSON.parse(raw);
                    } catch (innerError) {
                        return null;
                    }
                }
            }
        }
        return null;
    }

    function hasConsent(service, detail) {
        var categories = detail && Array.isArray(detail.acceptedCategories) ? detail.acceptedCategories : null;
        var services = detail && detail.acceptedServices && typeof detail.acceptedServices === 'object' ? detail.acceptedServices : null;
        if (!categories) {
            var stored = readConsentCookie();
            categories = stored && Array.isArray(stored.categories) ? stored.categories : [];
            services = stored && stored.services && typeof stored.services === 'object' ? stored.services : {};
        }
        if (categories.indexOf(CATEGORY) !== -1) {
            return true;
        }
        var list = services && Array.isArray(services[CATEGORY]) ? services[CATEGORY] : [];
        return service !== '' && list.indexOf(service) !== -1;
    }

    function consentCategoryAvailable() {
        var config = window.CMS_COOKIECONSENT_CONFIG;
        var api = window.CookieConsent;
        return !!(config && config.categories && Object.prototype.hasOwnProperty.call(config.categories, CATEGORY)
            && api && typeof api.acceptCategory === 'function');
    }

    function load(box, viaConsent) {
        if (box.getAttribute('data-cms-embed-state') === 'loaded') {
            return;
        }
        var src = allowedSrc(box.getAttribute('data-cms-embed-src'));
        var frame = box.parentNode;
        if (src === '' || !frame) {
            return;
        }
        var iframe = document.createElement('iframe');
        iframe.setAttribute('src', src);
        iframe.setAttribute('title', box.getAttribute('data-cms-embed-title') || 'Eingebetteter Inhalt');
        iframe.setAttribute('loading', 'lazy');
        iframe.setAttribute('allow', 'fullscreen; picture-in-picture; encrypted-media');
        iframe.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation allow-popups');
        iframe.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        iframe.setAttribute('data-cms-embed-frame', viaConsent ? 'consent' : 'click');
        frame.appendChild(iframe);
        frame.classList.remove('editorjs-embed__frame--consent');
        box.hidden = true;
        box.setAttribute('data-cms-embed-state', 'loaded');
        if (!viaConsent) {
            iframe.focus();
        }
    }

    function unload(box) {
        var frame = box.parentNode;
        var iframe = frame ? frame.querySelector('iframe[data-cms-embed-frame="consent"]') : null;
        if (!iframe) {
            return;
        }
        frame.removeChild(iframe);
        frame.classList.add('editorjs-embed__frame--consent');
        box.hidden = false;
        box.removeAttribute('data-cms-embed-state');
    }

    function addRememberOption(box) {
        if (!consentCategoryAvailable() || box.querySelector('[data-cms-embed-remember]')) {
            return;
        }
        var label = document.createElement('label');
        label.className = 'editorjs-embed__consent-remember';
        var input = document.createElement('input');
        input.type = 'checkbox';
        input.setAttribute('data-cms-embed-remember', '');
        label.appendChild(input);
        label.appendChild(document.createTextNode(' ' + (box.getAttribute('data-cms-embed-remember-label') || 'Externe Medien künftig ohne Rückfrage laden')));
        var button = box.querySelector('[data-cms-embed-load]');
        box.insertBefore(label, button ? button.nextSibling : null);
    }

    function rememberConsent() {
        var api = window.CookieConsent;
        var preferences = api && typeof api.getUserPreferences === 'function' ? api.getUserPreferences() : null;
        var accepted = preferences && Array.isArray(preferences.acceptedCategories) ? preferences.acceptedCategories.slice() : ['necessary'];
        if (accepted.indexOf(CATEGORY) === -1) {
            accepted.push(CATEGORY);
        }
        api.acceptCategory(accepted);
    }

    function boxes() {
        return Array.prototype.slice.call(document.querySelectorAll('[data-cms-embed]'));
    }

    function sync(detail) {
        boxes().forEach(function (box) {
            if (hasConsent(box.getAttribute('data-cms-embed-service') || '', detail)) {
                load(box, true);
            } else {
                unload(box);
            }
        });
    }

    document.addEventListener('click', function (event) {
        var button = event.target && event.target.closest ? event.target.closest('[data-cms-embed-load]') : null;
        var box = button ? button.closest('[data-cms-embed]') : null;
        if (!box) {
            return;
        }
        event.preventDefault();
        var remember = box.querySelector('[data-cms-embed-remember]');
        if (remember && remember.checked && consentCategoryAvailable()) {
            // Die Einwilligung lädt über das Ereignis cms-cookie-consent-change alle Einbettungen.
            rememberConsent();
            return;
        }
        load(box, false);
    });

    window.addEventListener('cms-cookie-consent-change', function (event) {
        sync(event && event.detail ? event.detail : null);
    });

    function init() {
        boxes().forEach(addRememberOption);
        sync(null);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();
