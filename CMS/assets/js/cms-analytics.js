/*!
 * 365CMS Analytics-Loader
 *
 * Lädt konfigurierte Anbieter (Matomo, GA4, GTM, Meta Pixel) erst, wenn die
 * zugehörige Cookie-Kategorie eingewilligt ist (cc_cookie / CookieConsent-API,
 * Event `cms-cookie-consent-change`). Konfiguration: #cms-analytics-config
 * (serverseitig validierte IDs, siehe SeoAnalyticsRenderer). Kein Inline-Code,
 * Script-Hosts sind per CSP nur für die konfigurierten Anbieter freigegeben.
 */
(function () {
    'use strict';

    var configElement = document.getElementById('cms-analytics-config');
    if (!configElement || window.__cmsAnalyticsLoader) {
        return;
    }
    window.__cmsAnalyticsLoader = true;

    var config;
    try {
        config = JSON.parse(configElement.textContent || '{}');
    } catch (error) {
        return;
    }

    var providers = config && typeof config.providers === 'object' && config.providers ? config.providers : {};
    var started = {};

    function doNotTrack() {
        if (!config.respectDnt) {
            return false;
        }
        var value = String(navigator.doNotTrack || window.doNotTrack || navigator.msDoNotTrack || '');
        return value === '1' || value === 'yes';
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

    function acceptedCategories(eventDetail) {
        if (eventDetail && Array.isArray(eventDetail.acceptedCategories)) {
            return eventDetail.acceptedCategories;
        }
        var api = window.CookieConsent;
        if (api && typeof api.getUserPreferences === 'function') {
            var preferences = api.getUserPreferences() || {};
            if (Array.isArray(preferences.acceptedCategories)) {
                return preferences.acceptedCategories;
            }
        }
        var stored = readConsentCookie();
        return stored && Array.isArray(stored.categories) ? stored.categories : [];
    }

    function addScript(src) {
        var script = document.createElement('script');
        script.async = true;
        script.src = src;
        document.head.appendChild(script);
    }

    // Google Consent Mode v2 (4.4.2, V50-29). Geladen wird weiter erst nach der Einwilligung; danach erfahren gtag und Tag Manager,
    // welchen Zwecken der Besucher zugestimmt hat. Wer nur „Marketing“ erlaubt, bekommt so auch über den Container keine Statistik-Cookies; GA4-Tags dort melden Aufrufe dann ohne Kennung.
    var consentPurposes = {
        analytics: ['analytics_storage'],
        marketing: ['ad_storage', 'ad_user_data', 'ad_personalization'],
        functional: ['functionality_storage', 'personalization_storage'],
        preferences: ['functionality_storage', 'personalization_storage']
    };
    var consentSent = '';

    function ensureGtag() {
        window.dataLayer = window.dataLayer || [];
        window.gtag = window.gtag || function () {
            window.dataLayer.push(arguments);
        };
    }

    function sendConsent(categories) {
        if (!config.consentMode) {
            return;
        }
        var state = {};
        Object.keys(consentPurposes).forEach(function (category) {
            consentPurposes[category].forEach(function (purpose) {
                if (state[purpose] !== 'granted') {
                    state[purpose] = categories.indexOf(category) === -1 ? 'denied' : 'granted';
                }
            });
        });
        state.security_storage = 'granted';
        var key = JSON.stringify(state);
        if (key === consentSent) {
            return;
        }
        ensureGtag();
        if (consentSent === '') {
            var denied = {};
            Object.keys(state).forEach(function (purpose) {
                denied[purpose] = purpose === 'security_storage' ? 'granted' : 'denied';
            });
            window.gtag('consent', 'default', denied);
        }
        window.gtag('set', 'ads_data_redaction', state.ad_storage !== 'granted');
        window.gtag('consent', 'update', state);
        consentSent = key;
    }

    function isGoogle(key) {
        return key === 'ga4' || key === 'gtm';
    }

    var loaders = {
        matomo: function (provider) {
            var base = String(provider.url || '');
            if (!/^https:\/\/[^\s"'<>]+\/$/.test(base)) {
                return;
            }
            var paq = window._paq = window._paq || [];
            if (provider.disableCookies) {
                paq.push(['disableCookies']);
            }
            paq.push(['trackPageView']);
            paq.push(['enableLinkTracking']);
            paq.push(['setTrackerUrl', base + 'matomo.php']);
            paq.push(['setSiteId', String(provider.siteId || '1')]);
            addScript(base + 'matomo.js');
        },
        ga4: function (provider) {
            var id = String(provider.id || '');
            ensureGtag();
            window.gtag('js', new Date());
            window.gtag('config', id, provider.anonymizeIp ? { anonymize_ip: true } : {});
            addScript('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(id));
        },
        gtm: function (provider) {
            window.dataLayer = window.dataLayer || [];
            window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
            addScript('https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(String(provider.id || '')));
        },
        metaPixel: function (provider) {
            if (!window.fbq) {
                var fbq = window.fbq = function () {
                    if (fbq.callMethod) {
                        fbq.callMethod.apply(fbq, arguments);
                    } else {
                        fbq.queue.push(arguments);
                    }
                };
                if (!window._fbq) {
                    window._fbq = fbq;
                }
                fbq.push = fbq;
                fbq.loaded = true;
                fbq.version = '2.0';
                fbq.queue = [];
                addScript('https://connect.facebook.net/en_US/fbevents.js');
            }
            window.fbq('init', String(provider.id || ''));
            window.fbq('track', 'PageView');
        }
    };

    function run(event) {
        if (doNotTrack()) {
            return;
        }
        var categories = acceptedCategories(event && event.detail);
        Object.keys(providers).forEach(function (key) {
            var provider = providers[key];
            if (started[key] || !loaders[key] || !provider || categories.indexOf(provider.category) === -1) {
                return;
            }
            started[key] = true;
            try {
                if (isGoogle(key)) {
                    sendConsent(categories);
                }
                loaders[key](provider);
            } catch (error) {
                started[key] = false;
            }
        });
        // Weitere Zustimmung, während Google schon läuft.
        if (started.ga4 || started.gtm) {
            sendConsent(categories);
        }
    }

    // Audit 4.2.0 (AP-17.2): Cookies der eingebauten Anbieter (erstes Zeichen nach dem Präfix beliebig, z. B. _pk_id.1.abcd).
    var providerCookies = {
        matomo: [/^_pk_/, /^mtm_/, /^MATOMO_SESSID$/],
        ga4: [/^_ga$/, /^_ga_/, /^_gid$/, /^_gat/],
        gtm: [/^_ga$/, /^_ga_/, /^_gid$/, /^_gat/, /^_gcl_/],
        metaPixel: [/^_fbp$/, /^_fbc$/]
    };

    function expireCookie(name) {
        var host = window.location.hostname;
        var parts = host.split('.');
        var domains = [''];
        for (var i = 0; i < parts.length - 1; i++) {
            domains.push('; domain=.' + parts.slice(i).join('.'));
        }
        domains.forEach(function (domain) {
            document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/' + domain;
        });
    }

    // Audit 4.2.0 (AP-17.2): Widerruf wirkt sofort. Wird eine Kategorie zurückgenommen, deren Anbieter auf dieser
    // Seite schon läuft, werden dessen Cookies gelöscht und die Seite neu geladen; ein geladenes Skript lässt sich
    // nicht anders anhalten. Ohne laufenden Anbieter genügt es, beim nächsten Seitenaufruf nichts zu laden.
    function revokeIfNeeded(event) {
        var categories = acceptedCategories(event && event.detail);
        var revoked = Object.keys(started).filter(function (key) {
            return started[key] && providers[key] && categories.indexOf(providers[key].category) === -1;
        });
        if (revoked.length === 0) {
            return false;
        }
        var names = document.cookie ? document.cookie.split('; ').map(function (part) {
            return part.split('=')[0];
        }) : [];
        revoked.forEach(function (key) {
            started[key] = false;
            (providerCookies[key] || []).forEach(function (pattern) {
                names.forEach(function (name) {
                    if (pattern.test(name)) {
                        expireCookie(name);
                    }
                });
            });
        });
        window.location.reload();
        return true;
    }

    window.addEventListener('cms-cookie-consent-change', function (event) {
        if (!revokeIfNeeded(event)) {
            run(event);
        }
    });
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            run(null);
        }, { once: true });
    } else {
        run(null);
    }
})();
