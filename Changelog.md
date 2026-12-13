# Changelog

Alle nennenswerten Änderungen an 365CMS stehen in dieser Datei, die neueste Version zuerst.

Der Aufbau folgt „Keep a Changelog“: Je Version gibt es die Abschnitte Hinzugefügt, Geändert, Veraltet, Entfernt, Behoben und Sicherheit, soweit es dort etwas zu melden gibt. Die Versionsnummern orientieren sich an Semantic Versioning (Major.Minor.Patch), das Datum steht im Format JJJJ-MM-TT. Die Reihen 0.5 bis 2.9 sind je Minor-Version zusammengefasst, weil dort oft mehrere hundert Patch-Versionen an wenigen Tagen erschienen.

## [Unreleased]

## [4.2.24] - 2026-12-13

Dokumentations-Release. Am Funktionsumfang und an der Datenbank ändert sich nichts.

### Geändert
- Changelog: Neu gegliedert nach „Keep a Changelog“, mit ISO-Datum je Version und ohne Verweise auf andere Dokumente. Die zuvor ausgelagerte Historie von 0.5 bis 2.9 steht wieder hier, je Versionsreihe zusammengefasst.
- README: Neu aufgebaut mit Überblick, Funktionen, Voraussetzungen, Schnellstart, Update, Projektstruktur und Hinweisen zu Themes, Plugins und Sicherheitsmeldungen. Badges zeigen Datenbankschema v27 und verlinken auf die richtigen Ziele.
- Dokumentation: Alle Seiten mit dem Code von 4.2.23 abgeglichen. Menüpfade, Standardwerte, Grenzwerte und Cache-Zeiten korrigiert, fehlende Funktionen aus 4.1 und 4.2 ergänzt (unter anderem Papierkorb, Zeitleiste, Vorfallsanzeige, Rechtstexte im Block-Editor, unsignierte Update-Pakete, Löschfristen) und defekte Links repariert.

## [4.2.23] - 2026-12-13

### Hinzugefügt
- Editor.js: Neuer Block „Vorfallsanzeige“ (`incidents`) für Vorfälle bei einem Anbieter in Cloud, On-Premises oder hybrid. Arten: Ausfall, Beeinträchtigung, Sicherheitsvorfall, Sicherheitslücke, Datenschutzvorfall, Wartung, Update / Patch sowie Änderung / Ankündigung.
- Vorfallsanzeige: Bis zu 50 Vorfälle je Block mit Name, Beginn und Ende (Uhrzeit optional, ohne Ende „andauernd“), berechneter Dauer, Zeitzone MEZ/MESZ oder UTC, Schweregrad, Status, betroffenen Diensten, Regionen und Kennung des Anbieters.
- Vorfallsanzeige: Je Vorfall lassen sich Auswirkung, Ursache laut Hersteller, Bewertung einer Behörde, Workaround, „behoben in“, bis zu 6 Links und ein Verlauf mit bis zu 20 Statusmeldungen erfassen.
- Vorfallsanzeige: Für Sicherheitslücken gibt es CVE-Kennungen (verlinkt auf cve.org), den CVSS-Basiswert mit Einstufung und Vektor sowie die Markierung „aktiv ausgenutzt“.
- Vorfallsanzeige: Darstellungen Zeitstrahl, Kompakt und Kacheln, sortiert nach Beginn oder in der Reihenfolge des Editors. Besucher filtern im Frontend nach Schweregrad, Art, Status und „nur offene“.
- Editor: Blockauswahl und SEO-Analyse kennen den neuen Block.

## [4.2.22] - 2026-12-13

### Behoben
- Rechtstexte: „Bereich speichern“ übernahm den Text nur in die Einstellungen, nicht in die zugeordnete Seite. Die Seite erhält den Text jetzt beim Speichern; Titel, Adresse und Status bleiben unverändert, es entsteht eine Revision.
- Rechtstexte: Ohne zugeordnete Seite legt das Speichern keine neue Seite an. Jede aktualisierte Seite wird gemeldet und im Audit-Log als `legal.page.content_sync` erfasst.
- Rechtstexte: Blöcke wie Abstand, Spalten, Bild, Button, Akkordeon oder Bild + Text gingen beim Speichern verloren. Rechtstexte erlauben jetzt dieselben Editor.js-Blöcke wie Seiten und werden genauso bereinigt.

## [4.2.21] - 2026-12-13

Dieses Release enthält die Versionen 4.2.1 bis 4.2.20; ein Update von 4.2.0 bringt alle Änderungen dieser Abschnitte mit. Das Datenbankschema bleibt auf v27. Das Update ist als kritisch gekennzeichnet. Die Pakete sind nicht signiert, im Signaturmodus `enforce` werden sie abgelehnt.

### Hinzugefügt
- Editor.js: Neuer Block „Zeitleiste“ (`timeline`) für Beiträge und Seiten mit bis zu 25 Einträgen. Jeder Eintrag hat Jahr, Monat oder eine eigene Bezeichnung, Titel, formatierten Text, Bild oder Video, Link und optional eine Kennzeichnung als Meilenstein.
- Zeitleiste: Sechs Darstellungen, darunter eine horizontale Zeitachse als Tabs mit Tastaturbedienung, Kompakt (Liste), Kacheln (Raster) und Großformat (Story). Einträge werden bei Hover und Fokus hervorgehoben und beim Scrollen eingeblendet.
- Zeitleiste: Option „Ausblick“ je Eintrag. Das Jahr erscheint dann zum Beispiel als „2030+“, mit Kennzeichnung und gestricheltem Stil.
- Zeitleiste: Stylesheet und Skript werden nur auf Seiten mit Zeitleiste geladen. Die Ausgabe arbeitet nur mit Klassen und verträgt sich mit der CSP.

### Geändert
- Mitgeliefert werden Theme `cms-default` 1.1.1 (Änderungen aus 4.2.12 bis 4.2.14) und Plugin `cms-importer` 3.1.1 (Änderungen aus 4.2.13).

## [4.2.20] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Behoben
- Mail-Warteschlange: Ein Job, dessen Versand den Worker hart abbrach (Speicher- oder Zeitlimit, etwa bei großem Anhang), wurde nach Ablauf der Sperre immer wieder freigegeben und brach jeden Lauf an derselben Stelle ab. Hat er keine Versuche mehr, gilt er jetzt als endgültig fehlgeschlagen (`stale_lock`).
- LDAP: Die Konfiguration passt jetzt zu LdapRecord 3 (ldaps über `use_tls`, StartTLS über `use_starttls`). Das Zeitlimit gilt auch für StartTLS, Bind und Suche und lässt sich mit `LDAP_TIMEOUT` einstellen.
- Backup: Das Zeitlimit für S3 richtet sich nach der Datenmenge (30 s plus 1 s je 64 KB, höchstens 300 s). Verbindungstest und kleine Anfragen hängen nicht mehr bis zu 300 s.

### Sicherheit
- CSV-Exporte: Formulareinsendungen, Newsletter-Abonnenten und Download-Statistik prüften nur das erste Zeichen auf Formelzeichen; führende Leerzeichen und Vollbreiten-Zeichen (`＝＋－＠`) kamen durch. Alle drei nutzen jetzt den Formelschutz der übrigen Exporte (Tabulator als Präfix statt `'`).
- Logging: Das Log maskiert auch zusammengesetzte Namen wie `client_secret=`, `access_token=` und `secret_key=` sowie Geheimnisse in JSON-Schreibweise.

## [4.2.19] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Behoben
- KI: Gleichzeitige Anfragen brachen auf MariaDB und MySQL mit Deadlock ab, obwohl das Kontingent frei war (bei 8 parallelen Benutzern scheiterten 55 bis 62 von 80 Anfragen). Zählerzeilen entstehen jetzt unter exklusiver Sperre, nach einem Deadlock wird die Reservierung kurz wiederholt.

## [4.2.18] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Behoben
- Backup: Wiederherstellungen in einer anderen Zeitzone der Datenbanksitzung (Zeitumstellung, Umzug) verschoben alle `TIMESTAMP`-Werte. Der Dump wird jetzt in UTC geschrieben.
- Backup: Scheiterte eine Wiederherstellung mittendrin, blieb ein halb eingespielter Stand zurück. Jetzt wird sofort der Rollback-Snapshot zurückgespielt; ein Dump ohne Abschlusszeile gilt als gekürzt.
- Backup: Spaltennamen mit `'` brachen die Wiederherstellung ab, Tabellen mit Bindestrich im Namen fehlten im Backup.
- Backup: Beschädigte, gekürzte oder manipulierte Backups und Backups mit fehlendem Schlüssel werden abgelehnt, ohne die Datenbank anzufassen.
- Backup: Unter MySQL 8.0 fehlten Spalten mit `DEFAULT CURRENT_TIMESTAMP` im Backup, nach einer Wiederherstellung trugen Beiträge, Benutzer, Bestellungen und Protokolle den Zeitpunkt des Einspielens. Berechnete Spalten werden jetzt an `VIRTUAL`, `STORED` oder `PERSISTENT` erkannt.
- nginx: Die Beispielkonfiguration ließ sich nicht laden (Regex mit `{}` ohne Anführungszeichen). Sie leitet jetzt auch `/admin/` und `/member/` über den Router.

### Sicherheit
- Webserver: Editor-Sicherungen mit `~` am Ende (etwa `index.php~`) lieferte Apache als Quelltext aus. `.htaccess` und das nginx-Beispiel sperren diese Dateien jetzt.
- nginx: Das Beispiel sperrt Dateien im Wurzelverzeichnis, Skripte in `uploads/` in jeder Schreibweise und Metadaten unter `assets/`. Uploads werden mit `nosniff` und CSP ausgeliefert.
- Monitoring: Die Sicherheitsalarm-Mail kürzte komprimierte IPv6-Adressen wie `2001:db8::1` nicht. Sie werden jetzt auf 48 Bit gekürzt.
- Diagnosebericht: Der Bericht für den Support enthielt E-Mail-Adressen und volle Client-IPs aus Logzeilen. Adressen erscheinen jetzt nur mit Domain, IPs gekürzt (IPv4 ohne letztes Oktett, IPv6 auf 48 Bit).

## [4.2.17] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Hinzugefügt
- Rechtstexte: Alle Rechtstexte unter `/admin/legal-sites` werden im Block-Editor (Editor.js) bearbeitet und als JSON gespeichert. Vorhandenes HTML wird verlustfrei umgewandelt.
- Rechtstexte: Das Profilformular zeigt die erkannten Website-Funktionen und warnt bei Abweichungen. Eine Übernahme ändert nur das Formular.

### Geändert
- Rechtstexte: Speichern und Veröffentlichen geht nur mit dem Haken „Rechtstexte geprüft“. Jeder Bereich zeigt einen Prüfvermerk („geprüft am … von …“), das Audit-Log erhält den Eintrag `legal.texts.reviewed`.
- Rechtstexte: Generierte Texte enthalten keinen Prüfhinweis „Technische Vorlage“ und keinen Herkunftshinweis „DACH-Profil“ mehr. Gespeicherte Texte und veröffentlichte Seiten werden einmalig bereinigt (mit Revision und Audit-Eintrag), Vorlagenversion 2026.12.13.

### Behoben
- Reichweitenmessung: Angemeldete galten als eingewilligt, Gäste nie. Seitenaufrufe und Web-Vitals werden jetzt für alle nur mit der Einwilligung „Statistik“ aus dem Banner erfasst.
- Consent: Nach einem Widerruf liefen bereits geladene Tracker weiter. Der Widerruf löscht jetzt die Cookies gestarteter Anbieter und lädt die Seite neu.
- Wartungsmodus: Impressum, Datenschutzerklärung und Barrierefreiheitserklärung bleiben erreichbar und sind auf der Wartungsseite verlinkt.
- Rechtstexte: Links auf die Pflichtseiten fehlen nicht mehr im Fuß des Mitgliederbereichs, die Barrierefreiheitserklärung ist auf den Anmeldeseiten verlinkt, das Impressum in Cookie-Banner und Cookie-Dialog.
- Rechtstexte: „Seite erstellen“ veröffentlicht den gespeicherten, geprüften Text, statt ihn mit der Vorlage zu überschreiben.
- Rechtstexte: Der Prüfhinweis generierter Texte ist grammatisch korrigiert.

### Sicherheit
- Consent: Der Dialog „Auswahl anpassen“ hatte alle optionalen Kategorien vorgewählt und gesperrt. „Auswahl speichern“ ohne Änderung erlaubte so Statistik und Marketing.
- Datenschutz: Einbettungen von YouTube, Vimeo und Google Maps erscheinen als Zwei-Klick-Platzhalter mit der Consent-Kategorie „Externe Medien“. `frame-src` erlaubt genau diese Hosts.
- Datenschutz: Die Funktionsnutzungsstatistik erfasst Angemeldete nur mit Einwilligung in „analytics“. Solange sie aktiv ist, nennt die Datenschutz-Vorlage sie in Abschnitt 9a.
- 404-Monitor: Die volle Client-IP wurde gespeichert, ohne verwendet zu werden. Sie wird jetzt wie bei Seitenaufrufen gekürzt (IPv4 letztes Oktett, IPv6 auf 48 Bit).
- Konten: Beim endgültigen Löschen blieben Sitzungsregister, Passkeys, SSO-Verknüpfungen, Passwort-Verlauf, Abos samt Nutzung, Gruppenzuordnungen und KI-Nutzung stehen. Diese Daten werden jetzt mitgelöscht; Bestellungen, Rechnungen, Protokolle und Inhalte bleiben.
- Datenschutz: Kommentare gelöschter Konten und Gast-Kommentare aus Löschanträgen verlieren Name, E-Mail, IP und Kontobezug. Der Kommentartext bleibt.
- Selbstauskunft: Der Export unter `/member/privacy` enthält jetzt auch eigene Kommentare, Favoriten, Benachrichtigungen, Nachrichten, Bestellungen, Abos, Feed-Abos, Gruppen, SSO-Verknüpfungen, Passkeys und Sitzungen, jeweils ohne Sitzungsinhalte, Schlüssel oder Anbieter-Kennungen.
- Admin-Auskunft: Unter „Recht & Datenschutz › Auskunft & Löschen“ entsteht zusätzlich eine Datei mit den Kontodaten des Kerns, ohne Konto mit Gast-Kommentaren und Gast-Bestellungen der Adresse. Sie liegt im privaten Speicher und wird nach 30 Tagen gelöscht.
- Auskunft: Selbst- und Admin-Auskunft enthalten jetzt auch die KI-Nutzung (Kontingent-Zähler).
- Löschfristen: Das Sicherheitsprotokoll (IP und Browserkennung abgewiesener Anfragen) wurde nur bei eingeschalteter Firewall gelöscht. Die neue Regel `security_log` löscht täglich nach 7 Tagen (änderbar über `cms_data_retention_days`).

## [4.2.16] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Hinzugefügt
- Lizenzen: Das Paket enthält eine Liste aller 95 eingebundenen Fremdkomponenten mit Lizenz und Fundort des Lizenztexts. Fehlende Lizenztexte (u. a. HTMLPurifier, `poliander/cron`, Editor.js mit 27 Tools, Tabler, Bootstrap, Popper, DejaVu-Schriften) liegen jetzt bei.

### Geändert
- Lizenz: 365CMS steht jetzt unter `AGPL-3.0-or-later`. Die bisherigen Angaben (MIT bzw. „Source-Available, No-Resale“) vertrugen sich nicht mit `poliander/cron` (GPL-3.0-or-later). Versionen bis 4.2.0 bleiben unter ihren damaligen Bedingungen.

### Behoben
- Consent: Ohne gespeicherte Entscheidung rief sich das Consent-Skript endlos selbst auf („Maximum call stack size exceeded“ auf jeder Theme-Seite).
- Editor: Die Embed-Vorschau nutzt youtube-nocookie.com, Vimeo mit `dnt=1` und Google Maps, statt Rahmen zu zeigen, die die CSP blockiert. Eingefügte Einbettungslinks werden wieder zu Embed-Blöcken.
- Bibliotheken: Für den Editor-Anker überwachte die Schwachstellenprüfung das falsche Paket (`editorjs-anchor` statt `@coolbytes/editorjs-anchor` 1.0.8). Lücken im ausgelieferten Paket wären nicht gemeldet worden.

### Sicherheit
- Mailversand: `symfony/mailer` auf 8.1.12 aktualisiert. Mit Verschlüsselung „TLS“ konnte ein Angreifer zwischen Webserver und SMTP-Server die Verbindung auf Klartext herabstufen, SMTP-Passwort und Mails liefen dann unverschlüsselt (CVE-2026-133751, CVE-2026-133755).
- Bibliotheken: DOMPurify von 3.4.17 auf 3.5.0 (CVE-2026-144292, CVE-2026-140391) und `symfony/serializer` von 8.1.11 auf 8.1.12 (CVE-2026-133761, CVE-2026-133752) aktualisiert.
- Bibliotheken: Carbon auf 3.15.2 aktualisiert (CVE-2026-141398, CVE-2026-140253). Lange Eingaben an `isoFormat()`, `translatedFormat()` und `CarbonInterval::fromString()` brauchten quadratische Rechenzeit; 365CMS übergibt solche Eingaben nicht.

## [4.2.15] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Geändert
- Logging: `error.log` wird täglich rotiert und unterliegt der Löschfrist. `LOG_LEVEL` wird unabhängig von Groß- und Kleinschreibung ausgewertet.

### Behoben
- Cron: Warf ein Listener von `cms_cron_hourly` einen Fehler, liefen weder die übrigen Listener noch Mail-Warteschlange und Feed-Abruf; bei `cms_cron_daily` fielen die übrigen Listener aus. Jeder Listener läuft jetzt einzeln abgesichert, der Fehler steht im Log-Kanal `cron`.
- Zahlungen: Scheiterte nach einem internen Fehler im Zahlungs-Webhook auch das Entfernen des Ereignisses, blieb das unbemerkt und die Wiederholung des Anbieters wurde als Duplikat verworfen. Der Fall wird jetzt als kritisch protokolliert, auch im Audit-Log.
- Logs: Die Log-Ansicht bleibt bei ungültigem UTF-8 und angeschnittenen großen Dateien lesbar.
- Downloads: Die CSV der Download-Statistik wendete den Formelschutz doppelt an.

### Sicherheit
- Anmeldung: Meldungen der Ratenbegrenzung bei Passwort-Reset, E-Mail-Bestätigung und E-Mail-Änderung schrieben die volle IP-Adresse in die Logdateien. Sie wird jetzt gekürzt; volle Adressen stehen nur noch im Sicherheitsprotokoll (7 Tage) und im Audit-Log.
- Logging: IPv6-Adressen in Warnmails und im Performance-Audit werden gekürzt.

## [4.2.14] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Behoben
- Barrierefreiheit: Hilfstexte und helle Abzeichen in Admin, Mitgliederbereich und Theme erreichten nur 1,8:1 bis 4,4:1 (151 Stellen auf 25 Seiten). Sie erreichen jetzt 4,5:1; die Tokens `--color-text-secondary` und `--color-text-tertiary` sind jetzt definiert.
- Admin: Tabler-Statusfarben, Badges, Alerts, Hilfstexte, Avatare sowie Sekundärtext in Hinweisflächen und Umriss-Buttons erreichen 4,5:1.
- Admin: 27 von 32 Dialogen hatten keinen zugänglichen Namen. Beim Öffnen wird jetzt der Titel als Name gesetzt.
- Admin: Schalter, Schließen-Knöpfe und Editor-Blöcke haben Namen und Rollen, scrollbare Bereiche sind per Tastatur erreichbar, Zielflächen messen mindestens 24 px. Die Tabellenverwaltung lässt sich mit Pfeiltasten sortieren.
- Admin: Kartenköpfe, Raster, Customizer und Medienfilter scrollen bei 320 px nicht mehr waagerecht.
- Mitgliederbereich: Kein seitliches Scrollen mehr bei 320 px Breite und bei 200 % Zoom (576 bis 991 px).
- Formulare: Der Fokusrahmen der Eingabefelder hat mindestens 3:1 Kontrast zur Fläche.
- Theme: Der Seitenfuß wird nur noch über `.site-footer` gestaltet. Rechtslinks im Mitgliederbereich, Karten-Fußzeilen und der Link auf der Kontaktseite haben ausreichend Kontrast.
- Theme: Fokusrahmen von „Nach oben“, Newsletter-Feld und Einbettung mit mindestens 3:1. Das mobile Menü hält den Fokus und gibt ihn beim Schließen zurück.
- Editor.js: Checkliste mit Label, Tabellenbereich per Tastatur erreichbar und nummeriert benannt, Tabellenkopf und Nebentext mit 4,5:1, Lightbox-Link benannt.
- Downloads, Wissensdatenbank, Community: Kontrast verbessert, Linknamen nennen die Dateigröße, leere Tooltips sind ausgeblendet, kein zweites `main`-Element mehr, Umbruch bei 320 px ohne seitliches Scrollen.
- Community: Die Pfeilknöpfe der Editor-Werkzeugleiste haben einen Namen, der Melde- und Moderationsdialog ist über seine Überschrift benannt. Die Beitragsaktionen übernehmen nicht mehr die dunkle Fußgestaltung des Themes.

## [4.2.13] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Hinzugefügt
- Einstellungen: Kontaktangaben lassen sich unter „Einstellungen › Allgemein“ pflegen.
- Customizer: Felder für den Footer-Menübereich und das Newsletter-Widget. Die Wissensdatenbank hat einen Schalter für strukturierte Daten.
- Cron: Die Cron-Statusseite zeigt, wann welche Aufgabe scheiterte und woran (fehlgeschlagene Schritte oder Ausnahmeklasse). Der Admin-Hinweis „Cron-Lauf fehlgeschlagen“ verweist dorthin.

### Entfernt
- Wirkungslose Optionen `layout.show_category_bar` und `allow_export_excel` (Plugin `cms-importer`).

### Behoben
- Performance: Die Performance-Seite speichert die Einstellungen für WebP und EXIF wieder.

## [4.2.12] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Geändert
- Mail-Warteschlange: Die Wartezeit zwischen Versuchen verdoppelt sich je Versuch, höchstens auf einen Tag.
- Übersetzungen: Sprachkataloge kommen aus dem Cache, statt bei jeder Anfrage YAML zu parsen. Das spart rund 45 ms je Seite.
- Benutzer: Rechte je Rolle werden pro Anfrage gemerkt, die Benutzerliste lädt ohne N+1-Abfragen (44 statt 162 Abfragen).
- Mediathek: Der Ordnerbaum öffnet nicht mehr jede Datei, Verwendungstitel kommen aus einer Abfrage (29 statt 247 Abfragen).
- Datenbank: Neue Indizes für die Startseite „Beliebt“, die Admin-Listen für Beiträge, Benutzer und Formulare sowie den Benutzerzähler. „Heute“ wird als Zeitbereich statt mit `DATE()` abgefragt.
- Performance: Versionsstände kommen aus dem Options-Cache; Bestellungen, Passkeys und Newsletter prüfen ihre Tabellen nur einmal je Codestand statt bei jedem Seitenaufruf. Das spart 3 bis 4 Abfragen je Seite, im Adminbereich 10.
- Standard-Theme: Kategorie-Zahlen kommen aus dem Übersichts-Cache.

### Entfernt
- Backup: `BackupService::emailDatabaseBackup()` ist entfernt. Die Methode verschickte den Datenbank-Dump unverschlüsselt per Mail, bei aktiver Warteschlange wurde die Sicherung vor dem Versand gelöscht.

### Behoben
- Community: Seiten, Weiter-Links und Dauerlinks hinter Position 5.000 eines Themas lieferten 404.
- Mail-Warteschlange: Ist der Mail-Server nicht erreichbar, bricht der Durchlauf nach dem ersten Job ab. Vorher wartete der Cron-Lauf bei jedem Job bis zum SMTP-Timeout (15 s) und hielt die Cron-Sperre.
- Cache: Der Datei-Cache schreibt atomar; unter Last gibt es keine falschen HMAC-Alarme mehr.
- Webhooks: Eine Zustellung wird vor dem Senden übernommen. „Test senden“ und Cron senden nicht mehr doppelt.

### Sicherheit
- Kommentare: AntiSpam ist ab Werk eingeschaltet, auch wenn die Einstellungen nie gespeichert wurden. Ein gespeichertes „aus“ bleibt erhalten.
- Kommentare: Die Mindestzeit zählt nur noch mit der signierten Startzeit aus dem Formular; fehlt sie, wird der Kommentar abgewiesen. Vorher reichte eine vom Bot mitgeschickte Startzeit.
- Kommentare: Das Lockfeld war im Standard-Theme sichtbar. Ein zweites Lockfeld `url` fängt Bots, die das Website-Feld ausfüllen.
- Kommentare: „Als Spam markieren“ sperrt Absenderadresse (180 Tage) und IP (14 Tage) für neue Kommentare. Blacklist-Domains treffen auch verlinkte Hosts samt Subdomains, Links ab `www.` zählen zum Linklimit.
- **Achtung:** Eigene Themes müssen das Feld `comment_started_at` signiert ausgeben (`FormSpamGuard::timestampToken('comment-post|<id>')`), sonst werden Kommentare abgewiesen.
- PDF: Die öffentliche PDF-Ansicht erzeugt höchstens zwei PDFs gleichzeitig, sonst antwortet sie mit 503 und `Retry-After`. Inhalte über 300 KB gehen nicht mehr durch Dompdf, erzeugte PDFs kommen aus dem Cache.

## [4.2.11] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Hinzugefügt
- Community: Bilder eigener Anhänge erscheinen im visuellen Editor; Hochladen, „Einfügen“ und „Verwerfen“ wirken dort direkt. Fremde Bilder entfallen, Anhänge ohne Leserecht halten den Text in der Markdown-Ansicht.

### Geändert
- Community: Umfragen sind seit 4.2.0 nur vorbereitet (Tabellen, Rechte, Export, Löschung); Anlegen, Abstimmen und Anzeigen fehlen noch. Die Rechte „Umfrage“ und „Abstimmen“ sind in der Rechte-Matrix entsprechend gekennzeichnet.
- Community: Die Admin-Übersicht liest die Forenzähler, statt alle Beiträge zu zählen (bei 500.000 Beiträgen rund 1.500 statt 494.000 Lesezugriffe).
- Community: Die Moderationsansicht lädt nicht veröffentlichte Beiträge einer Seite in einer Sammelabfrage.

### Behoben
- Community: Antworten und neue Themen endeten mit 422, obwohl der Beitrag gespeichert war. Ursache war ein `CREATE TABLE` in der offenen Schreibtransaktion, das die Sperren gegen gleichzeitiges Schreiben aufhob; in offenen Transaktionen läuft kein DDL mehr.
- Community: Benachrichtigungen, Auto-Abo, Mail-Zustellung, Suchindex, Sitemap-Einträge, Neu-Rendern und Mediathek-Erkennung des Forums waren nicht angebunden. Bisher entstand keine Benachrichtigung, und Gäste hatten keinen Suchindex.
- Community: Der Abmeldelink in Community-Mails funktioniert (mit Rückfrage, One-Click nach RFC 8058).
- Community: Forum-Abos verschicken nach einem Seitenbesuch wieder Mails. Der Lesestand wird höchstens alle 5 Minuten je Mitglied geschrieben.
- Community: Mittlere Seiten von Themen mit mehr als 10.000 Beiträgen lieferten 404.
- Community: Das Schreibformular setzt alle dokumentierten Vorlagenvariablen in jedem Modus, Theme-Overrides erzeugen keine Warnungen. Beitragskopf, Aktionsleiste und Listen halten gegen globale Theme-Regeln (in `cms-default` war die Aktionsleiste schwarz).

### Sicherheit
- Community: Die Datenauskunft gibt Moderatoren keine Vorfassungen fremder Beiträge mehr heraus. Sie enthält dafür die Vorfassungen eigener, moderierter Beiträge; Bearbeitungen fremder Beiträge erscheinen nur als `edits_on_other_posts` ohne Text.
- Community: „Neues Thema“ verrät Gästen nicht mehr, ob ein privates oder verborgenes Forum existiert (404 statt 401).
- Community: Das Bearbeitungsformular zeigt Moderatoren keine Zitate aus Foren, die sie nicht lesen dürfen. Solche Beiträge bearbeiten nur Autor und Leseberechtigte.

## [4.2.10] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Geändert
- Community: Forenliste, erster ungelesener Beitrag und Kandidatensuche geben ihren Index vor, die Listen „aktiv“ und „unbeantwortet“ lesen in zwei Schritten. Blättern liest auf MySQL 8.0 und MariaDB nur noch die angezeigte Seite.
- Community: Die Empfänger eines Abos werden auch unter MySQL 8.0 über ihren Index gelesen (höchstens 220 statt 9486 Zeilen bei Folgeseiten).

### Behoben
- Rechnungen: Gleichzeitige Rechnungen fielen durch einen Deadlock im Nummernkreis aus. Die Zeile des Kreises entsteht jetzt vor der Transaktion.
- Zahlungen: Der erste Beleg eines Nummernkreises im Webhook sperrt per Upsert. Ein Deadlock in einem Folgeschritt endet als Fehler mit Wiederholung statt als verarbeitete Zahlung mit offener Bestellung.
- Community: Bei einem Deadlock während der Löschung eines Mitglieds blieb ein halb anonymisiertes Konto zurück. Die Löschung wiederholt jetzt Anweisungen, sperrt nur die betroffenen Zeilen und bucht Reaktionen nur einmal zurück.
- Community: Erledigen von Meldungen sperrt auf MySQL 8.0 nur die gewählten Meldungen, neue Meldungen müssen nicht mehr warten.
- Community: Sperrten mehrere Moderatoren dasselbe Mitglied gleichzeitig über einen Sekundenwechsel hinweg, entstanden zwei Sperren mit doppelter Benachrichtigung.
- Datenbank: Die Zeitzone der Sitzung folgt einer Zeitumstellung während der Laufzeit. Zonen über +13:00 nutzen die benannte Zone oder den nächsten zulässigen Versatz.
- Datenbank: Nach `wait_timeout` oder einem Verbindungsabbruch baut das CMS die Verbindung außerhalb von Transaktionen neu auf (Cron, Warteschlange).

## [4.2.9] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Hinzugefügt
- Updates: Core-Update-Pakete können mit Ed25519 signiert werden. Die Signatur wird vor dem Entpacken gegen Vertrauensanker geprüft (ergänzbar per `CMS_UPDATE_TRUST_ANCHORS`) und in Vorabprüfung und Audit-Log angezeigt.
- Updates: `CMS_UPDATE_SIGNATURE_MODE` steuert die Prüfung (`enforce`, `warn`, `off`). Ohne Vertrauensanker verhält sich das Update wie in 4.2.0 und zeigt einen Hinweis.

### Behoben
- Updates: Ein gescheitertes Core-Update hinterließ eine leere Wartungssperre, die Seite stand dann 60 Minuten auf 503.
- Updates: Jeder Eintrag des entpackten Pakets wird auf Größe und CRC32 geprüft. Ein voller Datenträger oder ein beschädigter Eintrag bricht vor dem Austausch ab; vorher wurde eine leere Datei „erfolgreich“ installiert.
- Updates: Der Rollback verwirft nur kopierte Einstiegsdateien und entfernt das leere Rollback-Verzeichnis. Die falsche Meldung „nicht vollständig zurückgerollt“ entfällt.
- Datenbank: Gescheiterte Migrationsschritte werden in `db_migration_failures` festgehalten. Integritätsprüfung und Datenbank-Update melden sie, das Update bleibt ausstehend.

## [4.2.8] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Geändert
- Zahlungen: Ereignisse tragen `test_mode`, der Hook `cms_subscription_renewed` erhält das zusätzliche Argument `$testMode`.

### Behoben
- Mitgliederbereich: „Nächste Verlängerung“ zeigte das Datum ein bis zwei Stunden zu früh, weil `current_period_end` (UTC) nicht in Ortszeit umgerechnet wurde.
- Zahlungen: Gleichzeitige Anbieter-Ereignisse setzten bezahlte Bestellungen zurück oder verbuchten Erstattungen doppelt. Die Wechsel nach `failed`, `cancelled` und `refunded` laufen jetzt als bedingtes Update.
- Rechnungen: Zahlungen und Verlängerungen im Testmodus erzeugen keine automatische Rechnung mehr und verbrauchen keine Nummer im Rechnungskreis.

## [4.2.7] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Sicherheit
- Installer: `config/app.php` (Datenbankpasswort, `AUTH_KEY`, `SECURE_AUTH_KEY`, `JWT_SECRET`) und die Sicherungskopie `config/app.backup-*.php` entstanden bei üblicher Umask mit 0644 und waren für alle Konten des Servers lesbar. Beide Dateien erhalten jetzt vor dem Schreiben 0640.

## [4.2.6] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Behoben
- Medien: Eine WebP-Begleitdatei überschrieb ein gleichnamiges WebP-Original. Liegt im Ordner schon ein JPEG, PNG, GIF oder WebP mit demselben Namen, bekommt der Upload einen neuen Namen (`urlaub.jpg` neben `urlaub.webp` wird zu `urlaub-1.jpg`).
- Backup: Die Offsite-Aufbewahrung richtet sich nach dem Zeitpunkt im Backup-Namen. Ein nachgeholtes älteres Backup löscht nicht mehr das neueste.

### Sicherheit
- Medien: Rasterbilder wurden ohne Grenze der Pixelzahl dekodiert; ein 420 KB großes PNG mit 12 000 × 12 000 Pixeln belegte 993 MB. Uploads über 50 Megapixel werden abgelehnt (änderbar über `CMS_MAX_IMAGE_PIXELS`), alle Bild-Lader prüfen den Dateikopf vor dem Dekodieren.
- Medien: Uploads von Mitgliedern über `/api/upload` haben ein Speicherkontingent (`CMS_MEMBER_UPLOAD_QUOTA_MB`, Standard 200 MB). Vorher wurden beliebig viele Dateien angenommen.

## [4.2.5] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Behoben
- Medien: `uploads/.htaccess` wird mit 0644 geschrieben. Mit 0640 beantwortete Apache unter PHP-FPM jede Upload-Datei mit 403.
- API: `.htaccess` reicht den Kopf `Authorization` an PHP-FPM weiter. Bearer-Token der REST-API funktionieren jetzt auch unter Apache mit PHP-FPM.
- Apache: Upload-Bilder senden nur noch einen `Cache-Control`-Kopf mit der eingestellten Laufzeit.
- Apache: Im Debug-Modus erzwingt `.htaccess` keine Fallback-CSP ohne Nonce mehr neben der Report-Only-CSP des Core.

### Sicherheit
- Apache: `X-Frame-Options` und `Referrer-Policy` aus `.htaccess` überschrieben die Werte, die der Core je Route bewusst anders setzt. Beide stehen jetzt auf `setifempty` wie CSP und HSTS und ergänzen nur Antworten ohne diesen Header.
- Header: Die `Permissions-Policy` des Core enthält jetzt auch `payment=()` und deckt sich mit dem Fallback in `.htaccess`.
- Header: Öffentliche Rasterbilder unter `uploads/` und über `/media-file` senden `Cross-Origin-Resource-Policy: cross-origin` (für Newsletter und Webmail), alles andere bleibt `same-site`. `.htaccess` überschreibt diesen Wert des Core nicht mehr.

## [4.2.4] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Sicherheit
- Admin: Der Leerzustand von Tabellen setzte den Text einer `colspan`-Zelle per `innerHTML` wieder ein, darin enthaltene spitze Klammern wären als HTML ausgewertet worden. Die Beschriftung wird jetzt per `textContent` gesetzt.
- Newsletter: Die öffentliche Webansicht einer Kampagne (`/newsletter/issue/<id>`) gab das HTML ungefiltert aus, bereinigt wurde nur beim Speichern im Admin. Sie bereinigt jetzt bei jeder Ausgabe wie Beiträge und Seiten.

## [4.2.3] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Sicherheit
- HTTP-Client: Die Prüfung auf nicht öffentliche Zieladressen (genutzt von Feeds, Update und Webhooks) ließ in IPv6 eingebettete IPv4-Adressen in Hex-Schreibweise (`::7f00:1`, `::ffff:0:7f00:1`, `2002:7f00:1::`) und Multicast durch. Eingebettete Adressen werden jetzt entpackt und erneut geprüft.

## [4.2.2] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Sicherheit
- Rollen: Beim Löschen einer Rolle sind `admin` und `moderator` als Ersatzrolle nicht mehr erlaubt, auch serverseitig. Vorher konnte das Löschen still eine ganze Gruppe zu Administratoren oder Moderatoren machen.
- Rollen: `cms_role_renamed` und `cms_role_deleted` rufen jeden Listener einzeln abgesichert auf. Ein fehlerhaftes Plugin ließ sonst Forenrechte am alten Rollennamen stehen, die eine neue gleichnamige Rolle erbte.

## [4.2.1] - 2026-12-13

Ausgeliefert mit 4.2.21.

### Behoben
- Anmeldung: Ein Rollenwechsel erneuert die Sitzungs-ID und beendet Sitzungen, die für die neue Rolle zu alt sind.
- Passkey: Die Anmeldung per Passkey auf der Anmeldeseite des CMS funktioniert wieder.
- LDAP: StartTLS und ldaps wurden der gebündelten LdapRecord-Fassung falsch zugeordnet; die Verbindung funktioniert wieder.
- Registrierung: Bei einem Wettlauf um dieselbe Adresse kommt dieselbe Antwort wie bei einer bereits belegten Adresse.

### Sicherheit
- Anmeldung: Passwort-Hashes mit veralteten Kosten werden beim Login erneuert, erst nach bestandener MFA und Statusprüfung. Ein gleichzeitiger Passwortwechsel wird nicht überschrieben; der neue Hash beendet die übrigen Sitzungen und API-Tokens des Kontos.
- Anmeldung: Kann der Verbrauch eines TOTP-Codes nicht gespeichert werden, gilt der Code als abgelehnt. Vorher war die Anmeldung dann ohne Schutz gegen Wiederverwendung möglich.
- Anmeldung: Die IP-Grenze für Passwort-Login und erneute Anmeldung hält auch bei gleichzeitigen Anfragen.
- Passkey: Der Origin der WebAuthn-Antwort muss genau der Website entsprechen.
- LDAP: Der Abgleich ordnet über die E-Mail-Adresse keine privilegierten oder bereits anders zugeordneten Konten mehr zu.
- E-Mail-Änderung: Der Bestätigungslink gilt nur für die Adresse, an die er geschickt wurde.

## [4.2.0] - 2026-11-23

Feature-Release mit dem neuen Kernmodul Community, einem Forum mit Kategorien, Themen, Antworten, Reaktionen, Abos und Rängen. Dazu kommen ein lokales Captcha ohne Drittanbieter, die Systemrolle Moderator und Verbesserungen bei Bildern (Metadaten, Ausrichtung, Transparenz) und Slugs.

Das Update hebt das Datenbankschema auf v27 (neue Community-Tabellen, Erweiterungen an `notifications`). Die Community ist nach dem Update ausgeschaltet. **Achtung:** Gibt es bereits eine Rolle `moderator`, erhält sie beim Update zusätzlich die Standardrechte der neuen Systemrolle; ausdrücklich entzogene Rechte bleiben entzogen.

### Hinzugefügt
- Community: Neues abschaltbares Kernmodul `community` mit Kategorien, Foren, Unterforen, Themen, Antworten und Lösungsmarkierungen für Fragen. Ab Werk ausgeschaltet.
- Community: Kategorien und Foren werden unter `/admin/community-structure` verwaltet, die Reihenfolge per Drag & Drop oder Pfeiltasten. Leere Einheiten lassen sich löschen.
- Community: Öffentliche Ansichten unter `/forum` (englisch unter `/en/forum/`) mit Dauerlinks, den Listen „neu“, „aktiv“ und „unbeantwortet“ und „Alles als gelesen markieren“. Geänderte Slugs leiten per 301 weiter.
- Community: Volltextsuche im Forum über einen eigenen TNT-Suchindex.
- Community: Schreibformular mit lokalem SunEditor (Umschaltung visuell und Markdown), Live-Vorschau, Zitieren sowie Entwürfen im Browser und auf dem Server.
- Community: Datei- und Bildanhänge werden außerhalb des Webroots gespeichert und mit CSP-Sandbox ausgeliefert.
- Community: Beiträge werden als CommonMark/GFM dargestellt. Dazu kommen Reaktionen, Themen-Abos, Ränge und Benachrichtigungen über die Mail-Warteschlange.
- Community: Öffentliche Mitgliederprofile unter `/forum/mitglieder/{id}` mit Signatur (höchstens 300 Zeichen, mit Wortfilter).
- Mitgliederbereich: Unter `/member/plugin/community` finden Mitglieder ihre Themen, Antworten und Abos, stellen Benachrichtigungen ein und moderieren, wenn sie das Recht dazu haben.
- Community: Admin-Seiten für Übersicht, Freigabe-Warteschlange, Meldungen, Sammelaktionen für Themen, Sperren, Moderationsprotokoll, Ränge und 36 Einstellungen.
- Community: Rechte-Matrix für Rollen, Benutzergruppen und Vertrauensstufen mit sechs neuen Rechten `community.*`.
- Papierkorb: Gelöschte Themen erscheinen für Administratoren unter `/admin/trash`. Wiederherstellen korrigiert die Zähler, endgültiges Löschen entfernt auch Suchindex-Einträge und Dateien.
- Community: Indexierbare Seiten erhalten eine Meta-Beschreibung, Themenseiten strukturierte Daten (`DiscussionForumPosting` bzw. `QAPage`). Die Oberfläche ist auf Deutsch und Englisch übersetzt (368 neue Sprachschlüssel).
- Community: Löschfristen für IP-Hashes, Logs und Entwürfe, Datenauskunft als JSON mit Verwaltung der Exportdateien im Admin und wählbarer Löschmodus für Konten (`erase_mode`: anonymisieren oder Beiträge leeren).
- Rechtstexte: Die Datenschutzerklärung erhält automatisch den Abschnitt „8a. Forum (Community)“.
- Rollen: Neue Systemrolle `moderator` mit Mitgliedsrechten plus `community.moderate`, ohne Zugang zu `/admin`. Die Rolle lässt sich nicht löschen.
- Captcha: Lokales Captcha ohne Drittanbieter mit Proof-of-Work (Web Crypto), selbst gezeichnetem Bild-Captcha und einer Rechenaufgabe als barrierefreiem Ersatz. Es schützt die Community, Formulare ab Stufe „hoch“ und optional die Registrierung (`register_captcha`).
- Hooks: Neue Hooks `cms_community_topic_*`, `cms_community_post_*`, `cms_community_can`, `cms_role_renamed` und `cms_role_deleted`. `Hooks::doActionIsolated()` führt Callbacks einzeln abgesichert aus.

### Geändert
- Weiterleitungen: `/admin/redirect-manager` zeigt höchstens 250 Regeln je Seite, ist ohne JavaScript bedienbar und lädt nicht mehr im Hintergrund nach. Treffer ändern `updated_at` nicht mehr, die Reihenfolge bleibt auch unter Last stabil.
- Hooks: `user_role_changed` wird in weiteren Fällen ausgelöst.
- Zahlungen: Abos und Bestellungen speichern Zeitpunkte einheitlich in Ortszeit statt in UTC.
- Community: Ein Cache je Anfrage, vorgeladene Beitragsseiten und Sammelabfragen senken die Abfragen im Mitgliederbereich von bis zu 54 auf 5 bis 23. Große Foren blättern zweistufig (rund 53 statt über 6.000 Lesezugriffe).

### Behoben
- Bestellungen: Bestellnummern werden über eine vorläufige Zufallsnummer vergeben statt über einen zwischengespeicherten `AUTO_INCREMENT`-Wert. Kollisionen und stille Abbrüche unter MySQL 8 entfallen.
- Medien: Alle 8 EXIF-Ausrichtungen von JPEG-Fotos werden beim Neukodieren, bei Thumbnails, WebP und AVIF berücksichtigt. Neu kodierte PNG-Dateien behalten ihren Alphakanal.
- Slugs: Umlaute werden umgeschrieben (`ä` zu `ae`, `ß` zu `ss`), ebenso Akzente und Sonderzeichen wie `ł`, `ø`, `æ` und `œ`. Das gilt auch beim Kopieren von Inhalten in eine andere Sprache.
- Datenbank: Das Datenbank-Update prüft auch Indizes und Spaltendefinitionen und meldet bei Fehlern keinen Erfolg mehr.
- Datenbank: Neue Indizes für unbeantwortete und gelöste Community-Themen vermeiden Filesorts. `notifications.group_key` nutzt die einheitliche Kollation `utf8mb4_unicode_ci`.
- Community: Verschachtelte Zitat-Marker werden entschärft, Transaktionen nutzen Savepoints ohne Wiederholung bei Lock-Timeout. Lokale Entwürfe (`cc-draft:*`) werden nach 30 Tagen entfernt.
- Community: Reaktionen haben vollständige `aria-label`-Texte, doppelte `main`-Landmarks sind entfernt. Kontraste im hellen und dunklen Modus, unterstrichene Links im Beitragstext, Suchfeld bei 320 px, Fokus-Rückgabe nach Dialogen und Klickflächen ab 28 px sind korrigiert.

### Sicherheit
- Community: Jeder Schreibweg prüft Rechte und Inhalte (Wortfilter, Host-Sperrliste, Antispam, Dubletten, Link- und Bildlimits, IP-Hash). Die JSON-API unter `/forum/api/` verlangt CSRF- und einmalige `form_guard`-Tokens.
- Rollen: `moderator` und Rollen mit Moderationsrechten sind für die Selbstregistrierung, die automatische E-Mail-Verknüpfung mit Entra ID und als SSO-Standardrolle gesperrt.
- Checkout: Eingaben werden auf ihren Typ geprüft, Arrays statt Zeichenketten werden abgewiesen.
- Medien: Mit `strip_exif` entfernt das CMS EXIF-, GPS-, XMP- und IPTC-Daten auch bei Uploads, die das Original behalten (Mediathek, Editor.js). Das geschieht ohne Neukodierung; 16-Bit-Farbtiefe, ICC-Profil und Ausrichtung bleiben erhalten.

## [4.1.9] - 2026-11-17

### Behoben
- Abos: Nicht gekündigte Abos mit wiederkehrender Zahlung beim Anbieter behalten den Zugang bis zu `grace_period_days` Tage über das Laufzeitende hinaus, bis die Verlängerung eintrifft. Gekündigte, erstattete, per Rechnung bezahlte und manuell zugewiesene Abos enden mit ihrer Laufzeit.
- Mitgliederbereich: Unter „Abo“ steht „Nächste Verlängerung“ nur noch bei Verlängerung über den Zahlungsanbieter, sonst „Läuft bis“. Die Kulanzzeit wird nur genannt, wo sie greift.
- Editor: In den Editoren der Wissensdatenbank und der Hub-Sites fehlt der Block „Vorlagen“ jetzt in der Auswahl, weil dort keine Verwendung erfasst wird. Bereits eingefügte Blöcke bleiben erhalten und werden weiter ausgegeben.
- Redaktion: Zieht jemand eine Einreichung zurück, erhalten die Prüfenden eine Benachrichtigung in der App und per Mail. Neuer Hook `cms_content_withdrawn`.
- Zahlungen: Das Mollie-Abo entsteht erst nach Abschluss der Transaktion der Erstzahlung. Ein Rollback mit anschließender Wiederholung legt kein zweites Abo beim Anbieter mehr an.
- Zahlungen: Eine fehlgeschlagene Verlängerung meldet in `cms_payment_failed` und im Webhook `order.failed` die letzte Bestellung des Abos statt 0.
- Zahlungen: Folgebestellungen übernehmen die Daten der letzten bezahlten Bestellung. Fehlt eine solche Vorlage, entstehen weder Bestellung noch Rechnung; das Log (Kanal `payments`) warnt und der Hook `cms_subscription_renewal_unbilled` wird ausgelöst.
- Plugin cms-importer: „Zurücksetzen“ löscht auch die abhängigen Daten der Beiträge und Seiten (Medienverwendung, Vorlagen-Nutzung, Freigabeverlauf, Vorschau-Links, Kategorien, Revisionen, Kommentare) und verwirft Cache und gespeicherte Sitemaps. Neuer Hook `cms_importer_content_reset`.

## [4.1.8] - 2026-11-15

### Behoben
- Feeds: Eine Aufbewahrung von 1 bis 6 Tagen wird auf 7 Tage angehoben, weil sonst Artikel im wöchentlichen Digest fehlten. 0 bedeutet weiterhin „nie löschen“.

## [4.1.7] - 2026-11-15

### Hinzugefügt
- Mitgliederbereich: Abos lassen sich unter „Abo“ mit Bestätigung kündigen. Stripe kündigt zum Periodenende, Mollie beendet die Verlängerung; der Zugang bleibt bis zum Ende der bezahlten Periode. Hook `cms_subscription_cancelled_by_member`.

### Behoben
- Zahlungen: Vollständige Erstattungen und Rückbuchungen bei Stripe und Mollie werden erkannt. Die Bestellung wird `refunded`, die Rechnung erhält eine Stornorechnung, das Abo endet sofort, auch beim Anbieter. Teilerstattungen ändern den Status nicht. Neuer Hook `cms_payment_refunded`.
- Zahlungen: Beim Zuweisen eines neuen Pakets wird das wiederkehrende Abo des alten Pakets beim Anbieter beendet. Bisher lief es weiter, eine doppelte Abbuchung war möglich.

## [4.1.6] - 2026-11-15

### Geändert
- Rollen: Die Seiten „Zahlungen“, „Rechnungen“, „EditorJS Block Vorlagen“ und „Webhooks“ lassen sich über ihre Capability (`payments.manage`, `invoices.view`, `blocks.reusable`, `webhooks.manage`) auch Rollen ohne Admin-Status freigeben. Alle übrigen Admin-Seiten verlangen weiter die Rolle admin; Redakteure erreichen jetzt die Block-Vorlagen.
- Medien: AVIF-Fassungen entstehen nach dem Senden der Antwort, wo der Server das erlaubt (FPM, LiteSpeed). Uploads werden schneller abgeschlossen; Thumbnails und WebP entstehen weiter sofort.
- Plugin cms-importer: Bilder werden mit 10 s Timeout und einem Zeitbudget von 120 s je Lauf geladen (Filter `cms_importer_image_budget_seconds`), gestörte Hosts übersprungen. Nicht geladene Bilder bleiben extern verlinkt und werden im Ergebnis genannt.

### Behoben
- Medien: Beim Umbenennen und Verschieben wandern Bildgrößen sowie WebP- und AVIF-Fassungen mit. Dateien, die in Inhalten verwendet werden, lassen sich nicht mehr umbenennen oder verschieben; bisher zeigten die Inhalte danach auf 404.
- Medien: Der AVIF-Neuaufbau überspringt Bilder, die den Speicher sprengen würden, und hängt nach einem Abbruch nicht mehr am selben Bild. Wissensdatenbank-Einträge erscheinen im Verwendungsnachweis, Theme-Reset und Theme-Wechsel indizieren neu.

## [4.1.5] - 2026-11-15

### Geändert
- Monitoring: Monitor-Seiten rufen die eigene Website nicht mehr bei jedem Aufruf ab. Antwortzeit und Health-Check kommen aus dem Cache (10 Minuten) oder dem stündlichen Cron; „Jetzt messen“ misst frisch mit 2 s Verbindungs-Timeout.
- Updates: Update-Prüfungen für Plugins, Themes und Core werden 6 Stunden zwischengespeichert, Fehlschläge 15 Minuten.
- Frontend: Anonyme Besucher erhalten für das Kommentarformular ein signiertes Token ohne Session (24 Stunden gültig, an den Beitrag gebunden). Beitragsseiten starten keine Session mehr und sind wieder öffentlich cachebar.
- Frontend: Seiten laden schneller. DOMPurify lädt per `defer`, PhotoSwipe nur bei passenden Bildern, `fetchpriority=high` erhält nur das wichtigste Bild, Inhaltsbilder tragen `width`/`height` und ein `srcset` aus den vorhandenen Größen.
- Admin: Der Menü-Editor schreibt die Menüs nur noch bei Abweichungen neu statt bei jedem Aufruf. Schema-Prüfungen der Beitrags- und Seitenmodule laufen einmal statt bei jedem Request, Diagnose, Kategorien, Profilfelder und Einstellungen brauchen weniger Abfragen.
- Login: Nach Fehlversuchen blockiert der Server nicht mehr per `sleep()` bis zu 30 s. Die Wartezeit wird als Freigabezeitpunkt in der Session vermerkt, Konten lassen sich so nicht aussperren.
- Mail: Bestellbestätigungen laufen über die Mail-Warteschlange, SMTP hat einen Timeout. Transaktionsmails wie der Passwort-Reset gehen vor Newsletter und Digests hinaus.
- Löschfristen: Neue Fristen für `mail_queue` (30 Tage), `mail_log` (90 Tage) und `feature_usage` (180 Tage). Seitenrevisionen sind auf 30 je Seite begrenzt.
- Backups: Das Datenbank-Backup streamt die Tabellen, statt sie ganz in den Speicher zu laden. Der Web-Cron hat ein Zeitbudget und eine eigene Sperre für die Mail-Warteschlange.
- Sitemaps: Das Sitemap-Bundle wird mit Sperre und atomar geschrieben, EN-Sitemaps brauchen keine Abfrage je Eintrag mehr. IndexNow blockiert das Speichern nicht mehr.

### Behoben
- Cache: Speichern und „Datei-Cache leeren“ leeren nur noch die Inhalts-Caches, nicht mehr Schema-Flags, Update-Sperre oder fremde APCu-Schlüssel. Bisher lief danach jedes Mal der volle Schema-Abgleich.
- Cache: ETag und Last-Modified hängen an einer seitenweiten Inhaltsversion, es gibt kein 304 mit veralteten Menüs oder Einstellungen mehr. Feed-304 funktioniert hinter Kompression, `uploads/` wird nicht mehr als `immutable` ausgeliefert.
- Medien: Der Neuaufbau von Thumbnails und AVIF endete still nach 5 000 Bildern und läuft jetzt über den ganzen Bestand.

## [4.1.4] - 2026-11-15

### Geändert
- Plugin-API: `PageManager::deletePage()` verschiebt Seiten in den Papierkorb, statt sie direkt zu löschen.

### Entfernt
- SEO: Schalter ohne Funktion sind entfernt: FAQ/HowTo/Review/Event, Pinterest Rich Pins, das doppelte „Breadcrumbs aktiv“ und „Bild-Alt-Texte verpflichtend“.
- Einstellungen: Das nie ausgegebene Feld „Google Analytics / Tag Manager ID“ ist entfernt. Tracking-IDs werden unter „SEO › Analytics“ gepflegt.

### Behoben
- SEO: „Archive/Tags noindex“, „Pagination-SEO“, „Weiterleitung bei Slug-Änderung“, „Self-referencing Canonical“ und „Person / Author“ wirken jetzt.
- Editor: Die Editorbreite für Seiten wirkt. Der Prüfpunkt „Downloads“ gilt auch bei Sammel-Veröffentlichung, beim Wiederherstellen und im Redaktionskalender.
- Editor: Autosave legt keine Slug-Weiterleitungen mehr an. Schlagwörter in Beiträgen und Revisionen wurden bei 500 Zeichen abgeschnitten; die Spalten sind jetzt `TEXT`.
- Formulare: Das Rechen-Captcha scheiterte bei der ersten Absendung jedes neuen Besuchers.
- Sitemaps: EN-Sitemaps beachten `noindex` und fremde Canonicals, die Bild-Sitemap nimmt das Beitragsbild, wenn kein OG-Bild gesetzt ist. Geänderte Sitemap-Einstellungen und live gegangene geplante Beiträge erneuern die gespeicherten Sitemaps.
- Einstellungen: „Beiträge pro Seite“ gilt für Blog sowie Kategorie-, Schlagwort- und Autorenarchiv.
- Admin: „Marketplace anzeigen“ aus sperrt auch die Marketplace-Seiten und blendet die Buttons aus. „Design-Einstellungen“ führt zum Theme-Editor, Zahlungen und Rechnungen prüfen das zugehörige Kernmodul.
- DSGVO: Ein Löschantrag entfernt auch Feed-Digests und das Feed-Abo der Adresse.
- OPcache: Ausschlüsse gelten relativ zur Installation. Bisher wärmte eine Installation in einem Pfad mit `/test/` nichts vor.
- PHP 8.5: Die gebündelten Bibliotheken `melbahja/seo` und `lbuchs/webauthn` rufen kein veraltetes `curl_close()` mehr auf.

### Sicherheit
- Beiträge: „DE → EN kopieren“ prüft den Besitz des Beitrags und verlangt Schreibrecht. Ohne Veröffentlichungsrecht bleiben Termin und Status eines geplanten Beitrags beim Speichern unverändert.

## [4.1.3] - 2026-11-15

### Behoben
- Updates: Update-Prüfung, Doku-Abgleich und Changelog-Link nutzen die neue Repository-Adresse `PS-PhinIT/365CMS.DE`. Die Abrufe an die alte Adresse schlugen fehl, weil der HTTP-Client keinen Weiterleitungen folgt; ein gespeicherter Altwert wird umgestellt.
- Redaktion: „Freigeben“ prüft die Veröffentlichungs-Checkliste, Einreichen den Zustandswechsel. Beim Einschalten von „Veröffentlichung braucht eine zweite Person“ warnt das CMS, wenn weniger als zwei Konten veröffentlichen dürfen.
- Redaktion: Vorschau-Links gibt es nur noch für nicht öffentliche Inhalte. Die Sammelaktion „Entwurf“ erscheint im Verlauf, das Zurückstufen durch Ablauf meldet den Statuswechsel.
- Block-Vorlagen: Mehr als drei Ebenen werden schon beim Speichern abgelehnt, statt im Frontend still zu fehlen. Das Löschen einer Vorlage aktualisiert auch mittelbar verknüpfte Inhalte.
- Ablaufdaten: Ein abgelaufener und wieder veröffentlichter Inhalt läuft erneut ab. Die Einstellung „410 Gone“ gilt auch für Wissensdatenbank-Einträge.
- Medien: Der Papierkorb nimmt AVIF-Fassungen mit, die bisher öffentlich liegen blieben. `<picture>` gibt keine Fassung aus, die älter als das Original ist, und GIFs behalten ihre Animation.
- Medien: Ohne gespeichertes Ergebnis wird die AVIF-Unterstützung einmal geprüft, statt bis zum Speichern der Medien-Einstellungen auszufallen.
- Zahlungen: Eine Verlängerung reaktiviert kein gekündigtes Abo mehr.
- Webhooks: Fehlgeschlagene Testereignisse werden nicht wiederholt, offene Zustellungen an abgeschaltete Empfänger werden aufgegeben.
- Offsite-Backups: Uploads laufen ohne Zeitlimit, versuchen jedes Teil bis zu dreimal und halten die Grenze von 10 000 Teilen ein. Backups, die bei unvollständiger Konfiguration entstanden, werden nachgeholt.
- Papierkorb: Endgültig gelöschte Hub-Sites verlassen den Verwendungsindex der Medien, Freigabeverlauf und Vorschau-Links werden mitgelöscht. Die Seite der Barrierefreiheitserklärung lässt sich nicht endgültig löschen.
- Tabellen: Die Seite „Tabellen“ kann keine Hub-Sites mehr laden, löschen oder umwandeln.

## [4.1.2] - 2026-11-15

Hinweis für Plugin-Entwickler: Tabellen aus Installationen bis 3.5.x tragen die Standardkollation des Servers, neue Tabellen `utf8mb4_unicode_ci`. Eigene JOINs über Textspalten beider Gruppen sollten `COLLATE utf8mb4_unicode_ci` angeben, eine automatische Konvertierung gibt es nicht.

### Behoben
- Datenbank: Der erste Request nach Installation, Core-Update oder „Tabellen reparieren“ öffnete bis zu 152 Datenbankverbindungen und endete nach rund 7 s mit „Too many connections“. Er kommt jetzt mit einer Verbindung aus; 4.0.0 war nicht betroffen.
- Updates: Das Datenbank-Update prüft vor dem Setzen der Schema-Marke alle Feature-Tabellen von v25 und v26 sowie die Pflichtspalten. Fehlende Elemente stehen unter „Admin → Updates“; bisher genügte eine einzige Tabelle.
- Updates: „Datenbank-Update“ und „Tabellen reparieren“ führen die Migrationen auch bei gespeicherter Marke v26 aus und ergänzen fehlende Spalten wie `login_attempts.action` oder `mail_queue.locked_at`.

## [4.1.1] - 2026-11-15

### Behoben
- Entra ID: Nach einer Microsoft-Anmeldung ohne MFA-Nachweis und anschließender lokaler Code-Abfrage gilt die Sitzung weiter als SSO-Sitzung. Bei eingeschränkter lokaler Anmeldung wurden solche Konten bisher sofort abgemeldet und konnten sich nicht anmelden.
- Zahlungen: Interne Fehler bei der Webhook-Verarbeitung werden zurückgerollt und mit 500 beantwortet, sodass Stripe und Mollie erneut zustellen. Bisher blieb die Bestellung offen. Verlängerungen mit abweichendem Betrag oder abweichender Währung sind am Ereignis sichtbar.
- Backups: Der Schalter „Backup-Verschlüsselung“ unter „Backup-Einstellungen“ meldete immer „Keine Berechtigung“.

### Sicherheit
- Konten: Ist die lokale Anmeldung eingeschränkt, kann nur ein Admin die Verknüpfung mit Microsoft trennen. Bisher ließ sich die Sperre durch Selbst-Trennung umgehen.
- Konten: MFA-Zwang und Passwort-Ablauf gelten auch für `update.php` und `orders.php`. API-Tokens und deren Erneuerung werden abgelehnt, sobald MFA-Zwang ohne Faktor, ein abgelaufenes Passwort oder die Sperre der lokalen Anmeldung greift.
- Konten: TOTP-Codes sind für das ganze Prüffenster gesperrt, Backup-Codes und Reset-Links werden atomar eingelöst. Ein Passwort nur aus Leerzeichen umgeht die Richtlinie nicht mehr; der Installer prüft die Zeichenklassen der Standard-Richtlinie.
- Passkeys: Die Anmeldung hat ein Rate-Limit (20 Fehlversuche je IP in 15 Minuten), Challenges gelten höchstens 5 Minuten, Fehlermeldungen sind einheitlich. Die Herkunftsprüfung verlangt die exakte RP-ID oder eine Subdomain.
- Zahlungen: „Bezahlt“ wird nur noch per bedingtem Update gesetzt, ein doppelt zugestelltes Ereignis aktiviert das Abo nicht erneut.
- Offsite-Backups: Die Aufbewahrung löscht nur Backups, die die Installation selbst hochgeladen hat. Fremde Objekte unter demselben Präfix bleiben stehen.
- Redaktion: „privat → veröffentlicht“ verlangt das Freigaberecht, auch in der Sammelaktion. Termin ändern und sofort veröffentlichen im Redaktionskalender verlangen `posts.publish` bzw. `pages.publish`, Kategorien speichern und löschen nur mit `edit_all_posts` oder `manage_settings`.
- Downloads: Unbekannte Zugriffsstufen sperren den Download, statt ihn freizugeben. Der CSV-Export der Download-Statistik entschärft Formeln, die JSON-Konfiguration von Cookie-Manager, Datenanfragen und Marketplace wird mit `JSON_HEX_TAG` ausgegeben.

## [4.1.0] - 2026-11-15

Feature-Release mit Anmeldung über Microsoft Entra ID, einstellbarer Passwort-Richtlinie, MFA-Zwang je Rolle, Freigabe nach dem Vier-Augen-Prinzip, wiederverwendbaren Block-Vorlagen, AVIF-Bildern, Offsite-Backups, ausgehenden Webhooks sowie Online-Zahlung und Rechnungen für Abos.

Hinweise zum Update von 4.0.0: Das Schema steigt auf v26 (elf neue Tabellen, neue Spalten in `users` und `passkey_credentials`); die Anpassung läuft automatisch. Neue Funktionen sind ausgeschaltet oder entsprechen dem bisherigen Verhalten, neu wirkt nur die Passwort-Historie (die letzten 5 Passwörter sind gesperrt). Neue Capabilities wie `security.sso`, `backups.offsite`, `webhooks.manage`, `payments.manage` und `invoices.view` hat zunächst nur die Rolle admin. `posts.publish` und `pages.publish` werden jetzt geprüft; Redakteur und Autor erhalten sie einmalig automatisch, sofern für die Rolle noch nichts gespeichert ist. **Achtung:** Marketplace-Hosts müssen `CMS/marketplace/` vor dem Update sichern und danach zurückspielen, weil der Updater von 4.0.0 das Verzeichnis noch löscht. **Achtung:** Inhaltsbilder stehen in `<picture>` (mit `display: contents`), sobald eine WebP- oder AVIF-Fassung existiert; Theme-Regeln mit `figure > img` greifen dann nicht mehr. Plugins und Themes mit eigenen Statuslisten sollten den neuen Status `pending` als nicht öffentlich behandeln. Nach dem Update einmal unter „Medien → Medien-Werkzeuge“ den Verwendungsindex neu aufbauen.

### Hinzugefügt
- Passwort-Richtlinie: Unter „Einstellungen → Sicherheit“ einstellbar sind Mindestlänge (8 bis 128), jede Zeichenklasse einzeln, Historie (0 bis 24) und Höchstalter (0 bis 730 Tage). Sie gilt für Registrierung, Admin, Mitgliederbereich und Passwort-Reset; Umlaute zählen als Buchstaben.
- Passwort-Richtlinie: Bei abgelaufenem Passwort lässt das CMS nach dem Login nur die Passwortänderung zu. Für Entwickler gibt es den Hook `cms_password_changed` und den Filter `cms_password_policy`, der die Richtlinie nur verschärfen darf.
- MFA-Zwang je Rolle: Konten der gewählten Rollen ohne zweiten Faktor erreichen nach der Anmeldung nur die MFA-Einrichtung, die Sicherheitsseite und das Abmelden. API-Aufrufe erhalten 403 mit `mfa_setup_required`.
- MFA-Zwang: Anerkannt sind TOTP, Passkeys mit User Verification und für die laufende Sitzung eine Microsoft-Anmeldung mit MFA-Nachweis. Der letzte Faktor lässt sich bei aktivem Zwang nicht entfernen, die eigene Rolle ohne eigenen Faktor nicht wählen.
- Entra ID: Anmeldung über OpenID Connect mit PKCE, eingerichtet im neuen Tab „Einstellungen → SSO“ (Capability `security.sso`). Das Client-Secret wird nur verschlüsselt gespeichert, „Verbindung prüfen“ testet Discovery und Token-Endpunkt.
- Entra ID: Die Umleitungs-URI lautet `{SITE_URL}/cms-login/sso/entra/callback`. Nach dem Rücksprung erscheint kurz „Anmeldung wird abgeschlossen“, weil das Sitzungs-Cookie mit `SameSite=Strict` beim Rücksprung nicht mitgesendet wird.
- Entra ID: Optional verknüpft das CMS bestehende Konten, legt neue Konten an (nie mit Rolle admin) und übernimmt Rollen aus App-Rollen oder Gruppen-IDs. Mitglieder verknüpfen und trennen ihr Konto unter „Sicherheit → Microsoft-Konto“.
- Entra ID: Belegt das ID-Token einen zweiten Faktor, entfällt die lokale Code-Abfrage. Neue Hooks `cms_sso_login`, `cms_sso_user_provisioned` und `user_role_changed`.
- Anmeldung: Die Einstellung „Lokale Anmeldung (Passwort, Passkey, LDAP)“ kennt `all`, `disabled_for_linked` und `admins_only`. Lokal begonnene Sitzungen betroffener Konten enden mit der nächsten Anfrage, Admins behalten immer einen lokalen Notfallzugang.
- Medien: Uploads erzeugen auf Wunsch AVIF-Fassungen je Bildgröße (Qualität 1 bis 100, Standard 50). Sie bleiben nur, wenn sie kleiner als die WebP-Fassung sind; Bilder über 25 Megapixel werden übersprungen.
- Medien: „AVIF nachgenerieren“ unter „Medien-Werkzeuge“ ergänzt Fassungen für den Bestand. Bild-, Galerie- und Medien-Text-Blöcke geben AVIF vor WebP aus.
- Medien: Ein Verwendungsnachweis zeigt, wo eine Datei genutzt wird: in Beiträgen, Seiten, Hub-Sites, Downloads, Formularen und Theme-Einstellungen. Die Mediathek erhält Spalte und Filter „ungenutzt“, der Papierkorb warnt vor dem Löschen verwendeter Dateien.
- Redaktion: Neuer Status „Zur Prüfung“ (`pending`). Wer nicht veröffentlichen darf, reicht Beiträge und Seiten ein; Prüfende geben im Bereich „Freigabe“ frei oder geben mit Pflichtbegründung zurück.
- Redaktion: Mit „Veröffentlichung braucht eine zweite Person“ können Autor und Einreichende nicht selbst freigeben, auch nicht als Admin. Dazu kommen der Filter „Zur Prüfung“, die Dashboard-Karte „Ausstehende Prüfungen“, Badges und Benachrichtigungen per Mail.
- Redaktion: Vorschau-Links unter `/preview/<token>` zeigen Entwürfe und eingereichte Inhalte ohne Login. Sie gelten 7 Tage und lassen sich jederzeit widerrufen.
- Block-Vorlagen: Neuer Menüpunkt „EditorJS Block Vorlagen“ (Recht `blocks.reusable`). Bausteine werden einmal gepflegt und über den Block „Vorlagen“ in beliebig viele Beiträge und Seiten eingebunden; Änderungen erscheinen sofort überall.
- Block-Vorlagen: Die Verwaltung bietet Suche, „Verwendet in“ und einen Verlauf der letzten 20 Fassungen zum Wiederherstellen. Vorlagen können Vorlagen enthalten, höchstens 3 Ebenen tief.
- Ablauf und Wiedervorlage: Beiträge, Seiten und Wissensdatenbank-Einträge erhalten ein Ablaufdatum und eine Wiedervorlage (Standard 12 Monate). Abgelaufene Inhalte werden zum Entwurf oder nur markiert und liefern wahlweise 404 oder 410.
- Backups: Neue Seite „Backup-Einstellungen“ mit Offsite-Kopie auf S3-kompatible Speicher (AWS S3, Cloudflare R2, Hetzner Object Storage, MinIO). Kopiert wird nach jedem Backup, Fehlschläge holt der tägliche Cron nach (höchstens 3 Versuche).
- Backups: Offsite-Aufbewahrung nach Anzahl oder Alter. Das zuletzt erfolgreich hochgeladene Backup bleibt immer erhalten.
- Webhooks: Neue Seite „Webhooks“ (Recht `webhooks.manage`) mit Empfängern, Ereignisauswahl, Geheimnis, Testversand und Zustellprotokoll. Zugestellt wird im Cron als signiertes JSON, Wiederholungen nach 1, 5, 30, 120 und 720 Minuten.
- Abos: Online-Zahlung über Stripe und Mollie (auch PayPal), ohne Kartendaten auf dem Server und ohne SDK. Auf Wunsch verlängern sich Abos automatisch; die Schlüssel für Test und Live werden unter „Abos → Zahlungen“ getrennt gepflegt.
- Rechnungen: Rechnungen nach § 14 UStG mit lückenlosem Nummernkreis (Standard `RE-{YYYY}-{NNNNN}`), unveränderlichem PDF und Stornorechnung. Kleinunternehmer, Reverse Charge und Kleinbetragsrechnung werden unterstützt.
- Rechnungen: Sie entstehen bei Zahlungseingang und Verlängerung automatisch und gehen mit PDF per Mail hinaus. Mitglieder laden sie im Mitgliederbereich herunter; die Aufbewahrung beträgt 10 Jahre, eine DSGVO-Löschung setzt einen Sperrvermerk.
- Feeds: „Einstellungen → Feeds → Design“ steuert zusätzlich Schrift, Kartenstil, Bildformat (16:9, 3:2, 4:3, 1:1), Kopfbereich sowie Text- und Hintergrundfarbe. Die Karten haben im Raster gleiche Höhe, Feed-Seiten zeigen keine „Slug“-Zeile mehr.
- Entwickler: Neue Hooks unter anderem `cms_content_submitted`, `cms_content_approved`, `cms_content_returned`, `cms_content_expired`, `cms_reusable_block_saved`, `cms_backup_offsite_uploaded`, `cms_payment_succeeded`, `cms_invoice_created` und die Action `cms_register_media_reference_extractors`.

### Geändert
- Admin-Menü: Neue Gruppe „Bausteine“ im Profil „Klassisch“ mit Block-Vorlagen, Knowledgebase, Hub-Sites, Tabellen und Inhaltsverzeichnis. Die Gruppe „Seiten“ ist in „Beiträge“ aufgegangen, die jetzt „Inhalte“ heißt; eigene Menülayouts bleiben unverändert.
- Medien: Bild-, Galerie- und Medien-Text-Blöcke liefern vorhandene WebP- und AVIF-Fassungen über `<picture>` aus. Bisher wurden WebP-Dateien zwar erzeugt, in Inhalten aber nicht genutzt.
- Medien: Löschen in der Mediathek entfernt auch die erzeugten Größen sowie WebP- und AVIF-Fassungen. Selbst hochgeladene Dateien gleichen Namens bleiben stehen.
- Editor.js: Die öffentliche Ausgabe trägt das Layout über Klassen und `data`-Attribute statt über `style`-Attribute. Theme-Regeln, die bisher am Inline-Style scheiterten, können jetzt greifen; bei `cms-default` ändert sich nichts.
- Updates: Der Updater lässt `CMS/marketplace/` unangetastet und lehnt Update-Pakete ab, die dieses Verzeichnis mitbringen.

### Behoben
- Updates: Das Update-Paket 4.0.0 enthielt Platzhalter-Feeds des Marketplace und überschrieb damit auf 365cms.de die echten Feeds; andere Installationen konnten danach nichts mehr aus dem Marketplace installieren. Das Paket ist ohne `CMS/marketplace/` neu erstellt.
- OPcache: Nach dem Vorkompilieren kam es zu „Cannot redeclare class …“, ausgelöst durch Test-Stubs in Themes. Das Warmup überspringt Test-, Fixture- und `node_modules`-Verzeichnisse sowie Dateien mit bereits deklarierten Klassen.
- Editor.js: Die Werkzeuge Link, Bild und Anhang lösten im Editor CSP-Verstöße aus, weil ihre Bundles `new Function` aufriefen. Die lokal angepassten Bundles kommen ohne aus.
- Editor.js: Unter der Produktiv-CSP blockierte der Browser `style`-Attribute, im Editor fehlten Inhaltsbreite, Innenabstand und Mindesthöhe. Editor und öffentliche Ausgabe kommen ohne `style`-Attribute aus, nur frei gewählte Text- und Markerfarben behalten sie.
- Medien: Die Lightbox umschließt Bilder in `<picture>` als Ganzes, statt das `<img>` herauszulösen und die AVIF- und WebP-Quellen auszuhebeln.
- Editor: Der Beitragseditor bot den Block „Vorlagen“ nicht an. Er steht jetzt unter „Layout & Spezial“.
- Feeds: Die Einstellung „Spalten im Raster“ wird beachtet.
- Theme cms-default: Übersichtsseiten zeigen keine teils erfundenen Lesezeiten mehr. Im Einzelbeitrag folgt die Lesezeit der Einstellung „Lesezeit anzeigen“.

### Sicherheit
- Entra ID: ID-Tokens werden nur mit RS256 und einem Schlüssel aus dem JWKS des Tenants angenommen, `alg=none` und HS256 werden abgelehnt. Aussteller, Zielgruppe, Gültigkeit (120 s Toleranz) und `nonce` werden geprüft, jeder `state` gilt einmal und 10 Minuten.
- Entra ID: `preferred_username` und `upn` dienen nie zur Kontozuordnung. Automatisch verknüpft wird nur bei bestätigter E-Mail (`xms_edov`), erlaubter Domain und genau einem passenden Konto ohne Rolle admin, editor oder author; ein Konto wird nie still übernommen.
- Entra ID: Höchstens 20 fehlgeschlagene Rücksprünge je IP in 15 Minuten, danach 429. Rücksprünge ohne eigenen Start werden abgelehnt, ohne zu zählen; die Session-ID wird nach der Anmeldung erneuert.
- Redaktion: Das Freigaberecht wird serverseitig geprüft, auch im Autosave und in Sammelaktionen. Vorschau-Links nutzen 256-Bit-Tokens, gespeichert wird nur der Hash; ungültige und widerrufene Links liefern einheitlich 404.
- Zahlungen: Als bezahlt gilt eine Bestellung nur nach verifiziertem Webhook (Stripe-Signatur mit 300 s Toleranz, Mollie per Rückabfrage). Jedes Ereignis wird genau einmal verarbeitet, Betrag und Währung stammen aus der eigenen Bestellung.
- Offsite-Backups: Kopiert werden nur verschlüsselte Backups. Der geheime S3-Schlüssel wird verschlüsselt gespeichert und nie angezeigt, private Hosts sind nur nach ausdrücklicher Freigabe erreichbar.
- Webhooks: Erlaubt sind nur HTTPS-Ziele ohne interne Hosts oder private IPs, mit 10 s Timeout und höchstens 64 KB Antwort. Nutzdaten enthalten IDs statt personenbezogener Daten; ein 410 oder 20 Fehlschläge in Folge deaktivieren den Empfänger.

## [4.0.0] - 2026-11-12

Major-Release: Fünf bisherige Plugins sind jetzt Teil des Cores (Formulare, Newsletter, Knowledgebase, Downloads, Feed-Aggregator). Die Administration hat eine neue Seitenleiste mit Menü-Profilen und einen neuen Beitragseditor mit Checkliste und Revisionen; dazu kommen zahlreiche Sicherheitskorrekturen. Die Systemvoraussetzungen bleiben: PHP 8.4.1 oder neuer, MySQL oder MariaDB.

Hinweise zum Update von 3.5.x: **Achtung:** Beim Update von 3.5.x arbeitet noch der alte Updater und ersetzt `plugins/` und `themes/` vollständig; nachinstallierte Plugins und eigene Themes vorher sichern und danach wieder hochladen. Das Schema steigt von v23 auf v25, die Migrationen laufen beim ersten Aufruf, das Datenbank-Update unter „Updates“ hält die Version fest. Der Cron muss mindestens stündlich laufen, weil Newsletter-Versand, Suchindex, Vorschaubilder und Löschfristen daran hängen. **Achtung:** Unter Nginx muss das neue Verzeichnis `/private/` von Hand gesperrt werden (unter Apache erledigt das die `.htaccess`). Den wirksamen Schlüssel für gespeicherte Geheimnisse (`CMS_ENCRYPTION_KEY`, sonst `AUTH_KEY`/`SECURE_AUTH_KEY`) getrennt von Datenbank und Backups sichern; ohne ihn sind verschlüsselte Einstellungen, TOTP-Secrets und Backups nicht mehr lesbar. Wer `CMS_BACKUP_PATH` setzt, verschiebt vorhandene Backups vorher dorthin. **Achtung:** Nach dem Update den Cron-Token unter „Mail-Einstellungen“ neu erzeugen und in externen Cron-Aufrufen anpassen, weil ältere Audit-Log-Einträge ihn im Klartext enthalten. Bestehende Sitzungen und API-Tokens bleiben gültig.

### Hinzugefügt
- Formulare: Teil des Cores (bisher Plugin `cms-contact`) mit Baukasten für 15 Feldtypen, DE/EN, Spam-Stufen und Bestätigungsmail, Ausgabe über den Block „Formular“ und `/contact/<schlüssel>`. Eingänge lassen sich filtern und als CSV exportieren, Mitglieder sehen ihre unter „Kontaktanfragen“.
- Newsletter: Teil des Cores (bisher Plugin `cms-newsletter`) mit Abonnenten, Vorlagen, Kampagnen und Anmeldung unter `/newsletter` per Double-Opt-In. Der Cron versendet in Blöcken (Standard 50, einstellbar 5 bis 1000), jede Mail enthält die One-Click-Abmeldung nach RFC 8058.
- Knowledgebase: Teil des Cores (bisher Plugin `cms-knowledgebase`) mit Editor, Kategorien, 13 Glossar-Paketen als CSV und öffentlichen Seiten unter `/kb` und `/glossar`. Fachbegriffe in Beiträgen und Seiten werden automatisch mit Tooltip verlinkt.
- Downloads: Teil des Cores (bisher Plugin `cms-downloads`) mit Versionen, Zugriffsstufen, Statistik und dem Block „Download“ in vier Layouts. Ausgeliefert wird unter `/download/<slug>` aus dem privaten Speicher, mit Range-Anfragen und einem Abruf-Limit von 30 Abrufen je IP in 60 s.
- Feeds: Der Feed-Aggregator ist Teil des Cores (bisher Plugin `cms-feed`) mit Quellen, E-Mail-Digests, Mitglieder-Abos und OPML-Import; er ist anfangs aus. Der RSS-Feed `/feed` ist einstellbar und hat Varianten je Kategorie, Schlagwort und Sprache.
- Suche: Neue Seite „Suchindex“ mit Neuaufbau im Hintergrund und anonymer Statistik der Suchbegriffe ohne IP-Adresse. Die Seitensuche findet Treffer auch über die Grundform („Häuser“ findet „Haus“) in elf Sprachen.
- Redaktion: Neuer Redaktionskalender mit Monats- und Wochenansicht und Umplanen per Drag & Drop oder Tastatur. Neue Seiten „Letzte Änderungen“ (Zeitleiste der Bearbeitungen) und „Übersetzungen“ (Stand der englischen Fassungen, Übersetzung anlegen).
- Import und Export: Kategorien, Schlagwörter, Medien, Formulare, Seiten, Beiträge, Hub-Sites und Knowledgebase-Einträge lassen sich als ZIP austauschen. Der Import prüft Prüfsummen und zeigt eine Vorschau; Grenzen: 256 MB Upload, 50.000 Einträge, 2 GB entpackt.
- Medien: Je Datei lassen sich Urheber, Lizenz, Quelle, Credit und die Kennzeichnung „KI-generiert“ pflegen, vorbelegt aus IPTC, EXIF und XMP. Bilder zeigen eine Credit-Zeile und Schema.org-Daten; die neue Seite „Medien-Werkzeuge“ erzeugt Vorschaubilder im Hintergrund neu.
- Datenschutz: Neue Seite „Löschfristen“ mit allen automatischen Löschregeln, Probelauf und „Jetzt ausführen“. Eine neue, standardmäßig abgeschaltete Regel kürzt oder entfernt Kommentar-IP-Adressen nach einer Frist.
- Barrierefreiheit: Aus Angaben zu Konformität, Standard und bekannten Mängeln entsteht eine Barrierefreiheitserklärung auf Deutsch (`/barrierefreiheit`) und Englisch. Ein Hinweis erinnert 30 Tage vor der jährlichen Prüfung.
- Admin: Menü-Profile „Klassisch“ und „Strukturiert“, wählbar auch im Installer, sowie ein Menü-Editor für eigene Layouts mit Ziehen und Ablegen, Tastaturbedienung, Gruppen und Kachelseiten. Layouts gelten global oder je Site und lassen sich als JSON exportieren.
- Admin: „MultiSites“ verwaltet mehrere Sites als Admin-Kontext mit Akzentfarbe und eigenen Hostnamen. Über „Plugin-Zuweisung“ erscheinen Plugin-Menüs nur in den gewählten Sites; ohne Zuweisung gelten Plugins für alle.
- Admin: Das Menü „Cache & Wartung“ in der Kopfzeile leert Caches und schaltet den Wartungsmodus. Administratoren sehen Systemhinweise am Avatar, etwa zu fehlgeschlagenem Cron, fehlendem Backup oder verfügbaren Updates; die Systeminfo nennt PHP-Erweiterungen, OPcache und Datenbankversion.
- Beiträge: Neuer Beitragseditor mit Speicherstatus, Einstellungsspalte, SEO-Beschreibung mit Zeichenzähler und Fokusmodus (Strg+Umschalt+F); das Editor.js-Format bleibt gleich. Das Panel „Revisionen“ vergleicht Fassungen blockweise und stellt sie wieder her.
- Core: Die neue Konstante `CMS_PRIVATE_PATH` legt den privaten Speicher fest (geschützte Downloads, Formular-Anhänge, Exporte, Medien-Papierkorb). Ohne Angabe gilt `CMS/private/`; das Verzeichnis bleibt bei Core-Updates erhalten.
- Rechte: 14 neue Capabilities, darunter `manage_trash`, `manage_forms`, `manage_downloads`, `manage_feeds` und `manage_admin_menu`. Redakteure erhalten `manage_trash`, `view_editorial_calendar`, `manage_translations`, `upload_downloads` und `view_form_submissions`; `manage_knowledgebase` und `manage_newsletter` stehen in keiner Standardrolle.
- Entwickler: Neue Erweiterungspunkte `ContentTypes\ContentTypeRegistry`, `EditorJs\EditorJsBlockRegistry` (eigene Blöcke mit Server-Vorschau), `BatchJobService`, `DataRetentionService::registerRule()` und `AdminNoticeService::registerCheck()`. Neue Hooks wie `cms_form_submitted` und `cms_newsletter_subscribed`, neue Filter `cms_download_access` und `cms_member_export_data`.
- Plugins: Einheitliches Layout für Plugin-Adminseiten über die Funktionen `cms_plugin_workspace_open()`, `cms_plugin_workspace_close()` und `cms_plugin_dashboard()`. Die Kurzadresse `/admin/plugins/<plugin>` öffnet die Hauptseite eines Plugins; cms-importer 3.1.0 nutzt das neue Layout.

### Geändert
- Admin: Neues Layout mit heller Seitenleiste, Site-Umschalter und Benutzerbereich am Fuß; „Mein Profil“ und „Abmelden“ sind dorthin umgezogen, die Benachrichtigungs-Glocke entfällt. Plugin-Seiten stehen im Abschnitt „Aktive Plugins“, die Registrierung über `add_menu_page()` bleibt unverändert.
- **Achtung:** „Löschen“ verschiebt Beiträge, Seiten, Medien und Hub-Sites in den neuen Papierkorb, statt sofort zu löschen. Der tägliche Cron leert ihn nach 30 Tagen (0 = nie).
- **Achtung:** Beiträge lassen sich nur noch mit Beitragsbild, Kategorie und einer SEO-Beschreibung von 120 bis 160 Zeichen veröffentlichen oder planen; einen Schalter dafür gibt es nicht. Aktualisierungen veröffentlichter Beiträge, Entwürfe und private Beiträge sind ausgenommen.
- **Achtung:** Je Beitrag bleiben die letzten 30 Revisionen; ältere, auch aus früheren Versionen, entfernt die nächste neue Revision. Scheitert das Sichern einer Revision, wird der Beitrag trotzdem gespeichert.
- **Achtung:** Die Option „E-Mail-Verifizierung für neue Mitglieder erzwingen“ war bisher wirkungslos und wird jetzt durchgesetzt. Neue Konten bleiben bis zur Bestätigung (Link 48 Stunden gültig) `unverified` und können sich nicht anmelden.
- **Achtung:** Fehlversuche bis zur Login-Sperre (3 bis 20) und Sperrzeit (60 bis 3600 s) sind unter „Einstellungen → Sicherheit“ einstellbar. `MAX_LOGIN_ATTEMPTS` und `LOGIN_TIMEOUT` gelten nur noch ohne gespeicherte Einstellung und werden auf diese Bereiche begrenzt.
- Firewall: IPs mit Allow-Regel und angemeldete Konten mit `manage_settings` sind vom Rate-Limit und von automatischen Sperren ausgenommen. Bisher sperrte das Limit Administratoren bei zügigem Arbeiten für eine Stunde aus.
- Backups: Datei-Backups sichern `uploads/`, `themes/` und `plugins/`, aber nicht mehr `assets/`. Beim Wiederherstellen älterer Archive wird `assets/` übersprungen, sodass keine veralteten Bibliotheken zurückkommen.
- Datenbank: Schema v25 mit 32 neuen Tabellen und neuen Spalten in `posts`, `pages`, `site_tables`, `post_revisions` und `page_revisions`. `posts.status` ist jetzt `VARCHAR(20)` statt `ENUM`; neue Tabellen nutzen fest `utf8mb4_unicode_ci`.
- **Achtung:** Theme-Entwickler: Fehlerseiten müssen `error_code` auswerten, Themes mit nur `$errorCode` zeigen weiter 500. Eigene Themes müssen den Hook `main_nav` auslösen, sonst fehlen die Menüpunkte von Downloads, Knowledgebase und Newsletter.
- **Achtung:** Die Pfade `/downloads`, `/download`, `/newsletter`, `/kb`, `/glossar`, `/contact/<schlüssel>` und der Archiv-Slug der Feeds (Standard `/feeds`) gehören dem Core und können mit gleichnamigen Seiten kollidieren.
- **Achtung:** Plugin-Entwickler: `PluginDashboardRegistry::checkCapability()` verweigert unbekannte Capabilities, Bereiche mit erfundenen Rechtenamen sind für Nicht-Admins nicht mehr erreichbar. Routenparameter kommen als `$params` statt über `$_GET['action']` und `$_GET['id']`.

### Entfernt
- **Achtung:** Die Plugins `cms-feed`, `cms-downloads`, `cms-newsletter`, `cms-knowledgebase` und `cms-contact` lassen sich nicht mehr aktivieren. Aktive Exemplare werden deaktiviert, ihre Daten übernommen, alte Admin-Adressen leiten per 301 um.
- **Achtung:** Die globalen Sidebar-Helfer aus `admin/partials/sidebar.php` (etwa `isGroupActive()` und `sidebarTopLevelIcon()`) und `Database::invalidateFeedCache()` sind entfernt. Ersatz für Letzteres ist `FeedService::invalidatePublicFeedCache()`.
- Mediathek: Die nie erreichbaren Aktionen `save_filter_preset` und `delete_filter_preset` sind entfernt.

### Behoben
- Updates: Das Core-Update ersetzt in `plugins/` und `themes/` nur noch die mitgelieferten Ordner `cms-importer` und `cms-default`, alle anderen bleiben erhalten. Die Korrektur wirkt erst bei Updates ab 4.0.0.
- Updates: Während eines Updates liefen Anfragen in eine halb getauschte Installation (Fatal Errors „Class … not found“). Solange `CMS/cache/.update.lock` existiert, antworten Website, Admin, API und Cron mit 503; für Updates per FTP genügt eine leere Datei (höchstens 60 Minuten gültig).
- Core: Fehlerseiten ohne eigenes Template antworteten mit 500, auch die Wartungsseite statt 503; ein frisch entpacktes Vollpaket ohne `config.php` leitet zum Installer. Unter `/api` kommen Fehler als JSON, kritische Updates erscheinen unter „Updates“ als roter Hinweis.
- Core: `SITE_URL_PATH` wird nur noch als Präfix entfernt, Permalinks mit Jahr fangen `/download/…`, `/kb/…` und `/feed/…` nicht mehr ab. Unter PHP 8.5 entstehen keine Deprecation-Meldungen mehr, DNS-Fehler werden nicht mehr als SSRF-Sperre gemeldet.
- Server: `backups/.htaccess` und `logs/.htaccess` enthalten Regeln für Apache 2.2 und 2.4, statt je nach Version 500 zu erzeugen. `logs/` wird vom Update nicht ersetzt; bestehende Installationen übernehmen `logs/.htaccess` von Hand aus dem Paket.
- Mail und Benutzer: Klartext-Mails gingen als HTML hinaus, ohne SMTP kamen Umlaute in Betreff und Absender verstümmelt an. „Benutzer anlegen“ scheiterte im Strict-Mode von MySQL und MariaDB, Administratoren können sich nicht mehr selbst herabstufen oder sperren.
- Backups: Unvollständige und laufende Backups erscheinen mit Status in der Übersicht und lassen sich löschen, zwei Backups in derselben Sekunde überschreiben sich nicht mehr. Die Wiederherstellung erlaubt 250.000 Einträge, 4 GiB je Datei und 32 GiB entpackt.
- Sicherheits-Audit und Dashboard: „Letztes Backup“ erkennt die Backups des Backup-Dienstes, ausgeschaltete Firewall und Anti-Spam werden gemeldet. „Fehlgeschlagene Logins“ zählt nur noch Anmeldungen und MFA-Codes, HTTPS hinter Proxys wird erkannt.
- Editor: Die Blöcke „Download“, „Formular“ und „Button“ fehlten in der Blockauswahl, das „+“ zwischen zwei Blöcken verlor Eingaben. Der Seiteneditor verwarf eine geänderte Seitenvorlage, weil die Felder doppelt im Formular standen.
- SEO: `/en-pages.xml` und `/en-posts.xml` lieferten 404. Eine vom CMS erzeugte `robots.txt` wird bei geänderten Einstellungen neu geschrieben, „Sitemaps generieren“ und „robots.txt schreiben“ scheitern nicht mehr am Sicherheitstoken.
- Inhalte: Der Status „Privat (nur Mitglieder)“ ließ sich nicht speichern, Inhalte im Papierkorb geben jetzt ihren Slug frei. Versendete Newsletter-Kampagnen änderten sich mit ihrer Vorlage, der Abonnenten-Export endete still nach 5.000 Zeilen.
- Theme cms-default: Englische Seiten zeigten deutsche Theme-Texte, Standardmenüs verlinkten nicht vorhandene Seiten wie `/impressum`. Array-Parameter in der Adresse führten im Blog zu Fehler 500.
- Mitgliederbereich: Formulare in Plugin-Bereichen leiten nach dem Absenden mit 303 weiter, Fehlerseiten erscheinen mit Kopf und Fuß. Dashboard-Einstellungen aus dem Admin wirken, Landmarks, Überschriften und Meldungen sind barrierefrei ausgezeichnet.

### Sicherheit
- Host-Header: `Host`, `X-Forwarded-Host` und `X-Forwarded-Proto` landeten ungeprüft in Skript-URLs cachebarer Seiten (Cache-Poisoning). Erlaubt sind nur der Host aus `SITE_URL`, dessen `www`-Variante und Hub-Domains; Weiterleitungs-Header zählen nur hinter vertrauenswürdigen Proxys.
- Verschlüsselung: Gespeicherte Geheimnisse werden authentifiziert verschlüsselt (XChaCha20-Poly1305, ohne libsodium AES-256-GCM) statt mit AES-256-CBC ohne MAC, TOTP-Secrets liegen nicht mehr im Klartext. Neue Konstanten `CMS_ENCRYPTION_KEY` und `CMS_ENCRYPTION_KEYS_PREVIOUS` erlauben einen Schlüsselwechsel.
- MFA: Die Einrichtung verlangt das aktuelle Passwort, eine aktive MFA wird nie ersetzt. Passkeys ohne User Verification verlangen bei aktiver TOTP-MFA den Code; ungültige Codes sind je Konto begrenzt (10 in 15 Minuten, 30 in 24 Stunden).
- Anmeldung: Unbekannte Benutzernamen sind nicht mehr an der Antwortzeit erkennbar. Nach fünf Fehlversuchen in 15 Minuten verzögert ein Limit je Konto jeden weiteren Versuch um bis zu 30 s.
- Registrierung: Eine bereits registrierte Adresse erhält dieselbe Erfolgsmeldung wie eine neue, der Inhaber bekommt einen Hinweis per Mail. Ganz neutral ist die Antwort nur mit erzwungener E-Mail-Verifizierung.
- E-Mail-Adresse: Eine geänderte Adresse gilt erst nach Bestätigung über einen Link an sie. Bestätigungslinks lösen erst per Schaltfläche aus, nicht schon beim Abruf durch Mailfilter.
- Sitzungen: „Überall sonst abmelden“ im Mitgliederbereich und „Überall abmelden“ im Admin beenden alle Sitzungen und API-Tokens eines Kontos. Bisher ließen sich Tokens nur durch eine Passwortänderung entwerten.
- Datenschutz: Der DSGVO-Export enthält keine Zugangsgeheimnisse mehr (MFA-Secrets, Backup-Codes, Tokens, LDAP-DN). Selbstauskunft, DSGVO-Anträge, Bestellungen und Newsletter ordnen Daten nur über eine bestätigte Adresse oder das Konto zu.
- Mitgliederbereich: Nachrichten erreichen keine fremden Konten mehr über einen gleichlautenden Anzeigenamen. Löschantrag und Entfernen eines Passkeys verlangen das Passwort, Profilfelder werden per Allowlist geprüft.
- Installer: Die Sperre griff nicht, wenn die Zugangsdaten per `getenv()` kamen, der Installer war dann ohne Anmeldung erreichbar. „Datenbank bereinigen“ löschte mit dem Präfix `cms_` auch Tabellen wie `cms2_…`.
- Weiterleitungen: Offene Weiterleitungen über Backslash-Pfade im Admin und über `return_to` der Newsletter-Anmeldung sind geschlossen. Neuer Helfer `Security::safeLocalPath()`.
- Konfiguration und Backups: Der Cron-Token wird im Audit-Log maskiert, Kopien von `config/app.php` entstehen nur bei Änderungen mit Rechten `0640`. `CMS_BACKUP_PATH` verlegt Backups aus dem Webroot, sie lassen sich verschlüsseln und werden nur mit passenden Prüfsummen wiederhergestellt.
- Inhalte: Der WordPress-Importer übernimmt nur echte Rasterbilder, keine SVG, und prüft das CSRF-Token. Der Medienimport prüft Dateien wie der Upload, KI-Metadaten und das JSON-LD der Knowledgebase lassen kein Skript mehr durch; aus `cms-downloads` übernommene Dateien wandern in den privaten Speicher.
- Formulare: Die Eingangsbestätigung lässt sich nicht mehr zum Versand fremder Inhalte an beliebige Adressen nutzen (höchstens zwei je Adresse und Stunde). Das Rate-Limit zählt vor der Verarbeitung, die signierte Startzeit gilt 24 Stunden.
- Bibliotheken: DOMPurify 3.4.17, `symfony/mime` 8.1.10 (CVE-2026-45070), `symfony/yaml` und `symfony/serializer` 8.1.11 sowie SunEditor 3.4.3.

## [3.5.6] - 2026-11-08

### Hinzugefügt
- SEO: Neuer Bereich „SEO → Suchmaschinen“ mit IndexNow, Google Search Console, Google Indexing API und Website-Verifizierung. Die Einstellungen lagen bisher verteilt unter Sitemap, Technisches SEO und Analytics; gespeicherte Werte bleiben erhalten.
- Website-Verifizierung: Bestätigungs-Meta-Tags für Google, Bing, Yandex, Seznam, Naver und Baidu. Eingetragen werden kann der Code oder der komplette Meta-Tag aus dem Webmaster-Tool; gespeichert wird nur der `content`-Wert, fremde Meta-Tags werden abgelehnt.
- IndexNow: Schlüsselgenerator in der Oberfläche für hexadezimale Keys mit 16, 32 (empfohlen), 64 oder 128 Zeichen. Die Keydatei `<key>.txt` wird auf Wunsch im Web-Root abgelegt, sonst dynamisch ausgeliefert; die Datei des bisherigen Keys lässt sich entfernen.
- IndexNow: Manuell eingetragene Keys werden nach Protokoll geprüft (8 bis 128 Zeichen, Buchstaben, Ziffern, Bindestrich). Eine Prüfansicht zeigt Key-Quelle, `keyLocation`, Beschreibbarkeit des Web-Roots und Antwortcodes.
- IndexNow: Optionale automatische Meldung (Standard: aus). Gespeicherte, veröffentlichte und indexierbare Beiträge und Seiten werden vorgemerkt und nach der Antwort gesendet, bei übersetzten Inhalten auch die englische URL.
- IndexNow: Der stündliche Cron meldet geplant oder per Massenaktion veröffentlichte Beiträge nach und wiederholt vorübergehende Fehler (Netzwerk, 403, 429, 5xx). Bei 400 und 422 werden die URLs verworfen, dieselbe URL wird frühestens nach 5 Minuten erneut gemeldet.
- IndexNow: Die Warteschlange lässt sich sofort senden oder leeren, das Ergebnis des letzten Laufs wird angezeigt.

### Geändert
- IndexNow: Meldungen gehen als ein JSON-POST an `api.indexnow.org` (je Host, höchstens 10.000 URLs je Anfrage) statt einzeln an jede Suchmaschine. HTTP 202 gilt als Erfolg, bei 400, 403, 422 und 429 wird die Ursache angezeigt.
- IndexNow: Die manuelle Meldung nennt die Zahl ignorierter Einträge (ungültig, doppelt, fremde Domain, über 100 URLs).

### Entfernt
- Sitemap: Die Schalter für den Sitemap-Ping an Google und Bing. Beide Dienste haben den Ping 2023 bzw. 2022 abgeschaltet; die Sitemap-Seite zeigt stattdessen, wo die Index-Datei in den Webmaster-Tools eingereicht wird.

### Behoben
- Editor: `noindex` und `nofollow` ließen sich bei Beiträgen und Seiten nicht speichern. Nicht angehakte Checkboxen werden vom Browser nicht übertragen, fehlende Werte galten als „index, follow“; das SEO-Panel sendet beide Werte jetzt ausdrücklich.
- IndexNow: „Kürzlich veröffentlichte Inhalte melden“ übermittelte auch `noindex`-Inhalte, aber keine englischen URLs. Die Auswahl entspricht jetzt der Sitemap.
- Search Console: Die Property wird beim Speichern geprüft. Erlaubt sind `sc-domain:example.de` und URL-Präfixe, eine reine Domain wird als Domain-Property gespeichert.

## [3.5.5] - 2026-11-08

### Behoben
- Beiträge: Jeder Seitenaufruf setzte über den Aufrufzähler `updated_at` auf die aktuelle Zeit. Beitragsliste, `lastmod` in der Sitemap und `dateModified` zeigten deshalb das Datum des letzten Besuchs.
- Beiträge und Seiten: Das Aktualisierungsdatum ändert sich nur noch, wenn sich Werte tatsächlich ändern. Speichern ohne Änderung, Sammelaktionen auf Einträge mit bereits gesetztem Wert und das Löschen oder Ersetzen von Kategorien und Tags lassen es stehen.
- Datenbank: Eine einmalige Reparatur setzt `updated_at` betroffener Beiträge auf die letzte nachweisbare Autorenänderung zurück (jüngste Revision, sonst Veröffentlichung oder Erstellung). Werte werden nur verringert; der Lauf wird in der Option `posts_updated_at_view_repair` vermerkt.

## [3.5.4] - 2026-10-23

### Hinzugefügt
- Font Manager: Vorhandene TTF- und OTF-Schriften sind als „Legacy-Format“ markiert und lassen sich mit „Als WOFF2 neu laden“ umstellen. Die alten Dateien werden danach gelöscht, Zuordnungen bleiben erhalten.

### Geändert
- Font Manager: Google Fonts werden als WOFF2 statt TTF gespeichert (etwa 25 statt 140 KiB je Schriftschnitt), nur mit den Subsets `latin` und `latin-ext`. Fehlen angefragte Schriftstärken, kommt der ältere Endpunkt zum Einsatz.
- Frontend: Die Primärdatei lokaler Schriften (latin, normal, 400) wird als WOFF2 vorgeladen. Das Font-CSS trägt die Dateizeit als Versionsparameter, wird ein Jahr gecacht und fragt nur die benötigten Schriften ab.
- `.htaccess`: WOFF und WOFF2 werden nicht erneut per Brotli oder Deflate komprimiert, `Expires` gilt auch für TTF und OTF.
- Font Manager: Beim Speichern der Schrifteinstellungen werden die alten Werte mit einer Abfrage statt einer je Option gelesen.

### Behoben
- HTTP-Client: Ein in `headers` übergebener `User-Agent` wurde zusätzlich zum Standardwert gesendet. Jeder Header geht jetzt genau einmal raus, ein ausdrücklich gesetzter ersetzt den Standard.

### Sicherheit
- Font Manager: Lokales Font-CSS wird nur aus erlaubten Eigenschaften neu aufgebaut (`src` nur lokale Dateien, `font-display: swap`). Blöcke mit externen URLs oder unerwarteten Werten werden verworfen.
- HTTP-Client: Header mit Steuerzeichen oder ungültigem Namen werden abgelehnt (Header-Injection).
- Frontend: Font-Pfade aus der Datenbank werden nur unterhalb von `uploads/fonts/` akzeptiert.

## [3.5.3] - 2026-10-23

### Hinzugefügt
- Kommentare: Unter „Kommentare → Aktionen → Bearbeiten“ lassen sich Autorname und Text nachträglich ändern (Recht `comments.moderate`), etwa um sensible Angaben zu entfernen. Der Text wird wie bei neuen Kommentaren mit dem Purifier-Profil `strict` bereinigt (höchstens 5000 Zeichen).
- Kommentare: Status und Datum bleiben beim Bearbeiten unverändert, ohne inhaltliche Änderung wird nichts markiert. Jede Bearbeitung landet im Audit-Log (`comments.edit.*`).
- Theme cms-default: Bearbeitete Kommentare tragen auf der Website den Hinweis „Bearbeitet vom Administrator“ (Klasse `.comment-edited-note`), die Admin-Liste zeigt das Bearbeitungsdatum.

### Geändert
- Datenbank: Neue Spalten `comments.edited_at` und `comments.edited_by`. Bestehende Installationen erhalten sie automatisch, die Schemaversion bleibt v23.

## [3.5.2] - 2026-10-17

Diese Version liefert die Korrektur aus 3.5.1 erstmals über den Core-Updater aus. Version 3.5.1 war nur im Repository erschienen; wer per Updater aktualisierte, blieb auf 3.5.0, wo das Anlegen von Seiten mit HTTP 500 endete.

### Behoben
- Admin: Unerwartete Fehler in Formularaktionen der Verwaltungsseiten (etwa Seiten und Beiträge) führen nicht mehr zur 500-Fehlerseite. Sie werden im Kanal `admin.section_shell` mit Fehlerklasse und Quelle protokolliert und als Hinweis angezeigt.

## [3.5.1] - 2026-10-17

### Behoben
- Seiten: Das Speichern neuer und bestehender Seiten endete mit HTTP 500, wenn die Vorlage keine Zusatzfelder hat (etwa „Standard“). Eine doppelte Prüfung übergab dann `null` an die Metadaten-Kodierung; sie entfällt.
- Seiten und Beiträge: Unerwartete Fehler beim Speichern werden in den Kanälen `admin.pages` bzw. `admin.posts` protokolliert und im Editor als Hinweis angezeigt, statt die 500-Fehlerseite auszulösen. Die Eingaben bleiben erhalten.

## [3.5.0] - 2026-10-14

Feature-Release, das alle Änderungen aus 3.4.01 bis 3.4.25 zusammenfasst. Neu sind die Client-IP-Erkennung hinter Proxy und CDN, cachebare Seiten für anonyme Besucher und viele eingesparte Datenbankabfragen; das Schema bleibt v23.

**Achtung:** API-Tokens, die vor 3.5.0 ausgestellt wurden, werden abgelehnt und müssen über `POST /api/v1/auth/token` neu angefordert werden.

### Hinzugefügt
- Proxy/CDN: Unter „Sicherheit → Firewall → Proxy / CDN & Client-IP“ erkennt das CMS Proxy-Netze von Host-CDNs mit unbekannten Adressen (etwa Hostinger) und bietet sie zur Freigabe mit einem Klick an.
- Proxy/CDN: Grundlage der Erkennung ist die eigene Admin-Anfrage (Markierung „Ihre Anfrage“, Warnung im Sicherheits-Audit). Header-Statistiken fremder Anfragen lösen keine Empfehlung aus.
- SEO: Das X-Profil aus „SEO → Social“ wird als `twitter:site` und zusammen mit der Facebook-Seite im Organisations-Schema (`sameAs`) ausgegeben.
- SEO: Früher gespeicherter Header-Code (`seo_custom_header_code`) ist unter „SEO → Technisch“ sichtbar und lässt sich entfernen.
- Cookie-Banner: Die Akzentfarbe ist einstellbar.
- Datenschutz: Optionale Löschfrist für Aktivitäts- und Audit-Protokoll unter „Sicherheit → Sicherheits-Audit“ (Standard: aus, sonst 90 bis 3650 Tage, täglicher Cron).

### Geändert
- Sessions: Anonyme GET- und HEAD-Anfragen starten keine Session mehr. Ohne `Set-Cookie` bleiben die Antworten für CDN und Reverse Proxy cachebar.
- Sessions: Braucht ein Formular (Kontakt, Kommentar, Login) die Session, startet sie am Ende der Anfrage und die Antwort wird `private`. Admin, Mitgliederbereich, API, Checkout und POST-Anfragen verhalten sich wie bisher; abschaltbar mit `define('CMS_LAZY_SESSIONS', false)`.
- Suche: Kandidaten werden nur mit den Suchspalten geladen, vollständige Zeilen erst für die angezeigten Treffer. Einen FULLTEXT-Index gibt es bewusst nicht, weil er „update“ in Komposita wie „Sicherheitsupdate“ nicht findet.
- RSS-Feed: Der Feed wird 5 Minuten je Sprache zwischengespeichert und bei jeder Änderung an Beiträgen oder Kategorien verworfen (Aufrufzähler ausgenommen).
- `.htaccess`: Fehlende statische Dateien unter `assets/`, `themes/`, `plugins/` und `uploads/` erhalten direkt eine schlanke 404, ohne das CMS zu starten.
- SEO: Die SEO-Analyse liest Einstellungen aus dem Options-Cache statt mit je einer Abfrage (bisher rund 20 je Beitragsseite, etwa 15.000 beim SEO-Audit mit 1.000 Zeilen). SEO-Metadaten werden je Inhalt einmal pro Anfrage geladen.
- Tag-Archive: Unbekannte `/tag/…`-Adressen laden zuerst nur ID und Tag-Feld statt aller getaggten Beiträge samt Inhalt. Die Startseite im Landing-Modus verzichtet auf Blog-Abfragen, die Tag-Wolke nutzt die gezählte Tag-Übersicht.
- Theme: Der Sicherheits-Scan der `functions.php` wird je Dateiinhalt gecacht, der Customizer lädt das aktive Theme nicht mehr doppelt. Die Tag-Übersicht wird einmal je Anfrage ermittelt.
- Aufrufzähler: HEAD-Anfragen, Prefetch sowie Crawler und Monitoring zählen nicht mehr als Aufruf.
- Einstellungen der Auth-Seiten und Schriften kommen aus dem Options-Cache. Der Plattform-Check der gebündelten Bibliotheken läuft nur noch, wenn sich deren `composer.json` ändert.
- Beiträge: Neue generierte Spalten `posts.has_locale_de` und `posts.has_locale_en` mit Indizes. Archiv-, Tag- und Startseiten-Abfragen prüfen die Sprachverfügbarkeit darüber statt per Textlänge je Zeile; bestehende Installationen erhalten die Spalten beim ersten Aufruf.
- Backup: Generierte Spalten werden im Dump ausgelassen.
- Theme-Einstellungen werden mit einer festen Schlüsselliste geladen statt per `LIKE`-Abfrage.
- Hub-Sites: `site_tables.table_slug` wird mit `hub_slug` abgeglichen und eindeutig indiziert. Die Tabellenabfragen kommen ohne `SHOW COLUMNS` und JSON-Vergleich aus.
- Datenbank: 26 redundante Indizes (Präfix eines eindeutigen oder zusammengesetzten Index) entfallen im Schema. Bestehende Installationen löschen sie einmalig, sofern ein abdeckender Index existiert.
- Admin: Die CPU-Messung kommt ohne `sleep(1)` aus.
- Admin: Rund 390 Formular-Labels sind mit ihren Feldern verknüpft, Filter- und Auswahlfelder beschriftet. Icon-Buttons und Dropdown-Schalter haben `type="button"` und deutsche `aria-label`, Oberflächentexte nutzen Umlaute.
- Admin: Dashboard-Links werden aus `SITE_URL` gebildet. Debug-Panel und Editor-Vorschau kommen ohne Inline-Handler bzw. `javascript:`-URL aus.
- PHP 8.4: `fputcsv` und `str_getcsv` erhalten das Escape-Argument ausdrücklich.

### Entfernt
- Theme cms-default: Die wirkungslosen Customizer-Optionen „Mobiles Menü“, „Artikel pro Seite“ (es gilt die Kernoption unter „Einstellungen → Allgemein“), „Anzahl Beiträge auf Startseite“ und „Hero-Artikel Quelle“.
- Theme cms-default: Ein HTML-Prototyp und ein ungenutztes Partial für den Blog auf der Startseite.
- 37 tote private Methoden und ungenutzte JS-Handler. Verwaiste Platzhalterdateien `db-`, `getPrefix`, `prefix` und `default.php` im CMS-Verzeichnis sind gelöscht.

### Behoben
- Beiträge und Seiten: Die Verwaltung schrieb bei jedem Aufruf die Standardkategorien neu, verursachte unnötige Schreibzugriffe und leerte den Feed-Cache. Geschrieben wird nur noch bei Abweichung.
- Installation: Neuinstallationen legten die Tabelle `pages` ohne `title_en` und `content_en` an, der erste Sitemap-Aufbau schlug deshalb fehl.
- Plugin cms-importer: Der Import-Dienst wurde nie geladen, weil die Ladeprüfung eine bereits deklarierte Klasse abfragte. Die seit der Aufteilung fehlenden 34 Methoden für Beitrags- und Seitenimport und die Vorschau sind wiederhergestellt.
- Admin-Module: Fehlerpfade riefen den Logger statisch auf und endeten mit Fatal Error.
- Mail: Die Aktionen für Warteschlange und Graph-Test verloren die Werte `processed`, `sent`, `failed` und `organization`.
- Marketplaces: Einstellungen werden per `INSERT … ON DUPLICATE KEY UPDATE` gespeichert. Die bisherige Prüfung auf null geänderte Zeilen griff nie.
- Hub-Sites: Ungültiges Karten-JSON überschreibt die vorhandenen Karten nicht mehr.
- PDF: Der PDF-Dienst rief eine nicht vorhandene Bereinigungsmethode auf und nutzt jetzt das Purifier-Profil `hub`.
- Sprache: Der Übersetzungsdienst liest die Einstellung `language`; der alte Schlüssel `setting_language` dient als Rückfall.
- Abos: Upgrade-Links in Abo-Hinweisen führen nach `/member/subscription` statt in den Admin.
- Theme cms-default: Tag-Links in Blog, Beitrag, Sidebar, Archiven und auf der Startseite nutzen den Tag-Slug. Eigene und englische Slugs führten ins 404, die Startseite verlinkte auf die Suche.
- Theme cms-default: Newsletter-Formulare zeigten auf die nicht vorhandene Route `/newsletter/subscribe` und hatten kein Label. Sie leiten jetzt mit vorbelegter E-Mail-Adresse zur Registrierung weiter.
- Theme cms-default: Das Fallback-Template zeigt deutsche Datumsangaben und keine Demo-Tags mehr, der Footer-Fallback verlinkt nur vorhandene Seiten.
- Theme cms-default: Die Customizer-Optionen „Inhalts-Layout“ (volle Breite ohne Sidebar), „Zurück-nach-oben-Button“ und „Autor anzeigen“ wirken jetzt.
- Theme: Eine fehlschlagende `is_sticky`-Abfrage entfällt.
- Admin: Die CPU-Messung teilt nicht mehr durch null, die Speicherplatzprüfung wirft keinen Fehler, wenn `disk_*_space()` nicht verfügbar ist.

### Sicherheit
- Client-IP: Neuer `TrustedProxyService`. Ohne Konfiguration gelten nur die offiziellen Cloudflare-Bereiche als vertrauenswürdig; private Netze werden erst mit `private` oder `auto` freigegeben, sodass ein lokaler Proxy keine gefälschten IPs aus `X-Forwarded-For` übernimmt.
- Client-IP: `CF-Connecting-IP` wird nur von Cloudflare-Adressen gelesen, sonst `X-Forwarded-For` von rechts (Rückfall auf `Forwarded`, `X-Real-IP`, `True-Client-IP`). Schlüsselwörter: `auto`, `private`, `cloudflare`, `*`, `off`; die Konstante `CMS_TRUSTED_PROXIES` hat Vorrang vor der Admin-Einstellung.
- Client-IP: Länder-Header wie `CF-IPCountry` werden nur noch von vertrauenswürdigen Proxies übernommen.
- HTTP-Client: Der SSRF-Filter für interne Ziele erkannte IPv4-gemappte und -kompatible IPv6-Adressen (`::ffff:127.0.0.1`), NAT64 (`64:ff9b::/96`) und CGNAT (`100.64.0.0/10`) nicht. Feed- und Update-Dienst nutzen jetzt dieselbe Prüfung.
- Medien: `/media-file` liefert Dateien unter `uploads/import/` nur noch an Admins aus.
- Medien: Der Vergleich privater Mitgliederpfade ignoriert Groß- und Kleinschreibung. Auf Dateisystemen ohne diese Unterscheidung umging `Member/…` die Prüfung.
- API: Access- und Refresh-Token enthalten den Claim `pwf` (Fingerabdruck des Passwort-Hashes). Eine Passwortänderung oder ein Reset entwertet alle Tokens des Kontos.
- API: Tokens ohne `pwf` werden mit `WWW-Authenticate: Bearer error="invalid_token"` und Hinweis auf `POST /api/v1/auth/token` abgelehnt; `POST /api/v1/auth/refresh` nennt den Grund im Feld `error`.
- Mitgliederbereich: Der Regex für verbotene Zeichen beim Umbenennen von Ordnern war ungültig, `../` und `\` waren erlaubt (Pfad-Traversal im eigenen Upload-Bereich). Steuerzeichen werden jetzt ebenfalls abgelehnt.
- Konto: Nach einer Änderung der E-Mail-Adresse erhält die bisherige Adresse einen Hinweis mit maskierter neuer Adresse, Zeitpunkt und IP. Die Änderung steht im Audit-Log.

## [3.4.25] - 2026-10-14

### Hinzugefügt
- Datenschutz: Ein täglicher Cron löscht alte Daten: `page_views` nach 365 Tagen, `core_web_vitals` und `not_found_logs` nach 90 Tagen, Tageslogs nach 30 Tagen. Die Fristen lassen sich über den Filter `cms_data_retention_days` anpassen.

### Geändert
- Datenbank: Laufzeit-Schemaprüfungen laufen einmal je Codestand statt bei jeder Anfrage, die Session-Lebensdauer wird gecacht. Abfragen je Seitenaufruf: Startseite 61 → 15, Blog 63 → 17, 404-Seite 89 → 17.
- Medien: Die Session wird vor dem Datei-Streaming geschlossen. Parallele Anfragen desselben Besuchers warten nicht mehr auf laufende Downloads.

### Entfernt
- Kategorien und Tags: Die wirkungslosen Felder „Farbe“ und „Sofort veröffentlichen“.

### Behoben
- Einstellungen: „Kommentare aktivieren“ und das Feld `robots.txt` unter „Einstellungen → Allgemein“ wurden nicht ausgewertet.
- Kategorien und Tags: Beschreibungen werden gespeichert und nach Validierungsfehlern wiederhergestellt.
- Fatal Errors in Fehlerpfaden von Medienverwaltung, Statusdienst, Systeminfo, Mail-Einstellungen und S3-Backup (falsche Namespaces, fehlende Methoden).
- Admin: Filter und Umschalter der Log-Ansichten funktionierten nicht, weil ihre Inline-Skripte keinen CSP-Nonce hatten.
- Admin und Mitgliederbereich fragen vor destruktiven Aktionen nach, der Bestätigungsdialog hat Dialog-Semantik. Umlaute im Dashboard korrigiert.

### Sicherheit
- Zwei-Faktor: Nach 5 falschen Codes ist erneut das Passwort nötig, zusätzlich gilt ein Limit von 20 Fehlversuchen je IP in 15 Minuten. Eine ausstehende Prüfung verfällt nach 10 Minuten, bereits verwendete TOTP-Codes werden abgelehnt.
- Konto: MFA abschalten, Backup-Codes erneuern, Passkey registrieren und E-Mail ändern verlangen das aktuelle Passwort (höchstens 10 Fehlversuche je IP in 15 Minuten).
- Datenbank: `user_meta` erhält auch bei Neuinstallationen einen eindeutigen Schlüssel auf `user_id` und `meta_key`, Dubletten werden beim Update bereinigt (der jüngste Wert bleibt). Vorher legten MFA-Secrets, Backup-Codes und Profilfelder bei jedem Speichern eine weitere Zeile an.
- Uploads: `uploads/member/`, `uploads/import/` und die Importer-Verzeichnisse `reports/`, `wp_import/` und `wp_import_files/` sind nicht mehr per URL abrufbar. Unter nginx müssen entsprechende Sperrregeln selbst gesetzt werden.
- Importberichte liefert nur noch der Admin aus, mit `CSP: sandbox`.
- Nachrichten: Antworten sind nur noch innerhalb eigener Threads möglich, höchstens 30 Nachrichten je 10 Minuten.
- Installer: Der Debug-Modus ist standardmäßig aus.
- Client-IP: Fünf Dienste ermitteln die IP über `Security::getClientIp()` statt `REMOTE_ADDR`.
- Checkout: Die Abrechnungsart `lifetime` lässt sich im öffentlichen Checkout nicht mehr bestellen; sie wird nur im Admin vergeben.
- Seitentabellen: Der CSV-Export schützt vor Formel-Injection. `cmsAlert()` setzt kein `innerHTML` mehr.
- Suche: Geplante Seiten erscheinen nicht mehr in den Ergebnissen.
- Firewall: Gesperrte IPs erzeugen höchstens einen Protokolleintrag je Regel und Minute statt zwei Zeilen je Anfrage. Neuer Index `idx_ip_created`, die Bereinigung läuft in Blöcken.
- Suche: Höchstens 30 Anfragen je Minute und IP, danach HTTP 429 mit Hinweis.
- 404-Monitor: Pfade werden auf 255 Zeichen begrenzt, die Tabelle auf 20.000 Einträge.
- Web Vitals: Der Limiter arbeitet mit Dateisperre und IP-Kontingent. Bei voller Tabelle werden nur neue Clients abgewiesen.

## [3.4.24] - 2026-10-14

### Hinzugefügt
- 404-Monitor: „CSV exportieren“ lädt das 404-Protokoll im Importformat der Weiterleitungen herunter (bis 20.000 Einträge, je Pfad und Site zusammengefasst, ohne IP-Adresse und User-Agent).
- Weiterleitungen: CSV-Export und CSV-Import (bis 2 MB bzw. 5.000 Zeilen). Zeilen ohne Ziel werden übersprungen, vorhandene Regeln über `redirect_id` oder Quelle und Site aktualisiert, fehlerhafte Zeilen mit Zeilennummer gemeldet.
- SEO-Metadaten: Unter `/admin/seo-meta` lassen sich die SEO-Daten aller Beiträge als CSV exportieren und nach der Bearbeitung wieder importieren. Enthalten sind Meta-Titel und -Beschreibung, Fokus-Keyphrase, Canonical, Robots, Open Graph, Twitter, Schema-Typ, Sitemap und hreflang.
- SEO-Metadaten: Die Zuordnung läuft über `post_id` oder Slug. Titel, Inhalt, Status und Änderungsdatum der Beiträge bleiben unberührt.

### Geändert
- CSV-Importe laufen in einer Datenbank-Transaktion (etwa 2- bis 3-mal schneller) mit erhöhtem Zeitlimit. Teilweise erfolgreiche Importe erscheinen gelb statt rot, deutsche Spaltennamen mit Umlauten werden erkannt.

### Behoben
- Weiterleitungen: Identische Dubletten im Import gelten als unverändert statt als Fehler.

### Sicherheit
- Weiterleitungen: Der CSV-Import lehnt Ziele mit anderen Schemata als HTTP(S) ab, etwa `javascript:`.

## [3.4.23] - 2026-10-14

### Behoben
- Domains: Der `www`-Alias des Hosts aus `SITE_URL` (bzw. die Variante ohne `www`) leitet GET- und HEAD-Anfragen per 301 auf den kanonischen Host um. Als Hub-Domain konfigurierte `www`-Hosts sind ausgenommen.
- Domains: Bisher lief die Seite auf beiden Hosts mit HTTP 200. Medien-URLs zeigten auf `SITE_URL`, die CSP blockierte sie, und Chrome zeigte unter `www.` keine Bilder.
- CSP: `img-src` und `media-src` enthalten den Origin von `SITE_URL`, wenn die Anfrage über einen anderen Host läuft (etwa Hub-Alias-Domains). Bilder und Uploads der Hauptdomain werden dort nicht mehr blockiert.
- `.htaccess`: AVIF wurde als `text/plain` ausgeliefert und wegen `nosniff` vom Browser verworfen. Die MIME-Typen für `.avif` und `.webp` sind jetzt gesetzt, dazu Cache-Regeln für AVIF.

## [3.4.22] - 2026-10-11

### Behoben
- Installation: `CREATE TABLE pages` enthielt `page_template` und `page_meta_json` doppelt, MariaDB und MySQL brachen mit Fehler 1060 ab. Neuinstallationen hatten keine Tabelle `cms_pages`; Seiten, Seitensuche und HTML-Sitemap endeten mit HTTP 500.
- Blog und Autorenseiten: Sehr große Seitenzahlen (`/blog?p=…`, `/author/…?page=…`) führten zu HTTP 500. Die Blog-Übersicht begrenzt auf die letzte Seite, überzählige Autorenseiten liefern wie Kategorie- und Tag-Archive HTTP 404.

## [3.4.21] - 2026-10-09

### Hinzugefügt
- Hub-Sites: Englische Hero- und Meta-Felder sowie Hub-Kacheln haben „Aus DE kopieren“ vor „Mit KI übersetzen“. Die KI übersetzt den aktuellen Inhalt des englischen Felds, also etwa den kopierten deutschen Text; schlägt die Übersetzung fehl, bleibt er stehen.
- Hub-Sites: Kopieren geht nur, wenn deutscher Quelltext vorhanden ist. Tabellen- und Shortcode-Inhalte werden nicht an den Übersetzungsdienst gesendet.
- Seitenvorlagen: Der Seiteneditor bearbeitet in `theme.json` deklarierte Vorlagen und deren validierte Zusatzfelder. Vorlage und Metadaten werden in Seiten und Revisionen gespeichert, stehen beim Rendern als `$page['meta']` bereit und erscheinen im Revisionsvergleich.

### Behoben
- Archive: Englische Tag-Archive bleiben unter `/en/tag` erreichbar, Beitrags-Sidebars nutzen den englischen Tag-Slug.
- Archive: Leere lokalisierte Tag- und Kategoriearchive sowie überzählige `?page=`-Aufrufe in Kategorie-, Tag-, Event- und Speaker-Archiven liefern HTTP 404 statt leerer oder doppelter Seiten.

## [3.4.20] - 2026-10-07

Sammel-Release mit Korrekturen an SEO-Ausgabe, Sitemaps, interner Verlinkung und Barrierefreiheit des Standard-Themes.

### Hinzugefügt
- Theme-Rendering: `ThemeManager::render()` setzt `$GLOBALS['post']` und `$GLOBALS['page']` vor `header.php`, sodass Core-SEO und Hub-Erkennung den aktuellen Inhalt kennen.
- Seitenvorlagen: `PageTemplateService` liest die in `theme.json` deklarierten Vorlagen ein und stellt die Auswahl für die Theme-Auflösung bereit. Die Admin-Felder folgten in 3.4.21.

### Geändert
- `robots.txt` sperrt `/member/`.

### Entfernt
- Sitemaps: Der Ping an Google und Bing.

### Behoben
- SEO: Das Standard-Theme gibt die komplette Core-SEO-Ausgabe aus (Robots, Canonical, hreflang, Open Graph, Twitter, JSON-LD) statt nur `description`. Jede Seite hat einen eigenen `<title>`, bisher stand überall der Website-Name.
- SEO: `noindex` für Fehlerseiten, Suche, Login und Registrierung, Mitgliederbereich, Checkout und Vorschauen unveröffentlichter Inhalte. Plugins können restriktive Robots-Vorgaben nicht lockern.
- SEO: Fehler-, Hilfs-, private und unveröffentlichte Vorschauseiten geben keine öffentlichen Schema- oder hreflang-Angaben mehr aus, Fehlerseiten auch kein Canonical.
- SEO: Canonical behält `?p=N`, Open-Graph- und Twitter-Bilder sind absolut, Titel und Beschreibung der Startseite kommen aus „SEO → Meta“. hreflang deckt DE, EN und x-default ab; JSON-LD enthält Inhaltstitel, `datePublished`, Autor und Sprache.
- Sitemaps: `pages.xml`, `posts.xml`, `plugins.xml`, `images.xml` und `news.xml` lieferten ohne vorherigen Cron-Lauf 404. Das Bundle wird jetzt bei Bedarf erzeugt und nach Speichern oder Löschen von Beiträgen und Seiten verworfen.
- Sitemaps: Enthalten sind nur indexierbare, selbstkanonische URLs, News nur 48 Stunden lang und mit `published_at`. Keine N+1-Abfragen mehr; der Port bleibt erhalten, Pfade werden nicht doppelt kodiert.
- Interne Links: `/blog?category=…` und `/blog?tag=…` leiten per 301 auf das kanonische Archiv. `cms-default` verlinkt Beiträge über den Permalink-Dienst und Archive über `cms_get_archive_url()`.
- Theme cms-default: Die Startseite fragte Tabellen ohne Präfix ab und blieb leer, geplante Beiträge erschienen vorab in Listen. Die Header-Suche hat jetzt ein Ziel.
- Theme cms-default: „Passwort vergessen“ im Legacy-Modus schlug immer fehl und lief ohne Rate-Limit. Es nutzt jetzt den Core-Handler.
- Checkout: Die angekündigte Bestätigung wird versendet, der Drucken-Button funktioniert ohne von der CSP blockierten Inline-Handler.
- Barrierefreiheit cms-default: Ein `<main>`, Sprunglink, Fokusrahmen, benannte Navigationen mit `aria-current`, Untermenüs per Tastatur und eine korrekte Überschriftenhierarchie. Auf den Testseiten meldet axe-core 0 statt 38 Regelverstöße.
- Barrierefreiheit cms-default: Kontraste nach WCAG AA (zu helle Customizer-Farben werden automatisch abgedunkelt), beschriftete Checkout-Felder, Meldungen mit `role` und Rücksicht auf reduzierte Bewegung.

### Sicherheit
- API: `/api/v1/pages/<slug>` liefert Entwürfe, private und geplante Seiten nur mit dem Recht `manage_pages`. `/api/v1/status` nennt die Version nur Admins.
- Sitzungen: Passwortwechsel und -Reset beenden alle anderen Sitzungen. Die Tabelle `sessions` wird gepflegt (Hash der Session-ID) und erscheint im Mitgliederbereich unter „Aktive Sessions“.
- Protokoll: Das Aktivitätsprotokoll speichert keinen Passwort-Hash mehr.
- Rate-Limits: Die Konto- und Token-Limits beim Passwort-Reset zählten nie, weil die Einträge nicht zur Spaltenbreite passten. Sie werden jetzt normalisiert.
- Suche: LIKE-Platzhalter in Suchbegriffen werden maskiert (`cms_escape_like()`).
- Checkout: Höchstens 5 Bestellungen je IP und Stunde, das Land wird nur aus einer festen Liste übernommen.

## [3.4.19] - 2026-10-04

### Entfernt
- Das ungenutzte SunEditor-Stylesheet `suneditor-contents.min.css`; weder Admin, Mitgliederbereich noch Frontend haben es geladen.
- Asset-Diagnose: Die Einträge `symfony/cache` und `msgraph-sdk-php`. Sie zeigten auf einen nicht mehr vorhandenen Ordner.

## [3.4.18] - 2026-10-04

**Achtung:** Ab dieser Version ist PHP 8.4.1 oder neuer nötig, weil die mitgelieferten Symfony-Komponenten 8.1 es voraussetzen. Eine bestehende `config.php` mit `8.4.0` bricht das Update nicht ab und muss nicht angepasst werden.

### Geändert
- Systemvoraussetzung: Neue Konstante `CMS\Version::MIN_PHP = '8.4.1'` und Methode `Version::minimumPhp()` (höherer Wert aus `CMS_MIN_PHP_VERSION` und `MIN_PHP`). Plattformprüfung, Updater, Statusseite und Sicherheits-Audit nutzen sie, Installer und neue `config.php` setzen 8.4.1.
- Bibliotheken: Symfony-Komponenten (Mailer, Mime, Translation, Yaml, Clock, Event-Dispatcher, Serializer und weitere) auf 8.1, Stand Symfony 8.1.8. Polyfills auf 1.43.0.
- Bibliotheken: `symfony/ai-platform` 0.6.0 → 0.14.1, Carbon 3.14.2, LdapRecord 4.0.8, TNTSearch 5.3.0, `firebase/php-jwt` 7.2.1, `doctrine/lexer` 3.0.3.
- PDF: Dompdf 3.1.6, `sabberworm/php-css-parser` 9.5.0, `masterminds/html5` 2.11.0.
- Editor.js 2.31.7: `onChange` greift auch für native `<select>`-Felder. Die Eigenschaften-Auswahlfelder der lokalen Tools laufen zusätzlich in denselben entprellten Abgleich.
- Oberfläche: Tabler 1.6.1 und Tabler Icons 3.48.0 (keine Icons entfernt). `window.tabler.bootstrap` und die Bootstrap-Brücke bleiben verfügbar.

### Behoben
- SunEditor: Aktualisiert von 3.0.5 auf 3.3.3, alle Aufrufer nutzen jetzt die 3.x-API. Bisher brach die Initialisierung ab und es blieb nur die nackte Textarea, etwa im Mitgliederprofil und in Hub-Sites.
- Hub-Sites: Editoren werden einmal je Render-Durchlauf erzeugt, Formularfeld-Editoren bleiben beim Neuaufbau der Kacheln bestehen. SunEditor 3 meldete sonst `E_INIT_FAIL`.

## [3.4.17] - 2026-10-04

### Behoben
- Lokale Schriften: Seit 3.4.13 schrieb jeder Frontend-Aufruf die Warnung `Undefined variable $db` ins Log, und die `<link>`-Tags der lokal gespeicherten Schriften fehlten. Die Datenbankverbindung wird wieder korrekt geholt.

## [3.4.16] - 2026-10-03

**Achtung:** Die `.htaccess` enthält neue `ErrorDocument`-Regeln mit dem Pfad `/index.php`. Bei Installation in einem Unterverzeichnis muss der Pfad angepasst werden.

### Hinzugefügt
- Router: Neue Methode `Router::renderError(int $status, string $title = '', string $message = '')`. Sie rendert für jeden HTTP-Fehlercode die Fehlerseite des aktiven Themes (`<status>.php`, sonst `error.php`, sonst die Core-Seite); 404 läuft weiter über `render404()`.
- Router: `error.php` erhält `$error_code`, `$error_title` und `$error_message`. Fehlerseiten senden `Cache-Control: no-store`, bei 429 und 503 zusätzlich `Retry-After: 120`.
- Router: Leitet Apache einen Fehler per `ErrorDocument` an `index.php` weiter (`REDIRECT_STATUS` 400 bis 599), erscheint die Theme-Fehlerseite statt der Route. API-Pfade sind ausgenommen.
- `.htaccess`: `ErrorDocument` für 400, 401, 403, 404, 405, 408, 410, 413, 414 und 429. Webserver-Fehler, etwa 403 für gesperrte Pfade, erscheinen im Theme-Layout.

### Behoben
- CSRF: Schlug die globale Formularprüfung bei einem normalen POST fehl, erschien die nackte Core-Fallback-Seite. Jetzt kommt HTTP 403 mit Theme-Fehlerseite und dem Hinweis, die vorherige Seite neu zu laden; AJAX-Anfragen erhalten weiter JSON.
- Router: Eine Anfrage mit einer Methode, für die der Pfad keine Route hat (etwa POST auf eine reine GET-Seite), lieferte 404. Jetzt antwortet der Router mit 405 und `Allow`-Header, auch bei öffentlichen Beitrags-URLs.
- Wartungsmodus: Die 503-Seite nutzt die Fehlerseite des aktiven Themes im eigenständigen Modus (`$error_standalone`, `$error_retry_after = 3600`). Das eingebaute HTML bleibt Rückfall.
- Schwere Fehler: `index.php` suchte `error.php` nur in `DEFAULT_THEME`, `cms-default` und `default` und überging das aktive Theme. Jetzt kommt zuerst das aktive Theme zum Zug, mit `$error_code = 500` und `$error_standalone = true`.
- SEO-Metadaten: Bei leerer Sitemap-Priorität schlug im SQL-Strict-Mode jedes Speichern von SEO-Metadaten für Beiträge und Seiten fehl. Leere Werte werden jetzt als `NULL` gespeichert.
- Mitglieder-Beiträge: Entwürfe mit Vorlagen-Metadaten in Listenform ließen sich nicht speichern. Listen werden jetzt wie im Editor als zeilengetrennter Text übergeben.

## [3.4.15] - 2026-10-03

### Hinzugefügt
- Router: Neuer Filter `cms_public_form_persistent_token` (`Router::PUBLIC_FORM_TOKEN_FILTER`). Themes und Plugins melden darüber öffentliche Formulare mit sessiongebundenem Token bei der globalen Formularprüfung an (`['action' => …, 'token' => …]`).

### Geändert
- Sessions: Das PHINIT-Theme nutzt den neuen Filter für den Favoriten-Button mit einer einzigen Token-Aktion. Bisher wuchs die Session mit jedem gelesenen Beitrag; die alte Prüfung `phinit_favorite_<typ>_<id>` bleibt für ältere Theme-Versionen.

### Behoben
- Mitglieder-Beiträge: Speicherte ein Mitglied einen eingereichten Entwurf erneut, gingen alle Felder verloren, die das Mitgliederformular nicht kennt. Betroffen waren Vorlage und Vorlagen-Metadaten, Autorangaben, Zusatzkategorien, geplante Termine und alle SEO-Metadaten.
- Mitglieder-Beiträge: Die neue Methode `PostsModule::saveMemberDraft()` übernimmt diese Werte aus dem Bestand. Meta-Titel und -Beschreibung folgen Titel und Auszug nur, solange sie nicht eigens gepflegt wurden.
- Nachrichten: Eine gelöschte Nachricht blieb im Verlauf sichtbar, nur die Konversationsliste blendete sie aus.

## [3.4.14] - 2026-10-03

Reine Dokumentationsversion ohne Änderungen an der Software.

## [3.4.13] - 2026-10-03

### Hinzugefügt
- API: Bearer-Anmeldung für `/api/*`, aktiviert über `JWT_SECRET` (mindestens 32 Zeichen). `POST /api/v1/auth/token` stellt Access- und Refresh-Token nur für eine angemeldete Session aus (gleiche Herkunft, 10 je Stunde, keine Umgehung von MFA).
- API: `POST /api/v1/auth/refresh` erneuert Tokens (30 je Stunde). Refresh-Tokens gelten nicht als Anmeldung, inaktive Konten werden abgewiesen.
- Doku-Sync: `/admin/documentation` zeigt Nutzern mit `manage_system` eine Karte mit Status und Schaltfläche. Git-Modus ohne Konfiguration, ZIP-Modus mit `CMS_DOCS_SYNC_BUNDLE_SHA256` und `CMS_DOCS_SYNC_BUNDLE_FILES`; optional `CMS_DOCS_SYNC_REMOTE`, `_BRANCH` und `_ZIP_URL`.
- WordPress-Kompatibilität: `wp_register_style/script`, `wp_enqueue_style/script`, `wp_dequeue_*` und `wp_localize_script` laden die Dateien jetzt tatsächlich. Unterstützt werden Abhängigkeiten, `?ver=`, CSP-Nonce und Ausgabe in `head`, `admin_head` oder `body_end`; `javascript:`- und `data:`-URLs sind gesperrt.

### Geändert
- Options-Cache: Neuer `CMS\Services\OptionStore` lädt alle `autoload`-Optionen mit einer Abfrage und merkt sich weitere Schlüssel je Anfrage. Startseite: 58 statt 122 Abfragen (`settings` 10 statt 74), Antwortzeit 36 statt 54 ms.
- Options-Cache: Schreibzugriffe auf `settings` leeren den Speicher automatisch. `get_option()` nutzt ihn und liefert jetzt auch Optionen mit `autoload = 0`.
- Datenbank: Schema v23 mit neuem Index `posts.idx_status_published` für Blog-, Archiv- und Feed-Listen und den Spalten `title_en`, `content_en`, `excerpt_en` in `cms_posts`. Der redundante Index `settings.idx_key` entfällt; die Migration ist idempotent.

### Entfernt
- Das alte Design-Einstellungsmodul samt Ansicht, `PageManager::listPages()` und `cms_default_theme_customizer_get_admin_menu_paths()`.

### Behoben
- Kontaktformular: `POST /contact` und `POST /kontakt` sind registriert. Das Formular von `cms-default` lieferte beim Absenden immer 404.
- Neuinstallation: `/blog` und `/api/v1/admin/posts` lieferten HTTP 500, bis `/admin/posts` einmal aufgerufen war, weil erst dort die englischen Spalten angelegt wurden. Sie gehören jetzt zum Basisschema.

### Sicherheit
- Rate-Limits: `login_attempts` wurde in Datenbank-Serverzeit geschrieben, aber gegen PHP-Zeit geprüft. Bei UTC-Datenbanken zählten Login-, Reset-, Registrierungs-, API- und Kontakt-Limits deshalb nie; die MySQL-Sitzungszeitzone folgt jetzt dem PHP-Offset.
- Die Korrektur der Zeitzone betrifft auch die Zeitfenster von Firewall, Alarmen und Mail-Warteschlange.
- Doku-Sync: Die Liste erlaubter Git-Befehle wird immer angewendet. Vorher endete die Prüfung bei jedem Befehl mit `2>&1` vorzeitig.
- Mitglieder-Plugins: POST-Anfragen an Plugin-Bereiche müssen von der eigenen Site kommen (`Origin`/`Referer`). Mit `'csrf' => 'core'` erzwingt der Core zusätzlich das Token `member_plugin_<slug>`; bestehende Plugins bleiben kompatibel.
- Kontaktformular: Höchstens 5 Nachrichten je IP und Stunde.
- Datenschutz: Die Theme-Option „Google Fonts als Fallback laden“ ist standardmäßig aus. Gespeicherte Werte bleiben erhalten.

## [3.4.12] - 2026-10-03

**Achtung:** Vorhandene Backups `config/app.php.backup.*` bitte nach dem Update von Hand löschen. Ohne `.htaccess`-Schutz (etwa unter nginx) waren sie als Klartext mit Datenbank-Passwort und Schlüsseln abrufbar.

### Hinzugefügt
- Wartungsmodus: Die Option `maintenance_mode` wird jetzt ausgewertet. Besucher erhalten HTTP 503 mit `Retry-After`, `noindex` und der gespeicherten Nachricht, API-Aufrufe JSON.
- Wartungsmodus: Admins, `/admin/*`, Login-, Passwort- und MFA-Routen (auch umbenannte) sowie `/health` bleiben erreichbar.
- Health-Endpunkt: `GET /health` liefert bei aktivierter Option `monitor_health_endpoint_enabled` `{"status":"ok","database":"ok"}`, bei Datenbankfehler HTTP 503, sonst 404.

### Geändert
- Standard-Theme: Cookie-Banner und Kontaktblock laden ihre Optionen mit einer Abfrage statt vier. Die Prüfung auf lokale Schriften läuft einmal je Anfrage.

### Behoben
- Sicherheits-Audit: Die PHP-Prüfung nutzt `CMS_MIN_PHP_VERSION` (8.4) statt fest 8.2.
- Einstellungen: Speichern unter `/admin/settings` ändert in `config/app.php` nur noch `SITE_NAME`, `SITE_URL`, `ADMIN_EMAIL` und `CMS_DEBUG`, statt die Datei neu zu erzeugen. Manuell gesetzte `LDAP_*`-, `JWT_*`-, `SMTP_*`-, HTTPS- und HSTS-Konstanten sowie die Zeitzone bleiben erhalten.
- Einstellungen: Passwörter mit `'` oder `\` in `config/app.php` wurden beim Speichern beschädigt.
- Bestellung: `/order` leitet auf den Checkout `/orders.php` weiter (GET 302, POST 307, Query bleibt erhalten), solange keine eigene `member/order_public.php` existiert. Vorher kam 404.
- Abo-Limits: Die Speicherplatzprüfung las den falschen Wert und verweigerte immer. Limits werden als Ganzzahl verglichen, der Free-Fallback wählt den aktiven Plan `free` bzw. den günstigsten aktiven Plan.
- Mitglieder-Medien: Der erste Upload je Seitenaufruf unter `/member/media` scheiterte mit 403.
- Benutzer: Die Sammelaktion „Löschen“ setzt Konten nur noch auf inaktiv. Endgültig löscht ausschließlich `hard_delete`.
- Abo-Einstellungen: Der Link „Pakete“ zeigt auf `/admin/packages` statt ins 404. Lokale Marketplace-Manifeste nennen die tatsächlichen Versionen (`cms-importer` 3.0.3, `cms-default` 1.0.9).

### Sicherheit
- Konfiguration: Backups von `config/app.php` heißen jetzt `config/app.backup-<Datum>.php`. Mit `.php`-Endung werden sie ausgeführt und geben nichts aus.
- Uploads: Gefährliche Doppelendungen wie `datei.php.jpg` werden blockiert. Gesperrt sind zusätzlich `php7`, `php8`, `pht`, `phps`, `phpt`, `shtml`, `htaccess`, `htpasswd`, `py` und `jsp`.
- Registrierung: Höchstens 5 Versuche je IP in 15 Minuten.
- Reverse Proxy: Neue optionale Konstante `CMS_TRUSTED_PROXIES` (IPs oder CIDR, IPv4 und IPv6). Rate-Limits, Firewall und Audit-Log sahen hinter einem Proxy nur dessen IP, fünf Fehlversuche sperrten den Login für alle.

## [3.4.11] - 2026-10-03

### Geändert
- Frontend: `cms_csp_runtime_tags(true)` lädt DOMPurify (etwa 29 KB) per `defer` und gibt die Trusted-Types-Runtime inline mit Nonce aus. Am Anfang des `<head>` blockiert kein Script mehr das Rendern; Admin und Themes ohne Parameter nutzen weiter die synchrone Variante.
- Frontend: Bis DOMPurify geladen ist, bleiben HTML-Zuweisungen gesperrt.
- OPcache-Warmup: Die Prüfung nach Deploys durchsuchte bei jeder Anfrage alle PHP-Dateien von Core, Themes und Plugins. Sie läuft jetzt höchstens alle 10 Minuten.

## [3.4.10] - 2026-10-02

### Geändert
- Editor.js: Der Renderer gibt Alert-Ausrichtung, Galerie, Embed-Rahmen, Terminal, Code-Tabs, Mermaid, API-Endpoint, Changelog und Pro/Contra mit CSS-Klassen statt Inline-Styles aus. Beim Embed bleibt nur das Seitenverhältnis inline.
- Editor.js: Code-Tabs schalten über `hidden` und `aria-pressed` um. Innere `<header>` in Terminal und Changelog sind `<div>`-Elemente und überstehen so auch das Purifier-Profil `default`.
- Media-Text: Neue Klassen `--image-fit-*`, das Bild trägt `editorjs-media-text__image`. Eckenradius (14px) und Seitenverhältnis (4/3) kommen aus dem CSS.

### Behoben
- Zitate: Der Purifier entfernte das `<cite>` der Quellenangabe, übrig blieb ein nackter Textknoten ohne Styling. Die Profile `default` und `hub` erlauben jetzt `cite`, `hub` zusätzlich `blockquote.class`.
- Media-Text: Die vertikale Ausrichtung ging in jedem Theme verloren, sobald der Purifier Inline-Styles entfernte, weil die Ausrichtungsklassen gegen das kritische CSS unterlagen. Die Selektoren sind jetzt spezifischer.
- Spoiler: Das Aufdecken per `:hover` funktionierte nicht, ein Inline-`color:transparent` blockierte es.

## [3.4.09] - 2026-10-02

Reine Dokumentationsversion ohne Änderungen an der Software.

## [3.4.08] - 2026-09-30

### Behoben
- SEO: Im Browser-Tab standen Rohplatzhalter wie `%sitename% %page% %sep% %title%`. Aus WordPress importierte Meta-Titel sind oft Vorlagen (Yoast `%%title%%`, Rank Math `%title%`) und wurden unverändert ausgegeben.
- SEO: Variablen in beiden Schreibweisen werden aufgelöst (`title`, `sitename`, `sep`, `page`, `excerpt`, `category`, `currentyear` u. a.), unbekannte samt verwaister Trennzeichen entfernt. Das gilt für Meta-Titel, Meta-Beschreibung sowie Open-Graph- und Twitter-Angaben.

## [3.4.07] - 2026-09-30

### Geändert
- Admin: Plugin-Hauptmenüs tragen wieder ein Familienpräfix (`365CMS | …`, `M365 | …`, `PHINIT | …`), sodass zusammengehörige Plugins im Abschnitt „Plugin-Erweiterungen“ nebeneinander stehen. Das mitgelieferte cms-importer 3.0.3 erscheint als „365CMS | WP Importer“.
- Admin-Seitenleiste: Das Präfix erscheint kleiner und gedämpft, der Name bleibt hervorgehoben. Lange Namen brechen um statt abgeschnitten zu werden, der volle Titel steht im Tooltip, auch bei eingeklappter Seitenleiste.
- Plugin-Entwicklung: Hauptmenütitel folgen dem Schema `<Familie> | <Name>`.

## [3.4.06] - 2026-09-30

### Hinzugefügt
- Suche: Parameter `?sort=relevance` (Standard) und `?sort=date` (neueste zuerst; Aliase `relevanz`, `datum`). Die Relevanz gewichtet Treffer im Titel vor Auszug und Häufigkeit im Text, bei Gleichstand gewinnt der neuere Inhalt.
- Suche: Themes erhalten `$sort` und `$total`. Je Typ kommen höchstens 60 Beiträge, 30 Seiten sowie 20 Kategorien bzw. Tags.
- Suche: Plugin-Treffer aus `search_results` werden mit den Core-Treffern gemeinsam sortiert, das optionale Feld `date` ordnet sie bei „Neueste zuerst“ ein. Datierte Treffer stehen dann vor undatierten.
- Theme cms-default 1.0.9: Auswahl für Inhaltstyp und Sortierung im Suchformular, die beim Ändern sofort greift.

### Geändert
- Suche: `/search` findet nur noch Inhalte, die alle Suchbegriffe enthalten, und prüft dabei den sichtbaren Text. Bisher verknüpfte TNTSearch die Wörter mit ODER, und weil das Editor.js-JSON im Index stand, trafen Begriffe wie „Version“ oder „Text“ praktisch jeden Beitrag.
- Suche: Groß- und Kleinschreibung und Akzente spielen keine Rolle, Bindestriche gelten als Leerzeichen, Phrasen in Anführungszeichen bleiben zusammen. Begriffe bis 3 Zeichen müssen am Wortanfang stehen („EWS“ trifft nicht „News“).
- Suche: Platzhalter wie `%` und `_` werden wörtlich genommen. Die Seitensuche nutzt TNTSearch nicht mehr, `SearchService` bleibt für Plugins verfügbar.
- Suche: Plugin-Scopes werden kleingeschrieben verglichen.

### Behoben
- Suche: Ohne Suchbegriff lieferte `/search` alle veröffentlichten Seiten, auch mit `?type=pages`. Jetzt gibt es keine Inhaltstreffer.
- Suche: Der Typ-Filter (`?type=posts`, `pages`, `categories`, `tags` oder Plugin-Scope) zeigt nur Treffer dieses Typs. Deutsche Werte (`beitraege`, `seiten`, `kategorien` …) und `all`/`alle` werden verstanden, ungültige Werte gelten als „alle Typen“.
- Suche: Geplante Beiträge und Entwürfe erscheinen nicht mehr.
- Theme cms-default: Treffer ohne Bild nutzen die volle Breite statt der schmalen Bildspalte. `?q[]=` erzeugt keine Warnung mehr.

## [3.4.05] - 2026-09-30

### Behoben
- Theme cms-default 1.0.8: Eingeloggte Benutzer konnten sich nicht abmelden, weil die Logout-Links ohne CSRF-Token aufgerufen wurden und nur auf `/` umleiteten. Desktop-Leiste und mobiles Menü nutzen jetzt kleine POST-Formulare mit Token, gestaltet wie die bisherigen Links.
- Theme cms-default: Das mobile Menü ließ sich bis 720 px Breite nicht öffnen, weil die Media-Query den Container mit dem Menü-Button ausblendete. Jetzt sind dort nur die übrigen Header-Aktionen ausgeblendet, der Button sitzt rechts.

## [3.4.04] - 2026-09-29

### Hinzugefügt
- Sitemap: Neuer Filter `cms_sitemap_entries`. Plugins melden öffentliche URLs (Pfad relativ zu `SITE_URL` oder absolute URL der eigenen Domain, optional `lastmod`, `changefreq`, `priority`), die in `plugins.xml` landen; der Index `sitemap.xml` verlinkt die Datei.
- Sitemap: Fremde Hosts, andere Schemata, Duplikate und ungültige Einträge werden verworfen, höchstens 10.000 Einträge. „SEO → Sitemap“ zeigt `plugins.xml` im Status, die Prüfung auf defekte Links liest die Datei mit.
- Suche: `/search` zeigt Treffer aus Plugins über den Filter `search_results` (Parameter `$results, $query, $limit, $context`). Treffer brauchen `title` und `url` (eigene Domain oder relativer Pfad), höchstens 50.
- Suche: Bei einem Core-Scope (`?type=posts`, `pages` …) kommen keine Plugin-Treffer hinzu, `?type=<plugin-typ>` zeigt nur die Treffer dieses Plugins.
- Schema.org: Neue Helfer `SeoSchemaRenderer::typeOptionsFor()`, `defaultTypeFor()`, `selectableTypeFor()` und `effectiveTypeFor()`.

### Geändert
- Schema.org: Die Auswahl ist auf ausgegebene Typen begrenzt: Beiträge `Article`, `BlogPosting`, `NewsArticle`; Seiten `WebPage`, `Article`, `Organization`. Gespeicherte Altwerte fallen auf den Standard zurück (Beitrag `Article`, Seite `WebPage`).
- Schema.org: FAQPage und HowTo werden nicht angeboten, weil sie ohne Frage- bzw. Schrittstruktur ungültig wären.
- Plugin cms-importer 3.0.2: Importierte Schema-Typen aus Yoast oder Rank Math werden auf `Article` bzw. `WebPage` abgebildet.

### Behoben
- Externe Links: Jeder Link auf fremde Websites in bereinigtem HTML (Rechtstexte, Landing-Bereiche, Tabellen, Feeds, Plugin-Inhalte) erhielt `rel="nofollow"`. Redaktionelle Inhalte geben externe Links jetzt mit `target="_blank"` und `rel="noopener noreferrer"` aus.
- Externe Links: Nur Nutzerinhalte wie Kommentare (Profile `strict`, `minimal`) erhalten weiter `rel="nofollow ugc"`. Absolute Links auf die eigene Domain gelten als intern, von Redakteuren gesetzte `rel`-Werte bleiben erhalten.
- Editor.js: Der Quellenlink unter Bildern ist nicht mehr `nofollow`.
- Schema.org: Editoren, SEO-Audit und KI-Assistent boten `FAQPage`, `HowTo`, `Person` und `Event` an, der Renderer machte daraus `WebPage`. Beiträge verloren so ihr `Article`-Markup.
- Suche: Nach einem Neuaufbau des Suchindex brachen weitere Datenbankabfragen derselben Anfrage mit „Cannot execute queries while other unbuffered queries are active“ ab. Der Suchdienst stellt danach gepufferte Abfragen wieder her, auch im Fehlerfall.
- Canonical: Bei Installation in einem Unterverzeichnis enthielt die Fallback-Canonical-URL den Pfad doppelt.
- Theme cms-default 1.0.7: Die Suchseite zeigte keine Titel, alle Links führten auf `/blog/`. Seiten, Beiträge, Kategorien, Tags und Plugin-Treffer erscheinen mit Link, Typ, Auszug und Datum, dazu die Trefferzahl.

## [3.4.03] - 2026-09-27

### Hinzugefügt
- Plugins: Einheitliches Design für alle Plugin-Adminseiten (Seitenkopf, Kennzahlen, Karten, Unternavigation, Tabellen, Leerzustände) im Stil der Kernseiten, begrenzt auf `.cms-plugin-admin-content`. Es lädt nach den Plugin-Stylesheets, auch bei Plugins mit eigenem Layout.
- Plugins: Die Helfer `cms_plugin_public_*` für lokalisierte Plugin-Routen (`/en/…`) stellt jetzt der Core bereit. Einzeln verteilte Plugins brauchen keinen gemeinsamen `shared/`-Ordner mehr.

### Behoben
- Theme cms-default 1.0.6: `/tag/<slug>` und `/tag` endeten mit HTTP 500, weil das Template das Tag als Text erwartete, der Router es seit 3.4 aber als Array übergibt. Ältere Aufrufe mit Text oder `?tag=` funktionieren weiter.
- Theme cms-default: Die Übersichten `/tag` und `/kategorie` listen Einträge mit Artikelanzahl und Seitennavigation (auch mit `?q=`). `/kategorie` zeigte bisher „Keine Artikel in dieser Kategorie“.
- Theme cms-default: Links der Seitennavigation werden escaped, `?category=` wird nicht mehr doppelt kodiert.
- OPcache-Warmup: Lief der Warmup mitten in einer Anfrage, brachen Admin-Seiten mit `Class "DashboardModule" not found` oder „Cannot redeclare class“ ab. Er läuft jetzt nach der Antwort und überspringt bereits eingebundene Dateien.
- Plugins: Unterseiten über Pfad-Routen `/admin/plugins/:plugin/:page` zeigten bei Downloads, Forum, Newsletter und Projects nur das Dashboard. Der Router setzt jetzt `$_GET['page']` vor dem Callback.
- Editor.js: Formulare mit Editor.js-Feldern wurden nicht abgeschickt, wenn der Editor sofort speicherte, etwa bei leeren Feldern. Betroffen war unter anderem das Anlegen von Kontaktformularen.

## [3.4.02] - 2026-09-26

Sammel-Release: Admin, Mitgliederbereich und Frontend laufen jetzt unter der Produktiv-CSP. Dazu kommen Analytics mit Einwilligung, mehrere reparierte Bibliotheken und die blockweise KI-Übersetzung.

### Hinzugefügt
- Theme-API: `SEOService::getCurrentSeoPayload()` und `SEOService::getAnalyticsClientConfig()` für Themes mit eigener Head-Ausgabe, dazu `Security::allowCspSources()` über den Hook `cms_csp_prepare`.
- Branding: Mitgelieferte Logos dienen als Standard-Favicons für Frontend, Login und MFA (solange kein `site_favicon` gesetzt ist), Admin und Mitgliederbereich sowie als Standard-Dashboard-Logo.
- Branding: Das globale Website-Logo (`site_logo`) dient als Rückfall für das Bildlogo des Themes und das Organisationslogo im Schema.
- KI-Übersetzung: „Mit AI nach EN übersetzen“ arbeitet Block für Block: erst Titel und Kurzfassung, dann ein Editor.js-Block je Anfrage, der sofort im EN-Editor landet. Auch Dokumente mit mehr als 120 Blöcken laufen nicht mehr in Zeitüberschreitungen.
- KI-Übersetzung: Fortschrittsanzeige („Übersetze Block 3/12 …“), Abbrechen nach dem laufenden Block und Fortsetzen ab einem fehlgeschlagenen oder abgebrochenen Block.
- KI-Übersetzung: Enthält die EN-Fassung schon Inhalte, fragt der Editor, ob blockweise direkt übernommen oder erst komplett übersetzt und als Vorschau geprüft werden soll. `preview_required` bzw. der Ergebnismodus `preview` erzwingen weiter die Vorschau.

### Geändert
- Admin-Seitenleiste: Plugin-Menüs stehen unterhalb aller Kernbereiche (nach „System“) in einem eigenen, alphabetisch sortierten Abschnitt „Plugin-Erweiterungen“. Bisher standen sie mitten im Bereich „System“ hinter „Plugins“.
- Mitgelieferte Erweiterungen: Theme cms-default 1.0.5 und Plugin cms-importer 3.0.1. Die neue Versionsnummer wirkt als Cache-Buster, Browser verwenden keine alten, CSP-inkompatiblen Dateien weiter.
- Editor.js: Die Oberfläche ist komplett deutsch (Toolbox, Suche, Block-Optionen, Tabellen, Listen, Bilder, Zitate, Code und weitere Tools). Deutsche Beschriftungen gibt es auch in „System → AI-Services“ und „SEO“.
- Bibliotheken: Der Autoloader für gebündelte Pakete arbeitet nach PSR-4 über mehrere Verzeichnisse (längstes Präfix zuerst) und lädt Composer-`files`. Die Minimal-Shims für `symfony-contracts` und die PSR-Schnittstellen sind durch die Originalpakete ersetzt.
- Asset-Diagnose: Carbon, Translation, Yaml, Mime, EmailValidator, Mailer, Polyfills und AI Platform werden per Funktionsprobe geprüft statt nur per `class_exists`. Fehlende Abhängigkeiten erscheinen als „Abhängigkeit fehlt“.

### Entfernt
- Assets: Ungenutzte Bundles und Dateien (etwa 128 MB), darunter SimplePie, Grid.js, alte Editor.js-Lader, ungenutzte Tabler- und Tabler-Icons-Varianten, SunEditor-Quelldateien sowie Test- und Entwicklungsordner der Bibliotheken.
- Admin: Zwölf tote Admin-Einstiege, die wegen fehlender Partials mit Fatal Error abbrachen, darunter `backup`, `cms-firewall`, `rbac`, `seo`, `data-access` und `fonts-local`. Die alten URLs leiten auf die aktuellen Seiten um, etwa `/admin/rbac` auf `/admin/roles`.
- Theme cms-default: Die nie geladene Doppelklasse `theme-class.php`.

### Behoben
- CSP: Admin, Mitgliederbereich und Frontend funktionierten unter der Produktiv-CSP nicht. Die CSP verlangt Trusted Types, es gab aber keine Policy, und jede `innerHTML`-Zuweisung (Editor.js, Tabler, SunEditor, PhotoSwipe) wurde blockiert.
- CSP: Eine neue Runtime mit DOMPurify 3.4.16 liefert die `default`-Policy (HTML über DOMPurify, Script-URLs nur von derselben Herkunft, String-zu-Script gesperrt). Dynamisch erzeugte `<style>`-Elemente erhalten den Nonce; Ausgabe über `cms_csp_runtime_tags()`.
- CSP: Rund 800 serverseitige `style="…"`-Attribute in Admin, Mitgliederbereich, Theme, Editor.js-Ausgabe und gespeicherten Inhalten wirken wieder, ohne die CSP zu lockern. Ein Ausgabepuffer wandelt sie in Klassen und einen einzigen `<style nonce>`-Block vor `</head>` um.
- Stylesheets: `<link rel="preload" … onload>` für PhotoSwipe, Editor.js-Inhalte, Hub-Sites, Cookie-Consent und lokale Schriften wurde unter der CSP nie aktiviert. Es sind jetzt reguläre Stylesheet-Links.
- CSP: 304-Antworten senden keinen CSP-Header mehr, gecachte Seiten behalten so ihren ursprünglichen Nonce.
- Tabler: 14 Admin-Skripte nutzen `window.bootstrap` (Modals, Tooltips, `cmsConfirm`), Tabler 1.4 stellt Bootstrap aber nur unter `window.tabler` bereit. Eine Brücke in Admin- und Mitglieder-Footer schließt die Lücke.
- Editor.js: Das Hyperlink-Tool war ein Entwicklungs-Build mit `eval()` und unter der CSP nicht ladbar. PhotoSwipe ermittelt seinen Bundle-Pfad jetzt über `import.meta.url`.
- Theme: `theme.js` wurde doppelt geladen. Versteckte Elemente (Honeypot, SunEditor-Textarea, Importer-Dateifeld, Code-Tabs, Mermaid) nutzen das `hidden`-Attribut, weil die CSP `style="display:none"` ignoriert.
- Assets: Fehlende Grafik für nicht gefundene Plugins ersetzt, verwaiste `sourceMappingURL`-Verweise in Tabler entfernt, SunEditor-Assets mit Cache-Busting. `psr/simple-cache` für den Query-Cache von LdapRecord ergänzt.
- Mail: Der SMTP-Versand brach mit „benötigt egulias/email-validator“ ab. Die Bibliothek (4.0.4 mit `doctrine/lexer` 3.0.2) wird jetzt mitgeliefert, dazu Polyfills für IDN-Adressen ohne ext-intl.
- Carbon 3.11.4 ist erstmals lauffähig (`symfony/clock` und `psr/clock` ergänzt, Verzeichnisstruktur korrigiert). `time_ago()` gibt wieder Texte wie „vor 5 Minuten“ aus.
- Übersetzungen: Mit `symfony/yaml` 8.0.8 werden Sprachkataloge je Domain geladen, statt `default:` zu `default.Key` abzuflachen. Unbekannte Schlüssel gehen ohne Exception direkt in den Rückfallkatalog.
- AI Platform: Symfony AI Platform 0.6.0 hat alle Abhängigkeiten, `Message` und `MessageBag` lassen sich instanziieren.
- MFA: TOTP-QR-Codes fehlten (kaputtes Bild unter `/mfa-setup`, „QR-Code derzeit nicht verfügbar“ im Mitgliederbereich). Sie entstehen jetzt lokal als SVG mit bacon/bacon-qr-code 3.1.1, ohne externen Dienst und ohne GD.
- MFA: Abfrage und Einrichtung nutzen ein eigenes Stylesheet statt rund 20 von der CSP blockierter Inline-Styles und zeigen das Favicon.
- PDF: Bilder der eigenen Installation erschienen nur als Platzhalter. Sie werden jetzt lokal aus `uploads/` und `assets/` eingebettet (PNG, GIF und WebP nur mit ext-gd), externe Bilder bleiben gesperrt.
- Schema: Das Organisationslogo fällt bei leerer Einstellung auf das mitgelieferte 365CMS-Logo statt auf eine nicht vorhandene Datei zurück.
- Analytics: Die unter „SEO → Analytics“ gepflegten IDs (GA4, GTM, Matomo, Meta Pixel) wurden nirgends ausgegeben. GA4 und Matomo laden jetzt nach Einwilligung in „Analytics“, GTM und Meta Pixel nach „Marketing“; Do-Not-Track ist optional.
- Cookie-Manager: Die Analytics-Dienste werden auch ohne Alt-Flags erkannt.
- KI-Übersetzung: Fehlgeschlagene Blöcke werden einmal automatisch wiederholt, außer bei Berechtigungs- und Token-Fehlern (HTTP 401, 403, 405). Abgelaufene Sitzungen starten automatisch neu mit der korrekten Restzahl.
- KI im Editor: Fehlt „SEO mit AI füllen“, weil der Provider für die Editorsprache nicht freigegeben oder nicht bereit ist, nennt die SEO-Card von Beiträgen und Seiten die Ursache. Nutzer mit `manage_settings` erhalten einen Link zu `/admin/ai-settings`.
- KI im Editor: Die Verfügbarkeit richtet sich nach der tatsächlichen Editorsprache, auch beim Inline-Speichern, statt nur nach `$_GET['lang']`.
- KI-Einstellungen: Ein leeres Feld „Erlaubte Sprachen“ fiel still auf `en` zurück und blendete alle KI-Schaltflächen im deutschen Editor aus. Leere Eingaben nutzen jetzt die Standardwerte `de,en`.
- OPcache-Warmup: Nach Deploys kam es zu „Cannot redeclare class …“, weil bereits eingebundene Plugin-Dateien erneut kompiliert wurden; jede Folgeanfrage stürzte wieder ab. Der Warmup überspringt solche Dateien, speichert die Signatur vorher und läuft nach der Antwort.

### Sicherheit
- CSP: Rund 45 Inline-`<script>`- und `<style>`-Blöcke tragen den Request-Nonce. Inline-Event-Handler der aktiven Ansichten sind durch `data-cms-*`-Attribute mit einer Liste erlaubter Funktionen ersetzt.
- CSP: Die Umwandlung von Style-Attributen übernimmt nur Werte mit ausgeglichenen Anführungszeichen und Klammern. Ein manipulierter Wert hätte sonst im gemeinsamen `<style>`-Block folgende Regeln verschlucken und versteckte Elemente sichtbar machen können.
- Editor.js: ReDoS in der URL-Prüfung des Hyperlink-Tools behoben, URLs sind zusätzlich auf 2.048 Zeichen begrenzt.
- `.htaccess`: Backup- und Editor-Dateien (`*.bak`, `*.old`, `*.orig`, `*.swp`, `*.tmp`, `*.dist` …) sowie `.git`, `.svn`, `.vscode`, `.idea` und `.github` werden nicht mehr ausgeliefert.
- `.htaccess`: `vendor/` ist komplett gesperrt. Unter `assets/` werden PHP-Dateien, Paket-Metadaten, Serializer-Caches und versteckte Dateien nicht mehr direkt ausgeliefert.
- Analytics: IDs werden vor der Ausgabe streng geprüft (GA4 `G-…`, GTM `GTM-…`, Meta Pixel und Matomo-Site-ID numerisch, Matomo-Adresse nur HTTPS). Ungültige Werte unterdrücken das Snippet.
- Analytics: Die CSP öffnet sich nur für die Hosts der konfigurierten Anbieter. Es gibt keinen Inline-Tracking-Code und kein `<noscript>`-Tracking, freier Custom-Code wird nicht ausgeführt.
- KI-Kontingent: Blockweise Läufe zählen als eine Tagesanfrage je Benutzer. Die erste Anfrage öffnet eine serverseitige Sitzung (30 Minuten, gebunden an Benutzer, Inhaltstyp und Zielsprache, höchstens 121 Anfragen plus 10 Wiederholungen).
- KI-Kontingent: Folgeanfragen reservieren weiter Zeichen und Provider-Aufrufe und dürfen nur einen Block enthalten. Manipulierte oder abgelaufene Sitzungen werden mit `chunk_session_invalid` abgelehnt und protokolliert.
- PDF: Der Font-Cache liegt im gesperrten `cache/dompdf` statt im öffentlichen `data/cache/dompdf`.

## [3.4.01] - 2026-09-12

### Geändert
- Rollen und Rechte: Rechte lassen sich über beschriftete Schalter „Erlaubt“ und „Nicht erlaubt“ setzen, die ganze Schalterfläche ist anklickbar. „Standardrechte wiederherstellen“ setzt leer gespeicherte Rollenrechte auf die vorgesehenen Standardwerte.

### Behoben
- Rollen und Rechte: Beim Speichern der Berechtigungsmatrix entstanden doppelte Einträge (etwa für `manage_users`), das Speichern scheiterte am eindeutigen Schlüssel.
- Beiträge: Administratoren und Redakteure sehen alle Beiträge, andere Rollen im Admin nur eigene. Die Beitragsstatistiken verwenden denselben Umfang.
- Medienauslieferung: Ein fehlerhafter Regex im Dateinamen-Filter erzeugte die Warnung `preg_replace(): Unknown modifier ']'`.

### Sicherheit
- Beiträge: Serverseitige Eigentümerprüfung bei Aufruf, Speichern, Löschen und Sammelaktionen. Rollen ohne globales Beitragsrecht können fremde Beiträge nicht mehr über manipulierte URLs oder Formulardaten ändern oder löschen.

## [3.4.00] - 2026-09-05

Feature-Release mit den KI-Funktionen im Admin-Bereich: Übersetzung sowie SEO- und Inhaltsentwürfe, gesteuert über Richtlinien und Kontingente. Frontend, Themes und Mitgliederbereich erhalten keine KI-Route und kein KI-Asset. Das Update-Verfahren prüft Pakete jetzt verpflichtend, das Datenbankschema steigt auf v22.

### Hinzugefügt
- KI: Provider und Modelle können das Betriebsprofil „Alle Funktionen“ nutzen. Es umfasst alle aktivierten Provider-Bereiche, umgeht aber weder globale Funktionen, Rollenrechte, Sprachfreigaben, Kontingente noch Beta- und External-Egress-Freigaben.
- KI: Atomare Tages- und Monatskontingente (UTC), höchstens zwei Wiederholungen und ein Rückfall auf andere Provider nur nach Richtlinien- und Kontingentprüfung. Die Zustandsprüfung der Provider sendet keine Inhalte.
- Updates: Installer und Admin-Updater zeigen installierte und angestrebte Core- und Schemaversion an. Das Schema lässt sich idempotent und ohne Inhaltsänderung aktualisieren.

### Geändert
- Datenbank: Schema v22 mit der Tabelle `ai_quota_usage` für Neuinstallationen und bestehende Systeme.
- Updates: Beim Austausch des Core bleiben `config/`, Uploads, Cache, Logs und Backups erhalten.
- KI: Das JavaScript der KI-Verwaltung liegt CSP-konform in eigenen Dateien.

### Behoben
- KI: Live-Modelle verarbeiten Editor.js-Übersetzungen in Paketen mit höchstens 2.400 Zeichen oder 12 Segmenten. Unvollständige oder unlesbare Antworten lösen Wiederholung und Rückfall aus, statt den Lauf abzubrechen; indexierte Antwortobjekte werden zurücksortiert.
- Laufzeit: Warnungen im Produktivbetrieb beseitigt (Regex-Trennzeichen für Landing- und Theme-Pfade, MariaDB-kompatible Tabellenprüfungen, Standardwerte für Zitate im Editor.js-Normalizer). Beitrags- und Seiteneingaben sowie CSRF-Tokens werden strikt auf skalare Werte geprüft.
- Plugins: Mehrfaches Einbinden über abweichende Pfade (Deployment, Groß- und Kleinschreibung) führte zu `Cannot redeclare`-Fatals. Die Klassendateien brechen jetzt nach einer Prüfung vorzeitig ab.
- Beitragseditor: Nicht skalare Editor.js-Blockwerte erzeugten beim Auszug die Warnung `Array to string conversion`.

### Sicherheit
- KI: Eine Laufzeit-Richtlinie erzwingt Funktions-, Provider- und Editor.js-Bereiche sowie Beta- und External-Egress-Freigaben. Cloud-Provider brauchen HTTPS, Ollama ist auf eine feste Liste interner Hosts beschränkt.
- KI: Übersetzungen werden serverseitig erneut bereinigt, Prompt-Vorlagen sind unveränderlich. Beim Löschen eines Providers werden seine Secrets entfernt, auch solche aus älteren Versionen.
- KI: Provider-Aufrufe werden je Paket, Wiederholung und Rückfall gezählt, HTTP 429 und 5xx bleiben für die Wiederholungsentscheidung erhalten. Sprachfreigaben für SEO- und Inhaltsentwürfe werden erzwungen.
- KI: Die Oberfläche zeigt nur Funktionen, deren Richtlinie, Secret und Endpunkt bereit sind.
- Updater: Installationsweite Sperre gegen parallele Läufe, verpflichtende SHA-256-Prüfung, DNS-Pinning gegen Rebinding, Cache-Leerung und eine erhaltene Wiederherstellungskopie bei teilweisem Rollback.
- Schema: Schema-Marker lassen sich weder über den Admin-Updater noch über den Migrationspfad zurücksetzen und werden erst nach Prüfung von `ai_quota_usage` bestätigt.

## [3.3.81] - 2026-09-05

### Hinzugefügt
- AI: Der Content Creator ist als geschützter Admin-Arbeitsablauf verfügbar. Aus einem redaktionellen Briefing und optionalem Kontext entstehen Kurzfassungen, Gliederungen oder CTA-Varianten als Entwürfe zur Prüfung.
- AI: Für den Content Creator greifen Feature- und Provider-Freigaben, CSRF-Schutz, Schutzregeln gegen Prompt-Injection, Eingabegrenzen und sparsame Audit-Metadaten über `AiService`. Ergebnisse werden weder automatisch gespeichert noch veröffentlicht.

## [3.3.80] - 2026-09-05

### Hinzugefügt
- AI: Der Seiten- und Beitragseditor hat die Aktion „SEO mit AI füllen“. Aus den freigegebenen Haupttext-Blöcken entsteht ein ungespeicherter Entwurf für Kurzfassung, Fokus-Keyphrase, Keywords, Meta-, Open-Graph- und X-Texte, Twitter Card, Schema-Typ, Sitemap und Robots.
- AI: Dokumenttitel, Slug, Canonical-, Bild- und hreflang-Felder werden von „SEO mit AI füllen“ nie überschrieben. Berechtigungen, CSRF, Größenlimits und eine feste Liste erlaubter Felder greifen.

## [3.3.79] - 2026-09-05

### Geändert
- AI-Übersetzung: Große Artikel gehen in geordneten Teilen an den Provider (höchstens 3.500 Zeichen und 20 Segmente je Teil). Anfrage und JSON-Antwort bleiben so unter den Modellgrenzen; Blockreihenfolge und Vorschau bleiben erhalten.
- AI-Übersetzung: Route und Browser warten jetzt bis zu fünf Minuten auf das Ergebnis. Bisher brach der Browser pauschal nach 45 Sekunden ab.

## [3.3.78] - 2026-08-23

### Behoben
- Editor: Stehen mehrere Editor.js-Instanzen in einem Formular, wird das Formular erst abgeschickt, wenn alle Editoren gespeichert haben. Vorher konnte ein zweiter Editor, etwa für eine Beschreibung, mit einem veralteten Wert übermittelt werden.

## [3.3.77] - 2026-07-28

### Behoben
- Editor: Bildquellen werden im Browser und auf dem Server nur als absolute HTTP(S)-Adresse angenommen und im Frontend als Zeile „QUELLE ↗“ nach der Bildunterschrift ausgegeben.
- Theme cms-phinit: Einzelbilder verschwanden im Frontend, weil ein Notfall-Fallback das Bild-HTML maskierte. Das ist behoben.
- Editor: Die Block-Zwischenablage übernimmt jetzt auch Zuschnitt-Einstellungen, nutzt keinen veralteten Zwischenspeicher mehr und meldet vollständige und teilweise Einfügeerfolge korrekt.
- Editor: Nicht unterstützte Breiten beim Trennstrich und Maximalhöhen bei Bildern werden einheitlich auf die nächste vorhandene Stufe gerundet.

### Sicherheit
- Theme cms-phinit: Der Notfall-Sanitizer für Inhalte arbeitet jetzt DOM-basiert mit einer Allowlist. Bilder, Bildunterschriften und Quellenlinks bleiben sichtbar, `javascript:`-Adressen ohne Anführungszeichen und Event-Attribute werden entfernt.
- Der Cache des HTML-Purifiers wird nach der Erweiterung der erlaubten Linkattribute über eine neue Definitionsrevision neu aufgebaut.

## [3.3.76] - 2026-07-28

### Hinzugefügt
- Editor: Der Zitat-Block bietet vier Designs zur Auswahl: Balken (Standard), Karte, Minimal und Anführungszeichen. Die Auswahl erfolgt in den Block-Einstellungen und wird serverseitig geprüft und gerendert.
- Editor: Jeder Block lässt sich über den Menüpunkt „Block kopieren“ als ganzer Block kopieren und in einem anderen Editor-Bereich einfügen. Mehrere markierte Blöcke kopiert man mit Strg/Cmd+C; Typ, Daten und Einstellungen wie Anker, Einzug und Ausrichtung bleiben erhalten.
- Editor: Der Einzelbild-Block hat das Feld „Quellwebsite (URL)“. Erlaubt sind nur absolute HTTP(S)-Adressen; im Frontend erscheint nach der Bildunterschrift ein externer Link „QUELLE ↗“ (neuer Tab, `nofollow`).

### Geändert
- Editor: Der Balken im Standard-Zitatdesign ist dünner und dezenter. Er nutzt Theme-Variablen und passt so auch im Dark Mode.

### Behoben
- Editor: Der Trennstrich blieb unabhängig von der Einstellung ein mittiger Strich mit 25 % Breite. Ein eigenes Werkzeug ersetzt den bisherigen Delimiter; Stil, Breite (8 bis 100 %) und Dicke (1 bis 6 px) werden gespeichert und im Frontend auch ohne Inline-Styles dargestellt.
- Editor: Breite, Ausrichtung und Skalierung des Bilder-Blocks hatten im Frontend kaum Wirkung. Die Optionen werden jetzt zuverlässig gespeichert und über Klassen umgesetzt: „Normal“ zeigt die natürliche Bildbreite, „Breit“ bis 1000 px, „Strecken“ 100 %.
- Editor: Fett, Kursiv, Links und andere Inline-Formate im Zitat-Text gingen beim Speichern verloren. Zitat-Text und Quelle erlauben jetzt dieselben Inline-Formate wie der Absatz-Block.
- Editor: Formatierter Text aus der Zwischenablage ließ sich nicht in Zitat-Text oder Quelle einfügen, nur reiner Text kam an. Das Einfügen funktioniert jetzt wie bei Absätzen und Überschriften.
- Editor: Die Block-Zwischenablage verwirft keine Zuschnitt-Daten mehr und meldet Teilerfolge korrekt. Ein veralteter Zwischenspeicher kann beim späteren Einfügen von Bildern keinen alten Block mehr einsetzen.
- Editor: Breiten beim Trennstrich und Maximalhöhen bei Bildern werden auf die unterstützten Stufen gerundet.

### Sicherheit
- Theme cms-phinit: Schlug die Initialisierung des HTML-Purifiers fehl, wurde Bild-HTML im letzten Fallback komplett maskiert und Einzelbilder verschwanden. Der Fallback nutzt jetzt einen DOM-basierten Allowlist-Sanitizer, der sichere Bild- und Link-Auszeichnung erhält und `javascript:`-Adressen sowie Event-Attribute entfernt.

## [3.3.75] - 2026-07-27

### Hinzugefügt
- Kommentare: Im Papierkorb gibt es den Button „Papierkorb leeren“, der alle Kommentare im Papierkorb nach Bestätigung endgültig löscht. Er erscheint nur mit Löschrecht und nur, wenn der Papierkorb Einträge enthält.

## [3.3.74] - 2026-07-27

### Hinzugefügt
- Rechtstexte: In den Website-Funktionen gibt es den Schalter „Magazin / Blog / News“ mit Feldern für Name und Anschrift eines Verantwortlichen nach § 18 Abs. 2 MStV. Ist er aktiv, ergänzt die Impressum-Vorlage einen entsprechenden Abschnitt (ohne Anschrift wird die Firmenanschrift verwendet).

### Geändert
- Rechtstexte: Die Vorlagenversion des Impressums ist jetzt 2026.07.27.

### Entfernt
- Rechtstexte: Die Impressum-Vorlage enthält den Hinweis auf die EU-Streitschlichtung (OS-Plattform, seit 20.07.2025 abgeschaltet) samt Passus zur Verbraucherschlichtung nicht mehr. Das zugehörige Feld zur Teilnahme an Streitschlichtungen ist entfallen.

## [3.3.73] - 2026-07-27

### Behoben
- Kommentare: Die Sammelaktion „Endgültig löschen“ reagierte gar nicht, wenn der Bestätigungsdialog einen Fehler warf. Jetzt wird der Fehler in der Browser-Konsole protokolliert und der native Bestätigungsdialog des Browsers übernimmt.

## [3.3.72] - 2026-07-27

### Hinzugefügt
- Tabellen: Spalten und Zeilen im Tabellen-Editor lassen sich per Drag & Drop neu anordnen.
- Hub-Sites: Kacheln im Hub-Site-Editor lassen sich per Drag & Drop verschieben, alternativ per Auf- und Ab-Button mit der Tastatur.

## [3.3.71] - 2026-07-18

### Geändert
- Theme cms-phinit: Das Kategorie-Badge im Vorschaubild der Startseiten-Karten sitzt jetzt bündig und eckig oben links, ohne Abstand, Rundung, weißen Rand und Schatten.

## [3.3.70] - 2026-07-18

### Geändert
- Theme cms-phinit: Der Text des Badges `[UPDATE | dd.MM.YY]` in Beitragsdetails ist dunkler goldfarben (`#8a5a05`). Im Dark Mode bekommt das Badge einen warmen hellen Hintergrund, damit der Text lesbar bleibt.

## [3.3.69] - 2026-07-18

### Geändert
- Theme cms-phinit: Lesezeit- und Update-Badge im Headerbild von Beitragsdetails sind jetzt eckig und schließen ohne Abstand an den Bildrändern ab: Lesezeit oben links, Update-Badge unten rechts. Das gilt für alle Bildschirmgrößen und den Dark Mode.

## [3.3.68] - 2026-07-18

### Behoben
- Theme cms-phinit: Die Lesezeit steht wieder oben links im Headerbild von Beitragsdetails, das `[UPDATE]`-Badge getrennt davon oben rechts. Der Badge-Text nutzt in beiden Farbschemata die goldene Akzentfarbe.

## [3.3.67] - 2026-07-18

### Hinzugefügt
- Theme cms-phinit: Das `[UPDATE]`-Badge erscheint auch im Headerbild der Beitragsdetails neben der Lesezeit, in allen drei Beitragsvorlagen. Es wird nur angezeigt, wenn das Aktualisierungsdatum gepflegt ist; ohne Lesezeit steht es allein an derselben Stelle.

## [3.3.66] - 2026-07-18

### Hinzugefügt
- Updates: Ein versionsgeführter Datenbank-Updater bringt bestehende Installationen auf den aktuellen Schema-Stand. Er liest installierte Core- und Schema-Version, verweigert automatische Downgrades, führt nur die bestehenden idempotenten Migrationen ohne Datenlöschung aus und schreibt die Versionen erst nach Erfolg fort.
- Updates: `CMS/update.php` startet den Updater im Browser (nur für Administratoren mit Recht `manage_settings`, mit CSRF-Schutz) oder auf der Kommandozeile mit `php update.php --status`, `--dry-run` oder ohne Parameter.

### Geändert
- Installer: Der Update-Schritt des Installers nutzt jetzt denselben Updater. Neuinstallationen speichern ihren Core- und Schema-Stand sofort.
- Datenbank: Schema- und Migrationsverwaltung verwenden die gemeinsame Schema-Version v21.

## [3.3.65] - 2026-07-18

### Behoben
- Theme cms-phinit: Die Startseite blieb ohne Beiträge, wenn die Datenbank die Spalte `content_updated_at` noch nicht hatte. Bei ausstehender Migration laden die Listen jetzt normal, nur das Update-Badge bleibt leer.
- Theme cms-phinit: Das Badge trägt im Deutschen die Beschriftung `[UPDATE]`.

## [3.3.64] - 2026-07-18

### Hinzugefügt
- Seiten und Beiträge: Das optionale Feld „Aktualisierungsdatum“ wird unabhängig vom automatischen Änderungsdatum von Hand gepflegt. Nur wenn es gesetzt ist, zeigen Detailseiten einen Hinweis und die Startseite ein dezentes „Update“-Badge (auch bei ausgeblendeten Karten-Metadaten).
- Beiträge: Die Checkbox „Als neuen Beitrag behandeln“ setzt das Veröffentlichungsdatum auf das Aktualisierungsdatum. Der Beitrag rückt so auf Startseite, Archiv, Sitemap und im RSS-Feed wieder nach oben; ohne Aktualisierungsdatum wird die Aktion abgewiesen.

### Geändert
- Datenbank: Seiten und Beiträge erhalten die Spalte `content_updated_at`. Das Feld wird in Revisionen gespeichert und verglichen.
- Beiträge: Automatische Weiterleitungen bei Slug-Änderungen verwenden nach „Als neuen Beitrag behandeln“ bei datumsbasierten Adressen das neue Veröffentlichungsdatum als Ziel.

## [3.3.63] - 2026-07-18

### Behoben
- Theme cms-phinit: Auf der Startseite verlinkte der Autorenname immer auf die interne Autorenseite, auch wenn eine Website für den alternativen Autor hinterlegt war. Artikel-Liste und Kachel-Grid verwenden die Website jetzt wie die Beitragsseite.

## [3.3.62] - 2026-07-13

### Hinzugefügt
- Beiträge: Unter dem alternativen Autoren-Anzeigenamen gibt es das Feld „Website des alternativen Autors“ (nur HTTP- oder HTTPS-Adressen). Ist es gefüllt, öffnet der Autorenname diese Website in einem neuen Tab statt der internen Autorenseite.
- Theme cms-phinit: Autorbox, Beitragskopf, Artikelkarten und Startseiten-Grid berücksichtigen die Website des alternativen Autors.

### Geändert
- Datenbank: Beiträge erhalten die Spalte `author_display_url`. Sie wird in Revisionen gespeichert und im Vergleich angezeigt.

## [3.3.61] - 2026-07-06

### Geändert
- Mitgliederbereich: Das Profilfeld „Über mich“ nutzt den Block-Editor statt eines einfachen Textfelds. Ein leerer Editor speichert einen leeren Wert, damit die Anzeige der Profilvollständigkeit stimmt.
- Theme cms-default: Die öffentliche Autorenseite rendert die Biografie jetzt als HTML. Neue Block-Inhalte und bisherige Freitexte samt Zeilenumbrüchen werden korrekt dargestellt.

## [3.3.60] - 2026-07-05

### Hinzugefügt
- SEO: Die Meldung kürzlich veröffentlichter Inhalte kann neben IndexNow auch an Google gehen. Die Ziele werden per Checkbox gewählt.
- SEO: Unter „Sitemap & Indexing“ lässt sich ein Google-Access-Token dauerhaft und verschlüsselt (AES-256-CBC) speichern und wieder entfernen. Ein Status-Badge zeigt, ob eines hinterlegt ist.

### Geändert
- SEO: In den Google-Formularen ist die manuelle Token-Eingabe optional. Ohne Eingabe wird das gespeicherte Token verwendet.

## [3.3.59] - 2026-07-05

### Hinzugefügt
- SEO: Unter „IndexNow & Google Submission“ lassen sich alle Seiten und Beiträge eines Zeitraums (24 Stunden, 48 Stunden, 1 Woche, 1, 3 oder 6 Monate) in einem Schritt an IndexNow melden. Je Typ werden höchstens 500 Adressen gemeldet; ohne IndexNow-Key bleibt der Button deaktiviert.

## [3.3.58] - 2026-07-05

### Behoben
- Editor: Automatisch erzeugte Dateinamen als Bildunterschrift (z. B. `grafik.png` aus Word oder Outlook) landeten im `alt`-Attribut von Bild- und Galerie-Blöcken. In diesem Fall wird jetzt `alt=""` gesetzt.

## [3.3.57] - 2026-07-05

### Behoben
- Sitemap: `pages.xml` listet Seiten alphabetisch. `posts.xml`, `images.xml` und `news.xml` sortieren nach Veröffentlichungsdatum absteigend, das Neueste steht oben.

## [3.3.51] - 2026-07-03

### Behoben
- Kategorien und Tags: Das Seitenpanel zum Anlegen und Bearbeiten lag transparent über dem Seiteninhalt, die Formularfelder waren kaum lesbar. Es hat jetzt einen deckenden Hintergrund, Rahmen und seitlichen Schatten, auch im Dark Mode.

## [3.3.50] - 2026-07-03

### Behoben
- Kategorien und Tags: Die Buttons „Neue Kategorie anlegen“ und „Neues Tag anlegen“ öffneten das Seitenpanel nicht. Öffnen, Speichern und Erfolgsmeldung funktionieren wieder.

## [3.3.49] - 2026-07-03

### Hinzugefügt
- Kategorien und Tags: Neben dem Haupt-Slug lässt sich ein optionaler „Slug (EN)“ pflegen. Die Eindeutigkeit wird über beide Slugs geprüft, die Listen zeigen den EN-Slug an.
- Kategorien und Tags: Archive reagieren je Sprache auf den passenden Slug (`/kategorie/…`, `/category/…`, `/tag/…`), Beitragslisten und Archivübersichten verlinken lokalisiert. Ändert sich ein Slug, entsteht eine Weiterleitung in der jeweiligen Sprache.

### Geändert
- Datenbank: Die Tabellen `post_categories` und `post_tags` erhalten die Spalte `slug_en`. Die Migration läuft automatisch.

## [3.3.48] - 2026-07-03

### Behoben
- Kategorien und Tags: Beim Anlegen erschien auch bei Erfolg „Speichern fehlgeschlagen.“, das Panel blieb offen und die Liste wurde nicht aktualisiert. Neue Kategorien und Tags werden wieder mit Erfolgsmeldung angelegt, das Panel schließt und die Liste lädt neu.

## [3.3.47] - 2026-06-05

### Hinzugefügt
- Editor: Im Text+Bild-Block lässt sich der Text oben, mittig oder unten zum Bild ausrichten. Die Gutenberg-Klassen für die vertikale Ausrichtung bleiben beim Import aus WordPress erhalten.

## [3.3.46] - 2026-06-05

### Behoben
- Hub-Sites: Das Inhaltsverzeichnis war im Dark Mode schlecht lesbar. Es nutzt jetzt dunkle Flächen, helle Titel und kontrastreiche Hover- und Leerzustände.

## [3.3.45] - 2026-06-05

### Behoben
- Editor: Abstandsblöcke mit 10, 100 und 150 px wurden im Frontend nicht immer in der gewählten Höhe angezeigt, wenn Inline-Styles verloren gingen. Die Höhen sind jetzt fest im CSS hinterlegt.

## [3.3.44] - 2026-05-31

### Geändert
- Übersetzungen: Der einfache Fallback-Katalog wird immer geladen und greift auch, wenn Symfony einen unbekannten Schlüssel unverändert zurückgibt. Neue deutsche und englische Texte decken die Detailseiten für Speaker, Experten, Unternehmen und Events ab.

### Behoben
- Admin-Menü: Plugins mit derselben Menüposition überschrieben sich gegenseitig. Belegte Positionen werden jetzt auf die nächste freie verschoben.
- Admin-Menü: Lange Plugin-Menüs werden untereinander gestapelt, nach Bezeichnung sortiert und sind im mittleren Bereich scrollbar, ohne Logo oder Fußbereich zu überdecken.
- Plugins: Adminseiten, die nur Seiteninhalt liefern, werden automatisch in das Core-Layout eingebettet; vollständige Layouts erscheinen nicht doppelt. Verschachtelte Routen unter `/admin/plugins/...` öffnen zuverlässig.

## [3.3.43] - 2026-05-31

### Entfernt
- Kategorien: Zusatzdomains für Beitragskategorien sind entfallen. Kategorien können keine fremden Domains mehr hinterlegen, und der Router leitet Domains nicht mehr auf Kategoriearchive weiter. Domains von Hub-Sites bleiben unverändert.
- Datenbank: Neuinstallationen legen die Spalte für Kategorie-Domains nicht mehr an.

## [3.3.42] - 2026-05-31

### Behoben
- Admin: Der Kopfbereich lud Tabler Icons noch von einem CDN. Die Icon-Schrift kommt jetzt ausschließlich vom eigenen Server.

## [3.3.41] - 2026-05-25

### Geändert
- Hub-Sites: Kartenbilder erhalten `width`- und `height`-Attribute passend zum Format, Featured-Bilder anhand der eingestellten Breite und Höhe. Der Browser reserviert den Platz vorab, das verringert Layoutverschiebungen (CLS).

## [3.3.40] - 2026-05-25

### Hinzugefügt
- Hub-Sites: Die Höhe der Featured-Bilder ist im Editor und im Template-Customizer einstellbar (`hub_feature_image_height`, 160 bis 520 px). Themes erhalten den Wert als CSS-Variable `--hubsite-feature-image-height`.

## [3.3.39] - 2026-05-25

### Behoben
- Hub-Sites: Das im Template-Customizer gewählte Karten-Layout kam im Frontend nicht an. Karten tragen jetzt die Klassen `hubsite-card--layout-{standard|feature|compact}`, damit Themes die Variante gestalten können.

## [3.3.38] - 2026-05-25

### Hinzugefügt
- Hub-Sites: Die Breite der Featured-Bilder ist im Editor und im Template-Customizer in Prozent einstellbar (`hub_feature_image_width`, 20 bis 60 %). Themes erhalten den Wert als CSS-Variable `--hubsite-feature-image-width`.

### Behoben
- Hub-Sites: Änderungen im Template-Customizer erschienen nicht auf bestehenden Hub-Sites. Geerbte Designwerte bleiben bei einzelnen Hub-Sites jetzt leer, automatisch mitgespeicherte Werte werden beim Speichern des Templates bereinigt.

## [3.3.37] - 2026-05-25

### Hinzugefügt
- Hub-Sites: Der Abstand zwischen Kartenreihen ist im Editor und im Template-Customizer einstellbar (`hub_card_row_gap`, mindestens 30 px). Themes erhalten ihn als CSS-Variable `--hubsite-card-row-gap`.

## [3.3.36] - 2026-05-25

### Hinzugefügt
- Hub-Sites: Pro Hub-Site lässt sich per Checkbox eine Autorenbox einschalten (`hub_show_author_box`). Themes können darüber eine Autoren- oder Dienstleistungsbox ausgeben, ohne globale Templates zu ändern.

## [3.3.35] - 2026-05-25

### Behoben
- Hub-Sites: Fehlen Hero-Text und Tabellenbeschreibung, zeigt der Hero jetzt die Beschreibung aus dem Template-Profil unter dem Titel an, etwa bei Datenschutz-Hub-Sites.

## [3.3.34] - 2026-05-25

### Geändert
- Hub-Sites: Zusätzlich zu den bisherigen `cms-hub-site*`-Klassen gibt der Renderer BEM-Klassen wie `hubsite`, `hubsite-grid`, `hubsite-card`, `hubsite-card--featured` und `hubsite-hero` aus. Themes können alle Varianten einheitlich gestalten, bestehende Anpassungen bleiben gültig.

## [3.3.33] - 2026-05-25

### Hinzugefügt
- Hub-Sites: Kacheln im Karteneditor haben neben der Bild-URL Aktionen für Upload, Auswahl aus der Mediathek und Leeren, jeweils mit Vorschau. Hochgeladene Bilder landen in `uploads/hub-sites/<slug>`.

## [3.3.32] - 2026-05-25

### Geändert
- Editor: Titel in Text+Bild-Blöcken werden als `h4` ausgegeben und im Admin wie im Frontend in H4-Größe dargestellt.
- Inhaltsverzeichnis: Das globale Inhaltsverzeichnis ist standardmäßig nicht mehr nummeriert. Unnummerierte Verzeichnisse nutzen Listen mit eigenen Markern je Einrückungsebene.

## [3.3.31] - 2026-05-25

### Behoben
- Editor: Linkkarten übergeben die GET-Parameter des LinkTool-Plugins beim Abruf der Metadaten korrekt.
- Editor: Checklisten bleiben nach Neuladen und Speichern als Checkliste mit Haken erhalten. Ältere Checklisten-Daten werden auch in der neueren Datenform richtig dargestellt.
- Editor: Werte im Inline-Script des Editors werden als sichere JSON-Literale ausgegeben statt als selbst maskierte Zeichenketten.

## [3.3.30] - 2026-05-25

### Hinzugefügt
- Seiten: Die SEO-Karte hat das Feld „SEO-Tags / Keywords“. Die kommagetrennten Werte erscheinen als `<meta name="keywords">` im Kopf der Seite und im SEO-Audit, aber nicht im sichtbaren Inhalt.

## [3.3.29] - 2026-05-25

### Geändert
- Editor: Titel in Text+Bild-Blöcken werden als `h3` in H3-Größe dargestellt, im Frontend wie in der Admin-Vorschau. Ältere Inline-Formatierungen werden überschrieben.

## [3.3.28] - 2026-05-25

### Hinzugefügt
- Seiten: Die Option „Eingeklapptes Inhaltsverzeichnis unter dem Titel anzeigen“ blendet bei mindestens zwei Überschriften ein aufklappbares Inhaltsverzeichnis am Anfang des Inhalts ein. Es funktioniert in allen Themes und unabhängig von den globalen Einstellungen für das Inhaltsverzeichnis.

### Geändert
- Datenbank: Seiten erhalten die Spalte `show_title_toc`.

## [3.3.27] - 2026-05-25

### Behoben
- Editor: Überlappende Speichervorgänge konnten einen älteren Stand nach einer neueren Änderung zurückschreiben. Automatische Speicherungen laufen jetzt nacheinander, Änderungen während eines Speichervorgangs werden danach übernommen.
- Editor: Fehler beim Schließen oder Verlassen der Seite erzeugen keine unbehandelten Promise-Fehler mehr in der Konsole.

## [3.3.26] - 2026-05-25

### Behoben
- Editor: Die oberen und unteren Abstände von Text+Bild-Blöcken wurden im Frontend teils auf 0 gesetzt. Die Werte bleiben jetzt erhalten, auch wenn Theme oder Sanitizer Inline-Styles entfernen.

## [3.3.25] - 2026-05-25

### Behoben
- Editor: Bereits gerendertes HTML von Text+Bild-Blöcken und Galerien wird beim Einlesen wieder als ein Block erkannt. Position, Breite, Skalierung, Überschrift, Rahmen und Abstände bleiben erhalten, statt in Einzelblöcke zu zerfallen.

### Sicherheit
- Editor: Der Abruf von Metadaten für Linkkarten sendet jetzt das CSRF-Token mit. Linkkarten scheiterten zuvor am Schutz der Medien-Schnittstelle.

## [3.3.24] - 2026-05-25

### Behoben
- Editor: Gespeicherte Bildunterschriften, die nur aus einem Dateinamen bestehen, werden bei Bildern, Galerien und Karussells im Frontend nicht mehr angezeigt.

## [3.3.23] - 2026-05-25

### Behoben
- Editor: Beim Absenden wartet der Seiten- und Beitragseditor jetzt auf noch nicht fertig geladene Editoren. Schnell aktivierte, kopierte oder per AI übernommene deutsche und englische Inhalte wurden zuvor teils mit veraltetem Stand gespeichert.

## [3.3.22] - 2026-05-25

### Behoben
- Editor: Formatierter Text ohne Bild (Listen, Absätze, Inline-Formate) landet beim Einfügen in einen Text+Bild-Block im vorhandenen Textbereich. Vorher entstanden neue Text- oder Listenblöcke.

## [3.3.21] - 2026-05-25

### Behoben
- Editor: Alle Einstiegspunkte übergeben beim Erzeugen eines Editors die Callbacks `onReady`, `onChange` und `onError` einheitlich.

## [3.3.20] - 2026-05-25

### Hinzugefügt
- Editor: Bildblöcke bieten die Optionen „Skalierung“ und „Max. Höhe“ mit festen Stufen. In Text+Bild-Blöcken lässt sich die Bildskalierung zwischen Ausschnitt, Anpassen, Strecken, Verkleinern und Original wählen.

## [3.3.19] - 2026-05-25

### Behoben
- Editor: Eingebettete Base64-Bilder aus der Zwischenablage gingen in Text+Bild-Blöcken verloren. Sie werden jetzt in Dateien umgewandelt und regulär hochgeladen.

## [3.3.18] - 2026-05-25

### Hinzugefügt
- Editor: Fügt man Bild und formatierten Text zusammen in einen Text+Bild-Block ein, wird das Bild im selben Block hochgeladen und der Text in den Textbereich übernommen. Links, Fett, Kursiv, Listen und Zitate bleiben erhalten.

## [3.3.17] - 2026-05-25

### Behoben
- Editor: Die interne Versionsangabe für Browserdiagnosen meldete noch 3.3.15. Sie entspricht jetzt dem Core-Stand.

## [3.3.16] - 2026-05-25

### Behoben
- Editor: Die oberen und unteren Abstände von Text+Bild-Blöcken hatten im Frontend keine Wirkung, weil eine globale Regel sie überschrieb. Die Werte werden jetzt über die Abstandsvariablen des Cores gesetzt.

## [3.3.15] - 2026-05-25

### Entfernt
- Editor: Das alte externe Galerie-Bundle ist entfallen. Galerien nutzen ausschließlich das eigene Galerie-Werkzeug.

### Behoben
- Editor: Der Datei-Uploader kann Dateien jetzt auch über eine URL übernehmen.
- Editor: Überschriften in Text+Bild-Blöcken führten auf Servern ohne PHP-Erweiterung `mbstring` zu einem fatalen Fehler. Es gibt jetzt einen Ersatz für `mb_substr`.

## [3.3.14] - 2026-05-25

### Hinzugefügt
- Editor: Text+Bild-Blöcke haben eine optionale Überschrift. Bei aktivem Rahmen erscheint sie als Band am oberen Rahmen.
- Editor: Der Abstand zum Block darüber und darunter ist bei Text+Bild-Blöcken getrennt einstellbar (Standard je 10 px).

## [3.3.13] - 2026-05-25

### Hinzugefügt
- Editor: Text+Bild-Blöcke lassen sich mit einem dezenten Rahmen anzeigen (1 px Kontur, höchstens 2 px Rundung, standardmäßig 10 px Abstand oben und unten). Die Option sitzt in der Eigenschaften-Leiste.

## [3.3.12] - 2026-05-25

### Behoben
- Editor: Der eigenständige Editor schreibt Änderungen sofort in das versteckte Formularfeld und wird beim Verlassen der Seite aufgeräumt.
- AI: Die Listen der Blocktypen in den AI-Einstellungen enthalten keine doppelten Aliase mehr.
- Editor: `onReady` wird wie `onChange` und `onError` an alle Editor-Instanzen durchgereicht.

## [3.3.11] - 2026-05-25

### Hinzugefügt
- Editor: Abstandsblöcke bieten zusätzlich die Höhen 10, 150 und 200 px. Die Werte bleiben beim Speichern und im Frontend erhalten.
- Editor: Hinweise (`alert`) gibt es als eigenen Block. Textfarbe und Spoiler sind über die Formatierungsleiste erreichbar.

### Geändert
- Editor: Alle aktiven Blöcke sind im Seiten- und Beitragseditor, im allgemeinen Editor und in den Blocklisten für AI und Übersetzung verfügbar.
- Editor: Blockrahmen erscheinen im Admin nur noch beim Überfahren mit der Maus.

### Entfernt
- Editor: Nicht genutzte Werkzeug-Bundles (Checkliste, Karussell, Spalten, alter ESM-Kern, Zuschnitt- und Zeichendateien) sind entfernt. Bestehende Inhalte mit diesen Blöcken werden im Frontend weiterhin dargestellt.

## [3.3.10] - 2026-05-25

### Geändert
- Editor: Große Seiten und Beiträge öffnen und rendern im Admin flüssiger. Vorschaubilder laden verzögert, Blöcke außerhalb des sichtbaren Bereichs werden vom Browser gedrosselt, und bei sehr vielen Blöcken entfallen die Einfügebuttons zwischen den Blöcken und die alten Bild-Overlays.

### Behoben
- Editor: Die Einstellungsmenüs der Blöcke (Zahnrad) verschwanden hinter nachfolgenden Blöcken. Sie liegen jetzt darüber.

## [3.3.9] - 2026-05-25

### Geändert
- Editor: Die Eigenschaften von Bild-, Galerie- und Text+Bild-Blöcken erscheinen als schmale Leiste links statt als Overlay über Vorschau oder Text.
- Editor: Bildblöcke können Bilder neben dem Upload auch aus der Mediathek übernehmen.

### Behoben
- Editor: Galeriebilder tauchten nach jedem Speichern mehrfach auf, wenn ältere Datenfelder parallel gespeichert waren. Die Bilder werden beim Laden nach URL bereinigt.

## [3.3.8] - 2026-05-24

### Hinzugefügt
- Editor: Die Formatierungsleiste bietet Durchstreichen an.

### Behoben
- Editor: Upload-, Mediathek- und Anhang-Anfragen prüfen HTTP-Status und Antworten ohne JSON, bevor sie verarbeitet werden.
- Editor: Beim Neuaufbau des Editors werden die Listener der Änderungsverfolgung entfernt.

### Sicherheit
- Editor: Links aus der Formatierungsleiste werden nur mit HTTP- oder HTTPS-Adresse und `rel="noopener noreferrer"` angelegt; gefährliche Linkwerte werden abgelehnt.

## [3.3.7] - 2026-05-24

### Hinzugefügt
- Editor: Der Trennstrich bietet die Stile Linie, Strich und Stern.
- Editor: Durchgestrichener Text lässt sich als Inline-Format setzen.
- Editor: Bei Links lassen sich `target` und `rel` gezielt setzen. Browser und Server entfernen weiterhin `javascript:`-Adressen und unsichere Werte.

## [3.3.6] - 2026-05-24

### Hinzugefügt
- Editor: Ein eigenes Inline-Werkzeug zum Markieren von Text ist verfügbar.
- Editor: Editorbereich und Werkzeugleisten haben ARIA-Statusangaben für Screenreader.

### Behoben
- Editor: Schlägt das Speichern fehl, bricht der eigenständige Editor das Absenden des Formulars ab, statt unvollständige Daten zu senden.
- Editor: Beim Neuaufbau werden eigene Listener, die Auswahl-Leiste und Beobachter entfernt. Gespeicherte Daten werden vor der Ablage normalisiert.

## [3.3.5] - 2026-05-24

### Behoben
- Editor: Normale und breite Bilder wurden im Frontend auf die Breite großer Container aufgeblasen. Sie sind jetzt wie in der Admin-Vorschau auf 760 px begrenzt.
- Editor: Text+Bild-Blöcke werden im Frontend mit festen Spalten dargestellt. Globale Theme-Regeln für Bilder ziehen Bild und Text nicht mehr auseinander.

## [3.3.4] - 2026-05-24

### Behoben
- Editor: Galerie-Blöcke zeigten im Admin weiterhin einen Fehler-Platzhalter. Das Galerie-Werkzeug ist repariert und akzeptiert auch ältere URL-Listen; wegen einer neuen internen Datenversion laden Browser den alten Stand nicht mehr aus dem Cache.

## [3.3.3] - 2026-05-24

### Behoben
- Editor: Aus WordPress übernommene Seiten mit Galerien zeigten nur den Kopfbereich, und der Editor meldete „The block can not be displayed correctly“. WordPress-Galerien werden jetzt als Galerie-Block mit allen Bildern und Bildunterschriften übernommen; ältere Datenformen bleiben lesbar.

## [3.3.2] - 2026-05-24

### Behoben
- Editor: Beim Normalisieren bleiben gültige Metadaten von Listen, Bildern, Text und Zitaten erhalten.
- WordPress-Import: Selbstschließende Gutenberg-Blöcke wie `wp:image` werden in der richtigen Reihenfolge übernommen, und Media-Text-Blöcke behalten Absätze und Listen.

### Sicherheit
- Editor: Der letzte Fallback für ältere Inhalte gibt keine ungefilterten Fehler- oder Importfragmente mehr aus.

## [3.3.1] - 2026-05-24

### Geändert
- WordPress-Import: Importiertes Gutenberg-HTML wird in Editor.js-Blöcke umgewandelt. Media-Text-Blöcke aus WordPress werden als Text+Bild-Block mit Bild links oder rechts und passender Breite dargestellt.

### Behoben
- Editor: Ein einzelner defekter Block bricht nicht mehr die Darstellung oder das Speichern des ganzen Artikels ab.

## [3.3.0] - 2026-05-24

### Hinzugefügt
- Editor: Mit dem Block „Bild + Text“ steht ein Bild links oder rechts neben formatiertem Text. Bildbreite und Alt-Text sind einstellbar, die Darstellung passt sich an kleine Bildschirme an.

## [3.2.0] - 2026-05-24

### Hinzugefügt
- Beiträge: Themes können über `post_templates` eigene Beitrags-Templates mit Zusatzfeldern anbieten. Der Editor zeigt die Felder des gewählten Templates an und speichert nur befüllte Felder.

### Geändert
- Datenbank: Beiträge erhalten die Spalten `post_template` und `post_meta_json`.

## [3.1.2] - 2026-05-24

### Hinzugefügt
- Hub-Sites: Der Template-Editor hat eine Steuerung für die Rundung der Karten (Zahl und Schieberegler) mit Live-Vorschau. Einzelne Hub-Sites können den Wert mit `hub_card_radius` überschreiben.

### Behoben
- Hub-Sites: Beim Wechsel des Basis-Templates wird der passende Standardwert für die Rundung übernommen.

## [3.1.1] - 2026-05-24

### Behoben
- Hub-Sites: Das Profil „Dienstleistungen“ (`services`) erscheint jetzt bei den Template-Varianten, unterstützt Feature-Kacheln in voller Breite und zeigt in der Vorschau passende Beispieltexte.

## [3.1.0] - 2026-05-23

### Hinzugefügt
- Hub-Sites: Das Template-Profil `services` ist für Dienstleistungs- und Landing-Hubs gedacht. Es bringt passende Beschriftungen, Schnelllinks, drei Einstiegsbereiche, Farbwerte und Startkacheln für Beratung, Microsoft 365 und Web-Plattformen mit.

## [3.0.28] - 2026-05-23

### Behoben
- Tabellen: Die Seitenaufteilung im Frontend zeigt 20 Zeilen pro Seite. Kleinere eingestellte Werte wie 15 werden auf 20 angehoben, und erst ab mehr als 20 Zeilen erscheint eine Seitennavigation.

## [3.0.27] - 2026-05-23

### Behoben
- Tabellen: Oberhalb der Tabelle erscheint keine Zeile mit Zeilen- und Seitenangabe mehr, wenn nur die Seitenaufteilung aktiv ist. Die Werkzeugleiste wird nur noch bei aktiver Suche ausgegeben, die Seitennavigation steht weiterhin unter der Tabelle.

## [3.0.26] - 2026-05-23

### Hinzugefügt
- Tabellen: Über den Filter `site_table_interactive_config` können Themes Suche, Sortierung und Seitenaufteilung anpassen, ohne das Markup zu verändern.

### Behoben
- Tabellen: Die Seitenaufteilung im Frontend greift nur noch bei Tabellen mit mindestens 20 Zeilen und mehr Zeilen als der eingestellten Seitengröße.

## [3.0.25] - 2026-05-23

### Behoben
- Tabellen: Tabellenüberschriften (`<caption>`) wurden im Frontend vom HTML-Filter des Themes entfernt. Die Standard- und Hub-Profile des Purifiers erlauben das Element jetzt samt `class`-Attribut.

## [3.0.24] - 2026-05-22

### Behoben
- Medien: Nach dem Wechsel des Beitrags- oder Seitenbilds kam es noch zu 403-Fehlern. Bildauswahl und neue Editor-Uploads liefern jetzt direkte `/uploads/...`-Adressen statt `/media-file?...`, und beim Verschieben in den endgültigen Ordner erhalten Dateien die passenden Rechte.

## [3.0.23] - 2026-05-22

### Behoben
- Medien: Direkt nach dem Aktualisieren von Beitrags- oder Seitenbildern lieferte der Webserver 403-Fehler. Öffentliche Uploads und ihre WebP- und Vorschau-Varianten werden jetzt mit lesbaren Rechten gespeichert, bestehende Dateien werden nachgezogen. Private Mitglieder-Uploads behalten die eingeschränkten Rechte.

## [3.0.22] - 2026-05-22

### Geändert
- Anmeldung und Benutzer laden in häufig genutzten Abfragen nur noch benötigte Spalten statt `SELECT *`. Passwort-Hashes bleiben nach der Prüfung nicht im Benutzerobjekt.
- Datenbank: Die Benachrichtigungen erhalten den Index `idx_user_created (user_id, created_at)`.
- Skripte für Editor, Tabellen und SunEditor werden mit `defer` geladen.

### Behoben
- Der Debug-Helfer nutzt kein `var_dump()` mehr.
- Barrierefreiheit: Noscript-Bilder des Meta-Pixels erhalten `alt=""`, der versteckte Iframe des Google Tag Managers einen Titel.

### Sicherheit
- Session-Cookies und Geräte-Cookies verwenden durchgängig `SameSite=Strict`.
- Uploads: Über das Web werden nur echte hochgeladene Dateien angenommen, Pfade werden gegen das Upload-Verzeichnis geprüft. Dateien mit ausführbaren Endungen wie `phar`, `shtml`, Shell-, CGI-, ASP-, JSP- und WAR-Dateien werden zusätzlich gesperrt.

## [3.0.21] - 2026-05-22

### Geändert
- Frontend: Das Stylesheet für Editor-Inhalte blockiert das Rendern nicht mehr. Ein kleiner Inline-Basisstil deckt die wichtigsten Blöcke ab, das vollständige Stylesheet wird nachgeladen (mit `noscript`-Fallback). Lighthouse wertet die Datei nicht mehr als Bremse für LCP und FCP.

## [3.0.20] - 2026-05-21

### Behoben
- Apache: Nach den Schutzregeln in der `.htaccess` luden Theme-Styles, Skripte und lokale Schriften bei aktiver CSS- und JS-Minifizierung nicht mehr. Die minifizierten Dateien unter `cache/optimized-assets/` und öffentliche Uploads samt Schriftdateien werden wieder mit korrekten MIME-Typen ausgeliefert; private Cache-Bereiche und ausführbare Uploads bleiben gesperrt.

## [3.0.19] - 2026-05-21

### Geändert
- Cron: Der Header `X-CMS-Cron-Token` ist der empfohlene Weg zur Übergabe des Cron-Tokens.
- Mail-Warteschlange: Ist die Warteschlange deaktiviert, überspringt der Cron sie ohne Fehler.

### Behoben
- Cron: Bei fehlender oder unvollständiger Konfiguration liefert der Cron keine HTML-Seite des Installers mehr aus.
- Mail-Warteschlange: Mails aus Kommentaren, `cms_mail()` und dem Kontaktformular werden zuverlässig über `cms_cron_mail_queue` verarbeitet.

### Sicherheit
- Cron: Der Web-Cron sendet Header gegen Caching, Referrer und Indexierung und protokolliert Ausnahmen nur intern. Die Warnung vor Tokens in der URL erkennt HTTPS auch hinter einem Proxy.
- Fehler bei der Feed-Wiederherstellung werden nach außen nur allgemein gemeldet.

## [3.0.18] - 2026-05-21

### Behoben
- Apache: Die `.htaccess` enthält keine dort unzulässigen `<Directory>`-Blöcke mehr, und `php_value`-Angaben gelten nur noch unter `mod_php`. Unter PHP-FPM oder CGI führte das zu Fehler 500.
- Installer: HTTPS hinter einem Reverse Proxy wird zuverlässig erkannt, und Installation sowie Update schreiben wieder die aktuelle Vorlage für `config.php`.
- Bestellungen: Die öffentliche Route `/order` beachtet die Modulschalter für Abos, öffentliche Paketkommunikation und Bestellprozesse.

### Sicherheit
- Apache: Private Laufzeitverzeichnisse und ausführbare Uploads werden über Rewrite-Regeln gesperrt.

## [3.0.17] - 2026-05-20

### Hinzugefügt
- Mitglieder: Die Profilfeldverwaltung unterscheidet sichtbare und verpflichtende Felder. Benutzername und E-Mail-Adresse sind feste Pflichtfelder; Standardfelder sind Vorname, Nachname, Benutzername, Geburtsdatum, E-Mail-Adresse, Website und Social Media.
- Mitglieder: Eigene Profilfelder lassen sich mit Typ, Hinweistext und optionaler Pflicht anlegen. Die Werte werden als User-Meta gespeichert.

### Behoben
- Admin: „Mein Profil“ im Avatar-Menü führt wieder zur Seite `/member/profile`.

## [3.0.16] - 2026-05-20

### Geändert
- Admin: Unter dem Logo in der Seitenleiste stehen Seitenname und Domain nicht mehr. Das Logo ist zentriert und rückt näher an das Menü.

### Behoben
- Editor: Unter dem Inhaltsbereich im Seiten- und Beitragseditor entstand eine mehrere tausend Pixel hohe Leerfläche.

## [3.0.15] - 2026-05-20

### Geändert
- Editor: Titel und Inhalt der Hinweisboxen (Info, Warnung, Erfolg, Kritisch) lassen sich direkt formatieren. Fett, Kursiv, Unterstrichen, Inline-Code, Links und Spoiler bleiben beim Speichern und im Frontend erhalten.

## [3.0.14] - 2026-05-20

### Behoben
- Protokolle: Die Unterseiten `/admin/logs/operational`, `/admin/logs/security-audit`, `/admin/logs/php-errors` und `/admin/logs/channels` endeten auf der 404-Seite. Sie öffnen wieder.

## [3.0.13] - 2026-05-20

### Hinzugefügt
- Editor: Abstandsblöcke unterstützen Höhen bis 200 px, als Stufe oder in Pixeln.
- Editor: Die eigenen Werkzeuge unterstützen einen Nur-Lesen-Modus, Vorschauen brechen dort nicht mehr ab.

### Geändert
- Editor: Bild- und Galeriedaten werden einheitlicher normalisiert, damit Upload, URL, Bildunterschrift und Darstellungsoptionen beim Speichern und Rendern übereinstimmen. Abstände, Bilder und Medienblöcke sehen im Frontend jetzt aus wie im Editor.

### Behoben
- Editor: Gespeicherte Abstandshöhen und die Anker von Überschriften für das Inhaltsverzeichnis gingen im Frontend durch den HTML-Filter verloren. Der Purifier erlaubt jetzt `data-height`, `role`, `aria-hidden` und die Abstands-Datenattribute.

## [3.0.12] - 2026-05-18

### Hinzugefügt
- Vorschau: Entwürfe und noch nicht veröffentlichte Inhalte sind im Frontend für angemeldete Autoren und Admins mit passender Berechtigung sichtbar. Diese Seiten werden mit `noindex` und ohne Caching ausgeliefert; Listen und Archive zeigen weiterhin nur Veröffentlichtes.
- Editor: Die Vorschau im Admin übernimmt Schrift- und Überschriftenwerte aus dem Stylesheet des aktiven Themes.

### Behoben
- Editor: Abstands- und Ausrichtungsänderungen aus der Formatierungsleiste wurden nicht als Änderung erkannt. Die Stufen kompakt, normal, mehr Abstand und großer Abstand sowie Abstandsblöcke wirken jetzt auf Live- und Entwurfsseiten wie im Editor.
- Editor: Das Frontend stellt weitere Datenformen dar: Bild-Adressen außerhalb von `file.url`, ältere Checklisten, Titel von Anhängen, responsive Einbettungen und Akkordeons ohne verschachtelte Blöcke.
- Editor: Das Frontend lädt ein globales Stylesheet für Editor-Inhalte, damit Blöcke, Formatierungen, Tabellen, Bilder, Galerien, Hinweise und Code wie im Editor aussehen.

## [3.0.11] - 2026-05-17

Sammel-Release mit dem blockorientierten Editor für Seiten und Beiträge und einer Überarbeitung vieler Admin-Seiten.

### Hinzugefügt
- Editor: Die Oberfläche im Admin orientiert sich am WordPress-Blockeditor, mit Befehlsleiste, Block-Inserter, gruppierten Blockkarten, Breitenmodus und angepasster Typografie.
- Editor: Rückgängig und Wiederholen sind über die Befehlsleiste verfügbar. Blöcke lassen sich per Drag & Drop umsortieren.
- Editor: Neue Blöcke und Formate: Einbettungen, Linkkarten, Anhänge, Hinweise, HTML, Akkordeon, Galerie, Checkliste, aufklappbare Details, Inline-Code, Unterstreichen, Spoiler und Markieren. Die Schnellleiste bietet Checkliste, Medien, Hinweise und HTML an.
- Cron: Der Scheduler versteht Cron-Ausdrücke (Bibliothek `poliander/cron` 3.3.1). Bestehende Jobs laufen über das bisherige Intervall von 3600 Sekunden weiter; die Cron-Statusseite zeigt Ausdruck und verwendete Engine an.

### Geändert
- Editor: Editor.js 2.31.6 und alle Werkzeuge werden aus lokalen Dateien in fester Reihenfolge geladen. Das Spalten-Plugin bleibt vorerst deaktiviert, weil es nicht stabil läuft.
- Admin: Buttons und Boxen haben höchstens 2 px Eckenradius, verschachtelte Boxen heben sich farblich ab. Die meisten Admin-Seiten folgen dem Aufbau Kopfbereich, Werkzeugleiste oder Filter, Inhalt; dekorative Kennzahl-Kacheln sind kompakten Angaben im Kopfbereich gewichen.
- Dashboard: Die Kennzahlen stehen in einer eigenen oberen Reihe, die Widgets darunter wiederholen sie nicht mehr. Fehlgeschlagene Logins erscheinen als rotes Badge, das Raster bricht in 5, 3 oder 2 Spalten um.
- Admin: Hinweisboxen haben einen einheitlichen Aufbau mit Titel, kurzem Text und Aktionen. Meldungen blenden sich nicht mehr automatisch aus, sondern bleiben bis zum Schließen sichtbar.
- Editor: In der Seitenleiste von Seiten und Beiträgen steht „Aktionen“ ganz oben, gefolgt vom Beitragsbild bzw. Contentheader-Bild. Die SEO-Karten stehen am Ende, alle Karten nach „Veröffentlichung“ sind anfangs eingeklappt.
- Editor: Die SEO-Karten lassen sich auf- und zuklappen. Unter „SEO-Score & Checkliste“ stehen die ersten vier Kennzahlen als 2x2-Raster, der SEO-Default-Hinweis zeigt nur noch Titel und Reset-Buttons.
- Admin: Unterpunkte in der Seitenleiste haben eigene kleine Icons. Auf der Seite „CMS Loginpage“ stehen die Hinweise unter dem Formular, das die volle Breite nutzt.
- Admin: Technische Hinweistexte wie „Designstand 17.05.2026“ sind durch kurze Bedientexte ersetzt.

### Entfernt
- Medien: Die gespeicherten Filter (Presets und Permalink) in der Medienbibliothek sind entfallen. Suche, Filter und Sammelaktionen bleiben.
- Schriften: Der Font Manager hat keine Vorschau-Karte mehr, der Hauptinhalt nutzt die volle Breite.

### Behoben
- Editor: Seiten und Beiträge zeigten statt des Editors nur „EditorJS Notfall-Fallback (DE)“. Der echte Editor wird wieder geladen; das Ersatz-Textfeld erscheint nur noch bei einem tatsächlichen Startfehler.
- Editor: Bestehende Seiten und Beiträge brachten den Browser-Tab zum Absturz, weil die Block-Oberfläche auf ihre eigenen Änderungen reagierte und in eine Endlosschleife lief.
- Editor: Die Werkzeugleiste zeigte Buttons für nicht vorhandene Blöcke an, die beim Klick Fehler auslösten.
- Admin: Zurückgebliebene Overlays nach geschlossenen Dialogen konnten sämtliche Klicks im Admin blockieren.
- Performance: Die Auswahl der Cache-Dauer für Medien löste einen TypeError aus. Schema-Prüfungen für Seiten erzeugen keinen Konflikt mit ungepufferten Abfragen mehr.
- Editor: Im Fenster „Neuer Beitrag“ entstand eine Lücke zwischen den Karten der Seitenleiste. Lange Texte wie Slugs oder Adressen ragen nicht mehr aus der Seitenleiste heraus.
- Kategorien und Tags: Die Hinweisbox zu Archiv und Weiterleitungen lief auf schmalen Bildschirmen über den Rand.

## [3.0.10] - 2026-05-16

### Hinzugefügt
- Medien: Mit der Option „Datumsordner Jahr/Monat/Tag anlegen“ legt der Upload darunter automatisch `JJJJ/MM/TT` an. Steht man bereits in einem Datumsordner, wird nicht doppelt verschachtelt.

### Geändert
- Medien: Uploads landen standardmäßig im gerade geöffneten Medienordner.

## [3.0.9] - 2026-05-16

### Behoben
- Medien: Bei aktiver WebP-Option entstehen wieder `.webp`-Begleitdateien, das hochgeladene Original bleibt unverändert.
- Medien: Die Medien-Optimierung zeigt die Cache-Dauer für den Browser wieder an. Der Wert wird in die `.htaccess` des Upload-Verzeichnisses übernommen, damit direkte `/uploads`-Bilder dieselben Cache-Regeln wie `/media-file` erhalten.

## [3.0.8] - 2026-05-16

### Behoben
- Medien: Uploads über Mediathek, Editor und Beitragsbild bleiben unveränderte Originaldateien. Erneutes verlustbehaftetes Kodieren, Verkleinern auf Maximalmaße und das automatische Erzeugen von WebP- und Vorschaudateien entfallen für diese Uploads.

## [3.0.7] - 2026-05-16

### Geändert
- Beitragsbild: Die Auswahl filtert standardmäßig mit dem Präfix `ArtikelRahmen` und versteht `ArtikelRahmen*` als Präfix-Suche. Gefilterte Treffer werden nicht mehr bei 250 Einträgen abgeschnitten.

### Behoben
- Editor: Bilder aus Beiträgen und Seiten wurden beim Upload neu kodiert. Das Original bleibt jetzt erhalten, WebP-Dateien sind nur noch zusätzliche Varianten.

## [3.0.6] - 2026-05-16

### Hinzugefügt
- Medien: Unter „Beitrags & Site Medien“ lassen sich in mehreren Zeilen Ersatzbilder vorbereiten und mit einem Klick auf „Bild ersetzen“ gemeinsam austauschen.

## [3.0.5] - 2026-05-16

### Hinzugefügt
- Performance: Für öffentlich ausgelieferte Bilder lässt sich die Cache-Dauer auf 3, 7 oder 31 Tage stellen (Standard 7 Tage). `/media-file` sendet passende `Cache-Control`- und `Expires`-Header; bei deaktiviertem Browser-Caching bleibt es bei der Revalidierung.

## [3.0.4] - 2026-05-16

### Behoben
- Medien: Wird dasselbe Bild für mehrere Beiträge oder Seiten als Titelbild hochgeladen, entsteht keine weitere Kopie (etwa `ArtikelRahmen_slug-1.jpg`). Identische Dateien werden über Größe und SHA-256 erkannt und wiederverwendet.

## [3.0.3] - 2026-05-15

### Geändert
- Medien: Die Prüfung auf fehlende oder defekte Zuordnungen von Beitragsbildern hat den eigenen Menüpunkt „Medien Check“. „Beitrags & Site Medien“ zeigt nur noch die verwendeten Bilder und das Ersetzen.

## [3.0.2] - 2026-05-15

### Behoben
- Bestehende Installationen erhalten die Tabelle `password_resets`, ohne die das Zurücksetzen von Passwörtern scheiterte.
- Medien: Links im Admin öffnen Originaldateien über `/media-file` statt über direkte Upload-Adressen, die gesperrt sein konnten. Versteckte Dateien wie `.htaccess` erscheinen nicht mehr als Medien.
- Sicherheits-Audit: HSTS-Header, die Apache oder ein Proxy setzen, werden korrekt erkannt.
- Login: Passwortfeld und der Link „Passwort vergessen“ sind für Screenreader getrennt.

## [3.0.1] - 2026-05-15

### Sicherheit
- Seiten für angemeldete Nutzer (mit Member-Leiste, Dashboard-Link oder Benachrichtigungen) konnten in öffentlichen Caches landen und anonymen Besuchern ausgeliefert werden. Bei Login-, MFA- oder Geräte-Sitzung sendet der Router jetzt `private, no-store` und keine 304-Validatoren.

## [3.0.0] - 2026-05-14

Erstes Release der Reihe 3.x. Es schließt eine Sicherheitsprüfung des Cores ab, mit Schwerpunkt auf Protokollen, Plugin- und Update-Archiven, ausgehenden HTTP-Anfragen und dem Übersetzungspfad im Editor.

### Sicherheit
- Protokolle: Datenbank-, Audit-, Debug-, Installer-, Cache- und Fatal-Error-Logs entfernen eingebettete Geheimnisse und Steuerzeichen und kürzen überlange Werte. Datenbank-Benutzernamen stehen nicht mehr in Fehlerlogs, Verbindungsfehler werden nach außen allgemein gemeldet.
- Das automatisch erzeugte Passwort des ersten Admins wird nicht mehr ins Error-Log geschrieben, sondern nur noch in die einmalige Zugangsdatei.
- Admin: Fehlermeldungen und Fehlerberichte maskieren sensible Angaben, die Ausgabe per `print_r()` ist entfallen.
- Admin: Fehler in eingebetteten Ansichten wie dem Theme-Editor werden abgefangen und mit gekürzter Meldung angezeigt. Fehlerseiten setzen Header nur, solange noch keine Ausgabe erfolgt ist.
- Datenbank: Schema-Anpassungen zur Laufzeit (Weiterleitungen, `SchemaManager::ensureColumnExists()`) akzeptieren nur erwartete Tabellen, Spalten und Definitionen.
- Plugins: Hochgeladene ZIP-Archive werden vor dem Entpacken auf Pfade, Ordnername, Hauptdatei, symbolische Links, Anzahl der Einträge und Gesamtgröße geprüft, in einem Zwischenverzeichnis gescannt und erst dann verschoben.
- Updates und Backups: Plugins und Themes werden nur in eigene Unterordner installiert, nie über das Stammverzeichnis. Update- und Wiederherstellungsarchive unterliegen Grenzen für Einträge und Größe und dürfen keine symbolischen Links oder Pfade außerhalb des Zielordners enthalten.
- HTTP-Client: Adressen mit Zugangsdaten werden abgelehnt, Ports geprüft, Antworten in der Größe begrenzt und nur HTTP und HTTPS erlaubt. Nach der Anfrage wird die verbundene IP erneut gegen private und reservierte Netze geprüft.
- Dashboard: Die zuletzt genutzten Admin-Ziele werden über DOM-Methoden statt per `innerHTML` aufgebaut.
- Editor: Übersetzungsanfragen an die AI gehen nur an Endpunkte der eigenen Domain, haben ein Zeitlimit und verwerfen zu große Antworten. Der Server prüft Editor-Daten vorher auf gültiges JSON, Blockanzahl und erlaubte Blocktypen.
- Editor: Die SEO-Live-Analyse begrenzt die Menge der ausgewerteten Daten, damit große oder manipulierte Inhalte die Vorschau nicht blockieren.

## [2.9.x] - 2026-05-14

Zusammenfassung der Versionen 2.9.0 bis 2.9.788 (2026-04-07 bis 2026-05-14).

### Hinzugefügt
- Anmeldung: Login, Registrierung und Passwort-Reset laufen über eigene Core-Routen und funktionieren unabhängig vom aktiven Theme. Unter „CMS Loginpage“ lassen sich Branding, Farben, Formulartexte, Footer-Links, Rechtsseiten, Passkey-Anzeige, Reset-Mail-Vorlagen und Link-Ablaufzeit einstellen.
- AI Services: Neuer Admin-Hauptbereich mit Dashboard, Übersetzung und Einstellungen für Provider, Feature-Schalter, Kontingente und verschlüsselte Provider-Secrets. Editor.js-Inhalte lassen sich per Ollama oder Azure AI von Deutsch nach Englisch übersetzen, zum Testen gibt es den lokalen Provider `mock`.
- AI Services: Vorschläge erscheinen vor der Übernahme immer als Vorschau mit Gegenüberstellung zur englischen Fassung. Das Dashboard zeigt Nutzung, Erfolgsquote, Budgets und die letzten Läufe; Prompt-Vorlagen je Bereich liegen unter `ai.prompts`.
- Seiten und Beiträge: Deutsche und englische Fassung werden in getrennten Bearbeitungsansichten gepflegt und unabhängig voneinander gespeichert. „DE nach EN kopieren“ übernimmt Inhalt und Kurzfassung, Titel und Slug der englischen Fassung bleiben unberührt.
- Seiten und Beiträge: Vor relevanten Änderungen entsteht eine Revision (Titel, Slugs, Inhalte DE/EN, Status, bei Beiträgen auch Kategorie, Tags und Veröffentlichungszeitpunkt). Der Editor vergleicht die letzten Revisionen mit dem aktuellen Stand, ohne alte Inhalte zurückzuschreiben.
- Beiträge: Kategorien und Tags lassen sich gesammelt löschen, bei zugeordneten Beiträgen mit Pflicht-Ersatz. Ändert sich ein Kategorie- oder Tag-Slug, legt das CMS eine Archiv-Weiterleitung an, die auch im Editor angezeigt wird.
- Kommentare: Die Moderation filtert nach Autor, E-Mail, Text, Beitragstitel, Autorentyp und verwaisten Kommentaren; Filter bleiben nach Aktionen erhalten. Der Kommentartext lässt sich zwischen Ausschnitt und Volltext umschalten.
- Dashboard: Jeder Admin blendet Bereiche und Arbeits-Widgets ein oder aus, legt Favoriten fest und sortiert per Drag-and-drop oder Auf-/Ab-Schaltflächen; neue Ansichten starten aus einer Rollenvorlage. Neue Widgets zeigen unter anderem Redaktions-Pipeline, Kommentar-Moderation, aktive Sessions und Sicherheitslage.
- Medien: Der Bereich „Medien → Beitrags & Site Medien“ listet alle als Beitrags- oder Seitenbild verwendeten Dateien mit Verwendungsnachweis. Ein dort ersetztes Bild übernehmen alle verknüpften Beiträge und Seiten automatisch.
- Medienbibliothek: Pro Datei ist sichtbar, in welchen Beiträgen und Seiten sie eingebunden ist, mit Filter nach eingebunden oder ungenutzt. Weitere Filter (Dateityp, Endung, Größe, Änderungszeitraum) lassen sich als persönliche Vorlage speichern und als Link weitergeben.
- Medienbibliothek: Sammelaktionen für Kategorien, Tags und Alt-Texte. Prüfansichten zeigen identische Dateien (SHA-256), seit 30 bis 365 Tagen ungenutzte Medien sowie Inhalte ohne oder mit defektem Beitragsbild; gelöscht wird nichts automatisch.
- Coverbilder: Die Auswahl für Seiten- und Beitragscover zeigt nur Dateien mit dem Präfix `ArtikelRahmen_`. Hochgeladene Coverbilder heißen automatisch `ArtikelRahmen_<slug>.<endung>`, der normale Medienpicker im Editor bleibt unverändert.
- Benutzer und Gruppen: Live-Tester für die Passwort-Richtlinie, Rollenvergleich mit den abweichenden Capabilities, Sammelaktionen für Gruppen (aktivieren, deaktivieren, Paket zuweisen oder entfernen, löschen) und die letzten Login- und Sicherheitsereignisse im Benutzerprofil.
- Benutzer und Gruppen: Vor einem Rollenwechsel zeigt der Editor, welche Capabilities, Member-Bereiche und Plugin-Widgets sich ändern; Listen zeigen aktive Pakete und fällige Verträge.
- Member-Dashboard: Vorschau der gespeicherten Konfiguration, speicherbare Widget-Reihenfolge, Onboarding-Kennzahlen mit Abschlussrate und eine Vorschau, wie sich geänderte Profilfelder auf bestehende Konten auswirken.
- Aboverwaltung: Hinweise auf auslaufende und überfällige Mitgliedschaften nach `notification_before_expiry`, CSV-Exporte für Bestellungen und Paketnutzung (geschützt gegen Formel-Injection) sowie eine Historie je Bestellung und Paket.
- SEO: Snippet-Vorschau für Google Desktop, Google Mobil und Social Media, auch für Startseite, Blog- und Taxonomie-Archive. Der Editor gibt nicht blockierende Hinweise zu Title, Description, H1, Keyphrase und Alt-Texten und markiert lokale Meta-Werte, die nur den Standard wiederholen.
- SEO: Bericht über defekte interne Links aus Inhalten, Sitemap, Weiterleitungen und 404-Monitor, mit Aktualisierung per Cron und Ignorierliste. Das SEO-Dashboard zeigt Trendkarten für SEO-Score, 404-Pfade und Weiterleitungen.
- Performance: Cache-Leerung und Datenbankwartung zeigen vorher einen Probelauf mit den Auswirkungen. Vor dem Leeren entsteht eine Sicherung des Datei-Caches, vor `OPTIMIZE TABLE` und `REPAIR TABLE` ein Datenbank-Backup; beides lässt sich zurückspielen.
- Performance: Historie der ausgeführten Maßnahmen und Kapazitätsprüfung (freier Speicher, Last, laufende Hintergrundjobs) vor Optimierungsläufen. WebP- und Thumbnail-Erzeugung für vorhandene Bilder läuft in kleinen Paketen mit Fortschritt, Abbruch und Rücksicherung.
- Sicherheit: Neue Firewall-Regeln können zuerst im Simulationsmodus laufen und protokollieren Treffer nur. Profile für Entwicklung, Staging und Produktion zeigen die Abweichung zur aktuellen Konfiguration und lassen sich übernehmen; eine Firewall-Diagnose zeigt Regeln und Block-Protokoll.
- Sicherheit: Mail-Alarm bei Schwellenwerten für Login-Fehlversuche, AntiSpam-Spitzen und Firewall-Blocks. Die Prüfung läuft stündlich, eine einstellbare Sperrzeit verhindert wiederholte Mails.
- Recht: Versionierte Vorlagen für Impressum, Datenschutzerklärung, Widerrufsbelehrung und AGB-Gerüst für Deutschland, Österreich, die Schweiz und ein neutrales DACH-Profil. Datenschutzanfragen erhalten eine 30-Tage-Frist mit Warnfenster, Überfällig-Markierung und Eskalation per Mail.
- Diagnose: Warnzentrale für aktive Hinweise aus Performance, Sicherheit, Diagnose, Updates und Recht, mit Ignorieren samt Begründung oder Wiedervorlage. Trendverläufe über 24 Stunden, 7 und 30 Tage für Antwortzeit, Speicherplatz und Cron; Diagnoseberichte als ZIP mit geschwärzten Zugangsdaten.
- System: Vor Core-, Theme- und Plugin-Updates prüft das CMS PHP- und Datenbankversion, Erweiterungen, freien Speicher und Schreibrechte; blockierende Befunde verhindern das Update. Theme-Updates lassen sich unter „Updates“ installieren, die Update-Historie nennt Benutzer mit Namen und Rolle.
- Backups: Sicherungen lassen sich herunterladen, wiederherstellen und prüfen (Prüfsummen, SQL-Dump, Probelesen wichtiger Tabellen). Optional läuft ein Probelauf der Wiederherstellung in eine temporäre Datenbank mit Vergleichsbericht.
- Themes & Design: Die Font-Nutzungsanalyse zeigt lokal aktive, nur lokal vorhandene, extern geladene und ungenutzte Schriften. Landing-Page-Plugins können Header, Inhalt oder Footer der Startseite ersetzen.

### Geändert
- Module: SEO, Sicherheit, Recht, Performance und AI Services sind eigene Core-Module und lassen sich unter „System → Module“ abschalten. Abgeschaltete Module verschwinden aus der Navigation und laden ihre Assets nicht; der Installer übernimmt die Modulauswahl.
- Englische Adressen folgen durchgehend dem Schema `/en/<slug>` bzw. `/en/blog/<slug>`. Alte Pfade mit angehängtem `/en` werden weitergeleitet.
- Logs liegen im Verzeichnis `logs/` neben `index.php`. PHP-Fehler werden auch ohne Debug-Modus protokolliert (`display_errors` bleibt aus), Core-Fehler laufen über Logger-Kanäle mit Kontextdaten.
- Update: Die bestehende Konfigurationsdatei wird gesichert und mit der aktuellen Struktur (LDAP, JWT, SMTP, HSTS, Session- und Login-Limits, Log-Pfad) neu geschrieben. Vorhandene Werte bleiben erhalten.
- Sessions: Die Timeouts aus den Performance-Einstellungen gelten für Session-Prüfung, Remember-Me-Cookie, `session.gc_maxlifetime` und die Bereinigung von Dateisessions. Bisher galten feste 8 Stunden bzw. 30 Tage.
- Systemvoraussetzungen: Admin, Kommentare, Marketplace, Hub-Sites und Cron laufen auch ohne die PHP-Erweiterung `mbstring`. Für Entwickler gibt es den UTF-8-sicheren Kürzungshelfer `cms_truncate_text()`.
- Datenbankschema: Neue Daten für Beitragsrevisionen sowie SEO- und Monitoring-Trends (u. a. Tabelle `seo_dashboard_trends`). `audit_log` kennt den Schweregrad `error`, bestehende Installationen werden zur Laufzeit migriert.
- Admin: Links und Formularziele verwenden relative Pfade statt `SITE_URL` und bleiben hinter Proxys oder unter anderen Hostnamen auf dem aktuellen Host. Formulare leiten nach dem Speichern per HTTP 303 weiter und sperren Doppelklicks.
- SEO: Das SEO-Audit lädt standardmäßig die 1.000 zuletzt geänderten Seiten bzw. Beiträge (höchstens 5.000) und bleibt bei großen Installationen schnell. 404- und Weiterleitungsstatistiken zählen alle Einträge statt nur der ersten 200.

### Entfernt
- Admin-Dokumentation: Der Abgleich mit GitHub (ZIP-Download, API-Fallback, Sync-Aktion) ist entfernt. Die Ansicht liest nur noch das lokale Dokumentverzeichnis.
- Performance: Der Schalter „GZIP/Brotli-Auslieferung“ hatte keine Wirkung und ist entfernt. Die Server-Kompression wird nur noch angezeigt.
- Medien: Die Option „Login für Upload erforderlich“ ist entfernt, Uploads verlangen immer eine Anmeldung. Bildauswahl und Remote-Import im Editor bieten SVG und AVIF nicht mehr an.
- Externe Dienste: reCAPTCHA wird nicht mehr angeboten, externe QR-Code-Dienste für MFA sind entfernt. Editor.js lädt die externen Embed- und Columns-Bundles nicht mehr, bestehende Embeds erscheinen als Link.

### Behoben
- Login: MFA-Benutzer flogen nach der Bestätigung aus der Anmeldung, Remember-Me ging verloren, und Logins über das Default-Theme endeten anonym auf der Startseite. Nach einer Neuinstallation räumt der Login Installer-Sessions und alte Domain-Cookies auf.
- Seiten und Beiträge: Englische Inhalte wurden nach dem Einfügen oder spätem Öffnen des EN-Editors leer gespeichert, und der Sprachwechsel löste ungewollt ein Speichern aus. Speichern ohne Editor.js funktioniert wieder.
- Editor.js: Bilder aus der Zwischenablage blieben im Ladezustand hängen oder wurden als defekte Originaldatei gespeichert. Der Bildtyp wird jetzt am Dateiinhalt erkannt, eingefügte Bilder erscheinen auch im Frontend und landen im Ordner des Beitrags bzw. der Seite.
- Medienbibliothek: Eingebundene Bilder galten als ungenutzt, wenn der Inhalt eine WebP- oder Thumbnail-Variante nutzte oder das CMS in einem Unterverzeichnis lief. Vorschauen für JPG, PNG, GIF, BMP und ICO fehlten.
- Medien: Die Medien-Einstellungen wirkten nicht. Ordner nach Jahr und Monat, Dateinamensregeln, Maximalmaße, Thumbnails (`-small`, `-medium`, `-large`, `-banner`) und WebP-Varianten greifen jetzt bei Admin- und Member-Uploads.
- Gespeicherte Einstellungen ohne Wirkung greifen jetzt: Standardrolle und Standardpaket für neue Mitglieder, Social-Media-Standardwerte im Seitenkopf, Zahlungsarten und Steuersatz im Checkout, Member-Dashboard-Einstellungen, Font-Manager-Typografie und der Health-Check-Endpunkt.
- Fehlgeschlagene Schreibvorgänge (Einstellungen, Pakete, Landing Page, Menüs, Font Manager, Cookie-Manager) wurden als Erfolg gemeldet und zeigen jetzt einen Fehler. Veraltete Bearbeitungslinks zu gelöschten Einträgen öffnen kein leeres Neuformular mehr.
- MariaDB: Fehler bei der `ESCAPE`-Klausel im Sicherheitsprotokoll, bei `LIMIT` mit String-Parameter und bei Tabellenprüfungen sind behoben. Session-Statistiken laufen auch auf alten Datenbanken ohne `sessions.created_at`.
- Live-Fehler behoben: `Cannot redeclare class` bei doppelten Includes, `Class "PostsModule" not found` beim Speichern von Beiträgen, 403 beim Speichern der Dashboard-Ansicht, fehlende Fehlerseite bei Bootfehlern und HTMLPurifier-Warnungen zu HTML5-Elementen wie `figure`, `details` oder `video`.
- Backups brachen bei großen Datenbanken ab (Dumps werden jetzt gestreamt) oder meldeten fälschlich „Keine Berechtigung für diese Aktion.“. Logs und das 404-Protokoll lassen sich auch mit eingeschränkten Datenbankrechten leeren.
- SEO: 404-Einträge ließen sich nicht als Weiterleitung übernehmen. `/blog?category=` und `/blog?tag=` öffnen wieder das passende Archiv.
- Frontend: Freigegebene Kommentare erscheinen wieder unter Beiträgen, `allow_comments` wird beachtet. Hub-Sites können belegte Pfade wie `/contact` oder `/feed` nicht mehr als Slug verwenden.

### Sicherheit
- Firewall-Regeln für IPs, CIDR-Bereiche, User-Agents und Länder werden serverseitig durchgesetzt, Rate-Limit-Sperren landen in `security_log`. Admin- und API-Antworten senden `no-store` und `noindex`, Sessions `SameSite=Lax`; Gerätecookies bleiben ohne `COOKIE_DOMAIN` auf den Host beschränkt.
- AntiSpam (Honeypot, Mindestzeit, Linklimit, leerer User-Agent, Blacklist) gilt für Kommentare und Kontaktformulare. Audit- und Dateilogs schwärzen sensible Werte und neutralisieren eingeschleuste Zeilenumbrüche.
- Passwort-Reset: Begrenzung pro IP, Konto und Token, eine Mindestantwortzeit gegen Konto-Erkennung über die Laufzeit und `Referrer-Policy: no-referrer` auf Token-Seiten. Die Passwort-Richtlinie (mindestens 12 Zeichen mit Groß- und Kleinbuchstaben, Ziffer, Sonderzeichen) gilt auch beim Anlegen im Admin.
- Editor.js: Inline-HTML wird per Allowlist bereinigt, `javascript:`-URLs und Event-Attribute fallen weg, Raw-Blöcke werden beim Speichern und bei der Ausgabe bereinigt. Admin-Skripte bauen Inhalte über DOM-Knoten statt `innerHTML` auf (DOM-XSS).
- Uploads: Dateinamen folgen einer Allowlist ohne Mehrfachendungen wie `bild.php.jpg`, versteckte Namen wie `.htaccess` und Endungswechsel beim Umbenennen sind gesperrt. Beitrags- und Seitenbilder akzeptieren nur JPG, PNG, GIF, WebP, BMP und ICO.
- Backup-Downloads nutzen kurzlebige Download-Token per POST statt Dateinamen in der URL, der Pfad wird gegen das Backup-Verzeichnis geprüft. `Location`-Header akzeptieren nur interne Pfade.
- Themes: Der Theme-Explorer folgt keinen Symlinks in gesperrte Bereiche, eingebettete Customizer werden vor dem Laden auf Syntaxfehler und Aufrufe wie `eval` oder `exec` geprüft. Installation und Löschung sind gegen Symlinks und parallele Läufe abgesichert.
- Updates und Marketplace akzeptieren nur HTTPS-Adressen ohne Zugangsdaten, fremde Ports und Fragmente.
- Rechte: Bestellungen, Pakete, Abo-Einstellungen und Sicherheitsbereiche verlangen `manage_settings`, Rollen und Gruppen `manage_users`, die Beitragsverwaltung `edit_all_posts`. Capability-Prüfungen nutzen die Rollenmatrix, Änderungen an Rollen und Rechten laufen in Transaktionen.
- Admin, Medien-API und Fehlerberichte geben keine internen Exception-Texte mehr aus, Details stehen nur im Serverlog. Die Mail-Warteschlange entfernt CR/LF aus Betreff und Headern schon beim Speichern.
- Installer: Session-Cookies mit `HttpOnly`, `SameSite=Lax` und bei HTTPS `Secure`, CSRF-Schutz für alle Schritte und strengere Prüfung von Site-URL, E-Mail, Benutzername und Passwort. Neuinstallationen starten mit `cms-default` und übernehmen den Seitennamen als `site_title`.
- Externe Assets: Google Fonts nur noch als gewollter Fallback ohne aktive lokale Fonts, die CSP erlaubt nur die freigegebenen Font-Hosts. MD5 und SHA-1 sind in nicht-kryptografischen Pfaden durch SHA-256 ersetzt, der S3-Fallback signiert mit AWS Signature V4.

## [2.8.x] - 2026-04-04

Zusammenfassung der Versionen 2.8.0 bis 2.8.5 (2026-03-28 bis 2026-04-04).

### Hinzugefügt
- SEO: IndexNow-Konfiguration mit API-Schlüssel, Auswahl einer `.txt`-Schlüsseldatei im Webroot und Prüfung von Dateiname, Inhalt und öffentlicher Erreichbarkeit. Eine Detailansicht zeigt je Pfad-Kandidat Quelle, Status, gefundene Dateien und Fehlergründe.
- Medienbibliothek: Mehrere Dateien lassen sich gemeinsam löschen oder in einen Zielordner verschieben.
- Systemmonitor: Cron-Aufgaben lassen sich direkt im Admin starten, als Direktlauf, per HTTP-Loopback-Test oder über einen Ajax-Runner für Mail-Warteschlange und häufige Aufgaben.
- Editor.js: Sichtbare Werkzeugleisten im Seiten- und Beitragseditor sowie die Blöcke `Callout`, `Terminal`, `Code Tabs`, `Mermaid`, `API Endpoint`, `Changelog` und `Pros / Cons`.
- Editor.js: Block `Medien + Text` mit festem 30/70-Layout und eine Galerie mit 2, 3, 4 oder 6 Spalten, Auswahl aus der Mediathek, Mehrfach-Upload und Bildunterschriften.
- Landing Page: Die Feature-Karten sind aktualisiert und um mindestens sechs Themen ergänzt (Editor.js-Blöcke, Suche, Monitoring, Updates, DSGVO und Rechtstexte, Navigation und Weiterleitungen), für neue und bestehende Installationen.

### Geändert
- Medien: Aktionen in Medienbibliothek und Member-Medien liegen in kompakten Aktionsmenüs, Umbenennen und Verschieben laufen über Dialoge mit vorbereiteten Zielordnern.
- Mail: Der Anmeldemodus ohne OAuth2 heißt jetzt `credentials` statt `password`. Bestehende Konfigurationen funktionieren weiter.
- Default-Theme: Der Theme-Customizer lädt nur noch Konfiguration, Hilfsfunktionen und Teilvorlagen. Doppeltes HTML, JS und CSS entfällt, Inline-Styles und Inline-Handler sind reduziert.

### Behoben
- Beiträge: Veröffentlichte Beiträge erschienen im Admin als „geplant“, weil Datenbank-, PHP- und Browserzeit voneinander abwichen. Admin, öffentliches Routing und SEO-Kennzahlen nutzen dieselbe Sichtbarkeitslogik, geplante Beiträge zählen nicht mehr vorzeitig in Analytics, Sitemap und News.
- Beiträge: Die Beitragsliste blieb nach einer Änderung an den Status-Badges leer. Kategorienseite und Sammelaktionen waren durch Codereste blockiert.
- Hub-Sites verloren je nach Routing oder Sprachalias ihr komplettes Styling; `hub-sites.css` wird jetzt immer im Seitenkopf geladen.
- Menü-Editor: Interne Ziele ohne führenden Schrägstrich (`kontakt`, `unternehmen/team`), Elternpunkte ohne Ziel (`javascript:void(0)`) und Startseiten-Einträge mit leerer URL lösten den Fehler „gültige URL oder gültiger interner Pfad“ aus. Container-Punkte lassen sich zunächst leer anlegen.
- Theme-Editor: Eingebettete Customizer scheiterten mit „Sicherheitscheck fehlgeschlagen. Bitte erneut versuchen.“, weil das CSRF-Token doppelt geprüft wurde. Erfolgsmeldungen zeigten HTML-Entities wie `&amp;`.
- Landing Page: Ein deaktivierter Footer war nach dem Speichern wieder aktiv. Der Textmodus ohne Inhalt zeigt im Frontend einen Hinweis statt einer leeren Fläche.
- Suche: Das Löschen von Seiten und Beiträgen aktualisiert den Suchindex, Archive und Trefferlisten berücksichtigen mehrsprachige Felder.
- Cron: Hinweise und Diagnose erzeugen Befehle für `cron.php` im CMS-Webroot. Aktive Plugins, deren Dateien fehlen, werden als verwaist angezeigt.
- Medien: Unterordner in Member-Verzeichnissen (z. B. `member/user-1/fotos`) galten als Systemordner und hatten kein Aktionsmenü. Umbenennen und Verschieben öffneten den Dialog teils ohne Pfad, wenn der Auslöser in einem Dropdown lag.

### Sicherheit
- Feeds: Weiterleitungen werden Schritt für Schritt geprüft (Host, Ziel, Anzahl), cURL-Abrufe sind an die geprüfte DNS-Adresse gebunden (Schutz vor DNS-Rebinding). Feed-Caches liegen nur in festen Cache-Pfaden, Remote-Feeds nutzen den HTTP-Client des Core.
- IndexNow: Die Schlüsseldatei wird nur gelesen, wenn sie lesbar und klein genug ist. Andernfalls meldet die Prüfung einen Validierungsfehler.
- Member-Profile: `website`, `social` und `avatar` akzeptieren nur gültige HTTP(S)-Links bzw. erlaubte Medienpfade. Dashboard-Links, Farbwerte, Favoriten und Plugin-Widget-Daten werden vor der Ausgabe geprüft.
- Kontaktformular: Versand nur noch über `MailService` ohne `mail()`-Fallback und ohne vom Besucher gesteuerten Reply-To-Header. Eingaben werden getrennt bereinigt und für die Ausgabe maskiert.
- Cache-Signaturen nutzen Installations-Secrets statt eines fest eingebauten HMAC-Schlüssels.
- Plugin- und Theme-Marketplace lesen lokale Manifeste nur innerhalb des Katalogverzeichnisses und größenbegrenzt; der Update-Service lädt lokale Marketplace-Manifeste nicht mehr nach. Remote-Medienimporte nutzen ein geprüftes Temp-Verzeichnis.
- Weiterleitungen: Nach dem Login landen Benutzer immer auf `/member`, vom Benutzer übergebene Rücksprungziele werden ignoriert. Kommentar-Weiterleitungen nutzen nicht mehr den Referrer, der `Location`-Header enthält nur interne Pfade.
- Fehlerausgabe: Fatale Fehler zeigen auch im Debug-Modus nur die allgemeine Fehlerseite. REST-API, Checkout und Medienauslieferung antworten mit allgemeinen Meldungen und protokollieren Details nur serverseitig.
- `X-Frame-Options` steht auf `DENY`, passend zur CSP `frame-ancestors 'none'`.
- WordPress-Importer: Statusmeldungen und Dialoge entstehen ohne `innerHTML` (DOM-XSS).
- Indexing und Theme-Customizer lesen Dateien nur über kanonische Pfade. `theme.json` wird nur aus tatsächlich vorhandenen Theme-Verzeichnissen geladen.
- Hub-Sites: Der HTML-Filter hat das Profil `hub`. Hub-Site-Inhalte im Seiten-Template von cms-phinit laufen über dieses Profil und behalten die benötigten Elemente (`section`, `article`, `nav`) samt CSS-Klassen.

## [2.7.x] - 2026-03-27

Zusammenfassung der Versionen 2.7.00 bis 2.7.375 (2026-03-25 bis 2026-03-27). Die Reihe besteht überwiegend aus Umbauten der Admin-Einstiegsseiten mit strengeren Rechte- und Eingabeprüfungen; neu sind die Verwaltung der Kernmodule und das frei pflegbare Badge der Landing Page.

### Hinzugefügt
- System > Module: Verwaltung für integrierte Kernmodule (Abo-Core, Limits, Member-Abo-Bereich, Admin-Unterbereiche) mit Abhängigkeiten und Abgleich alter Einstellungen. Deaktivierte Abo-Bereiche verschwinden aus Sidebar, Dashboard und Member-Bereich und sind auch technisch abgeschaltet.
- Landing Page: Der Header-Tab hat ein frei pflegbares Badge-Feld (etwa „Beta“ oder „Neu“) statt der festen Versionsnummer. Ohne Text erscheint kein Badge; bestehende Installationen übernehmen zunächst die bisherige Versionsanzeige.
- Marketplace für Plugins und Themes: Kennzahlenkarten, Suche, Statusfilter und ein Hinweis bei leerer Trefferliste.
- Plugin-Marketplace: Die Seite zeigt, woher der Katalog stammt (Remote, Cache, lokal oder keine Quelle), bei Cache-Nutzung mit Stand und Alter. Erlaubte Hosts sowie Manifest- und Archivgrenzen stehen über der Suche.
- Theme-Explorer: Warnung beim Verlassen der Seite mit ungespeicherten Änderungen. Der Editor-Kopf zeigt Dateiendung, Dateigröße und ob die Datei bearbeitet werden darf.
- Font-Manager: Hinweisblock mit Scan-Grenzen, übersprungenen Dateien, erlaubten Hosts und Größenlimits für Downloads. Neben den Scan-Kennzahlen stehen Quelle und Zeitpunkt des Scans.
- Theme-Editor: Fehlt die Customizer-Datei oder ist sie unsicher, nennt die Seite Ursache, Theme-Slug und den erwarteten Dateipfad.

### Geändert
- Admin-Seiten: Fast alle Einstiegsseiten (Seiten, Beiträge, Benutzer, Gruppen, Medien, Kommentare, Backups, Firewall, Mail, Rechtstexte, Cookie-Manager, Marketplace, Plugins, Themes und weitere) nutzen eine gemeinsame Seitenhülle für Zugriffsprüfung, CSRF, Meldungen und Weiterleitung nach dem Absenden.
- Admin-Seiten: Reine POST-Endpunkte wie der Fehlerbericht und reine Weiterleitungsseiten nutzen jeweils eine eigene gemeinsame Hülle statt eigener Hilfsfunktionen.
- Admin-Seiten: Inline-Skripte und `onclick`-, `onchange`- und `confirm()`-Handler sind aus den Ansichten in eigene Skriptdateien verschoben (Benutzer, Rollen, Gruppen, Tabellen, Menüs, Hub-Sites, Kommentare, Plugins, Seiten, Cookies, DSGVO-Anträge, Updates, Medien, Schriften, Rechtstexte, Theme-Explorer). Das ist Voraussetzung für eine strikte Content-Security-Policy.
- Admin-Seiten: Hinweis- und Statusboxen in SEO, Member-Dashboard, System, Updates, Medien, Schriften, Rechtstexten und Abo-Einstellungen nutzen eine gemeinsame Vorlage. Die SEO-Unternavigation verwendet die allgemeine Abschnittsnavigation.
- Unterseiten von SEO, Performance, System-Monitor und Member-Dashboard sowie Redirect-Manager und 404-Monitor laden nur noch die Daten ihres Abschnitts statt des kompletten Datensatzes. Route, Ansicht und Titel jeder Unterseite kommen aus einer festen Abschnittsliste.
- Dashboard: Die Statistiken werden pro Aufruf nur einmal berechnet und für die Hinweisliste wiederverwendet.
- Updates: Nach einer manuellen Prüfung übernimmt die Folgeseite das Ergebnis, statt Core, Plugins und Themes sofort erneut abzufragen.
- Plugin- und Theme-Marketplace installieren Pakete über den `UpdateService` mit Staging-Verzeichnis, Integritätsprüfung und Rollback, wie bei regulären Updates. Der eigene ZIP-Entpackweg der Marketplace-Module entfällt.
- Marketplace: Automatische Installation wird nur angeboten, wenn `requires_cms` und `requires_php` zum System passen. Inkompatible Pakete bleiben sichtbar.
- Plugin-Marketplace: Der Remote-Katalog wird mit Ablaufzeit in den Einstellungen zwischengespeichert und bei Ausfall des Katalogservers als Ersatz genutzt. Nach einer Installation nennt die Meldung Zielpfad und Ergebnis der SHA-256-Prüfung.
- Font-Manager: Ergebnisse des Theme-Scans werden je Theme gespeichert und für Sammeldownloads wiederverwendet; Änderungen an Schriften verwerfen den gespeicherten Scan. Der Scan ist nach Dateianzahl, Einzelgröße und Gesamtvolumen begrenzt und überspringt versteckte Verzeichnisse.
- Font-Manager: Beim Speichern der Typografie-Einstellungen werden vorhandene Schlüssel einmal vorgeladen statt je Option mit `COUNT(*)` abgefragt.
- Theme-Explorer: Der Dateibaum ist nach Dateianzahl, Verzeichnisgröße und Tiefe begrenzt. Verzeichnisse wie `vendor`, `node_modules` und `dist` werden ausgelassen und können nicht bearbeitet werden.
- Theme-Explorer: Zu große oder schreibgeschützte Dateien öffnen nur lesend, der Speichern-Knopf ist dann deaktiviert.
- Medien, Plugins, Themes, Hub-Sites und Theme-Marketplace lesen Kategorien, aktive Plugins, Theme-Metadaten, Zusatzdomains und Katalogdaten nur einmal pro Aufruf. Beim Speichern einer Hub-Site entfällt der wiederholte Durchlauf aller Hub-Sites je Zusatzdomain.
- Medien-Upload: Dateinamen, Dateianzahl und Gesamtgröße pro Upload sind begrenzt. Viele Fehler bei einem Upload werden zu einer kurzen Meldung zusammengefasst.
- Site-Tabellen: Name, Beschreibung, Spalten, Zeilen und Zellgrößen werden beim Speichern strenger geprüft; übergroße Daten werden schon im Browser abgefangen. Nach einem Speicherfehler kehrt die Seite in den Editor zurück.
- Formulare zeigen Eingabegrenzen direkt am Feld an: Benutzer (Passwort, Benutzername, Feldlängen), Medien-Einstellungen, Bibliotheksfilter, Medienkategorien und Typografie.
- Speicher-, Installations- und Löschknöpfe in Plugin-Marketplace, Theme-Explorer (auch bei Strg+S), Font-Manager, Rechtstexten und Gruppenverwaltung sind während der Verarbeitung gesperrt (`aria-disabled`). Doppelte Absendungen sind nicht mehr möglich.
- Medien, Theme-Explorer, Font-Manager, Rechtstexte und Plugin-Marketplace liefern Fehler mit strukturierten Angaben (`details`, `error_details`, `report_payload`), die sich als Fehlerbericht weitergeben lassen.
- Medien-Einstellungen: Ein Speichern ohne Änderung wird als Bestätigung der bisherigen Werte gemeldet statt als unklare Nicht-Änderung.

### Entfernt
- CookieConsent, FilePond, elFinder und SimplePie werden zur Laufzeit nicht mehr verwendet. Consent-Banner, Medienauswahl, Member-Uploads und Feed-Auswertung laufen über eigene Implementierungen von 365CMS.
- Die Weiterleitungsseiten für Auskunfts- und Löschanträge enthalten keinen alten Formular- und Modulcode mehr und leiten nur noch auf `/admin/data-requests` weiter.

### Behoben
- Seiten und Beiträge: Fatal Error beim Erzeugen der Editor- und Medien-Tokens, weil der Import von `CMS\Security` fehlte.
- Backups: Fatal Error durch den nicht vorhandenen Aufruf `Logger::channel()`. Die Paketverwaltung der Abos konnte im Fehlerfall aus demselben Grund abbrechen.
- Einstellungen: Eine fehlerhaft erzeugte `config/app.php` konnte aktiv werden. Die Datei wird jetzt vor dem Austausch auf gültige PHP-Syntax und die erwarteten Inhalte geprüft.
- Medienbibliothek: Umbenennen und Verschieben von Dateien und Ordnern blieb ohne Wirkung. Beides läuft jetzt als Formularaktion bis in den Mediendienst, im Admin und im persönlichen Upload-Bereich der Mitglieder.
- Medienbibliothek: Löschen von Dateien und Ordnern funktionierte nicht, wenn das Medien-JavaScript nicht geladen war. Gelöscht wird jetzt über normale Formulare mit Rückfrage.
- Member-Medien: Ordnernavigation mit Breadcrumbs sowie Löschen von Dateien und Ordnern funktionieren wieder; nach einer Aktion bleibt der aktuelle Ordner geöffnet.
- Medien-Einstellungen: Dateinamen- und Thumbnail-Einstellungen wurden unter veralteten Schlüsseln gespeichert.
- Gruppenverwaltung: Die Dialoge für neue und bearbeitete Gruppen wurden nicht zuverlässig befüllt, Speichern und Löschen gingen teils an die falsche Adresse.
- Benutzer: Scheiterte das Anlegen eines Benutzers, erschien nur eine allgemeine Meldung. Ausnahmen werden jetzt protokolliert, eine fehlende Benutzer-ID gilt als Fehler.
- Kommentare: Beitragslinks in der Moderation nutzten fest `/blog/{slug}` und zeigten bei anderer Permalink-Struktur ins Leere. Sie folgen jetzt der eingestellten Struktur.
- Plugins: Beim Löschen wurden Uninstall- und Delete-Hooks übergangen. Das Löschen läuft wieder über den `PluginManager`; Theme-Löschungen entsprechend über den Theme-Manager.
- Rechtstexte: Nach einem Validierungsfehler sprangen Formularinhalte und Seitenzuordnungen auf den gespeicherten Stand zurück. Die Eingaben bleiben jetzt erhalten.
- Font-Manager: Überschrift- und Textschrift lassen sich nur noch aus tatsächlich verfügbaren Schriften wählen. Schriftgröße und Zeilenhöhe müssen Zahlen sein, zu lange Google-Font-Namen werden abgewiesen statt still gekürzt.
- Font-Manager: Schlug ein Self-Hosting-Download beim Schreiben von CSS oder Einstellungen fehl, blieben bereits geladene Dateien liegen. Sie werden jetzt wieder entfernt.
- Marketplace: Fiel der Remote-Katalog aus und wurde der lokale Index genutzt, gab es keinen Hinweis. Die Seite meldet die verwendete Quelle jetzt.
- Marketplace: Doppelte Katalogeinträge und kollidierende Slugs in Plugin- und Theme-Manifesten werden verworfen. Zu lange Plugin-Slugs werden mit Fehlermeldung abgewiesen statt still gekürzt.

### Sicherheit
- Consent-Banner, Medienintegration im Admin und Member-Dashboard: Fehlende Maskierung und DOM-XSS-Stellen behoben. Das Consent-Cookie wird mit `Secure`-Flag gesetzt, der Feed-Cache verwendet keinen `sha1`-Schlüssel mehr.
- Admin-Rechte: Performance, System-Monitor, Landing Page, Menü-Editor, Redirect-Manager, 404-Monitor, Rechtstexte, Font-Manager und Design-Einstellungen verlangen `manage_settings`, Medienänderungen `manage_media`, statt nur einer allgemeinen Admin-Prüfung.
- Admin-Rechte: SEO, Mail-Einstellungen, Backups und Member-Dashboard trennen Lese- und Schreibrechte je Unterseite. Der Theme-Explorer verlangt zum Speichern Schreibrechte; das Rechtstexte-Modul prüft die Berechtigung zusätzlich selbst.
- Admin-Formulare: Jede Seite nimmt nur noch Aktionen aus einer festen Liste an, auf Unterseiten nur die dort erlaubten. IDs, Statuswerte, Bulk-Auswahl und Tabs werden vor der Verarbeitung geprüft; Medien und Rechtstexte reichen nur die zur Aktion gehörenden Felder weiter.
- DSGVO-Anträge: Auskunfts- und Löschanträge werden nur verarbeitet, wenn die ID zum jeweiligen Antragstyp gehört.
- Fehlerberichte: Felder und JSON-Daten sind in Länge und Tiefe begrenzt und von Steuerzeichen bereinigt. `source_url` wird nur als interne Adresse derselben Website angenommen; der Dienst prüft die Daten zusätzlich selbst.
- Marketplace: Remote-Adressen für Katalog, Manifeste und Downloads werden nur als HTTPS zu erlaubten Hosts zusammengesetzt; Port, Zugangsdaten und Steuerzeichen werden geprüft.
- Plugin-Marketplace: Der Slug einer Installation muss im aktuell geladenen Katalog stehen, veraltete oder manipulierte Werte werden abgewiesen. Automatische Installation verlangt eine erlaubte Archivendung und sperrt übergroße Pakete.
- Theme-Marketplace: Lokale Manifestpfade dürfen das Katalogverzeichnis nicht verlassen, übergroße Manifeste werden abgewiesen. Archive mit zu vielen Einträgen, Steuerzeichen in Namen oder zu großer entpackter Gesamtgröße werden vor dem Entpacken verworfen.
- Font-Manager: Beim Löschen werden Font- und CSS-Dateien nur innerhalb von `uploads/fonts/` aufgelöst. Ein Pfad aus der Datenbank kann keine Dateien außerhalb mehr löschen.
- Font-Manager: Google-Font-Downloads nehmen nur eine begrenzte Zahl von Dateien bis zu einem Gesamtvolumen an, normalisieren die lokalen Dateinamen und prüfen den Dateikopf auf WOFF, TTF oder OTF.
- Medien-Upload: Unvollständige oder manipulierte `$_FILES`-Strukturen werden verworfen, angenommen werden nur echte temporäre Upload-Dateien.
- Member-Medien: Aktionen im persönlichen Upload-Bereich bleiben auf das eigene Wurzelverzeichnis beschränkt.
- Fehlermeldungen in Font-Manager, Systeminfo und Diagnose sowie beim Aktivieren von Plugins zeigen keine rohen Exception-Texte mehr an. Die Details landen im Log.

## [2.6.x] - 2026-03-25

Zusammenfassung der Versionen 2.6.0 bis 2.6.99 (2026-03-16 bis 2026-03-25).

### Hinzugefügt
- Permalinks: Der neue `PermalinkService` verwaltet die URL-Struktur von Beiträgen, einschließlich Slug-Erkennung und Migration bestehender Adressen.
- Fehlerberichte: Unter `/admin/error-report` werden Fehlerberichte mit Kontextdaten gespeichert und im Audit-Log vermerkt. Die Übermittlung ist CSRF-geschützt.
- Redaktion: Eigene Verwaltungsseiten für Beitrags-Kategorien, Beitrags-Tags und die Standardwerte der Tabellenanzeige.
- `security.txt` wird unter `/security.txt` und `/.well-known/security.txt` ausgeliefert, mit Kontakt, Canonical, Sprachangabe und Ablaufdatum. Die IndexNow-Schlüsseldatei wird dynamisch erzeugt.
- Kategorien: Beiträge und Seiten nutzen dieselben Kategorien, Seiten haben eine Kategorieauswahl und einen Listenfilter. Die Sammelbearbeitung kann Kategorien setzen oder entfernen.
- Microsoft-365-Standardkategorien wie Copilot, Teams, SharePoint Online, Exchange Online, Intune, Defender und Power Platform stehen automatisch zur Auswahl.
- Kategorien und Tags unterstützen mehrsprachige Archivbasen. Beim Löschen lassen sich verknüpfte Beiträge auf eine Ersatzkategorie bzw. einen Ersatztag umhängen, statt dass der Vorgang abbricht.
- Importer: Das mitgelieferte Plugin `cms-importer` übernimmt WordPress-Inhalte, mit eigener Admin-Oberfläche und Meta-Bericht.
- Mitgliederbereich: Nutzer mit Admin-Rechten sehen im Header einen Einstieg in den Admin-Bereich.

### Geändert
- SEO: Weiterleitungen und erkannte 404-Fehler haben getrennte Admin-Bereiche, Redirects lassen sich wieder direkt anlegen.
- Weiterleitungen gelten jetzt je Site (`site_scope`). 404-Logs speichern den angefragten Host, Dubletten werden nur innerhalb derselben Site verhindert, die Übernahme aus dem 404-Monitor behält die Zuordnung.
- Medienauslieferung: Byte-Range-Anfragen werden unterstützt (`206 Partial Content`, `416`, `Accept-Ranges`, `Content-Range`). Dateien werden blockweise gestreamt, `HEAD` liefert nur die Header.
- Core-Updates werden erst in ein Staging-Verzeichnis entpackt und dann per Verzeichnistausch übernommen. Schlägt die Installation fehl, wird der vorherige Stand aus einer temporären Sicherung wiederhergestellt.
- Debug-Logs liegen standardmäßig nicht mehr im Programmverzeichnis, sondern in einem externen Pfad, der über `LOG_PATH` bzw. `CMS_ERROR_LOG` festgelegt wird.
- HTTPS: Die Weiterleitung auf HTTPS ist Aufgabe von Webserver oder Reverse-Proxy, der mitgelieferte Apache-Fallback erkennt nur noch Proxy-HTTPS. HSTS kommt aus einer gemeinsamen Konfiguration; die Systemdiagnose zeigt, wer für die Weiterleitung zuständig ist.
- Cron: `cron.php` nimmt über das Web nur noch GET und HEAD an, akzeptiert das Cron-Token auch per Header und verhindert parallele Läufe mit einer Sperrdatei. Eine Session wird nicht mehr gestartet.
- Die Themes `cms-phinit` und `365Network` sowie die Plugins `cms-contact`, `cms-feed` und `cms-events` kommen ohne Inline-Skripte und `onclick`-Handler aus. Die Logik liegt in cachebaren Asset-Dateien.
- Theme-Dateien werden in einem eigenen Gültigkeitsbereich gerendert. Variablen eines Templates sind in anderen Templates nicht mehr sichtbar.
- Einstellungen (Allgemein, Performance, SEO, Cookie-Manager, Rechtstexte, Abo) laden beim Speichern alle vorhandenen Schlüssel auf einmal, statt jede Option einzeln abzufragen. Datenbank-Backups lesen Tabellen zeilenweise statt komplett in den Speicher.
- Eingaben werden strenger geprüft: Firewall-Regeln (IP, CIDR, Land, User-Agent) ohne Dubletten, eindeutige Paket-Slugs, Matomo-URL nur als HTTP(S) ohne Zugangsdaten. Zugeordnete Rechtstext-, AGB- und Widerrufsseiten müssen veröffentlicht sein.
- Entwickler: Große Dateien wurden aufgeteilt, die öffentliche API bleibt gleich. Betroffen sind Installer (`InstallerController`, `InstallerService`), globale Helfer (jetzt in `includes/functions/`), die Archivlogik des `ThemeRouter` (`ThemeArchiveRepository`), das Importer-Plugin und die SEO- und Vorschau-Bereiche der Editoren.
- Entwickler: Mail-Einstellungen, Bestellungen, Abo-Einstellungen und das Dokumentationsmodul geben Ergebnisse als Result-Objekte (z. B. `MailSettingsActionResult`, `OrdersActionResult`) und Ansichtsdaten als DTOs zurück statt als lose Arrays.

### Behoben
- `/admin/backups` zeigte eine leere Seite, und Meldungen zu Erstellen, Löschen oder CSRF-Fehlern waren nicht sichtbar. Mail-Backups brachen ab, weil die Dateigröße erst nach dem Löschen der temporären Datei ermittelt wurde.
- `HEAD`-Anfragen auf öffentliche Pfade wie `/feed`, `/forgot-password` oder `/.well-known/security.txt` lieferten 404.
- RSS: Beschreibungen enthielten rohes oder abgeschnittenes Editor.js-JSON. Feeds liefern jetzt lesbaren Text, auch bei unvollständigen JSON-Fragmenten.
- Der Hook `cms_cron_hourly` wurde nie ausgelöst. `cron.php` ruft ihn jetzt höchstens einmal pro Stunde auf, Abrufwarteschlange und Digests von `cms-feed` laufen wieder automatisch.
- Sitzungscookies gingen auf HTTP-Staging-Systemen und bei Cron-Läufen verloren, weil `session.cookie_secure` immer gesetzt war. Das Flag wird nur noch bei erkanntem HTTPS gesetzt.
- Kommentare: Formulare werden für angemeldete Nutzer wieder vorausgefüllt, die Moderation meldet Erfolg korrekt zurück. Die Admin-AJAX-Endpunkte für Beiträge, Seiten, Nutzer und Medien antworten einheitlich.
- SEO: Die Prüfung auf defekte Links nutzt die eingestellte Permalink-Struktur statt fest `/blog/`.
- Sicherheits-Audit: Das Bereinigen des Logs entfernte auch Einträge anderer Kategorien. Gelöscht werden jetzt nur alte Einträge aus Sicherheit und Anmeldung.

### Sicherheit
- Anmeldung: Sitzungen sind zusätzlich an ein signiertes Geräte-Cookie `cms_device` gebunden (höchstens zwei Stunden gültig), auch bei Passkey- und MFA-Anmeldung. Fehlt es oder passt es nicht, endet die Sitzung; Logout löscht beide Cookies.
- Installer: Bestehende Installationen sind per Install-Sperre und Admin-Prüfung gegen öffentlichen Aufruf geschützt. Bei einer Neuinstallation wird das Datenbank-Passwort nicht mehr vorausgefüllt.
- HTTP-Client: Nicht auflösbare Hosts werden blockiert, sofern `allowUnresolvedHosts` nicht ausdrücklich gesetzt ist. Update-Downloads durchlaufen die SSRF- und DNS-Prüfung und werden nur in Core-, Plugin- und Theme-Verzeichnisse installiert.
- Externe Abrufe für Feeds, Editor.js-Linkvorschauen und Importer-Bilder sind auf HTTP(S) ohne eingebettete Zugangsdaten beschränkt. Private Netze werden blockiert, Antwortgröße und Inhaltstyp sind begrenzt.
- Dokumentations-Sync: Nur GitHub-ZIP-Adressen ohne Query, Fragment oder Zugangsdaten sind erlaubt. ZIP-Signatur, Größe und SHA-256 werden geprüft, Einträge vor dem Entpacken auf Pfadtraversal und Steuerzeichen kontrolliert.
- Dokumentations-Sync: Es laufen nur erlaubte Git-Befehle, parallele Läufe verhindert eine Sperrdatei, lokale Änderungen im Dokumentationsverzeichnis blockieren den Sync. Die Anzeige begrenzt Markdown- und CSV-Dateien in der Größe und verwirft Links mit `//`, Backslash oder Steuerzeichen.
- Plugin-Marketplace: ZIP-Pakete werden vor dem Entpacken auf Anzahl der Einträge, entpackte Gesamtgröße und manipulierte Pfade geprüft. Der Theme-Editor bleibt im Theme-Verzeichnis, ignoriert Symlinks und lehnt Binärdaten und zu große Dateien ab.
- Uploads: Der Upload-Endpunkt nimmt nur POST mit genau einer Datei an und prüft Zielpfade segmentweise auf Traversal, versteckte Dateien und Steuerzeichen.
- Mail: Header, Empfänger, Absender und Betreff werden gegen Header-Injection geprüft, `To`, `Subject` und `Return-Path` lassen sich nicht überschreiben. Nicht lokale SMTP-Server und OAuth2-Transporte nutzen immer TLS.
- Admin: Beiträge, Seiten, Medien, Einstellungen, Updates, Kommentare, Hub-Sites, Firewall, AntiSpam, Backups, Dokumentation, Mail, Bestellungen, Pakete und Abo-Einstellungen nehmen nur bekannte POST-Aktionen an. Die Module prüfen Rechte (etwa `comments.view`) und CSRF-Token zusätzlich selbst.
- Admin: Fehlermeldungen enthalten keine Ausnahmetexte mehr, technische Details stehen gekürzt im Log. Audit-Log und Sitzungsliste maskieren IP-Adressen, E-Mail-Adressen sowie Tenant- und Client-IDs.
- Backups: Ziel- und Löschpfade werden per `realpath` gegen das Backup-Verzeichnis geprüft, Symlinks nicht verfolgt. S3-Uploads nehmen nur lesbare Dateien aus dem Backup-Verzeichnis an.
- Kommentare: Öffentliche Kommentarlisten enthalten keine E-Mail-Adressen mehr. Ein Flood-Limit je E-Mail, IP und Nutzer greift, Kommentare zu unveröffentlichten oder geschlossenen Beiträgen werden abgelehnt.
- `/forgot-password` sendet private No-Store-Cache-Header wie Login und Registrierung. Das reCAPTCHA-Secret wird im AntiSpam-Formular nicht mehr vorausgefüllt.

## [2.5.x] - 2026-03-11

Zusammenfassung der Versionen 2.5.0 bis 2.5.30 (2026-03-08 bis 2026-03-11).

### Hinzugefügt
- Mail-Warteschlange: `MailQueueService` versendet E-Mails asynchron über `cron.php`, mit Wiederholungen, Backoff und Verwaltung der Warteschlange.
- Microsoft 365: Token-Abruf für Azure-Mail mit Cache, Zugriff auf Microsoft Graph und ein Mail-Log für nachvollziehbaren Versand.
- LDAP: Anmeldung über LDAP mit Statusansicht im Admin und erstem Abgleich der LDAP-Konten mit lokalen Benutzern.
- API: Neue Routen für Seiten und Medien. Die Benutzerliste im Admin hat eine Rasteransicht.
- SEO: Die Bibliothek `melbahja/seo` ist eingebunden. Schema.org-Daten entstehen über deren Klassen statt über handgebaute JSON-LD-Strings.
- Sitemaps: `pages.xml`, `posts.xml`, `images.xml`, `news.xml` und der Index `sitemap.xml` werden getrennt erzeugt. URLs lassen sich im Admin manuell an IndexNow und Google melden.
- Diagnose: `/admin/diagnose` zeigt Autoloader, Produktivpakete, Asset-Bundles und Plattformwarnungen der Vendor-Registry.
- Diagnose: Bootstrap-Profil je Modus (CLI, API, Admin, Web) mit Kaltstartzeit bis `bootstrap.ready` und den teuersten Phasen, auch ohne `CMS_DEBUG`. Die Messung beginnt vor dem Laden der Abhängigkeiten.
- Private Dateien von Mitgliedern werden über `GET /media-file` mit Rollen- und Besitzerprüfung, passender Cache-Regel und `Last-Modified` ausgeliefert.
- Statistik: Die Nutzung von Admin- und Mitgliederfunktionen wird datensparsam erfasst und in der SEO-Analyse angezeigt. Die Diagnose zeigt Abfragezähler, langsame SQL-Abfragen und Laufzeitmarken.

### Geändert
- Datenbankschema v17: Die Tabellen `passkey_credentials`, `cms_favorites` (v16) und `cms_security_log` (v17) gehören zum regulären Schema und werden bei Updates angelegt.
- Cache-Header sind auf Proxys ausgelegt (`s-maxage`, `stale-if-error`, `Surrogate-Control`), mehrere `Vary`-Angaben werden zusammengeführt. OPcache wird mit den 30 größten PHP-Dateien vorgewärmt, Core Web Vitals kommen aus echten Felddaten.
- Uploads werden weiter als Anhang mit `nosniff` ausgeliefert, sichere Bildformate aber wieder inline. Medienbibliothek, Editor.js und Beitragsbilder nutzen dafür eigene Vorschau-URLs.
- Admin: Seiten-, Beitrags- und Hub-Editor enthalten keine großen Inline-Skripte mehr. Performance-, Mitglieder- und System-Unterseiten teilen sich Seitengerüst und Unternavigation.
- Standard-Theme: `home.php` lädt nur noch Daten und bindet die Partials `home-landing.php` und `home-blog.php` ein. Änderungen an Landing- oder Blog-Startseite betreffen jeweils nur eine Datei.
- Entwickler: Große Dienste wurden in kleinere Klassen aufgeteilt, darunter `SiteTableService`, `SeoMetaService`, `LandingSectionService`, `EditorJsMediaService` und `DocumentationSyncService`. Die bisherigen Klassen bleiben als Einstiegspunkt bestehen.
- Datei-, Temp- und Bildfehler in Feeds, Dateimanager, Bildverarbeitung, Sitemaps, Font-Manager und Performance-Modul werden ausgewertet statt mit `@` unterdrückt.
- Marketplace: Pakete ohne Prüfsumme sind als „Nur manuell“ gekennzeichnet.
- Admin: Hinweise, leere Tabellen und Moderationslisten verhalten sich einheitlich.

### Entfernt
- `media-proxy.php`: `GET /media-proxy.php` leitet auf `/member/media` weiter, Uploads per POST übernimmt der Upload-Dienst. Die Sonderregel in `.htaccess` entfällt.
- Die ungenutzten Bibliotheken `schema-org/` und `tabler/libs/` sowie veraltete Autoloader-Einträge (`image/`, `rate-limiter/`).

### Behoben
- Sitemaps: Die Erzeugung auf Webservern brach wegen eines nicht definierten `STDOUT` ab.
- SEO: „Sitemaps generieren“ und „robots.txt schreiben“ meldeten „Sicherheitstoken ungültig.“
- Passkeys: Eine fehlende Migration führte zu einem Fatal Error auf der Sicherheitsseite im Mitgliederbereich.
- CSRF: Seiten mit mehreren Formularen für dieselbe Aktion lehnten gültige Anfragen ab. Login- und Passkey-Protokollierung riefen `cms_log()` mit falscher Signatur auf.
- Kommentare: `POST /comments/post` war nicht registriert. Frontend-Kommentare landen wieder in der Moderation, die Einzelfreigabe setzt den Status `approved`.
- Mitglieder: Persönliche Upload-Verzeichnisse werden bei Bedarf angelegt. Seitenbild-Uploads scheiterten an einem falschen Methodenaufruf.
- Admin: Speichern des Inhaltsverzeichnisses (`HY093`), Gruppenverwaltung, Benutzeranlage und die fehlende Tabelle `site_tables` sind behoben. Redirect-Manager, Mail-Einstellungen, Updates und Dokumentation zeigten leere Seiten.

### Sicherheit
- Marketplace: Automatische Installation nur mit Paket-URL, erlaubtem Host und gültiger SHA-256-Prüfsumme. Der Download wird vor dem Entpacken gegen die Prüfsumme geprüft.
- Downloads für Updates, Marketplace und Dokumentation sind auf feste Hosts beschränkt (`365network.de`, GitHub, GitHubusercontent, Codeload).
- ZIP-Pakete aus Marketplace und Updates werden vor dem Entpacken auf `../` und absolute Pfade geprüft.
- `config.php`, `install.php` und `cron.php` senden private No-Store-Cache-Header.

## [2.4.x] - 2026-03-08

Zusammenfassung der Versionen 2.4.0 bis 2.4.1 (2026-03-08).

### Hinzugefügt
- LDAP: Externe Verzeichnisdienste lassen sich für die Anmeldung anbinden, ein erster Abgleich der Benutzerkonten ist vorbereitet.
- Admin: Neue Einstellungsseiten bündeln Status und Konfiguration für Login, Anmeldeanbieter und LDAP.
- Die Dienste `SettingsService`, `GraphApiService`, `AzureMailTokenProvider` und `MailLogService` bilden die Grundlage für Mail- und Microsoft-365-Anbindungen.

### Geändert
- Mail: `MailService` verschickt über die mitgelieferten Komponenten Symfony Mailer und Symfony Mime, mit verbesserter Fehlerbehandlung.
- SEO: Medienscans schließen bestimmte Pfade aus und ermitteln Verzeichnisgrößen zuverlässiger.
- Admin: Benutzerlisten, Medien- und API-nahe Verwaltungsseiten wurden aufgeräumt.

## [2.3.x] - 2026-03-07

Zusammenfassung der Versionen 2.3.0 bis 2.3.1 (2026-03-07).

### Hinzugefügt
- SEO-Suite mit eigenen Unterseiten für Audit, Meta-Daten, Social Media, Schema, Sitemap und technisches SEO.
- Editor: Unter dem Seiten- und Beitragseditor stehen Karten für SEO, Lesbarkeit und Vorschau mit Live-Bewertung, Social-Vorschau und erweiterten SEO-Feldern.
- Sitemaps für Inhalte, Bilder und News lassen sich neu erzeugen und überwachen.
- Performance: Bilder in `uploads/` lassen sich gesammelt in WebP umwandeln. Verweise in Medien, Seiten, Beiträgen und SEO-Daten werden auf die neue Datei umgestellt.

### Geändert
- Aktionen in Firewall, AntiSpam, Plugins, Fonts, Performance und Sicherheits-Audit werden strukturiert im `audit_log` protokolliert.

### Behoben
- Font-Manager: Der Download von Google Fonts nutzt Ausweichwege für `css` und `css2` und kommt mit typischen SSL- und CA-Problemen auf Shared Hosting und Windows besser zurecht.
- SEO-Audit: Fehlende Bewertungs- oder Problemdaten führten zu Notices und Warnings.

## [2.2.0] - 2026-03-07

### Hinzugefügt
- Performance ist ein eigener Hauptbereich mit Unterseiten für Cache, Medien, Datenbank, Einstellungen und Sessions.
- System: Antwortzeit, Cron-Status, Speicherbelegung, geplante Aufgaben, Health-Check und E-Mail-Alarme ergänzen Info, Diagnose und Monitoring.

### Geändert
- Die Admin-Navigation trennt SEO, Performance, System, Info und Diagnose in eigene Hauptmenüs.

## [2.1.x] - 2026-03-07

Zusammenfassung der Versionen 2.1.0 bis 2.1.2 (2026-03-07).

### Hinzugefügt
- System-Info und Diagnose können fehlende Tabellen anlegen und Tabellen reparieren. Die Diagnose prüft das Core-Schema mit 30 Tabellen, darunter `posts`, `comments`, `messages`, `audit_log` und `custom_fonts`.
- Schriften: Google Fonts lassen sich DSGVO-konform lokal speichern und im Frontend einbinden. Neue Tabelle `custom_fonts`, Schema-Version v9.
- Rollen und Rechte: Unter „Benutzer & Gruppen“ lassen sich neue Rollen und Rechte anlegen, die Matrix arbeitet mit dynamischen Rollen.
- Medien: Der Ordner `member` ist ein geschützter Systembereich, der vor dem Öffnen eine Bestätigung verlangt. Bilder daraus erscheinen nicht in der Auswahl für Vorschaubilder.
- Rechtstexte: Profiltyp „Firma“ oder „Privat“ mit passenden Pflichtfeldern.
- Rechtstexte: Beim Anlegen oder Zuordnen von Datenschutz-, AGB- und Widerrufsseiten werden `cookie_policy_url` im Cookie-Manager und die Seiten-IDs für Abo und Checkout automatisch gesetzt.

### Geändert
- Medienbibliothek: Standardmäßig Listenansicht, mit Suche, Kategoriefilter und Löschen von Dateien und Ordnern. Die doppelte Tab-Navigation ist entfallen.
- Admin: Theme-Seiten, Dashboard, Beiträge und Benutzer nutzen Tabler Icons.

### Behoben
- Rechte: `Auth::hasCapability()` berücksichtigt gespeicherte Rechte aus `role_permissions`, neu angelegte Rollen wirken sofort. Rollenauswahl und Filter der Benutzerverwaltung nutzen dieselbe Rollenquelle.
- Medien: Vorschaupfade für Dateinamen mit Leerzeichen oder Umlauten werden korrekt kodiert, Weiterleitungen nach Aktionen funktionieren wieder.
- Löschen einzelner Seiten und Beiträge funktionierte nicht zuverlässig und meldete Fehler nicht.
- CSRF-Token wurden auf normalen GET-Aufrufen nicht erzeugt, die Token-Reihenfolge in Admin-Formularen war fehlerhaft.
- Diagnose und System-Info lösten TypeErrors aus.
- Firewall und AntiSpam: Kennzahlen, Formulare und Listen wurden außerhalb des Admin-Containers dargestellt.

## [2.0.x] - 2026-03-07

Zusammenfassung der Versionen 2.0.0 bis 2.0.9 (2026-02-28 bis 2026-03-07).

### Hinzugefügt
- Nachrichten zwischen Mitgliedern mit Posteingang, Gesendet-Ansicht, Unterhaltungen, Empfängervorschlägen und Soft-Delete. Neue Tabelle `cms_messages` (Schema v8) und `MessageService`.
- Editor.js steht neben SunEditor für blockbasierte Inhalte zur Verfügung.
- Neue Dienste für Kommentare, Cookie-Einwilligung, Datei-Uploads, PDF-Erzeugung, Site-Tables und Übersetzungen.
- Routing: Der Mitgliederbereich liegt unter `/member/dashboard`. Themes können ein eigenes Dashboard und eigene Seitenvorlagen mitbringen, Formulare im Mitgliederbereich und auf der Kontaktseite haben eigene POST-Routen.
- Impressum-Generator: Abschnitte zu Haftung für Inhalte, Haftung für Links und Urheberrecht sowie Felder für Website-Name, Registergericht, verbundene Domains und Datenschutzbeauftragten.
- SEO: `SEOService` stellt Startseitentitel, Startseitenbeschreibung, Meta-Beschreibung, Titelformat und Trennzeichen für Themes bereit.
- Theme-Editor: Zugriff lässt sich mehreren Rollen erlauben (`theme_editor_roles`).
- Abos: Neuer Tab „Übersicht“ mit Statistik, Benutzer-Abos und Gruppenzuordnung.
- Verwaltung für Rollen und Berechtigungen sowie Brand-Schriften im Font-Workflow.

### Geändert
- **Achtung:** PHP 8.2 ist ab 2.0.0 Mindestvoraussetzung.
- Updates: Die GitHub-Quelle ist über `update_github_repo` und `update_github_api` einstellbar.
- Rollen werden in Benutzern, Gruppen, Theme-Einstellungen und Einstellungen aus `cms_roles` gelesen statt aus festen Listen.
- Admin: Dashboard, Beiträge, Benutzer und Theme-Seiten wurden neu aufgebaut. Bestätigungen laufen über einen eigenen Dialog statt `window.confirm()`.

### Entfernt
- Marketplace-Bereich in den Theme-Einstellungen und die fest eingetragene Karte „Aktive Module“ in den Einstellungen.

### Behoben
- Rechtstexte wurden in der Beitragstabelle statt als Seiten gespeichert.
- Medien: CSRF-Fehler beim Navigieren in Ordnern. Das Token wird nach jeder Prüfung erneuert, fehlgeschlagene Anfragen werden mit neuem Token wiederholt.
- Abos: SQL-Fehler beim Speichern der Einstellungen, bei der Planzuweisung an Gruppen und beim Löschen von Plänen. Aktive Benutzer-Abos fehlten im Tab „Zuweisungen“.
- System: Die Anzeige der CMS-Tabellen ging fest von 22 Tabellen aus.
- Ungültige Einträge in Menü- und Theme-Arrays führten zu Fehlern und werden jetzt übersprungen.
- Der Installer des JPG-Plugins nutzte falsche Spaltennamen der Tabelle `cms_settings`.

### Sicherheit
- Sicherheitsprüfung mit 10 kritischen und 9 hoch eingestuften Korrekturen, unter anderem zu XSS, CSRF, Pfadtraversal, Admin-Passwort und SQL-Injection.

## [1.9.x] - 2026-02-28

Zusammenfassung der Versionen 1.9.0 bis 1.9.5 (2026-02-27 bis 2026-02-28).

### Hinzugefügt
- Mitgliederbereich: Die Seitenleiste hat ausklappbare Plugin-Bereiche.
- Updates: Core-Updates lassen sich per Schaltfläche starten.

### Geändert
- Die Plugin-Verwaltung hat ein neues, responsives Layout.
- Medien und Seiten nutzen zum Löschen einen eigenen Dialog statt `window.confirm()`.

### Entfernt
- Ungenutzte Widgets im Widget-Dashboard.

### Behoben
- ThemeCustomizer speicherte NULL-Werte falsch.
- Fehlerhafte Ausgabepufferung im Plugin-Admin.
- Benutzerverwaltung: Doppeltes HTML entfernt, Spalte „Letzter Login“ und Löschen-Schaltfläche ergänzt.

### Sicherheit
- Medien: Dateinamen und Alt-Texte werden gegen XSS escaped. Seiteninhalte werden mit `wp_kses_post` bereinigt.
- Backups: Schutz gegen Pfadtraversal bei Dateinamen. Die Benutzerverwaltung ist gegen direkten Aufruf gesperrt.

## [1.8.x] - 2026-02-26

Zusammenfassung der Versionen 1.8.0 bis 1.8.5 (2026-02-22 bis 2026-02-26).

### Hinzugefügt
- Firewall mit IP-Sperren, Geo-Filter und Anfrageanalyse. AntiSpam und Sicherheits-Audit wurden neu aufgebaut.
- Theme 365Network: Customizer für Farben, Typografie, Layout, Header, Footer und Buttons.
- Mitgliederbereich: Plugin-Navigation mit Unterpunkten.

### Entfernt
- Theme TechNexus.

### Behoben
- Neue Seiten wurden als Entwurf angelegt und lieferten öffentlich 404. Der Standardstatus ist jetzt „veröffentlicht“.
- `Security::escape()` akzeptiert auch Ganzzahlen. Der WYSIWYG-Editor kodierte Inhalte doppelt.
- GitHub-Daten werden per cURL statt `file_get_contents` geladen.

## [1.7.x] - 2026-02-22

Zusammenfassung der Versionen 1.7.0 bis 1.7.9 (2026-02-22).

### Hinzugefügt
- Rollen und Rechte mit feingranularen Capabilities.
- Support-Tickets mit Prioritäten und Status im Admin.
- Theme-Marketplace mit 10 Themes und Vorschau, Plugin-Marketplace mit Kategorien und Suche.
- Font-Manager für lokale Schriften mit Upload und Theme-Einbindung.
- Update-Manager für Core, Plugins und Themes über die GitHub-API.
- Site-Tables mit Import und Export als CSV und JSON.
- Admin-Verwaltung für das Mitglieder-Dashboard mit Übersichts- und Statusseite.

### Geändert
- Der Theme-Customizer bietet über 50 Optionen in 8 Kategorien.

## [1.6.x] - 2026-02-22

Zusammenfassung der Versionen 1.6.0 bis 1.6.9 (2026-02-21 bis 2026-02-22).

### Hinzugefügt
- Cache leeren und Assets neu erzeugen.
- AntiSpam-Einstellungen und Generator für Rechtstexte.
- Cookie-Richtlinie im Rechtstexte-Generator, mit Anzeige des aktuellen Zustimmungsstatus.
- Site-Tables mit Anlegen, Bearbeiten, Löschen sowie Import und Export.
- Cookie-Verwaltung mit Dienstbibliothek und Prüfungen.

### Geändert
- Die Erzeugung der Rechtstexte wurde vereinfacht, der Menüpunkt umbenannt.

## [1.5.x] - 2026-02-21

Zusammenfassung der Versionen 1.5.0 bis 1.5.9 (2026-02-21).

### Hinzugefügt
- DSGVO-konforme Datenlöschung und Seite für das Sicherheits-Audit.

### Geändert
- Support: Die Dokumentation wird über die GitHub-API geladen und serverseitig gerendert. Je Bereich gibt es eine Übersichtsseite, die Dokumentliste wird 5 Minuten zwischengespeichert und lässt sich neu laden.
- Support: Zeitlimits für GitHub-Abrufe auf 4 bzw. 6 Sekunden gesenkt.

### Behoben
- Tabellenname `usermeta` in `user_meta` korrigiert.
- Der Einstellungsname für eigenen robots.txt-Inhalt war falsch.

## [1.4.x] - 2026-02-21

Zusammenfassung der Versionen 1.4.0 bis 1.4.9 (2026-02-21).

### Hinzugefügt
- Versionsanzeige im Kopf des Admin-Dashboards.
- Seiten für Plugin- und Theme-Marketplace mit eigenen Einstellungen.
- Erweiterte Verwaltung der Landing-Page.
- Dokumentation wird rekursiv aus Unterverzeichnissen geladen und in der Seitenleiste gruppiert.

### Geändert
- Abos: Der Paket-Editor ist in die Übersicht integriert, Einstellungen haben eine eigene Seite. Navigation und Beschriftungen wurden überarbeitet.
- Die Bestellverwaltung nutzt dasselbe Design wie „Benutzer & Gruppen“.
- Logs werden nur noch bei `CMS_DEBUG=true` geschrieben.

## [1.3.x] - 2026-02-20

Zusammenfassung der Versionen 1.3.0 bis 1.3.6 (2026-02-20). Mit 1.3.0 wurde 365CMS erstmals öffentlich veröffentlicht.

### Hinzugefügt
- Abos und Checkout.
- Blog mit Beitragsliste und Einzelansicht.
- Seitenverwaltung mit Erfolgs- und Fehlermeldungen.

### Geändert
- Datenbankschema v3 mit Tabellen für Blogbeiträge.

### Sicherheit
- CSRF-Token in den Formularen der Benutzer- und Beitragsverwaltung werden korrekt verarbeitet.

## [1.2.x] - 2026-02-20

Zusammenfassung der Versionen 1.2.0 bis 1.2.7 (2026-02-18 bis 2026-02-20).

### Hinzugefügt
- Medien: Media-Proxy und AJAX-Verarbeitung für Medienaktionen mit Authentifizierung.
- Mitgliederbereich: Favoriten und Nachrichten, überarbeitetes Menü.
- Abos: Zahlungsart lässt sich ändern.

### Geändert
- Fehlerbehandlung und Ablage von Medien-Uploads überarbeitet.

### Behoben
- Ermittlung der AJAX-URL schlug in manchen Umgebungen fehl.

## [1.1.x] - 2026-02-18

Zusammenfassung der Versionen 1.1.0 bis 1.1.9 (2026-02-10 bis 2026-02-18).

### Hinzugefügt
- Admin: Verwaltung von Landing-Page und Themes. Die Landing-Page hat eine eigene Footer-Verwaltung.
- Cookie-Scan mit serverseitigen Prüfungen und Heuristik über die Inhalte.
- Experten: Statuswechsel, Skill-Vorlagen und Plugin-Einstellungen. Die Event-Verwaltung wurde erweitert.
- Mitglieder: `MemberService` und Medienverwaltung mit Upload.
- Dashboard: Logo-Upload, die Zahl der Widgets steigt auf vier.

## [1.0.x] - 2026-02-09

Zusammenfassung der Versionen 1.0.0 bis 1.0.9 (2026-02-01 bis 2026-02-09).

### Geändert
- Admin: Zwölf Bereiche trennen Dienst, AJAX-Endpunkt und Ansicht.
- Dienste nutzen das Tabellenpräfix der Datenbank statt fest eingetragener Tabellennamen.
- `createTables()` in Datenbank und `SubscriptionManager` läuft nur noch, wenn nötig.

### Behoben
- Fehlerhafte Präfix-Interpolation in SQL-Abfragen des Dashboards.
- Abos: Fehlendes `?>` im Dialog „Plan anlegen“; Preise werden vor `number_format()` als Zahl behandelt.
- Fehler in den Präfix-Methoden der Datenbank und beim Abmelden.

### Sicherheit
- Sicherheitskorrekturen in mehreren Core-Klassen.

## [0.9.x] - 2026-01-01

Zusammenfassung der Versionen 0.9.0 bis 0.9.9 im Januar 2026.

### Hinzugefügt
- Neu gestalteter Admin-Bereich.
- Backups mit eigener Verwaltungsseite sowie Dienste für Updates, Backups und Tracking.
- Abo-Verwaltung mit Anlegen und Zuweisen von Plänen.
- Mitgliederbereich: Ansichten für Profil, Sicherheit, Abo und Datenschutz.

### Behoben
- CSS- und JS-Pfade beziehen sich auf das Server-Wurzelverzeichnis.
- Doppelte Statusanzeigen in der Abo-Ansicht.
- Mitgliederbereich: Sichtbarkeit von Methoden und Laden der Konfiguration.

### Sicherheit
- Kritische Lücken in Gruppen-, Abo- und Theme-Editor-Verwaltung geschlossen. Ausgaben im Mitgliederbereich werden gegen XSS escaped.

## [0.8.x] - 2026-01-01

Zusammenfassung der Versionen 0.8.0 bis 0.8.9 im Januar 2026.

### Hinzugefügt
- Dashboard auf AJAX-Basis.
- Cache leeren.
- Automatische Bereinigung der Datenbank bei Neuinstallation.
- `Auth::getCurrentUser()`.

### Geändert
- Das Session-Management ist im Autoloader gebündelt.

### Behoben
- Falsche Pfade zu Admin-CSS und -JS.
- Spaltennamen der Einstellungstabelle (`option_name`, `option_value`).
- HTTP-Fehler 500 im Installationsschema.
- Namespace-Fehler in Diensten und Datenbankschema.

### Sicherheit
- Sieben kritische Sicherheitsprobleme behoben.

## [0.7.x] - 2026-01-01

Zusammenfassung der Versionen 0.7.0 bis 0.7.8 im Januar 2026.

### Hinzugefügt
- MFA, OAuth, Social Login, Angriffserkennung und DSGVO-Funktionen.
- E-Mail-System mit Vorlagen, Warteschlange und Tracking.
- Job-Warteschlange mit Zeitplanung, Worker-Verwaltung und Überwachung.
- LiteSpeed-Cache-Anbindung.
- PWA-Unterstützung.

### Sicherheit
- SQL-Injection und offengelegte Zugangsdaten behoben, dazu fünf weitere kritische Probleme im Core.
- CORS-Konfiguration und das Einbinden externen Codes über SEO-Einstellungen abgesichert.

## [0.6.x] - 2026-01-01

Zusammenfassung der Versionen 0.6.0 bis 0.6.9 im Januar 2026.

### Hinzugefügt
- Grundlage für Mandantenfähigkeit.
- Buchungen: Konflikterkennung mit Pufferzeiten, Urlaubssperren und Begrenzung gleichzeitiger Buchungen.
- Plugin-Verwaltung unterstützt Unterverzeichnisse.

### Geändert
- Buchungen: Neue Datenbankindizes beschleunigen Abfragen um 75 %.
- Modularer Aufbau: `index.php` schrumpft von 258 auf 72 Zeilen.

### Behoben
- Routing-Fehler und doppelte Tabellenpräfixe in Core und Datenbank.
- Das Datenbankschema enthielt Plugin-Tabellen und falsche Felder in `cms_users`.
- Fehlende Hilfsfunktionen `has_action`, `has_filter` und `trailingslashit`.
- Fehler in der Plugin-Verwaltung im Admin.

## [0.5.x] - 2026-01-01

Zusammenfassung der Versionen 0.5.0 bis 0.5.9 im Januar 2026. Mit 0.5.0 beginnt 365CMS v2 als Neuentwicklung und Migration von 365CMS v1; die Versionen 0.1 bis 0.4 von v1 waren eine interne Entwicklungsphase (2024 bis 2025) und nicht öffentlich.

### Hinzugefügt
- Core mit Hooks, Datenbank, Authentifizierung und Routing.
- Installer, Updater und Routing über `index.php`.
- Sicherheitsschicht.
- Admin-Bereich mit Benutzerverwaltung (Anlegen, Bearbeiten, Löschen, Rollen, Sammelaktionen) und Systemstatus-Seite.
- Plugin-Manager, Ermittlung des aktiven Themes und Leeren des Caches.

### Sicherheit
- Fünf kritische Sicherheitsprobleme im Core behoben.
