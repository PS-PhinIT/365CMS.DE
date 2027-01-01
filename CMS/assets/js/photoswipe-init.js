/**
 * PhotoSwipe V5 – Automatische Lightbox für Bilder
 *
 * Scannt alle Bilder in .post-content, .page-content und [data-photoswipe]
 * und aktiviert die PhotoSwipe-Lightbox für Klick-Events.
 *
 * Seit 4.5.3 ist jedes Element mit `data-photoswipe-group` eine eigene Galerie aus Links auf große Bilder, mit sichtbarer
 * Bildunterschrift (`figcaption`). Der Container trägt zusätzlich `no-lightbox`, damit der Seiteninhalt die Bilder nicht doppelt zeigt.
 *
 * Einbindung (im Theme-Footer):
 *   <link rel="stylesheet" href="/assets/photoswipe/photoswipe.css">
 *   <script type="module" src="/assets/js/photoswipe-init.js"></script>
 *
 * @package CMSv2\Frontend
 */
(async function () {
    'use strict';

    // Als ES-Modul geladen: document.currentScript ist hier immer null.
    const photoswipeBase = new URL('../photoswipe/', import.meta.url).href;
    // Audit 4.3.6 (PERF-26): Version der Bibliothek aus der eigenen URL (`?v=…&pswp=…`, Bootstrap) an Module und CSS hängen.
    // Die Dateien werden ein Jahr „immutable“ gecacht; ohne Version blieben nach einem Update die alten Module im Browser.
    const ownUrl = new URL(import.meta.url);
    const libraryVersion = ownUrl.searchParams.get('pswp') || ownUrl.searchParams.get('v') || '';
    const libraryUrl = file => photoswipeBase + file + (libraryVersion !== '' ? '?v=' + encodeURIComponent(libraryVersion) : '');

    // Release-Prüfung 4.1.0 (PERF, cwv:2): Erst Container und Bilder suchen, dann laden. Seiten ohne passende
    // Bilder laden keines der beiden Module (zusammen rund 68 KB). Verlinkte Bilder (z. B. Link-Vorschauen)
    // bleiben Links und werden nicht in ein zweites <a> verschachtelt.
    const containers = Array.from(document.querySelectorAll('.post-content, .page-content, [data-photoswipe]'))
        .filter(container => !container.parentElement || !container.parentElement.closest('.post-content, .page-content, [data-photoswipe]'));
    const isLightboxImage = img => !img.closest('.no-lightbox') && (!img.closest('a') || img.closest('a[data-pswp-src]') !== null);
    const galleries = containers.filter(container => Array.from(container.querySelectorAll('img')).some(isLightboxImage));
    // PhotoSwipe zeichnet den rechten Pfeil mit <use>; das entfernt die Prüfung des HTML (Trusted Types), der Knopf blieb ohne Zeichen.
    const arrowNext = '<svg aria-hidden="true" class="pswp__icn" viewBox="0 0 60 60" width="60" height="60"><path d="M29 43l-3 3-16-16 16-16 3 3-13 13 13 13z"></path></svg>';
    const groups = Array.from(document.querySelectorAll('[data-photoswipe-group]')).filter(group => group.querySelector('a[href] img'));
    if (galleries.length === 0 && groups.length === 0) return;

    // Release-Prüfung 4.1.0 (PERF, cwv:2): Stylesheet nur bei Bedarf nachladen, falls der Server es nicht schon ausgibt.
    if (!document.querySelector('link[rel="stylesheet"][href*="photoswipe.css"]')) {
        const stylesheet = document.createElement('link');
        stylesheet.rel = 'stylesheet';
        stylesheet.href = libraryUrl('photoswipe.css');
        document.head.appendChild(stylesheet);
    }

    // Release-Prüfung 4.1.0 (PERF, cwv:2): Nur die kleine Lightbox sofort laden, den PhotoSwipe-Kern (54 KB) erst beim ersten Klick.
    const { default: PhotoSwipeLightbox } = await import(libraryUrl('photoswipe-lightbox.esm.min.js'));
    const loadPhotoSwipeCore = () => import(libraryUrl('photoswipe.esm.min.js'));

    galleries.forEach(container => {
        const images = Array.from(container.querySelectorAll('img')).filter(isLightboxImage);
        if (images.length === 0) return;

        // Wrap each image in <a> if not already wrapped
        images.forEach((img, index) => {
            if (img.closest('a[data-pswp-src]')) return;

            const src = img.dataset.fullSrc || img.src;
            const wrapper = document.createElement('a');
            wrapper.href = src;
            wrapper.setAttribute('data-pswp-src', src);
            wrapper.setAttribute('data-pswp-width', img.naturalWidth || 1200);
            wrapper.setAttribute('data-pswp-height', img.naturalHeight || 800);
            wrapper.style.cursor = 'zoom-in';
            // Bild ohne Alternativtext (dekorativ oder ohne Bildunterschrift): Der Link braucht trotzdem einen Namen (WCAG 2.4.4/4.1.2).
            if (!(img.getAttribute('alt') || '').trim()) {
                wrapper.setAttribute('aria-label', (document.documentElement.lang || '').toLowerCase().startsWith('en') ? 'Enlarge image' : 'Bild vergrößern');
            }

            // Load actual dimensions after image is loaded
            if (!img.complete) {
                img.addEventListener('load', () => {
                    wrapper.setAttribute('data-pswp-width', img.naturalWidth || 1200);
                    wrapper.setAttribute('data-pswp-height', img.naturalHeight || 800);
                });
            }

            // <picture> (AVIF/WebP-Quellen, seit 4.1.0) als Ganzes umschließen: Die <source>-Elemente wirken nur,
            // solange das <img> direktes Kind von <picture> bleibt.
            const target = img.parentElement && img.parentElement.tagName === 'PICTURE' ? img.parentElement : img;
            target.parentNode.insertBefore(wrapper, target);
            wrapper.appendChild(target);
        });

        // Initialize PhotoSwipe lightbox for this container
        const lightbox = new PhotoSwipeLightbox({
            gallery: container,
            children: 'a[data-pswp-src]',
            pswpModule: loadPhotoSwipeCore,
            arrowNextSVG: arrowNext,
            bgOpacity: 0.9,
            padding: { top: 20, bottom: 20, left: 20, right: 20 },
            showHideAnimationType: 'zoom'
        });

        lightbox.init();
    });

    // 4.5.3: eigene Galerien (Screenshots auf der Einzelseite eines Downloads).
    const english = (document.documentElement.lang || '').toLowerCase().startsWith('en');
    const words = english
        ? { close: 'Close (Esc)', zoom: 'Zoom (z)', previous: 'Previous image', next: 'Next image', error: 'The image cannot be loaded.', position: 'Image %1 of %2', gallery: 'Images' }
        : { close: 'Schließen (Esc)', zoom: 'Vergrößern (z)', previous: 'Vorheriges Bild', next: 'Nächstes Bild', error: 'Das Bild lässt sich nicht laden.', position: 'Bild %1 von %2', gallery: 'Bilder' };

    groups.forEach(group => {
        const lightbox = new PhotoSwipeLightbox({
            gallery: group,
            children: 'a[href]',
            pswpModule: loadPhotoSwipeCore,
            arrowNextSVG: arrowNext,
            bgOpacity: 0.9,
            // Unten bleibt Platz für die Bildunterschrift.
            padding: { top: 56, bottom: 96, left: 20, right: 20 },
            closeTitle: words.close,
            zoomTitle: words.zoom,
            arrowPrevTitle: words.previous,
            arrowNextTitle: words.next,
            errorMsg: words.error,
            // Den Fokus setzt `destroy` unten: auf die Vorschau des zuletzt gezeigten Bildes.
            returnFocus: false,
            showHideAnimationType: 'zoom'
        });

        // Nach „Bild ersetzen“ in der Medienverwaltung stimmen die gespeicherten Maße nicht mehr; das geladene Bild kennt die echten.
        lightbox.addFilter('domItemData', (itemData, element, link) => {
            const image = link.querySelector('img');
            itemData.w = (image && image.naturalWidth) || Number(link.dataset.pswpWidth) || 1200;
            itemData.h = (image && image.naturalHeight) || Number(link.dataset.pswpHeight) || 800;
            itemData.width = itemData.w;
            itemData.height = itemData.h;
            return itemData;
        });

        lightbox.on('uiRegister', () => {
            const pswp = lightbox.pswp;
            pswp.element.setAttribute('aria-label', group.dataset.pswpLabel || words.gallery);
            pswp.ui.registerElement({
                name: 'cms-caption',
                order: 9,
                isButton: false,
                appendTo: 'root',
                onInit: element => {
                    element.setAttribute('aria-live', 'polite');
                    const spoken = document.createElement('span');
                    spoken.className = 'pswp__cms-caption-position';
                    const visible = document.createElement('span');
                    visible.className = 'pswp__cms-caption-text';
                    element.append(spoken, visible);
                    const update = () => {
                        const link = pswp.currSlide && pswp.currSlide.data.element;
                        const figure = link ? link.closest('figure') : null;
                        const source = figure ? figure.querySelector('figcaption') : null;
                        const image = link ? link.querySelector('img') : null;
                        const alt = image ? (image.getAttribute('alt') || '').trim() : '';
                        spoken.textContent = words.position.replace('%1', String(pswp.currIndex + 1)).replace('%2', String(pswp.getNumItems())) + (alt !== '' ? ': ' + alt : '') + '. ';
                        visible.textContent = source ? source.textContent : '';
                        visible.lang = source ? source.lang : '';
                        visible.hidden = visible.textContent === '';
                    };
                    pswp.on('change', update);
                    update();
                }
            });
            pswp.on('destroy', () => {
                const link = pswp.currSlide && pswp.currSlide.data.element;
                if (link) {
                    link.focus();
                }
            });
        });

        lightbox.init();
    });
})();
