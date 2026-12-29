# 365CMS – Release-Pakete 4.4.0

Stand 29.12.2026, Datenbankschema `v30`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.0. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update von 4.3.11

1. Backup anlegen und `php cli.php check` als Benutzer des Webservers ausführen.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen (Schema `v30`).
4. *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen.

Vor dem Update beachten:

- Läuft der Cron als root, ihn vor dem Update in die Crontab des Webserver-Benutzers umziehen (`crontab -u www-data -e`). `php cli.php check` meldet einen Lauf als root in der Zeile `cron_user`.
- Sollen Menülinks auf englischen Seiten weiter zu einer anderen Seite führen, im *Menü-Editor* unter *Weitere Sprachen* die gewünschte URL eintragen.
- *Einstellungen → Zeitzone* prüfen: Steht dort eine andere Zone als in `config/app.php`, zeigen Editor und Website ab dem Update die Uhrzeiten dieser Zone. Geplante Beiträge erscheinen zum selben Moment wie zuvor.
- `published_at` und `post_tag_rel.sort_at` werden von `TIMESTAMP` auf `DATETIME` umgestellt. Bei Tabellen über 5.000 Zeilen übernimmt das *Updates → Datenbank*; vorher eine Sicherung anlegen.
- Schema v30: Tabellen `custom_field_groups`, `custom_fields`, `content_types`, `content_entries`, `content_entry_revisions`, `content_translations`, `content_translation_revisions`, `link_targets`, `link_usages`, `content_edit_locks`, `api_clients` und `api_client_usage`, Spalte `custom_fields_json` an Beiträgen, Seiten, ihren Revisionen, Downloads und Einträgen der Wissensdatenbank.
- Untertitel: Sind die Einstellungen der Mediathek schon einmal gespeichert worden, dort den Dateityp `vtt` erlauben.
- Haben englische Seiten eigene Suchtitel nötig, diese nach dem Update unter *Übersetzungen → SEO* eintragen; bisher erschienen dort die deutschen Angaben.

Beim Update von 4.3.10 oder älter gelten zusätzlich die Hinweise zu den übersprungenen Versionen im Changelog.

## Hinzugefügt
- *Bausteine → Eigene Felder*: Feldgruppen mit 32 Feldtypen für Beiträge und Seiten, Pflichtfelder, Hilfetexte, Sichtbarkeit, Suche und Export je Feld. Dabei sind Galerie, Datei, Einbettung, Farbe, Symbol, Schieberegler, Reiter, Akkordeon und Verweise auf Inhalte, Kategorien, Benutzer, Formulare und Tabellen. Werte bleiben bei Speichern, Autosave, Revision, Papierkorb, Wiederherstellen, Export und Import erhalten.
- *Eigene Felder*: Standardwert, Platzhalter, Vor- und Nachsatz und Breite je Feld, Anzeige unter Bedingungen, Gruppen nur für bestimmte Kategorien, Vorlagen oder Rollen. Bilder und Dateien kommen aus der Mediathek.
- *Bausteine → Inhaltstypen*: eigene Sammlungen neben Beiträgen und Seiten mit Menüpunkt, zwei Rechten je Typ, Übersicht und Einzelansicht (DE/EN), Freigabe mit Vorschau-Link, Fassungen, Papierkorb, Suche, Sitemap, eigenen Feldern sowie Export und Import. Themes überschreiben die Ausgabe mit `content-types/<schlüssel>/archive.php` und `single.php`.
- *Formulare*: neue Vorlagen für Angebot, Rückruf und Termin, Support, Feedback, Bewerbung, Sicherheitslücke, Auskunft und Löschung (DSGVO), Widerruf und Kündigung, mit Texten in Deutsch und Englisch und eigener Löschfrist. Neue Formulare starten inaktiv.
- **Widerrufs- und Kündigungsfunktion:** Ist eines der beiden Formulare aktiv, steht auf jeder Seite „Vertrag widerrufen“ oder „Verträge hier kündigen“, ohne Anmeldung. Der Eingang wird sofort mit Vorgangsnummer, Datum und Uhrzeit bestätigt und der Bestellung zugeordnet; Bestellung und Abo ändert nur der Admin. Die Vorlagen sind keine Rechtsberatung, die Texte bitte anwaltlich prüfen lassen.
- *Formulare*: bedingte Anzeige je Feld, eigener Benachrichtigungstext, Mails als HTML, Empfänger nach Auswahlfeld, Warnung bei unbekannten Platzhaltern; neue Platzhalter `{case_number}` und `{received_at}`, Hook `cms_form_case_received`.
- *Backup-Einstellungen → Zeitplan*: Sicherungen der Datenbank und Vollsicherungen laufen täglich, wöchentlich oder monatlich von selbst. Jede wird geprüft, einmal pro Woche folgt eine Probe-Wiederherstellung. Alte geplante Sicherungen werden nach Anzahl und Alter entfernt, von Hand erstellte nie. Ab Werk aus.
- *Performance → Einstellungen → Ladeverhalten*: kritisches CSS je Theme und Vorlage. Die benötigten Regeln stehen im Seitenkopf, die vollen Stylesheets laden danach. Erzeugt wird stündlich oder auf Knopfdruck, nie im Aufruf eines Besuchers. Ab Werk aus, andere Themes als `cms-default` brauchen eine Freigabe.
- *Ladeverhalten*: einzelne Skripte erst bei der ersten Eingabe oder nach einer Wartezeit laden. Einwilligungen gehen vor.
- *Ladeverhalten*: Einbettungen von YouTube, Vimeo und Google Maps nur als Link ausgeben, für alle oder je Anbieter.
- *Ladeverhalten*: verlinkte Seiten vorab laden, nur für Besucher ohne Anmeldung. Konto, Bestellung, Downloads, Suche, An- und Abmelden sind ausgenommen. Ab Werk aus; Filter `cms_prefetch_blocked_segments`.
- *Font Manager*: Schriftschnitte und Zeichensätze der lokalen Schriften wählbar.
- *Datenbank-Wartung → Regelmäßig bereinigen*: alte Revisionen und abgelaufene Cache-Dateien täglich löschen. Ab Werk aus.
- Konsole `backup:run-due` für fällige Sicherungen ohne Zeitlimit des Webservers.
- Alarme `backup.stale:<typ>` (geplante Sicherung fehlt, auch wenn noch nie eine lief) und `backup.verify_failed`; Hook `cms_backup_verified`.
- Hooks `cms_after_content_entry_save`, `content_entry_deleted`, `cms_prepare_content_entry_save_payload`, `cms_content_type_saved`, `cms_content_type_deleted` und `cms_register_workflow_types`.
- Theme-Helfer `cms_custom_field()`, `cms_custom_field_html()`, `cms_custom_fields()` und `cms_custom_fields_html()`, Filter `cms_custom_fields_html`; `cms-default` gibt Gruppen mit automatischer Ausgabe unter dem Inhalt aus.
- Export/Import: neuer Typ „Eigene Felder (Definitionen)“.
- *Übersetzungen → Inhaltssprachen*: weitere Sprachen neben Deutsch und Englisch, mit eigenen Adressen (`/fr/…`), Sitemap, Suche, Feed und hreflang. Fehlt eine Fassung, antwortet die Adresse mit 404 oder leitet zur deutschen weiter, einstellbar für Beiträge und Seiten.
- *Übersetzungen*: Editor für die weiteren Sprachen mit Entwurf, Veröffentlichung, früheren Versionen und dem deutschen Text zum Vergleich.
- SEO-Angaben je Sprache: Meta-Titel, Beschreibung, Canonical und Vorschau für soziale Netzwerke, auch für Englisch; `og:locale` auf jeder Seite.
- Export und Import nehmen die Sprachfassungen von Beiträgen, Seiten und Einträgen mit. Hook `cms_after_translation_save`.
- *Übersetzungen*: Kategorien, Schlagwörter und Hub-Sites in weiteren Sprachen, bei Begriffen mit eigenem Slug und auch auf Englisch. Export und Import der Begriffe nehmen die Übersetzungen mit.
- *Übersetzungen*: Die Übersicht zeigt auch Einträge eigener Inhaltstypen.
- *SEO → Sitemap & robots.txt*: Schalter je KI-Crawler (Training, KI-Suche, Abruf auf Wunsch eines Nutzers) und eine `llms.txt` mit Links zu öffentlichen Inhalten. Ab Werk ist nichts gesperrt und die `llms.txt` aus.
- *Tabellen*: acht Vorlagen (Produkte, Leistungen, Verzeichnis, Stundenplan, Teilnehmer, Inventar, Vergleich, Statistik) mit Spaltentypen für Zahl, Preis, Datum, Bild, Link und Ja/Nein. Zahlen und Daten sortieren richtig, „Zeilen pro Seite“ gilt auch unter 20, und die Stile wirken auf allen Seiten. Tabellen ohne Vorlage behalten ihr Aussehen.
- *Tabellen*: CSV-Datei in den Editor laden, wahlweise ersetzend oder anhängend.
- Block *Video* im Block Editor: YouTube mit Shorts, Playlists und Live, Vimeo auch nicht gelistet, Dailymotion, Twitch, Wistia, Loom, TikTok und Facebook, mit Startzeit, Format und eigenem Vorschaubild. PeerTube und Microsoft Stream für Server, die unter *Performance → Einstellungen → Ladeverhalten* eingetragen sind. Vor dem Klick gibt es keine Verbindung zum Anbieter, auch nicht im Editor.
- Block *Video*: eigene Dateien mit Vorschaubild und Untertiteln (WebVTT).
- *SEO → Broken Link Checker* statt des Berichts unter *Technisches SEO*: prüft Links in Beiträgen, Seiten, Einträgen, Vorlagen, Tabellen, Hub-Sites, Menüs, Glossar, Downloads, Startseite und Weiterleitungen, in allen Sprachen. Findet auch Links auf Entwürfe, fehlende Sprachfassungen und gelöschte Dateien.
- *Broken Link Checker*: Link in allen Beiträgen, Seiten, Einträgen und Vorlagen auf einmal ersetzen, mit Vorschau und Revision, oder eine Weiterleitung anlegen.
- *Broken Link Checker*: fremde Adressen prüfen, ab Werk aus. Als defekt gelten sie erst nach drei Fehlschlägen in mindestens 24 Stunden. Filter `cms_link_is_reachable` für Plugins.
- *Übersetzungen → Übersetzungsdienst*: DeepL oder Google Translate, mit verschlüsseltem API-Schlüssel und Zeichenlimit je Monat. Ab Werk aus. Übersetzt einzelne oder bis zu zehn fehlende Fassungen als Entwurf und füllt leere Felder von Kategorien, Schlagwörtern und Hub-Sites als Vorschlag. Weitere Dienste über den Filter `cms_translation_providers`.
- *Menü-Editor*: Text und URL je Sprache. Filter `cms_menu_localized_target` für Plugins, `ThemeManager::getLocalizedMenu()` für Themes.
- **Gleichzeitiges Bearbeiten:** Beiträge und Seiten zeigen im Editor und in der Liste, wer sie gerade bearbeitet. Hat jemand inzwischen gespeichert, wird nichts überschrieben: Der Editor zeigt die Unterschiede, die eigene Fassung bleibt dort stehen. Wer sie trotzdem speichert, findet die ersetzte in den Revisionen.
- **Live-Vorschau:** Beiträge und Seiten zeigen den ungespeicherten Text auf Wunsch neben dem Editor, mit den Vorlagen des aktiven Themes und in der Breite von Smartphone oder Desktop. Die Vorschau speichert nichts; Skripte und Inhalte fremder Websites sind dort aus.
- **Verwaltete API:** *Einstellungen → API-Integrationen* gibt anderen Systemen lesenden Zugriff auf veröffentlichte Inhalte, Kategorien, Schlagwörter, Medienangaben, Suche und Sitemap-Adressen, ohne Konto. Je Integration Scopes, Inhaltstypen, Sprachen, IP-Adressen, Limit und Ablaufdatum. Anmeldung mit Client-ID und Geheimnis gegen kurzlebige Tokens oder mit festem Schlüssel. Ab Werk aus.
- `/api/v1/openapi.json` beschreibt alle Endpunkte der verwalteten API. Neues Recht `api.manage`, Hooks `cms_api_client_rejected` und `cms_api_client_changed`.
- **Downloads und Wissensdatenbank mehrsprachig:** Fassungen auf Englisch und in weiteren Sprachen unter *Übersetzungen*, mit eigenen Adressen, hreflang und SEO-Angaben. Automatische Glossar-Links führen zur Fassung der Seite. Ohne Fassung steht dort weiter der deutsche Text.
- *Eigene Felder* auch für Downloads und die Wissensdatenbank, mit Ausgabe auf der Einzelseite. Export und Import der Wissensdatenbank nehmen Felder und Sprachfassungen mit.
- Neue Testsuiten `backup-schedule`, `custom-fields`, `content-entries`, `page-loading`, `schema-v30`, `translations`, `translation-texts`, `translation-service`, `site-timezone`, `ai-crawlers`, `video`, `link-checker`, `edit-lock`, `live-preview`, `public-api` und `feature-translations`.

## Geändert
- Aufrufe von Vorschau-Links zählen nicht mehr in der Statistik.
- Die Backup-Historie behält die neuesten 200 Einträge.
- Lokale Schriften stehen in einem Block im Seitenkopf statt in je einer CSS-Datei pro Familie.
- „CSS minifizieren“ gilt auch für die Stylesheets des Core.
- *Formulare*: Auf der Spam-Stufe „Niedrig“ gilt bei Formularen mit Datei-Feld der Grenzwert für Absendungen.
- Videos laden erst beim Abspielen (`preload="none"`), ohne Vorschaubild nur ihre Maße.
- Englische Seiten bilden Titel und Beschreibung aus dem englischen Text, solange unter *Übersetzungen → SEO* nichts eingetragen ist. Die deutschen SEO-Angaben gelten dort nicht mehr.
- *Einstellungen → Zeitzone* gilt für die ganze Website, also auch für Planung, Editor, Theme, Feeds und Datenbank. Alle Zeitzonen sind wählbar. Beim Wechsel rechnet das CMS gespeicherte Zeiten um, Termine behalten ihren Zeitpunkt.
- *Einstellungen → Datumsformat* wirkt auch im Theme. Ab Werk bleibt es bei der ausgeschriebenen Form.
- Interne Menülinks führen auf englischen Seiten zur englischen Fassung, wenn es sie gibt. Bisher führten gespeicherte Menüs immer zur deutschen Seite.
- *Einstellungen → Beiträge & Sites* nennt die Editoren „Block Editor (EditorJS)“ und „Classic Editor (SunEditor)“.
- Im Block Editor wird eine eingefügte Adresse von YouTube oder Vimeo ein Video-Block statt eines Embed-Blocks. Vorhandene Embed-Blöcke bleiben, wie sie sind.
- Platzhalter für Einbettungen erscheinen auf englischen Seiten auf Englisch.
- **`cron.php` läuft nicht mehr als root.** Auf der Konsole als root gestartet führt sie keine Aufgaben aus, der Admin zeigt einen gescheiterten Cron-Lauf. Ausnahme: `define('CMS_CRON_ALLOW_ROOT', true);` in `config/app.php`.
- Theme `cms-default` 1.3.0 setzt 4.4.0 voraus.
- Hub-Sites ohne englischen Text nennen unter `/en/…` die deutsche Adresse als Canonical.

## Behoben
- Der Domainwechsel in den Einstellungen ersetzt Adressen auch in eigenen Feldern und in Einträgen eigener Inhaltstypen.
- *Mitgliederprofil*: Lehnt das Profil eine Angabe ab, bleiben die übrigen Eingaben im Formular stehen. Das Passwort ist neu einzugeben.
- Der Schalter „Lazy Loading“ wirkt auf der ganzen öffentlichen Seite; bisher ignorierten ihn Teile von Themes und Plugins.
- Vorabrufe des Browsers zählen nicht mehr als Weiterleitung, 404-Fehler, Download oder Seitenaufruf.
- Die Textfassung von HTML-Mails behält Zeilenumbrüche und zeigt Sonderzeichen lesbar.
- *Formulare*: Eigene Einwilligungstexte zeigten in Mails und Eingängen den Platzhalter `{privacy}`.
- Englische Seiten zeigten gepflegte deutsche Meta-Titel und Beschreibungen, und ein von Hand gesetzter Canonical galt für beide Sprachen.
- Veröffentlichungszeiten verschoben sich beim Wechsel zwischen Sommer- und Winterzeit um eine Stunde.
- hreflang und Sitemap urteilten verschieden darüber, ob es eine englische Fassung gibt.
- *Menü-Editor*: Angaben zum gewählten Menü waren weiß auf hellem Grund, und „Hinzufügen“ war auf mittleren Breiten abgeschnitten.
- **Mediathek:** Verwendete Dateien ließen sich umbenennen und verschieben, danach zeigten die Inhalte ins Leere. Die Sperre dafür griff nie.
- *Medien-Werkzeuge*: Der Neuaufbau des Verwendungsindex ließ das Glossar aus. Dort verwendete Dateien galten als unbenutzt.
- Der Broken-Link-Bericht meldete gültige Seiten wie `/kontakt` und `/feed`.
- **Wissensdatenbank:** Tooltips an automatisch verlinkten Begriffen erschienen in Beiträgen und Seiten nie.
- *Wissensdatenbank*: Unter `cms-default` fehlten Seitenrand, Spalten und Kartenraster auf `/kb` und `/glossar`.
- *Downloads*: Lehnt das Speichern eigene Felder ab, bleiben die Eingaben im Formular stehen.
- *SEO* und *Weiterleitungen*: Ungültige Adressen und Kennungen fielen ohne Meldung weg. Jetzt nennt die Meldung das Feld, und der bisherige Wert bleibt. Bei Weiterleitungen steht dabei, dass der Teil ab „?“ nicht zur Quelle gehört.
- Skripte konnten unter der Sicherheitsrichtlinie der Seite keine Stile per `setAttribute` setzen, zum Beispiel im klassischen Editor.
- Testhilfe `LiveSite` läuft auch mit PHP unter der Mindestversion des Releases, wie die übrigen Suiten.
