# 365CMS: Admin: Import/Export von Inhalten

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable

## English (summary)

*Import/Export* (`/admin/content-exchange`, capability `import_export`; sidebar group *Werkzeuge* in the Classic profile, tile on *Konfiguration* in Structured) exports categories, tags,
media, forms, pages, posts and hub sites as a ZIP archive and imports such an archive into this installation. The
export runs in steps; the archive is kept for 48 hours in private storage. The import validates the upload (structure,
file names, size, schema version, SHA-256 checksums), shows a preview with new, existing and invalid entries and then
imports with a conflict strategy (skip, overwrite, create additionally), optional draft status and author mapping. Working
copies are neither exported nor overwritten; the reports mention them (4.5.0).
There is no target site: content is imported into the installation. Since 4.4.6 pages and posts carry SEO data, expiry and
review dates; categories, tags and embedded tables are matched by address, and overwriting stores a revision first.

## Deutsch

### Exportieren

1. Inhalte wählen (nur Typen, für die das eigene Recht reicht), Status von Seiten/Beiträgen, optional Zeitraum der
   letzten Änderung und ob Mediendateien mitkommen.
2. *Export starten*: Der Export läuft in Schritten mit Fortschrittsanzeige und lässt sich abbrechen.
3. *ZIP herunterladen*. Das Archiv liegt 48 Stunden im privaten Speicher (`exchange/exports/`) und wird danach vom
   täglichen Cron gelöscht.

Inhalte im Papierkorb werden nie exportiert. Der Export hat keine Obergrenze. Überschreitet das Archiv die Grenzen des Imports
(siehe unten), nennt das Ergebnis sie seit 4.4.6; dann in mehreren Paketen exportieren.

### Archivformat

```
manifest.json            Format 365cms-content-exchange v1, CMS- und Schema-Version, Quell-Adresse,
                         Upload-Adresse, Typen mit Anzahl, Autoren, SHA-256 aller Dateien
data/<typ>.jsonl         Datensätze je Typ, ein JSON-Objekt je Zeile (JSON Lines)
files/media/<pfad>       Mediendateien (ohne Vorschaubilder; sie werden beim Import neu erzeugt)
```

### Importieren

1. ZIP hochladen (Grenze 256 MB, entpackt höchstens 2 GB und 50 000 Einträge). Geprüft werden Dateinamen (kein
   Verlassen des Zielordners: keine `..`-Segmente, absoluten Pfade, Backslashes oder Doppelpunkte, nur `manifest.json`,
   `data/` und `files/`; doppelte Namen und Datei/Ordner-Kollisionen werden abgelehnt), Manifest, Schema-Version
   (Archive aus neueren Versionen werden abgelehnt) und Prüfsummen; jede Datei muss im Manifest stehen. Entpackt wird je
   Eintrag mit begrenzter Kopie: Eine gefälschte Größenangabe im Archiv führt zur Ablehnung, symbolische Links werden nur
   als gewöhnliche Datei angelegt. Abgelehnte Archive hinterlassen kein Staging-Verzeichnis.
2. Vorschau: je Typ neu, vorhanden und ungültig, dazu Beispiele für Konflikte.
3. Optionen:
   - **Bei vorhandenen Einträgen:** überspringen, überschreiben oder zusätzlich anlegen (neue Adresse `-2` bzw.
     Dateiname `-2`).
   - **Als Entwurf importieren** (Seiten und Beiträge, Standard an). Ohne diese Option kommen Seiten mit einem
     Veröffentlichungsdatum in der Zukunft seit 4.4.6 trotzdem als Entwurf ohne Datum an (Hinweis im Ergebnis), weil Seiten
     keinen Termin kennen und sonst sofort öffentlich wären. Beiträge behalten ihren Termin.
   - **Autoren zuordnen:** Autoren aus dem Archiv einem Benutzer zuordnen, Standard ist der importierende Benutzer.
4. *Import starten*: Reihenfolge Kategorien → Schlagwörter → Medien → Hub-Sites und Tabellen → Formulare → Seiten/Beiträge; je
   Schritt 25 Datensätze. Danach zeigt die Seite das Ergebnis je Typ und alle Meldungen.

Scheitert der Abruf des Ergebnisses (abgelaufene Sitzung, Fehlerseite statt JSON, Meldung des Servers wie „Auftrag
abgelaufen“), zeigt die Seite seit 4.3.6 eine Fehlermeldung (die des Servers, sonst eine allgemeine) und gibt *Export
starten* bzw. *Import starten* wieder frei; vorher blieb die Seite ohne Rückmeldung stehen.

Konfliktschlüssel: Slug (Kategorien, Schlagwörter, Seiten, Beiträge), Adresse (`table_slug`, Hub-Sites), Pfad
(Medien). Kategorien- und Medienverweise werden auf die neuen IDs bzw. Adressen umgeschrieben, Editor.js-Inhalte beim
Import erneut bereinigt. Domains von Hub-Sites werden nicht übernommen und im Ergebnis genannt. Beim Überschreiben
behält eine bestehende Hub-Site ihre eigenen Domains (bis 4.3.5 wurden sie geleert, die Produktivdomain lieferte die
Hub-Site danach nicht mehr). Eine Hub-Site überschreibt keine Tabelle gleicher Adresse und umgekehrt; der Eintrag bekommt
eine freie Adresse. Enthält ein Paket für eine Hub-Site oder Tabelle ungültiges JSON in `columns_json`,
`rows_json` oder `settings_json`, scheitert dieser Datensatz mit Meldung; die vorhandene Zeile bleibt unverändert.

### Arbeitsfassungen (seit 4.5.0)

- Ein Paket enthält nur den gespeicherten Stand. Zu wie vielen exportierten Inhalten Arbeitsfassungen warten, nennt das Ergebnis.
- Der Import schreibt in den Inhalt selbst. Eine vorhandene Arbeitsfassung bleibt stehen, das Ergebnis nennt den Inhalt, und der Editor
  fragt vor dem Veröffentlichen nach, wenn beide dasselbe Feld geändert haben.
- Bei [Freigabepflicht](../pages-posts/REVIEW.md#freigabepflicht-seit-450) legt ein Konto ohne Veröffentlichungsrecht Beiträge, Seiten und eigene Einträge nur als Entwurf an. Veröffentlichte ersetzt es nicht, auch nicht mit „Überschreiben“; das Ergebnis nennt sie.

### Seiten und Beiträge (seit 4.4.6)

- **SEO:** noindex/nofollow, Canonical, Social-Angaben, Fokuswort und Schema reisen mit. Ein Canonical auf die Quelladresse wird
  auf diese Website umgeschrieben. Ablauf- und Wiedervorlagedatum kommen ebenfalls mit.
- **Kategorien und Schlagwörter** werden über ihre Adresse zugeordnet, auch wenn das Paket sie nicht enthält. Fehlt ein Begriff
  hier, nennt ihn das Ergebnis; ist keiner bekannt, bleibt die vorhandene Zuordnung stehen.
- **Tabellen im Text** (`[site-table id="…"]`) erhalten die Nummer, die die Tabelle hier hat: die importierte, sonst die mit
  derselben Adresse. Gibt es sie nicht, wird die Nummer 0, die Stelle bleibt leer, und das Ergebnis nennt die Tabelle.
- **Wiederverwendbare Blöcke** werden nicht mitgenommen. Das Ergebnis nennt ihre Nummern, damit Du sie von Hand anlegst.
- **Überschreiben** legt vorher eine Revision mit dem bisherigen Stand an.

Das Ergebnis führt höchstens 20 solcher Hinweise einzeln auf und zählt die übrigen; Fehlermeldungen bleiben davon unberührt.

Pakete älterer Versionen lassen sich weiter importieren. SEO-Angaben und Termine, die darin fehlen, bleiben beim Überschreiben stehen.

### Zugriffsregeln (seit 4.6.1)

Regeln reisen als eigener Typ mit (Recht `content_access.manage`), Inhalte und Kategorien nennen ihre Regel mit Namen. Fehlt die Regel hier, kommt der Inhalt als Entwurf an, und das Ergebnis nennt beide. Einzelheiten: [ACCESS-RULES.md](../pages-posts/ACCESS-RULES.md#export-und-import).

### Sicherheit

- Seite und JSON-Endpunkt `/admin/content-exchange-api` verlangen `import_export` und zusätzlich die Capability jedes
  Inhaltstyps; Aktionen sind per Token geschützt.
- Hochgeladene Archive werden in einem privaten Staging-Ordner entpackt und nach Import oder Verwerfen gelöscht;
  übrig gebliebene Ordner entfernt der tägliche Cron.
- Medien: Alternativtext, Lizenz und Fokuspunkt kommen mit. Nur erlaubte Dateitypen; Pfade werden per `realpath` auf den Staging-Ordner begrenzt.
- Export und Import werden im Audit-Log protokolliert.

### Erweiterung

Weitere Inhaltstypen schließen sich über einen `ExchangeProvider` an
([CONTENT-TYPE-PROVIDERS.md](../../core/CONTENT-TYPE-PROVIDERS.md)).

### Dateien

`CMS/admin/content-exchange.php`, `CMS/admin/content-exchange-api.php`, `CMS/admin/views/system/content-exchange.php`,
`CMS/assets/js/admin-content-exchange.js`, `CMS/core/Services/Exchange/*`,
`CMS/core/Services/FeatureHooks/ContentExchangeHooks.php`
