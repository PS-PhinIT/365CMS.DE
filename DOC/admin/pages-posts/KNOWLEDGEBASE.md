# 365CMS: Admin: Knowledgebase

> **Stand:** 2026-12-31 | **Version:** 4.5.0 | **Status:** Stable

## English (summary)

The knowledge base (formerly the plugin cms-knowledgebase) is part of the core since 4.0.0. It is managed under *Building blocks → Knowledgebase* (`/admin/knowledgebase`, capability `manage_knowledgebase`). Entries define a focus term and synonyms that are linked automatically in posts and pages (with an optional tooltip), and have eight structured content sections edited with Editor.js. Public pages: `/kb`, `/kb/<slug>`, `/glossar`, `/glossar-sitemap.xml` (also under `/en/…`). Deleting an entry moves it to the trash. Data of the former plugin stays in its tables (`kb_entries`, `kb_categories`, `kb_settings`); older plugin schemas are upgraded automatically. Since 4.5.0, changes to active entries can be kept as a working copy and published later ([POSTS.md](POSTS.md#arbeitsfassung)); there is no review step and no preview.

## Deutsch

### Bereiche

| Bereich | Adresse | Inhalt |
|---|---|---|
| Übersicht | `/admin/knowledgebase` | Kennzahlen (Einträge, aktiv, Kategorien, mit Tooltip), zuletzt geänderte Einträge, Status von Auto-Verlinkung, Tooltips, Menüpunkt und Output-Buffer-Fallback, Links auf die öffentlichen Seiten und den Papierkorb |
| Einträge | `?section=entries` | Suche (Titel, Fokusbegriff, Synonyme, Kurzbeschreibung; ähnlich klingende Begriffe), Filter Kategorie und Status, 25 je Seite; „In den Papierkorb“ je Zeile |
| Eintrag | `?section=edit[&id=<id>]` | Basisdaten (Titel, Fokusbegriff, Slug, Kategorie, Kurzbeschreibung, Tooltip-Text, Synonyme), acht Inhaltsbereiche mit Block-Editor, Status und Verlinkung (aktiv, nur ganze Wörter, Groß-/Kleinschreibung, Priorität, max. Links pro Seite) |
| Kategorien | `?section=categories[&edit=<id>]` | Anlegen, Umbenennen (Einträge ziehen mit), Sortieren, Löschen (Einträge bleiben ohne Kategorie) |
| Einstellungen | `?section=settings&tab=general\|design\|import\|system` | siehe unten |

Ohne ID legt der Editor einen neuen Eintrag an. Schlägt das Speichern fehl (z. B. ohne Fokusbegriff), bleiben die Eingaben im Formular erhalten.

### Eigene Felder und Sprachen

Wurde ein Eintrag inzwischen an anderer Stelle geändert, fragt das Speichern nach, siehe [POSTS.md](POSTS.md#gleichzeitiges-bearbeiten).

Gilt eine Feldgruppe für die Wissensdatenbank, zeigt der Editor die Karte *Eigene Felder* ([CUSTOM-FIELDS.md](CUSTOM-FIELDS.md)); die Eintragsseite gibt öffentliche Felder unter dem Inhalt aus. Übersetzungen entstehen unter *Werkzeuge → Übersetzungen* ([TRANSLATIONS.md](TRANSLATIONS.md)).

Automatisch verlinkte Begriffe zeigen beim Überfahren oder Fokussieren den Tooltip-Text, ersatzweise die Kurzbeschreibung. Escape blendet ihn aus. Skript und Stylesheet lädt nur eine Seite, die solche Links enthält.

### Arbeitsfassung

Seit 4.5.0 kannst du Änderungen an aktiven Einträgen mit **Als Arbeitsfassung speichern** ablegen, ohne dass Besucher sie sehen. **Änderungen veröffentlichen** übernimmt sie, **Verwerfen** löscht sie. Schaltflächen, Rückfragen und Vergleich arbeiten wie bei Beiträgen, siehe [POSTS.md](POSTS.md#arbeitsfassung). Für die Wissensdatenbank gilt außerdem:

- Zur Arbeitsfassung gehören alle Inhaltsbereiche, Begriff und Synonyme, die Regeln für die Verlinkung, Kategorie, Gültigkeit und eigene Felder. „Aktiv“ gehört nicht dazu: Eine Änderung daran speichert erst **Änderungen veröffentlichen**.
- Bis dahin verlinkt das CMS mit dem veröffentlichten Begriff und seinen Synonymen.
- Es gibt keine Freigabe, keine Vorschau und kein automatisches Speichern. Veröffentlichen und Verwerfen stehen im Audit-Log.
- Wird eine Kategorie gelöscht, die nur die Arbeitsfassung nennt, weist der Editor darauf hin; der Eintrag wird dann ohne Kategorie veröffentlicht.
- Im Papierkorb bleibt die Arbeitsfassung erhalten, endgültiges Löschen entfernt sie.

### Inhaltsbereiche

Allgemeine Infos · Funktionsweise & technische Details · Vorteile & Nutzen · Praxisbeispiel & Einsatz · Hinweise & Best Practices · Lizenz & Verfügbarkeit · Fazit · Weiterführende Links. Leere Bereiche erscheinen öffentlich nicht; Shortcodes wie `[site-table id="1"]` werden aufgelöst. Die Inline-Formatierungsleiste (fett, kursiv, Link, Unterstreichen, Markieren, Durchstreichen, Code) ist in den Bereichen aktiv. „Link“ öffnet seit 4.3.5 das Panel „Link-Eigenschaften“ (Adresse, neuer Tab, Linkbeziehung `rel`; auch per Hover und **Strg+K**, siehe [POSTS.md](POSTS.md#links-im-editor-link-eigenschaften)); anders als das bisherige Editor.js-Werkzeug bleiben dabei `sponsored`, `ugc` und „gleicher Tab“ auch in Tabellen und Listen erhalten.

### Einstellungen

| Tab | Inhalt |
|---|---|
| Allgemein | Auto-Verlinkung, Fallback für Themes ohne Filter `content_render`, `nofollow`, neuer Tab, Tooltips, max. Links pro Seite gesamt; Menüpunkt in der Hauptnavigation mit Text DE/EN; Titel und Einleitung von `/kb` und `/glossar` DE/EN; Suchfeld, Kategorien-Seitenleiste, Fokusbegriffe auf Karten, verwandte Einträge, Zahl verwandter Beiträge; „Strukturierte Daten (JSON-LD) für Einträge ausgeben“ (`enable_structured_data`, Standard an, Schalter seit 4.2.13) |
| Design | Inhalts- und Seitenleistenbreite, Eckenradius, Farben (Akzent, Hover, Fläche, Rahmen, Tooltip), Übersichtsseite (Kopfbereich, Spalten, Karten-Stil, Kurztext-Zeilen, Karten-Hintergrund, Akzentleiste), Eintragsseite (Kopfbereich, Bereichsdarstellung und -hintergrund, Einfärbung, Icons, Seitenleiste: Stil, Position, Hintergrund, mitlaufend); Vorschau aktualisiert sich beim Ändern |
| Import | Mitgelieferte CSV-Pakete (`core/Services/Knowledgebase/csv/*_Glossar.csv`) einzeln oder alle importieren; Abgleich über den Slug, im Editor ergänzte Inhalte bleiben erhalten. Zeichensatz UTF-8 (mit oder ohne BOM), UTF-16 mit BOM oder Windows-1252 (Excel „CSV (Trennzeichen-getrennt)“). Doppelte Titel bzw. Slugs in einer Datei werden übersprungen (die erste Zeile zählt, die Meldung nennt die Anzahl); ein erneuter Import derselben Datei ändert die Einträge nicht. Beispiel-CSV mit allen Feldern herunterladen (`?download=csv-template`) |
| System | Schema-Version, Adressen, letzter CSV-Import; Hardreset (alle Einträge endgültig löschen, auch im Papierkorb) wahlweise mit anschließendem Neuimport aller Pakete: jeweils mit Rückfrage |

Je Formular werden nur die Felder des jeweiligen Tabs gespeichert.

### Papierkorb, Suche, Import/Export

- **Papierkorb:** Löschen setzt `trashed_at`; der Eintrag verschwindet aus `/kb`, Glossar, Sitemap, Auto-Verlinkung und Suche. Wiederherstellen und endgültiges Löschen unter *Papierkorb* (`/admin/trash?type=kb_entry`); die allgemeine Löschfrist des Papierkorbs gilt.
- **Suche:** Aktive Einträge stehen im Suchindex (Typ `kb_entry`, DE `/kb/<slug>`, EN `/en/kb/<slug>`). Speichern, Papierkorb und Löschen aktualisieren den Index sofort; CSV-Importe und der Hardreset ebenfalls. Der stündliche Abgleich erfasst zusätzlich Änderungen ohne Hook (z. B. Kategorie umbenannt).
- **Auto-Verlinkung (Leistung, seit 4.3.6):** Die aktiven Einträge für die Verlinkung liegen im Cache (`kb_linking_entries_*`, 24 Stunden). Der Schlüssel enthält einen Stand aus Anzahl, IDs, letzter Änderung und einer Prüfsumme der verlinkungsrelevanten Felder. Diesen Stand bestimmt eine Abfrage über alle aktiven Einträge; ihr Ergebnis liegt bis zu 60 Sekunden im Cache (`kb_linking_version_*`, Filter `cms_kb_linking_version_ttl`, `0` = bei jeder Anfrage neu). Anlegen, Bearbeiten, Deaktivieren, Papierkorb, Wiederherstellen, Löschen und Import über Admin oder Import verwerfen ihn und wirken beim nächsten Seitenaufruf, auch ohne „Cache leeren“; Änderungen direkt in der Datenbank wirken nach höchstens 60 Sekunden. Plugins mit eigenem SQL rufen danach `EntryRepository::instance()->invalidateLinkingVersion()` auf. Je Seite prüft der Linker nur Einträge, deren Fokusbegriff oder Synonym im Text vorkommt; tausend Einträge kosten so kaum mehr als zehn.
- **Import/Export:** Typ „Knowledgebase-Eintrag“ unter *Werkzeuge → Import/Export*; Kategorien werden beim Import bei Bedarf angelegt.

### Öffentliche Seiten und Theme-Overrides

`/kb` (Übersicht mit Suche und Kategorien), `/kb/<slug>` (Eintrag mit Bereichen, verwandten Einträgen und Beiträgen, JSON-LD, sofern `enable_structured_data` an ist), `/glossar` (A–Z), `/glossar-sitemap.xml`; jeweils auch unter `/en/…`. Die öffentlichen Seiten nennen seit 4.4.6 nur Kategorien mit mindestens einem aktiven Eintrag. Vorlagen `views/knowledgebase/archive.php` und `single.php`; ein Theme überschreibt sie mit `themes/<theme>/knowledgebase/<vorlage>.php`. Stylesheets und Tooltip-Skript werden nur auf Seiten geladen, die sie brauchen.

### Gültigkeit: Ablaufdatum und Wiedervorlage

Der Eintrags-Editor hat in der Seitenspalte die Gruppe „Gültigkeit“ (Spalten `expires_at`, `review_due_at`, `expiry_notified_at`, `review_notified_at` in `kb_entries`; Indizes `idx_kb_expires`, `idx_kb_review_due`). Ein abgelaufener Eintrag wird vom stündlichen Cron auf **inaktiv** gesetzt (`is_active = 0`) oder, Einstellung *Bei Ablauf*, nur markiert; er verlinkt dann nicht mehr automatisch und die Eintragsseite liefert 404 (die Einstellung „410 Gone“ gilt nur für Beiträge und Seiten). Die Wiedervorlage erinnert den Redakteur einmal; Verwaltung und Hooks (`cms_content_expired`, `cms_content_review_due`, Typ `kb`) wie bei [POSTS.md](POSTS.md#gültigkeit-ablauf-und-wiedervorlage) beschrieben. Der Eintrags-Index löst die Suche über `cms_knowledgebase_entry_saved` neu auf.

### Hooks

`cms_knowledgebase_entry_saved` (auch nach Wiederherstellen), `cms_knowledgebase_entry_trashed`, `cms_knowledgebase_entry_deleted`, jeweils mit der Eintrags-ID. Siehe [HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md).

### Übernahme aus dem Plugin

Die Tabellen des Plugins werden weiterverwendet. `KnowledgebasePluginMigrator` bringt ältere Plugin-Stände auf das aktuelle Schema (Inhaltsbereiche, Papierkorb-Spalten, Aufteilung von Alt-HTML in Bereiche, fehlende Standardwerte, Kategorien aus den Einträgen); vorhandene Einstellungen bleiben. Das Plugin wird stillgelegt, alte Adressen `/admin/plugins/knowledgebase-dashboard/…` leiten auf die passenden Bereiche um.

### Rechte

`manage_knowledgebase` (Rollen-Gruppe „Knowledgebase“). Ohne dieses Recht ist weder Menüpunkt noch Seite erreichbar.
