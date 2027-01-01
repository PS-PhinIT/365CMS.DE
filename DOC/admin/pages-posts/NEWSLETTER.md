# 365CMS: Admin: Newsletter

> **Stand:** 2027-01-01 | **Version:** 4.5.3 | **Status:** Stable

## English (summary)

The newsletter (formerly the plugin cms-newsletter) is part of the core since 4.0.0: *Forms → Newsletter* (`/admin/newsletter`, capability `manage_newsletter`). Subscribers sign up on `/newsletter` (also `/en/newsletter`) with double opt-in; confirming and unsubscribing require a POST so that link scanners cannot trigger them. Campaigns are sent in batches by cron (mail queue run and hourly), every mail has a footer with web and unsubscribe links and the RFC 8058 headers `List-Unsubscribe` / `List-Unsubscribe-Post`. GDPR export/deletion, a member-area section with a dashboard widget (subscribe, confirm resend, change topic/language, unsubscribe; consent history in the audit log) and a retention rule for unconfirmed signups are included. Data of the former plugin stays in its tables and is upgraded automatically. Since 4.5.1 *Campaign from posts* builds a draft from published posts (last 24/72 hours, last week, by category or tag, monthly review, since the last campaign, most read, updated, selected, custom period); nothing is sent without your action. Also since 4.5.1 five layouts (clear, magazine, compact, letter, contrast) cover signup page, web version and emails: *Settings → Appearance*; a campaign can use its own. Themes and plugins add layouts with the filter `cms_newsletter_layouts`.

## Deutsch

### Bereiche

| Bereich | Adresse | Inhalt |
|---|---|---|
| Übersicht | `/admin/newsletter` | Aktive und unbestätigte Abonnenten, Neuanmeldungen (30 Tage), versendete Ausgaben, letzte Kampagnen, Themen mit Abonnentenzahl, neueste Anmeldungen; Warnung ohne gültige Absenderadresse |
| Abonnenten | `?section=subscribers` | Suche, Filter Status/Thema, 50 je Seite, Sammelaktionen (aktivieren, abmelden, endgültig löschen), CSV-Export (`?export=csv`, mit Schutz vor Formel-Injection über `CsvExchange::sanitizeCell()`), Import, DSGVO-Auskünfte |
| Abonnent | `?section=subscriber[&id=…]` | E-Mail, Name, Status, Thema, Sprache; Einwilligungsnachweis (verknüpftes Benutzerkonto mit Link, Quelle, Zeitpunkte, Einwilligungstext), Einwilligungsverlauf aus dem Audit-Log, erhaltene Ausgaben, Bestätigungsmail erneut senden |
| Kampagnen | `?section=campaigns[&status=…]` | Liste mit Status, Zielgruppe, Fortschritt |
| Kampagne | `?section=campaign[&id=…]` | Name, Vorlage, Betreff, Vorschautext, Inhalt (HTML und Nur-Text), Thema, Sprache, Archiv; Vorschau, Testversand, Jetzt senden, Planen, Stoppen, Fehlgeschlagene erneut senden, Kopieren, Löschen |
| Kampagne aus Beiträgen | `?section=digest&template=…` | Auswahl, gefundene Beiträge, Name und Betreff; legt einen Entwurf an (seit 4.5.1) |
| Vorlagen | `?section=templates`, `?section=template[&id=…]` | Name, Betreff, Inhalt; eine Kampagne ohne eigenen Inhalt nutzt den Inhalt ihrer Vorlage |
| Einstellungen | `?section=settings&tab=general\|content\|appearance\|delivery` | siehe unten |

### Status

- **Abonnenten:** Unbestätigt (`pending`), Aktiv, Abgemeldet, Unzustellbar (`bounced`).
- **Kampagnen:** Entwurf, Geplant, Wird versendet, Versendet, Gestoppt. Laufende und versendete Ausgaben sind gesperrt; nur die Sichtbarkeit im Archiv lässt sich noch ändern.

### Versand

„Jetzt senden“ legt für jeden passenden aktiven Abonnenten (Thema, Sprache) eine Versandzeile an und verschickt sofort den ersten Block. Den Rest übernimmt der Cron: bei jedem Lauf der Mail-Warteschlange und stündlich höchstens „Mails je Durchlauf“ (Standard 50). Ist die Mail-Warteschlange aktiv, landen die Mails dort und werden zusätzlich von ihr gedrosselt. Geplante Kampagnen startet derselbe Lauf zum eingestellten Zeitpunkt. Wer sich während des Versands abmeldet, erhält keine Mail mehr. Seit 4.4.6 gilt das auch für Mails, die schon in der Mail-Warteschlange stehen: Abmelden, Löschen des Abonnenten und Stoppen der Kampagne verwerfen sie dort; die Versandzeile gilt als übersprungen. Mails, die vor dem Update auf 4.4.6 eingereiht wurden, erkennt nur das Abmelden und Löschen, nicht das Stoppen. Die Kampagnenseite lädt sich während des Versands alle 20 Sekunden neu, solange nichts bearbeitet wird.

Jede Mail enthält:
- Personalisierung über Platzhalter: `{{first_name}}` (ohne Vorname „zusammen“/„there“), `{{last_name}}`, `{{email}}`, `{{site_name}}`, `{{site_url}}`, `{{date}}`, `{{unsubscribe_url}}`, `{{web_url}}`.
- Fußzeile mit der Einstellung „Fußzeile der Mails“ (z. B. Anbieterkennzeichnung) sowie den Links „Im Browser ansehen“ und „Abmelden“.
- Die Kopfzeilen `List-Unsubscribe` (Link und `mailto:`) und `List-Unsubscribe-Post: List-Unsubscribe=One-Click` (RFC 8058), die z. B. Gmail und Yahoo für Massenversender verlangen.

Inhalte bereinigt der Core-Purifier (Profil `default`): keine Skripte, keine Inline-Stile. Die Gestaltung übernimmt das Mail-Layout des Cores.

Seit 4.5.1 lassen sich in den Listen mehrere Kampagnen stoppen oder löschen und mehrere Vorlagen löschen ([Mehrfachauswahl](../BULK-ACTIONS.md)).

### Kampagne aus Beiträgen

Seit 4.5.1 steht auf der Kampagnenliste und bei „Neue Kampagne“ die Auswahl „Kampagne aus Beiträgen“. Eine Vorlage erscheint nur, wenn es Daten für sie gibt.

| Vorlage | Beiträge |
|---|---|
| Beiträge der letzten 24 Stunden, 72 Stunden, Woche | seit dem Erscheinen gerechnet; 24 und 72 Stunden sind echte Stunden, auch über die Zeitumstellung, die Woche endet zur selben Uhrzeit |
| Beiträge aus Kategorien, mit Schlagwörtern | nur die gewählten, Unterkategorien auf Wunsch; Zeitraum 24 Stunden bis 30 Tage, letzter Monat oder eigener |
| Rückblick auf den letzten Monat | ganzer letzter Kalendermonat: Zahl der Beiträge, Zahl je Kategorie, meistgelesener Beitrag, darunter alle Beiträge nach Kategorie |
| Neu seit der letzten Kampagne | nach dem Start der letzten Kampagne an dieselben Empfänger (gleiches Thema und gleiche Sprache oder alle). War das eine Kampagne über die letzten 24 oder 72 Stunden, die Woche oder „seit der letzten“, zählt der Stand ihrer Beitragsliste: Was zwischen Anlegen und Versand erschien, fehlt so in keiner Ausgabe |
| Meistgelesene Beiträge | Beiträge der letzten 30 Tage nach Aufrufen. Gezählt sind alle Aufrufe seit dem Erscheinen, nicht nur die im Zeitraum |
| Aktualisierte Beiträge | im Zeitraum überarbeitet, aber früher erschienen (öffentliches Aktualisierungsdatum) |
| Einzelne Beiträge | suchen und ankreuzen |
| Eigener Zeitraum | von Tag bis Tag, beide eingeschlossen |
| Ankündigung ohne Beiträge | Anrede, Platz für Text, Gruß |

So gehst du vor:

1. Vorlage wählen und Auswahl anpassen: Zeitraum, Kategorien, Schlagwörter, Sprache, Reihenfolge, Höchstzahl (bis 200), Auszug oder nur Titel, Bilder, Gruppierung, Thema.
2. „Beiträge anzeigen“ zeigt, was gefunden wurde. Was nicht in die Mail soll, wählst du ab.
3. Name, Betreff und Vorschautext prüfen und „Entwurf anlegen“. Danach ist es eine normale Kampagne; gesendet wird erst mit „Jetzt senden“ oder „Planen“.

Aufgenommen wird nur, was ein Besucher ohne Anmeldung sieht: veröffentlicht, Zeitpunkt erreicht, nicht abgelaufen, nicht im Papierkorb. Arbeitsfassungen zählen nicht. Bei Englisch stehen nur Beiträge mit englischer Fassung in der Liste; auf Wunsch kommen die übrigen in der vorhandenen Fassung dazu. Passen mehr Beiträge als die Höchstzahl, nennt die Mail die Zahl der übrigen mit Link zum Blog.

**Beitragsliste beim Versand aktualisieren:** Mit diesem Schalter bestimmt erst der Start (auch der geplante) die Beiträge und friert sie ein; Mail, Webansicht und Archiv zeigen dieselbe Liste. Gibt es keine Beiträge, geht nichts hinaus: Die Kampagne wird wieder ein Entwurf und zeigt den Grund, der Cron versucht es nicht erneut. Ersetzt wird nur der Teil zwischen `{{posts_start}}` und `{{posts_end}}`, dein Text davor und danach bleibt. `{{posts_count}}` und `{{posts_period}}` stehen für Anzahl und Zeitraum, auch in Betreff und Vorschautext. Fehlen die Markierungen, schaltet das Speichern den Schalter mit einem Hinweis aus. „Beiträge jetzt neu laden“ auf der Kampagnenseite ersetzt die Liste sofort.

**Zurückgezogene Beiträge:** Ohne den Schalter steht die Liste seit dem Anlegen fest. Der Start prüft sie noch einmal. Ist ein Beitrag daraus gelöscht, zurückgezogen oder abgelaufen, geht nichts hinaus; die Kampagne bleibt oder wird ein Entwurf und nennt die Titel. Nimm den Beitrag aus Inhalt und Vorschautext oder klicke „Beiträge jetzt neu laden“; ein nicht geänderter Vorschautext wechselt dabei mit. Was nach dem Start zurückgezogen wird, steht weiter in Mail, Webansicht und Archiv: Stoppe die Kampagne oder nimm die Ausgabe aus dem Archiv.

Bilder liegen als JPEG mit höchstens 560 Pixeln Breite unter `uploads/newsletter/`, weil ältere Mailprogramme WebP und AVIF nicht zeigen. Der Alternativtext kommt aus der Mediathek, sonst gilt der Titel. Die Kopien bleiben liegen, damit versendete Mails ihre Bilder behalten.

Nicht möglich: eine wiederkehrende Kampagne (kopiere die letzte und plane sie neu; die Kopie behält Auswahl und Schalter) und das Ändern von Kategorien oder Zeitraum einer angelegten Kampagne (lege eine neue an).

### Öffentliche Seiten

| Adresse | Zweck |
|---|---|
| `/newsletter` | Anmeldung (Name optional, Themenauswahl optional, Einwilligung Pflicht, Link zur Datenschutzerklärung aus *Einstellungen → Formulare*) und Archiv versendeter, als öffentlich markierter Ausgaben |
| `POST /newsletter/subscribe` | Anmeldung: CSRF-Token, Honeypot, max. 6 Versuche je Stunde und IP (IPv6 je /64; `NewsletterFrontendController::RATE_MAX`/`RATE_WINDOW`, gezählt in `cms_login_attempts`, Aktion `newsletter_subscribe`). Die Rückmeldung ist für neue, bestehende und abgemeldete Adressen gleich; eine erneute Bestätigungsmail geht höchstens alle 10 Minuten hinaus. Seit 4.3.6 gelten beide Grenzen auch bei gleichzeitigen Anfragen: Die Anmeldung belegt ihren Platz vor dem Zählen, und der Versand beansprucht die Bestätigungsmail vorher mit einer einzigen Schreibanweisung (`NewsletterRepository::claimConfirmationSend()`); scheitert der Versand, wird der Anspruch zurückgenommen. Wer sich abgemeldet hat (oder die Anmeldung zurückgezogen hat) und sich erneut anmeldet, bekommt sofort eine neue Bestätigungsmail mit neuem Link, auch wenn die letzte Mail keine 10 Minuten alt ist; die Sperre beginnt mit dieser Mail neu. Der Wechsel zu „unbestätigt“ gelingt dabei nur einer von mehreren gleichzeitigen Anmeldungen, sodass genau eine Mail mit dem gültigen Link hinausgeht. Vorher lag der Zähler im Datei-Cache (lesen, erhöhen, schreiben) und parallele Anmeldungen derselben Adresse lösten mehrere Mails aus |
| `/newsletter/confirm/<token>` | Seite mit Knopf „Anmeldung bestätigen“, erst der POST bestätigt |
| `/newsletter/unsubscribe/<token>` | Seite mit Knopf „Abmelden“; der POST meldet ab: auch als One-Click-Abmeldung des Postfachanbieters (Antwort `200 Unsubscribed`) |
| `/newsletter/issue/<id>` | Webversion: öffentlich bei Archiv-Ausgaben, sonst nur mit Empfänger-Token (`?t=…`, `noindex`); mit Token seit 4.4.6 auch während des Versands und nach einem Stopp. Das Kampagnen-HTML wird auch bei der Ausgabe bereinigt, nicht nur beim Speichern (seit 4.2.4) |

Alle Seiten gibt es auch unter `/en/…`. Vorlagen `views/newsletter/{page,action,issue}.php`, im Theme überschreibbar unter `themes/<theme>/newsletter/<vorlage>.php`. Optionaler Menüpunkt in der Hauptnavigation (Einstellungen → Inhalte).

Bestätigen und Abmelden passieren bewusst erst per POST: Mailfilter wie Microsoft Safe Links rufen Links vorab auf und hätten sonst Anmeldungen bestätigt bzw. Abonnenten abgemeldet. Die Pfade unter `/newsletter/` sind vom globalen CSRF-Schutz öffentlicher POSTs ausgenommen; die Anmeldung prüft ihr eigenes Token, Bestätigen und Abmelden sind über das geheime Empfänger-Token geschützt.

### Einstellungen

| Tab | Inhalt |
|---|---|
| Allgemein | Absendername, Absender- und Antwortadresse (leer = Adresse der Website), Double-Opt-In, Felder für Vor-/Nachname, Themenauswahl (gilt auch im Mitgliederbereich), Newsletter-Widget im Mitglieder-Dashboard (`member_widget_enabled`, Standard an), Frist für unbestätigte Anmeldungen, Themen (je Zeile `schlüssel\|Name\|Name Englisch`) und Standard-Thema. Das Standard-Thema ist eines der angelegten Themen; fehlt es, gilt das erste. Steht bei Abonnenten der Name statt des Schlüssels, ordnet das Speichern sie dem Thema zu |
| Inhalte | Titel, Beschreibung, Einleitung, Einwilligungstext und Hinweis unter dem Formular (DE/EN), Archiv auf der Anmeldeseite, Menüpunkt mit Text DE/EN |
| Aussehen | Seit 4.5.1: Layout für Seiten und Mails mit verkleinerten Vorschauen, Akzentfarbe (leer = Farbe des Themes) |
| Versand | Mails je Durchlauf, Fußzeile der Mails DE/EN; Prüfung der Absenderdomain auf SPF, DMARC und BIMI (DKIM: Hinweis, braucht den Selektor des Mailanbieters) |

### Aussehen

Seit 4.5.1. Ein Layout gilt für Anmeldeseite mit Archiv, Bestätigen und Abmelden, Webversion und Mails.

| Layout | Schlüssel | Seite | Mail |
|---|---|---|---|
| Klar (Standard) | `klar` | eine ruhige Spalte, Archiv mit Datum im Rand | ohne Kasten, Name und Datum in einer Zeile |
| Magazin | `magazin` | neueste Ausgabe groß neben der Anmeldung, Archiv als Bildkarten, Serifen in Überschriften | Titelkopf zwischen Linien |
| Kompakt | `kompakt` | Formular in einer Zeile, Archiv als dichte Liste | kleine Schrift, wenig Abstand |
| Brief | `brief` | schmales Blatt, Serifen, Felder als Schreiblinien | Briefbogen mit Name am Ende |
| Kontrast | `kontrast` | dunkler Kopf über die ganze Breite, großer Titel, Datum als Zahl | dunkler Kopf und Fuß, Streifen in der Akzentfarbe |

- **Farben:** Grund, Text, Linien und Schriften der Seiten kommen aus den CSS-Variablen des Themes (`--ink`, `--surface`, `--rule`, `--font-sans` …, sonst `--color-text`, `--color-surface` …). Fehlen sie, gilt eine neutrale Reihe für hell und dunkel, je nach `color-scheme` der Seite. Mails übernehmen die Farben aus dem Customizer.
- **Akzentfarbe:** Für Links und Knöpfe rechnet der Core Abstufungen aus, die mindestens 4,5:1 erreichen. Hebt sich die Knopffläche nicht mit 3:1 vom Grund ab (Weiß, Gelb), bekommt sie einen dunkleren Rand. Der Reiter zeigt, welche Farben gelten. Ungültige Werte lehnt das Speichern ab.
- **Lange Betreffzeilen:** Ab 81 Zeichen stehen Titel in Webversion und Mail kleiner, lange Wörter werden getrennt oder umbrochen.
- **Bild im Magazin:** das erste Bild einer Ausgabe, ohne Bild das Datum.
- **Mails:** Tabellenaufbau mit Stilen an den Elementen, höchstens 640 Pixel, dunkle Reihe für Apple Mail und Outlook-Apps. Das Logo der Website erscheint als PNG, JPEG oder GIF, sonst der Name der Website. Inhalte können die Klassen `nl-button`, `nl-lead`, `nl-meta` und `nl-post` nutzen.
- **Größe:** Die Kampagnenseite nennt die Größe der Mail und warnt ab 102 KB. Gmail schneidet dort ab, der Abmeldelink fehlt dann.
- **Layout je Kampagne:** Karte „Aussehen der Mail“ auf der Kampagnenseite, bis zum Versand änderbar.
- **Versendete Ausgaben:** Beim Versandstart hält der Core Layout und Akzentfarbe in der Kampagne fest (`layout`, `accent`). Mails, Webversion und Archiv ändern sich danach nicht mehr. Ausgaben von vor 4.5.1 stehen auf „Klar“.
- **Eigene Vorlagen des Themes:** Sie gehen weiter vor, der Reiter weist darauf hin. Neu stehen in `$newsletter` die Schlüssel `layout`, `structure` und `class`; mit `class` an der Wurzel übernimmt eine eigene Vorlage das Layout.
- **Formular einbetten:** `NewsletterFrontendController::form($locale, 'block', $zurück)` bringt Stylesheet, Farben und Meldungen mit und passt sich schmalen Spalten an.

Eigenes Layout:

```php
\CMS\Hooks::addFilter('cms_newsletter_layouts', static function (array $layouts): array {
    $layouts['hausfarben'] = [
        'label' => 'Hausfarben',
        'description' => 'Wie Klar, mit eigener Schrift.',
        'structure' => 'klar',
        'css' => '/themes/mein-theme/newsletter.css',
        'mail' => ['width' => 600, 'font' => 'Verdana, sans-serif'],
    ];

    return $layouts;
});
```

`structure` ist eines der fünf Grundgerüste. `css` nimmt nur Pfade dieser Website. In `mail` gelten `width` (320 bis 640), `font`, `heading_font` und die Farben `ground`, `surface`, `tint`, `ink`, `muted`, `rule`, `link`, `fill`, `on_fill`, `band`, `band_accent` als Hex-Werte; ihren Kontrast prüft der Core nicht. Fehlt ein gewähltes Layout später, gilt „Klar“.

### Import und Export

- **Import:** CSV-Datei oder eingefügter Text. Mit Kopfzeile ordnet der Import die Spalten über ihren Namen zu, die Reihenfolge ist beliebig und unbekannte Spalten werden ignoriert: `email` (auch `E-Mail`), `first_name` (`Vorname`), `last_name` (`Nachname`), `status`, `segment` (`segment_slug`, `Thema`, `topic`) und `language` (`locale`, `lang`, `Sprache`). Eine Kopfzeile erkennt der Import an einer Zelle mit dem Namen der E-Mail-Spalte. Ohne Kopfzeile gilt je Zeile `E-Mail;Vorname;Nachname;Thema` (Trennzeichen `;` oder `,`, max. 5 MB und höchstens 20.000 Zeilen ohne Kopfzeile). Zeichensatz UTF-8 (mit oder ohne BOM), UTF-16 mit BOM oder Windows-1252 (Excel „CSV (Trennzeichen-getrennt)“); Umlaute in Namen bleiben erhalten. Eine Excel-Zeile `sep=;` am Anfang wird übersprungen. Größere Dateien werden mit Meldung abgewiesen und müssen aufgeteilt werden (bis 4.3.3 wurden sie ohne Hinweis gekürzt). Vorhandene Adressen bleiben unverändert; ein erneuter Import derselben Datei legt nichts doppelt an. Status wahlweise „Unbestätigt. Bestätigungsmail senden“ oder „Aktiv (Einwilligung liegt vor)“; das Vorliegen der Einwilligung muss bestätigt werden. Seit 4.3.6 gilt: Steht in der Datei der Status `unsubscribed`, `bounced` oder `pending`, bleibt er erhalten (abgemeldete und unzustellbare Adressen werden nie reaktiviert und erhalten keine Mail); nur Zeilen mit `active` oder ohne Status bekommen den im Formular gewählten Status. Thema (nur ein unter *Einstellungen* angelegtes, sonst das Formular-Thema) und Sprache (`de`/`en`) werden je Zeile übernommen. Damit lässt sich der eigene Export unverändert wieder einlesen; vorher las der Import die Statusspalte des Exports als Thema (unbekannt, also Standardthema); Status, Thema und Sprache der Datei gingen verloren. Seit 4.4.6 speichert der Import in Blöcken zu 500 Zeilen, damit auch 20.000 Adressen in einem Aufruf durchlaufen; bricht er ab, sind vollständige Blöcke gespeichert, und ein erneuter Import überspringt sie.
- **Export:** CSV (UTF-8 mit BOM, Trennzeichen `;`, Kopfzeile `email;first_name;last_name;status;segment;language;source;…`, Spaltenliste `NewsletterModule::EXPORT_COLUMNS`) mit E-Mail, Name, Status, Thema, Sprache, Quelle, den Zeitpunkten von Anmeldung, Einwilligung, Bestätigung und Abmeldung sowie der Spalte `user_id` (verknüpftes Benutzerkonto, leer ohne Konto).

### Datenschutz

- **Einwilligungsnachweis:** Zeitpunkt, Quelle und Wortlaut des Einwilligungstextes je Abonnent; IP-Adressen werden in der Abonnententabelle nicht gespeichert.
- **Einwilligungsverlauf:** Die Abonnententabelle hält nur die letzte Einwilligung. Jede Anmeldung, Änderung und Abmeldung im Mitgliederbereich sowie jede Bestätigung und Abmeldung über die Links der Mails landet zusätzlich im Audit-Log (Tabelle `audit_log`, angezeigt in der Abonnenten-Detailansicht unter „Einwilligungsverlauf“): Kategorie `newsletter`, Aktionen `newsletter.subscribe`, `newsletter.confirm`, `newsletter.unsubscribe`, `newsletter.preferences`, `newsletter.resend`, Entität `newsletter_subscriber` mit ID, Metadaten Quelle (`member`, `public`, `block` …), Status, Sprache, Thema, Einwilligungstext und -zeitpunkt (ohne E-Mail-Adresse; das Audit-Log selbst speichert wie bei allen Einträgen Konto, IP und User-Agent). Keine eigene Tabelle, keine Schemaänderung.
- **Token:** Das Empfänger-Token (`optin_token`) wird beim Bestätigen neu erzeugt. Bis dahin steckt es nur in Bestätigungsmails; Ausgaben gehen erst an aktive Abonnenten und enthalten schon das neue Token, ihre Abmelde- und Weblinks bleiben gültig. Ein zweiter Klick auf den Link einer Bestätigungsmail zeigt danach „Link ungültig oder abgelaufen“.
- **DSGVO-Auskunft:** Beim Abschließen einer Auskunftsanfrage (*Einstellungen → Auskunft & Löschen*) entsteht eine JSON-Datei (Abonnement, Einwilligung, erhaltene Ausgaben) in `private/newsletter/privacy-exports/`; Download unter Newsletter → Abonnenten, automatische Löschung nach 30 Tagen.
- **DSGVO-Löschung:** Löschanfragen entfernen das Abonnement samt Versandzeilen.
- **Selbstauskunft:** Der Datenexport im Mitgliederbereich enthält das Abonnement (Filter `cms_member_export_data`).
- **Löschfrist:** Regel „Newsletter: unbestätigte Anmeldungen“ (`newsletter.pending`) unter *Einstellungen → Löschfristen*; Frist = Einstellung „Unbestätigte Anmeldungen löschen nach“ (Standard 14 Tage).

### Mitgliederbereich

Mitglieder verwalten das Abonnement ihrer Konto-Adresse direkt im **Dashboard-Widget** (`/member/dashboard#newsletter`) oder auf der Unterseite `/member/plugin/newsletter`. Beide nutzen dieselbe Vorlage und denselben Service (`NewsletterMemberService`).

| Status | Anzeige und Aktionen |
|---|---|
| kein Abo | Kurztext (Einleitung aus *Inhalte*), Konto-Adresse schreibgeschützt („Ändern im Profil“), Thema und Sprache (falls wählbar), Pflicht-Checkbox mit dem Einwilligungstext, „Newsletter abonnieren“ |
| Konto-Adresse unbestätigt | wie oben mit Hinweis: Anmeldung immer per Double-Opt-In; mit dem Konto verknüpft wird das Abo erst, wenn die Adresse über „Passwort vergessen“ bestätigt ist |
| unbestätigt (`pending`) | „Bestätigung ausstehend seit …“, „Bestätigungsmail erneut senden“ (höchstens alle 10 Minuten, sonst gesperrt mit Hinweis), „Anmeldung zurückziehen“ |
| aktiv | „bestätigt seit …“, Thema/Sprache ändern, „Abmelden“ mit Rückfrage |
| abgemeldet / unzustellbar | Status und „Wieder anmelden“ (erneut mit Einwilligung; bei unzustellbarer Adresse immer per Double-Opt-In) |

Regeln:
- Zuordnung über `user_id`, sonst nur über die **bestätigte** Konto-Adresse (`EmailVerificationService::matchableEmail()`); `user_id` wird nur bei bestätigter Adresse gesetzt. Für unbestätigte Konto-Adressen gilt dieselbe Meldung, egal ob die Adresse schon eingetragen ist.
- Double-Opt-In laut Einstellung, bei unbestätigter Konto-Adresse oder unzustellbarer Adresse immer.
- Ohne Haken bei der Einwilligung keine Anmeldung; gespeichert wird der Einwilligungstext in der Sprache der Oberfläche. Vor- und Nachname kommen aus dem Profil (`user_meta`).
- Themenauswahl nur mit „Themenauswahl anzeigen“ und mindestens zwei Themen; Sprachen: Deutsch plus die aktiven Inhaltssprachen, die der Newsletter versendet (Englisch).
- Höchstens 10 Aktionen je Stunde und Konto; jede Aktion landet im Audit-Log (siehe *Datenschutz*).
- Formulare posten an `/member/plugin/newsletter` mit dem Core-Token der Registry (ein Token je Seitenaufruf). Die Verarbeitung läuft vor jeder Ausgabe, die Rückmeldung kommt als Meldung (`role="status"` bzw. `role="alert"`) und die Seite wird per 303 neu geladen (Post/Redirect/Get): `return_to=dashboard` springt zu `/member/dashboard#newsletter`, sonst zur Unterseite.
- Einstellung „Newsletter-Widget im Mitglieder-Dashboard“ (*Allgemein*, Standard an): aus = nur die Kachel mit Link zur Unterseite. Den ganzen Bereich blendet die Sichtbarkeitsoption des Mitgliederbereichs aus (`member_dashboard_plugin_cms-newsletter`).
- Vorlage `views/member/widgets/newsletter.php`, im Theme überschreibbar als `themes/<theme>/member/widgets/newsletter.php`; Variablen: `$status`, `$csrfField`, `$actionUrl`, `$segments`, `$locales`, `$consentText`, `$notice`, `$returnTo` (Beschreibung im Kopf der Vorlage). Stylesheet `assets/css/member-newsletter.css` (nur Dashboard und Unterseite).

### Hooks

| Hook | Typ | Argumente |
|---|---|---|
| `cms_newsletter_subscribed` | Action | `int $subscriberId`: Abonnent wurde aktiv |
| `cms_newsletter_unsubscribed` | Action | `int $subscriberId` |
| `cms_newsletter_subscriber_deleted` | Action | `int $subscriberId` |
| `cms_newsletter_campaign_started` | Action | `int $campaignId` |
| `cms_newsletter_campaign_sent` | Action | `int $campaignId` |
| `cms_newsletter_digest_posts` | Filter | `array $posts`, `array $config`: Beiträge einer Kampagne aus Beiträgen |
| `cms_newsletter_digest_html` | Filter | `string $html`, `array $posts`, `array $config`: HTML der Beitragsliste |
| `cms_newsletter_layouts` | Filter | `array $layouts`: Layouts ergänzen oder entfernen (siehe *Aussehen*) |
| `cms_member_export_data` | Filter | `array $export`, `int $userId`, `string $email`: Selbstauskunft ergänzen |

### Übernahme aus dem Plugin

Die Tabellen `newsletter_*` des Plugins werden weiterverwendet. `NewsletterPluginMigrator` ergänzt neue Spalten und Schlüssel, setzt den Plugin-Status „ready“ auf Entwurf, trägt Einwilligungs- und Abmeldezeitpunkte nach und legt fehlende Standardwerte an; Platzhalter-Absender `…@example.com` werden geleert. Einstellungen bleiben erhalten; ein zweiter Lauf ändert nichts. Alte Adressen `/admin/plugins/newsletter-dashboard/…` leiten auf die passenden Bereiche um.

Im Plugin fehlten der Versand selbst (Kampagnen ließen sich nur als „gesendet“ markieren), die Bestätigungsmail und die Route zum Bestätigen, unbestätigte Abonnenten konnten nie aktiv werden. Ein GET auf den Abmeldelink meldete sofort ab.

### Rechte

`manage_newsletter` (Rollen-Gruppe „Newsletter“).
