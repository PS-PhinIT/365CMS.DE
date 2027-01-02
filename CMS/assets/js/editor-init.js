'use strict';

(function () {
    var BLOCK_TOOL_NAMES = [
        'paragraph',
        'header',
        'list',
        'image',
        'quote',
        'code',
        'table',
        'delimiter',
        'spacer',
        'embed',
        'linkTool',
        'attaches',
        'warning',
        'alert',
        'raw',
        'accordion',
        'imageGallery',
        'mediaText',
        'button',
        'carousel'
    ];
    // Zusätzliche Core-Blöcke (EditorJsBlockRegistry): Skripte laden vor dieser Datei und melden sich
    // per window.CMS_EDITORJS_BLOCKS.push({ name, toolClass, definition }) an.
    var EXTRA_BLOCKS = (Array.isArray(window.CMS_EDITORJS_BLOCKS) ? window.CMS_EDITORJS_BLOCKS : []).filter(function (block) {
        return !!block
            && typeof block.name === 'string'
            && /^[a-zA-Z][a-zA-Z0-9]{1,40}$/.test(block.name)
            && typeof block.toolClass === 'function'
            && BLOCK_TOOL_NAMES.indexOf(block.name) === -1;
    });
    EXTRA_BLOCKS.forEach(function (block) {
        BLOCK_TOOL_NAMES.push(block.name);
    });
    // Arten ohne Werkzeug, die jedes Speichern annimmt: gleiche Liste wie EditorJsSanitizer::ALLOWED_TYPES (PHP) ohne BLOCK_TOOL_NAMES; ein Test
    // vergleicht beide. Der Editor zeigt sie als Platzhalter, auch wo er sonst keine unbekannten Blöcke behält (4.5.1).
    var SAVED_TYPES_WITHOUT_TOOL = ['columns', 'drawingTool', 'callout', 'terminal', 'codeTabs', 'mermaid', 'apiEndpoint', 'changelog', 'prosCons', 'details'];
    // Wie EditorJsSanitizer::ALT_MAX_LENGTH (PHP).
    var IMAGE_ALT_MAX_LENGTH = 500;
    var BLOCK_ID_PATTERN = /^[A-Za-z0-9_-]{6,32}$/;
    var INLINE_TOOL_NAMES = ['inlineCode', 'underline', 'strikethrough', 'cmsLink', 'marker', 'spoiler', 'textColor'];
    var TUNE_TOOL_NAMES = ['anchor', 'alignmentTune', 'indentTune', 'textVariant', 'blockClipboard'];
    var PLUGIN_NAMES = ['undo', 'dragDrop'];
    var TOOL_NAMES = BLOCK_TOOL_NAMES.concat(INLINE_TOOL_NAMES, TUNE_TOOL_NAMES);
    var VERSION = 'cms-editorjs-org-assets-2026-06-05-paste-sanitize-warning-colors';
    var CMS_BLOCK_CLIPBOARD_PREFIX = 'CMS_EDITORJS_BLOCKS_V1:';
    // Erlaubte Link-Beziehungen: gleiche Liste wie LinkRelPolicy::ALLOWED_REL (PHP); ein Test vergleicht beide.
    var CMS_ALLOWED_REL = ['nofollow', 'sponsored', 'ugc', 'noopener', 'noreferrer', 'external', 'author', 'bookmark', 'license', 'tag'];
    // Linkbeziehung für Blöcke mit eigener URL (Button, Link-Karte; data.rel, L-07): nur die SEO-Werte.
    var BLOCK_REL_TOKENS = ['nofollow', 'sponsored', 'ugc'];
    var BLOCK_REL_LABELS = { nofollow: 'nofollow (nicht folgen)', sponsored: 'sponsored (bezahlt, Werbung)', ugc: 'ugc (Nutzerinhalt)' };
    var BLOCK_REL_ICONS = {
        nofollow: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="12" cy="12" r="8" stroke="currentColor" stroke-width="2"/><path d="M6.5 17.5l11-11" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        sponsored: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M12 4v16M16 8.5c0-1.5-1.8-2.5-4-2.5s-4 1-4 2.75S9.8 11.5 12 12s4 1.25 4 3-1.8 3-4 3-4-1-4-2.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        ugc: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="12" cy="8" r="3.5" stroke="currentColor" stroke-width="2"/><path d="M5 20c.8-3.6 3.6-5.5 7-5.5s6.2 1.9 7 5.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>'
    };
    var BLOCK_NEW_TAB_LABEL = 'Externe Adresse in neuem Tab öffnen';
    var BLOCK_NEW_TAB_ICON = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M13 5h6v6M19 5l-8 8M10 6H6a1 1 0 0 0-1 1v11a1 1 0 0 0 1 1h11a1 1 0 0 0 1-1v-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    // Deutsche Oberfläche für Editor.js-Core, Plugins und Block-Tunes (i18n.messages).
    var EDITOR_I18N_DE = {
        ui: {
            blockTunes: {
                toggler: {
                    'Click to tune': 'Klicken zum Anpassen',
                    'or drag to move': 'oder ziehen zum Verschieben'
                }
            },
            inlineToolbar: {
                converter: {
                    'Convert to': 'Umwandeln in'
                }
            },
            toolbar: {
                toolbox: {
                    'Add': 'Hinzufügen'
                }
            },
            popover: {
                'Filter': 'Filtern',
                'Search': 'Suchen',
                'Nothing found': 'Nichts gefunden',
                'Convert to': 'Umwandeln in'
            }
        },
        toolNames: {
            'Text': 'Text',
            'Heading': 'Überschrift',
            'List': 'Liste',
            'Unordered List': 'Aufzählung',
            'Ordered List': 'Nummerierte Liste',
            'Checklist': 'Checkliste',
            'Warning': 'Hinweis',
            'Quote': 'Zitat',
            'Code': 'Code',
            'Delimiter': 'Trennlinie',
            'Raw HTML': 'HTML',
            'Table': 'Tabelle',
            'Link': 'Link',
            'Marker': 'Markierung',
            'Bold': 'Fett',
            'Italic': 'Kursiv',
            'InlineCode': 'Inline-Code',
            'Underline': 'Unterstrichen',
            'Strikethrough': 'Durchgestrichen',
            'Image': 'Bild',
            'Attachment': 'Anhang',
            'Alert': 'Alert-Box',
            'Accordion': 'Akkordeon',
            'Embed': 'Einbettung',
            'Spoiler': 'Spoiler',
            'Color': 'Farbe',
            'Text Color': 'Textfarbe',
            'Anchor': 'Anker'
        },
        tools: {
            stub: {
                'The block can not be displayed correctly.': 'Dieser Block lässt sich hier nicht anzeigen. Er bleibt unverändert erhalten.'
            },
            link: {
                'Add a link': 'Link einfügen'
            },
            paragraph: {
                'Enter something': 'Text eingeben'
            },
            header: {
                'Heading 1': 'Überschrift 1',
                'Heading 2': 'Überschrift 2',
                'Heading 3': 'Überschrift 3',
                'Heading 4': 'Überschrift 4',
                'Heading 5': 'Überschrift 5',
                'Heading 6': 'Überschrift 6'
            },
            list: {
                'Unordered': 'Aufzählung',
                'Ordered': 'Nummeriert',
                'Checklist': 'Checkliste',
                'Counter type': 'Zählweise',
                'Start with': 'Beginnen mit',
                'Numeric': 'Zahlen',
                'Lower Roman': 'Römisch (klein)',
                'Upper Roman': 'Römisch (groß)',
                'Lower Alpha': 'Buchstaben (klein)',
                'Upper Alpha': 'Buchstaben (groß)'
            },
            image: {
                'Caption': 'Bildunterschrift',
                'Select an Image': 'Bild auswählen',
                'With border': 'Mit Rahmen',
                'Stretch image': 'Bild strecken',
                'With background': 'Mit Hintergrund',
                'With caption': 'Mit Bildunterschrift',
                'Couldn’t upload image. Please try another.': 'Das Bild konnte nicht hochgeladen werden. Bitte ein anderes versuchen.'
            },
            quote: {
                'Enter a quote': 'Zitat eingeben',
                'Enter a caption': 'Quelle eingeben',
                'Align Left': 'Linksbündig',
                'Align Center': 'Zentriert'
            },
            code: {
                'Enter a code': 'Code eingeben'
            },
            warning: {
                'Title': 'Titel',
                'Message': 'Hinweistext'
            },
            embed: {
                'Enter a caption': 'Bildunterschrift eingeben'
            },
            linkTool: {
                'Link': 'Link',
                "Couldn't fetch the link data": 'Die Link-Daten konnten nicht abgerufen werden',
                "Couldn't get this link data, try the other one": 'Für diesen Link sind keine Daten verfügbar, bitte einen anderen versuchen',
                'Wrong response format from the server': 'Unerwartetes Antwortformat vom Server'
            },
            attaches: {
                'File title': 'Dateititel',
                'Select file to upload': 'Datei zum Hochladen auswählen'
            },
            table: {
                'Heading': 'Überschrift',
                'With headings': 'Mit Kopfzeile',
                'Without headings': 'Ohne Kopfzeile',
                'Stretch': 'Volle Breite',
                'Collapse': 'Normale Breite',
                'Add column to left': 'Spalte links einfügen',
                'Add column to right': 'Spalte rechts einfügen',
                'Add row above': 'Zeile oberhalb einfügen',
                'Add row below': 'Zeile unterhalb einfügen',
                'Delete column': 'Spalte löschen',
                'Delete row': 'Zeile löschen'
            },
            accordion: {
                'Settings': 'Einstellungen',
                'Block Count': 'Anzahl Blöcke',
                'Default Expanded': 'Standardmäßig geöffnet',
                'Save': 'Übernehmen'
            },
            textVariant: {
                'Call-out': 'Hervorhebung',
                'Citation': 'Zitat',
                'Details': 'Details'
            },
            indentTune: {
                'Indent': 'Einrücken'
            }
        },
        blockTunes: {
            delete: {
                'Delete': 'Löschen',
                'Click to delete': 'Zum Löschen erneut klicken'
            },
            moveUp: {
                'Move up': 'Nach oben'
            },
            moveDown: {
                'Move down': 'Nach unten'
            },
            textVariant: {
                'Call-out': 'Hervorhebung',
                'Citation': 'Zitat',
                'Details': 'Details'
            },
            indentTune: {
                'Indent': 'Einrücken'
            }
        }
    };
    var THEME_PREVIEW_STYLE_CACHE = {};
    var TOOL_GLOBALS = {
        paragraph: ['CmsParagraphTool', 'Paragraph'],
        header: ['CmsHeaderTool', 'Header'],
        list: ['EditorjsList', 'List', 'CmsListTool'],
        image: ['CmsImageTool', 'ImageTool'],
        quote: ['CmsQuoteTool', 'Quote'],
        code: ['CmsCodeTool', 'CodeTool'],
        table: ['Table'],
        delimiter: ['CmsDelimiterTool', 'Delimiter'],
        spacer: ['CmsSpacerTool'],
        embed: ['Embed'],
        linkTool: ['LinkTool'],
        attaches: ['AttachesTool'],
        warning: ['CmsWarningTool', 'Warning'],
        alert: ['Alert'],
        raw: ['RawTool'],
        accordion: ['Accordion', 'AccordionBlock'],
        imageGallery: ['CmsImageGalleryTool'],
        mediaText: ['CmsMediaTextTool'],
        button: ['CmsButtonTool'],
        carousel: ['CmsCarouselTool'],
        inlineCode: ['InlineCode'],
        underline: ['Underline'],
        strikethrough: ['Strikethrough'],
        cmsLink: ['CmsLinkInlineTool'],
        marker: ['CmsMarkerTool', 'Marker'],
        spoiler: ['TgSpoilerEditorJS', 'Spoiler'],
        textColor: ['ColorPlugin'],
        anchor: ['Anchor'],
        alignmentTune: ['AlignmentBlockTune'],
        indentTune: ['IndentPlugin'],
        textVariant: ['TextVariantTune'],
        blockClipboard: ['CmsBlockClipboardTune']
    };
    var PLUGIN_GLOBALS = {
        undo: ['Undo'],
        dragDrop: ['DragDrop']
    };
    var TOOL_ALIASES = {
        checklist: 'list',
        link: 'linkTool',
        gallery: 'imageGallery',
        image_gallery: 'imageGallery',
        imageGallery: 'imageGallery',
        media_text: 'mediaText',
        mediatext: 'mediaText',
        callout: 'warning',
        space: 'spacer',
        details: 'accordion'
    };

    /**
     * Debug-Schalter: `data-cms-debug` am <body> (bzw. <html>) setzen Admin- und Mitgliederbereich nur bei CMS_DEBUG.
     * Ohne ihn schreibt der Editor keine Status-Meldungen (info/log) in die Konsole; Warnungen und Fehler bleiben (AJS-10).
     */
    function isDebugEnabled() {
        var body = document.body;
        var root = document.documentElement;

        return !!((body && body.hasAttribute('data-cms-debug')) || (root && root.hasAttribute('data-cms-debug')));
    }

    function logInfo(message, payload) {
        if (!isDebugEnabled()) {
            return;
        }
        if (typeof console !== 'undefined' && typeof console.info === 'function') {
            console.info('[EditorJS][CMS] ' + message, payload || null);
        }
    }

    function logWarn(message, payload) {
        if (typeof console !== 'undefined' && typeof console.warn === 'function') {
            console.warn('[EditorJS][CMS] ' + message, payload || null);
        }
    }

    var inertHtmlDocument = null;

    /**
     * Leerer Container in einem eigenen HTML-Dokument ohne Browsing-Kontext: Fremd-HTML (Zwischenablage, Altbestand) wird dort
     * geparst wie in einem `<div>` der Seite, aber Bilder laden nicht und Event-Handler wie `<img onerror>` laufen nicht – auch
     * ohne Trusted Types/CSP (Audit 4.2 AP-15, CodeQL js/xss in stripTags() und htmlToBlocks()).
     */
    function createInertContainer() {
        if (!inertHtmlDocument && document.implementation && typeof document.implementation.createHTMLDocument === 'function') {
            inertHtmlDocument = document.implementation.createHTMLDocument('');
        }

        return (inertHtmlDocument || document).createElement('div');
    }

    function stripTags(value) {
        var element = createInertContainer();
        element.innerHTML = String(value || '').replace(/<br\s*\/?>/gi, '\n');
        return (element.textContent || '').trim();
    }

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function normalizeCmsClipboardBlock(block) {
        var source = readBlock(block && typeof block === 'object' ? (block.type || !block.tool ? block : Object.assign({}, block, { type: block.tool })) : {});
        var type = String(source.type || '');

        type = TOOL_ALIASES[type] || type;
        // Unbekannte Blöcke bleiben dabei (4.5.0); sonst fehlten sie nach dem Einfügen ohne Hinweis.
        if (BLOCK_TOOL_NAMES.indexOf(type) === -1 && !isUnknownBlock(source)) {
            return null;
        }

        return {
            type: type,
            data: source.data && typeof source.data === 'object' ? source.data : {},
            tunes: source.tunes && typeof source.tunes === 'object' ? source.tunes : {}
        };
    }

    function createCmsBlockClipboardText(blocks) {
        var normalizedBlocks = (Array.isArray(blocks) ? blocks : [])
            .map(normalizeCmsClipboardBlock)
            .filter(Boolean);

        if (normalizedBlocks.length === 0) {
            return '';
        }

        return CMS_BLOCK_CLIPBOARD_PREFIX + JSON.stringify({
            format: '365cms-editorjs-blocks',
            version: 1,
            blocks: normalizedBlocks
        });
    }

    /**
     * Blöcke aus der Zwischenablage. Einen Block, dessen Plugin fehlt, nimmt das Speichern nur an, wenn der Inhalt ihn kennt; `missing` zählt die
     * übrigen (4.5.0), auch die in Spalten und Akkordeons (4.5.1). Von ihnen bleibt der Text als Absatz, und ohne Text bleibt nichts. Arten,
     * die der Editor nur nicht bearbeiten kann, etwa Spalten, nimmt das Speichern an; angemeldete nennt `editor.cmsAcceptedTypes`.
     *
     * @param {Object} editor Editor, in den eingefügt wird
     */
    function parseCmsBlockClipboardText(value, editor) {
        var text = String(value || '').trim();
        var result = { blocks: [], missing: 0 };
        var accepts;
        var payload;

        if (text.indexOf(CMS_BLOCK_CLIPBOARD_PREFIX) !== 0 || text.length > 2 * 1024 * 1024) {
            return result;
        }

        try {
            payload = JSON.parse(text.slice(CMS_BLOCK_CLIPBOARD_PREFIX.length));
        } catch (_error) {
            return result;
        }

        if (!payload || payload.format !== '365cms-editorjs-blocks' || payload.version !== 1 || !Array.isArray(payload.blocks)) {
            return result;
        }

        accepts = function (block) {
            return (!!editor && editor.cmsAcceptsUnknownBlocks === true) || (isKeptBlock(block) && !!editor && editor.cmsKeepsUnknownBlocks === true)
                || isSavedType(block.type, editor && editor.cmsAcceptedTypes);
        };
        payload.blocks.slice(0, 100).map(normalizeCmsClipboardBlock).filter(Boolean).forEach(function (block) {
            var inside = acceptedInside(block, accepts);

            result.missing += inside.missing;
            block = mapInnerBlocks(inside.block, withoutBlockIds);
            if (isUnknownBlock(block) && accepts(block)) {
                result.blocks.push(block);
                return;
            }
            if (!isUnknownBlock(block)) {
                result.blocks.push(normalizeBlock(block));
                return;
            }
            result.missing += 1;
            block = normalizeBlock(block);
            if (block.data.text !== '') {
                result.blocks.push(block);
            }
        });

        return result;
    }

    function fallbackCopyText(text) {
        var textarea = document.createElement('textarea');
        var copied = false;

        textarea.value = text;
        textarea.setAttribute('readonly', 'readonly');
        textarea.style.position = 'fixed';
        textarea.style.left = '-9999px';
        textarea.style.top = '0';
        document.body.appendChild(textarea);
        textarea.select();
        try {
            copied = document.execCommand('copy');
        } catch (_error) {
            copied = false;
        }
        textarea.remove();

        return copied;
    }

    function writeCmsBlocksToClipboard(blocks) {
        var text = createCmsBlockClipboardText(blocks);

        if (text === '') {
            return Promise.reject(new Error('Der Block konnte nicht serialisiert werden.'));
        }

        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            return navigator.clipboard.writeText(text).then(function () {
                return true;
            }).catch(function () {
                return fallbackCopyText(text);
            });
        }

        return Promise.resolve(fallbackCopyText(text));
    }

    function showCmsEditorNotice(api, message, type) {
        try {
            if (api && api.notifier && typeof api.notifier.show === 'function') {
                api.notifier.show({ message: message, style: type === 'error' ? 'error' : 'success' });
                return;
            }
        } catch (_error) {
            // Console fallback below.
        }

        if (type === 'error') {
            logWarn(message);
        } else {
            logInfo(message);
        }
    }

    function sanitizeEditableUrl(value) {
        var url = String(value || '').replace(/\t/g, '').trim();
        var parser;

        if (url === '' || /[\u0000\r\n<>"']/.test(url)) {
            return '';
        }

        // „/\host“ und „\\host“ öffnen Browser wie „//host“ (protokollrelativ, fremder Host); gespeichert wird die
        // Adresse so, wie der Browser sie auflöst und LinkRelPolicy::isExternal() sie wertet (Audit 4.3.6, AJS-09).
        url = url.replace(/^[\/\\]{2,}/, '//');

        if (/^(?:\/|\.\/|\.\.\/|#|\?)/.test(url)) {
            return url;
        }

        try {
            parser = new URL(url, window.location.origin);
        } catch (_error) {
            return '';
        }

        return /^(https?:|mailto:|tel:)$/i.test(parser.protocol) ? url : '';
    }

    function sanitizeImageSourceUrl(value) {
        var url = sanitizeEditableUrl(value);

        return /^https?:\/\//i.test(url) ? url : '';
    }

    function sanitizeEditableColor(value) {
        var color = String(value || '').trim();

        if (/^#[0-9a-f]{3,8}$/i.test(color)) {
            return color;
        }

        if (/^rgba?\(\s*(?:\d{1,3}\s*,\s*){2}\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)$/i.test(color)) {
            return color;
        }

        if (/^var\(--[a-z0-9_-]+\)$/i.test(color)) {
            return color;
        }

        return '';
    }

    function sanitizeEditableColorStyle(value) {
        var declarations = [];

        String(value || '').split(';').forEach(function (declaration) {
            var separatorIndex = declaration.indexOf(':');
            var property;
            var color;

            if (separatorIndex <= 0) {
                return;
            }

            property = declaration.slice(0, separatorIndex).trim().toLowerCase();
            if (['color', 'background-color'].indexOf(property) === -1) {
                return;
            }

            color = sanitizeEditableColor(declaration.slice(separatorIndex + 1));
            if (color !== '') {
                declarations.push(property + ': ' + color);
            }
        });

        return declarations.join('; ');
    }

    function sanitizeEditableNode(node, allowBlocks) {
        var allowedTags = {
            a: true,
            b: true,
            strong: true,
            i: true,
            em: true,
            u: true,
            s: true,
            strike: true,
            del: true,
            code: true,
            mark: true,
            font: true,
            sub: true,
            sup: true,
            br: true,
            span: true
        };
        var blockedTags = {
            script: true,
            style: true,
            object: true,
            embed: true,
            iframe: true,
            form: true,
            input: true,
            button: true,
            textarea: true,
            select: true,
            svg: true,
            math: true,
            link: true,
            meta: true
        };
        if (allowBlocks) {
            ['p', 'ul', 'ol', 'li', 'blockquote'].forEach(function (tagName) {
                allowedTags[tagName] = true;
            });
        }

        var children = Array.prototype.slice.call(node.childNodes || []);

        children.forEach(function (child) {
            var tagName;
            var href;
            var title;
            var className;
            var originalAttributes = {};

            if (child.nodeType !== 1) {
                return;
            }

            tagName = String(child.tagName || '').toLowerCase();
            sanitizeEditableNode(child, allowBlocks);

            if (blockedTags[tagName]) {
                child.parentNode.removeChild(child);
                return;
            }

            if (!allowedTags[tagName]) {
                while (child.firstChild) {
                    child.parentNode.insertBefore(child.firstChild, child);
                }
                child.parentNode.removeChild(child);
                return;
            }

            Array.prototype.slice.call(child.attributes || []).forEach(function (attribute) {
                originalAttributes[String(attribute.name || '').toLowerCase()] = String(attribute.value || '');
                child.removeAttribute(attribute.name);
            });

            if (tagName === 'a') {
                href = sanitizeEditableUrl(originalAttributes.href || '');
                var target = String(originalAttributes.target || '').trim().toLowerCase();
                var rel = String(originalAttributes.rel || '').trim().toLowerCase();
                var relTokens = [];
                if (href === '') {
                    while (child.firstChild) {
                        child.parentNode.insertBefore(child.firstChild, child);
                    }
                    child.parentNode.removeChild(child);
                    return;
                }

                child.setAttribute('href', href);
                title = String(originalAttributes.title || '').trim();
                if (title !== '') {
                    child.setAttribute('title', title.slice(0, 160));
                }

                if (['_blank', '_self'].indexOf(target) === -1) {
                    target = '';
                }
                if (/^https?:\/\//i.test(href) && target === '') {
                    target = '_blank';
                }
                if (target !== '') {
                    child.setAttribute('target', target);
                }

                rel.split(/\s+/).forEach(function (token) {
                    if (CMS_ALLOWED_REL.indexOf(token) !== -1 && relTokens.indexOf(token) === -1) {
                        relTokens.push(token);
                    }
                });
                if (target === '_blank') {
                    if (relTokens.indexOf('noopener') === -1) {
                        relTokens.push('noopener');
                    }
                    if (relTokens.indexOf('noreferrer') === -1) {
                        relTokens.push('noreferrer');
                    }
                }
                if (relTokens.length > 0) {
                    child.setAttribute('rel', relTokens.join(' '));
                }
            }

            if (tagName === 's' || tagName === 'strike' || tagName === 'del') {
                className = String(originalAttributes.class || '');
                if (/\bcdx-strikethroughs?\b/.test(className) || /\bcdx-strikethrough\b/.test(className)) {
                    child.setAttribute('class', 'cdx-strikethrough');
                }
            }

            if (tagName === 'span') {
                className = String(originalAttributes.class || '');
                if (/\btg-spoiler\b/.test(className)) {
                    child.setAttribute('class', 'tg-spoiler');
                }

                var style = sanitizeEditableColorStyle(originalAttributes.style || '');
                if (style !== '') {
                    // CSSOM statt setAttribute('style'): Letzteres blockiert die CSP (style-src-attr).
                    child.style.cssText = style;
                }
            }

            if (tagName === 'font') {
                var color = sanitizeEditableColor(originalAttributes.color || originalAttributes.style || '');
                if (color !== '') {
                    child.setAttribute('color', color);
                }
            }

            if (tagName === 'code') {
                className = String(originalAttributes.class || '');
                if (/\blanguage-[a-z0-9_+\-#]+\b/i.test(className)) {
                    child.setAttribute('class', className.match(/\blanguage-[a-z0-9_+\-#]+\b/i)[0].toLowerCase());
                }
            }
        });
    }

    function sanitizeEditableHtml(html, allowBlocks) {
        var template = document.createElement('template');

        template.innerHTML = String(html || '');
        sanitizeEditableNode(template.content, !!allowBlocks);

        return template.innerHTML;
    }

    function getMediaTextSanitizeConfig() {
        var config = getInlineSanitizeConfig();

        config.p = true;
        config.ul = {};
        config.ol = {};
        config.li = true;
        config.blockquote = true;

        return config;
    }

    /**
     * Editor.js-Regel (html-janitor) für <a> beim save(): `href` nur mit erlaubtem Schema, `target` nur `_blank`/`_self`,
     * `rel` nur mit Werten aus CMS_ALLOWED_REL (fremde Werte werden entfernt, ein leeres Ergebnis entfernt das Attribut).
     * Verbindlich bleibt der Server-Sanitizer (EditorJsHtmlSanitizer, LinkRelPolicy).
     */
    function getLinkSanitizeRule() {
        return {
            href: function (value) {
                return sanitizeEditableUrl(value) !== '';
            },
            title: true,
            target: function (value) {
                return value === '_blank' || value === '_self';
            },
            rel: function (value, node) {
                var tokens = [];

                String(value || '').toLowerCase().split(/\s+/).forEach(function (token) {
                    if (CMS_ALLOWED_REL.indexOf(token) !== -1 && tokens.indexOf(token) === -1) {
                        tokens.push(token);
                    }
                });
                if (tokens.length === 0) {
                    return false;
                }
                if (tokens.join(' ') !== value && node && typeof node.setAttribute === 'function') {
                    node.setAttribute('rel', tokens.join(' '));
                }

                return true;
            }
        };
    }

    function getInlineSanitizeConfig() {
        return {
            a: getLinkSanitizeRule(),
            b: {},
            strong: {},
            i: {},
            em: {},
            u: {},
            s: {
                class: true
            },
            strike: {
                class: true
            },
            del: {
                class: true
            },
            code: {
                class: true
            },
            mark: {},
            font: {
                color: true
            },
            sub: {},
            sup: {},
            br: true,
            span: function (element) {
                var className = String(element && element.getAttribute ? element.getAttribute('class') || '' : '');
                var style = String(element && element.getAttribute ? element.getAttribute('style') || '' : '');

                if (/\btg-spoiler\b/.test(className)) {
                    return { class: true };
                }

                return sanitizeEditableColorStyle(style) !== '' ? { style: true } : {};
            }
        };
    }

    function isImageUrlCandidate(value) {
        var url = String(value || '').trim();

        if (url === '' || /\s/.test(url) || sanitizeEditableUrl(url) === '') {
            return false;
        }

        return /^(?:https?:\/\/|\/|\.\/|\.\.\/)/i.test(url)
            && (/\.(?:jpe?g|png|gif|webp|bmp|ico)(?:[?#].*)?$/i.test(url) || /^\/media-file\?/i.test(url));
    }

    function validateEditorImageFile(file) {
        var maxSize = 25 * 1024 * 1024;
        var mimeType = file ? String(file.type || '') : '';
        var fileName = file ? String(file.name || '') : '';
        var hasAllowedMime = /^image\/(?:jpeg|jpg|png|gif|webp|bmp|x-icon|vnd\.microsoft\.icon)$/i.test(mimeType);
        var hasAllowedExtension = /\.(?:jpe?g|png|gif|webp|bmp|ico)$/i.test(fileName);

        if (!file) {
            return 'Keine Datei ausgewählt.';
        }

        if (!hasAllowedMime && !hasAllowedExtension) {
            return 'Nur Bilddateien sind erlaubt.';
        }

        if (Number(file.size || 0) > maxSize) {
            return 'Bild ist zu groß. Maximal erlaubt sind 25 MB.';
        }

        return '';
    }

    function dataImageUrlToFile(value, fallbackName) {
        var dataUrl = String(value || '').trim();
        var match = dataUrl.match(/^data:(image\/(?:jpeg|jpg|png|gif|webp|bmp|x-icon|vnd\.microsoft\.icon));base64,([a-z0-9+/=\s]+)$/i);
        var mimeType;
        var extension;
        var binary;
        var bytes;
        var index;

        if (!match || typeof window.atob !== 'function' || typeof window.File !== 'function') {
            return null;
        }

        mimeType = match[1].toLowerCase() === 'image/jpg' ? 'image/jpeg' : match[1].toLowerCase();
        extension = {
            'image/jpeg': 'jpg',
            'image/png': 'png',
            'image/gif': 'gif',
            'image/webp': 'webp',
            'image/bmp': 'bmp',
            'image/x-icon': 'ico',
            'image/vnd.microsoft.icon': 'ico'
        }[mimeType] || 'png';

        try {
            binary = window.atob(match[2].replace(/\s+/g, ''));
        } catch (_error) {
            return null;
        }

        if (binary.length > 25 * 1024 * 1024) {
            return null;
        }

        bytes = new Uint8Array(binary.length);
        for (index = 0; index < binary.length; index++) {
            bytes[index] = binary.charCodeAt(index);
        }

        return new File([bytes], (fallbackName || 'clipboard-image') + '.' + extension, { type: mimeType });
    }

    function sanitizePreviewFontStack(value) {
        var stack = String(value || '').trim();

        return /^[a-z0-9\s'",.\-]+$/i.test(stack) ? stack : '';
    }

    function sanitizePreviewFontSize(value, fallback) {
        var size = parseFloat(String(value || '').replace('px', ''));

        if (!isFinite(size)) {
            return fallback;
        }

        return Math.max(12, Math.min(24, size)) + 'px';
    }

    function sanitizePreviewLineHeight(value, fallback) {
        var lineHeight = parseFloat(String(value || ''));

        if (!isFinite(lineHeight)) {
            return fallback;
        }

        return String(Math.max(1.1, Math.min(2.2, lineHeight)));
    }

    function sanitizePreviewCssValue(value, fallback) {
        var cssValue = String(value || '').trim();

        if (cssValue === '' || cssValue.length > 240 || /[;{}<>]/.test(cssValue) || /(?:expression|javascript:|url\s*\()/i.test(cssValue)) {
            return fallback || '';
        }

        return cssValue;
    }

    function parseCssDeclarations(block) {
        var declarations = {};

        String(block || '').split(';').forEach(function (part) {
            var separatorIndex = part.indexOf(':');
            var property;
            var value;

            if (separatorIndex <= 0) {
                return;
            }

            property = part.slice(0, separatorIndex).trim().toLowerCase();
            value = sanitizePreviewCssValue(part.slice(separatorIndex + 1).trim(), '');
            if (property !== '' && value !== '') {
                declarations[property] = value;
            }
        });

        return declarations;
    }

    /**
     * Gilt der Selektor im Inhaltsbereich? Nur das nackte Element (`h2`) oder ein Vorfahr aus dem Inhalt zählt. Regeln für Kopf-,
     * Fuß- und Seitenleiste (`.ft-col h2`) bestimmten sonst die Schriftgröße der Überschriften im Editor.
     */
    function selectorTargetsContent(selector, candidate) {
        var prefix;

        if (selector === candidate) {
            return true;
        }
        if (!selector.endsWith(' ' + candidate)) {
            return false;
        }
        prefix = selector.slice(0, -candidate.length).trim();

        return prefix === 'body' || prefix === 'html'
            || /(?:^|[\s>])(?:article|\.(?:post-body|post-content|entry-content|page-content|cms-content))(?![\w-])[^\s>]*(?:\s*>)?$/.test(prefix);
    }

    function selectorMatchesAny(selectorText, candidates) {
        var selectors = String(selectorText || '').split(',').map(function (selector) {
            return selector.trim().toLowerCase();
        }).filter(Boolean);

        return selectors.some(function (selector) {
            return candidates.some(function (candidate) {
                return selectorTargetsContent(selector, String(candidate || '').toLowerCase());
            });
        });
    }

    function collectCssDeclarations(css, candidates) {
        var cleanedCss = String(css || '').replace(/\/\*[\s\S]*?\*\//g, '');
        var declarations = {};
        var rulePattern = /([^{}]+)\{([^{}]*)\}/g;
        var match;

        while ((match = rulePattern.exec(cleanedCss)) !== null) {
            if (selectorMatchesAny(match[1], candidates)) {
                declarations = Object.assign(declarations, parseCssDeclarations(match[2]));
            }
        }

        return declarations;
    }

    function applyDeclarationValue(holder, declarations, propertyName, variableName) {
        var value = declarations[propertyName];

        if (holder && value) {
            holder.style.setProperty(variableName, value);
        }
    }

    function applyThemePreviewCss(holder, css) {
        var rootDeclarations = collectCssDeclarations(css, [':root']);
        var contentDeclarations = collectCssDeclarations(css, ['body', '.post-body', '.entry-content', '.post-content', '.page-content', '.cms-content', 'article']);
        var headingDeclarations = collectCssDeclarations(css, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']);
        var h2Declarations = collectCssDeclarations(css, ['h2']);
        var h3Declarations = collectCssDeclarations(css, ['h3']);
        var h4Declarations = collectCssDeclarations(css, ['h4']);

        if (!holder || !holder.style) {
            return;
        }

        Object.keys(rootDeclarations).forEach(function (propertyName) {
            if (propertyName.indexOf('--') === 0) {
                holder.style.setProperty(propertyName, rootDeclarations[propertyName]);
            }
        });

        applyDeclarationValue(holder, contentDeclarations, 'font-family', '--cms-editor-preview-body-font');
        applyDeclarationValue(holder, contentDeclarations, 'font-size', '--cms-editor-preview-font-size');
        applyDeclarationValue(holder, contentDeclarations, 'line-height', '--cms-editor-preview-line-height');
        applyDeclarationValue(holder, headingDeclarations, 'font-family', '--cms-editor-preview-heading-font');
        applyDeclarationValue(holder, headingDeclarations, 'font-weight', '--cms-editor-preview-heading-weight');
        applyDeclarationValue(holder, h2Declarations, 'font-size', '--cms-editor-preview-h2-size');
        applyDeclarationValue(holder, h3Declarations, 'font-size', '--cms-editor-preview-h3-size');
        applyDeclarationValue(holder, h4Declarations, 'font-size', '--cms-editor-preview-h4-size');
    }

    function loadEditorThemePreviewStyles(holder, typography) {
        var settings = typography && typeof typography === 'object' ? typography : {};
        var stylesheetUrl = sanitizePreviewCssValue(settings.themeStylesheetUrl || settings.stylesheetUrl || '', '');

        if (!holder || stylesheetUrl === '' || typeof fetch !== 'function') {
            return;
        }

        if (THEME_PREVIEW_STYLE_CACHE[stylesheetUrl]) {
            THEME_PREVIEW_STYLE_CACHE[stylesheetUrl].then(function (css) {
                applyThemePreviewCss(holder, css);
            }).catch(function (error) {
                logWarn('Theme preview stylesheet could not be applied.', error);
            });
            return;
        }

        THEME_PREVIEW_STYLE_CACHE[stylesheetUrl] = fetch(stylesheetUrl, { credentials: 'same-origin' }).then(function (response) {
            if (!response.ok) {
                throw new Error('Theme stylesheet HTTP ' + response.status);
            }

            return response.text();
        });

        THEME_PREVIEW_STYLE_CACHE[stylesheetUrl].then(function (css) {
            applyThemePreviewCss(holder, css);
        }).catch(function (error) {
            logWarn('Theme preview stylesheet could not be loaded.', error);
        });
    }

    function applyEditorPreviewTypography(holder, typography) {
        var settings = typography && typeof typography === 'object' ? typography : {};
        var bodyFont = sanitizePreviewFontStack(settings.bodyFontStack || settings.bodyFont || '');
        var headingFont = sanitizePreviewFontStack(settings.headingFontStack || settings.headingFont || bodyFont);
        var fontSize = sanitizePreviewFontSize(settings.fontSize || settings.fontSizeBase, '16px');
        var lineHeight = sanitizePreviewLineHeight(settings.lineHeight, '1.65');

        if (!holder || !holder.style) {
            return;
        }

        holder.classList.add('cms-editor-theme-preview');
        if (bodyFont !== '') {
            holder.style.setProperty('--cms-editor-preview-body-font', bodyFont);
        }
        if (headingFont !== '') {
            holder.style.setProperty('--cms-editor-preview-heading-font', headingFont);
        }
        holder.style.setProperty('--cms-editor-preview-font-size', fontSize);
        holder.style.setProperty('--cms-editor-preview-line-height', lineHeight);
        if (settings.activeThemeSlug) {
            holder.dataset.cmsActiveTheme = String(settings.activeThemeSlug).replace(/[^a-z0-9_-]/gi, '').slice(0, 80);
        }
        loadEditorThemePreviewStyles(holder, settings);
    }

    function autoresizeTextarea(textarea, minRows) {
        var lineHeight;

        if (!textarea) {
            return;
        }

        textarea.rows = Math.max(1, minRows || 1);

        function resize() {
            textarea.style.height = 'auto';
            lineHeight = parseFloat(window.getComputedStyle(textarea).lineHeight || '20') || 20;
            textarea.style.height = Math.max(textarea.scrollHeight, lineHeight * Math.max(1, minRows || 1) + 18) + 'px';
        }

        textarea.addEventListener('input', resize);
        window.setTimeout(resize, 0);
    }

    // Zusatzangaben unbekannter Blöcke: Editor.js gibt im Platzhalter nur Kennung, Art und Daten zurück. Zwei Blöcke können dieselben Daten
    // haben, deshalb zählt zuerst die Kennung; ohne eine bekannte gilt, was zuletzt zu Art und Daten stand.
    var keptBlockTunes = { byId: {}, byData: {} };

    function unknownBlockKey(block) {
        return JSON.stringify([block.type, block.data]);
    }

    function isValidBlockId(id) {
        return typeof id === 'string' && BLOCK_ID_PATTERN.test(id);
    }

    /**
     * Kennung für einen gespeicherten Block ohne eigene (4.5.1). Sie folgt aus Art und Daten, damit jedes Öffnen desselben Textes dieselbe
     * ergibt: Was jemand an einen Block hängt, bevor der Text das nächste Mal gespeichert wird, findet ihn danach wieder. `seed` trennt die
     * Editoren einer Seite, damit derselbe Text in zwei Sprachen verschiedene Kennungen hat.
     */
    function derivedBlockId(block, taken, seed) {
        var text = JSON.stringify([seed || '', block.type, block.data]);
        var id;
        var number = 0;

        do {
            id = 'b' + textChecksum(text + '|' + number) + textChecksum(number + '|' + text);
            number += 1;
        } while (taken[id]);

        return id;
    }

    /** Prüfsumme aus sieben Zeichen (FNV-1a, 32 Bit). */
    function textChecksum(text) {
        var hash = 0x811c9dc5;
        var index;

        for (index = 0; index < text.length; index += 1) {
            hash = Math.imul(hash ^ text.charCodeAt(index), 0x01000193) >>> 0;
        }

        return ('000000' + hash.toString(36)).slice(-7);
    }

    /** Geladene Blöcke mit gültigen Kennungen, jede nur einmal (4.5.1); der erste Block behält seine. */
    function withBlockIds(blocks, seed) {
        var taken = Object.create(null);
        var seen = Object.create(null);

        blocks.forEach(function (block) {
            if (block && isValidBlockId(block.id)) {
                taken[block.id] = true;
            }
        });

        return blocks.map(function (block) {
            var id;

            if (!block || typeof block !== 'object') {
                return block;
            }
            id = isValidBlockId(block.id) && !seen[block.id] ? block.id : derivedBlockId(block, taken, seed);
            seen[id] = true;
            taken[id] = true;

            return Object.assign({}, block, { id: id });
        });
    }

    /** Kopie ohne Kennungen: Der Editor vergibt neue, damit nichts, was zum Original gehört, auch an der Kopie hängt (4.5.1). */
    function withoutBlockIds(blocks) {
        return (Array.isArray(blocks) ? blocks : []).map(function (block) {
            var copy;

            if (!block || typeof block !== 'object') {
                return block;
            }
            copy = mapInnerBlocks(Object.assign({}, block), withoutBlockIds);
            delete copy.id;

            return copy;
        });
    }

    /**
     * Blockliste in Spalten und Akkordeons ersetzen: dort, wo Website und Speichern wirklich Blöcke lesen. `change` bekommt jede Liste.
     */
    function mapInnerBlocks(block, change) {
        var data = block && block.data && typeof block.data === 'object' ? block.data : {};
        var type = block ? block.type : '';
        var inner = function (value) {
            if (Array.isArray(value)) {
                return change(value);
            }

            return value && Array.isArray(value.blocks) ? Object.assign({}, value, { blocks: change(value.blocks) }) : value;
        };

        if (type === 'columns' && Array.isArray(data.cols)) {
            return Object.assign({}, block, { data: Object.assign({}, data, { cols: data.cols.map(inner) }) });
        }
        if (type === 'accordion' && (Array.isArray(data.blocks) || (data.content && typeof data.content === 'object'))) {
            data = Object.assign({}, data);
            ['content', 'blocks'].forEach(function (key) {
                if (data[key] && typeof data[key] === 'object') {
                    data[key] = inner(data[key]);
                }
            });

            return Object.assign({}, block, { data: data });
        }

        return block;
    }

    /** Nimmt das Speichern diese Art an, obwohl der Editor kein Werkzeug dafür hat? */
    function isSavedType(type, acceptedTypes) {
        return SAVED_TYPES_WITHOUT_TOOL.indexOf(type) !== -1 || (Array.isArray(acceptedTypes) && acceptedTypes.indexOf(type) !== -1);
    }

    /**
     * Blöcke in Spalten und Akkordeons, die das Speichern entfernte, durch ihren Text ersetzen; ohne Text entfallen sie. `missing` zählt sie (4.5.1).
     *
     * @param {function(Object): boolean} accepts nimmt das Speichern diesen unbekannten Block an?
     */
    function acceptedInside(block, accepts) {
        var missing = 0;
        var change = function (blocks) {
            return blocks.reduce(function (kept, entry) {
                var read = readBlock(entry);
                var inside;
                var text;

                if (!read || typeof read !== 'object') {
                    return kept;
                }
                inside = acceptedInside(read, accepts);
                missing += inside.missing;
                if (!isUnknownBlock(read) || accepts(inside.block)) {
                    // Unverändert, wenn darin nichts fehlt: Sonst gälte schon das Öffnen als Änderung.
                    return kept.concat([inside.missing > 0 ? inside.block : entry]);
                }
                missing += 1;
                text = normalizeBlock(inside.block);

                return text.data.text === '' ? kept : kept.concat([text]);
            }, []);
        };
        var changed = mapInnerBlocks(block, change);

        return { block: missing > 0 ? changed : block, missing: missing };
    }

    function newBlockId() {
        var id = '';

        while (id.length < 10) {
            id += Math.random().toString(36).slice(2);
        }

        return id.slice(0, 10);
    }

    /**
     * Block, den kein Werkzeug kennt, etwa der eines abgeschalteten Plugins: Editor.js zeigt einen Platzhalter und gibt ihn unverändert zurück (4.5.0).
     *
     * @param {boolean} [loading] Der Block kommt aus dem gespeicherten Inhalt: Fehlen Zusatzangaben, hat er keine.
     */
    function keepUnknownBlock(block, loading) {
        var kept = Object.assign({}, block);
        var key = unknownBlockKey(block);
        var tunes = block.tunes && typeof block.tunes === 'object' ? block.tunes : null;
        var idKey;

        if (loading === true && !kept.id) {
            kept.id = newBlockId();
        }
        idKey = kept.id ? kept.id + key : '';
        if (tunes || loading === true) {
            keptBlockTunes.byData[key] = tunes;
            if (idKey !== '') {
                keptBlockTunes.byId[idKey] = tunes;
            }

            return kept;
        }
        tunes = Object.prototype.hasOwnProperty.call(keptBlockTunes.byId, idKey) ? keptBlockTunes.byId[idKey] : keptBlockTunes.byData[key];
        if (tunes) {
            kept.tunes = tunes;
        }

        return kept;
    }

    /** Kennt die Seite den unbekannten Block aus dem gespeicherten Inhalt? */
    function isKeptBlock(block) {
        return isUnknownBlock(block) && Object.prototype.hasOwnProperty.call(keptBlockTunes.byData, unknownBlockKey(block));
    }

    /** Ergebnis von `block.save()` als Block; der Platzhalter eines unbekannten Blocks gibt den Block selbst zurück. */
    function savedBlock(block) {
        return Promise.resolve(block.save()).then(function (saved) {
            var result = saved && typeof saved === 'object' ? saved : {};

            result.type = result.type || result.tool || block.name || '';

            return result.type === 'stub' && isUnknownBlock(result.data) ? keepUnknownBlock(result.data) : result;
        });
    }

    /** Block, wie `blocks.insert()` ihn annimmt: ein unbekannter als Platzhalter unter neuer Kennung, seine Zusatzangaben merkt sich die Seite. */
    function insertableBlock(block) {
        var kept;

        if (!isUnknownBlock(block)) {
            return block;
        }
        kept = keepUnknownBlock({ id: newBlockId(), type: block.type, data: block.data, tunes: block.tunes || {} });

        // Platzhalter und Block tragen dieselbe Kennung, damit sie schon vor dem Speichern gilt (4.5.1).
        return { id: kept.id, type: 'stub', data: { title: kept.type, savedData: { id: kept.id, type: kept.type, data: kept.data } } };
    }

    /**
     * Gespeicherter Block in der Schreibweise des Editors (4.5.0), nach denselben Regeln wie die Ausgabe der Website: Die Art darf in `name`
     * stehen, und fehlt sie, folgt sie aus den Daten. Sonst verlöre das Bearbeiten Blöcke, die die Website zeigt.
     */
    function readBlock(block) {
        var type;
        var data;
        var read;

        if (typeof block === 'string') {
            return { type: 'paragraph', data: { text: block } };
        }
        if (!block || typeof block !== 'object') {
            return block;
        }
        type = block.type === undefined || block.type === null ? block.name : block.type;
        type = typeof type === 'string' || typeof type === 'number' ? String(type).trim() : '';
        data = typeof block.data === 'string' ? { text: block.data } : (block.data && typeof block.data === 'object' ? block.data : {});
        if (type === '') {
            type = [['file', 'image'], ['url', 'image'], ['html', 'raw'], ['items', 'list'], ['text', 'paragraph'], ['content', 'paragraph']].reduce(function (found, rule) {
                return found || (data[rule[0]] !== undefined && data[rule[0]] !== null ? rule[1] : '');
            }, '');
        }
        read = Object.assign({}, block, { type: type, data: data });
        delete read.name;

        return read;
    }

    function isUnknownBlock(block) {
        return !!block && typeof block.type === 'string' && block.type.trim() !== '' && !!block.data && typeof block.data === 'object'
            && BLOCK_TOOL_NAMES.indexOf(TOOL_ALIASES[block.type] || block.type) === -1;
    }

    function normalizeBlock(block) {
        var type = block && typeof block.type === 'string' ? block.type : 'paragraph';
        var data = block && block.data && typeof block.data === 'object' ? block.data : {};
        var normalizedBlock;

        type = TOOL_ALIASES[type] || type;

        if (block && block.type === 'checklist') {
            normalizedBlock = {
                type: 'list',
                data: normalizeListData(Object.assign({}, data, { style: 'checklist' }))
            };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (BLOCK_TOOL_NAMES.indexOf(type) === -1) {
            normalizedBlock = {
                type: 'paragraph',
                data: { text: stripTags(data.text || data.content || data.html || data.caption || '') }
            };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'list') {
            normalizedBlock = { type: type, data: normalizeListData(data) };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'paragraph' || type === 'header') {
            normalizedBlock = { type: type, data: normalizeTextBlockData(data, type) };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'image') {
            normalizedBlock = { type: type, data: normalizeImageData(data) };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'embed') {
            normalizedBlock = { type: type, data: normalizeEmbedData(data) };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'mediaText') {
            normalizedBlock = { type: type, data: normalizeMediaTextData(data) };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'warning') {
            normalizedBlock = { type: type, data: normalizeWarningData(data) };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'alert') {
            normalizedBlock = { type: type, data: normalizeAlertData(data) };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'button') {
            normalizedBlock = { type: type, data: normalizeButtonData(data) };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'raw') {
            normalizedBlock = { type: type, data: { html: String(data.html || data.text || data.content || '') } };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'carousel') {
            // Die Daten sind eine Liste; sie bleibt, wie sie ist (4.5.4).
            return appendNormalizedTunes(block, { type: type, data: data });
        }

        if (type === 'imageGallery') {
            normalizedBlock = {
                type: type,
                data: normalizeGalleryData(data)
            };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'spacer') {
            normalizedBlock = {
                type: type,
                data: normalizeSpacerData(data)
            };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'delimiter') {
            normalizedBlock = {
                type: type,
                data: normalizeDelimiterData(data)
            };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'quote') {
            normalizedBlock = {
                type: type,
                data: normalizeQuoteData(data)
            };
            return appendNormalizedTunes(block, normalizedBlock);
        }

        if (type === 'table' && Object.keys(data).length === 0) {
            // Leere gespeicherte Tabelle: Werkseinstellung statt der Vorgabe für neue Tabellen.
            return appendNormalizedTunes(block, { type: type, data: { withHeadings: false } });
        }

        var registryData = normalizeRegistryBlockData(type, data);
        if (registryData === null) {
            // normalize() des Blocks ist gescheitert: Inhalt als reinen Text in einem Absatz behalten, statt den Block
            // leer zu laden und beim nächsten Speichern still zu verlieren.
            return appendNormalizedTunes(block, { type: 'paragraph', data: { text: registryFallbackText(data) } });
        }

        return appendNormalizedTunes(block, { type: type, data: registryData });
    }

    /**
     * Zusätzliche Core-Blöcke (EditorJsBlockRegistry) können eine eigene Normalisierung anmelden
     * (`window.CMS_EDITORJS_BLOCKS.push({ name, toolClass, normalize })` oder `definition.normalize`). Sie läuft für
     * geladene und eingefügte Daten (Block-Zwischenablage), bevor das Tool sie sieht (Audit 4.3.6, AJS-01).
     */
    function normalizeRegistryBlockData(type, data) {
        var block = null;
        var normalize;

        EXTRA_BLOCKS.forEach(function (candidate) {
            if (!block && candidate.name === type) {
                block = candidate;
            }
        });
        if (!block) {
            return data;
        }
        normalize = typeof block.normalize === 'function'
            ? block.normalize
            : (block.definition && typeof block.definition.normalize === 'function' ? block.definition.normalize : null);
        if (!normalize) {
            return data;
        }
        try {
            var result = normalize(data);
            return result && typeof result === 'object' ? result : {};
        } catch (error) {
            logWarn('Block „' + type + '“: Normalisierung fehlgeschlagen, Inhalt wird als Text-Absatz übernommen.', error);
            return null;
        }
    }

    /** Textinhalte (Zeichenketten und Zahlen) eines Blocks als bereinigter Absatztext, eine Zeile je Feld. */
    function registryFallbackText(data) {
        var lines = [];
        var visit = function (value, depth) {
            if (depth > 8 || lines.length >= 500) {
                return;
            }
            if (typeof value === 'string' || typeof value === 'number') {
                var text = stripTags(String(value));
                if (text !== '') {
                    lines.push(escapeHtml(text).replace(/\n/g, '<br>'));
                }
            } else if (Array.isArray(value)) {
                value.forEach(function (entry) { visit(entry, depth + 1); });
            } else if (value && typeof value === 'object') {
                Object.keys(value).forEach(function (key) { visit(value[key], depth + 1); });
            }
        };

        visit(data, 0);

        return lines.join('<br>');
    }

    /** Zusatzangaben und Kennung des Blocks übernehmen. Die Kennung bleibt auch, wenn der Editor ihn in eine andere Art übersetzt (4.5.1). */
    function appendNormalizedTunes(sourceBlock, normalizedBlock) {
        var tunes = normalizeBlockTunes(sourceBlock && sourceBlock.tunes);

        if (sourceBlock && isValidBlockId(sourceBlock.id)) {
            normalizedBlock = Object.assign({ id: sourceBlock.id }, normalizedBlock);
        }

        if (Object.keys(tunes).length > 0) {
            normalizedBlock.tunes = tunes;
        }

        return normalizedBlock;
    }

    function normalizeBlockTunes(tunes) {
        var source = tunes && typeof tunes === 'object' ? tunes : {};
        var normalized = {};
        var anchor = sanitizeAnchorValue(source.anchor);
        var alignmentTune = source.alignmentTune && typeof source.alignmentTune === 'object' ? source.alignmentTune : {};
        var indentTune = source.indentTune && typeof source.indentTune === 'object' ? source.indentTune : {};
        var textVariant = sanitizeTextVariantValue(source.textVariant);
        var alignment = String(alignmentTune.alignment || alignmentTune.align || '');
        var indentLevel = parseInt(indentTune.indentLevel || 0, 10) || 0;

        if (anchor !== '') {
            normalized.anchor = anchor;
        }
        if (['left', 'center', 'right', 'justify'].indexOf(alignment) !== -1) {
            normalized.alignmentTune = { alignment: alignment };
        }
        if (indentLevel > 0) {
            normalized.indentTune = { indentLevel: Math.max(0, Math.min(8, indentLevel)) };
        }
        if (textVariant !== '') {
            normalized.textVariant = textVariant;
        }

        ['Cropper', 'CropperTune'].forEach(function (key) {
            var tune = source[key] && typeof source[key] === 'object' ? source[key] : {};
            var croppedImage = sanitizeEditableUrl(tune.croppedImage || '');

            if (croppedImage !== '' && isImageUrlCandidate(croppedImage)) {
                normalized[key] = { croppedImage: croppedImage };
            }
        });

        return Object.assign(normalized, carriedAccessRule(source));
    }

    /**
     * Zugriffsregel des Blocks (4.6.1). Sie bleibt in jedem Editor erhalten, auch wo er keine anbietet: Ohne sie stünde der Block offen auf
     * der Website. Eine unlesbare Angabe bleibt als Regel 0 und verbirgt den Block (wie EditorJsSanitizer).
     */
    function carriedAccessRule(tunes) {
        if (!tunes || tunes.cmsAccess === undefined) {
            return {};
        }

        return accessRules() ? accessRules().carry(tunes) : { cmsAccess: tunes.cmsAccess };
    }

    function accessRules() {
        var module = window.CmsEditorAccessRules;

        return module && typeof module.create === 'function' ? module : null;
    }

    function sanitizeAnchorValue(value) {
        return String(value || '').trim().toLowerCase().replace(/\s+/g, '-').replace(/[^a-z0-9_-]/g, '').replace(/^-+|-+$/g, '').slice(0, 80);
    }

    function sanitizeTextVariantValue(value) {
        var variant = String(value || '').trim();

        return ['call-out', 'citation', 'details'].indexOf(variant) !== -1 ? variant : '';
    }

    function normalizeTextBlockData(data, type) {
        var value = data && typeof data === 'object' ? data : {};
        var alignment = String(value.alignment || 'left');
        var spacing = String(value.spacing || 'normal');
        var text = String(value.text || value.content || value.html || '');

        if (['left', 'center', 'right', 'justify'].indexOf(alignment) === -1) {
            alignment = 'left';
        }
        if (['compact', 'normal', 'relaxed', 'loose'].indexOf(spacing) === -1) {
            spacing = 'normal';
        }

        return Object.assign({}, value, {
            text: sanitizeEditableHtml(text),
            alignment: alignment,
            spacing: spacing,
            level: type === 'header' ? Math.min(4, Math.max(2, parseInt(value.level || 2, 10) || 2)) : value.level
        });
    }

    function normalizeWarningData(data) {
        var source = data && typeof data === 'object' ? data : {};
        var variant = String(source.variant || source.type || source.tone || 'info').toLowerCase();

        if (['info', 'warning', 'success', 'danger'].indexOf(variant) === -1) {
            variant = 'info';
        }

        return {
            variant: variant,
            title: sanitizeEditableHtml(source.title || source.caption || 'Hinweis'),
            message: sanitizeEditableHtml(source.message || source.text || source.content || '')
        };
    }

    function normalizeAlertData(data) {
        var source = data && typeof data === 'object' ? data : {};
        var type = String(source.type || source.variant || 'info').toLowerCase();
        var align = String(source.align || source.alignment || 'left').toLowerCase();

        if (['primary', 'secondary', 'info', 'success', 'warning', 'danger', 'light', 'dark'].indexOf(type) === -1) {
            type = 'info';
        }
        if (['left', 'center', 'right'].indexOf(align) === -1) {
            align = 'left';
        }

        return {
            type: type,
            align: align,
            message: sanitizeEditableHtml(source.message || source.text || source.content || '')
        };
    }

    function normalizeButtonData(data) {
        var source = data && typeof data === 'object' ? data : {};
        var align = String(source.align || source.alignment || 'left').toLowerCase();
        var color = String(source.color || source.variant || 'primary').toLowerCase();
        var size = String(source.size || 'medium').toLowerCase();

        if (['left', 'center', 'right'].indexOf(align) === -1) {
            align = 'left';
        }
        if (['primary', 'secondary', 'info', 'success', 'warning', 'danger', 'light', 'dark'].indexOf(color) === -1) {
            color = 'primary';
        }
        if (['small', 'medium', 'large'].indexOf(size) === -1) {
            size = 'medium';
        }

        var normalized = {
            url: sanitizeEditableUrl(source.url || source.link || ''),
            text: stripTags(String(source.text || source.label || '')),
            align: align,
            color: color,
            size: size
        };
        var rel = normalizeBlockRel(source.rel);

        // Linkbeziehung nur, wenn gesetzt: gespeicherte Blöcke ohne `rel` bleiben unverändert (L-07).
        if (rel !== '') {
            normalized.rel = rel;
        }
        if (source.target === '_self') {
            normalized.target = '_self';
        }

        return normalized;
    }

    /** Linkbeziehung eines Blocks mit eigener URL (`button`, `linkTool`): nur nofollow, sponsored, ugc (wie LinkRelPolicy::blockRel). */
    function normalizeBlockRel(value) {
        var tokens = [];

        (Array.isArray(value) ? value.join(' ') : String(value || '')).toLowerCase().split(/\s+/).forEach(function (token) {
            if (BLOCK_REL_TOKENS.indexOf(token) !== -1 && tokens.indexOf(token) === -1) {
                tokens.push(token);
            }
        });

        return tokens.join(' ');
    }

    /**
     * Voreinstellungen für den Block-Editor (4.5.0, EditorDefaults) über editor-link-properties.js; ohne das Modul die
     * Werkseinstellung.
     */
    function editorDefaults() {
        var module = window.CmsEditorLinkProperties;

        return module && typeof module.defaults === 'function' ? module.defaults() : { newTab: true, gap: '', blocks: {} };
    }

    /** Vorgewählte Linkbeziehung für die Adresse eines neuen Blocks (`button`, `linkTool`). */
    function defaultBlockRel(url) {
        var module = window.CmsEditorLinkProperties;
        var cleanUrl = sanitizeEditableUrl(url || '');

        return cleanUrl !== '' && module && typeof module.defaultRel === 'function' ? normalizeBlockRel(module.defaultRel(cleanUrl)) : '';
    }

    /** Startwerte eines neuen Blocks: Vorgaben der Einstellungen gehen den übergebenen Werten vor. */
    function newBlockData(type, data) {
        return Object.assign({}, data || {}, editorDefaults().blocks[type] || {});
    }

    /**
     * Tool mit Startwerten für neue Blöcke (4.5.0). Editor.js legt sie mit leeren Daten an; geladene Blöcke tragen immer Werte
     * (normalizeBlock) und bleiben unberührt. „Umwandeln in …“ erzeugt ebenfalls einen neuen Block.
     */
    function withNewBlockDefaults(ToolClass, type) {
        var values = editorDefaults().blocks[type];

        if (typeof ToolClass !== 'function' || !values || typeof values !== 'object' || Object.keys(values).length === 0) {
            return ToolClass;
        }

        return class extends ToolClass {
            constructor(options) {
                var data = options && options.data && typeof options.data === 'object' ? options.data : {};

                super(Object.keys(data).length === 0 ? Object.assign({}, options, { data: Object.assign({}, values) }) : options);
            }

            static get conversionConfig() {
                var base = super.conversionConfig;
                var importer = base ? base.import : null;

                if (!importer) {
                    return base;
                }

                return Object.assign({}, base, {
                    import: function (text, config) {
                        var data = {};

                        if (typeof importer === 'function') {
                            data = importer(text, config);
                        } else {
                            data[importer] = text;
                        }

                        return Object.assign({}, data, values);
                    }
                });
            }
        };
    }

    /**
     * Auswahl „Linkbeziehung“ (Kontrollkästchen nofollow, sponsored, ugc) für Blöcke mit eigener URL.
     * Gibt { element, value(), set(rel) } zurück; onChange wird bei jeder Änderung aufgerufen.
     */
    function createBlockRelControl(initial, readOnly, onChange) {
        var fieldset = createElement('fieldset', 'cms-editorjs-block-rel');
        var legend = createElement('legend', 'cms-editorjs-block-rel__legend', 'Linkbeziehung');
        var current = normalizeBlockRel(initial).split(' ');
        var inputs = {};

        fieldset.appendChild(legend);
        BLOCK_REL_TOKENS.forEach(function (token) {
            var label = createElement('label', 'cms-editorjs-block-rel__option');
            var input = document.createElement('input');

            input.type = 'checkbox';
            input.value = token;
            input.checked = current.indexOf(token) !== -1;
            input.disabled = !!readOnly;
            input.setAttribute('data-block-rel', token);
            input.addEventListener('change', function () {
                if (typeof onChange === 'function') {
                    onChange();
                }
            });
            label.appendChild(input);
            label.appendChild(document.createTextNode(' ' + BLOCK_REL_LABELS[token]));
            inputs[token] = input;
            fieldset.appendChild(label);
        });

        return {
            element: fieldset,
            value: function () {
                return BLOCK_REL_TOKENS.filter(function (token) { return inputs[token].checked; }).join(' ');
            },
            set: function (rel) {
                var tokens = normalizeBlockRel(rel).split(' ');

                BLOCK_REL_TOKENS.forEach(function (token) { inputs[token].checked = tokens.indexOf(token) !== -1; });
            }
        };
    }

    /**
     * Link-Karte (@editorjs/link) mit Linkbeziehung `data.rel` (L-07) und Ziel `data.target` (4.5.0): Schalter im Block-Menü,
     * beides nur beim Speichern ergänzt. Ohne Auswahl speichert der Block wie bisher nur `link` und `meta`.
     */
    function withLinkToolRel(LinkToolClass) {
        if (typeof LinkToolClass !== 'function' || LinkToolClass.cmsLinkRel === true) {
            return LinkToolClass;
        }

        var CmsLinkTool = class extends LinkToolClass {
            constructor(options) {
                super(options);
                this.cmsRel = normalizeBlockRel(options && options.data ? options.data.rel : '');
                // Ohne Adresse und ohne Beziehung ist die Karte neu: Die Vorgabe folgt der Adresse, bis jemand selbst wählt.
                this.cmsRelAuto = this.cmsRel === '' && !(options && options.data && options.data.link);
                // Ziel nur als Abweichung `_self` (4.5.0); ohne Angabe öffnet die Karte wie bisher in einem neuen Tab.
                this.cmsSameTab = !!(options && options.data && options.data.target === '_self') || (this.cmsRelAuto && editorDefaults().newTab === false);
                this.cmsBlock = options && options.block ? options.block : null;
                this.cmsRelHost = null;
            }

            applyDefaultRel() {
                if (this.cmsRelAuto) {
                    this.cmsRel = defaultBlockRel(this.data && this.data.link);
                    this.syncCmsRelAttribute();
                }
            }

            fetchLinkData(url) {
                var result = super.fetchLinkData(url);

                this.applyDefaultRel();

                return result;
            }

            // Der Server kann eine Weiterleitung auflösen; dann zählt die endgültige Adresse.
            onFetch(response) {
                super.onFetch(response);
                this.applyDefaultRel();
            }

            // Linkbeziehung als Attribut am Block (`data-cms-block-rel`), damit die Redaktionshilfe „Anzeige“
            // (post-editor/sponsored.js) sie ohne save() erkennt.
            syncCmsRelAttribute() {
                if (!this.cmsRelHost || typeof this.cmsRelHost.setAttribute !== 'function') {
                    return;
                }
                if (this.cmsRel !== '') {
                    this.cmsRelHost.setAttribute('data-cms-block-rel', this.cmsRel);
                } else {
                    this.cmsRelHost.removeAttribute('data-cms-block-rel');
                }
            }

            render() {
                var element = super.render();

                this.cmsRelHost = element || null;
                this.syncCmsRelAttribute();

                return element;
            }

            renderSettings() {
                var base = typeof super.renderSettings === 'function' ? super.renderSettings() : [];
                var self = this;
                var items = BLOCK_REL_TOKENS.map(function (token) {
                    return {
                        icon: BLOCK_REL_ICONS[token],
                        label: 'Linkbeziehung: ' + BLOCK_REL_LABELS[token],
                        isActive: function () {
                            return self.cmsRel.split(' ').indexOf(token) !== -1;
                        },
                        toggle: true,
                        closeOnActivate: false,
                        onActivate: function () {
                            var tokens = self.cmsRel === '' ? [] : self.cmsRel.split(' ');
                            var index = tokens.indexOf(token);

                            if (index === -1) {
                                tokens.push(token);
                            } else {
                                tokens.splice(index, 1);
                            }
                            self.cmsRelAuto = false;
                            self.cmsRel = normalizeBlockRel(tokens);
                            self.syncCmsRelAttribute();
                            if (self.cmsBlock && typeof self.cmsBlock.dispatchChange === 'function') {
                                self.cmsBlock.dispatchChange();
                            }
                        }
                    };
                });

                items.push({
                    icon: BLOCK_NEW_TAB_ICON,
                    label: BLOCK_NEW_TAB_LABEL,
                    isActive: function () {
                        return !self.cmsSameTab;
                    },
                    toggle: true,
                    closeOnActivate: false,
                    onActivate: function () {
                        self.cmsSameTab = !self.cmsSameTab;
                        if (self.cmsBlock && typeof self.cmsBlock.dispatchChange === 'function') {
                            self.cmsBlock.dispatchChange();
                        }
                    }
                });

                return (Array.isArray(base) ? base : (base ? [base] : [])).concat(items);
            }

            save(wrapper) {
                var data = Object.assign({}, super.save(wrapper));

                if (this.cmsRel !== '' && data.link) {
                    data.rel = this.cmsRel;
                } else {
                    delete data.rel;
                }
                if (this.cmsSameTab && data.link) {
                    data.target = '_self';
                } else {
                    delete data.target;
                }

                return data;
            }
        };
        CmsLinkTool.cmsLinkRel = true;

        return CmsLinkTool;
    }

    function normalizeImageData(data) {
        var imageData = data && typeof data === 'object' ? data : {};
        var file = imageData.file && typeof imageData.file === 'object' ? imageData.file : {};
        var alignment = String(imageData.alignment || imageData.align || 'center');
        var size = String(imageData.size || imageData.widthPreset || (imageData.stretched ? 'full' : 'normal'));
        var borderStyle = String(imageData.borderStyle || (imageData.withBorder ? 'thin' : 'none'));
        var imageFit = normalizeImageFitValue(imageData.imageFit || imageData.objectFit || imageData.fit || 'contain', 'contain');
        var maxHeight = normalizeImageMaxHeightValue(imageData.maxHeight || imageData.imageMaxHeight || imageData.max_height || '0');
        var sourceUrl = sanitizeImageSourceUrl(imageData.sourceUrl || imageData.source_url || imageData.imageSource || imageData.source || '');

        if (['left', 'center', 'right'].indexOf(alignment) === -1) {
            alignment = 'center';
        }
        if (['normal', 'wide', 'full'].indexOf(size) === -1) {
            size = 'normal';
        }
        if (['none', 'thin', 'medium', 'thick'].indexOf(borderStyle) === -1) {
            borderStyle = imageData.withBorder ? 'thin' : 'none';
        }

        return Object.assign({}, imageData, {
            file: Object.assign({}, file, { url: String(file.url || imageData.url || '') }),
            caption: String(imageData.caption || ''),
            sourceUrl: sourceUrl,
            alignment: alignment,
            size: size,
            widthPreset: size,
            borderStyle: borderStyle,
            imageFit: imageFit,
            objectFit: imageFit,
            maxHeight: maxHeight,
            withBorder: borderStyle !== 'none',
            withBackground: !!imageData.withBackground,
            stretched: size === 'full' || !!imageData.stretched,
            rounded: imageData.rounded !== false,
            shadow: !!imageData.shadow
        });
    }

    /** Bild mit eigenem Alternativtext; ohne Text entfällt das Feld, damit alte Inhalte gleich bleiben (4.5.4). */
    function withAlt(image, value) {
        var result = Object.assign({}, image);
        var alt = String(value || '').trim();

        delete result.alt;
        if (alt !== '') {
            result.alt = alt;
        }

        return result;
    }

    function normalizeImageFitValue(value, fallback) {
        var fit = String(value || fallback || 'contain');

        return ['contain', 'cover', 'fill', 'none', 'scale-down'].indexOf(fit) !== -1 ? fit : (fallback || 'contain');
    }

    function normalizeImageMaxHeightValue(value) {
        var height = parseInt(String(value || '0').replace(/[^0-9]/g, ''), 10) || 0;
        var allowed = [0, 200, 300, 400, 500, 600, 800, 1000];

        return String(snapNumberToPreset(height, allowed, 0));
    }

    function normalizeGalleryData(data) {
        var galleryData = data && typeof data === 'object' ? data : {};
        var columns = parseInt(galleryData.columns || galleryData.cols || galleryData.columnCount || 3, 10) || 3;
        var borderStyle = String(galleryData.borderStyle || (galleryData.withBorder ? 'thin' : 'none'));
        var images = [];
        var seenUrls = new Set();

        if ([2, 3, 4, 5, 6].indexOf(columns) === -1) {
            columns = 3;
        }
        if (['none', 'thin', 'medium', 'thick'].indexOf(borderStyle) === -1) {
            borderStyle = galleryData.withBorder ? 'thin' : 'none';
        }

        ['images', 'items', 'files', 'gallery', 'urls'].forEach(function (key) {
            if (Array.isArray(galleryData[key])) {
                images = images.concat(galleryData[key]);
            } else if (typeof galleryData[key] === 'string') {
                images = images.concat(galleryData[key].split(/[\n,]+/).map(function (url) {
                    return url.trim();
                }).filter(Boolean));
            }
        });

        images = images.map(function (item) {
            var source = item && typeof item === 'object' ? item : { url: String(item || '') };
            var file = source.file && typeof source.file === 'object' ? source.file : source;
            var url = sanitizeEditableUrl(file.url || source.url || source.src || source.source || '');

            if (url === '') {
                return null;
            }

            return {
                file: Object.assign({}, file, { url: url }),
                caption: String(source.caption || source.alt || source.title || file.caption || '')
            };
        }).filter(function (item) {
            var url = item && item.file ? String(item.file.url || '') : '';

            if (url === '' || seenUrls.has(url)) {
                return false;
            }

            seenUrls.add(url);
            return true;
        });

        return {
            columns: columns,
            borderStyle: borderStyle,
            withBorder: borderStyle !== 'none',
            images: images,
            urls: images.map(function (item) {
                return item.file.url;
            })
        };
    }

    function normalizeMediaTextData(data) {
        var source = data && typeof data === 'object' ? data : {};
        var file = source.file && typeof source.file === 'object' ? source.file : {};
        var position = String(source.imagePosition || source.position || source.mediaPosition || 'left');
        var width = normalizeMediaWidthValue(source.imageWidth || source.mediaWidth || '40');
        var showBorder = normalizeBooleanValue(resolveMediaTextBorderValue(source), false);
        var spacingTop = normalizeMediaTextSpacingValue(resolveMediaTextOptionValue(source, ['spacingTop', 'marginTop', 'blockSpacingTop'], '10'));
        var spacingBottom = normalizeMediaTextSpacingValue(resolveMediaTextOptionValue(source, ['spacingBottom', 'marginBottom', 'blockSpacingBottom'], '10'));
        var imageFit = normalizeImageFitValue(source.imageFit || source.objectFit || source.fit || 'cover', 'cover');
        var verticalAlignment = normalizeMediaTextVerticalAlignment(resolveMediaTextOptionValue(source, ['verticalAlignment', 'mediaVerticalAlignment', 'imageVerticalAlignment', 'verticalAlign', 'alignItems'], 'top'));

        if (['left', 'right'].indexOf(position) === -1) {
            position = 'left';
        }

        return {
            file: Object.assign({}, file, { url: String(file.url || source.url || '') }),
            alt: String(source.alt || source.caption || ''),
            heading: stripTags(source.heading || source.title || source.headline || '').slice(0, 180),
            text: sanitizeEditableHtml(source.text || source.content || '', true),
            imagePosition: position,
            imageWidth: width,
            imageFit: imageFit,
            objectFit: imageFit,
            verticalAlignment: verticalAlignment,
            showBorder: showBorder,
            spacingTop: spacingTop,
            spacingBottom: spacingBottom
        };
    }

    function resolveMediaTextBorderValue(source) {
        if (Object.prototype.hasOwnProperty.call(source, 'showBorder')) {
            return source.showBorder;
        }
        if (Object.prototype.hasOwnProperty.call(source, 'border')) {
            return source.border;
        }
        if (Object.prototype.hasOwnProperty.call(source, 'hasBorder')) {
            return source.hasBorder;
        }

        return false;
    }

    function resolveMediaTextOptionValue(source, keys, defaultValue) {
        var index;
        var key;

        for (index = 0; index < keys.length; index += 1) {
            key = keys[index];
            if (Object.prototype.hasOwnProperty.call(source, key)) {
                return source[key];
            }
        }

        return defaultValue;
    }

    function normalizeBooleanValue(value, defaultValue) {
        var normalized;

        if (value === true || value === 1) {
            return true;
        }
        if (value === false || value === 0) {
            return false;
        }

        normalized = String(value || '').trim().toLowerCase();
        if (['1', 'true', 'yes', 'on'].indexOf(normalized) !== -1) {
            return true;
        }
        if (['0', 'false', 'no', 'off', ''].indexOf(normalized) !== -1) {
            return false;
        }

        return !!defaultValue;
    }

    function normalizeMediaWidthValue(value) {
        var width = parseInt(String(value || '').replace(/[^0-9]/g, ''), 10) || 40;

        if (width <= 36) {
            return '33';
        }
        if (width >= 46) {
            return '50';
        }

        return '40';
    }

    function normalizeMediaTextSpacingValue(value) {
        var spacing = parseInt(String(value || '').replace(/[^0-9]/g, ''), 10);
        var allowed = [0, 5, 10, 15, 20, 30, 40, 60, 80, 100];

        if (allowed.indexOf(spacing) !== -1) {
            return String(spacing);
        }

        return '10';
    }

    function normalizeMediaTextVerticalAlignment(value) {
        var alignment = String(value || '').trim().toLowerCase();

        if (['middle', 'center', 'centre'].indexOf(alignment) !== -1) {
            return 'center';
        }
        if (['bottom', 'end', 'flex-end'].indexOf(alignment) !== -1) {
            return 'bottom';
        }
        if (['top', 'start', 'flex-start'].indexOf(alignment) !== -1) {
            return 'top';
        }

        return 'top';
    }

    function getMediaTextAlignItemsValue(verticalAlignment) {
        if (verticalAlignment === 'center') {
            return 'center';
        }
        if (verticalAlignment === 'bottom') {
            return 'flex-end';
        }

        return 'flex-start';
    }

    function normalizeSpacerData(data) {
        var allowedHeights = [0, 8, 10, 15, 16, 24, 25, 32, 40, 48, 56, 60, 64, 72, 75, 80, 96, 100, 120, 140, 150, 160, 180, 200];
        var presetMap = {
            none: 0,
            xs: 8,
            small: 15,
            sm: 15,
            medium: 40,
            md: 40,
            normal: 40,
            large: 75,
            lg: 75,
            xl: 100,
            xlarge: 100,
            huge: 140,
            xxl: 160
        };
        var source = data && typeof data === 'object' ? data : {};
        var raw = source.height || source.size || source.value || source.spacer || source.space || source.preset || 40;
        var presetKey = String(raw || '').toLowerCase().replace(/\s+/g, '');
        var height = Object.prototype.hasOwnProperty.call(presetMap, presetKey) ? presetMap[presetKey] : parseInt(presetKey.replace('px', ''), 10) || 40;

        if (allowedHeights.indexOf(height) === -1) {
            height = Math.max(0, Math.min(200, height));
        }

        return {
            height: height,
            preset: height + 'px'
        };
    }

    function normalizeDelimiterData(data) {
        var source = data && typeof data === 'object' ? data : {};
        var style = String(source.style || source.type || 'line').toLowerCase();
        var lineWidth = parseInt(source.lineWidth || source.width || 35, 10) || 35;
        var lineThickness = parseInt(source.lineThickness || source.thickness || 2, 10) || 2;

        if (['star', 'dash', 'line'].indexOf(style) === -1) {
            style = 'line';
        }
        lineWidth = snapNumberToPreset(lineWidth, [8, 15, 25, 35, 50, 60, 100], 35);
        lineThickness = snapNumberToPreset(lineThickness, [1, 2, 3, 4, 5, 6], 2);

        return style === 'line'
            ? { style: style, lineWidth: lineWidth, lineThickness: lineThickness }
            : { style: style };
    }

    function normalizeQuoteData(data) {
        var source = data && typeof data === 'object' ? data : {};
        var alignment = String(source.alignment || 'left');
        var design = String(source.design || 'bar');

        if (['left', 'center'].indexOf(alignment) === -1) {
            alignment = 'left';
        }
        if (['bar', 'card', 'minimal', 'mark'].indexOf(design) === -1) {
            design = 'bar';
        }

        return {
            text: sanitizeEditableHtml(String(source.text || source.content || '')),
            caption: sanitizeEditableHtml(String(source.caption || source.cite || '')),
            alignment: alignment,
            design: design
        };
    }

    function snapNumberToPreset(value, presets, fallback) {
        var number = parseInt(value, 10);
        var values = Array.isArray(presets) ? presets : [];

        if (!isFinite(number) || values.length === 0) {
            return fallback;
        }

        return values.reduce(function (closest, preset) {
            return Math.abs(preset - number) < Math.abs(closest - number) ? preset : closest;
        }, values.indexOf(fallback) !== -1 ? fallback : values[0]);
    }

    function normalizeListData(data) {
        var style = data && typeof data.style === 'string' ? data.style : 'unordered';
        var meta = data && data.meta && typeof data.meta === 'object' ? data.meta : {};
        var items = Array.isArray(data && data.items) ? data.items : [];

        if (['ordered', 'unordered', 'checklist'].indexOf(style) === -1) {
            style = 'unordered';
        }

        if (items.length === 0 && Array.isArray(data && data.content)) {
            items = data.content;
        }

        return {
            style: style,
            meta: meta,
            items: normalizeListItems(items, style)
        };
    }

    function normalizeListItems(items, style) {
        return items.map(function (item) {
            var content;
            var meta;
            var children;

            if (typeof item === 'string') {
                return {
                    content: sanitizeEditableHtml(item),
                    meta: style === 'checklist' ? { checked: false } : {},
                    items: []
                };
            }

            if (!item || typeof item !== 'object') {
                return null;
            }

            content = typeof item.content === 'string'
                ? item.content
                : (typeof item.text === 'string' ? item.text : '');
            meta = item.meta && typeof item.meta === 'object' ? item.meta : {};
            if (style === 'checklist' && typeof item.checked === 'boolean' && typeof meta.checked !== 'boolean') {
                meta = Object.assign({}, meta, { checked: item.checked });
            }
            children = Array.isArray(item.items) ? item.items : [];

            return {
                content: sanitizeEditableHtml(content),
                meta: meta,
                items: normalizeListItems(children, style)
            };
        }).filter(Boolean);
    }

    function textToBlocks(value) {
        return String(value || '')
            .replace(/\r\n/g, '\n')
            .split(/\n{2,}/)
            .map(function (part) {
                return part.trim();
            })
            .filter(Boolean)
            .map(function (part) {
                return {
                    type: 'paragraph',
                    data: { text: escapeHtml(part).replace(/\n/g, '<br>') }
                };
            });
    }

    /**
     * @param {string} value
     * @param {boolean} [asNew] Eingefügt statt geladen (4.5.0): Zitat, Trenner und Bild beginnen mit den Voreinstellungen. Ebene,
     *   Listenart und Tabellen kommen aus der Quelle.
     */
    function htmlToBlocks(value, asNew) {
        var root = createInertContainer();
        var source;
        var blocks = [];
        var startData = asNew === true ? newBlockData : function (_type, data) { return data; };

        root.innerHTML = String(value || '');
        source = root.querySelector('body') || root;

        function hasConvertibleBlockChildren(element) {
            return Array.prototype.slice.call(element.children || []).some(function (child) {
                return /^(?:h[1-6]|p|div|section|article|main|ul|ol|blockquote|pre|table|img|figure|hr)$/i.test(String(child.tagName || ''));
            });
        }

        function appendElementBlock(child) {
            var tag = String(child.tagName || '').toLowerCase();
            var text = child.innerHTML || child.textContent || '';

            if (child.classList && child.classList.contains('wp-block-media-text')) {
                blocks.push({ type: 'mediaText', data: mediaTextElementToData(child) });
                return;
            }

            if (['div', 'section', 'article', 'main'].indexOf(tag) !== -1 && hasConvertibleBlockChildren(child)) {
                Array.prototype.slice.call(child.children || []).forEach(appendElementBlock);
                return;
            }

            if (tag === 'figure' && hasConvertibleBlockChildren(child)) {
                Array.prototype.slice.call(child.children || []).forEach(appendElementBlock);
                return;
            }

            if (/^h[1-6]$/.test(tag)) {
                blocks.push({
                    type: 'header',
                    data: { text: stripTags(text), level: Math.min(4, Math.max(2, parseInt(tag.substring(1), 10) || 2)) }
                });
                return;
            }

            if (tag === 'blockquote') {
                var quoteClone = child.cloneNode(true);
                var citation = quoteClone.querySelector('cite, footer');
                var caption = citation ? sanitizeEditableHtml(citation.innerHTML || citation.textContent || '') : '';

                if (citation && citation.parentNode) {
                    citation.parentNode.removeChild(citation);
                }
                blocks.push({
                    type: 'quote',
                    data: normalizeQuoteData(startData('quote', {
                        text: quoteClone.innerHTML || quoteClone.textContent || '',
                        caption: caption,
                        alignment: 'left',
                        design: 'bar'
                    }))
                });
                return;
            }

            if (tag === 'pre') {
                blocks.push({ type: 'code', data: { code: child.textContent || '' } });
                return;
            }

            if (tag === 'hr') {
                blocks.push({ type: 'delimiter', data: normalizeDelimiterData(startData('delimiter', {})) });
                return;
            }

            if (tag === 'ul' || tag === 'ol') {
                blocks.push({
                    type: 'list',
                    data: {
                        style: tag === 'ol' ? 'ordered' : 'unordered',
                        items: listElementToItems(child, tag === 'ol' ? 'ordered' : 'unordered')
                    }
                });
                return;
            }

            if (tag === 'table') {
                blocks.push({ type: 'table', data: tableElementToData(child) });
                return;
            }

            if (tag === 'img') {
                blocks.push({ type: 'image', data: startData('image', { file: { url: child.getAttribute('src') || '' }, caption: child.getAttribute('alt') || '' }) });
                return;
            }

            if (stripTags(text) !== '') {
                blocks.push({ type: 'paragraph', data: { text: text } });
            }
        }

        Array.prototype.slice.call(source.children).forEach(appendElementBlock);

        if (blocks.length === 0 && stripTags(value) !== '') {
            return textToBlocks(stripTags(value));
        }

        return blocks;
    }

    function mediaTextElementToData(element) {
        var image = element.querySelector('img');
        var content = element.querySelector('.wp-block-media-text__content');
        var position = element.classList && element.classList.contains('has-media-on-the-right') ? 'right' : 'left';
        var style = element.getAttribute('style') || '';
        var widthMatch = style.match(/(?:grid-template-columns|width)\s*:\s*([0-9]{1,3})%/i);
        var className = element.getAttribute('class') || '';
        var verticalAlignment = element.getAttribute('data-vertical-alignment') || element.getAttribute('data-vertical') || 'top';

        if (/\bis-vertically-aligned-center\b/i.test(className)) {
            verticalAlignment = 'center';
        } else if (/\bis-vertically-aligned-bottom\b/i.test(className)) {
            verticalAlignment = 'bottom';
        } else if (/\bis-vertically-aligned-top\b/i.test(className)) {
            verticalAlignment = 'top';
        }

        return normalizeMediaTextData({
            file: { url: image ? image.getAttribute('src') || '' : '' },
            alt: image ? image.getAttribute('alt') || '' : '',
            text: content ? content.innerHTML || content.textContent || '' : element.textContent || '',
            imagePosition: position,
            imageWidth: widthMatch ? widthMatch[1] : '40',
            verticalAlignment: verticalAlignment
        });
    }

    function listElementToItems(list, style) {
        return Array.prototype.slice.call(list.children || []).filter(function (child) {
            return String(child.tagName || '').toLowerCase() === 'li';
        }).map(function (item) {
            var clone = item.cloneNode(true);
            var nestedItems = [];

            Array.prototype.slice.call(clone.children || []).forEach(function (child) {
                var tagName = String(child.tagName || '').toLowerCase();
                if (tagName === 'ul' || tagName === 'ol') {
                    nestedItems = nestedItems.concat(listElementToItems(child, tagName === 'ol' ? 'ordered' : 'unordered'));
                    child.parentNode.removeChild(child);
                }
            });

            return {
                content: sanitizeEditableHtml(clone.innerHTML || clone.textContent || ''),
                meta: style === 'checklist' ? { checked: false } : {},
                items: nestedItems
            };
        }).filter(function (item) {
            return stripTags(item.content || '') !== '' || item.items.length > 0;
        });
    }

    function tableElementToData(table) {
        return {
            withHeadings: false,
            content: Array.prototype.slice.call(table.querySelectorAll('tr')).map(function (row) {
                return Array.prototype.slice.call(row.children).map(function (cell) {
                    return stripTags(cell.innerHTML || cell.textContent || '');
                });
            }).filter(function (row) {
                return row.length > 0;
            })
        };
    }

    /**
     * @param {boolean} [keepUnknown] unbekannte Blöcke behalten; nur für Editoren, deren Speichern sie auch annimmt. Sonst bleibt von ihnen der Text.
     * @param {boolean} [loading] `raw` ist der gespeicherte Inhalt, nicht die Ausgabe eines Editors
     * @param {string} [seed] Name des Editors, siehe `derivedBlockId()`
     */
    function normalizeInitialData(raw, keepUnknown, loading, seed) {
        var decoded;
        var value = typeof raw === 'string' ? raw.trim() : raw;
        var blocks;
        var accepts = function (block) {
            return isSavedType(block.type);
        };

        if (!value) {
            return { time: Date.now(), version: VERSION, blocks: [] };
        }

        if (typeof value === 'object') {
            decoded = value;
        } else {
            try {
                decoded = JSON.parse(value);
            } catch (_error) {
                decoded = null;
            }
        }

        if (Array.isArray(decoded) && decoded.some(function (block) { return !!block && typeof block === 'object'; })) {
            // Ohne Hülle gespeicherte Blockliste, wie die Ausgabe sie auch liest.
            decoded = { blocks: decoded };
        }
        if (decoded && Array.isArray(decoded.blocks)) {
            blocks = loading === true ? withBlockIds(decoded.blocks.map(readBlock), seed) : decoded.blocks.map(readBlock);

            return {
                time: decoded.time || Date.now(),
                version: decoded.version || VERSION,
                blocks: blocks.map(function (block) {
                    if (keepUnknown !== true) {
                        // Ein Editor, dessen Speichern unbekannte Blöcke entfernt: Spalten und ihresgleichen bleiben trotzdem (4.5.1).
                        block = acceptedInside(block, accepts).block;
                    }

                    return isUnknownBlock(block) && (keepUnknown === true || accepts(block)) ? keepUnknownBlock(block, loading === true) : normalizeBlock(block);
                })
            };
        }
        blocks = String(value).indexOf('<') !== -1 ? htmlToBlocks(value) : textToBlocks(value);

        return {
            time: Date.now(),
            version: VERSION,
            blocks: loading === true ? withBlockIds(blocks, seed) : blocks
        };
    }

    function createElement(tagName, className, text) {
        var element = document.createElement(tagName);
        if (className) {
            element.className = className;
        }
        if (typeof text === 'string') {
            element.textContent = text;
        }
        return element;
    }

    function clearElement(element) {
        if (!element) {
            return;
        }

        while (element.firstChild) {
            element.removeChild(element.firstChild);
        }
    }

    function preparePreviewImage(image, eager) {
        if (!image || image.nodeName !== 'IMG') {
            return image;
        }

        image.loading = eager ? 'eager' : 'lazy';
        image.decoding = 'async';
        image.draggable = false;
        if ('fetchPriority' in image) {
            image.fetchPriority = eager ? 'auto' : 'low';
        }

        return image;
    }

    function setPreviewImageSource(image, url, alt) {
        var nextUrl = String(url || '');

        if (!image || image.nodeName !== 'IMG') {
            return;
        }

        if (nextUrl !== '') {
            if (image.getAttribute('src') !== nextUrl) {
                image.src = nextUrl;
            }
            image.alt = String(alt || '');
            return;
        }

        image.removeAttribute('src');
        image.alt = '';
    }

    function createEditable(className, html, placeholder, api, readOnly, allowBlocks) {
        var element = createElement('div', className);
        element.contentEditable = readOnly ? 'false' : 'true';
        element.innerHTML = sanitizeEditableHtml(html || '', !!allowBlocks);
        if (placeholder) {
            element.dataset.placeholder = placeholder;
        }
        if (!readOnly) {
            bindEditablePasteBehavior(element, api || null);
        }
        return element;
    }

    function notifyToolChanged(element) {
        if (!element || typeof element.dispatchEvent !== 'function') {
            return;
        }

        element.dispatchEvent(new Event('input', { bubbles: true }));
        element.dispatchEvent(new Event('change', { bubbles: true }));
        if (typeof window.CustomEvent === 'function') {
            element.dispatchEvent(new CustomEvent('cms-editorjs-tool-change', { bubbles: true }));
        }
    }

    function clipboardHasImageFile(clipboardData) {
        if (!clipboardData) {
            return false;
        }

        return Array.prototype.slice.call(clipboardData.items || []).some(function (item) {
            return item && String(item.kind || '') === 'file' && /^image\//i.test(String(item.type || ''));
        });
    }

    function getFirstClipboardImageFile(clipboardData) {
        var items = clipboardData ? Array.prototype.slice.call(clipboardData.items || []) : [];
        var files = clipboardData ? Array.prototype.slice.call(clipboardData.files || []) : [];
        var imageFile = null;

        items.some(function (item) {
            var file;

            if (!item || String(item.kind || '') !== 'file' || !/^image\//i.test(String(item.type || '')) || typeof item.getAsFile !== 'function') {
                return false;
            }

            file = item.getAsFile();
            if (file) {
                imageFile = file;
                return true;
            }

            return false;
        });

        if (imageFile) {
            return imageFile;
        }

        return files.find(function (file) {
            return file && /^image\//i.test(String(file.type || ''));
        }) || null;
    }

    function insertHtmlAtSelection(editable, html) {
        var selection = window.getSelection ? window.getSelection() : null;
        var range;
        var fragment;
        var lastNode;
        var wrapper;

        if (!selection || selection.rangeCount === 0 || !editable.contains(selection.anchorNode)) {
            editable.focus();
            selection = window.getSelection ? window.getSelection() : null;
        }

        if (!selection || selection.rangeCount === 0 || !editable.contains(selection.anchorNode)) {
            editable.insertAdjacentHTML('beforeend', html);
            return;
        }

        range = selection.getRangeAt(0);
        range.deleteContents();
        wrapper = document.createElement('div');
        wrapper.innerHTML = html;
        fragment = document.createDocumentFragment();

        while (wrapper.firstChild) {
            lastNode = fragment.appendChild(wrapper.firstChild);
        }

        range.insertNode(fragment);
        if (lastNode) {
            range.setStartAfter(lastNode);
            range.collapse(true);
            selection.removeAllRanges();
            selection.addRange(range);
        }
    }

    function htmlContainsBlockFormatting(html) {
        return /<(?:h[1-6]|p|div|section|article|ul|ol|li|blockquote|pre|table|tr|img|figure|hr)\b/i.test(String(html || ''));
    }

    function getStructuredPasteBlocks(html) {
        var blocks;

        if (!html || !htmlContainsBlockFormatting(html)) {
            return [];
        }

        blocks = htmlToBlocks(html, true).map(normalizeBlock).filter(function (block) {
            return block && typeof block.type === 'string';
        });

        if (blocks.length === 0) {
            return [];
        }

        if (blocks.length > 1 || blocks[0].type !== 'paragraph') {
            return blocks;
        }

        return /<(?:h[1-6]|ul|ol|blockquote|pre|table|tr|img|figure|hr)\b/i.test(String(html))
            ? blocks
            : [];
    }

    function getBlockIndexFromElement(element) {
        var blockElement = element && element.closest ? element.closest('.ce-block') : null;
        var editorRoot = blockElement && blockElement.closest ? blockElement.closest('.codex-editor') : null;
        var redactor = editorRoot && editorRoot.querySelector ? editorRoot.querySelector('.codex-editor__redactor') : null;
        var blockScope = redactor || editorRoot || (blockElement ? blockElement.parentElement : null);
        var blocks;

        if (!blockElement || !blockScope || !blockScope.querySelectorAll) {
            return -1;
        }

        blocks = Array.prototype.slice.call(blockScope.querySelectorAll('.ce-block'));
        return blocks.indexOf(blockElement);
    }

    function insertEditorBlocksFromPaste(api, editable, blocks, replaceEmptyCurrent) {
        var blocksApi = api && api.blocks ? api.blocks : null;
        var domIndex = getBlockIndexFromElement(editable);
        var currentIndex = domIndex;
        var shouldReplaceCurrent = replaceEmptyCurrent !== false
            && stripTags(editable ? editable.innerHTML || '' : '').trim() === '';
        var insertIndex;
        var insertedCount = 0;
        var indexedInsertedCount = 0;

        if (!blocksApi || typeof blocksApi.insert !== 'function' || !Array.isArray(blocks) || blocks.length === 0) {
            return 0;
        }

        if (currentIndex < 0 && typeof blocksApi.getCurrentBlockIndex === 'function') {
            try {
                currentIndex = blocksApi.getCurrentBlockIndex();
            } catch (_error) {
                currentIndex = -1;
            }
        }

        insertIndex = currentIndex >= 0 ? currentIndex + (shouldReplaceCurrent ? 0 : 1) : undefined;

        blocks.map(insertableBlock).forEach(function (block) {
            var insertedBlock;

            try {
            insertedBlock = blocksApi.insert(block.type, block.data || {}, undefined, typeof insertIndex === 'number' ? insertIndex + indexedInsertedCount : undefined, true, false, block.id);
                if (insertedBlock) {
                    insertedCount += 1;
                    if (typeof insertIndex === 'number') {
                        indexedInsertedCount += 1;
                    }
                }
                if (
                    insertedBlock
                    && insertedBlock.id
                    && block.tunes
                    && Object.keys(block.tunes).length > 0
                    && typeof blocksApi.update === 'function'
                ) {
                    Promise.resolve(blocksApi.update(insertedBlock.id, block.data || {}, block.tunes)).catch(function (tuneError) {
                        logWarn('Copied block tunes could not be restored.', tuneError);
                    });
                }
            } catch (error) {
                logWarn('Indexed paste block insert failed.', error);

                try {
                    insertedBlock = blocksApi.insert(block.type, block.data || {}, undefined, undefined, undefined, false, block.id);
                    if (insertedBlock) {
                        insertedCount += 1;
                    }
                    if (
                        insertedBlock
                        && insertedBlock.id
                        && block.tunes
                        && Object.keys(block.tunes).length > 0
                        && typeof blocksApi.update === 'function'
                    ) {
                        Promise.resolve(blocksApi.update(insertedBlock.id, block.data || {}, block.tunes)).catch(function (tuneError) {
                            logWarn('Copied block tunes could not be restored.', tuneError);
                        });
                    }
                } catch (fallbackError) {
                    logWarn('Paste block insert failed.', fallbackError);
                }
            }
        });

        if (shouldReplaceCurrent && currentIndex >= 0 && insertedCount > 0 && typeof blocksApi.delete === 'function') {
            try {
                blocksApi.delete(currentIndex + indexedInsertedCount);
            } catch (deleteError) {
                logWarn('Original empty block could not be removed after paste.', deleteError);
            }
        }

        if (insertedCount > 0 && api && api.caret && typeof api.caret.setToBlock === 'function') {
            window.setTimeout(function () {
                try {
                    api.caret.setToBlock(typeof insertIndex === 'number' ? insertIndex + insertedCount - 1 : currentIndex + insertedCount, 'end');
                } catch (_error) {
                    // Caret placement is a UX enhancement; inserted blocks already exist.
                }
            }, 0);
        }

        return insertedCount;
    }

    function bindEditablePasteBehavior(editable, api) {
        if (!editable || editable.dataset.cmsPasteBound === '1') {
            return;
        }

        editable.dataset.cmsPasteBound = '1';
        editable.addEventListener('paste', function (event) {
            var clipboardData = event.clipboardData || window.clipboardData || null;
            var html = clipboardData && typeof clipboardData.getData === 'function' ? clipboardData.getData('text/html') : '';
            var text = clipboardData && typeof clipboardData.getData === 'function' ? clipboardData.getData('text/plain') : '';
            var structuredBlocks;
            var insertHtml;

            if (clipboardData && typeof editable.cmsCustomPasteHandler === 'function') {
                try {
                    if (editable.cmsCustomPasteHandler(event, { clipboardData: clipboardData, html: html, text: text }) === true || event.defaultPrevented) {
                        return;
                    }
                } catch (error) {
                    logWarn('Custom editable paste handler failed.', error);
                }
            }

            if (!clipboardData || clipboardHasImageFile(clipboardData) || (html === '' && text === '')) {
                return;
            }

            // Audit 4.2.0 (AP-16.3): Ein eingefügter Link zu YouTube, Vimeo, Google Maps usw. wird zum Embed-Block. Editor.js
            // erkennt das über die Muster des Embed-Tools; der Absatz darf den Link dafür nicht selbst als Text einsetzen.
            if (html === '' && isEmbedServiceUrl(text)) {
                return;
            }

            structuredBlocks = getStructuredPasteBlocks(html);
            if (structuredBlocks.length > 0 && insertEditorBlocksFromPaste(api, editable, structuredBlocks)) {
                event.preventDefault();
                event.stopPropagation();
                return;
            }

            if (html === '' && isImageUrlCandidate(text) && insertEditorBlocksFromPaste(api, editable, [{
                type: 'image',
                data: newBlockData('image', { file: { url: text.trim() }, caption: '' })
            }])) {
                event.preventDefault();
                event.stopPropagation();
                return;
            }

            insertHtml = html !== ''
                ? sanitizeEditableHtml(html)
                : escapeHtml(text).replace(/\r\n|\r|\n/g, '<br>');

            if (insertHtml === '') {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            insertHtmlAtSelection(editable, insertHtml);
            editable.dispatchEvent(new Event('input', { bubbles: true }));
        }, true);
    }

    function getSelectedCmsEditorBlockIndices(holder) {
        if (!holder || typeof holder.querySelectorAll !== 'function') {
            return [];
        }

        return Array.prototype.slice.call(holder.querySelectorAll('.ce-block--selected')).map(function (element) {
            return getBlockIndexFromElement(element);
        }).filter(function (index, position, indices) {
            return index >= 0 && indices.indexOf(index) === position;
        }).sort(function (left, right) {
            return left - right;
        });
    }

    function copySelectedCmsEditorBlocks(editor, holder) {
        var indices = getSelectedCmsEditorBlockIndices(holder);
        var blocksApi = editor && editor.blocks ? editor.blocks : null;

        if (!blocksApi || typeof blocksApi.getBlockByIndex !== 'function' || indices.length === 0) {
            return Promise.resolve(false);
        }

        return Promise.all(indices.map(function (index) {
            var block = blocksApi.getBlockByIndex(index);

            if (!block || typeof block.save !== 'function') {
                return null;
            }

            return savedBlock(block);
        })).then(function (blocks) {
            blocks = blocks.filter(Boolean);
            return blocks.length > 0 ? writeCmsBlocksToClipboard(blocks) : false;
        });
    }

    /** Ausgeschnittene Blöcke entfernen; an ihrer Stelle bleibt wie beim Ausschneiden von Editor.js selbst ein leerer Absatz. */
    function removeSelectedCmsEditorBlocks(editor, holder) {
        var indices = getSelectedCmsEditorBlockIndices(holder);

        if (indices.length === 0) {
            return;
        }
        editor.blocks.insert('paragraph', {}, undefined, indices[0], true);
        indices.reverse().forEach(function (index) {
            editor.blocks.delete(index + 1);
        });
        editor.caret.setToBlock(indices[indices.length - 1], 'start');
    }

    function bindCmsBlockClipboardBehavior(holder, editor) {
        var pasteHandler;
        var keydownHandler;
        var transferHandler;
        var transfer;

        if (!holder || !editor || holder.dataset.cmsBlockClipboardBound === '1') {
            return function () {};
        }

        pasteHandler = function (event) {
            var clipboardData = event.clipboardData || window.clipboardData || null;
            var text = clipboardData && typeof clipboardData.getData === 'function'
                ? clipboardData.getData('text/plain')
                : '';
            var pasted = parseCmsBlockClipboardText(text, editor);
            var blocks = pasted.blocks;
            var insertedCount;
            var message;

            if (blocks.length === 0 && pasted.missing === 0) {
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();
            insertedCount = insertEditorBlocksFromPaste(editor, event.target || holder, blocks, false);
            if (blocks.length > 0 && insertedCount === 0) {
                showCmsEditorNotice(editor, 'Die kopierten Blöcke konnten in diesem Editor nicht eingefügt werden.', 'error');
                return;
            }

            message = insertedCount === blocks.length
                ? (insertedCount === 1 ? 'Block eingefügt.' : insertedCount + ' Blöcke eingefügt.')
                : insertedCount + ' von ' + blocks.length + ' Blöcken eingefügt.';
            if (pasted.missing > 0) {
                message = (blocks.length > 0 ? message + ' ' : '') + (pasted.missing === 1
                    ? 'Ein Block fehlt oder steht nur als Text da, weil sein Plugin nicht aktiv ist.'
                    : pasted.missing + ' Blöcke fehlen oder stehen nur als Text da, weil ihr Plugin nicht aktiv ist.');
            }
            showCmsEditorNotice(editor, message, insertedCount === blocks.length && pasted.missing === 0 ? 'success' : 'error');
        };

        // Kopieren und Ausschneiden gehen denselben Weg. Editor.js legte sonst den sichtbaren Text samt Menübeschriftungen ab (4.5.0).
        transfer = function (event, cut) {
            if (getSelectedCmsEditorBlockIndices(holder).length === 0) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            copySelectedCmsEditorBlocks(editor, holder).then(function (copied) {
                if (!copied) {
                    throw new Error('Markierte Blöcke konnten nicht kopiert werden.');
                }
                if (cut) {
                    removeSelectedCmsEditorBlocks(editor, holder);
                }
                showCmsEditorNotice(editor, cut ? 'Markierte Blöcke ausgeschnitten.' : 'Markierte Blöcke kopiert.', 'success');
            }).catch(function (error) {
                showCmsEditorNotice(editor, error && error.message ? error.message : 'Blöcke konnten nicht kopiert werden.', 'error');
            });
        };

        keydownHandler = function (event) {
            var key = (event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey ? String(event.key || '').toLowerCase() : '';

            if (key === 'c' || (key === 'x' && !editor.cmsReadOnly)) {
                transfer(event, key === 'x');
            }
        };
        // Aus dem Menü des Browsers; Editor.js hört am Dokument darauf. Andere Eingabefelder und das eigene Hilfsfeld bleiben unberührt.
        transferHandler = function (event) {
            if (!(event.target && /^(?:INPUT|TEXTAREA)$/.test(event.target.nodeName) && !holder.contains(event.target))) {
                transfer(event, event.type === 'cut' && !editor.cmsReadOnly);
            }
        };

        holder.dataset.cmsBlockClipboardBound = '1';
        document.addEventListener('copy', transferHandler, true);
        document.addEventListener('cut', transferHandler, true);
        holder.addEventListener('paste', pasteHandler, true);
        holder.addEventListener('keydown', keydownHandler, true);

        return function () {
            document.removeEventListener('copy', transferHandler, true);
            document.removeEventListener('cut', transferHandler, true);
            holder.removeEventListener('paste', pasteHandler, true);
            holder.removeEventListener('keydown', keydownHandler, true);
            delete holder.dataset.cmsBlockClipboardBound;
        };
    }

    function createInput(type, className, value, placeholder) {
        var input = document.createElement('input');
        input.type = type || 'text';
        input.className = className || 'form-control';
        input.value = value || '';
        if (placeholder) {
            input.placeholder = placeholder;
        }
        return input;
    }

    function normalizeLibraryImageItem(item) {
        var source = item && typeof item === 'object' ? item : {};
        var url = sanitizeEditableUrl(source.url || source.src || source.path || '');

        if (url === '') {
            return null;
        }

        return {
            file: {
                url: url,
                name: String(source.name || source.filename || '').trim(),
                path: String(source.path || '').trim(),
                size: Number(source.size || 0) || 0
            },
            caption: String(source.caption || source.alt || source.title || '').trim()
        };
    }

    function fetchImageLibraryItems(config) {
        var settings = config && typeof config === 'object' ? config : {};
        var endpoint = settings.uploadUrl || '';
        var headers = { 'X-Requested-With': 'XMLHttpRequest' };

        if (settings.csrfToken) {
            headers['X-CSRF-Token'] = settings.csrfToken;
        }

        if (!endpoint || typeof fetch !== 'function') {
            return Promise.reject(new Error('Mediathek-Endpunkt ist nicht verfügbar.'));
        }

        return fetch(buildMediaUrl(endpoint, 'list_images'), {
            method: 'GET',
            credentials: 'same-origin',
            headers: headers
        }).then(function (response) {
            return parseEditorJsonResponse(response, 'Mediathek konnte nicht geladen werden.');
        }).then(function (payload) {
            if (!payload || !payload.success) {
                throw new Error(String(payload && payload.message ? payload.message : 'Mediathek konnte nicht geladen werden.'));
            }

            return (Array.isArray(payload.items) ? payload.items : []).map(normalizeLibraryImageItem).filter(Boolean);
        });
    }

    /**
     * Tasten auf Bedienelementen eigener Block-Tools (Knöpfe, Felder, Auswahllisten) nicht an Editor.js weitergeben:
     * Enter auf „Aus Mediathek wählen“ löst sonst keinen Klick aus, sondern legt einen neuen Absatz an (Audit 4.3.6, AJS-05).
     * Enter in einem Eingabefeld sendet das Formular nicht ab. Tastenkürzel mit Strg/Cmd (Rückgängig) bleiben beim Editor.
     */
    function bindToolKeyboardIsolation(wrapper) {
        if (!wrapper || typeof wrapper.addEventListener !== 'function') {
            return;
        }
        wrapper.addEventListener('keydown', function (event) {
            var target = event.target;
            var tagName = target && target.tagName ? String(target.tagName).toUpperCase() : '';

            if (['BUTTON', 'INPUT', 'SELECT', 'TEXTAREA'].indexOf(tagName) === -1) {
                return;
            }
            if ((event.ctrlKey || event.metaKey) && String(event.key).toLowerCase() !== 'a') {
                return;
            }
            if (event.key === 'Enter' && tagName === 'INPUT' && ['checkbox', 'radio', 'file', 'button', 'submit'].indexOf(String(target.type || '').toLowerCase()) === -1) {
                event.preventDefault();
            }
            event.stopPropagation();
        });
    }

    function createImageLibraryPicker(config, options) {
        var settings = options && typeof options === 'object' ? options : {};
        var multiple = settings.multiple !== false;
        var selectedUrls = new Set(Array.isArray(settings.selectedUrls) ? settings.selectedUrls : []);
        var selectedItems = new Map();
        var overlay = createElement('div', 'cms-editorjs-media-picker');
        var dialog = createElement('div', 'cms-editorjs-media-picker__dialog');
        var header = createElement('div', 'cms-editorjs-media-picker__header');
        var title = createElement('strong', '', settings.title || 'Bild aus Mediathek auswählen');
        var closeButton = createElement('button', 'btn btn-sm btn-outline-secondary', 'Schließen');
        var search = createInput('search', 'form-control form-control-sm', '', 'Mediathek durchsuchen ...');
        var status = createElement('div', 'cms-editorjs-media-picker__status', 'Lade Mediathek ...');
        var grid = createElement('div', 'cms-editorjs-media-picker__grid');
        var footer = createElement('div', 'cms-editorjs-media-picker__footer');
        var applyButton = createElement('button', 'btn btn-sm btn-primary', multiple ? 'Auswahl übernehmen' : 'Bild übernehmen');
        var items = [];
        // Auslöser (z. B. „Aus Mediathek wählen“) für die Fokus-Rückgabe beim Schließen (Audit 4.3.6, AJS-04).
        var trigger = settings.trigger instanceof HTMLElement
            ? settings.trigger
            : (document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null);
        var closed = false;

        function closePicker() {
            if (closed) {
                return;
            }
            closed = true;
            overlay.remove();
            document.removeEventListener('keydown', handleKeydown, true);
            if (trigger && trigger.isConnected && typeof trigger.focus === 'function') {
                trigger.focus({ preventScroll: true });
            }
        }

        function focusableElements() {
            return Array.prototype.slice.call(dialog.querySelectorAll('button, input, select, textarea, a[href], [tabindex]:not([tabindex="-1"])'))
                .filter(function (element) {
                    return !element.disabled && !element.hidden && element.getClientRects().length > 0;
                });
        }

        // Capture-Phase am Dokument: Escape und Tab erreichen weder Editor.js noch andere Dialoge (aria-modal).
        function handleKeydown(event) {
            var focusable;
            var first;
            var last;
            var active = document.activeElement;

            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                closePicker();
                return;
            }
            if (event.key !== 'Tab') {
                return;
            }
            focusable = focusableElements();
            if (focusable.length === 0) {
                event.preventDefault();
                return;
            }
            first = focusable[0];
            last = focusable[focusable.length - 1];
            if (!dialog.contains(active)) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
            } else if (event.shiftKey && active === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && active === last) {
                event.preventDefault();
                first.focus();
            }
        }

        function applySelection() {
            var selection = Array.from(selectedItems.values());

            if (!multiple && selection.length === 0 && items.length > 0) {
                selection = [items[0]];
            }

            if (selection.length === 0) {
                status.textContent = 'Bitte mindestens ein Bild auswählen.';
                return;
            }

            if (typeof settings.onSelect === 'function') {
                settings.onSelect(selection);
            }
            closePicker();
        }

        function updateApplyButtonLabel() {
            if (!multiple) {
                return;
            }

            applyButton.textContent = selectedItems.size > 0
                ? 'Auswahl übernehmen (' + selectedItems.size + ')'
                : 'Auswahl übernehmen';
        }

        function filterItems() {
            var query = String(search.value || '').trim().toLowerCase();

            return query === '' ? items : items.filter(function (item) {
                var file = item.file || {};
                var haystack = [file.name || '', file.path || '', item.caption || '', file.url || ''].join(' ').toLowerCase();

                return haystack.indexOf(query) !== -1;
            });
        }

        function renderItems() {
            var filteredItems = filterItems();

            clearElement(grid);
            status.textContent = filteredItems.length + (filteredItems.length === 1 ? ' Bild verfügbar' : ' Bilder verfügbar');

            if (filteredItems.length === 0) {
                grid.appendChild(createElement('div', 'cms-editorjs-media-picker__empty', 'Keine passenden Bilder gefunden.'));
                return;
            }

            filteredItems.forEach(function (item) {
                var file = item.file || {};
                var url = String(file.url || '');
                var button = createElement('button', 'cms-editorjs-media-picker__item');
                var image = preparePreviewImage(document.createElement('img'), false);
                var label = createElement('span', '', file.name || file.path || 'Bild');
                var isSelected = selectedItems.has(url) || selectedUrls.has(url);

                if (isSelected) {
                    selectedItems.set(url, item);
                }

                button.type = 'button';
                button.classList.toggle('is-selected', isSelected);
                button.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                setPreviewImageSource(image, url, item.caption || file.name || '');
                button.appendChild(image);
                button.appendChild(label);
                button.addEventListener('click', function () {
                    if (!multiple) {
                        selectedItems.clear();
                        selectedItems.set(url, item);
                        applySelection();
                        return;
                    }

                    if (selectedItems.has(url)) {
                        selectedItems.delete(url);
                        selectedUrls.delete(url);
                        button.classList.remove('is-selected');
                        button.setAttribute('aria-pressed', 'false');
                    } else {
                        selectedItems.set(url, item);
                        selectedUrls.add(url);
                        button.classList.add('is-selected');
                        button.setAttribute('aria-pressed', 'true');
                    }
                    updateApplyButtonLabel();
                });
                grid.appendChild(button);
            });

            updateApplyButtonLabel();
        }

        overlay.dataset.cmsEditorUi = 'true';
        overlay.dataset.mutationFree = 'true';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('aria-label', settings.title || 'Mediathek');
        closeButton.type = 'button';
        applyButton.type = 'button';

        header.appendChild(title);
        header.appendChild(closeButton);
        footer.appendChild(status);
        if (multiple) {
            footer.appendChild(applyButton);
        }
        dialog.appendChild(header);
        dialog.appendChild(search);
        dialog.appendChild(grid);
        dialog.appendChild(footer);
        overlay.appendChild(dialog);
        document.body.appendChild(overlay);
        document.addEventListener('keydown', handleKeydown, true);
        dialog.tabIndex = -1;
        closeButton.focus({ preventScroll: true });

        closeButton.addEventListener('click', closePicker);
        overlay.addEventListener('click', function (event) {
            if (event.target === overlay) {
                closePicker();
            }
        });
        search.addEventListener('input', renderItems);
        applyButton.addEventListener('click', applySelection);

        fetchImageLibraryItems(config).then(function (loadedItems) {
            if (closed) {
                return;
            }
            items = loadedItems;
            renderItems();
            search.focus({ preventScroll: true });
        }).catch(function (error) {
            if (closed) {
                return;
            }
            status.textContent = error && error.message ? error.message : 'Mediathek konnte nicht geladen werden.';
            clearElement(grid);
            grid.appendChild(createElement('div', 'cms-editorjs-media-picker__empty', status.textContent));
            // Fokus bleibt im Dialog („Schließen“), nicht hinter dem Overlay.
            closeButton.focus({ preventScroll: true });
        });
    }

    function applyTextBlockPresentation(wrapper, editable, alignment, spacing) {
        var safeAlignment = ['left', 'center', 'right', 'justify'].indexOf(alignment) !== -1 ? alignment : 'left';
        var safeSpacing = ['compact', 'normal', 'relaxed', 'loose'].indexOf(spacing) !== -1 ? spacing : 'normal';

        if (wrapper) {
            wrapper.dataset.alignment = safeAlignment;
            wrapper.dataset.spacing = safeSpacing;
        }
        if (editable) {
            editable.style.textAlign = safeAlignment === 'justify' ? 'justify' : safeAlignment;
            editable.style.marginBottom = safeSpacing === 'compact' ? '0.25rem' : (safeSpacing === 'relaxed' ? '1rem' : (safeSpacing === 'loose' ? '1.6rem' : '0.65rem'));
        }
    }

    function applyHeaderLevelPresentation(wrapper, editable, level) {
        var safeLevel = Math.min(4, Math.max(2, parseInt(level || 2, 10) || 2));

        if (wrapper) {
            wrapper.dataset.level = String(safeLevel);
        }
        if (editable) {
            editable.dataset.level = String(safeLevel);
        }
    }

    function insertLineBreakAtSelection() {
        var selection = window.getSelection ? window.getSelection() : null;
        var range;
        var br;

        if (!selection || selection.rangeCount === 0) {
            return;
        }

        range = selection.getRangeAt(0);
        range.deleteContents();
        br = document.createElement('br');
        range.insertNode(br);
        range.setStartAfter(br);
        range.collapse(true);
        selection.removeAllRanges();
        selection.addRange(range);
    }

    function getFragmentHtml(fragment) {
        var wrapper = document.createElement('div');

        wrapper.appendChild(fragment);
        return sanitizeEditableHtml(wrapper.innerHTML || '');
    }

    function splitEditableAtSelection(editable) {
        var selection = window.getSelection ? window.getSelection() : null;
        var range;
        var afterRange;
        var afterHtml;

        if (!selection || selection.rangeCount === 0 || !editable.contains(selection.anchorNode)) {
            return '';
        }

        range = selection.getRangeAt(0);
        if (!range.collapsed) {
            range.deleteContents();
        }

        afterRange = document.createRange();
        afterRange.setStart(range.startContainer, range.startOffset);
        afterRange.setEnd(editable, editable.childNodes.length);
        afterHtml = getFragmentHtml(afterRange.extractContents());

        editable.innerHTML = sanitizeEditableHtml(editable.innerHTML || '');
        return afterHtml;
    }

    function insertParagraphAfterCurrent(api, editable, text) {
        var blocks = api && api.blocks ? api.blocks : null;
        var index = getBlockIndexFromElement(editable);

        if (!blocks || typeof blocks.insert !== 'function') {
            insertLineBreakAtSelection();
            return;
        }

        if (index < 0 && typeof blocks.getCurrentBlockIndex === 'function') {
            try {
                index = blocks.getCurrentBlockIndex();
            } catch (_error) {
                index = -1;
            }
        }

        try {
            blocks.insert('paragraph', { text: sanitizeEditableHtml(text || '') }, undefined, Math.max(0, index + 1), true);
        } catch (error) {
            if (index >= 0) {
                logWarn('Indexed paragraph insert failed.', error);
                return;
            }

            try {
                blocks.insert('paragraph', { text: sanitizeEditableHtml(text || '') });
            } catch (fallbackError) {
                logWarn('Paragraph insert failed.', fallbackError);
                return;
            }
        }

        if (api && api.caret && typeof api.caret.setToBlock === 'function') {
            window.setTimeout(function () {
                try {
                    api.caret.setToBlock(Math.max(0, index + 1), 'start');
                } catch (_error) {
                    // Caret placement is a UX enhancement; content insertion already succeeded.
                }
            }, 0);
        }
    }

    /** Eingabetaste vor dem ersten Zeichen: Der leere Absatz kommt davor, der Text behält seinen Block samt Art, Kennung und Notizen (4.5.1). */
    function insertParagraphBeforeCurrent(api, editable, html) {
        var index = getBlockIndexFromElement(editable);

        if (index < 0 || !api || !api.blocks || typeof api.blocks.insert !== 'function') {
            return false;
        }
        editable.innerHTML = sanitizeEditableHtml(html);
        try {
            api.blocks.insert('paragraph', { text: '' }, undefined, index, false);
        } catch (error) {
            logWarn('Paragraph insert failed.', error);
        }
        window.setTimeout(function () {
            try {
                api.caret.setToBlock(index + 1, 'start');
            } catch (_error) {
                // Der Text steht schon richtig, nur der Cursor nicht.
            }
        }, 0);

        return true;
    }

    function bindEditableEnterBehavior(editable, api) {
        if (!editable || editable.dataset.cmsEnterBound === '1') {
            return;
        }

        editable.dataset.cmsEnterBound = '1';
        editable.addEventListener('keydown', function (event) {
            var trailingHtml;

            if (event.key !== 'Enter' || event.isComposing) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            if (event.shiftKey || event.altKey) {
                insertLineBreakAtSelection();
                return;
            }

            trailingHtml = splitEditableAtSelection(editable);
            if (editable.textContent === '' && trailingHtml !== '' && insertParagraphBeforeCurrent(api, editable, trailingHtml)) {
                return;
            }
            insertParagraphAfterCurrent(api, editable, trailingHtml);
        });
    }

    function bindEditableLineBreakEnterBehavior(editable) {
        if (!editable || editable.dataset.cmsLineBreakEnterBound === '1') {
            return;
        }

        editable.dataset.cmsLineBreakEnterBound = '1';
        editable.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' || event.isComposing) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            insertLineBreakAtSelection();
            notifyToolChanged(editable);
        });
    }

    function bindEditableFocusNextOnEnter(editable, nextEditable) {
        if (!editable || editable.dataset.cmsFocusNextEnterBound === '1') {
            return;
        }

        editable.dataset.cmsFocusNextEnterBound = '1';
        editable.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' || event.isComposing) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            if (nextEditable && typeof nextEditable.focus === 'function') {
                nextEditable.focus();
            }
        });
    }

    class ParagraphTool {
        constructor(options) {
            options = options || {};
            this.data = normalizeTextBlockData(options.data || {}, 'paragraph');
            this.api = options.api || null;
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }
        static get toolbox() {
            return { title: 'Text', icon: '¶' };
        }
        static get sanitize() {
            return {
                text: getInlineSanitizeConfig(),
                alignment: false,
                spacing: false
            };
        }
        static get isReadOnlySupported() {
            return true;
        }
        static get conversionConfig() {
            return {
                export: function (data) { return stripTags(data && data.text ? data.text : ''); },
                import: function (text) { return { text: sanitizeEditableHtml(text || '') }; }
            };
        }
        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--paragraph');
            var text = createEditable('form-control cms-editorjs-editable cms-editorjs-paragraph', this.data.text || '', 'Text schreiben ...', this.api, this.readOnly);

            wrapper.appendChild(text);
            this.nodes = { wrapper: wrapper, text: text };
            if (!this.readOnly) {
                bindEditableEnterBehavior(text, this.api);
            }
            applyTextBlockPresentation(wrapper, text, this.data.alignment || 'left', this.data.spacing || 'normal');

            return wrapper;
        }
        save() {
            return normalizeTextBlockData({
                text: this.nodes.text ? this.nodes.text.innerHTML.trim() : '',
                alignment: this.nodes.wrapper ? this.nodes.wrapper.dataset.alignment : 'left',
                spacing: this.nodes.wrapper ? this.nodes.wrapper.dataset.spacing : 'normal'
            }, 'paragraph');
        }
    }

    window.CmsParagraphTool = ParagraphTool;

    class HeaderTool {
        constructor(options) {
            options = options || {};
            this.data = normalizeTextBlockData(options.data || {}, 'header');
            this.api = options.api || null;
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }
        static get toolbox() {
            return { title: 'Überschrift', icon: '<b>H</b>' };
        }
        static get sanitize() {
            return {
                text: getInlineSanitizeConfig(),
                level: false,
                alignment: false,
                spacing: false
            };
        }
        static get isReadOnlySupported() {
            return true;
        }
        static get conversionConfig() {
            return {
                export: function (data) { return stripTags(data && data.text ? data.text : ''); },
                import: function (text) { return { text: sanitizeEditableHtml(text || ''), level: 2 }; }
            };
        }
        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--header');
            var text = createEditable('form-control cms-editorjs-editable cms-editorjs-header', this.data.text || '', 'Überschrift', this.api, this.readOnly);
            var options = this.createHeaderOptions(wrapper, text, this.readOnly);

            wrapper.appendChild(text);
            wrapper.appendChild(options);
            this.nodes = { wrapper: wrapper, text: text };
            if (!this.readOnly) {
                bindEditableEnterBehavior(text, this.api);
            }
            applyTextBlockPresentation(wrapper, text, this.data.alignment || 'left', this.data.spacing || 'normal');
            applyHeaderLevelPresentation(wrapper, text, this.data.level || 2);
            return wrapper;
        }
        createHeaderOptions(wrapper, text, readOnly) {
            var options = createElement('div', 'cms-editorjs-floating-options cms-editorjs-header-options');
            var label = createElement('span', 'cms-editorjs-floating-options__label', 'Überschrift');

            options.dataset.cmsEditorUi = 'true';
            options.dataset.mutationFree = 'true';
            options.appendChild(label);

            [2, 3, 4].forEach(function (level) {
                var button = createElement('button', 'cms-editorjs-floating-options__button', 'H' + level);
                button.type = 'button';
                button.disabled = !!readOnly;
                button.addEventListener('click', function (event) {
                    event.preventDefault();
                    if (readOnly) {
                        return;
                    }
                    applyHeaderLevelPresentation(wrapper, text, level);
                    notifyToolChanged(wrapper);
                });
                options.appendChild(button);
            });

            return options;
        }
        save() {
            return normalizeTextBlockData({
                text: this.nodes.text ? this.nodes.text.innerHTML.trim() : '',
                level: Math.min(4, Math.max(2, parseInt(this.nodes.wrapper ? this.nodes.wrapper.dataset.level : '2', 10) || 2)),
                alignment: this.nodes.wrapper ? this.nodes.wrapper.dataset.alignment : 'left',
                spacing: this.nodes.wrapper ? this.nodes.wrapper.dataset.spacing : 'normal'
            }, 'header');
        }
    }

    window.CmsHeaderTool = HeaderTool;

    class ListTool {
        constructor(options) {
            options = options || {};
            this.data = normalizeListData(options.data || {});
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }
        static get toolbox() {
            return { title: 'Liste', icon: '☰' };
        }
        static get sanitize() {
            return {
                style: false,
                meta: {},
                items: getInlineSanitizeConfig()
            };
        }
        static get isReadOnlySupported() {
            return true;
        }
        static get conversionConfig() {
            return {
                export: function (data) {
                    return normalizeListData(data || {}).items.map(function (item) {
                        return stripTags(item.content || '');
                    }).join('\n');
                },
                import: function (text) {
                    return normalizeListData({
                        style: 'unordered',
                        items: String(text || '').split('\n').map(function (line) { return line.trim(); }).filter(Boolean)
                    });
                }
            };
        }
        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--list');
            var style = document.createElement('select');
            var textarea = document.createElement('textarea');
            ['unordered', 'ordered', 'checklist'].forEach(function (value) {
                var option = document.createElement('option');
                option.value = value;
                option.textContent = value === 'ordered' ? 'Nummeriert' : (value === 'checklist' ? 'Checkliste' : 'Aufzählung');
                style.appendChild(option);
            });
            style.className = 'form-select form-select-sm mb-2';
            style.value = ['ordered', 'unordered', 'checklist'].indexOf(this.data.style) !== -1 ? this.data.style : 'unordered';
            style.disabled = this.readOnly;
            textarea.className = 'form-control';
            textarea.rows = 5;
            textarea.readOnly = this.readOnly;
            textarea.value = Array.isArray(this.data.items) ? this.data.items.map(function (item) {
                var content = stripTags(item && typeof item === 'object' ? item.content : item);
                var checked = !!(item && typeof item === 'object' && ((item.meta && item.meta.checked) || item.checked));

                return style.value === 'checklist' ? (checked ? '[x] ' : '[ ] ') + content : content;
            }).join('\n') : '';
            textarea.placeholder = 'Ein Listenpunkt pro Zeile' + (style.value === 'checklist' ? ' – optional mit [x] erledigt markieren' : '');
            style.addEventListener('change', function () {
                textarea.placeholder = 'Ein Listenpunkt pro Zeile' + (style.value === 'checklist' ? ' – optional mit [x] erledigt markieren' : '');
            });
            wrapper.appendChild(style);
            wrapper.appendChild(textarea);
            this.nodes = { style: style, textarea: textarea };
            return wrapper;
        }
        save() {
            var style = this.nodes.style ? this.nodes.style.value : 'unordered';
            return normalizeListData({
                style: style,
                items: String(this.nodes.textarea ? this.nodes.textarea.value : '').split('\n').map(function (item) {
                    var line = item.trim();
                    var checked = /^\[(?:x|X|✓|✔)\]\s*/.test(line);
                    var unchecked = /^\[\s\]\s*/.test(line);
                    var content = line.replace(/^\[(?:x|X|✓|✔|\s)\]\s*/, '').trim();

                    if (style === 'checklist') {
                        return {
                            content: content,
                            meta: { checked: checked && !unchecked },
                            items: []
                        };
                    }

                    return content;
                }).filter(function (item) {
                    return typeof item === 'string'
                        ? item !== ''
                        : !!(item && stripTags(item.content || '') !== '');
                })
            });
        }
    }

    window.CmsListTool = ListTool;

    class ImageTool {
        constructor(options) {
            options = options || {};
            this.data = normalizeImageData(options.data || {});
            this.config = options.config || {};
            this.block = options.block || null;
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }
        static get toolbox() {
            return { title: 'Bild', icon: '▧' };
        }
        static get sanitize() {
            return {
                url: false,
                caption: false,
                // Reiner Text: Das Bereinigen machte aus „&“ sonst „&amp;“.
                alt: true,
                alignment: false,
                size: false,
                widthPreset: false,
                borderStyle: false,
                imageFit: false,
                objectFit: false,
                maxHeight: false,
                sourceUrl: false,
                withBorder: false,
                withBackground: false,
                stretched: false,
                rounded: false,
                shadow: false
            };
        }
        static get pasteConfig() {
            return {
                tags: ['IMG'],
                files: {
                    mimeTypes: ['image/*'],
                    extensions: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico']
                },
                patterns: {
                    image: /^(?:https?:\/\/|\/|\.\/|\.\.\/).+\.(?:jpe?g|png|gif|webp|bmp|ico)(?:[?#].*)?$/i
                }
            };
        }
        static get isReadOnlySupported() {
            return true;
        }
        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--image');
            var url = createInput('hidden', '', (this.data.file && this.data.file.url) || this.data.url || '', '');
            var caption = createInput('text', 'form-control mb-2', this.data.caption || '', 'Bildunterschrift');
            var alt = createInput('text', 'form-control mb-2', this.data.alt || '', 'Ohne Angabe gilt die Bildunterschrift');
            var altField = createElement('label', 'cms-editorjs-image-source-field');
            var sourceUrl = createInput('url', 'form-control mb-2', this.data.sourceUrl || '', 'https://quelle.example');
            var sourceField = createElement('label', 'cms-editorjs-image-source-field');
            var upload = createInput('file', 'form-control form-control-sm', '', '');
            var libraryButton = createElement('button', 'btn btn-sm btn-outline-primary cms-editorjs-library-button', 'Aus Mediathek wählen');
            var optionsPanel = createElement('div', 'cms-editorjs-floating-options cms-editorjs-image-options');
            var optionsLabel = createElement('span', 'cms-editorjs-floating-options__label', 'Bild');
            var settings = createElement('div', 'cms-editorjs-image-settings');
            var preview = createElement('figure', 'cms-editorjs-image-preview');
            var previewImage = preparePreviewImage(document.createElement('img'), false);
            var alignment = this.createSelect([
                ['left', 'Links'],
                ['center', 'Mittig'],
                ['right', 'Rechts']
            ], this.data.alignment || 'center');
            var size = this.createSelect([
                ['normal', 'Normal'],
                ['wide', 'Breit'],
                ['full', 'Strecken']
            ], this.data.size || this.data.widthPreset || (this.data.stretched ? 'full' : 'normal'));
            var borderStyle = this.createSelect([
                ['none', 'Kein Rahmen'],
                ['thin', 'Dünn'],
                ['medium', 'Mittel'],
                ['thick', 'Dick']
            ], this.data.borderStyle || (this.data.withBorder ? 'thin' : 'none'));
            var imageFit = this.createSelect(this.getImageFitOptions(), this.data.imageFit || this.data.objectFit || 'contain');
            var maxHeight = this.createSelect(this.getMaxHeightOptions(), this.data.maxHeight || '0');
            var withBackground = this.createCheckbox('Heller Hintergrund', !!this.data.withBackground);
            var rounded = this.createCheckbox('Ecken abrunden', this.data.rounded !== false);
            var shadow = this.createCheckbox('Leichter Schatten', !!this.data.shadow);
            var status = createElement('div', 'form-hint mt-1');
            var updatePreview = this.updatePreview.bind(this, wrapper, preview, previewImage, url, caption, alignment, size, borderStyle, imageFit, maxHeight, withBackground.input, rounded.input, shadow.input, alt);
            var self = this;

            bindToolKeyboardIsolation(wrapper);

            optionsPanel.dataset.cmsEditorUi = 'true';
            optionsPanel.dataset.mutationFree = 'true';
            upload.accept = 'image/*';
            upload.setAttribute('aria-label', 'Bilddatei hochladen');
            upload.disabled = this.readOnly;
            libraryButton.type = 'button';
            libraryButton.disabled = this.readOnly;
            upload.addEventListener('change', this.uploadSelectedFile.bind(this, url, status));
            libraryButton.addEventListener('click', this.openImageLibraryPicker.bind(this));

            caption.classList.add('cms-editorjs-image-caption');
            caption.setAttribute('aria-label', 'Bildunterschrift');
            caption.readOnly = this.readOnly;
            alt.classList.add('cms-editorjs-image-source', 'cms-editorjs-image-alt');
            alt.maxLength = IMAGE_ALT_MAX_LENGTH;
            alt.readOnly = this.readOnly;
            altField.appendChild(createElement('span', '', 'Alternativtext'));
            altField.appendChild(alt);
            sourceUrl.classList.add('cms-editorjs-image-source');
            sourceUrl.setAttribute('aria-label', 'Quellwebsite des Bildes');
            sourceUrl.readOnly = this.readOnly;
            sourceField.appendChild(createElement('span', '', 'Quellwebsite'));
            sourceField.appendChild(sourceUrl);

            [alignment, size, borderStyle, imageFit, maxHeight, withBackground.input, rounded.input, shadow.input].forEach((control) => {
                control.disabled = this.readOnly;
            });

            settings.appendChild(this.createSetting('Ausrichtung', alignment));
            settings.appendChild(this.createSetting('Breite', size));
            settings.appendChild(this.createSetting('Rahmen', borderStyle));
            settings.appendChild(this.createSetting('Skalierung', imageFit));
            settings.appendChild(this.createSetting('Max. Höhe', maxHeight));
            settings.appendChild(withBackground.wrapper);
            settings.appendChild(rounded.wrapper);
            settings.appendChild(shadow.wrapper);

            preview.appendChild(previewImage);
            [url, caption, alt, sourceUrl, alignment, size, borderStyle, imageFit, maxHeight, withBackground.input, rounded.input, shadow.input].forEach(function (element) {
                var handleControlChange = function () {
                    updatePreview();
                    if (self.block && typeof self.block.dispatchChange === 'function') {
                        self.block.dispatchChange();
                    }
                    notifyToolChanged(self.nodes.wrapper || wrapper);
                };

                element.addEventListener('input', handleControlChange);
                element.addEventListener('change', handleControlChange);
            });

            wrapper.appendChild(url);
            wrapper.appendChild(preview);
            wrapper.appendChild(caption);
            wrapper.appendChild(altField);
            wrapper.appendChild(sourceField);
            optionsPanel.appendChild(optionsLabel);
            optionsPanel.appendChild(upload);
            optionsPanel.appendChild(libraryButton);
            optionsPanel.appendChild(settings);
            wrapper.appendChild(optionsPanel);
            wrapper.appendChild(status);
            this.nodes = {
                wrapper: wrapper,
                url: url,
                caption: caption,
                alt: alt,
                sourceUrl: sourceUrl,
                upload: upload,
                libraryButton: libraryButton,
                alignment: alignment,
                size: size,
                borderStyle: borderStyle,
                imageFit: imageFit,
                maxHeight: maxHeight,
                withBackground: withBackground.input,
                rounded: rounded.input,
                shadow: shadow.input,
                preview: preview,
                previewImage: previewImage,
                status: status
            };
            updatePreview();
            return wrapper;
        }
        createSelect(options, value) {
            var select = document.createElement('select');
            select.className = 'form-select form-select-sm';
            options.forEach(function (item) {
                var option = document.createElement('option');
                option.value = item[0];
                option.textContent = item[1];
                select.appendChild(option);
            });
            select.value = value;
            return select;
        }
        createSetting(labelText, control) {
            var label = createElement('label', 'cms-editorjs-image-settings__field');
            var text = createElement('span', '', labelText);
            label.appendChild(text);
            label.appendChild(control);
            return label;
        }
        createCheckbox(labelText, checked) {
            var label = createElement('label', 'cms-editorjs-image-settings__check');
            var input = document.createElement('input');
            var text = createElement('span', '', labelText);
            input.type = 'checkbox';
            input.checked = checked;
            label.appendChild(input);
            label.appendChild(text);
            return { wrapper: label, input: input };
        }
        getImageFitOptions() {
            return [
                ['contain', 'Anpassen'],
                ['cover', 'Ausschnitt'],
                ['fill', 'Strecken'],
                ['scale-down', 'Verkleinern'],
                ['none', 'Original']
            ];
        }
        getMaxHeightOptions() {
            return [
                ['0', 'Automatisch'],
                ['200', '200 px'],
                ['300', '300 px'],
                ['400', '400 px'],
                ['500', '500 px'],
                ['600', '600 px'],
                ['800', '800 px'],
                ['1000', '1000 px']
            ];
        }
        updatePreview(wrapper, preview, image, urlInput, captionInput, alignmentInput, sizeInput, borderInput, imageFitInput, maxHeightInput, backgroundInput, roundedInput, shadowInput, altInput) {
            var url = String(urlInput.value || '').trim();
            var caption = String(altInput.value || captionInput.value || '').trim();
            var alignment = alignmentInput.value || 'center';
            var size = sizeInput.value || 'normal';
            var borderStyle = borderInput.value || 'none';
            var imageFit = normalizeImageFitValue(imageFitInput.value || 'contain', 'contain');
            var maxHeight = normalizeImageMaxHeightValue(maxHeightInput.value || '0');

            preview.className = [
                'cms-editorjs-image-preview',
                'cms-editorjs-image-preview--align-' + alignment,
                'cms-editorjs-image-preview--' + size,
                'cms-editorjs-image-preview--border-' + borderStyle,
                'cms-editorjs-image-preview--fit-' + imageFit,
                backgroundInput.checked ? 'cms-editorjs-image-preview--background' : '',
                roundedInput.checked ? 'cms-editorjs-image-preview--rounded' : '',
                shadowInput.checked ? 'cms-editorjs-image-preview--shadow' : ''
            ].filter(Boolean).join(' ');
            preview.dataset.imageFit = imageFit;
            preview.dataset.maxHeight = maxHeight;
            preview.style.setProperty('--cms-editorjs-image-fit', imageFit);
            image.style.objectFit = imageFit;
            image.style.maxHeight = maxHeight !== '0' ? maxHeight + 'px' : '';
            image.style.height = maxHeight !== '0' && ['cover', 'fill'].indexOf(imageFit) !== -1 ? maxHeight + 'px' : 'auto';

            if (url) {
                setPreviewImageSource(image, url, caption);
                preview.hidden = false;
            } else {
                setPreviewImageSource(image, '', '');
                preview.hidden = true;
            }

            wrapper.classList.toggle('is-empty', !url);
        }
        uploadSelectedFile(urlInput, status, event) {
            var file = event.target.files && event.target.files[0] ? event.target.files[0] : null;
            var validationError = validateEditorImageFile(file);
            var self = this;

            if (validationError !== '') {
                status.textContent = validationError;
                return;
            }

            if (!file) {
                return;
            }

            status.textContent = 'Upload läuft ...';
            this.uploadImageFile(file).then(function (filePayload) {
                self.forgetAlt(filePayload.url || '');
                urlInput.value = filePayload.url || '';
                urlInput.dispatchEvent(new Event('input', { bubbles: true }));
                status.textContent = 'Upload abgeschlossen.';
            }).catch(function (error) {
                status.textContent = error && error.message ? error.message : 'Upload fehlgeschlagen.';
                logWarn('Image upload failed.', error);
            });
        }
        openImageLibraryPicker(event) {
            var self = this;

            if (event) {
                event.preventDefault();
            }
            if (this.readOnly) {
                return;
            }

            createImageLibraryPicker(this.config, {
                multiple: false,
                title: 'Bild aus Mediathek auswählen',
                selectedUrls: this.nodes.url && this.nodes.url.value ? [this.nodes.url.value] : [],
                onSelect: function (items) {
                    var item = Array.isArray(items) && items[0] ? items[0] : null;
                    var file = item && item.file ? item.file : {};

                    self.setImageUrl(file.url || '', item ? (item.caption || '') : '');
                }
            });
        }
        uploadImageFile(file) {
            var endpoint = this.config.uploadUrl || '';
            var validationError = validateEditorImageFile(file);
            var body;

            if (validationError !== '') {
                return Promise.reject(new Error(validationError));
            }

            if (this.config.uploader && typeof this.config.uploader.uploadByFile === 'function') {
                return this.config.uploader.uploadByFile(file).then(function (payload) {
                    return normalizeImageResponse(payload).file;
                });
            }

            if (!file || !endpoint || typeof fetch !== 'function') {
                return Promise.reject(new Error('Upload-Endpunkt ist nicht verfügbar.'));
            }

            body = new FormData();
            body.append('action', 'upload_image');
            body.append('image', file);
            body.append('csrf_token', this.config.csrfToken || '');

            return fetch(endpoint, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: this.config.csrfToken ? { 'X-CSRF-Token': this.config.csrfToken } : {}
            }).then(function (response) {
                return parseEditorJsonResponse(response, 'Bild konnte nicht hochgeladen werden.');
            }).then(function (payload) {
                return normalizeImageResponse(payload).file;
            });
        }
        /** Der Alternativtext beschreibt das alte Bild und gilt nicht für ein anderes (4.5.4). */
        forgetAlt(nextUrl) {
            if (this.nodes.alt && this.nodes.url && this.nodes.url.value !== '' && this.nodes.url.value !== nextUrl) {
                this.nodes.alt.value = '';
            }
        }
        setImageUrl(url, caption) {
            var cleanUrl = sanitizeEditableUrl(url);

            if (cleanUrl === '') {
                return;
            }
            this.forgetAlt(cleanUrl);

            this.data = normalizeImageData(Object.assign({}, this.data, {
                file: Object.assign({}, this.data.file || {}, { url: cleanUrl }),
                caption: typeof caption === 'string' ? caption : this.data.caption
            }));

            if (this.nodes.url) {
                this.nodes.url.value = cleanUrl;
            }
            if (this.nodes.caption && typeof caption === 'string') {
                this.nodes.caption.value = caption;
            }
            if (this.nodes.url) {
                this.nodes.url.dispatchEvent(new Event('input', { bubbles: true }));
            }
            if (this.nodes.status) {
                this.nodes.status.textContent = 'Bild eingefügt.';
            }
            notifyToolChanged(this.nodes.wrapper);
        }
        handlePastedImageUrl(url, caption) {
            var cleanUrl = sanitizeEditableUrl(url);
            var self = this;

            if (cleanUrl === '') {
                return;
            }

            if (this.nodes.status) {
                this.nodes.status.textContent = 'Bild wird übernommen ...';
            }

            if (this.config.uploader && typeof this.config.uploader.uploadByUrl === 'function' && /^https?:\/\//i.test(cleanUrl)) {
                this.config.uploader.uploadByUrl(cleanUrl).then(function (payload) {
                    var filePayload = normalizeImageResponse(payload).file;
                    self.setImageUrl(filePayload.url, caption || '');
                }).catch(function (error) {
                    logWarn('Image URL upload failed, using original URL.', error);
                    self.setImageUrl(cleanUrl, caption || '');
                });
                return;
            }

            this.setImageUrl(cleanUrl, caption || '');
        }
        onPaste(event) {
            var detail = event && event.detail ? event.detail : {};
            var pastedNode;
            var file;
            var self = this;

            if (this.readOnly) {
                return;
            }

            if (event.type === 'tag') {
                pastedNode = detail.data;
                this.handlePastedImageUrl(pastedNode && pastedNode.getAttribute ? pastedNode.getAttribute('src') || '' : '', pastedNode && pastedNode.getAttribute ? pastedNode.getAttribute('alt') || '' : '');
                return;
            }

            if (event.type === 'pattern') {
                this.handlePastedImageUrl(detail.data || '', '');
                return;
            }

            if (event.type === 'file') {
                file = detail.file || null;
                if (this.nodes.status) {
                    this.nodes.status.textContent = 'Bild wird hochgeladen ...';
                }
                this.uploadImageFile(file).then(function (filePayload) {
                    self.setImageUrl(filePayload.url || '', '');
                }).catch(function (error) {
                    if (self.nodes.status) {
                        self.nodes.status.textContent = error && error.message ? error.message : 'Upload fehlgeschlagen.';
                    }
                    logWarn('Pasted image upload failed.', error);
                });
            }
        }
        save() {
            var size = this.nodes.size ? this.nodes.size.value : 'normal';
            var borderStyle = this.nodes.borderStyle ? this.nodes.borderStyle.value : 'none';

            return withAlt(normalizeImageData({
                file: { url: this.nodes.url ? this.nodes.url.value.trim() : '' },
                caption: this.nodes.caption ? this.nodes.caption.value.trim() : '',
                sourceUrl: this.nodes.sourceUrl ? this.nodes.sourceUrl.value.trim() : '',
                alignment: this.nodes.alignment ? this.nodes.alignment.value : 'center',
                size: size,
                widthPreset: size,
                borderStyle: borderStyle,
                imageFit: this.nodes.imageFit ? this.nodes.imageFit.value : 'contain',
                maxHeight: this.nodes.maxHeight ? this.nodes.maxHeight.value : '0',
                withBorder: borderStyle !== 'none',
                withBackground: !!(this.nodes.withBackground && this.nodes.withBackground.checked),
                stretched: size === 'full',
                rounded: !!(this.nodes.rounded && this.nodes.rounded.checked),
                shadow: !!(this.nodes.shadow && this.nodes.shadow.checked)
            }), this.nodes.alt ? this.nodes.alt.value : '');
        }
    }

    window.CmsImageTool = ImageTool;

    /**
     * Karussell (4.5.4): Der Block lässt sich nicht neu einfügen, aber die Alternativtexte seiner Bilder sind bearbeitbar.
     * Alles andere gibt er unverändert zurück.
     */
    class CarouselTool {
        constructor(options) {
            options = options || {};
            this.data = options.data && typeof options.data === 'object' ? options.data : [];
            this.readOnly = !!options.readOnly;
            this.inputs = [];
        }
        static get sanitize() {
            // Bildunterschriften dürfen Formatierungen enthalten; das Speichern auf dem Server bereinigt sie.
            return { url: true, caption: true, alt: true };
        }
        static get isReadOnlySupported() {
            return true;
        }
        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--gallery cms-editorjs-gallery cms-editorjs-carousel');
            var list = createElement('div', 'cms-editorjs-gallery__grid');
            var self = this;

            bindToolKeyboardIsolation(wrapper);
            wrapper.appendChild(createElement('span', 'cms-editorjs-floating-options__label', 'Karussell'));
            (Array.isArray(this.data) ? this.data : []).forEach(function (image, index) {
                var item;
                var thumb;
                var field;
                var alt;

                if (!image || typeof image !== 'object') {
                    return;
                }
                item = createElement('div', 'cms-editorjs-gallery__item');
                thumb = preparePreviewImage(document.createElement('img'), false);
                field = createElement('label', 'cms-editorjs-gallery__field');
                alt = createInput('text', 'form-control form-control-sm cms-editorjs-image-alt', image.alt || '', 'Was ist zu sehen?');
                setPreviewImageSource(thumb, sanitizeEditableUrl(image.url || ''), image.alt || '');
                alt.maxLength = IMAGE_ALT_MAX_LENGTH;
                alt.readOnly = self.readOnly;
                alt.addEventListener('input', function () {
                    thumb.alt = alt.value;
                    notifyToolChanged(wrapper);
                });
                field.appendChild(createElement('span', '', 'Alternativtext'));
                field.appendChild(alt);
                item.appendChild(thumb);
                if (stripTags(image.caption || '') !== '') {
                    item.appendChild(createElement('span', 'form-hint', stripTags(image.caption)));
                }
                item.appendChild(field);
                list.appendChild(item);
                self.inputs[index] = alt;
            });
            if (this.inputs.length === 0) {
                list.appendChild(createElement('div', 'cms-editorjs-gallery__empty', 'Dieses Karussell hat keine Bilder.'));
            }
            wrapper.appendChild(list);

            return wrapper;
        }
        save() {
            var inputs = this.inputs;

            if (!Array.isArray(this.data)) {
                return this.data;
            }

            return this.data.map(function (image, index) {
                return inputs[index] ? withAlt(image, inputs[index].value) : image;
            });
        }
    }

    window.CmsCarouselTool = CarouselTool;

    class ImageGalleryTool {
        constructor(options) {
            options = options || {};
            this.data = normalizeGalleryData(options.data || {});
            this.config = options.config || {};
            this.readOnly = !!options.readOnly;
            this.nodes = {};
            this.images = this.data.images.slice();
        }
        static get toolbox() {
            return { title: 'Galerie', icon: '▦' };
        }
        static get sanitize() {
            return {
                columns: false,
                borderStyle: false,
                withBorder: false,
                images: false,
                urls: false
            };
        }
        static get pasteConfig() {
            return {
                tags: ['IMG'],
                files: {
                    mimeTypes: ['image/*'],
                    extensions: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico']
                }
            };
        }
        static get isReadOnlySupported() {
            return true;
        }
        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--gallery');
            var controls = createElement('div', 'cms-editorjs-floating-options cms-editorjs-gallery__controls');
            var controlsLabel = createElement('span', 'cms-editorjs-floating-options__label', 'Galerie');
            var columns = this.createColumnsSelect();
            var borderStyle = this.createBorderStyleSelect();
            var upload = createInput('file', 'form-control form-control-sm', '', '');
            var libraryButton = createElement('button', 'btn btn-sm btn-outline-primary cms-editorjs-library-button', 'Aus Mediathek wählen');
            var okButton = createElement('button', 'btn btn-sm btn-primary', 'OK – Galerie übernehmen');
            var status = createElement('div', 'form-hint');
            var list = createElement('div', 'cms-editorjs-gallery__grid');
            var self = this;

            bindToolKeyboardIsolation(wrapper);

            wrapper.classList.add('cms-editorjs-gallery');
            wrapper.classList.toggle('is-empty', this.images.length === 0);
            controls.dataset.cmsEditorUi = 'true';
            controls.dataset.mutationFree = 'true';
            upload.accept = 'image/*';
            upload.setAttribute('aria-label', 'Bilddateien für die Galerie hochladen');
            upload.multiple = true;
            upload.disabled = this.readOnly;
            libraryButton.type = 'button';
            libraryButton.disabled = this.readOnly;
            okButton.type = 'button';
            okButton.disabled = this.readOnly;
            columns.disabled = this.readOnly;
            borderStyle.disabled = this.readOnly;

            controls.appendChild(controlsLabel);
            controls.appendChild(this.createGalleryField('Spalten', columns));
            controls.appendChild(this.createGalleryField('Gesamtrahmen', borderStyle));
            controls.appendChild(this.createGalleryField('Upload', upload));
            controls.appendChild(libraryButton);
            controls.appendChild(okButton);
            controls.appendChild(status);
            wrapper.appendChild(list);
            wrapper.appendChild(controls);

            this.nodes = { wrapper: wrapper, columns: columns, borderStyle: borderStyle, upload: upload, libraryButton: libraryButton, okButton: okButton, status: status, list: list };
            this.updateGalleryLayout();
            this.renderImageList();

            upload.addEventListener('change', this.uploadSelectedFiles.bind(this));
            libraryButton.addEventListener('click', function (event) {
                event.preventDefault();
                self.openImageLibraryPicker();
            });
            columns.addEventListener('change', function () {
                self.updateGalleryLayout();
                notifyToolChanged(wrapper);
            });
            borderStyle.addEventListener('change', function () {
                self.updateGalleryLayout();
                notifyToolChanged(wrapper);
            });
            okButton.addEventListener('click', function () {
                status.textContent = 'Galerie übernommen.';
                notifyToolChanged(wrapper);
            });

            return wrapper;
        }
        createColumnsSelect() {
            var select = document.createElement('select');
            select.className = 'form-select form-select-sm';
            [2, 3, 4, 5, 6].forEach(function (columns) {
                var option = document.createElement('option');
                option.value = String(columns);
                option.textContent = String(columns) + ' Spalten';
                select.appendChild(option);
            });
            select.value = String(this.data.columns || 3);
            return select;
        }
        createBorderStyleSelect() {
            var select = document.createElement('select');
            select.className = 'form-select form-select-sm';
            [
                ['none', 'Kein Rahmen'],
                ['thin', 'Dünn'],
                ['medium', 'Mittel'],
                ['thick', 'Dick']
            ].forEach(function (item) {
                var option = document.createElement('option');
                option.value = item[0];
                option.textContent = item[1];
                select.appendChild(option);
            });
            select.value = String(this.data.borderStyle || (this.data.withBorder ? 'thin' : 'none'));
            return select;
        }
        updateGalleryLayout() {
            var columns = parseInt(this.nodes.columns ? this.nodes.columns.value : this.data.columns || 3, 10) || 3;
            var borderStyle = String(this.nodes.borderStyle ? this.nodes.borderStyle.value : (this.data.borderStyle || (this.data.withBorder ? 'thin' : 'none')));

            if ([2, 3, 4, 5, 6].indexOf(columns) === -1) {
                columns = 3;
            }
            if (['none', 'thin', 'medium', 'thick'].indexOf(borderStyle) === -1) {
                borderStyle = 'none';
            }

            if (this.nodes.wrapper) {
                this.nodes.wrapper.dataset.columns = String(columns);
                this.nodes.wrapper.dataset.border = borderStyle;
                this.nodes.wrapper.classList.remove('cms-editorjs-gallery--border-none', 'cms-editorjs-gallery--border-thin', 'cms-editorjs-gallery--border-medium', 'cms-editorjs-gallery--border-thick');
                this.nodes.wrapper.classList.add('cms-editorjs-gallery--border-' + borderStyle);
            }
            if (this.nodes.list) {
                this.nodes.list.style.setProperty('--cms-editor-gallery-columns', String(columns));
            }
        }
        createGalleryField(labelText, control) {
            var label = createElement('label', 'cms-editorjs-gallery__field');
            var text = createElement('span', '', labelText);
            label.appendChild(text);
            label.appendChild(control);
            return label;
        }
        openImageLibraryPicker() {
            var self = this;

            if (this.readOnly) {
                return;
            }

            createImageLibraryPicker(this.config, {
                multiple: true,
                title: 'Galerie-Bilder aus Mediathek auswählen',
                selectedUrls: this.images.map(function (image) {
                    return image && image.file ? String(image.file.url || '') : '';
                }).filter(Boolean),
                onSelect: function (items) {
                    self.addLibraryImages(items);
                }
            });
        }
        addLibraryImages(items) {
            var seen = new Set(this.images.map(function (image) {
                return image && image.file ? String(image.file.url || '') : '';
            }).filter(Boolean));
            var added = 0;
            var self = this;

            (Array.isArray(items) ? items : []).forEach(function (item) {
                var normalized = normalizeGalleryData({ images: [item] }).images[0] || null;
                var url = normalized && normalized.file ? String(normalized.file.url || '') : '';

                if (!normalized || url === '' || seen.has(url)) {
                    return;
                }

                seen.add(url);
                self.images.push(normalized);
                added += 1;
            });

            this.renderImageList();
            if (this.nodes.status) {
                this.nodes.status.textContent = added > 0
                    ? added + (added === 1 ? ' Bild aus der Mediathek eingefügt.' : ' Bilder aus der Mediathek eingefügt.')
                    : 'Keine neuen Bilder eingefügt.';
            }
            notifyToolChanged(this.nodes.wrapper);
        }
        uploadSelectedFiles(event) {
            if (this.readOnly) {
                return;
            }

            var files = Array.prototype.slice.call(event.target.files || []).filter(function (file) {
                return file && validateEditorImageFile(file) === '';
            });
            var self = this;
            var queue = Promise.resolve();

            if (files.length === 0) {
                this.nodes.status.textContent = 'Bitte gültige Bilder bis maximal 25 MB auswählen.';
                return;
            }

            this.nodes.status.textContent = files.length === 1 ? 'Bild wird hochgeladen ...' : String(files.length) + ' Bilder werden hochgeladen ...';
            files.forEach(function (file) {
                queue = queue.then(function () {
                    return self.uploadGalleryImage(file).then(function (filePayload) {
                        self.images.push({ file: filePayload, caption: '' });
                        self.renderImageList();
                    });
                });
            });

            queue.then(function () {
                self.nodes.status.textContent = 'Auswahl bereit. Weitere Bilder wählen oder mit OK bestätigen.';
                self.nodes.upload.value = '';
                notifyToolChanged(self.nodes.wrapper);
            }).catch(function (error) {
                self.nodes.status.textContent = error && error.message ? error.message : 'Galerie-Upload fehlgeschlagen.';
                logWarn('Gallery upload failed.', error);
            });
        }
        uploadGalleryImage(file) {
            var endpoint = this.config.uploadUrl || '';
            var validationError = validateEditorImageFile(file);
            var body = new FormData();

            if (validationError !== '') {
                return Promise.reject(new Error(validationError));
            }

            if (this.config.uploader && typeof this.config.uploader.uploadByFile === 'function') {
                return this.config.uploader.uploadByFile(file).then(function (payload) {
                    return normalizeImageResponse(payload).file;
                });
            }

            if (!endpoint || typeof fetch !== 'function') {
                return Promise.reject(new Error('Upload-Endpunkt ist nicht verfügbar.'));
            }

            body.append('action', 'upload_image');
            body.append('image', file);
            body.append('csrf_token', this.config.csrfToken || '');

            return fetch(endpoint, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: this.config.csrfToken ? { 'X-CSRF-Token': this.config.csrfToken } : {}
            }).then(function (response) {
                return parseEditorJsonResponse(response, 'Galeriebild konnte nicht hochgeladen werden.');
            }).then(function (payload) {
                var filePayload = payload && payload.file && typeof payload.file === 'object' ? payload.file : {};
                var url = String(filePayload.url || payload && payload.url || '');

                if (!payload || !payload.success || url === '') {
                    throw new Error(String(payload && payload.message ? payload.message : 'Bild konnte nicht hochgeladen werden.'));
                }

                return Object.assign({}, filePayload, { url: url });
            });
        }
        renderImageList() {
            var self = this;

            if (!this.nodes.list) {
                return;
            }

            clearElement(this.nodes.list);
            this.updateGalleryLayout();
            if (this.nodes.wrapper) {
                this.nodes.wrapper.classList.toggle('is-empty', this.images.length === 0);
            }
            if (this.images.length === 0) {
                var empty = createElement('div', 'cms-editorjs-gallery__empty');
                var emptyText = createElement('span', '', 'Noch keine Bilder in dieser Galerie.');
                var chooseButton = createElement('button', 'btn btn-sm btn-primary', 'Bilder auswählen');

                chooseButton.type = 'button';
                chooseButton.disabled = this.readOnly;
                chooseButton.addEventListener('click', function (event) {
                    event.preventDefault();
                    event.stopPropagation();
                    if (!self.readOnly && self.nodes.upload) {
                        self.nodes.upload.click();
                    }
                });

                empty.appendChild(emptyText);
                empty.appendChild(chooseButton);
                this.nodes.list.appendChild(empty);
                return;
            }

            this.images.forEach(function (image, index) {
                var imageUrl = image && image.file && image.file.url ? image.file.url : '';

                if (imageUrl === '') {
                    return;
                }

                var item = createElement('div', 'cms-editorjs-gallery__item');
                var thumb = preparePreviewImage(document.createElement('img'), false);
                var caption = createInput('text', 'form-control form-control-sm', image.caption || '', 'Bildunterschrift');
                var moveUp = createElement('button', 'btn btn-sm btn-outline-secondary', 'Hoch');
                var moveDown = createElement('button', 'btn btn-sm btn-outline-secondary', 'Runter');
                var remove = createElement('button', 'btn btn-sm btn-outline-danger', 'Entfernen');

                setPreviewImageSource(thumb, imageUrl, image.caption || '');
                moveUp.type = 'button';
                moveDown.type = 'button';
                remove.type = 'button';
                caption.readOnly = self.readOnly;
                moveUp.disabled = self.readOnly || index === 0;
                moveDown.disabled = self.readOnly || index >= self.images.length - 1;
                remove.disabled = self.readOnly;
                caption.addEventListener('input', function () {
                    if (self.readOnly) {
                        return;
                    }
                    self.images[index].caption = caption.value;
                    thumb.alt = caption.value;
                    notifyToolChanged(self.nodes.wrapper);
                });
                moveUp.addEventListener('click', function () {
                    var previous;

                    if (self.readOnly || index <= 0) {
                        return;
                    }

                    previous = self.images[index - 1];
                    self.images[index - 1] = self.images[index];
                    self.images[index] = previous;
                    self.renderImageList();
                    notifyToolChanged(self.nodes.wrapper);
                });
                moveDown.addEventListener('click', function () {
                    var next;

                    if (self.readOnly || index >= self.images.length - 1) {
                        return;
                    }

                    next = self.images[index + 1];
                    self.images[index + 1] = self.images[index];
                    self.images[index] = next;
                    self.renderImageList();
                    notifyToolChanged(self.nodes.wrapper);
                });
                remove.addEventListener('click', function () {
                    if (self.readOnly) {
                        return;
                    }
                    self.images.splice(index, 1);
                    self.renderImageList();
                    notifyToolChanged(self.nodes.wrapper);
                });

                item.appendChild(thumb);
                item.appendChild(caption);
                item.appendChild(moveUp);
                item.appendChild(moveDown);
                item.appendChild(remove);
                self.nodes.list.appendChild(item);
            });
        }
        save() {
            return normalizeGalleryData({
                columns: this.nodes.columns ? this.nodes.columns.value : this.data.columns,
                borderStyle: this.nodes.borderStyle ? this.nodes.borderStyle.value : (this.data.borderStyle || 'none'),
                images: this.images
            });
        }
        onPaste(event) {
            var detail = event && event.detail ? event.detail : {};
            var pastedNode;
            var pastedUrl;
            var file;
            var self = this;

            if (this.readOnly) {
                return;
            }

            if (event.type === 'tag') {
                pastedNode = detail.data;
                pastedUrl = pastedNode && pastedNode.getAttribute ? sanitizeEditableUrl(pastedNode.getAttribute('src') || '') : '';
                if (pastedUrl !== '') {
                    this.images.push({ file: { url: pastedUrl }, caption: pastedNode.getAttribute('alt') || '' });
                    this.renderImageList();
                    notifyToolChanged(this.nodes.wrapper);
                }
                return;
            }

            if (event.type === 'file') {
                file = detail.file || null;
                if (this.nodes.status) {
                    this.nodes.status.textContent = 'Bild wird hochgeladen ...';
                }
                this.uploadGalleryImage(file).then(function (filePayload) {
                    self.images.push({ file: filePayload, caption: '' });
                    self.renderImageList();
                    notifyToolChanged(self.nodes.wrapper);
                    if (self.nodes.status) {
                        self.nodes.status.textContent = 'Bild eingefügt.';
                    }
                }).catch(function (error) {
                    if (self.nodes.status) {
                        self.nodes.status.textContent = error && error.message ? error.message : 'Galerie-Upload fehlgeschlagen.';
                    }
                    logWarn('Pasted gallery image upload failed.', error);
                });
            }
        }
    }

    window.CmsImageGalleryTool = ImageGalleryTool;

    class MediaTextTool {
        constructor(options) {
            options = options || {};
            this.data = normalizeMediaTextData(options.data || {});
            this.config = options.config || {};
            this.api = options.api || null;
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }
        static get toolbox() {
            return { title: 'Bild + Text', icon: '▣' };
        }
        static get sanitize() {
            return {
                file: false,
                alt: false,
                heading: false,
                text: getMediaTextSanitizeConfig(),
                imagePosition: false,
                imageWidth: false,
                imageFit: false,
                objectFit: false,
                verticalAlignment: false,
                showBorder: false,
                spacingTop: false,
                spacingBottom: false
            };
        }
        static get pasteConfig() {
            return {
                tags: ['IMG'],
                files: {
                    mimeTypes: ['image/*'],
                    extensions: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico']
                },
                patterns: {
                    image: /^(?:https?:\/\/|\/|\.\/|\.\.\/).+\.(?:jpe?g|png|gif|webp|bmp|ico)(?:[?#].*)?$/i
                }
            };
        }
        static get isReadOnlySupported() {
            return true;
        }
        static get conversionConfig() {
            return {
                export: function (data) { return stripTags(data && data.text ? data.text : ''); },
                import: function (text) { return normalizeMediaTextData({ text: sanitizeEditableHtml(text || '') }); }
            };
        }
        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--media-text');
            var preview = createElement('div', 'cms-editorjs-media-text-preview');
            var headingPreview = createElement('h4', 'cms-editorjs-media-text-preview__heading');
            var media = createElement('figure', 'cms-editorjs-media-text-preview__media');
            var image = preparePreviewImage(document.createElement('img'), false);
            var content = createEditable('cms-editorjs-editable cms-editorjs-media-text-preview__content', this.data.text || '', 'Text neben dem Bild schreiben ...', this.api, this.readOnly, true);
            var url = createInput('hidden', '', (this.data.file && this.data.file.url) || '', '');
            var controls = createElement('div', 'cms-editorjs-floating-options cms-editorjs-media-text-options');
            var label = createElement('span', 'cms-editorjs-floating-options__label', 'Bild + Text');
            var upload = createInput('file', 'form-control form-control-sm', '', '');
            var libraryButton = createElement('button', 'btn btn-sm btn-outline-primary cms-editorjs-library-button', 'Aus Mediathek wählen');
            var position = this.createSelect([
                ['left', 'Bild links'],
                ['right', 'Bild rechts']
            ], this.data.imagePosition || 'left');
            var width = this.createSelect([
                ['33', 'Bild 33 %'],
                ['40', 'Bild 40 %'],
                ['50', 'Bild 50 %']
            ], this.data.imageWidth || '40');
            var imageFit = this.createSelect(this.getImageFitOptions(), this.data.imageFit || this.data.objectFit || 'cover');
            var verticalAlignment = this.createSelect([
                ['top', 'Oben bündig'],
                ['center', 'Mittig bündig'],
                ['bottom', 'Unten bündig']
            ], this.data.verticalAlignment || 'top');
            var border = createInput('checkbox', 'form-check-input', '', '');
            var heading = createInput('text', 'form-control form-control-sm', this.data.heading || '', 'Optionale Überschrift');
            var spacingTop = this.createSelect(this.getSpacingOptions(), this.data.spacingTop || '10');
            var spacingBottom = this.createSelect(this.getSpacingOptions(), this.data.spacingBottom || '10');
            var alt = createInput('text', 'form-control form-control-sm', this.data.alt || '', 'Alt-Text');
            var status = createElement('div', 'form-hint');
            var updatePreview = this.updatePreview.bind(this, wrapper, preview, headingPreview, image, url, alt, position, width, imageFit, verticalAlignment, border, heading, spacingTop, spacingBottom);

            bindToolKeyboardIsolation(wrapper);

            wrapper.classList.add('is-empty');
            controls.dataset.cmsEditorUi = 'true';
            controls.dataset.mutationFree = 'true';
            upload.accept = 'image/*';
            upload.setAttribute('aria-label', 'Bilddatei hochladen');
            upload.disabled = this.readOnly;
            libraryButton.type = 'button';
            libraryButton.disabled = this.readOnly;
            position.disabled = this.readOnly;
            width.disabled = this.readOnly;
            imageFit.disabled = this.readOnly;
            verticalAlignment.disabled = this.readOnly;
            border.disabled = this.readOnly;
            border.checked = this.data.showBorder === true;
            heading.readOnly = this.readOnly;
            spacingTop.disabled = this.readOnly;
            spacingBottom.disabled = this.readOnly;
            alt.readOnly = this.readOnly;
            content.setAttribute('aria-label', 'Text neben Bild');
            content.cmsCustomPasteHandler = this.handleContentPaste.bind(this, content);

            preview.appendChild(headingPreview);
            media.appendChild(image);
            preview.appendChild(media);
            preview.appendChild(content);

            controls.appendChild(label);
            controls.appendChild(this.createSetting('Überschrift', heading));
            controls.appendChild(this.createSetting('Upload', upload));
            controls.appendChild(libraryButton);
            controls.appendChild(this.createSetting('Position', position));
            controls.appendChild(this.createSetting('Breite', width));
            controls.appendChild(this.createSetting('Skalierung', imageFit));
            controls.appendChild(this.createSetting('Vertikal', verticalAlignment));
            controls.appendChild(this.createCheckboxSetting('Dezenter Rahmen', border));
            controls.appendChild(this.createSetting('Abstand oben', spacingTop));
            controls.appendChild(this.createSetting('Abstand unten', spacingBottom));
            controls.appendChild(this.createSetting('Alt', alt));

            [url, alt, position, width, imageFit, verticalAlignment, border, heading, spacingTop, spacingBottom].forEach(function (element) {
                var handleChange = function () {
                    updatePreview();
                    notifyToolChanged(wrapper);
                };

                element.addEventListener('input', handleChange);
                element.addEventListener('change', handleChange);
            });
            upload.addEventListener('change', this.uploadSelectedFile.bind(this, url, status));
            libraryButton.addEventListener('click', this.openImageLibraryPicker.bind(this));
            content.addEventListener('input', function () {
                notifyToolChanged(wrapper);
            });

            if (!this.readOnly) {
                bindEditableLineBreakEnterBehavior(content);
            }

            wrapper.appendChild(url);
            wrapper.appendChild(preview);
            wrapper.appendChild(controls);
            wrapper.appendChild(status);
            this.nodes = { wrapper: wrapper, preview: preview, headingPreview: headingPreview, media: media, image: image, content: content, url: url, libraryButton: libraryButton, position: position, width: width, imageFit: imageFit, verticalAlignment: verticalAlignment, border: border, heading: heading, spacingTop: spacingTop, spacingBottom: spacingBottom, alt: alt, status: status };
            updatePreview();

            return wrapper;
        }
        createSelect(options, value) {
            var select = document.createElement('select');
            select.className = 'form-select form-select-sm';
            options.forEach(function (item) {
                var option = document.createElement('option');
                option.value = item[0];
                option.textContent = item[1];
                select.appendChild(option);
            });
            select.value = value;
            return select;
        }
        getSpacingOptions() {
            return [
                ['0', '0 px'],
                ['5', '5 px'],
                ['10', '10 px'],
                ['15', '15 px'],
                ['20', '20 px'],
                ['30', '30 px'],
                ['40', '40 px'],
                ['60', '60 px'],
                ['80', '80 px'],
                ['100', '100 px']
            ];
        }
        getImageFitOptions() {
            return [
                ['cover', 'Ausschnitt'],
                ['contain', 'Anpassen'],
                ['fill', 'Strecken'],
                ['scale-down', 'Verkleinern'],
                ['none', 'Original']
            ];
        }
        createSetting(labelText, control) {
            var label = createElement('label', 'cms-editorjs-media-text-options__field');
            var text = createElement('span', '', labelText);
            label.appendChild(text);
            label.appendChild(control);
            return label;
        }
        createCheckboxSetting(labelText, control) {
            var label = createElement('label', 'cms-editorjs-media-text-options__field cms-editorjs-media-text-options__field--checkbox');
            var text = createElement('span', '', labelText);
            label.appendChild(control);
            label.appendChild(text);
            return label;
        }
        updatePreview(wrapper, preview, headingPreview, image, urlInput, altInput, positionInput, widthInput, imageFitInput, verticalAlignmentInput, borderInput, headingInput, spacingTopInput, spacingBottomInput) {
            var url = String(urlInput.value || '').trim();
            var position = ['left', 'right'].indexOf(positionInput.value) !== -1 ? positionInput.value : 'left';
            var width = ['33', '40', '50'].indexOf(widthInput.value) !== -1 ? widthInput.value : '40';
            var imageFit = normalizeImageFitValue(imageFitInput.value || 'cover', 'cover');
            var verticalAlignment = normalizeMediaTextVerticalAlignment(verticalAlignmentInput && verticalAlignmentInput.value ? verticalAlignmentInput.value : 'top');
            var showBorder = !!(borderInput && borderInput.checked);
            var heading = String(headingInput && headingInput.value ? headingInput.value : '').trim();
            var spacingTop = normalizeMediaTextSpacingValue(spacingTopInput && spacingTopInput.value ? spacingTopInput.value : '10');
            var spacingBottom = normalizeMediaTextSpacingValue(spacingBottomInput && spacingBottomInput.value ? spacingBottomInput.value : '10');

            preview.dataset.imagePosition = position;
            preview.dataset.imageWidth = width;
            preview.dataset.imageFit = imageFit;
            preview.dataset.verticalAlignment = verticalAlignment;
            preview.classList.toggle('cms-editorjs-media-text-preview--image-right', position === 'right');
            preview.classList.toggle('cms-editorjs-media-text-preview--valign-top', verticalAlignment === 'top');
            preview.classList.toggle('cms-editorjs-media-text-preview--valign-center', verticalAlignment === 'center');
            preview.classList.toggle('cms-editorjs-media-text-preview--valign-bottom', verticalAlignment === 'bottom');
            preview.classList.toggle('cms-editorjs-media-text-preview--bordered', showBorder);
            preview.classList.toggle('has-heading', heading !== '');
            preview.style.setProperty('--cms-media-text-image-width', width + '%');
            preview.style.setProperty('--cms-media-text-object-fit', imageFit);
            preview.style.setProperty('--cms-media-text-align-items', getMediaTextAlignItemsValue(verticalAlignment));
            preview.style.setProperty('--cms-media-text-spacing-top', spacingTop + 'px');
            preview.style.setProperty('--cms-media-text-spacing-bottom', spacingBottom + 'px');
            image.style.objectFit = imageFit;

            headingPreview.textContent = heading;
            headingPreview.hidden = heading === '';

            if (url !== '') {
                setPreviewImageSource(image, url, String(altInput.value || ''));
                preview.classList.add('has-image');
                wrapper.classList.remove('is-empty');
            } else {
                setPreviewImageSource(image, '', '');
                preview.classList.remove('has-image');
                wrapper.classList.add('is-empty');
            }
        }
        uploadSelectedFile(urlInput, status, event) {
            var file = event.target.files && event.target.files[0] ? event.target.files[0] : null;
            var validationError = validateEditorImageFile(file);

            if (validationError !== '') {
                status.textContent = validationError;
                return;
            }

            if (!file) {
                return;
            }

            status.textContent = 'Upload läuft ...';
            this.uploadImageFile(file).then(function (filePayload) {
                urlInput.value = filePayload.url || '';
                urlInput.dispatchEvent(new Event('input', { bubbles: true }));
                status.textContent = 'Upload abgeschlossen.';
            }).catch(function (error) {
                status.textContent = error && error.message ? error.message : 'Upload fehlgeschlagen.';
                logWarn('MediaText image upload failed.', error);
            });
        }
        uploadImageFile(file) {
            var endpoint = this.config.uploadUrl || '';
            var validationError = validateEditorImageFile(file);
            var body;

            if (validationError !== '') {
                return Promise.reject(new Error(validationError));
            }

            if (this.config.uploader && typeof this.config.uploader.uploadByFile === 'function') {
                return this.config.uploader.uploadByFile(file).then(function (payload) {
                    return normalizeImageResponse(payload).file;
                });
            }

            if (!file || !endpoint || typeof fetch !== 'function') {
                return Promise.reject(new Error('Upload-Endpunkt ist nicht verfügbar.'));
            }

            body = new FormData();
            body.append('action', 'upload_image');
            body.append('image', file);
            body.append('csrf_token', this.config.csrfToken || '');

            return fetch(endpoint, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: this.config.csrfToken ? { 'X-CSRF-Token': this.config.csrfToken } : {}
            }).then(function (response) {
                return parseEditorJsonResponse(response, 'Bild konnte nicht hochgeladen werden.');
            }).then(function (payload) {
                return normalizeImageResponse(payload).file;
            });
        }
        openImageLibraryPicker(event) {
            var self = this;

            if (event) {
                event.preventDefault();
            }
            if (this.readOnly) {
                return;
            }

            createImageLibraryPicker(this.config, {
                multiple: false,
                title: 'Bild für Bild-Text-Block auswählen',
                selectedUrls: this.nodes.url && this.nodes.url.value ? [this.nodes.url.value] : [],
                onSelect: function (items) {
                    var item = Array.isArray(items) && items[0] ? items[0] : null;
                    var file = item && item.file ? item.file : {};

                    self.setImageUrl(file.url || '', item ? (item.caption || '') : '');
                }
            });
        }
        setImageUrl(url, alt) {
            var cleanUrl = sanitizeEditableUrl(url);

            if (cleanUrl === '') {
                return;
            }

            if (this.nodes.alt && typeof alt === 'string') {
                this.nodes.alt.value = alt;
                this.nodes.alt.dispatchEvent(new Event('input', { bubbles: true }));
            }
            if (this.nodes.url) {
                this.nodes.url.value = cleanUrl;
                this.nodes.url.dispatchEvent(new Event('input', { bubbles: true }));
            }
            if (this.nodes.status) {
                this.nodes.status.textContent = 'Bild eingefügt.';
            }
            notifyToolChanged(this.nodes.wrapper);
        }
        extractMediaTextPastePayload(clipboardData, html, text) {
            var template;
            var image;
            var imageUrl = '';
            var rawImageUrl;
            var cleanImageUrl;
            var alt = '';
            var contentHtml = '';
            var imageFile = getFirstClipboardImageFile(clipboardData);

            if (html !== '') {
                template = document.createElement('template');
                template.innerHTML = String(html || '');
                image = template.content.querySelector ? template.content.querySelector('img[src], img[data-src]') : null;

                if (image && image.getAttribute) {
                    rawImageUrl = image.getAttribute('src') || image.getAttribute('data-src') || '';
                    alt = String(image.getAttribute('alt') || image.getAttribute('title') || '').trim();
                    if (!imageFile && /^data:image\//i.test(String(rawImageUrl || ''))) {
                        imageFile = dataImageUrlToFile(rawImageUrl, 'clipboard-media-text');
                    }
                    cleanImageUrl = sanitizeEditableUrl(rawImageUrl);
                    imageUrl = isImageUrlCandidate(cleanImageUrl) ? cleanImageUrl : '';
                }

                Array.prototype.slice.call(template.content.querySelectorAll ? template.content.querySelectorAll('img, source') : []).forEach(function (node) {
                    if (node.parentNode) {
                        node.parentNode.removeChild(node);
                    }
                });
                Array.prototype.slice.call(template.content.querySelectorAll ? template.content.querySelectorAll('figure, picture') : []).forEach(function (node) {
                    if (stripTags(node.innerHTML || '') === '' && node.parentNode) {
                        node.parentNode.removeChild(node);
                    }
                });

                contentHtml = sanitizeEditableHtml(template.innerHTML, true);
            } else if (text !== '' && !isImageUrlCandidate(text)) {
                contentHtml = escapeHtml(text).replace(/\r\n|\r|\n/g, '<br>');
            }

            return {
                imageFile: imageFile,
                imageUrl: imageUrl,
                alt: alt,
                html: contentHtml
            };
        }
        handleContentPaste(editable, event, context) {
            var payload = this.extractMediaTextPastePayload(
                context && context.clipboardData ? context.clipboardData : null,
                context && context.html ? context.html : '',
                context && context.text ? context.text : ''
            );
            var hasImage = !!payload.imageFile || payload.imageUrl !== '';
            var hasText = payload.html !== '' && stripTags(payload.html) !== '';
            var self = this;

            if (this.readOnly || (!hasImage && !hasText)) {
                return false;
            }

            event.preventDefault();
            event.stopPropagation();

            if (hasText) {
                insertHtmlAtSelection(editable, payload.html);
                editable.dispatchEvent(new Event('input', { bubbles: true }));
                notifyToolChanged(this.nodes.wrapper);
            }

            if (!hasImage) {
                return true;
            }

            if (payload.imageFile) {
                if (this.nodes.status) {
                    this.nodes.status.textContent = 'Bild aus Zwischenablage wird hochgeladen ...';
                }
                this.uploadImageFile(payload.imageFile).then(function (filePayload) {
                    self.setImageUrl(filePayload.url || '', payload.alt || '');
                }).catch(function (error) {
                    if (self.nodes.status) {
                        self.nodes.status.textContent = error && error.message ? error.message : 'Clipboard-Upload fehlgeschlagen.';
                    }
                    logWarn('Pasted MediaText clipboard image upload failed.', error);
                });
                return true;
            }

            this.setImageUrl(payload.imageUrl, payload.alt || '');
            return true;
        }
        onPaste(event) {
            var detail = event && event.detail ? event.detail : {};
            var pastedNode;
            var file;
            var self = this;

            if (this.readOnly) {
                return;
            }

            if (event.type === 'tag') {
                pastedNode = detail.data;
                this.setImageUrl(pastedNode && pastedNode.getAttribute ? pastedNode.getAttribute('src') || '' : '', pastedNode && pastedNode.getAttribute ? pastedNode.getAttribute('alt') || '' : '');
                return;
            }

            if (event.type === 'pattern') {
                this.setImageUrl(detail.data || '', '');
                return;
            }

            if (event.type === 'file') {
                file = detail.file || null;
                if (this.nodes.status) {
                    this.nodes.status.textContent = 'Bild wird hochgeladen ...';
                }
                this.uploadImageFile(file).then(function (filePayload) {
                    self.setImageUrl(filePayload.url || '', '');
                }).catch(function (error) {
                    if (self.nodes.status) {
                        self.nodes.status.textContent = error && error.message ? error.message : 'Upload fehlgeschlagen.';
                    }
                    logWarn('Pasted MediaText image upload failed.', error);
                });
            }
        }
        save() {
            return normalizeMediaTextData({
                file: { url: this.nodes.url ? this.nodes.url.value.trim() : '' },
                alt: this.nodes.alt ? this.nodes.alt.value.trim() : '',
                heading: this.nodes.heading ? this.nodes.heading.value.trim() : '',
                text: this.nodes.content ? this.nodes.content.innerHTML.trim() : '',
                imagePosition: this.nodes.position ? this.nodes.position.value : 'left',
                imageWidth: this.nodes.width ? this.nodes.width.value : '40',
                imageFit: this.nodes.imageFit ? this.nodes.imageFit.value : 'cover',
                verticalAlignment: this.nodes.verticalAlignment ? this.nodes.verticalAlignment.value : 'top',
                showBorder: this.nodes.border ? this.nodes.border.checked : false,
                spacingTop: this.nodes.spacingTop ? this.nodes.spacingTop.value : '10',
                spacingBottom: this.nodes.spacingBottom ? this.nodes.spacingBottom.value : '10'
            });
        }
    }

    window.CmsMediaTextTool = MediaTextTool;

    class ButtonTool {
        constructor(options) {
            options = options || {};
            this.data = normalizeButtonData(options.data || {});
            // Ohne Adresse und ohne Beziehung ist der Button neu: Die Vorgabe folgt der Adresse, bis jemand selbst wählt (4.5.0).
            this.relAuto = this.data.url === '' && !this.data.rel;
            this.api = options.api || null;
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }
        static get toolbox() {
            return { title: 'Button', icon: '⬜' };
        }
        static get sanitize() {
            return { url: true, text: true, align: true, color: true, size: true, rel: true, target: true };
        }
        static get isReadOnlySupported() {
            return true;
        }
        static get conversionConfig() {
            return {
                export: function (data) {
                    var normalized = normalizeButtonData(data || {});
                    return normalized.text || '';
                },
                import: function (text) {
                    return normalizeButtonData({ text: stripTags(text || '') });
                }
            };
        }
        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--button');
            var preview = createElement('div', 'cms-editorjs-button-preview');
            var link = createElement('a', 'cms-editorjs-button-preview__link', this.data.text || 'Button-Text');
            var controls = createElement('div', 'cms-editorjs-floating-options cms-editorjs-button-options');
            var label = createElement('span', 'cms-editorjs-floating-options__label', 'Button');
            var text = createInput('text', 'form-control form-control-sm', this.data.text || '', 'Button-Text');
            // Kein type="url": Der Browser hielte `/kontakt` für ungültig und sperrte das Speichern des ganzen Formulars.
            var url = createInput('text', 'form-control form-control-sm', this.data.url || '', 'https://… oder /kontakt');
            url.inputMode = 'url';
            var align = this.createSelect([
                ['left', 'Linksbündig'],
                ['center', 'Mittig'],
                ['right', 'Rechtsbündig']
            ], this.data.align || 'left');
            var color = this.createSelect([
                ['primary', 'Primär'],
                ['secondary', 'Sekundär'],
                ['info', 'Info'],
                ['success', 'Erfolg'],
                ['warning', 'Warnung'],
                ['danger', 'Kritisch'],
                ['light', 'Hell'],
                ['dark', 'Dunkel']
            ], this.data.color || 'primary');
            var size = this.createSelect([
                ['small', 'Klein'],
                ['medium', 'Mittel'],
                ['large', 'Groß']
            ], this.data.size || 'medium');
            var updatePreview = this.updatePreview.bind(this, wrapper, preview, link, text, url, align, color, size);
            var self = this;
            var relControl = createBlockRelControl(this.data.rel || '', this.readOnly, function () {
                self.relAuto = false;
                notifyToolChanged(wrapper);
            });

            var newTab = document.createElement('input');
            var newTabLabel = createElement('label', 'cms-editorjs-block-rel__option cms-editorjs-button-options__new-tab');

            newTab.type = 'checkbox';
            // Ein neuer Button folgt der Voreinstellung, ein gespeicherter seinem Ziel (4.5.0).
            newTab.checked = this.data.target !== '_self' && !(this.relAuto && editorDefaults().newTab === false);
            newTab.disabled = this.readOnly;
            newTab.setAttribute('data-block-new-tab', '');
            newTab.addEventListener('change', function () { notifyToolChanged(wrapper); });
            newTabLabel.appendChild(newTab);
            // Kurz, damit das Kästchen neben Farbe und Größe passt und das Feld den nächsten Block nicht verdeckt.
            newTabLabel.title = BLOCK_NEW_TAB_LABEL;
            newTabLabel.appendChild(document.createTextNode(' In neuem Tab öffnen'));

            controls.dataset.cmsEditorUi = 'true';
            controls.dataset.mutationFree = 'true';
            // Reine Vorschau: kein javascript:-URL (CSP/Barrierefreiheit), Klicks werden abgefangen.
            link.removeAttribute('href');
            link.setAttribute('aria-disabled', 'true');
            link.addEventListener('click', function (event) { event.preventDefault(); });
            link.setAttribute('tabindex', '-1');
            text.readOnly = this.readOnly;
            url.readOnly = this.readOnly;
            align.disabled = this.readOnly;
            color.disabled = this.readOnly;
            size.disabled = this.readOnly;

            preview.appendChild(link);

            controls.appendChild(label);
            controls.appendChild(this.createSetting('Text', text));
            controls.appendChild(this.createSetting('Link', url));
            controls.appendChild(this.createSetting('Ausrichtung', align));
            controls.appendChild(this.createSetting('Farbe', color));
            controls.appendChild(this.createSetting('Größe', size));
            controls.appendChild(newTabLabel);
            controls.appendChild(relControl.element);

            [text, url, align, color, size].forEach(function (element) {
                var handleChange = function () {
                    if (element === url && self.relAuto) {
                        relControl.set(defaultBlockRel(url.value));
                    }
                    updatePreview();
                    notifyToolChanged(wrapper);
                };

                element.addEventListener('input', handleChange);
                element.addEventListener('change', handleChange);
            });

            wrapper.appendChild(preview);
            wrapper.appendChild(controls);
            this.nodes = { wrapper: wrapper, preview: preview, link: link, text: text, url: url, align: align, color: color, size: size, rel: relControl, newTab: newTab };
            updatePreview();

            return wrapper;
        }
        createSelect(options, value) {
            var select = document.createElement('select');
            select.className = 'form-select form-select-sm';
            options.forEach(function (item) {
                var option = document.createElement('option');
                option.value = item[0];
                option.textContent = item[1];
                select.appendChild(option);
            });
            select.value = value;
            return select;
        }
        createSetting(labelText, control) {
            var label = createElement('label', 'cms-editorjs-button-options__field');
            var text = createElement('span', '', labelText);
            label.appendChild(text);
            label.appendChild(control);
            return label;
        }
        updatePreview(wrapper, preview, link, textInput, urlInput, alignInput, colorInput, sizeInput) {
            var text = String(textInput.value || '').trim();
            var url = sanitizeEditableUrl(urlInput.value || '');
            var align = ['left', 'center', 'right'].indexOf(alignInput.value) !== -1 ? alignInput.value : 'left';
            var color = ['primary', 'secondary', 'info', 'success', 'warning', 'danger', 'light', 'dark'].indexOf(colorInput.value) !== -1 ? colorInput.value : 'primary';
            var size = ['small', 'medium', 'large'].indexOf(sizeInput.value) !== -1 ? sizeInput.value : 'medium';

            link.textContent = text !== '' ? text : 'Button-Text';
            preview.className = 'cms-editorjs-button-preview cms-editorjs-button-preview--align-' + align;
            link.className = 'cms-editorjs-button-preview__link cms-editorjs-button-preview__link--' + color + ' cms-editorjs-button-preview__link--' + size;
            wrapper.classList.toggle('is-empty', text === '' || url === '');
        }
        save() {
            var url = this.nodes.url ? this.nodes.url.value.trim() : '';

            return normalizeButtonData({
                url: url,
                text: this.nodes.text ? this.nodes.text.value.trim() : '',
                align: this.nodes.align ? this.nodes.align.value : 'left',
                color: this.nodes.color ? this.nodes.color.value : 'primary',
                size: this.nodes.size ? this.nodes.size.value : 'medium',
                rel: this.nodes.rel ? this.nodes.rel.value() : '',
                target: url !== '' && this.nodes.newTab && !this.nodes.newTab.checked ? '_self' : ''
            });
        }
    }

    window.CmsButtonTool = ButtonTool;

    class QuoteTool {
        constructor(options) {
            options = options || {};
            this.data = options.data || {};
            this.api = options.api || null;
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }
        static get toolbox() {
            return { title: 'Zitat', icon: '“”' };
        }
        static get sanitize() {
            return {
                text: getInlineSanitizeConfig(),
                caption: false,
                alignment: false
            };
        }
        static get isReadOnlySupported() {
            return true;
        }
        static get conversionConfig() {
            return {
                export: function (data) { return stripTags(data && data.text ? data.text : ''); },
                import: function (text) { return { text: sanitizeEditableHtml(text || ''), caption: '', alignment: 'left' }; }
            };
        }
        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--quote');
            var text = createEditable('form-control cms-editorjs-editable mb-2', this.data.text || '', 'Zitat', this.api, this.readOnly);
            var caption = createInput('text', 'form-control', this.data.caption || '', 'Quelle');
            caption.readOnly = this.readOnly;
            wrapper.appendChild(text);
            wrapper.appendChild(caption);
            this.nodes = { text: text, caption: caption };
            return wrapper;
        }
        save() {
            return {
                text: this.nodes.text ? this.nodes.text.innerHTML.trim() : '',
                caption: this.nodes.caption ? this.nodes.caption.value.trim() : '',
                alignment: 'left'
            };
        }
    }

    window.CmsQuoteTool = QuoteTool;

    class WarningTool {
        constructor(options) {
            options = options || {};
            this.data = normalizeWarningData(options.data || {});
            this.api = options.api || null;
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }
        static get toolbox() {
            return { title: 'Hinweisbox', icon: '!' };
        }
        static get sanitize() {
            return {
                variant: false,
                title: getInlineSanitizeConfig(),
                message: getInlineSanitizeConfig()
            };
        }
        static get isReadOnlySupported() {
            return true;
        }
        static get conversionConfig() {
            return {
                export: function (data) {
                    var normalized = normalizeWarningData(data || {});
                    return [stripTags(normalized.title || ''), stripTags(normalized.message || '')].filter(Boolean).join('\n');
                },
                import: function (text) {
                    return normalizeWarningData({ title: 'Hinweis', message: sanitizeEditableHtml(text || ''), variant: 'info' });
                }
            };
        }
        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--warning');
            var title = createEditable('cms-editorjs-editable cms-editorjs-warning__title', this.data.title || '', 'Titel der Box', this.api, this.readOnly);
            var message = createEditable('cms-editorjs-editable cms-editorjs-warning__message', this.data.message || '', 'Hinweistext schreiben ...', this.api, this.readOnly);
            var options = createElement('div', 'cms-editorjs-floating-options cms-editorjs-warning-options');
            var label = createElement('span', 'cms-editorjs-floating-options__label', 'Box');
            var variant = document.createElement('select');
            var self = this;

            options.dataset.cmsEditorUi = 'true';
            options.dataset.mutationFree = 'true';
            variant.className = 'form-select form-select-sm cms-editorjs-warning__variant';
            variant.setAttribute('aria-label', 'Art der Hinweisbox');
            variant.disabled = this.readOnly;
            [
                ['info', 'Info'],
                ['warning', 'Warnung'],
                ['success', 'Erfolg'],
                ['danger', 'Kritisch']
            ].forEach(function (item) {
                var option = document.createElement('option');
                option.value = item[0];
                option.textContent = item[1];
                variant.appendChild(option);
            });
            variant.value = this.data.variant || 'info';
            variant.addEventListener('change', function () {
                self.updateVariant(wrapper, variant.value);
                notifyToolChanged(wrapper);
            });

            options.appendChild(label);
            options.appendChild(variant);
            wrapper.appendChild(title);
            wrapper.appendChild(message);
            wrapper.appendChild(options);
            this.nodes = { wrapper: wrapper, title: title, message: message, variant: variant };

            if (!this.readOnly) {
                bindEditableFocusNextOnEnter(title, message);
                bindEditableLineBreakEnterBehavior(message);
            }
            this.updateVariant(wrapper, variant.value);
            return wrapper;
        }
        updateVariant(wrapper, variant) {
            var safeVariant = ['info', 'warning', 'success', 'danger'].indexOf(variant) !== -1 ? variant : 'info';

            if (!wrapper) {
                return;
            }

            wrapper.dataset.variant = safeVariant;
            wrapper.classList.remove('cms-editorjs-tool--warning-info', 'cms-editorjs-tool--warning-warning', 'cms-editorjs-tool--warning-success', 'cms-editorjs-tool--warning-danger');
            wrapper.classList.add('cms-editorjs-tool--warning-' + safeVariant);
        }
        save() {
            return normalizeWarningData({
                variant: this.nodes.variant ? this.nodes.variant.value : 'info',
                title: this.nodes.title ? this.nodes.title.innerHTML.trim() : '',
                message: this.nodes.message ? this.nodes.message.innerHTML.trim() : ''
            });
        }
    }

    window.CmsWarningTool = WarningTool;

    class CodeTool {
        constructor(options) {
            options = options || {};
            this.data = options.data || {};
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }
        static get toolbox() {
            return { title: 'Code', icon: '&lt;/&gt;' };
        }
        static get sanitize() {
            return {
                code: true
            };
        }
        static get enableLineBreaks() {
            return true;
        }
        static get isReadOnlySupported() {
            return true;
        }
        static get conversionConfig() {
            return {
                export: function (data) { return String(data && data.code ? data.code : ''); },
                import: function (text) { return { code: stripTags(text || '') }; }
            };
        }
        render() {
            var textarea = document.createElement('textarea');
            textarea.className = 'form-control font-monospace cms-editorjs-code-textarea';
            textarea.setAttribute('aria-label', 'Code');
            textarea.rows = 1;
            textarea.value = this.data.code || '';
            textarea.readOnly = this.readOnly;
            this.nodes.textarea = textarea;
            autoresizeTextarea(textarea, 1);
            return textarea;
        }
        save() {
            return { code: this.nodes.textarea ? this.nodes.textarea.value : '' };
        }
    }

    window.CmsCodeTool = CodeTool;

    /** Links eines HTML-Texts, etwa aus der Zwischenablage, in einem inerten Dokument gelesen (4.5.0). */
    function linksIn(html) {
        var root = createInertContainer();

        root.innerHTML = String(html || '');

        return Array.prototype.slice.call(root.querySelectorAll('a[href]')).map(function (link) {
            return { href: link.getAttribute('href') || '', hasTarget: link.hasAttribute('target') };
        });
    }

    // Für das Link-Panel (editor-link-properties.js) und Plugins: dieselbe rel-Liste und URL-Prüfung wie der
    // Client-Sanitizer. Verbindlich bleibt der Server (LinkRelPolicy, EditorJsHtmlSanitizer).
    window.CmsEditorLinkRel = Object.freeze({
        linksIn: linksIn,
        allowed: Object.freeze(CMS_ALLOWED_REL.slice()),
        seoTokens: Object.freeze(['nofollow', 'sponsored', 'ugc']),
        sanitizeUrl: sanitizeEditableUrl,
        sanitizeRule: getLinkSanitizeRule
    });
    // Für Block-Skripte (Zeitleiste, Vorfallsanzeige, Plugins): dieselbe Inline-Bereinigung wie für Absätze, geparst in einem
    // inerten <template> (Audit 4.3.6, AJS-01). Verbindlich bleibt der Server-Sanitizer beim Speichern.
    window.CmsEditorSanitize = Object.freeze({
        html: function (html, allowBlocks) {
            return sanitizeEditableHtml(html, !!allowBlocks);
        },
        url: sanitizeEditableUrl
    });

    class SpacerTool {
        constructor(options) {
            options = options || {};
            this.data = normalizeSpacerData(options && options.data ? options.data : {});
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }
        static get toolbox() {
            return { title: 'Abstand', icon: '↕' };
        }
        static get sanitize() {
            return {
                height: false,
                preset: false
            };
        }
        static get isReadOnlySupported() {
            return true;
        }
        render() {
            var wrapper = createElement('div', 'editorjs-spacer-tool');
            var badge = createElement('span', 'editorjs-spacer-tool__badge');
            var controls = createElement('div', 'editorjs-spacer-tool__controls');
            var label = createElement('span', 'editorjs-spacer-tool__control-label', 'Größe');
            var select = document.createElement('select');
            var preview = createElement('div', 'editorjs-spacer-tool__preview');

            wrapper.setAttribute('role', 'group');
            wrapper.setAttribute('aria-label', 'Abstand');
            wrapper.setAttribute('title', 'Abstand – Höhe per Hover-Auswahl ändern');

            select.className = 'form-select form-select-sm editorjs-spacer-tool__select';
            select.setAttribute('aria-label', 'Abstandshöhe wählen');
            select.disabled = this.readOnly;
            [10, 15, 25, 40, 60, 75, 100, 150, 200].forEach(function (height) {
                var option = document.createElement('option');
                option.value = String(height);
                option.textContent = height + ' px';
                select.appendChild(option);
            });
            select.addEventListener('input', () => this.setHeight(select.value));
            select.addEventListener('change', () => this.setHeight(select.value));

            controls.appendChild(label);
            controls.appendChild(select);
            wrapper.appendChild(badge);
            wrapper.appendChild(controls);
            wrapper.appendChild(preview);

            this.nodes = { wrapper: wrapper, preview: preview, badge: badge, select: select };
            this.updatePreview();

            return wrapper;
        }
        setHeight(height) {
            this.data = normalizeSpacerData({ height: height });
            this.updatePreview();
            notifyToolChanged(this.nodes.wrapper);
        }
        updatePreview() {
            var height = parseInt(this.data && this.data.height ? this.data.height : 40, 10) || 40;

            if (this.nodes.wrapper) {
                this.nodes.wrapper.dataset.height = String(height);
            }
            if (this.nodes.preview) {
                this.nodes.preview.style.height = height + 'px';
            }
            if (this.nodes.badge) {
                this.nodes.badge.textContent = height + ' px';
            }
            if (this.nodes.select && this.nodes.select.value !== String(height)) {
                this.nodes.select.value = String(height);
            }
        }
        save() {
            return normalizeSpacerData(this.data);
        }
    }

    window.CmsSpacerTool = SpacerTool;

    class MarkerTool {
        constructor(options) {
            options = options || {};
            this.api = options.api || null;
            this.button = null;
            this.tag = 'MARK';
        }
        static get isInline() {
            return true;
        }
        static get title() {
            return 'Markieren';
        }
        static get sanitize() {
            return {
                mark: {}
            };
        }
        render() {
            this.button = document.createElement('button');
            this.button.type = 'button';
            this.button.className = 'ce-inline-tool cms-editorjs-marker-tool';
            this.button.textContent = 'Mark';
            this.button.setAttribute('aria-label', 'Text markieren');

            return this.button;
        }
        surround(range) {
            var selection = window.getSelection ? window.getSelection() : null;
            var marker;
            var closestMark;

            if (!range || range.collapsed) {
                return;
            }

            closestMark = this.findClosestMark(selection && selection.anchorNode ? selection.anchorNode : range.commonAncestorContainer);
            if (closestMark) {
                this.unwrap(closestMark);
                return;
            }

            marker = document.createElement(this.tag);
            marker.appendChild(range.extractContents());
            range.insertNode(marker);

            if (selection) {
                selection.removeAllRanges();
                range.selectNodeContents(marker);
                selection.addRange(range);
            }
        }
        checkState(selection) {
            var active = !!this.findClosestMark(selection && selection.anchorNode ? selection.anchorNode : null);

            if (this.button) {
                this.button.classList.toggle('ce-inline-tool--active', active);
            }

            return active;
        }
        findClosestMark(node) {
            var element = node && node.nodeType === 1 ? node : (node && node.parentElement ? node.parentElement : null);

            return element && typeof element.closest === 'function' ? element.closest('mark') : null;
        }
        unwrap(element) {
            if (!element || !element.parentNode) {
                return;
            }

            while (element.firstChild) {
                element.parentNode.insertBefore(element.firstChild, element);
            }
            element.parentNode.removeChild(element);
        }
    }

    window.CmsMarkerTool = MarkerTool;

    var QUOTE_DESIGNS = ['bar', 'card', 'minimal', 'mark'];
    var QUOTE_DESIGN_LABELS = {
        bar: 'Balken',
        card: 'Karte',
        minimal: 'Minimal',
        mark: 'Anführungszeichen'
    };
    var QUOTE_DESIGN_ICONS = {
        bar: '<svg width="14" height="14" viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="1" y="1" width="2" height="12" rx="1" fill="currentColor"/><rect x="5.5" y="2" width="7.5" height="1.6" rx=".5" fill="currentColor"/><rect x="5.5" y="6.2" width="7.5" height="1.6" rx=".5" fill="currentColor"/><rect x="5.5" y="10.4" width="5" height="1.6" rx=".5" fill="currentColor"/></svg>',
        card: '<svg width="14" height="14" viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="1" y="1" width="12" height="12" rx="2" stroke="currentColor" stroke-width="1.4"/><rect x="3.2" y="4.2" width="7.6" height="1.3" rx=".4" fill="currentColor"/><rect x="3.2" y="7.2" width="5.5" height="1.3" rx=".4" fill="currentColor"/></svg>',
        minimal: '<svg width="14" height="14" viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="1" y="4.2" width="12" height="1.5" rx=".5" fill="currentColor"/><rect x="1" y="8.8" width="8" height="1.5" rx=".5" fill="currentColor"/></svg>',
        mark: '<svg width="14" height="14" viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M2 9V6.3C2 4.4 3.1 3 5 2.6v1.7c-1 .3-1.4.8-1.4 1.7H5V9H2Zm6.4 0V6.3c0-1.9 1.1-3.3 3-3.7v1.7c-1 .3-1.4.8-1.4 1.7h1.4V9H8.4Z" fill="currentColor"/></svg>'
    };

    function sanitizeQuoteDesign(value) {
        var design = String(value || 'bar');

        return QUOTE_DESIGNS.indexOf(design) !== -1 ? design : 'bar';
    }

    function applyQuoteDesignClass(wrapper, design) {
        if (!wrapper || !wrapper.classList) {
            return;
        }

        QUOTE_DESIGNS.forEach(function (name) {
            wrapper.classList.remove('cms-quote-preview--' + name);
        });
        wrapper.classList.add('cms-quote-preview--' + sanitizeQuoteDesign(design));
    }

    if (typeof window.Quote === 'function') {
        (function (BaseQuoteTool) {
            class CmsQuoteTool extends BaseQuoteTool {
                constructor(options) {
                    super(options);
                    var sourceData = options && options.data && typeof options.data === 'object' ? options.data : {};

                    this.data.design = sanitizeQuoteDesign(sourceData.design);
                }

                render() {
                    var wrapper = super.render();
                    var textEl = wrapper.querySelector('.' + this.css.text);
                    var captionEl = wrapper.querySelector('.' + this.css.caption);

                    this._cmsWrapperEl = wrapper;
                    applyQuoteDesignClass(wrapper, this.data.design);

                    // Stock-Quote-Tool implementiert kein onPaste/pasteConfig; EditorJS' generisches
                    // Paste-Routing fügt formatierten Zwischenablage-Inhalt dadurch nicht zuverlässig ein.
                    // Direkt an Text/Quelle die bewährte CMS-Paste-Behandlung binden (Capture-Phase,
                    // stoppt Propagation -> EditorJS-eigener Paste-Handler wird gar nicht erst erreicht).
                    if (textEl) {
                        bindEditablePasteBehavior(textEl, this.api);
                    }
                    if (captionEl) {
                        bindEditablePasteBehavior(captionEl, this.api);
                    }

                    return wrapper;
                }

                save(blockContent) {
                    var data = super.save(blockContent);
                    var normalized = normalizeQuoteData(data);

                    normalized.design = sanitizeQuoteDesign(this.data.design);

                    return normalized;
                }

                renderSettings() {
                    var baseSettings = super.renderSettings();
                    var self = this;
                    var designSettings = QUOTE_DESIGNS.map(function (design) {
                        return {
                            icon: QUOTE_DESIGN_ICONS[design],
                            label: self.api.i18n.t('Zitat-Design: ' + QUOTE_DESIGN_LABELS[design]),
                            onActivate: function () {
                                if (self._cmsWrapperEl && self.css) {
                                    var textEl = self._cmsWrapperEl.querySelector('.' + self.css.text);
                                    var captionEl = self._cmsWrapperEl.querySelector('.' + self.css.caption);

                                    if (textEl) {
                                        self.data.text = textEl.innerHTML;
                                    }
                                    if (captionEl) {
                                        self.data.caption = captionEl.innerHTML;
                                    }
                                }
                                self.data.design = design;
                                applyQuoteDesignClass(self._cmsWrapperEl, design);
                                self.block.dispatchChange();
                            },
                            isActive: self.data.design === design,
                            closeOnActivate: true
                        };
                    });

                    return baseSettings.concat(designSettings);
                }

                static get sanitize() {
                    return {
                        text: getInlineSanitizeConfig(),
                        caption: getInlineSanitizeConfig(),
                        alignment: false,
                        design: false
                    };
                }
            }

            window.CmsQuoteTool = CmsQuoteTool;
        })(window.Quote);
    }

    class CmsDelimiterTool {
        constructor(options) {
            options = options || {};
            this.data = normalizeDelimiterData(options.data || {});
            this.block = options.block || null;
            this.readOnly = !!options.readOnly;
            this.nodes = {};
        }

        static get toolbox() {
            return {
                title: 'Trennstrich',
                icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M4 12h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>'
            };
        }

        static get isReadOnlySupported() {
            return true;
        }

        static get sanitize() {
            return { style: false, lineWidth: false, lineThickness: false };
        }

        createSelect(options, value, label) {
            var select = document.createElement('select');

            select.className = 'form-select form-select-sm';
            select.setAttribute('aria-label', label);
            select.disabled = this.readOnly;
            options.forEach(function (optionData) {
                var option = document.createElement('option');
                option.value = String(optionData[0]);
                option.textContent = optionData[1];
                select.appendChild(option);
            });
            select.value = String(value);

            return select;
        }

        createSetting(label, control) {
            var wrapper = createElement('label', 'cms-editorjs-delimiter-settings__field');
            wrapper.appendChild(createElement('span', '', label));
            wrapper.appendChild(control);
            return wrapper;
        }

        render() {
            var wrapper = createElement('div', 'cms-editorjs-tool cms-editorjs-tool--delimiter');
            var preview = createElement('div', 'cms-editorjs-delimiter-preview');
            var settings = createElement('div', 'cms-editorjs-delimiter-settings');
            var style = this.createSelect([
                ['line', 'Linie'],
                ['dash', 'Striche'],
                ['star', 'Sterne']
            ], this.data.style || 'line', 'Trennstrich-Stil');
            var width = this.createSelect([
                [8, '8 %'],
                [15, '15 %'],
                [25, '25 %'],
                [35, '35 %'],
                [50, '50 %'],
                [60, '60 %'],
                [100, '100 %']
            ], this.data.lineWidth || 35, 'Linienbreite');
            var thickness = this.createSelect([
                [1, '1 px'], [2, '2 px'], [3, '3 px'],
                [4, '4 px'], [5, '5 px'], [6, '6 px']
            ], this.data.lineThickness || 2, 'Liniendicke');
            var self = this;

            settings.appendChild(this.createSetting('Stil', style));
            settings.appendChild(this.createSetting('Breite', width));
            settings.appendChild(this.createSetting('Dicke', thickness));
            wrapper.appendChild(preview);
            if (!this.readOnly) {
                wrapper.appendChild(settings);
            }

            this.nodes = {
                wrapper: wrapper,
                preview: preview,
                style: style,
                width: width,
                thickness: thickness,
                settings: settings
            };

            [style, width, thickness].forEach(function (control) {
                var handleChange = function () {
                    self.updatePreview();
                    if (self.block && typeof self.block.dispatchChange === 'function') {
                        self.block.dispatchChange();
                    }
                    notifyToolChanged(wrapper);
                };
                control.addEventListener('input', handleChange);
                control.addEventListener('change', handleChange);
            });

            this.updatePreview();
            return wrapper;
        }

        updatePreview() {
            var data = this.getCurrentData();
            var preview = this.nodes.preview;
            var visual;

            if (!preview) {
                return;
            }

            clearElement(preview);
            preview.className = 'cms-editorjs-delimiter-preview cms-editorjs-delimiter-preview--' + data.style;
            preview.dataset.lineWidth = String(data.lineWidth || 35);
            preview.dataset.lineThickness = String(data.lineThickness || 2);

            if (data.style === 'line') {
                visual = document.createElement('hr');
                visual.style.width = data.lineWidth + '%';
                visual.style.borderTopWidth = data.lineThickness + 'px';
            } else {
                visual = createElement('span', '', data.style === 'dash' ? '———' : '***');
            }
            preview.appendChild(visual);
        }

        getCurrentData() {
            return normalizeDelimiterData({
                style: this.nodes.style ? this.nodes.style.value : this.data.style,
                lineWidth: this.nodes.width ? this.nodes.width.value : this.data.lineWidth,
                lineThickness: this.nodes.thickness ? this.nodes.thickness.value : this.data.lineThickness
            });
        }

        save() {
            this.data = this.getCurrentData();
            return this.data;
        }
    }

    window.CmsDelimiterTool = CmsDelimiterTool;

    class CmsBlockClipboardTune {
        constructor(options) {
            options = options || {};
            this.api = options.api || null;
            this.block = options.block || null;
            this.readOnly = !!options.readOnly;
        }

        static get isTune() {
            return true;
        }

        render() {
            var self = this;

            return {
                icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="8" y="8" width="11" height="11" rx="2" stroke="currentColor" stroke-width="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
                label: 'Block kopieren',
                closeOnActivate: true,
                onActivate: function () {
                    return self.copyBlock();
                }
            };
        }

        copyBlock() {
            var self = this;

            if (this.readOnly || !this.block || typeof this.block.save !== 'function') {
                showCmsEditorNotice(this.api, 'Dieser Block kann nicht kopiert werden.', 'error');
                return Promise.resolve(false);
            }

            return savedBlock(this.block).then(function (block) {
                return writeCmsBlocksToClipboard([block]);
            }).then(function (copied) {
                if (!copied) {
                    throw new Error('Zwischenablage ist nicht verfügbar.');
                }
                showCmsEditorNotice(self.api, 'Block kopiert. Er kann in einem anderen EditorJS-Bereich eingefügt werden.', 'success');
                return true;
            }).catch(function (error) {
                showCmsEditorNotice(self.api, error && error.message ? error.message : 'Block konnte nicht kopiert werden.', 'error');
                return false;
            });
        }

        save() {
            return {};
        }
    }

    window.CmsBlockClipboardTune = CmsBlockClipboardTune;

    /** Blockmenü „Notiz“ (4.5.1): meldet den Block an die Karte „Notizen“ (admin-content-notes.js) und ändert nichts am Inhalt. */
    class CmsContentNoteTune {
        constructor(options) {
            this.block = options && options.block || null;
        }

        static get isTune() {
            return true;
        }

        render() {
            var self = this;

            return {
                icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M5 4h14a1 1 0 0 1 1 1v10l-5 5H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 9h8M8 13h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
                label: 'Notiz',
                closeOnActivate: true,
                onActivate: function () {
                    if (self.block && self.block.holder) {
                        self.block.holder.dispatchEvent(new CustomEvent('cms-editor-note', { bubbles: true, detail: { id: self.block.id } }));
                    }
                }
            };
        }

        save() {
            return {};
        }
    }

    /** Nur Editoren mit einer Karte „Notizen“ auf derselben Seite haben den Eintrag im Blockmenü. */
    function hasNotes(holder) {
        return Array.prototype.some.call(document.querySelectorAll('[data-content-notes]'), function (panel) {
            var editor = panel.getAttribute('data-editor');

            return !!editor && !!holder && holder.closest(editor) !== null;
        });
    }

    function resolveToolClass(toolName) {
        var globalNames = TOOL_GLOBALS[toolName];
        var toolClass = null;

        if (!Array.isArray(globalNames)) {
            globalNames = globalNames ? [globalNames] : [];
        }

        globalNames.some(function (globalName) {
            if (typeof window[globalName] === 'function') {
                toolClass = window[globalName];
                return true;
            }

            return false;
        });

        if (typeof toolClass !== 'function') {
            throw new Error('EditorJS tool missing: ' + toolName + ' (' + String(globalNames.join('|') || 'unknown') + ')');
        }

        if (toolName === 'embed') {
            patchEmbedServiceTemplates(toolClass);
        }

        return toolClass;
    }

    /**
     * Die HTML-Vorlagen von @editorjs/embed enthalten style="…" (z. B. width:100%). Das Plugin setzt sie per
     * innerHTML ein; die Produktiv-CSP blockiert solche Attribute (style-src-attr). Nach prepare() werden die
     * Attribute deshalb entfernt und die bekannten Deklarationen auf Klassen in admin.css abgebildet.
     */
    function embedTemplateWithoutInlineStyle(html) {
        var classes = [];
        var stripped = String(html || '').replace(/\sstyle\s*=\s*(["'])([^"']*)\1/gi, function (match, quote, declarations) {
            var normalized = String(declarations).replace(/\s+/g, '').toLowerCase();
            if (/(^|;)width:100%(;|$)/.test(normalized)) {
                classes.push('cms-embed-frame--full-width');
            }
            if (/(^|;)margin:0auto(;|$)/.test(normalized)) {
                classes.push('cms-embed-frame--centered');
            }
            return '';
        });

        if (classes.length) {
            stripped = stripped.replace(/^(\s*<iframe)\b/i, '$1 class="' + classes.join(' ') + '"');
        }

        return stripped;
    }

    /**
     * Audit 4.2.0 (AP-16.3/AP-17 INFO-4): Die Website bettet nur YouTube (youtube-nocookie.com), Vimeo (dnt=1) und Google
     * Maps ein (Services\EditorJs\EmbedConsent); frame-src der CSP erlaubt genau diese Hosts. Die Editor-Vorschau nutzt
     * dieselben Adressen. Für andere Dienste zeigt die Vorschau einen Hinweis statt eines iframes, das die CSP blockieren würde
     * (auf der Website erscheinen sie als Link).
     */
    var CMS_EMBED_FRAME_SERVICES = { youtube: true, vimeo: true, gmaps: true };
    var cmsEmbedToolClass = null;

    function cmsPrivacyEmbedUrl(service, url) {
        var value = String(url || '');
        if (service === 'youtube') {
            return value.replace(/^https:\/\/(?:www\.)?youtube\.com\/embed\//, 'https://www.youtube-nocookie.com/embed/');
        }
        if (service === 'vimeo' && /^https:\/\/player\.vimeo\.com\/video\//.test(value) && !/[?&]dnt=1(?:&|$)/.test(value)) {
            return value + (value.indexOf('?') === -1 ? '?' : '&') + 'dnt=1';
        }
        return value;
    }

    function normalizeEmbedData(data) {
        var normalized = Object.assign({}, data);
        if (typeof normalized.embed === 'string' && typeof normalized.service === 'string') {
            normalized.embed = cmsPrivacyEmbedUrl(normalized.service, normalized.embed);
        }
        return normalized;
    }

    /** Tool-Klasse des Blocks „Video“ oder null, wenn dieser Editor ihn nicht lädt. */
    function videoBlockClass() {
        return EXTRA_BLOCKS.reduce(function (found, block) {
            return found || (block.name === 'video' && typeof block.toolClass.isVideoUrl === 'function' ? block.toolClass : null);
        }, null);
    }

    function isEmbedServiceUrl(text) {
        var value = String(text || '').trim();
        var videoClass = videoBlockClass();
        if (videoClass && videoClass.isVideoUrl(value)) {
            return true;
        }
        var services = cmsEmbedToolClass && cmsEmbedToolClass.services && typeof cmsEmbedToolClass.services === 'object' ? cmsEmbedToolClass.services : null;
        if (!services || value === '' || /\s/.test(value) || value.length > 2000) {
            return false;
        }
        return Object.keys(services).some(function (key) {
            return services[key] && services[key].regex instanceof RegExp && services[key].regex.test(value);
        });
    }

    function patchEmbedServiceTemplates(embedClass) {
        if (embedClass.__cmsTemplatesPatched || typeof embedClass.prepare !== 'function') {
            return;
        }

        var originalPrepare = embedClass.prepare;
        embedClass.prepare = function () {
            var result = originalPrepare.apply(this, arguments);
            var services = embedClass.services && typeof embedClass.services === 'object' ? embedClass.services : {};
            // Mit dem Block „Video“ (4.4.0) werden eingefügte Videoadressen ein Video-Block; vorhandene Embed-Blöcke bleiben lesbar.
            if (videoBlockClass() && embedClass.patterns) {
                delete embedClass.patterns.youtube;
                delete embedClass.patterns.vimeo;
            }
            Object.keys(services).forEach(function (key) {
                if (!services[key]) {
                    return;
                }
                if (typeof services[key].embedUrl === 'string') {
                    services[key].embedUrl = cmsPrivacyEmbedUrl(key, services[key].embedUrl);
                }
                if (!CMS_EMBED_FRAME_SERVICES[key]) {
                    services[key].html = '<div class="cms-embed-preview-unavailable">Keine Vorschau: Auf der Website erscheint dieser Inhalt als Link zum Anbieter.</div>';
                } else if (typeof services[key].html === 'string') {
                    services[key].html = embedTemplateWithoutInlineStyle(services[key].html);
                }
            });

            return result;
        };
        embedClass.__cmsTemplatesPatched = true;
        cmsEmbedToolClass = embedClass;
    }

    function tryResolveToolClass(toolName) {
        try {
            return resolveToolClass(toolName);
        } catch (error) {
            logWarn('Optional EditorJS tool skipped: ' + toolName, error);
            return null;
        }
    }

    function tryResolvePluginClass(pluginName) {
        var globalNames = PLUGIN_GLOBALS[pluginName];
        var pluginClass = null;

        if (!Array.isArray(globalNames)) {
            globalNames = globalNames ? [globalNames] : [];
        }

        globalNames.some(function (globalName) {
            if (typeof window[globalName] === 'function') {
                pluginClass = window[globalName];
                return true;
            }

            return false;
        });

        if (typeof pluginClass !== 'function') {
            logWarn('Optional EditorJS plugin skipped: ' + pluginName, { globals: globalNames });
            return null;
        }

        return pluginClass;
    }

    // Release-Prüfung 4.1.0 (FUN-410-07): Der Nutzungsindex der Block-Vorlagen kennt Beiträge, Seiten und Vorlagen.
    // In den Editoren der Wissensdatenbank und der Hub-Sites würde eine Vorlage ohne Löschwarnung und Neuindizierung
    // eingebunden. Dort fehlt „Vorlagen“ in der Block-Auswahl; bereits vorhandene Blöcke bleiben ladbar und gehen beim
    // Speichern nicht verloren.
    var REUSABLE_BLOCK_TOOL = 'reusableBlock';
    var REUSABLE_BLOCK_EXCLUDED_HOLDERS = '.editorjs-wrap--cms-knowledgebase, .hub-editorjs-holder';

    function supportsReusableBlockInsert(holder) {
        if (!holder || typeof holder.closest !== 'function') {
            return true;
        }

        return holder.closest(REUSABLE_BLOCK_EXCLUDED_HOLDERS) === null;
    }

    function withoutToolbox(ToolClass) {
        if (typeof ToolClass !== 'function') {
            return ToolClass;
        }

        return class extends ToolClass {
            static get toolbox() {
                return undefined;
            }
        };
    }

    function addTool(tools, toolName, definition, required) {
        var toolClass = required ? resolveToolClass(toolName) : tryResolveToolClass(toolName);

        if (!toolClass) {
            return false;
        }

        tools[toolName] = Object.assign({}, definition || {}, { class: toolClass });
        return true;
    }

    function getAvailableBlockTunes(tools) {
        return TUNE_TOOL_NAMES.filter(function (tuneName) {
            return !!tools[tuneName];
        });
    }

    function withBlockTunes(definition, tunes) {
        var resolvedDefinition = Object.assign({}, definition || {});

        if (Array.isArray(tunes) && tunes.length > 0) {
            resolvedDefinition.tunes = tunes.slice();
        }

        return resolvedDefinition;
    }

    function buildMediaUrl(uploadUrl, action) {
        var baseUrl = uploadUrl || '/api/media';
        var separator = String(baseUrl).indexOf('?') === -1 ? '?' : '&';

        return String(baseUrl) + separator + 'action=' + encodeURIComponent(action);
    }

    function resolveUploadContext(getUploadContext) {
        var context;

        if (typeof getUploadContext !== 'function') {
            return {};
        }

        try {
            context = getUploadContext();
        } catch (error) {
            logWarn('Upload context could not be resolved.', error);
            return {};
        }

        return context && typeof context === 'object' ? context : {};
    }

    function normalizeUploadContextKeys(context) {
        var normalized = {};

        Object.keys(context || {}).forEach(function (key) {
            var value = context[key];
            var normalizedKey;

            if (value === null || typeof value === 'undefined' || value === false || value === '') {
                return;
            }

            normalizedKey = key.replace(/[A-Z]/g, function (match) {
                return '_' + match.toLowerCase();
            });
            normalized[normalizedKey] = value === true ? '1' : String(value);
        });

        return normalized;
    }

    function appendUploadContext(formData, getUploadContext) {
        var context = normalizeUploadContextKeys(resolveUploadContext(getUploadContext));

        Object.keys(context).forEach(function (key) {
            formData.append(key, context[key]);
        });
    }

    function buildUploadJsonPayload(basePayload, getUploadContext) {
        return Object.assign({}, normalizeUploadContextKeys(resolveUploadContext(getUploadContext)), basePayload || {});
    }

    function normalizeImageResponse(payload) {
        var response = payload && typeof payload === 'object' ? payload : {};
        var file = response.file && typeof response.file === 'object' ? response.file : {};
        var url = String(file.url || response.url || '');

        if (!response.success || url === '') {
            throw new Error(String(response.message || 'Bild konnte nicht verarbeitet werden.'));
        }

        return {
            success: 1,
            file: Object.assign({}, file, { url: url })
        };
    }

    function parseEditorJsonResponse(response, fallbackMessage) {
        return response.text().then(function (text) {
            var payload = {};

            if (String(text || '').trim() !== '') {
                try {
                    payload = JSON.parse(text);
                } catch (_error) {
                    throw new Error(fallbackMessage || 'EditorJS-Serverantwort war kein gültiges JSON.');
                }
            }

            if (!response.ok) {
                throw new Error(String(payload && payload.message ? payload.message : (fallbackMessage || 'EditorJS-Anfrage fehlgeschlagen.')));
            }

            return payload;
        });
    }

    function buildImageUploader(uploadUrl, csrfToken, getUploadContext) {
        return {
            uploadByFile: function (file) {
                var body = new FormData();
                var validationError = validateEditorImageFile(file);

                if (validationError !== '') {
                    return Promise.reject(new Error(validationError));
                }

                body.append('image', file);
                body.append('csrf_token', csrfToken || '');
                appendUploadContext(body, getUploadContext);

                return fetch(buildMediaUrl(uploadUrl, 'upload_image'), {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    headers: csrfToken ? { 'X-CSRF-Token': csrfToken } : {}
                }).then(function (response) {
                    return parseEditorJsonResponse(response, 'Bild konnte nicht hochgeladen werden.');
                }).then(normalizeImageResponse);
            },
            uploadByUrl: function (url) {
                return fetch(buildMediaUrl(uploadUrl, 'fetch_image'), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: Object.assign({
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }, csrfToken ? { 'X-CSRF-Token': csrfToken } : {}),
                    body: JSON.stringify(buildUploadJsonPayload({ url: String(url || '') }, getUploadContext))
                }).then(function (response) {
                    return parseEditorJsonResponse(response, 'Bild-URL konnte nicht verarbeitet werden.');
                }).then(normalizeImageResponse);
            }
        };
    }

    function buildFileUploader(uploadUrl, csrfToken, getUploadContext) {
        return {
            uploadByFile: function (file) {
                var body = new FormData();

                body.append('file', file);
                body.append('attachment', file);
                body.append('csrf_token', csrfToken || '');
                appendUploadContext(body, getUploadContext);

                return fetch(buildMediaUrl(uploadUrl, 'upload_file'), {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    headers: csrfToken ? { 'X-CSRF-Token': csrfToken } : {}
                }).then(function (response) {
                    return parseEditorJsonResponse(response, 'Datei konnte nicht hochgeladen werden.');
                }).then(function (payload) {
                    var response = payload && typeof payload === 'object' ? payload : {};
                    var filePayload = response.file && typeof response.file === 'object' ? response.file : {};
                    var url = String(filePayload.url || response.url || '');

                    if (!response.success || url === '') {
                        throw new Error(String(response.message || 'Datei konnte nicht verarbeitet werden.'));
                    }

                    return {
                        success: 1,
                        file: Object.assign({}, filePayload, {
                            url: url,
                            name: filePayload.name || (file && file.name) || 'download'
                        })
                    };
                });
            },
            uploadByUrl: function (url) {
                var cleanUrl = sanitizeEditableUrl(url);
                var fileName = cleanUrl.split(/[?#]/)[0].split('/').pop() || 'download';

                if (cleanUrl === '') {
                    return Promise.reject(new Error('Datei-URL ist ungültig.'));
                }

                return Promise.resolve({
                    success: 1,
                    file: {
                        url: cleanUrl,
                        name: fileName
                    }
                });
            }
        };
    }

    function buildTools(uploadUrl, csrfToken, options, holder, access) {
        var tools = {};
        var inlineToolbar = false;
        var resolvedOptions = options && typeof options === 'object' ? options : {};
        var getUploadContext = typeof resolvedOptions.getUploadContext === 'function' ? resolvedOptions.getUploadContext : null;
        var availableBlockTunes;

        addTool(tools, 'inlineCode', {}, false);
        addTool(tools, 'underline', {}, false);
        addTool(tools, 'strikethrough', {}, false);
        // Link-Eigenschaften als Inline-Werkzeug (editor-link-properties.js); sichtbar nur dort, wo eine Inline-Toolbar
        // aktiv ist (KB-Editoren). Ersetzt das frühere Plugin „hyperlink“ (D435-19).
        addTool(tools, 'cmsLink', {}, false);
        addTool(tools, 'marker', {}, false);
        addTool(tools, 'spoiler', {}, false);
        addTool(tools, 'textColor', {
            config: {
                colorCollections: ['#111827', '#2563eb', '#7c3aed', '#dc2626', '#ea580c', '#16a34a', '#64748b', '#ffffff'],
                defaultColor: '#2563eb',
                type: 'text',
                customPicker: true
            }
        }, false);

        addTool(tools, 'anchor', { config: { maxWords: 4, maxChars: 80 } }, false);
        addTool(tools, 'alignmentTune', {
            config: {
                default: 'left',
                blocks: {
                    header: 'left',
                    paragraph: 'left',
                    quote: 'left'
                }
            }
        }, false);
        addTool(tools, 'indentTune', {
            config: {
                version: window.EditorJS && window.EditorJS.version ? window.EditorJS.version : '2.31',
                indentSize: 24,
                maxIndent: 6,
                minIndent: 0,
                handleShortcut: false
            }
        }, false);
        addTool(tools, 'textVariant', {}, false);
        addTool(tools, 'blockClipboard', {}, true);
        availableBlockTunes = getAvailableBlockTunes(tools);
        if (hasNotes(holder)) {
            tools.contentNote = { class: CmsContentNoteTune };
            availableBlockTunes.push('contentNote');
        }
        if (access) {
            tools[access.name] = access.tool;
            availableBlockTunes.push(access.name);
        }

        addTool(tools, 'paragraph', withBlockTunes({
            inlineToolbar: inlineToolbar,
            config: { placeholder: 'Text schreiben ...' }
        }, availableBlockTunes), true);

        addTool(tools, 'header', withBlockTunes({
            inlineToolbar: inlineToolbar,
            config: { levels: [2, 3, 4], defaultLevel: 2 }
        }, availableBlockTunes), true);

        addTool(tools, 'list', withBlockTunes({
            inlineToolbar: inlineToolbar,
            config: { defaultStyle: (editorDefaults().blocks.list || {}).style || 'unordered', maxLevel: 4 }
        }, availableBlockTunes), true);

        addTool(tools, 'image', withBlockTunes({
            inlineToolbar: inlineToolbar,
            config: {
                uploadUrl: uploadUrl,
                csrfToken: csrfToken,
                uploader: buildImageUploader(uploadUrl, csrfToken, getUploadContext),
                captionPlaceholder: 'Bildunterschrift',
                buttonContent: 'Bild auswählen'
            }
        }, availableBlockTunes), true);

        addTool(tools, 'quote', withBlockTunes({
            inlineToolbar: inlineToolbar,
            config: {
                quotePlaceholder: 'Zitat',
                captionPlaceholder: 'Quelle'
            }
        }, availableBlockTunes), true);

        addTool(tools, 'code', withBlockTunes({}, availableBlockTunes), true);
        addTool(tools, 'table', withBlockTunes({
            inlineToolbar: inlineToolbar,
            config: { rows: 3, cols: 3, maxRows: 20, maxCols: 10, maxrows: 20, maxcols: 10 }
        }, availableBlockTunes), true);
        addTool(tools, 'delimiter', withBlockTunes({
            config: {
                styleOptions: ['line', 'dash', 'star'],
                defaultStyle: 'line',
                lineWidthOptions: [8, 15, 25, 35, 50, 60, 100],
                defaultLineWidth: 35,
                lineThicknessOptions: [1, 2, 3, 4, 5, 6],
                defaultLineThickness: 2
            }
        }, availableBlockTunes), true);
        addTool(tools, 'spacer', withBlockTunes({}, availableBlockTunes), true);

        addTool(tools, 'embed', withBlockTunes({
            inlineToolbar: inlineToolbar,
            config: {
                services: {
                    youtube: true,
                    vimeo: true,
                    twitter: true,
                    instagram: true,
                    codepen: true,
                    // Audit 4.2.0 (AP-17, INFO-4): Einbettungslink aus Google Maps („Karte teilen“ → „Karte einbetten“).
                    gmaps: {
                        regex: /^https:\/\/www\.google\.com\/maps\/embed\?pb=([A-Za-z0-9!._~%:*+,;=@\/-]+)$/,
                        embedUrl: 'https://www.google.com/maps/embed?pb=<%= remote_id %>',
                        html: '<iframe height="450" frameborder="0" allowfullscreen></iframe>',
                        height: 450,
                        width: 600
                    }
                }
            }
        }, availableBlockTunes), false);
        addTool(tools, 'linkTool', withBlockTunes({
            inlineToolbar: inlineToolbar,
            config: {
                endpoint: buildMediaUrl(uploadUrl, 'fetch_link'),
                headers: csrfToken ? { 'X-CSRF-Token': csrfToken } : {}
            }
        }, availableBlockTunes), false);
        if (tools.linkTool) {
            tools.linkTool.class = withLinkToolRel(tools.linkTool.class);
        }
        addTool(tools, 'attaches', withBlockTunes({
            config: {
                uploader: buildFileUploader(uploadUrl, csrfToken, getUploadContext),
                buttonText: 'Datei auswählen'
            }
        }, availableBlockTunes), false);
        addTool(tools, 'warning', withBlockTunes({
            inlineToolbar: inlineToolbar,
            config: { titlePlaceholder: 'Titel', messagePlaceholder: 'Hinweistext' }
        }, availableBlockTunes), false);
        addTool(tools, 'alert', withBlockTunes({
            inlineToolbar: inlineToolbar,
            shortcut: 'CMD+SHIFT+A',
            config: {
                alertTypes: ['primary', 'secondary', 'info', 'success', 'warning', 'danger', 'light', 'dark'],
                defaultType: 'info',
                defaultAlign: 'left',
                messagePlaceholder: 'Hinweistext'
            }
        }, availableBlockTunes), false);
        addTool(tools, 'raw', withBlockTunes({}, availableBlockTunes), false);
        addTool(tools, 'accordion', withBlockTunes({
            inlineToolbar: inlineToolbar
        }, availableBlockTunes), false);
        addTool(tools, 'imageGallery', withBlockTunes({
            config: {
                uploadUrl: uploadUrl,
                csrfToken: csrfToken,
                uploader: buildImageUploader(uploadUrl, csrfToken, getUploadContext)
            }
        }, availableBlockTunes), true);

        addTool(tools, 'mediaText', withBlockTunes({
            inlineToolbar: inlineToolbar,
            config: {
                uploadUrl: uploadUrl,
                csrfToken: csrfToken,
                uploader: buildImageUploader(uploadUrl, csrfToken, getUploadContext)
            }
        }, availableBlockTunes), true);

        addTool(tools, 'button', withBlockTunes({}, availableBlockTunes), true);
        addTool(tools, 'carousel', withBlockTunes({}, availableBlockTunes), true);

        // Startwerte neuer Blöcke aus den Voreinstellungen (4.5.0); Listen regelt `config.defaultStyle`.
        Object.keys(editorDefaults().blocks).forEach(function (type) {
            if (type !== 'list' && tools[type]) {
                tools[type].class = withNewBlockDefaults(tools[type].class, type);
            }
        });

        EXTRA_BLOCKS.forEach(function (block) {
            var definition = block.definition && typeof block.definition === 'object' ? block.definition : {};
            var toolClass = block.toolClass;

            // normalize ist eine Angabe für normalizeBlock(), keine Einstellung für Editor.js.
            if (Object.prototype.hasOwnProperty.call(definition, 'normalize')) {
                definition = Object.assign({}, definition);
                delete definition.normalize;
            }

            // Blöcke mit `media: true` (z. B. „Zeitleiste“) erhalten Upload und Mediathek dieses Editors
            // (gleicher Endpunkt, gleiches CSRF-Token und gleicher Upload-Kontext wie „Bild + Text“).
            if (block.media === true) {
                definition = Object.assign({}, definition, {
                    inlineToolbar: definition.inlineToolbar !== undefined ? definition.inlineToolbar : inlineToolbar,
                    config: Object.assign({}, definition.config || {}, {
                        uploadUrl: uploadUrl,
                        csrfToken: csrfToken,
                        imageUploader: buildImageUploader(uploadUrl, csrfToken, getUploadContext),
                        fileUploader: buildFileUploader(uploadUrl, csrfToken, getUploadContext),
                        validateImageFile: validateEditorImageFile,
                        openImageLibrary: function (pickerOptions) {
                            createImageLibraryPicker({ uploadUrl: uploadUrl, csrfToken: csrfToken }, pickerOptions || {});
                        }
                    })
                });
            }

            // Release-Prüfung 4.1.0 (FUN-410-07): „Vorlagen“ nur dort einfügbar, wo der Nutzungsindex die Verwendung kennt.
            if (block.name === REUSABLE_BLOCK_TOOL && !supportsReusableBlockInsert(holder)) {
                toolClass = withoutToolbox(toolClass);
            }

            // 4.6.1: Blöcke, die das Konto nicht einfügen darf; vorhandene bleiben lesbar.
            if (holder && typeof holder.closest === 'function' && holder.closest('[data-editorjs-no-insert~="' + block.name + '"]') !== null) {
                toolClass = withoutToolbox(toolClass);
            }

            tools[block.name] = Object.assign(withBlockTunes(definition, availableBlockTunes), { class: toolClass });
        });

        return tools;
    }

    function getEditorHistoryState(editor) {
        var undo = editor && editor.cmsPlugins ? editor.cmsPlugins.undo : null;

        return {
            canUndo: !!(undo && typeof undo.canUndo === 'function' && undo.canUndo()),
            canRedo: !!(undo && typeof undo.canRedo === 'function' && undo.canRedo())
        };
    }

    function dispatchPluginState(holder, editor) {
        var detail = {
            plugins: editor && editor.cmsPlugins ? Object.keys(editor.cmsPlugins) : [],
            history: getEditorHistoryState(editor)
        };

        if (holder && typeof holder.dispatchEvent === 'function' && typeof window.CustomEvent === 'function') {
            holder.dispatchEvent(new CustomEvent('cms-editor-plugin-state', { detail: detail }));
        }

        if (editor) {
            editor.cmsPluginState = detail;
        }
    }

    /** Zeichnet den Stand neu und wartet, bis die Blöcke stehen; das Versprechen von Editor.js löst erst ein, wenn der Browser nichts zu tun hat. */
    function drawBlocks(blocks, state) {
        var first = blocks.getBlockByIndex(0);
        var before = first ? first.holder : null;
        var timer;

        return Promise.race([blocks.render({ blocks: state }), new Promise(function (resolve) {
            timer = window.setInterval(function () {
                var now = blocks.getBlockByIndex(0);

                if (now && now.holder !== before && blocks.getBlocksCount() === state.length) {
                    resolve();
                }
            }, 20);
        })]).finally(function () {
            window.clearInterval(timer);
        });
    }

    /**
     * Blöcke, in denen sich zwei Stände unterscheiden, wenn sich jeder davon einzeln ersetzen lässt; sonst null. Platzhalter unbekannter
     * Blöcke lassen sich das nicht: `update()` erwartet dort andere Daten, als der Stand enthält. Ihre Zusatzangaben merkt sich die Seite.
     */
    function replaceableBlocks(state, other) {
        var plain = function (block) {
            return JSON.stringify([block.type, block.data, isUnknownBlock(block) ? null : block.tunes || {}]);
        };
        var changed;

        if (state.length !== other.length || state.some(function (block, index) {
            return !block.id || block.id !== other[index].id || block.type !== other[index].type;
        })) {
            return null;
        }
        changed = state.filter(function (block, index) {
            return plain(block) !== plain(other[index]);
        });

        return changed.some(isUnknownBlock) ? null : changed;
    }

    /**
     * Editor.js gibt bei jedem Speichern dasselbe Objekt mit den Zusatzangaben eines Blocks heraus. Ohne Kopie änderte sich mit der
     * Zugriffsregel oder Ausrichtung auch jeder frühere Stand, und Rückgängig fände keinen Unterschied (4.6.1).
     */
    function keepHistoryCopies(undo) {
        var save = undo.save;

        if (typeof save === 'function') {
            undo.save = function (state) {
                return save.call(undo, JSON.parse(JSON.stringify(state)));
            };
        }
    }

    /**
     * Rückgängig und Wiederholen: Das Plugin setzt Blöcke einzeln wieder ein, ohne ihre Zusatzangaben, und leert dabei Blöcke, die kein
     * Werkzeug kennt. Hier ersetzt der Schritt nur, was sich unterscheidet, oder zeichnet den ganzen Stand neu (4.5.0).
     */
    function redrawChangedBlocks(undo, holder) {
        var queue = Promise.resolve();

        [['undo', 'canUndo', -1], ['redo', 'canRedo', 1]].forEach(function (step) {
            var original = undo[step[0]];
            var run = function () {
                var target = undo[step[1]]() ? undo.stack[undo.position + step[2]] : null;
                var changed;
                var index;

                if (!target) {
                    return undefined;
                }
                changed = replaceableBlocks(target.state, undo.stack[undo.position].state);
                undo.position += step[2];
                undo.shouldSaveHistory = false;
                undo.onUpdate();
                index = Math.max(0, Math.min(target.index, target.state.length - 1));

                return (changed === null ? drawBlocks(undo.blocks, target.state) : Promise.all(changed.map(function (block) {
                    return undo.blocks.update(block.id, block.data, block.tunes || {});
                }))).then(function () {
                    notifyToolChanged(holder);
                    undo.setCaretIndex(index, target.caretIndex);
                });
            };

            if (typeof original !== 'function' || !Array.isArray(undo.stack)) {
                return;
            }
            // Ein Schritt nach dem anderen: Zwei gleichzeitige Neuzeichnungen brächten die Blöcke durcheinander. Jeder meldet sich selbst,
            // weil Editor.js beim Neuzeichnen keine Änderungen meldet und das Formular sonst den alten Stand behielte.
            undo[step[0]] = function () {
                queue = queue.then(run).catch(function (error) {
                    logWarn('EditorJS history step failed.', error);
                });

                return queue;
            };
        });
    }

    function initializeEditorPlugins(editor, holder, normalizedData) {
        var UndoPlugin = tryResolvePluginClass('undo');
        var DragDropPlugin = tryResolvePluginClass('dragDrop');
        var undoInstance;

        editor.cmsPlugins = editor.cmsPlugins || {};
        if (editor.cmsReadOnly) {
            dispatchPluginState(holder, editor);

            return;
        }

        if (UndoPlugin && !editor.cmsPlugins.undo) {
            try {
                undoInstance = new UndoPlugin({
                    editor: editor,
                    maxLength: 80,
                    config: { debounceTimer: 350 },
                    onUpdate: function () {
                        dispatchPluginState(holder, editor);
                    }
                });
                if (typeof undoInstance.initialize === 'function') {
                    undoInstance.initialize(normalizedData || { blocks: [] });
                }
                keepHistoryCopies(undoInstance);
                redrawChangedBlocks(undoInstance, holder);
                editor.cmsPlugins.undo = undoInstance;
            } catch (error) {
                logWarn('EditorJS undo plugin init failed.', error);
            }
        }

        if (DragDropPlugin && !editor.cmsPlugins.dragDrop) {
            try {
                editor.cmsPlugins.dragDrop = new DragDropPlugin(editor, '2px solid #2563eb');
            } catch (error) {
                logWarn('EditorJS drag/drop plugin init failed.', error);
            }
        }

        dispatchPluginState(holder, editor);
    }

    /**
     * Enter in der Bildunterschrift eines Embed-Blocks (Audit 4.2 AP-16.3 INFO-6). Editor.js 2.31.7 (auch 2.32.0-rc.7) teilt
     * dort den Block über BlockEvents.enter(): bei frisch eingefügten Embeds ist kein Input erkannt, split() ruft appendChild(undefined)
     * auf („parameter 1 is not of type 'Node'“); sonst wandert der Rest der Bildunterschrift in einen neuen Absatz, markierter Text
     * geht verloren. Der Handler läuft in der Capture-Phase am Holder vor dem Editor.js-Handler am Redactor und legt wie am Blockende
     * einen leeren Absatz hinter dem Embed an; die Bildunterschrift bleibt unverändert. Shift+Enter und IME-Komposition bleiben beim
     * Editor. Entfallen kann das, sobald ein Bundle-Update den Kernfehler behebt.
     */
    function createEmbedCaptionEnterHandler(holder, getEditor) {
        return function (event) {
            var target = event.target;
            var editor = getEditor();
            var blockNode;
            var index = -1;

            if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229) {
                return;
            }
            if (!target || typeof target.closest !== 'function' || !target.closest('.embed-tool__caption')) {
                return;
            }
            if (!editor || !editor.blocks || typeof editor.blocks.insert !== 'function') {
                return;
            }

            blockNode = target.closest('.ce-block');
            if (!blockNode || !holder.contains(blockNode)) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            if (blockNode.dataset && blockNode.dataset.id && typeof editor.blocks.getBlockIndex === 'function') {
                index = editor.blocks.getBlockIndex(blockNode.dataset.id);
            }
            if (typeof index !== 'number' || index < 0) {
                index = editor.blocks.getCurrentBlockIndex();
            }
            if (typeof index !== 'number' || index < 0) {
                return;
            }

            try {
                editor.blocks.insert(undefined, {}, undefined, index + 1, true);
                if (editor.caret && typeof editor.caret.setToBlock === 'function') {
                    editor.caret.setToBlock(index + 1, 'start');
                }
            } catch (error) {
                logWarn('Absatz nach Embed konnte nicht angelegt werden.', error);
            }
        };
    }

    /** Link-Eigenschaften (editor-link-properties.js, L-03): Panel für Links im Editor; ohne das Modul kein Panel. */
    function bindLinkProperties(holder, editor) {
        var module = window.CmsEditorLinkProperties;

        if (!module || typeof module.bind !== 'function') {
            return function () {};
        }
        try {
            return module.bind(holder, editor, {
                notifyChanged: notifyToolChanged,
                sanitizeUrl: sanitizeEditableUrl,
                allowedRel: CMS_ALLOWED_REL.slice()
            });
        } catch (error) {
            logWarn('Link properties init failed.', error);
            return function () {};
        }
    }

    function createCmsEditor(holderId, initialData, uploadUrl, csrfToken, options) {
        var holder = document.getElementById(holderId);
        var editor;
        var normalizedData;
        var tools;
        var resolvedOptions = options && typeof options === 'object' ? options : {};
        var toolChangeSyncTimer = null;
        var changeSyncInFlight = false;
        var changeSyncPending = false;
        var changeSyncDestroyed = false;
        var originalDestroy;
        var cleanupBlockClipboard = function () {};
        var cleanupLinkProperties = function () {};
        var cleanupAccessRules = function () {};
        var access;
        var embedCaptionEnterHandler = null;
        var syncEditorChange;
        var runEditorChangeSync;
        var reportEditorError = function (stage, error) {
            if (typeof resolvedOptions.onError === 'function') {
                try {
                    resolvedOptions.onError(error, { holderId: holderId, stage: stage });
                } catch (callbackError) {
                    logWarn('Editor onError callback failed.', callbackError);
                }
            }
        };

        if (!holder) {
            throw new Error('EditorJS holder missing: ' + holderId);
        }

        if (typeof window.EditorJS !== 'function') {
            throw new Error('EditorJS UMD core missing.');
        }

        (Array.isArray(resolvedOptions.knownBlocks) ? resolvedOptions.knownBlocks : []).forEach(function (block) {
            keepUnknownBlock(block, true);
        });
        normalizedData = normalizeInitialData(initialData, resolvedOptions.keepUnknownBlocks === true, true, String(holderId).replace(/_editorjs_\d+$/, ''));
        access = accessRules() ? accessRules().create(holder, normalizedData, {
            readOnly: !!resolvedOptions.readOnly,
            savedBlock: savedBlock,
            keepTunes: function (block, tunes) { keepUnknownBlock({ id: block.id, type: block.type, data: block.data, tunes: tunes }, tunes === null); },
            notifyChanged: notifyToolChanged,
            notice: function (api, text) { showCmsEditorNotice(api, text, 'error'); }
        }) : null;
        tools = buildTools(uploadUrl, csrfToken, resolvedOptions, holder, access);
        holder.dataset.editorState = 'loading';
        holder.setAttribute('role', holder.getAttribute('role') || 'region');
        holder.setAttribute('aria-label', holder.getAttribute('aria-label') || 'Block-Editor');
        holder.setAttribute('aria-busy', 'true');
        if (!holder.hasAttribute('tabindex')) {
            holder.tabIndex = -1;
        }
        ['tight', 'normal', 'wide'].forEach(function (gap) {
            holder.classList.toggle('cms-editor-gap--' + gap, editorDefaults().gap === gap);
        });
        applyEditorPreviewTypography(holder, resolvedOptions.themeTypography || resolvedOptions.typography || {});

        runEditorChangeSync = function () {
            if (changeSyncDestroyed || typeof resolvedOptions.onChange !== 'function') {
                return;
            }

            if (!editor || typeof editor.save !== 'function') {
                changeSyncPending = true;
                return;
            }

            if (changeSyncInFlight) {
                changeSyncPending = true;
                return;
            }

            changeSyncInFlight = true;
            changeSyncPending = false;

            editor.save().then(function (output) {
                if (!changeSyncDestroyed) {
                    try {
                        resolvedOptions.onChange(normalizeInitialData(output, resolvedOptions.keepUnknownBlocks === true));
                    } catch (callbackError) {
                        logWarn('Editor onChange callback failed.', callbackError);
                        reportEditorError('change-callback', callbackError);
                    }
                }
            }, function (error) {
                logWarn('Change sync failed.', error);
                reportEditorError('change-sync', error);
            }).then(function () {
                changeSyncInFlight = false;
                if (changeSyncPending && !changeSyncDestroyed) {
                    runEditorChangeSync();
                }
            });
        };

        syncEditorChange = function () {
            if (typeof resolvedOptions.onChange !== 'function') {
                return;
            }

            if (toolChangeSyncTimer !== null) {
                window.clearTimeout(toolChangeSyncTimer);
            }

            toolChangeSyncTimer = window.setTimeout(function () {
                toolChangeSyncTimer = null;
                runEditorChangeSync();
            }, 80);
        };

        if (holder.cmsEditorToolChangeHandler) {
            holder.removeEventListener('cms-editorjs-tool-change', holder.cmsEditorToolChangeHandler);
        }
        if (holder.cmsEditorNativeChangeHandler) {
            holder.removeEventListener('change', holder.cmsEditorNativeChangeHandler, true);
        }
        holder.cmsEditorToolChangeHandler = syncEditorChange;
        holder.cmsEditorNativeChangeHandler = syncEditorChange;
        holder.addEventListener('cms-editorjs-tool-change', syncEditorChange);
        holder.addEventListener('change', syncEditorChange, true);

        try {
            editor = new window.EditorJS({
                holder: holderId,
                data: normalizedData,
                tools: tools,
                // Auch Platzhalter für Blöcke ohne Werkzeug, etwa Spalten, zeigen ihre Zugriffsregel (4.6.1).
                tunes: access ? [access.name] : undefined,
                defaultBlock: 'paragraph',
                readOnly: !!resolvedOptions.readOnly,
                logLevel: resolvedOptions.logLevel || 'ERROR',
                minHeight: 160,
                autofocus: false,
                placeholder: 'Schreibe Inhalt oder wähle einen Block ...',
                i18n: {
                    direction: 'ltr',
                    messages: EDITOR_I18N_DE
                },
                onReady: function () {
                    holder.dataset.editorState = 'editor';
                    holder.setAttribute('aria-busy', 'false');
                    if (!resolvedOptions.readOnly) {
                        cleanupBlockClipboard = bindCmsBlockClipboardBehavior(holder, editor);
                        cleanupLinkProperties = bindLinkProperties(holder, editor);
                        cleanupAccessRules = access ? access.bind(editor) : cleanupAccessRules;
                    }
                    initializeEditorPlugins(editor, holder, normalizedData);
                    logInfo('Editor ready.', { holderId: holderId, tools: TOOL_NAMES });
                    if (typeof resolvedOptions.onReady === 'function') {
                        try {
                            resolvedOptions.onReady(editor, { holderId: holderId, tools: Object.keys(tools) });
                        } catch (callbackError) {
                            logWarn('Editor onReady callback failed.', callbackError);
                            reportEditorError('ready-callback', callbackError);
                        }
                    }
                    holder.cmsEditorInstance = editor;
                    holder.dispatchEvent(new CustomEvent('cms-editor-ready', { bubbles: true }));
                },
                onChange: function (api, event) {
                    if (access) {
                        access.changed(event);
                    }
                    syncEditorChange();
                },
                onError: function (error) {
                    reportEditorError('runtime', error);
                }
            });
        } catch (error) {
            holder.dataset.editorState = 'error';
            holder.setAttribute('aria-busy', 'false');
            reportEditorError('init', error);
            throw error;
        }
        editor.cmsAvailableTools = Object.keys(tools);
        editor.cmsReadOnly = !!resolvedOptions.readOnly;
        if (editor.cmsReadOnly) {
            // Editor.js gibt schreibgeschützten Text nicht heraus. Wer den Inhalt liest (Prüfung, Assistent, Formular), bekommt den geladenen.
            var loadedText = JSON.stringify(normalizedData);
            var readLoaded = function () {
                editor.save = function () { return Promise.resolve(JSON.parse(loadedText)); };
            };
            readLoaded();
            Promise.resolve(editor.isReady).then(readLoaded, function () {});
        }
        editor.cmsKeepsUnknownBlocks = resolvedOptions.keepUnknownBlocks === true;
        editor.cmsAcceptsUnknownBlocks = resolvedOptions.acceptUnknownBlocks === true;
        editor.cmsAcceptedTypes = Array.isArray(resolvedOptions.acceptedTypes) ? resolvedOptions.acceptedTypes : [];

        if (holder.cmsEmbedCaptionEnterHandler) {
            holder.removeEventListener('keydown', holder.cmsEmbedCaptionEnterHandler, true);
            delete holder.cmsEmbedCaptionEnterHandler;
        }
        if (!resolvedOptions.readOnly) {
            embedCaptionEnterHandler = createEmbedCaptionEnterHandler(holder, function () { return editor; });
            holder.cmsEmbedCaptionEnterHandler = embedCaptionEnterHandler;
            holder.addEventListener('keydown', embedCaptionEnterHandler, true);
        }

        if (editor.isReady && typeof editor.isReady.then === 'function') {
            editor.isReady.catch(function (error) {
                holder.dataset.editorState = 'error';
                holder.setAttribute('aria-busy', 'false');
                reportEditorError('ready', error);
            });
        }

        originalDestroy = typeof editor.destroy === 'function' ? editor.destroy.bind(editor) : null;
        editor.destroy = function () {
            var destroyResult;

            changeSyncDestroyed = true;
            changeSyncPending = false;
            if (toolChangeSyncTimer !== null) {
                window.clearTimeout(toolChangeSyncTimer);
                toolChangeSyncTimer = null;
            }
            holder.removeEventListener('cms-editorjs-tool-change', syncEditorChange);
            holder.removeEventListener('change', syncEditorChange, true);
            if (holder.cmsEditorToolChangeHandler === syncEditorChange) {
                delete holder.cmsEditorToolChangeHandler;
            }
            if (holder.cmsEditorNativeChangeHandler === syncEditorChange) {
                delete holder.cmsEditorNativeChangeHandler;
            }
            cleanupBlockClipboard();
            cleanupLinkProperties();
            cleanupAccessRules();
            if (embedCaptionEnterHandler) {
                holder.removeEventListener('keydown', embedCaptionEnterHandler, true);
                if (holder.cmsEmbedCaptionEnterHandler === embedCaptionEnterHandler) {
                    delete holder.cmsEmbedCaptionEnterHandler;
                }
                embedCaptionEnterHandler = null;
            }
            holder.removeAttribute('aria-busy');

            destroyResult = originalDestroy ? originalDestroy() : undefined;
            if (destroyResult && typeof destroyResult.catch === 'function') {
                return destroyResult.catch(function (error) {
                    logWarn('Editor destroy failed.', error);
                });
            }

            return destroyResult;
        };

        return editor;
    }

    function saveEditorToInput(editor, input) {
        if (!editor || typeof editor.save !== 'function' || !input) {
            return Promise.resolve(false);
        }
        if (editor.cmsReadOnly) {
            return Promise.resolve(true);
        }

        return editor.save().then(function (output) {
            input.value = JSON.stringify(normalizeInitialData(output));
            return true;
        });
    }

    window.createCmsEditor = createCmsEditor;
    window.cmsEditorNewBlockData = newBlockData;
    window.saveEditorToInput = saveEditorToInput;
    window.cmsNormalizeEditorJsData = normalizeInitialData;
    window.cmsEditorJsCopyBlocks = withoutBlockIds;
    window.cmsEditorJsOrgAssetTools = TOOL_NAMES.slice();
    window.cmsEditorJsOrgAssetPlugins = PLUGIN_NAMES.slice();
    window.cmsEditorJsCoreReady = Promise.resolve(typeof window.EditorJS === 'function');

    if (!window.cmsEditorDebug || typeof window.cmsEditorDebug !== 'object') {
        window.cmsEditorDebug = {};
    }
    window.cmsEditorDebug.orgAssetBoot = {
        version: VERSION,
        hasCore: typeof window.EditorJS === 'function',
        tools: TOOL_NAMES.slice(),
        plugins: PLUGIN_NAMES.slice(),
        globals: Object.assign({}, TOOL_GLOBALS),
        pluginGlobals: Object.assign({}, PLUGIN_GLOBALS),
        loadedAt: new Date().toISOString()
    };

    logInfo('Factory loaded.', window.cmsEditorDebug.orgAssetBoot);
})();
