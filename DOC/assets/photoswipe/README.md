# PhotoSwipe

> **Stand:** 2026-12-29 | **Version:** 4.3.10 | **Status:** Stable
> **English summary:** PhotoSwipe provides the lightbox and gallery function in the frontend. Details in German below.

## Kurzbeschreibung

`PhotoSwipe` liefert die Lightbox-/Galeriefunktion im Frontend.

## Quellordner

- `CMS/assets/photoswipe/`

## Verwendung in 365CMS

- CSS/JS-Ausgabe in `CMS/core/Bootstrap.php`
- Initialisierung über `CMS/assets/js/photoswipe-init.js`
- Seit 4.3.6 hängt `photoswipe-init.js` an Bibliothek und Stylesheet die Version der jeweiligen Datei (`?v=`, Parameter `pswp` an der URL des Init-Skripts). Ein Update der Bibliothek erreicht Browser so sofort, ohne auf das Ablaufen des Browser-Caches zu warten.

## Website / GitHub

- Website: https://photoswipe.com/
- GitHub: https://github.com/dimsemenov/PhotoSwipe