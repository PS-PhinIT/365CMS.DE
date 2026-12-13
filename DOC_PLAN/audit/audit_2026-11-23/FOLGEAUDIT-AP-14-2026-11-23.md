# AP-14 – Barrierefreiheit und Oberfläche (Version 4.2.14)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27). Erstmals **mit laufender Seite**: PHP-Entwicklungsserver und
MariaDB 10.11 lokal, Chromium über Playwright, axe-core 4.10.2 mit den Regeln WCAG 2.0 und 2.1 Stufe A und AA. Die Testkopie lief mit gelockerter
PHP-Mindestversion (PHP 8.3.6 statt 8.4.1); das Repository blieb unverändert. Maßstab: [Audit-Katalog, AP-14](../AUDIT-KATALOG-4.2.0.md#ap-14-barrierefreiheit-und-oberflaeche).
Der Bericht betrifft nur AP-14; er ist keine Freigabe der gesamten Oberfläche. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Vier Befunde (MEDIUM bis LOW, umgesetzt): zu geringer Farbkontrast im Admin und in den Mitgliederseiten (151 Stellen auf 25 Seiten), horizontales
Scrollen der Mitgliederseiten bei 320 px, ein Link auf der Kontaktseite und 27 von 32 Dialogen im Admin ohne zugänglichen Namen. Nach den Korrekturen meldet axe auf allen
gemessenen Seiten keine Verstöße mehr. Die Tastaturführung ist auf zehn Seiten ohne Befund; Bildschirmleser sind nicht geprüft.

**Nachtrag 10.12.2026:** 14.3 im Browser geprüft (Chromium über Playwright, axe-core 4.10.2 mit WCAG 2.0, 2.1 und 2.2 A/AA, PHP-Server und eigene MariaDB 10.11) an sieben Formularen: Anmeldung, Registrierung, Passwort vergessen, Kontakt, Profil und Passwortwechsel im Mitgliederbereich, Benutzer anlegen im Admin. Je Formular: axe vor und nach dem Absenden mit Fehlern, Beschriftung, `required`/`aria-required`, sichtbare Kennzeichnung, `autocomplete`, Fehlermeldung (`role=alert`, `aria-invalid`, Fokus), Zeitlimit des Captchas, Fensterbreiten von 320 bis 1024 px und Fokusrahmen per Tastatur nach Ende der CSS-Übergänge. Drei Befunde (LOW, umgesetzt): Mitgliederseiten scrollten bei Zoom 200 % um 4 px seitlich (TMP-AP14-5), der Fokusrahmen der Formularfelder im Standard-Theme lag unter 3:1 (TMP-AP14-6), Sekundärtext auf getönten Flächen lag bei 4,4:1 (TMP-AP14-7).

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 14.1 axe-core | ja (Teil) | Alle WCAG-2.x-A/AA-Regeln auf 7 öffentlichen Seiten (Start, Anmeldung, Registrierung, Passwort vergessen, 404, Suche, Kontakt) und 8 Admin-Seiten (Übersicht, Beiträge, Seiten, Benutzer, Medien, Einstellungen, Kommentare, Formulare): vor den Korrekturen nur `color-contrast` auffällig. Die Regel `color-contrast` zusätzlich auf weiteren Admin-Seiten (Plugins, Themes, SEO, Analyse, Newsletter, Downloads, Weiterleitungen, Sicherungen, Protokolle, Rollen, Gruppen, Bestellungen) und drei Mitgliederseiten (Übersicht, Profil, Sicherheit): insgesamt 151 Stellen auf 25 Seiten; nach den Korrekturen 0 Stellen auf 23 Seiten, öffentlich 0 Verstöße. | Alle Regeln auf den übrigen Admin- und Mitgliederseiten, Beitrag und Seite mit Inhalt, Editor, Dialoge. |
| 14.2 Tastatur | ja, mit Befund | Tabulator-Lauf auf Start, Anmeldung, Registrierung, Kontakt, Admin (Übersicht, Beiträge, Einstellungen, Benutzer) und Mitgliederbereich (Übersicht, Profil): 17 bis 70 Fokusstopps je Seite, **alle sichtbar und mit erkennbarem Fokus** (Umriss, Schatten, Rand-, Hintergrund- oder Textfarbe ändert sich gegenüber dem Ruhezustand); kein `tabindex` größer 0; die Reihenfolge folgt dem Aufbau (Logo bzw. Seitenleiste zuerst; einen Sprunglink „Zum Inhalt springen“ hat der Admin, axe meldet keine fehlende Umgehung). Dialoge: „Neuer Ordner“ (Medien), „Neue Rolle“, „Neue Gruppe“ öffnen mit dem Fokus im Dialog, der Tabulator bleibt im Dialog (die Umlaufstelle ist die Adressleiste), Esc schließt und gibt den Fokus an den Auslöser zurück; Befund TMP-AP14-4: kein Name. | Weitere Dialoge (nur 3 von 32 haben einen sichtbaren Auslöser ohne Daten), Drag-and-Drop-Alternativen, Editor.js-Werkzeugleiste, Kontrast des Fokusrahmens. |
| 14.3 Formulare | ja, mit Befunden (Nachtrag 10.12.2026) | Sieben Formulare im Browser: alle Felder beschriftet, `autocomplete` passend (`username`, `current-password`, `new-password`, `email`, `name`, `given-name`, `bday` usw.). Fehler: Anmeldung, Registrierung, Passwort vergessen und Passwortwechsel melden Serverfehler in einer Fläche mit `role=alert` (`cms-auth-alert`, `alert-danger`), Erfolg im Profil mit `role=status`; das Kontaktformular setzt `aria-invalid` und `aria-describedby` je Feld, fasst die Fehler in einer Fläche mit `role=alert` zusammen und setzt den Fokus darauf. Profil, Passwortwechsel und Admin nutzen zusätzlich die Prüfung des Browsers (`required`, Typ). Pflichtfelder: Kontakt mit Stern (`aria-hidden`) und Satz „Mit * markierte Felder sind Pflichtfelder.“, Profil und Admin mit `form-label required` (Stern per CSS) und Legende im Profil; Anmeldung, Registrierung und Passwortwechsel bestehen nur aus Pflichtfeldern (`required`). Captcha: Aufgabe gilt 2 Stunden (`CaptchaService::TTL`); nach Ablauf Meldung mit `role=alert`, neue Aufgabe, E-Mail und Benutzername bleiben erhalten (Passwörter bewusst nicht); Formular-Zeitstempel 24 Stunden (`FormSpamGuard::MAX_AGE`), damit über der Grenze von 20 Stunden aus WCAG 2.2.1. axe: nach den Korrekturen 0 Verstöße auf allen sieben Formularen vor und nach dem Absenden. Zoom 200 % und Fokus: Befunde TMP-AP14-5 bis 7. | Bildschirmleser (Ansage der Meldungen) nicht geprüft; Community-Formulare stehen in `TESTS/community-a11y`. |
| 14.4 Kontrast, Reflow | ja, mit Befunden | Befunde TMP-AP14-1 bis 3; Reflow bei 320 px auf Start, Anmeldung, Admin und zehn Mitgliederseiten gemessen. Nachtrag 10.12.2026: Breiten 320 bis 1024 px auf vier Mitglieder- und drei Admin-Seiten, Befund TMP-AP14-5 (Zoom 200 %); Admin-Übersicht bei 320 px 13 px breiter durch eine Datentabelle (INFO-3). | Textabstände, Dunkelmodus, Fokus bei den 11 `outline: none`-Regeln ist auf den zehn geprüften Seiten sichtbar (siehe 14.2). |
| 14.5 Sprache | ja (Teil) | Kein `<html>` ohne `lang`; geprüfte `<img>` mit `alt`. | Feste Texte im Code, Datums- und Zahlenformate. |

## Abweichungen

### TMP-AP14-1 · Farbkontrast von Hilfstexten und Abzeichen im Admin und Mitgliederbereich (MEDIUM, umgesetzt)

- **Fundstelle:** Hilfstexte in `#94a3b8`, `#9ca3af`, `#737373`, `#6b7280`, `#64748b` auf hellen Flächen (`CMS/assets/css/admin.css`, `admin-dashboard.css`, Tabler `.text-muted`) sowie helle Abzeichen `bg-*-lt` und Statusfarben von Tabler (`CMS/assets/tabler/css/tabler.min.css`, setzt die Farbe mit `!important`).
- **Messung:** axe-core, Regel `color-contrast`, 151 Stellen auf 25 Seiten (Soll 4,5:1). Häufigste Gruppen: Meta-Texte `span` `#6b7280` auf `#f1f0ee` (32, 4,24:1), Reiter `a.nav-link` `#737373` (26, 4,16:1), Abzeichen `bg-blue-lt` (15, 4,0:1), `bg-azure-lt` (12, 2,7:1), Formularhinweise `.form-hint` `#9ca3af` auf Weiß (9, 2,4:1), `bg-success-lt` (9, 2,4:1), `bg-warning-lt` (3, 1,8:1), `btn-outline-warning` (2,0:1). Die Design-Tokens `--color-text-secondary` und `--color-text-tertiary` waren nirgends definiert; alle 15 Stellen mit `var(--color-text-*, #…)` nutzten den hellen Rückfallwert.
- **Auswirkung:** Hilfstexte, Zähler, Reiter und Statusabzeichen sind für Menschen mit eingeschränktem Sehvermögen schwer lesbar (WCAG 1.4.3).
- **Korrektur:** `admin.css`: die beiden Tokens definiert (`#4b5563`, `#596373`; mindestens 5,3:1 auf der dunkelsten Fläche `#f1f0ee`), betroffene Klassen und inaktive Reiter in `#596373`; neue gemeinsame Datei `assets/css/a11y-contrast.css` (von Admin- und Mitglieder-Kopf geladen): `bg-*-lt` und `.text-success` dunkler, Umriss-Buttons im Ruhezustand; `admin-dashboard.css`: Abschnittsüberschrift auf das Token. Der Admin hat keinen Dunkelmodus; die Werte gelten für helle Flächen.
- **Regression:** `TESTS/functions/a11y-contrast.php` rechnet den WCAG-Kontrast der Token-Werte gegen alle gemessenen Flächen und der 55-%-Mischung gegen die Tönung (blue, azure, green, success, warning, danger, secondary, primary) und prüft, dass beide Kopfdateien das Stylesheet laden; drei Mutanten (Token auf `#94a3b8`, Kopf ohne Datei, Reflow-Wert zurück) schlagen fehl. Nachmessung im Browser: 0 Stellen auf 23 Seiten. **Status:** umgesetzt. **Konfidenz:** hoch (gemessen vorher und nachher).

### TMP-AP14-2 · Mitgliederseiten scrollen bei 320 px seitlich (LOW, umgesetzt)

- **Fundstelle:** `CMS/member/*.php` (`<div class="row g-4">` unmittelbar im Container), `CMS/assets/css/member-dashboard.css`.
- **Messung:** Bei 320 px Breite 324 px Seitenbreite auf 8 von 10 Mitgliederseiten (Übersicht, Profil, Nachrichten, Sicherheit, Benachrichtigungen, Datenschutz, Abo, Medien). Ursache: Das Gutter `g-4` (1,5 rem) lässt die Zeile 12 px über den Containerrand ragen, der Rand ist auf schmalen Schirmen 8 px breit.
- **Auswirkung:** Verstoß gegen WCAG 1.4.10 (Reflow), horizontales Scrollen auf Mobilgeräten.
- **Korrektur:** Unter 576 px nutzen oberste Zeilen mit `g-4` ein Gutter von 1 rem (gleich dem Containerrand). **Regression:** Quelltextvertrag in `TESTS/functions/a11y-contrast.php` (Mutante erkannt); Nachmessung: alle zehn Seiten 320 von 320 px. **Status:** umgesetzt.

### TMP-AP14-3 · Link auf der Kontaktseite mit 2,8:1 (LOW, umgesetzt)

- **Fundstelle:** `CMS/themes/cms-default/contact.php:69` (eingebettetes Stylesheet): `.contact-aside dd a{color:var(--accent)}`; der Akzent `#c0862a` hat auf `#f2f1ec` nur 2,77:1, die Theme-Variable `--accent-text` (`#8f5f15`) ist dafür vorgesehen.
- **Korrektur:** `--accent-text` und Unterstreichung wie bei den übrigen Textlinks des Themes. **Regression:** Prüfung in `TESTS/functions/a11y-contrast.php`; Nachmessung 0 Verstöße. **Status:** umgesetzt.

### TMP-AP14-4 · Dialoge ohne zugänglichen Namen (LOW, umgesetzt)

- **Fundstelle:** `CMS/admin/views/**` (32 Bootstrap-Dialoge `.modal`, 27 davon ohne `aria-label` und `aria-labelledby`, in 17 Dateien, z. B. `users/roles.php` 6, `media/library.php` 4), `CMS/assets/js/admin.js`.
- **Messung:** Beim Öffnen setzt Bootstrap `role="dialog"` und `aria-modal="true"`, aber keinen Namen; im Browser lieferten alle drei geprüften Dialoge `benannt=false`. Bildschirmleser sagen dann nur „Dialog“ (WCAG 4.1.2).
- **Korrektur:** `initModalAccessibleNames()` in `admin.js` setzt beim Ereignis `show.bs.modal` für Dialoge ohne eigenen Namen `aria-labelledby` auf den `.modal-title` (und vergibt dessen `id`, falls nötig); vorhandene Namen bleiben unberührt. Nachmessung: alle drei Dialoge `benannt=true`.
- **Regression:** `TESTS/functions/a11y-dialogs.php` (Quelltextvertrag auf die Funktion, den Aufruf beim Laden und darauf, dass jeder Dialog in `admin/views` einen Namen oder einen `.modal-title` hat); die Mutante ohne Aufruf schlägt fehl. **Status:** umgesetzt.

### TMP-AP14-5 · Mitgliederseiten scrollen bei Zoom 200 % seitlich (LOW, umgesetzt)

- **Fundstelle:** `CMS/assets/css/member-dashboard.css` (Regel aus TMP-AP14-2 nur unter 576 px).
- **Messung:** Seitenbreite gegen Fensterbreite in Schritten von 320 bis 1024 px: Übersicht, Profil, Sicherheit und Medien waren von 576 bis 991 px jeweils 4 px breiter als das Fenster (`.row.g-4`), also auch bei 640 px, der Breite eines 1280-px-Fensters mit Zoom 200 %. Ab 992 px steht die Sidebar fest, der Containerrand wird breiter.
- **Auswirkung:** Horizontale Bildlaufleiste bei vergrößerter Darstellung und auf Tablets; kein Inhalt geht verloren.
- **Korrektur:** Das Gutter von 1 rem für oberste Zeilen mit `g-4` gilt bis unter 992 px. Nachmessung: alle vier Seiten bei allen Breiten ohne Überstand.
- **Regression:** `TESTS/functions/a11y-contrast.php` (Quelltextvertrag auf die Grenze 991,98 px); mit der alten Grenze schlägt die Prüfung fehl. **Status:** umgesetzt. **Konfidenz:** hoch (gemessen).

### TMP-AP14-6 · Fokusrahmen der Formularfelder unter 3:1 (LOW, umgesetzt)

- **Fundstelle:** `CMS/assets/css/forms-public.css` (`.cms-form__input:focus` und Auswahlfelder: Umriss und Rahmen in `--cms-form-accent`, im Standard-Theme `--accent` #c0862a).
- **Messung:** Fokus per Tastatur auf allen fünf Feldern des Kontaktformulars: 2 px Umriss in #c0862a auf dem Seitengrund, 2,9:1 (auf #f2f1ec 2,8:1). Die Formulare der Anmeldeseiten (5,2:1), des Mitgliederbereichs (4,5:1 und besser) und des Admins lagen darüber.
- **Auswirkung:** Der Fokus ist für Menschen mit eingeschränktem Sehvermögen schwer zu finden (WCAG 1.4.11, Kontrast von Bedienelementen und Zuständen).
- **Korrektur:** Neue Variable `--cms-form-focus` aus `--accent-text` (Rückfall auf den Akzent) für Umriss und Rahmen im Fokus; im Standard-Theme #8f5f15 mit 5,1:1 auf dem Seitengrund und 4,9:1 auf #f2f1ec. Themes ohne `--accent-text` behalten ihren Akzent. Nachmessung: alle Felder über 3:1.
- **Regression:** `TESTS/functions/a11y-contrast.php` (Variable, Verwendung im Fokus und Kontrast von `--accent-text` auf vier Theme-Flächen); ohne Korrektur schlagen zwei Prüfungen fehl. **Status:** umgesetzt. **Konfidenz:** hoch (gemessen).

### TMP-AP14-7 · Sekundärtext auf getönten Flächen mit 4,4:1 (LOW, umgesetzt)

- **Fundstelle:** Tabler `alert-secondary` (Text in `--tblr-secondary` #737373) und `btn-outline-secondary`; gemessen in `CMS/admin/views/users/edit.php` (Paketwirkung, #f7f6f4) und `CMS/member/profile.php` (Button „Änderung verwerfen“ in einer Info-Fläche, #f0f9ff).
- **Messung:** axe `color-contrast` 4,39:1 bzw. 4,44:1 (Soll 4,5:1). Die Seiten gehörten nicht zu den 25 Seiten der ersten Messung.
- **Auswirkung:** Hinweistext knapp unter dem Mindestkontrast (WCAG 1.4.3).
- **Korrektur:** `CMS/assets/css/a11y-contrast.css`: `.alert-secondary` setzt `--tblr-alert-color` auf `--cms-a11y-muted` (#596373), `.btn-outline-secondary` nutzt diese Farbe im Ruhezustand; Hover, Fokus und aktiv bleiben wie bei Tabler. Nachmessung: 0 Treffer.
- **Regression:** `TESTS/functions/a11y-contrast.php` (beide Regeln und Kontrast der Farbe auf beiden Flächen); ohne Korrektur schlagen zwei Prüfungen fehl. **Status:** umgesetzt. **Konfidenz:** hoch (gemessen).

## Hinweise ohne Änderung

- **INFO-1:** Die Theme-Seiten (Start, Anmeldung, Registrierung, 404, Suche) hatten schon vorher keine Verstöße; der Core-Teil (Theme `cms-default`) erfüllt axe auf den gemessenen Seiten.
- **INFO-2:** Von den Statusfarben als reinem Text (Tabler `.text-*`) trat nur `.text-success` auf (SEO-Seite, 2,7:1) und wurde mit `.text-green` angepasst; `.text-warning`, `.text-azure` und andere sind auf den gemessenen Seiten nicht als Text auf Weiß vorgekommen, auf anderen Seiten können sie es.

- **INFO-3:** Die Admin-Übersicht ist bei 320 px 13 px breiter als das Fenster, verursacht von einer Datentabelle (`table-vcenter`). Datentabellen sind von WCAG 1.4.10 ausgenommen; keine Änderung.

## Testlauf und Übergabe

Browserlauf mit Playwright 1.x und axe-core 4.10.2 gegen PHP-Entwicklungsserver und MariaDB 10.11; `php TESTS/run-all.php` grün.

Nachtrag 10.12.2026: Chromium über Playwright, axe-core 4.10.2, PHP 8.3 (eingebauter Server) und eigene MariaDB 10.11; `functions` 1091 bestanden, Gegenprobe ohne die drei CSS-Korrekturen: 5 Prüfungen rot.

**Offen:** Bildschirmleser, weitere Seiten mit Inhalt, Kontrast des Fokusrahmens außerhalb der Formulare.
