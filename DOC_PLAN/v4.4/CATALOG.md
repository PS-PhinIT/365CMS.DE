# 365CMS 4.4: Kandidatenkatalog

> **Stand:** 2026-12-29 | **Ziel:** 4.4.0 | **Status:** Planung

## V44-01 – Custom Fields und eigene Inhaltstypen

**Priorität:** MUST · **Marktlücke:** Craft, Drupal und WordPress/ACF ·
**Lokale Basis:** `post_meta_json`, `page_meta_json`, Editor.js Block Registry,
`ContentTypeRegistry`.

### Mindestumfang

1. `CustomFieldGroup` und `CustomFieldDefinition` für Datentyp, Label, Regeln,
   Pflichtstatus, Sichtbarkeit und Ausgabeverhalten.
2. Felder an bestehende Typen binden: Beiträge, Seiten, Downloads,
   Knowledgebase-Einträge und später Hub-Sites.
3. Versioniertes `custom_fields_json` an betroffenen Bestandszeilen; Format wird
   ausschließlich über einen `CustomFieldValueBag` gelesen/geschrieben.
4. Eigene Typen mit Definition, Editor, Route, Archiv/Einzelansicht,
   Berechtigungen, Workflow, Revision, Trash, Suche und Content Exchange.
5. Feldwerte in Revisionen und Exchange-Paketen; nur `searchable`/`indexable`
   Felder fließen in den Suchindex.
6. Theme-Helfer liefert typisierte, escapte Werte; Templates erhalten keine
   unvalidierten PHP-/HTML-Definitionen.

### Datenoberfläche

- Definitionen: `custom_field_groups`, `custom_fields`, `content_types`;
- Werte bestehender Typen: je Typ ein validiertes JSON-Feld, z. B.
  `posts.custom_fields_json`;
- Einträge eigener Typen: `content_entries` mit normalisierten Pflichtspalten und
  validiertem `fields_json`.

Das ist keine zweite Tabelle je Inhaltstyp und kein Schema-Baukasten, der
beliebige SQL-Definitionen zulässt.

### Erfolgskriterien

- Ein Feld kann ohne Core-Release angelegt, sortiert, deaktiviert und exportiert
  werden.
- Ein eigener Typ kann über Admin, API, Theme, Suche, Trash, Revision und ZIP-
  Import/Export vollständig verarbeitet werden.
- Unbekannte Typen/Versionen führen zu protokolliertem Fallback, nicht zu PHP-Code
  oder kaputten Listen.
- Ein bestehender Beitrag bleibt ohne Migrationsfehler und mit leerem Werte-Bag
  lesbar.

## V44-02 – Normalisiertes N-Sprachen-Modell

**Priorität:** MUST · **Lokale Basis:** `title_en`/`content_en`,
`PostsModule::copyGermanToEnglish()` und `PagesModule::copyGermanToEnglish()`
(DE→EN-Kopie; der nie geladene `ContentLanguageCopyService` wurde in 4.3.6
entfernt, REFS-12), `TranslationStatusService`, `EditorJsTranslationPipeline`.

### Zielmodell

`content_translations` enthält je logisch identischem Inhalt und Locale:

| Spalte | Zweck |
|---|---|
| `entity_type` | Registry-Schlüssel, z. B. `post`, `page`, `download` |
| `entity_id` | ID der Inhaltseinheit |
| `locale` | BCP-47-artige, auf kanonische CMS-Locale begrenzte Kennung |
| `slug` | Sprach-Slug, uniqueness je Typ/Site/Locale |
| `title`, `content_json`, `excerpt` | sprachlicher Inhalt |
| `status` und Zeitfelder | Sprachstatus, Veröffentlichung, Freigabe und Ablauf |
| `meta_json` | nur durch registrierte SEO-/Feldadapter interpretierte Werte |
| `source_locale`, `source_version` | Übersetzungsherkunft und Veraltet-Erkennung |

### Migration

1. Schema als dual-read/dual-write vorbereiten.
2. DE-Primärwerte und vorhandene `_en`-Werte idempotent in
   `content_translations` kopieren.
3. Resolver liefern zunächst Altspalten als Fallback; neue Locale lesen aus der
   Übersetzungstabelle.
4. Dienste für Routing, Suche, Sitemap, API, Exchange, Revisions,
   Medienreferenzen, SEO und Translation Status auf den Resolver umstellen.
5. Erst nach einer vollständigen Release-Wartezeit werden `_en`-Schreibpfade
   entfernt. 4.4 löscht die Altspalten nicht pauschal.

### Erfolgskriterien

- mindestens DE, EN und zwei weitere Locale im selben Release testbar;
- DE/EN-URLs, APIs und Exporte bleiben rückwärtskompatibel;
- Fallback ist je Typ explizit, deterministisch und im UI sichtbar;
- KI-Pipeline überschreibt keine unveränderte Sprachfassung und erzeugt den
  richtigen `source_version`-Status;
- Slug-Kollisionen, unvollständige Übersetzungen und `hreflang` sind testbar.

## V44-03 – Live-Splitscreen-Vorschau

**Priorität:** SHOULD · **Lokale Basis:** `/admin/post-editor-api`,
`EditorJsRenderer`, `ContentNormalizer`, `HtmlSanitizer`, `PurifierService`,
`/preview/<token>`.

### Vertrag

- neuer, authentifizierter POST-Handler, z. B.
  `action=live_preview`, im bestehenden `post-editor-api.php`;
- nur aktuelle Editor.js-JSON-Struktur und erlaubte Metafelder;
- 300–600 ms Debounce im Browser, Abbruch älterer Requests;
- Körper-, Block-, Medien- und Zeitlimits wie beim normalen Speichern;
- Rendering nur im Preview-Modus; keine Speicherung, Hooks für "saved" oder
  externe Seiteneffekte;
- Ausgabe in einer isolierten Vorschauansicht, nicht als beliebiges HTML-Fragment
  in den Editor einfügen.

### Iframe/CSP

Empfohlener Frame-Vertrag:

```html
<iframe sandbox="allow-same-origin"
        referrerpolicy="no-referrer"
        title="Live-Vorschau"></iframe>
```

Nicht erlaubt: `allow-scripts`, `allow-forms`, `allow-popups`,
`allow-top-navigation`, Inline-Eventhandler oder ein von Nutzerinhalt bestimmtes
`srcdoc`. Preview-JS/CSS wird nur aus versionierten Core-/Theme-Assets geladen.
Trusted Types werden zum Schreiben des DOM-Fragments genutzt.

### Erfolgskriterien

- Editoränderung erscheint neben dem Bearbeitungsfenster ohne Vollseitenwechsel;
- Vorschau weicht vom gespeicherten Renderer nicht ab;
- fehlgeschlagene Teilvorschau erhält eine textliche Fehlermeldung und zerstört
  den Editorzustand nicht;
- keine POST-Nebenwirkung außerhalb der Preview, keine dauerhafte Revision,
  kein externer Request aus Nutzerinhalt;
- Tastatur, Fokus, hoher Zoom, schmaler Bildschirm und fehlender JS-Pfad sind
  definiert.

## V44-04 – Managed Public API

**Priorität:** MUST · **Lokale Basis:** `ApiRouter`, `JwtService`, Bearer-Auth,
Capability-Prüfung, Rate-Limits.

### Lieferumfang

1. Admin-Verwaltung für maschinenlesbare Integrationen: Name, Beschreibung,
   Scope, Ablaufdatum, Status, letzter Zugriff.
2. API-Schlüssel werden nur einmal angezeigt und danach mit Salt und einem starken
   Passwort-Hash/KDF
   gespeichert; ein nichtgeheimer Präfixteil dient dem Lookup.
3. Client-Credentials-Endpunkt tauscht `client_id`/`client_secret` gegen einen
   kurzlebigen JWT; direkter API-Key wird optional nur für einfache,
   read-only Integrationen angeboten.
4. Scopes folgen vorhandenen Capabilities, ohne Admin-Login zu simulieren.
   Beispiele: `content:read`, `media:read`, `search:read`, `posts:write`,
   `api:token:rotate`.
5. Read-Only-REST für Inhalte, Taxonomien, Medienmetadaten, Suche, Locale,
   Sitemapdaten und Status ist der 4.4-MVP.
6. Schreibscopes können administrativ vergeben werden, werden aber nur auf
   ausdrücklich freigegebenen Endpunkten mit Idempotency-Key wirksam.
7. `/api/v1/openapi.json` wird serverseitig aus derselben Route-/Schema-Registry
   erzeugt; kein unversionierter Swagger-Upload.
8. GraphQL bleibt ein optionaler Anschluss hinter `ContentTypeRegistry`;
   ohne belastbaren Bedarf ist es ausdrücklich **nicht** Teil des 4.4-MVP.

### Erfolgskriterien

- ein Schlüssel sieht nur erlaubte Inhalte und Locale;
- Ablauf, Widerruf, Rotation, Rate-Limit und IP-/Client-Missbrauch sind testbar;
- kein Secret erscheint im Audit, Fehlertext, Export, Query-String oder Trace;
- bestehende Browser-Session → JWT-Nutzung funktioniert unverändert;
- OpenAPI beschreibt Auth, Scopes, Fehler, Pagination und Rate-Limit-Header.

## V44-05 – Zeitzone der Website global anwenden

**Priorität:** SHOULD · **Quelle:** Audit 4.3.6, CORE-09 (Entscheidung F8-4) ·
**Lokale Basis:** Option `timezone` (Einstellungen → Lokalisierung, seit 4.3.6
als „Zeitzone für Redaktionskalender und Community“ beschriftet),
`date_default_timezone_set()` in `CMS/config/app.php`,
`Database::syncSessionTimeZone()`, `EditorialCalendarService`,
`Community\Support\I18n`.

Bis 4.3.6 wirkt die Option nur im Redaktionskalender und in den Datumsangaben der
Community; PHP und Datenbanksitzung rechnen in der Serverzeitzone aus
`config/app.php`. Eine abweichende Wahl zeigt im Kalender daher andere Uhrzeiten
als im Editor.

### Lieferumfang

1. Option im Bootstrap vor dem ersten `date()` anwenden:
   `date_default_timezone_set()` mit der gespeicherten, gegen
   `DateTimeZone::listIdentifiers()` geprüften Zone, danach
   `Database::syncSessionTimeZone()` für die Datenbanksitzung.
2. Migration: gespeicherte Zeitpunkte (Veröffentlichungsplanung, Ablauf,
   Cron-Termine) bleiben als Zeitpunkte gleich; geprüft wird, welche Spalten
   Ortszeit und welche UTC enthalten.
3. Upgrade-Hinweis: Mit einer anderen Zone als der Serverzeitzone verschiebt sich
   die Anzeige geplanter Zeiten.
4. Feldbeschriftung und Hilfetext wieder auf „Zeitzone“ zurückführen;
   Kalender und Community lesen die globale Zone statt der Option selbst.

### Erfolgskriterien

- Editor, Kalender, Theme-Datumsausgaben, Feeds und Datenbanksitzung zeigen
  dieselbe Uhrzeit für denselben Termin;
- ein geplanter Beitrag erscheint nach dem Upgrade zum selben Zeitpunkt wie
  vorher;
- ungültige gespeicherte Zonen fallen auf die Serverzeitzone zurück und werden
  protokolliert.

## Ergänzungen vom 29.12.2026

Grundlage ist eine Prüfung des Stands 4.3.9 durch Ausführen vorhandener Suiten, HTTP-Tests an Wegwerf-Installationen und
Lesen des Codes. Die Testumgebung hatte PHP 8.3; Teile, die `Dom\HTMLDocument` brauchen, sind unter 8.4 nachzuprüfen.

## V44-06 – Fehler aus der Bestandsprüfung

**Priorität:** MUST, zuerst. Jeder Punkt bekommt einen Test, der ohne die Korrektur fehlschlägt.

| Nr. | Bereich | Fehler | Stelle |
|---|---|---|---|
| 1 | Tabellen | **Datenverlust:** Ändert der Server einen Spaltennamen (Kürzung, HTML, doppelte Namen), sucht er die Zellen unter dem neuen Namen und speichert die Spalte leer | `admin/modules/tables/TablesModule.php`, `normalizeRows()` |
| 2 | Performance | Öffentliche Minifizierung macht `calc(100% + 4px)` und Nachfahren-Selektoren ungültig, JavaScript kann brechen (Schalter ist ab Werk aus). Verfahren des `AdminAssetMinifier` übernehmen | `AssetOptimizerService` |
| 3 | Performance | `perf_lazy_loading` wirkt nur im Block-Editor-Inhalt, nicht im Theme; `/blog` lädt auch das erste Bild verzögert | `themes/cms-default/functions.php` |
| 4 | Sprachen | Englische Seiten zeigen gepflegte deutsche Metadaten; ein manueller Canonical gilt für beide Sprachen; hreflang und Sitemap urteilen verschieden | `seo_meta`, `SeoHeadRenderer` |
| 5 | Formulare | Anfrage über `post_max_size`: leeres Formular ohne Meldung. Datei über dem PHP-Limit: Meldung nennt die falsche Grenze | `FormValidator::maxKb()`, `ThemeRouter` |
| 6 | Formulare | Gelöschte Eingänge bleiben in `cms_mail_queue`; unbekannte Platzhalter stehen wörtlich in der Mail | `FormMailer`, `MailQueueService` |
| 7 | Backups | Eine reine Datenbanksicherung entwarnt `backup.stale`, auch wenn die Vollsicherung alt ist | `getBackupOverview()` |
| 8 | Tabellen | „Zeilen pro Seite“ unter 20 wirkt nicht; Sortieren ordnet deutsche Zahlen und Daten falsch; Stile wirken nur in Hub-Sites | `SiteTableTableRenderer`, `site-tables.js` |
| 9 | SEO | Broken-Link-Bericht meldet gültige Seiten (`/kontakt`, `/feed`) und übersieht Entwürfe, englische Inhalte und `/uploads/` | `SeoBrokenLinkService`, wird mit V44-15 ersetzt |
| 10 | Editoren | Der „Standard-Editor“ wirkt nicht auf Beiträge und Seiten, der Hinweistext behauptet das | `admin/posts.php`, `admin/pages.php` |
| 11 | SEO | Eine neue Seite oder ein neuer Beitrag unter einer früher umbenannten Adresse ist nicht erreichbar, die automatische Weiterleitung geht vor. Für eigene Inhaltstypen in W2 behoben (`RedirectService::releaseAutomaticRules()`) | `PagesModule`, `PostsModule` |
| 12 | Freigabe | Ohne Freigaberecht lässt sich ein geplanter eigener Beitrag ändern und vorziehen; ebenso kehrt ein von der Verwaltung gelöschter Beitrag aus dem Papierkorb sofort öffentlich zurück. Für eigene Inhaltstypen in W2 behoben; bei Seiten und Beiträgen zuerst nachstellen | `ContentWorkflow::resolveSaveStatus()`, `AbstractContentTrashProvider` |
| 13 | Medien | `featured_image_temp_path` verschiebt eine gerade hochgeladene Datei eines anderen Kontos, wenn der Dateiname bekannt ist | `ContentMediaPlacementService` |

Punkt 8 ändert das Aussehen bestehender Tabellen. Nach D44-19 gilt er nur für Tabellen mit Vorlage.

## V44-07 – Zeitgesteuerte Backups

**Bestand:** Sicherung per Admin und Konsole, Prüfung, Wiederherstellung, Verschlüsselung und S3 funktionieren. Ein Zeitplan
fehlt; der Tageslauf holt nur S3-Kopien nach. Eine lokale Aufbewahrung gibt es nicht.

1. `BackupScheduleService`: getrennte Pläne für Datenbank und Vollsicherung (aus, täglich, wöchentlich, monatlich) mit
   Uhrzeit und Tag; verpasste Läufe einmal nachholen; Anschluss an `cms_cron_hourly` und Befehl `backup:run-due`.
2. Lokale Aufbewahrung nach Anzahl und Alter, nur für geplante Sicherungen; die letzte gute bleibt immer.
3. Karte „Zeitplan“ in den Backup-Einstellungen mit letztem und nächstem Lauf.
4. Alarmgrenze aus dem Intervall ableiten, je Art prüfen, „geplant, aber nie gelaufen“ melden; wöchentlich automatisch prüfen.

**Risiko:** Große `uploads/` können im Web-Cron abbrechen; Vollsicherungen per Konsole empfehlen. `config/` ist nicht enthalten.

## V44-08 – Performance

| Wunsch | Bestand | Umfang 4.4.0 |
|---|---|---|
| CSS/JS minimieren | teilweise, fehlerhaft | nach V44-06 auch Core-CSS einbeziehen; Dateien nicht zusammenfassen |
| Kritisches CSS | fehlt | `CriticalCssService`, siehe unten |
| JavaScript verzögern | `defer` vorhanden, kein Schalter | je Skript freigeben, Start bei Interaktion oder nach Zeitlimit; Einwilligung geht vor |
| Embeds deaktivieren | Zwei-Klick vorhanden, kein Schalter | „Zwei-Klick“ oder „nur Link“, global und je Anbieter, gemeinsam mit V44-14 |
| Google Fonts | lokal mit Preload, je Familie eine CSS-Datei | `@font-face` zusammen im Kopf ausgeben, Schnitte und Zeichensätze wählbar |
| Lazy-Loading | Bilder und Embeds ja | Schalter überall wirksam, Videos mit `preload="none"` |
| Datenbank bereinigen | manuell vorhanden | Revisionen und abgelaufenen Cache in die tägliche Aufbewahrung (ab Werk aus) |

**Kritisches CSS:** Je Vorlage (Start, Beitrag, Seite, Archiv, Hub, eigener Typ) die Regeln behalten, deren Selektor im
gerenderten Dokument vorkommt; unbekannte Selektoren immer behalten. Erzeugung im Admin oder per Cron, nie im
Besucheraufruf, ohne Browser und ohne fremden Dienst. Ausgabe als `<style nonce>`, das volle CSS lädt an derselben Stelle nach.
Ein Prototyp senkte die Startseite von 94 KB auf 25 KB CSS (4 KB gzip) und den ersten Bildaufbau in einer gedrosselten,
lokalen Messung von rund 1,1 s auf 0,1 bis 0,2 s; auf echten Websites ist der Gewinn kleiner. Ab Werk aus, mit Ausnahmeliste
für Klassen, die erst JavaScript setzt; fremde Themes nur nach Freigabe.

**Gate:** Screenshots mit und ohne kritisches CSS sind im Endzustand gleich, keine CSP-Verstöße, Layout-Verschiebung nicht
schlechter als vorher.

## V44-09 – Über 30 Feldtypen

**Bestand (W1):** elf Typen. Einfache Werte und Textlisten passen in das Format v1; verschachtelte Werte nicht.

| Stufe | Inhalt | Typen |
|---|---|---|
| 1 | Bereich, Radio, Schaltergruppe, Farbe, Uhrzeit, Datum mit Uhrzeit, Datei, Galerie, Einbettung, Symbol, Telefon, Hinweis, Reiter, Akkordeon; Medienauswahl, Standardwert, Platzhalter, Vor-/Nachsatz, Breite | 25 |
| 2 | Inhalt, Seitenlink, Verknüpfung, Taxonomie, Benutzer, Formular, Tabelle; bedingte Anzeige; Orte nach Kategorie, Vorlage und Rolle | 32 |
| 3 | Link, Karte, Gruppe, Wiederholung, flexible Inhalte, Klon; Options-Seiten (Format v2) | 38 |

4.4.0 liefert die Stufen 1 und 2 und damit über 30 Typen. Stufe 3 hängt an D44-14. `custom_fields` bekommt dafür schon in v30
`settings_json` und `parent_id`, solange das Schema nicht veröffentlicht ist. Kein Passwortfeld: Der Wert stünde lesbar in
Revisionen und Exporten. Benutzerfelder geben nie E-Mail-Adressen aus, Verweise auf nicht öffentliche Inhalte nichts.

## V44-10 – Kontaktformulare

**Bestand:** Baukasten mit 15 Feldtypen, Platzhaltern, Pflichtfeldern, Prüfregeln, Uploads, Löschfristen, Spamschutz und
Bestätigungsmail funktioniert. Es gibt nur die Vorlagen „leer“ und „Kontakt“.

1. Vorlagen: Kontakt, Dienstleistung/Angebot, Rückruf/Termin, Sicherheitsmeldung, Auskunft/Löschung nach DSGVO,
   Widerruf/Kündigung, Bewerbung, Support, Feedback; DE/EN mit Mailtexten und Löschfrist, neue Formulare starten inaktiv.
2. Eigener Benachrichtigungstext je Formular, HTML-Fassung, Empfänger nach Auswahlfeld, Warnung bei unbekannten Platzhaltern.
3. Bedingte Anzeige mit demselben Regelformat wie V44-09, zuerst serverseitig geprüft.
4. Schutzstufe „niedrig“ mit Datei-Feld nur mit Ratenlimit.
5. Eigene Suite `forms`.
6. Widerrufs- und Kündigungsfunktion (D50-02): ohne Anmeldung erreichbar, zwei Schritte mit eindeutiger Beschriftung, sofortige
   Eingangsbestätigung mit Datum und Uhrzeit, Vorgang an Bestellung oder Paket geknüpft. Für Betreiber, die an Verbraucher
   verkaufen; abschaltbar.

**Hinweis:** Rechtliche Vorlagen sind keine Rechtsberatung; das steht im Admin an der Vorlage.

## V44-11 – Sprachen: SEO, Menüs, Übersetzungsdienste

Baut auf V44-02 auf und gehört zu W3. Neue Sprachfelder landen in `content_translations`, nicht in weiteren `*_en`-Spalten.

1. Titel, Beschreibung, Social-Daten und Canonical je Sprache; hreflang und Sitemap mit derselben Bedingung; `og:locale`.
2. Menüeinträge mit Text und Ziel je Sprache (heute einsprachig), interne Ziele automatisch auf den Slug der Sprache.
3. Namen und Beschreibungen von Kategorien und Schlagwörtern, Kurztext der Seiten, Hub-Sites, eigene Inhaltstypen.
4. `TranslationProviderInterface` mit DeepL und Google Translate, getrennt vom KI-Anbieter; Schlüssel verschlüsselt, Weitergabe
   an Dritte ab Werk aus, Kostenlimit. Die Schnittstellen sind vor der Umsetzung in der Anbieterdokumentation zu prüfen.
5. „Übersetzen“ einzeln und als Stapel unter *Übersetzungen*; Ergebnis ist ein Entwurf, den ein Mensch prüft.

## V44-12 – Acht Tabellenvorlagen

**Bedingung:** Bestehende Tabellen behalten ihr Layout. `settings_json.layout_template` ist leer = „Bisheriges Layout“ und läuft
durch den unveränderten Code; ein Test vergleicht das HTML byteweise mit 4.3.9, auch nach Öffnen und Speichern.

| Vorlage | Startspalten | Darstellung |
|---|---|---|
| Produkte und Modelle | Bild, Modell, Artikelnummer, Merkmale, Preis | mobil Karten, Suche, Sortierung |
| Leistungen und Preise | Leistung, Beschreibung, Einheit, Preis | Preis rechts |
| Verzeichnisse und Einträge | Name, Kategorie, Ort, Kontakt, Link | mobil Karten, Suche, Seiten |
| Zeit- und Stundenpläne | Zeit, Montag bis Freitag | erste Spalte fest, keine Sortierung |
| Teilnehmer und Mitglieder | Name, Rolle, Organisation, Status | kompakt, Suche, Export ab Werk aus |
| Inventar und Sammlungen | Nummer, Bezeichnung, Standort, Menge, Zustand | dicht, Suche, Sortierung, Seiten |
| Vergleiche | Merkmal, Variante A bis C | erste Spalte fest, ja/nein als Zeichen mit Text |
| Forschung und Statistik | Kennzahl, Zeitraum, Wert, Einheit, Quelle | Zahlen rechts, Quellenzeile |

Dazu Spaltentypen (Zahl, Preis, Datum, Bild, Link, ja/nein) für Tabellen mit Vorlage und ein CSV-Import über `CsvExchange`.

## V44-13 – Editor-Namen

Unter *Einstellungen → Beiträge & Sites* heißen die Editoren „Block Editor (EditorJS)“ und „Classic Editor (SunEditor)“, mit
Sprachschlüsseln DE/EN. Gespeicherte Werte (`editorjs`, `suneditor`) bleiben. Der Hinweistext nennt, wo die Wahl wirkt (D44-17).

## V44-14 – Video im Block Editor

**Bestand:** YouTube, Vimeo und Google Maps als Zwei-Klick-Platzhalter ohne Verbindung vor dem Klick. Playlists, `/live`,
Startzeiten wie `1m30s`, Hochformat und nicht gelistete Vimeo-Videos fehlen, andere Plattformen werden zum Link.

1. Ein Anbieterkatalog als einzige Quelle für Erkennung, Ausgabe, `frame-src`, Browser-Prüfung und Cookie-Manager.
2. Block „Video“ mit Adresse, Startzeit, Format (16:9, 9:16, 1:1), Titel und Vorschaubild; alte `embed`-Blöcke bleiben lesbar.
3. Anbieter: YouTube (auch Shorts, Playlists, Live), Vimeo, Dailymotion, Twitch, Wistia, Loom, TikTok, Facebook; PeerTube und
   Microsoft Stream/SharePoint über vom Admin eingetragene Hosts.
4. Eigene Videodateien aus der Mediathek mit Vorschaubild und Untertiteln.
5. „Embeds deaktivieren“ (V44-08) macht aus fremden Videos einen Link; gespeicherte Inhalte und eigene Videos bleiben.

## V44-15 – Broken Link Checker

Eigene Seite *SEO → Broken Link Checker* statt des Berichts unter *Technisches SEO*.

1. Quellen: Beiträge, Seiten, Hub-Sites, Tabellen, Menüs, Knowledgebase, Vorlagen, eigene Inhaltstypen, je Sprache.
2. Intern über Router und Datenbank, ohne HTTP an die eigene Website; Dateien unter `/uploads/` im Dateisystem.
3. Extern abschaltbar und ab Werk aus: kleine Häppchen per Cron, eine Anfrage je Host mit Abstand, HEAD vor GET, Zeitlimits,
   vorhandener SSRF-Schutz für jeden Sprung einer Weiterleitung.
4. Defekt erst nach drei Fehlschlägen über mindestens 24 Stunden; 401, 403 und 429 heißen „nicht prüfbar“.
5. Aktionen: bearbeiten, ersetzen mit Vorschau und Revision, Weiterleitung anlegen, ignorieren, neu prüfen.

## 4.4-Nichtziele

- GraphQL als Parallel-API, solange REST/OpenAPI den Use Case erfüllt;
- benutzerdefinierte PHP-Typen oder SQL-Felder aus der Admin-Oberfläche;
- ein visueller Seiten-Baukasten (geplant für [5.0](../v5.0/BAUKASTEN.md));
- neue Zahlungs-, Mitglieder- oder Community-Domänen;
- Umzug der Community- oder Download-Inhalte in die neue Übersetzungstabelle ohne
  eigene Provider-Migration und Abnahme.
