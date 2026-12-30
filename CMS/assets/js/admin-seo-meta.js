(function () {
    'use strict';

    function parseConfig(element) {
        if (!element) {
            return null;
        }

        try {
            return JSON.parse(element.value || '{}');
        } catch (error) {
            return null;
        }
    }

    function escapeRegExp(value) {
        return String(value || '').replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    function setPreviewText(bindName, value) {
        document.querySelectorAll('[data-seo-preview-bind="' + bindName + '"]').forEach(function (element) {
            element.textContent = String(value || '');
        });
    }

    function setPreviewImage(bindName, value) {
        var resolved = String(value || '').trim();

        document.querySelectorAll('[data-seo-preview-bind="' + bindName + '"]').forEach(function (element) {
            if (!('src' in element)) {
                return;
            }

            element.src = resolved;
            element.hidden = !resolved;
            element.style.display = resolved ? 'block' : 'none';
        });
    }

    // Wie SeoAnalysisService::resolveTemplateVariables(): %%name%% und %name%, Unbekanntes und lose Trenner entfallen.
    function resolvePlaceholders(template, values, separator) {
        var text = String(template || '');
        if (text.indexOf('%') === -1) {
            return text.trim();
        }

        var now = new Date();
        var pad = function (number) { return String(number).padStart(2, '0'); };
        var all = {
            title: values.title, pagetitle: values.title, post_title: values.title,
            sitename: values.siteName, sep: separator, separator: separator,
            excerpt: values.excerpt, excerpt_only: values.excerpt, seo_description: values.excerpt, slug: values.slug,
            currentyear: String(now.getFullYear()), currentmonth: pad(now.getMonth() + 1), currentday: pad(now.getDate()),
            currentdate: pad(now.getDate()) + '.' + pad(now.getMonth() + 1) + '.' + now.getFullYear()
        };
        text = text.replace(/%%?([a-z][a-z0-9_]*)(?:\([^)%]*\))?%%?/gi, function (match, name) {
            var key = name.toLowerCase();
            return Object.prototype.hasOwnProperty.call(all, key) ? String(all[key] || '').trim() : '';
        }).replace(/\s+/g, ' ');

        var escaped = escapeRegExp(separator);
        return text
            .replace(new RegExp('(?:\\s*' + escaped + ')+\\s*$'), '')
            .replace(new RegExp('^\\s*(?:' + escaped + '\\s*)+'), '')
            .replace(new RegExp(escaped + '(?:\\s*' + escaped + ')+', 'g'), function () { return separator; })
            .trim();
    }

    function resolvePreviewTitle(template, title, siteName, separator, description, slug) {
        var values = { title: title, siteName: siteName, excerpt: description, slug: slug };

        return resolvePlaceholders(template || '%%title%% %%sep%% %%sitename%%', values, separator) || title || siteName;
    }

    function setActiveContextButton(buttons, activeKey) {
        buttons.forEach(function (button) {
            var isActive = button.getAttribute('data-seo-meta-context') === activeKey;
            button.classList.toggle('active', isActive);
            button.classList.toggle('btn-primary', isActive);
            button.classList.toggle('btn-outline-primary', !isActive);
            button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });
    }

    function init() {
        var configElement = document.getElementById('seoMetaPreviewConfig');
        var config = parseConfig(configElement);
        if (!config || !Array.isArray(config.contexts) || config.contexts.length === 0) {
            return;
        }

        var buttons = Array.prototype.slice.call(document.querySelectorAll('[data-seo-meta-context]'));
        var inputs = {
            homepageTitle: document.getElementById('seoHomepageTitle'),
            homepageDescription: document.getElementById('seoHomepageDescription'),
            metaDescription: document.getElementById('seoGlobalMetaDescription'),
            titleFormat: document.getElementById('seoSiteTitleFormat'),
            titleSeparator: document.getElementById('seoTitleSeparator')
        };
        var contextLabel = document.getElementById('seoMetaPreviewContextLabel');
        var contextUrl = document.getElementById('seoMetaPreviewContextUrl');
        var contextNote = document.getElementById('seoMetaPreviewContextNote');
        var activeContextKey = String(config.contexts[0].key || 'homepage');

        function findContext(key) {
            for (var index = 0; index < config.contexts.length; index += 1) {
                if (String(config.contexts[index].key || '') === key) {
                    return config.contexts[index];
                }
            }

            return config.contexts[0];
        }

        function readValue(element, fallback) {
            if (!element) {
                return String(fallback || '');
            }

            return String(element.value || '').trim() || String(fallback || '');
        }

        function render() {
            var context = findContext(activeContextKey);
            var isHomepage = String(context.key || '') === 'homepage';
            var previewTitleSource = isHomepage
                ? readValue(inputs.homepageTitle, context.title || config.siteName || '365CMS')
                : String(context.title || config.siteName || '365CMS');
            var previewDescriptionSource = isHomepage
                ? readValue(inputs.homepageDescription, readValue(inputs.metaDescription, context.description || ''))
                : readValue(inputs.metaDescription, context.description || '');
            var previewSeparator = readValue(inputs.titleSeparator, config.titleSeparator || '|');
            var siteName = String(config.siteName || '365CMS').trim() || '365CMS';
            if (isHomepage) {
                previewTitleSource = resolvePlaceholders(previewTitleSource, { title: siteName, siteName: siteName }, previewSeparator) || siteName;
            }
            previewDescriptionSource = resolvePlaceholders(previewDescriptionSource, { title: siteName, siteName: siteName }, previewSeparator);
            var previewTitleFormat = readValue(inputs.titleFormat, config.titleFormat || '%%title%% %%sep%% %%sitename%%');
            var resolvedTitle = resolvePreviewTitle(
                previewTitleFormat,
                previewTitleSource,
                siteName,
                previewSeparator,
                previewDescriptionSource,
                String(context.slug || '')
            );
            var resolvedDescription = previewDescriptionSource || 'Die globale Meta-Beschreibung wird hier als Vorschau angezeigt.';
            var resolvedUrl = String(context.url || '/');
            var resolvedImage = String(context.social_image || config.defaultSocialImage || '').trim();

            setPreviewText('serp-title', resolvedTitle);
            setPreviewText('serp-url', resolvedUrl);
            setPreviewText('serp-description', resolvedDescription);
            setPreviewText('social-title', resolvedTitle);
            setPreviewText('social-description', resolvedDescription);
            setPreviewImage('social-image', resolvedImage);

            if (contextLabel) {
                contextLabel.textContent = String(context.label || 'Vorschau');
            }
            if (contextUrl) {
                contextUrl.textContent = resolvedUrl;
            }
            if (contextNote) {
                contextNote.textContent = isHomepage
                    ? 'Die Vorschau reagiert live auf Homepage-Titel und Homepage-Beschreibung.'
                    : 'Die Vorschau kombiniert Titel-Template, Separator und globale Meta-Beschreibung mit dem gewählten Archiv-/Taxonomie-Kontext.';
            }

            setActiveContextButton(buttons, activeContextKey);
        }

        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                var nextKey = String(button.getAttribute('data-seo-meta-context') || '').trim();
                if (!nextKey) {
                    return;
                }

                activeContextKey = nextKey;
                render();
            });
        });

        Object.keys(inputs).forEach(function (key) {
            if (!inputs[key]) {
                return;
            }

            inputs[key].addEventListener('input', render);
            inputs[key].addEventListener('change', render);
        });

        render();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
        return;
    }

    init();
})();
