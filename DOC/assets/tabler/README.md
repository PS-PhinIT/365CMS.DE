# Tabler Core

> **English summary:** Tabler is the primary admin UI framework of 365CMS. Details in German below.

> **Stand:** 2026-12-29 | **Version:** 4.3.10 | **Tabler:** 1.8.6 | **Tabler Icons:** 3.62.0

## Kurzbeschreibung

`Tabler` ist das primäre Admin-UI-Framework von 365CMS.

## Quellordner

- `CMS/assets/tabler/`
- `CMS/assets/tabler-icons/` für die lokal eingebundenen Tabler-Icon-Webfonts

## Verwendung in 365CMS

- direkte CSS-Einbindung in `CMS/admin/partials/header.php`
- direkte JS-Einbindung in `CMS/admin/partials/footer.php`
- seit `3.3.42` lädt der Admin-Header die Tabler Icons nicht mehr über jsDelivr/CDN, sondern ausschließlich lokal über `/assets/tabler-icons/tabler-icons.min.css`

## Update auf Tabler 1.8.6 (4.3.4)

- `dist/css/tabler.min.css` und `dist/js/tabler.min.js` aus npm `@tabler/core@1.8.6`, wieder ohne `sourceMappingURL`-Kommentar. Gegenüber 1.6.1 entfällt keine CSS-Klasse. Das Erscheinungsbild wurde nicht im Browser verglichen.

## Update auf Tabler 1.6.1 (3.4.18)

- Übernommen werden nur `dist/css/tabler.min.css` und `dist/js/tabler.min.js` aus dem npm-Paket `@tabler/core@1.6.1` (das GitHub-Archiv `tabler--tabler-core-1.6.1.zip` im privaten Asset-Repository `CMS_ASSETS/` enthält kein `dist/`).
- Lokale Anpassung wie schon bei 1.4.0: Der abschließende `sourceMappingURL`-Kommentar wird entfernt, weil die Runtime keine `.map`-Dateien ausliefert (sonst 404 in den Browser-Devtools). Sonst bytegleich zum Upstream-Build.
- JavaScript: Bootstrap 5.3.8 ist in `tabler.min.js` enthalten und unter `window.tabler` bzw. `window.tabler.bootstrap` erreichbar. `js/tabler-bootstrap-bridge.js` setzt daraus weiterhin `window.bootstrap`, sodass alle `bootstrap.Modal`/`Tooltip`-Aufrufe in Core und Plugins unverändert funktionieren.
- Sichtbare Änderungen aus 1.5/1.6: System-Schriftstapel statt „Inter“ (`--tblr-font-sans-serif`), Farben in `oklch()`, neue neutrale Grauskala, Fokus-Ring als `outline`. Die `--tblr-*-rgb`-Variablen (z. B. `--tblr-primary-rgb` in `admin*.css`) sind deprecated, bleiben aber bis Tabler 2.0 erhalten.

## Lokale Icon-Webfonts

Die Webfont-Dateien aus `CMS/assets/tabler-icons/fonts/` (Stand 3.62.0 aus npm `@tabler/icons-webfont`, bytegleich) sind produktiver Runtime-Bestand. Seit 3.62.0 verweist `tabler-icons.min.css` auf 51 Teilschriften je Kategorie (`unicode-range`, nur woff2); der Browser lädt nur die benötigten. Bei Asset-Refreshes genau die im CSS referenzierten Dateien übernehmen. Gegenüber 3.48.0 ist keines der im Code verwendeten Icons entfallen.

## Website / GitHub

- Website: https://tabler.io/
- GitHub: https://github.com/tabler/tabler
- Tabler Icons (`CMS/assets/tabler-icons/`): https://tabler.io/icons / https://github.com/tabler/tabler-icons