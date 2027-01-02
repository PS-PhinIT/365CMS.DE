# 365CMS Projektdokumentation | Admin: Inhalts-Einstellungen

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Route:** `/admin/settings?tab=content` | **Capability:** `manage_settings`

## English (summary)

The sidebar entry *Pages & Posts → Settings* opens the `content` tab of the general settings page (`CMS/admin/settings.php` → `CMS/admin/modules/settings/SettingsModule.php` → `CMS/admin/views/settings/general.php`). It controls the editor type, default statuses, editor widths, post permalink structure, archive bases for categories/tags (DE/EN) and offers a repair action for imported slugs. Since 4.5.0 the card *Voreinstellungen für den Block-Editor* sets defaults for new links (follow by default, domain lists for `sponsored` and `nofollow`), spacing and new blocks. Existing content is never changed.

## Deutsch

### Einstellungen

| Feld | Option in `cms_settings` | Werte / Standard |
|---|---|---|
| Editor | `setting_editor_type` | `editorjs` (Standard) oder `suneditor` |
| Voreinstellungen für den Block-Editor | `setting_editor_defaults` | JSON, leer oder fehlend = Werkseinstellung, siehe [unten](#voreinstellungen-für-den-block-editor-seit-450) |
| Standardstatus Seiten | `setting_page_default_status` | `draft` (Standard), `published`, `private` |
| Standardstatus Beiträge | `setting_post_default_status` | `draft` (Standard), `published` |
| Veröffentlichung braucht eine zweite Person | `setting_content_review_second_person` | `0` (Standard) / `1`: eigene oder selbst eingereichte Beiträge und Seiten nur einreichen, freigeben muss ein anderes Konto ([REVIEW.md](REVIEW.md)) |
| Änderungen an veröffentlichten Inhalten brauchen eine Freigabe (4.5.0) | `setting_content_draft_required` | `1` bei Neuinstallationen, fehlend oder `0` = aus. Konten ohne Veröffentlichungsrecht ändern Veröffentlichtes nur über die Arbeitsfassung ([REVIEW.md](REVIEW.md#freigabepflicht-seit-450)) |
| Alarm bei wartender Freigabestufe nach Tagen (4.5.1) | `setting_content_approval_overdue_days` | `3` (Standard), 0 = aus ([REVIEW.md](REVIEW.md#freigabestufen-seit-451)) |
| Freigabestufen (4.5.1) | Tabelle `cms_content_approval_stages`, Typen in `setting_content_approval_types` | je Inhaltstyp ein eigenes Formular unter den übrigen Einstellungen, bis zu fünf Stufen; ohne Stufen bleibt die einfache Freigabe ([REVIEW.md](REVIEW.md#freigabestufen-seit-451)) |
| Editorbreite Seiten / Beiträge | `setting_page_editor_width`, `setting_post_editor_width` | 320–1600 px, Schrittweite 10. Die Breite für Seiten wirkt seit 4.1.0 (vorher ohne Ausgabe) |
| Beitrags-Permalinks | `setting_post_permalink_structure`, `setting_post_permalink_custom` | Presets `blog` (`/blog/%postname%`), `slug`, `year`, `dated`, `custom` |
| Kategorie-Archiv DE / EN | `routing.category_base_de`, `routing.category_base_en` | `kategorie` / `category` |
| Tag-Archiv DE / EN | `routing.tag_base_de`, `routing.tag_base_en` | `tag` / `tag` |

**Validierung:**
- Beim Preset `custom` ist eine Struktur Pflicht, erlaubt sind `%year%`, `%monthnum%`, `%day%`, `%postname%` (z. B. `/wissen/%postname%`).
- Kategorie- und Tag-Basis müssen je Sprache unterschiedlich sein, sonst würden beide Archive dieselbe URL belegen.
- Fehlerhafte Felder werden markiert (`aria-invalid`), die Eingaben bleiben erhalten.

### Voreinstellungen für den Block-Editor (seit 4.5.0)

Der Bereich steht unter dem Feld „Editor“ und ist sichtbar, wenn der Block-Editor gewählt ist. Beim Wechsel zum klassischen Editor bleiben die Werte erhalten. Seiten, Beiträge und die übrigen Inhalte mit Block-Editor nutzen sie weiter.

Die Vorgaben gelten nur für **neue** Links und **neue** Blöcke. Vorhandene Links, Blöcke und ihre Werte bleiben unverändert, auch beim Öffnen und Speichern. Im Editor lässt sich jede Vorgabe je Link und Block ändern. Zwei Einstellungen wirken bei der Ausgabe und damit auf alle Inhalte: der Abstand zwischen Blöcken und `nofollow` in Forenbeiträgen.

#### Links

| Linkart | Empfehlung |
|---|---|
| Interne Links | immer Folgen |
| Redaktionelle externe Links (Dokumentation, Quellen, Werkzeuge) | Folgen |
| Bezahlte Beiträge und Links, Affiliate | `rel="sponsored"` |
| Kommentare, Forenbeiträge | `rel="ugc"`, bei Bedarf zusätzlich `nofollow` |
| Seiten, denen Du nicht vertraust | `rel="nofollow"` |

„Folgen“ ist der Normalfall. Pauschales `nofollow` auf alle externen Links verbessert das Ranking nicht.

| Feld | Werkseinstellung | Wirkung |
|---|---|---|
| Neue externe Links | Folgen | Vorauswahl im Link-Panel, bei Button, Link-Karte und beim Einfügen: Folgen, Nicht folgen, Bezahlt / Werbung, Nutzerinhalt. Interne Links beginnen immer mit „Folgen“ |
| Neue externe Links in neuem Tab öffnen | an | Vorauswahl „In neuem Tab öffnen“. Ausgeschaltet öffnen auch neue Buttons, Link-Karten und eingefügte Links im selben Tab. Eingefügte Links, deren Quelle einen neuen Tab nennt, behalten ihn |
| Domains für bezahlte Links und Affiliate | leer | neue Links dorthin beginnen mit `sponsored` |
| Domains, denen Du nicht vertraust | leer | neue Links dorthin beginnen mit `nofollow` |
| Links in Forenbeiträgen zusätzlich „nofollow“ | an | Links in Forenbeiträgen und Signaturen tragen immer `ugc`. Ausgeschaltet entfällt `nofollow` bei der Ausgabe, die gespeicherten Beiträge bleiben, wie sie sind |

- **Domainlisten:** je Zeile eine Domain, höchstens 200 je Liste. Unterdomains zählen mit (`partner.example` gilt auch für `go.partner.example`). Vollständige Adressen, `www.`, Pfade und Umlaute sind erlaubt, gespeichert wird die Domain. Eine Zeile ohne gültige Domain verhindert das Speichern, die Meldung nennt sie.
- **Vorrang:** Die Domainlisten gehen der allgemeinen Vorauswahl vor. Steht eine Domain in beiden Listen, erhält der Link `sponsored` und `nofollow`. Wer die Beziehung im Panel selbst wählt, behält seine Wahl, auch wenn sich die Adresse danach ändert.
- **Einfügen:** Trägt ein eingefügter Link schon `nofollow`, `sponsored` oder `ugc`, bleibt es dabei. Links, die aus einem Editor des CMS kopiert oder ausgeschnitten wurden, behalten Beziehung und Ziel, auch ganze Blöcke und in einem anderen Beitrag. Dafür merkt sich der Browser die letzte Kopie einen Tag lang als Prüfsummen, ohne Adressen und Texte. In einem anderen Browser gelten die Links als neu.
- **Eigene Website:** Adressen mit und ohne `www.` gelten bei der Vorauswahl als intern.
- **Button und Link-Karte:** „In neuem Tab öffnen“ (Button) und „Externe Adresse in neuem Tab öffnen“ (Link-Karte) stehen in den Optionen des Blocks. Vorhandene Blöcke öffnen wie bisher in einem neuen Tab.
- **Vorhandene Links** zu einer gelisteten Domain ändert das CMS nicht. Das Link-Panel weist darauf hin.
- **Kommentare** enthalten keine Links.
- **Beiträge mit Kennzeichnung „Anzeige“** haben eine eigene Einstellung unter *SEO → Technisches SEO* ([SEO.md](../seo/SEO.md#kennzeichnung-anzeige-und-werbelinks)).

#### Abstände und neue Blöcke

| Feld | Werkseinstellung | Auswahl |
|---|---|---|
| Abstand zwischen Blöcken | Vorgabe des Themes | Eng, Normal, Weit. Gilt sofort für alle Inhalte auf der Website und in der Vorschau, auch in Vorlagen, Spalten und Akkordeons. Abstand-Blöcke, „Bild + Text“ und Absätze mit eigenem Abstand behalten ihren Wert |
| Höhe neuer Abstand-Blöcke | 40 px | 10 bis 200 px |
| Linienstärke neuer Trenner | 2 px | 1 bis 6 px |
| Ebene neuer Überschriften | H2 | H2 bis H4 |
| Art neuer Listen | Aufzählung | Nummeriert, Checkliste |
| Gestaltung neuer Zitate | Balken | Karte, Minimal, Anführungszeichen |
| Art neuer Hinweise | Info | Erfolg, Warnung, Gefahr |
| Breite, Ausrichtung, Rahmen neuer Bilder | Normal, Mittig, ohne Rahmen | wie in den Bildoptionen |
| Spalten neuer Galerien | 3 | 2 bis 6 |
| Farbe, Ausrichtung neuer Buttons | Primär, Links | wie in den Button-Optionen |
| Neue Tabellen mit Kopfzeile | aus | an |

Mit „Vorgabe des Themes“ ist die Ausgabe dieselbe wie ohne Einstellung. Sonst trägt jeder Block eine Klasse `cms-block-gap--tight`, `--normal` oder `--wide` ([COMPONENTS.md](../../theme/COMPONENTS.md#abstand-zwischen-blöcken)).

Entstehen Blöcke aus eingefügtem HTML, nutzen Zitate, Trenner und Bilder die Vorgaben. Überschriftenebene, Listenart und Tabellen richten sich nach der Quelle.

**Auf Werkseinstellung zurücksetzen** steht am Ende des Bereichs und fragt nach (`action=reset_editor_defaults`, `SettingsModule::resetEditorDefaults()`). Es leert auch beide Domainlisten. Inhalte und Editorwahl bleiben.

### Wartungsaktion „Importierte Slugs reparieren“

`action=repair_imported_slugs` (`SettingsModule::repairImportedSlugs()`) bereinigt Slugs, die z. B. beim WordPress-Import mit Sonderzeichen, Prozent-Kodierung oder Dubletten angelegt wurden. Vorher ein Backup erstellen (`/admin/backups`).

### Allgemeine Einstellungen (Tab `general`)

Die übrigen Felder der Seite (Website-Name, URL, Logo, Favicon, Sprache, Zeitzone, Datumsformate, Beiträge pro Seite, Kommentare, Wartungsmodus, Marketplace-URLs, Site-URL-Migration) sind in [../system-settings/SYSTEM.md](../system-settings/SYSTEM.md) beschrieben.

### Auswirkungen

- Seit 4.5.0 ändert das Speichern im Tab `general` die Inhalts-Einstellungen nicht mehr. Vorher setzte es Editorwahl, Standardstatus und Permalinks auf den Standard zurück.
- Eine Änderung der Permalink-Struktur ändert alle Beitrags-URLs. Für bestehende Links sollten Weiterleitungen angelegt werden ([../seo/REDIRECTS.md](../seo/REDIRECTS.md)).
- Die Archiv-Basen wirken auf `ThemeRouter`/`ThemeArchiveRepository` und auf Sitemap-URLs.

### Verwandte Dokumente

[PAGES.md](PAGES.md) · [POSTS.md](POSTS.md) · [REVIEW.md](REVIEW.md) · [../system-settings/SYSTEM.md](../system-settings/SYSTEM.md)
