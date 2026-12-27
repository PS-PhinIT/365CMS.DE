# 365CMS 4.3.5: Sicherheitsvertrag

> **Stand:** 2026-12-27 | **Gilt für:** Link-Eigenschaften (L) und Kennzeichnung „Anzeige“ (S)

## Grundsatz

Der Server bleibt die verbindliche Grenze. Das Panel und der Client-Sanitizer sind Komfort. Jede Angabe aus dem
Browser läuft beim Speichern durch `EditorJsSanitizer` → `EditorJsHtmlSanitizer`
(`CMS/core/Services/EditorJs/EditorJsSanitizer.php:93`) und beim Rendern erneut
(`CMS/core/Services/EditorJsRenderer.php:1649-1652`).

## XSS und Attribut-Einschleusung am Link

| Risiko | Maßnahme |
|---|---|
| `javascript:`, `data:`, `vbscript:` in `href` | unverändert über `sanitizeEditableUrl` (`CMS/assets/js/editor-init.js:429-448`) und `EditorJsHtmlSanitizer::sanitizeUrl`; erlaubt sind `http`, `https`, `mailto`, `tel`, relativ, `#`. Leeres Ergebnis löst den Link auf (`EditorJsHtmlSanitizer.php:239-243`) |
| verschleierte Schemata (`java&#x09;script:`, Großschreibung, Steuerzeichen) | Entities vor der Prüfung auflösen; Testfälle in Q-01 |
| Event-Handler (`onmouseover`) oder `style` am `<a>` | Server entfernt alle Attribute und setzt nur `href`, `title`, `target`, `rel` neu (`EditorJsHtmlSanitizer.php:229-236`) |
| beliebige `rel`-Werte | nur Tokens aus `LinkRelPolicy::ALLOWED_REL`; alles andere fällt weg |
| `target` mit Fenstername | nur `_blank`, `_self` (`EditorJsHtmlSanitizer.php:251-254`) |
| `title` mit HTML | `plainText()`, höchstens 160 Zeichen |
| `data-*` am `<a>` | weiter verboten (D435-02) |

## `target="_blank"` und `noopener`

- Bei `_blank` ergänzen Client, Server und Purifier immer `noopener noreferrer`
  (`editor-init.js:609-616`, `EditorJsHtmlSanitizer.php:440-446`, `PurifierService.php:427-434`).
- Das Panel zeigt die beiden Werte bei `_blank` gesperrt an. Abwählen ist nicht möglich.
- Die Beitragsregel (S-06) fügt nur Tokens hinzu und entfernt nie `noopener` oder `noreferrer`.
- Der Knopf „Öffnen“ im Panel nutzt `window.open(url, '_blank', 'noopener,noreferrer')` und nur nach erneuter
  URL-Prüfung.

## Panel: CSP und Trusted Types

- CSP: `script-src 'self' 'nonce-…'`, `style-src 'self' 'nonce-…' https://fonts.googleapis.com`
  (`CMS/core/Security.php:114-115`), `trusted-types cms365 default sanitize-html dompurify`,
  `require-trusted-types-for 'script'` (`Security.php:307-334`). Im Produktivbetrieb erzwungen, bei `CMS_DEBUG` nur
  Report-Only.
- Das Panel baut DOM ausschließlich mit `createElement`, `textContent`, `setAttribute`. Kein `innerHTML`,
  `insertAdjacentHTML` oder `outerHTML` mit Werten aus Link oder Eingabe.
- Keine `style`-Attribute im Markup, kein `<style>`-Element. Position über `element.style.left/top` (CSSOM),
  wie die Auswahl-Leiste (`CMS/assets/js/admin-content-editor.js:3046-3047`).
- Kein `eval`, kein `new Function`, keine String-Timer.
- Die `default`-Policy (`CMS/assets/js/cms-csp-runtime.js:76-186`, DOMPurify 3.5.2) bleibt die Rückfallebene,
  nicht der Plan. Sie betrifft das Panel nur indirekt: Editor.js setzt Blockinhalte per `innerHTML`, dabei
  bleiben `rel` und `target` erhalten (`rel` in der DOMPurify-Standardliste, `target` über `ADD_ATTR`,
  `cms-csp-runtime.js:88-92`).
- Prüfung: Q-03 mit erzwungener CSP.

## Werte im Panel

- Die URL wird beim Tippen geprüft und vor „Übernehmen“ nochmals mit `sanitizeEditableUrl`. Ungültig bedeutet:
  nicht übernehmen.
- Linktext wird nur angezeigt (`textContent`), nicht als HTML gesetzt.
- Werte aus vorhandenem `title` oder `href` werden als Text in Eingabefelder geschrieben (`input.value`), nie als
  Markup.

## Beitragsflag

| Risiko | Maßnahme |
|---|---|
| Fremde Schlüssel in `_cms` (Formular, Import) | `SponsoredContentService::normalizeStored()` übernimmt nur bekannte Schlüssel mit Typprüfung; Rest verworfen |
| `sponsor_url` als Angriffsvektor (`javascript:`) | nur `http`/`https`, sonst leer; Ausgabe mit `htmlspecialchars` und `rel="sponsored noopener"` |
| Sponsorname, Hinweistext mit HTML | reiner Text, Längengrenzen 150 bzw. 300 Zeichen, Ausgabe escaped |
| `label` außerhalb der Liste | nur `anzeige`, `werbung`, `gesponsert`; sonst `anzeige` |
| `set_by`, `set_at` aus dem Formular | werden ignoriert und serverseitig gesetzt |
| Vorlagenfeld `_cms` überschreibt das Flag | Vorlagenfelder mit `_`-Präfix werden abgelehnt (`PostsModule.php:3156-3162`) |
| CSRF | Speichern läuft über das bestehende Beitragsformular mit Token; kein neuer Endpunkt |
| Stilles Entfernen | nur mit Veröffentlichungsrecht bei veröffentlichten Beiträgen (`ContentWorkflow.php:117`), Audit-Eintrag (`CMS/core/AuditLogger.php:66`) |
| Mitglieder setzen das Flag | Mitgliederformular hat keine Felder; Hook übernimmt den bestehenden Zustand aus der DB. Ein von außen mitgeschicktes `sponsored_present` prüft der Hook gegen das Bearbeitungsrecht wie das Adminformular |
| `set_by` aus fremder Installation (Import) | wird beim Import auf das importierende Konto gesetzt |

## Badge und Hinweiskasten

- Ausgabe nur über `cms_post_sponsored_badge()`; Texte aus i18n und Datensatz werden escaped.
- Filter `cms_sponsored_badge_html` gibt HTML zurück. Das ist ein Theme-/Plugin-Vertrag wie andere HTML-Filter;
  dokumentieren, dass der Rückgabewert escaped sein muss.
- Kein Inhalt nur über CSS `::before` oder `aria-label`; das Badge ist sichtbarer Text.

## Linkregel beim Rendern

- Arbeitet auf dem fertigen, bereits sanitisierten HTML. Sie liest nur `href` und ändert nur `rel`.
- DOM-basiert mit dem HTML5-Parser `Dom\HTMLDocument` (DESIGN.md, Abschnitt 6), keine Regex auf HTML. Der
  libxml-Helfer des Purifiers (`PurifierService.php:531-568`) bleibt dort, wo er ist.
- Schneller Ausstieg ohne Flag oder ohne `<a`.
- Keine Netzwerkabfrage, keine Weiterleitung. Es entsteht kein offener Redirect, weil keine URL umgeschrieben oder
  über einen eigenen Endpunkt geleitet wird.

## Kein offener Redirect, keine neuen Endpunkte

- 4.3.5 führt keinen Klick-Zähler, keinen `/go/`-Endpunkt und keine Link-Weiterleitung ein.
- Das Panel ruft keine Server-API auf. Die Hosterkennung im Browser nutzt `window.location.host` und das Attribut
  `data-cms-site-hosts` am `<body>` (nur Anzeige, keine Sicherheitsentscheidung). Verbindlich ist allein
  `LinkRelPolicy::isExternal` beim Rendern.

## Rechte

| Aktion | Recht |
|---|---|
| Links im Editor bearbeiten | wie bisher: Bearbeitungsrecht am Inhalt |
| Flag setzen | Bearbeitungsrecht am Beitrag |
| Flag entfernen (veröffentlicht) | zusätzlich Veröffentlichungsrecht |
| Einstellungen `seo_sponsored_add_nofollow`, `seo_sitemap_news_exclude_sponsored`, `seo_sponsored_link_marker` | wie die übrigen SEO-Einstellungen in `CMS/admin/modules/seo/SeoSuiteModule.php` |

## Datenschutz

- `set_by` ist eine Benutzer-ID im Beitrag; sie wird im Frontend und in der API nicht ausgegeben. Der
  Inhaltsaustausch exportiert sie mit `post_meta_json` wie `author_id`.
- Sponsorname und -URL sind in der Regel Firmenangaben und dienen der Angabe des Auftraggebers (DDG § 6 Abs. 1
  Nr. 2, Information, keine Rechtsberatung). Personennamen sind möglich und werden dann öffentlich angezeigt;
  Hinweis im Admin-Text.
