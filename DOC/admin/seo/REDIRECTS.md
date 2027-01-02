# 365CMS Projektdokumentation | Admin: Weiterleitungen & 404-Monitor

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Routen:** `/admin/redirect-manager`, `/admin/not-found-monitor` | **Capability:** `manage_settings` | **Core-Modul:** `seo`

## English (summary)

Redirect rules are managed at `/admin/redirect-manager` (`CMS/admin/redirect-manager.php` → `CMS/admin/modules/seo/RedirectManagerModule.php` → `CMS\Services\RedirectService`). The router checks every request against `cms_redirect_rules` (`Router` → `RedirectService::findRedirect()`); unmatched requests that end in a 404 are logged in `cms_not_found_logs` and listed at `/admin/not-found-monitor`, where a redirect can be created directly.

- Redirect actions: `save_redirect`, `delete_redirect`, `delete_redirects_by_slug`, `toggle_redirect`, `clear_logs`, `import_redirects` (CSV upload).
- 404 monitor actions: `save_redirect`, `clear_logs`.
- CSV export: `GET /admin/redirect-manager?export=csv` (rules) and `GET /admin/not-found-monitor?export=csv` (404 log). Both start with the import columns, so a 404 export can be completed with targets and re-imported as redirects.
- Types: `301` (default) and `302`. Optional site scope (host) per rule.
- No redirect loops (since 4.3.6): renaming a slug back (a → b → a) deactivates the rule that started at the restored path, and rules pointing to the old path are re-pointed to the new one. The form, editing, the CSV import and activating a paused rule reject an active rule whose target leads back to its source through existing rules.
- Temporary redirects (302) are sent with `Cache-Control: private, no-store`.

## Deutsch

### Weiterleitungen (`/admin/redirect-manager`)

| Feld | Hinweis |
|---|---|
| Quellpfad (`source_path`) | Pfad ab `/`, z. B. `/alter-artikel`; `/` allein ist nicht erlaubt. Umlaute und Leerzeichen sind erlaubt (`/über-uns`) und dürfen auch kodiert eingetragen werden (`/%C3%BCber-uns`); beide Formen treffen die Anfrage des Browsers |
| Ziel (`target_url`) | interner Pfad oder absolute `http(s)`-URL; darf nicht identisch mit der Quelle sein. Absolute Ziele mit Umlauten oder internationaler Domain werden kodiert gespeichert (`https://bücher.example/über?q=ä` → `https://xn--bcher-kva.example/%C3%BCber?q=%C3%A4`); ein absolutes Ziel ohne gültigen Host wird mit „Die Ziel-URL ist ungültig.“ abgewiesen |
| Typ (`redirect_type`) | `301` (dauerhaft, Standard) oder `302` (temporär) |
| Site-Scope (`site_scope`) | optionaler Host (z. B. für Hub-Domains); leer = alle Domains |
| Aktiv (`is_active`) | Regeln lassen sich per `toggle_redirect` pausieren |
| Notiz | freier Kommentar |

Pro Kombination aus Quelle und Site-Scope ist nur **eine** Regel erlaubt. Jede Regel zählt Treffer (`hits`) und den letzten Aufruf (`last_hit_at`).

Seit 4.3.6 lehnen Formular, Bearbeiten, CSV-Import und das Aktivieren einer pausierten Regel (Schaltfläche *Aktivieren* in der Liste) eine aktive Regel ab, deren Ziel über bestehende aktive Regeln (höchstens 20 Schritte, gleiche Site oder global) zurück auf die Quelle führt: „Die Weiterleitung würde eine Schleife bilden …“. Absolute Ziele auf der eigenen Domain (mit oder ohne `www.`) zählen dabei als lokaler Pfad, fremde Domains nie. Eine pausierte Regel darf zurückzeigen; aktivieren lässt sie sich erst, wenn die Gegenregel pausiert oder gelöscht ist („Die Weiterleitung würde eine Schleife bilden und bleibt pausiert …“). 302-Weiterleitungen tragen `Cache-Control: private, no-store`, damit ein vorgeschalteter Cache eine vorübergehende Weiterleitung nicht für alle Besucher speichert.

Die Datenbank vergleicht Quellpfade ohne Rücksicht auf Groß- und Kleinschreibung und Akzente. Eine Regel wie `/Kontakt` → `/kontakt` oder `/café` → `/cafe` ist erlaubt; seit 4.4.6 greift sie nicht mehr auf der Zieladresse selbst (vorher leitete die Zielseite endlos auf sich weiter). Ketten, die nur in anderer Schreibweise zur Quelle zurückführen, werden als Schleife abgelehnt.

`delete_redirects_by_slug` entfernt alle Regeln, die auf einen bestimmten Slug zeigen (z. B. nach dem Löschen eines Beitrags).

Die Liste wird serverseitig mit höchstens **250 Regeln je Seite** über `seite` geblättert; die Seitennummer ist beim Lesen und nach Zeilenaktionen begrenzt. Sie wird weder durch einen Zeitgeber noch per Fetch, WebSocket, `EventSource`, Meta-Refresh oder Hintergrund-Neuladen aktualisiert. Änderungen erscheinen erst nach einer normalen Navigation oder Formularantwort.

Die stabile Sortierung ist: aktive vor inaktiven Regeln, danach `updated_at` absteigend, `source_path` aufsteigend und zuletzt `id` aufsteigend. Ein erfolgreicher Treffer erhöht ausschließlich `hits` und `last_hit_at`; `updated_at` wird dabei bewusst unverändert geschrieben, damit bloßer Verkehr die Reihenfolge nicht verändert. `updated_at` bezeichnet deshalb eine Regelbearbeitung, nicht den letzten Zugriff.

### CSV-Export und -Import

| Funktion | Ort | Inhalt |
|---|---|---|
| 404-Export | *404-Monitor → CSV exportieren* (`/admin/not-found-monitor?export=csv`) | bis zu 20.000 404-Einträge, sortiert nach Hits; ein Pfad, der für mehrere Hosts protokolliert wurde, erscheint je Site nur einmal (Hits summiert, Hosts kommagetrennt); IP-Adresse und User-Agent werden **nicht** exportiert |
| Weiterleitungs-Export | *Weiterleitungen → CSV exportieren* (`/admin/redirect-manager?export=csv`) | alle Regeln inkl. `hits` und `last_hit_at` |
| Import | *Weiterleitungen → CSV-Import* (Aktion `import_redirects`) | CSV bis 2 MB / 5.000 Datensätze |

Beide Exporte sind UTF-8 mit BOM und Semikolon getrennt (Excel-kompatibel) und beginnen mit den Importspalten:

`redirect_id;source_path;site_scope;target_url;redirect_type;is_active;notes`

Der 404-Export ergänzt `request_host;hit_count;first_seen_at;last_seen_at;referrer_url`, der Weiterleitungs-Export `hits;last_hit_at`. Diese Zusatzspalten ignoriert der Import.

**Ablauf 404 → Weiterleitungen:** 404-CSV exportieren, in `target_url` den Ziel-Slug (z. B. `neuer-slug` → `/neuer-slug`) oder eine absolute URL eintragen und die Datei unter *Weiterleitungen* importieren.

Importregeln:

- Pflichtspalten sind `source_path` und `target_url`; deutsche Spaltennamen (`Quelle`, `Ziel`, `Site`, `Typ`, `Aktiv`, `Notiz`) werden ebenfalls erkannt. Trennzeichen `;`, `,` oder Tab werden automatisch erkannt; eine Excel-Kopfzeile `sep=;` legt das Trennzeichen fest und wird übersprungen. Gelesen werden UTF-8 (mit oder ohne BOM), UTF-16 mit BOM (Excel „Unicode-Text“) und Windows-1252 (Excel „CSV (Trennzeichen-getrennt)“); alles wird nach UTF-8 umgewandelt.
- Zeilen ohne `target_url` werden übersprungen.
- Eine leere `notes`-Zelle gibt neuen Regeln die Notiz „Per CSV-Import angelegt“. Bei bestehenden Regeln mit genau dieser Notiz bleibt sie stehen, sodass ein erneuter Import derselben Datei „unverändert“ meldet (seit 4.3.4). Eine eigene Notiz leert eine leere Zelle weiterhin; die Standardnotiz selbst lässt sich nur im Formular löschen.
- Vorhandene Regeln werden über `redirect_id` oder: ohne ID, über Quelle + `site_scope` gefunden und aktualisiert; unveränderte Regeln werden nicht angefasst. Alle anderen Zeilen legen neue Regeln an.
- `site_scope`: leer bzw. `global` = alle Sites, sonst `host:domain.tld` oder `path:/hub-pfad`. `redirect_type`: `301` oder `302`. `is_active`: `1`/`0` bzw. `ja`/`nein`. Fehlt eine Spalte, bleibt bei bestehenden Regeln der bisherige Wert erhalten.
- Jede Zeile wird wie im Formular geprüft (gültige Quelle und Ziel, keine Selbstweiterleitung, keine Dubletten). Als Ziel sind nur Pfade/Slugs und `http(s)`-URLs erlaubt. Kommt Quelle + Site mehrfach mit identischen Werten vor, zählt die Wiederholung als unverändert; abweichende Werte werden als Fehler gemeldet.
- Fehlerhafte Zeilen werden mit Zeilennummer gemeldet, gültige Zeilen trotzdem übernommen (Hinweis in Gelb statt Rot, wenn Teile übernommen wurden). Der Import läuft in einer Datenbank-Transaktion.
- Exporte und Importe werden im Audit-Log protokolliert (`seo.redirects.export.csv`, `seo.not_found.export.csv`, `seo.redirects.import.csv`).

**Hinweis zu älteren Regeln:** Bis 4.3.3 wurden absolute Ziele mit Umlauten oder internationaler Domain als lokaler Pfad `/https://…` ohne Query gespeichert und führten auf eine 404-Seite. Solche Regeln bleiben beim Update stehen. In der Liste bzw. im Weiterleitungs-Export nach Zielen suchen, die mit `/http` beginnen, und das Ziel neu eintragen.

### Automatische Weiterleitungen

Ist unter *SEO → Technisches SEO* `auto_redirect_slug` aktiv (Standard), legt `RedirectService::createAutomaticRedirect()` bei einer Slug-Änderung von Seiten/Beiträgen eine 301-Regel vom alten auf den neuen Pfad an (Notiz „Automatisch bei Slug-Änderung angelegt“). Beiträge erhalten die Regel nur, wenn sie öffentlich waren, und nie beim Autosave. Bis 4.1.0 wurde der Schalter nicht ausgewertet (Regeln entstanden immer).

Seit 4.3.6 entstehen dabei keine Schleifen mehr:

- **Rückbenennung (a → b → a):** Lebt der Inhalt wieder unter einem Pfad, schaltet die neue Regel die globalen Regeln ab, deren Quelle dieser Pfad ist. `/blog/a` liefert danach wieder den Beitrag statt einer Weiterleitung auf `/blog/b` und zurück.
- **Ketten:** Regeln, die auf den alten Pfad zeigen (relativ oder als absolute URL der Installation), zeigen danach direkt auf den neuen Pfad (a → b, b → c ergibt a → c und b → c).
- Würde trotzdem eine Schleife entstehen oder scheitert ein Schreibzugriff (etwa ein Pfad über 255 Zeichen), wird keine Regel angelegt und das Abschalten und Umleiten der Schritte davor zurückgenommen (eine Transaktion).
- Die abgeschaltete Regel bleibt pausiert in der Liste. Aktivieren lässt sie sich nur, solange sie keine Schleife schließt.

Ältere Schleifen aus Rückbenennungen bis 4.3.5 bleiben beim Update stehen. Erkennbar sind sie in der Liste an zwei Regeln, die gegenseitig aufeinander zeigen; die Regel, deren Quelle der aktuelle Slug ist, pausieren oder löschen.

### 404-Monitor (`/admin/not-found-monitor`)

- Liste der nicht gefundenen Pfade mit Host, Methode, Referrer, Anzahl, erstem und letztem Auftreten.
- Direkt aus einer Zeile eine Weiterleitung anlegen (`save_redirect`).
- `clear_logs` leert das Protokoll.
- *CSV exportieren* lädt das Protokoll im Importformat der Weiterleitungen herunter (siehe oben).

**Nicht protokolliert** werden: `/`, Pfade unter `/admin`, `/member`, `/api`, `/assets`, `/uploads`, `/vendor`, statische Dateien (`.css`, `.js`, Bilder, Schriften, `.pdf`, `.xml`, `.txt` …) sowie `/favicon.ico`, `/robots.txt`, `/sitemap.xml`.

### Ablauf einer Anfrage

1. `Router` prüft vor dem Routing `RedirectService::findRedirect($path, $host)`; passt eine aktive Regel (Host-spezifisch vor global), wird mit dem Regeltyp umgeleitet und der Trefferzähler erhöht. Der Pfad der Anfrage ist prozentkodiert; gesucht wird in der kodierten und in der dekodierten Form (nur gültiges UTF-8 ohne Steuerzeichen), damit auch Regeln wie `/über-uns` oder `/a b` greifen (seit 4.3.4, vorher 404).
2. Findet keine Route, ruft `Router::render404()` `logNotFound()` auf (einmal je Anfrage) und liefert die 404-Seite des Themes.

### Datenschutz

Das 404-Protokoll speichert den User-Agent und die gekürzte IP-Adresse (IPv4 ohne letztes Oktett, IPv6 nur die ersten 48 Bit, `TrackingService::anonymizeIp()`, seit 4.2.17; vorher die volle Adresse). Die Tabelle wächst höchstens auf 20.000 Pfade (`NOT_FOUND_LOG_MAX_ROWS`; neue Pfade werden danach nicht mehr erfasst, bekannte weiter gezählt). Einträge, deren letztes Auftreten länger als 90 Tage zurückliegt, löscht der tägliche Löschlauf (Regel `not_found_logs`, änderbar unter *Einstellungen → Löschfristen*, [../legal/DATA-RETENTION.md](../legal/DATA-RETENTION.md)). `clear_logs` leert das Protokoll sofort. In der Datenschutzerklärung berücksichtigen.

### Tabellen

`cms_redirect_rules` (`source_path`, `site_scope`, `target_url`, `redirect_type`, `is_active`, `notes`, `hits`, `last_hit_at`) und `cms_not_found_logs` (`request_path`, `request_host`, `request_method`, `referrer_url`, `ip_address`, `user_agent`, `hit_count`, `first_seen_at`, `last_seen_at`). Beide legt `RedirectService::ensureTables()` bei Bedarf an.

### Verwandte Dokumente

[SEO.md](SEO.md) · [../pages-posts/SETTINGS.md](../pages-posts/SETTINGS.md) · [../pages-posts/HUBSITES.md](../pages-posts/HUBSITES.md)
