# Interne Links

Kurzbeschreibung: zeigt Inhalte, auf die kein anderer Inhalt verlinkt, und schlägt passende Stellen für Links vor (seit 4.4.2).

> **Stand:** 2026-12-30 | **Version:** 4.4.3 | **Status:** Stable
> **Route:** `/admin/seo-internal-links` | **Capability:** `manage_settings` | **Core-Modul:** `seo`

## English (summary)

*SEO → Internal links* lists published posts, pages and entries of custom content types that no other content links to, and shows places in other contents where a link would fit. In the editors, the card *Passende interne Links* suggests link targets for the text being written. Suggestions are computed locally from titles and key terms; no text leaves the server, and a link is only set when somebody chooses it.

## Inhalte ohne eingehenden Link

Gezählt werden die Links aller öffentlichen Quellen, die der [Broken Link Checker](BROKEN-LINKS.md) kennt, auch aus Menüs und Hub-Sites. Links eines Inhalts auf sich selbst zählen nicht. Grundlage ist der Bestand dort: Ohne einen vollständigen Durchgang dort ist die Liste leer, und neue Links erscheinen nach dem Speichern oder dem nächsten Durchgang.

*Stellen suchen* findet Textstellen in anderen Inhalten, an denen ein Link auf den gewählten Inhalt passt, und führt in den jeweiligen Editor.

## Vorschläge im Editor

Die Karte *Passende interne Links* steht bei Beiträgen, Seiten und Einträgen eigener Inhaltstypen. *Vorschläge suchen* vergleicht den Text, auch ungespeichert, mit den Titeln und Begriffen veröffentlichter Inhalte derselben Sprache.

- Vorgeschlagen wird nur Text, der noch kein Link ist, nicht in Überschriften oder Programmcode steht und dessen Ziel noch nicht verlinkt ist.
- *Verlinken* setzt den Link im Editor. Gespeichert ist er erst mit dem Inhalt.
- Die Suche läuft auf dem eigenen Server, ohne KI-Dienst.

## Rechte

Die Liste verlangt `manage_settings`. Die Vorschläge im Editor bekommen Administratoren mit dem Bearbeitungsrecht des Inhalts, wie beim Übersetzungsdienst.

## Technik

| Bereich | Datei |
|---|---|
| Seite | `CMS/admin/seo-internal-links.php`, `CMS/admin/views/seo/internal-links.php` |
| Karte im Editor | `CMS/admin/views/partials/link-suggestions-card.php`, `CMS/assets/js/admin-link-suggestions.js` |
| JSON-Endpunkt | `CMS/admin/link-suggestions.php` ([ADMIN-API-AJAX.md](../ADMIN-API-AJAX.md)) |
| Suche | `CMS/core/Services/Links/InternalLinkAdvisor.php`, `LinkSuggestionMatcher.php` |
