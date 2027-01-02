# 365CMS Projektdokumentation | Admin: Rechtsseiten

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable
> **Route:** `/admin/legal-sites` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_legal_sites` | **Core-Modul:** `legal`

## English (summary)

`/admin/legal-sites` (`CMS/admin/legal-sites.php` → `CMS/admin/modules/legal/LegalSitesModule.php` → `CMS/admin/views/legal/sites.php`) manages four legal texts, imprint, privacy policy, terms and revocation, based on a **legal profile** (company data, contacts, services in use) and DACH templates (template version `2026.12.13`). Every area is edited with the EditorJS block editor and stored as EditorJS JSON. Saving or publishing requires the checkbox **„Rechtstexte geprüft“**; each confirmation is written to the audit log and shown per area („geprüft am … von …“). Templates contain no review or origin notice; the profile's jurisdiction note is shown in the admin only. Actions: `save`, `save_profile`, `generate`, `create_page`, `create_all_pages`, `save_accessibility`, `review_accessibility`.

## Deutsch

### Die vier Rechtstexte

| Typ | Seitentitel | Slug | Option (Text) | Option (Seiten-ID) |
|---|---|---|---|---|
| `imprint` | Impressum | `impressum` | `legal_imprint` | `imprint_page_id` |
| `privacy` | Datenschutzerklärung | `datenschutz` | `legal_privacy` | `privacy_page_id` |
| `terms` | AGB | `agb` | `legal_terms` | `terms_page_id` |
| `revocation` | Widerrufsbelehrung | `widerruf` | `legal_revocation` | `revocation_page_id` |

Seit 4.0.0 kommt die **Erklärung zur Barrierefreiheit** hinzu (`accessibility`, `/barrierefreiheit`, Option `accessibility_page_id`); sie wird aus Feldern erzeugt statt frei geschrieben: [ACCESSIBILITY.md](ACCESSIBILITY.md). Ihr Bereich zeigt den erzeugten Text im Editor nur lesend.

### Block-Editor und Speicherformat

Jeder Bereich nutzt denselben Block-Editor wie die Seiten (EditorJS, dieselben Bundles, CSP-Nonce und Trusted Types). Gespeichert wird EditorJS-JSON, in der Option des Bereichs und im Inhalt der veröffentlichten Seite.

- **Erlaubte Blöcke (seit 4.2.22):** dieselben wie bei Seiten, also auch Abstand, Trenner, Spalten, Bild, Button, Akkordeon und Bild + Text. Der Server bereinigt sie mit demselben `EditorJsSanitizer` wie Seiteninhalte, und sie kommen unverändert in der zugeordneten Seite an. Nur Blocktypen, die auch eine Seite nicht speichert, entfernt der Server und nennt sie in der Meldung. Einbettungen fremder Anbieter laden öffentlich erst nach Klick oder Einwilligung in „Externe Medien“. Bis 4.2.21 waren nur Textblöcke erlaubt.
- **Bereinigung:** Der Server bereinigt jeden Block mit dem EditorJS-Sanitizer und begrenzt den Inhalt auf 200 000 Zeichen je Bereich. Ein längerer Inhalt wird abgelehnt, nichts wird gekürzt.
- **Bestandstexte im HTML-Format** wandelt der Editor beim Öffnen verlustfrei in Blöcke um (Überschriften, Absätze mit Fett, Kursiv, Links und Zeilenumbrüchen, Listen). Gespeichert wird danach JSON. Bis zum nächsten Speichern bleibt der Bestand unverändert und wird öffentlich weiter korrekt ausgegeben.
- **Öffentliche Ausgabe:** Seiten mit JSON rendert der EditorJS-Renderer, HTML-Bestand der bisherige Weg. Die englische Fassung der Erklärung zur Barrierefreiheit wird ebenfalls als JSON gespeichert.

### Pflicht-Haken „Rechtstexte geprüft“

Vor jedem Speichern oder Veröffentlichen eines Rechtstexts steht der Haken **„Rechtstexte geprüft“** mit dem Hinweis „Ich habe die Texte inhaltlich geprüft und an mein Angebot angepasst.“ Er ist nie vorbelegt.

| Vorgang | Ohne Haken | Mit Haken |
|---|---|---|
| Bereich speichern, „Alle Standardwerte speichern“ | abgelehnt, Eingaben bleiben im Formular | gespeichert, Prüfvermerk je Bereich; ist eine Seite zugeordnet, erhält sie den Text (Titel, Adresse und Status der Seite bleiben, Audit-Eintrag `legal.page.content_sync`, seit 4.2.22) |
| „Speichern und Seite erstellen/aktualisieren“ | abgelehnt | Text gespeichert, Seite mit diesem Text angelegt oder aktualisiert |
| „Alle Seiten erzeugen“ | abgelehnt | alle Seiten mit den gespeicherten Texten; leere Bereiche aus der Vorlage |
| Barrierefreiheit speichern oder Prüfung bestätigen | abgelehnt, Felder bleiben erhalten | gespeichert, Prüfvermerk |
| Standardwerte (`save_profile`) | ohne Haken möglich, weil nur Stammdaten gespeichert werden | |

Mit Haken schreibt das Modul je Bereich `legal_<typ>_reviewed_at` (Zeitpunkt) und `legal_<typ>_reviewed_by` (Benutzername) sowie einen Audit-Eintrag `legal.texts.reviewed` mit Benutzer, Bereichen, Vorgang und Zeitpunkt. Die Karte jedes Bereichs zeigt „geprüft am … von …“ oder „Noch nicht als geprüft bestätigt“.

### Bedienung per Tastatur und Bildschirmleser

Die fünf Bereiche des Rechtsprofils (Unternehmensprofil, Adresse & Kontakt, Register & Pflichtangaben, Datenschutz-Setup, Website-Funktionen) sind seit 4.3.4 Reiter nach WAI-ARIA (`role="tab"` mit `aria-selected` und `aria-controls`, Bereiche als `tabpanel`). Nur der aktive Reiter liegt in der Tab-Reihenfolge; Pfeil links/rechts wechselt den Reiter, Pos1 und Ende springen zum ersten bzw. letzten. Bei 320 px Fensterbreite bricht der Button „Alle Standardwerte speichern & Dokumente aktualisieren“ um, und lange Wörter in Editor-Blöcken (etwa die Überschrift „Erklärung zur Barrierefreiheit“) brechen um, statt die Seite seitlich scrollen zu lassen.

### Vorlagen ohne Prüf- und Herkunftshinweis

Die Vorlagen enthalten keinen Hinweis auf ihre Herkunft, das Vorlagenprofil oder eine ausstehende Prüfung. Die Prüfung bestätigt der Betreiber mit dem Haken, nicht der veröffentlichte Text. Der Hinweis des Vorlagenprofils (`jurisdiction_note`) erscheint nur im Admin unter den Standardwerten.

**Altbestand:** Texte und Seiten aus Versionen vor 4.2.17 können den Absatz „Technische Vorlage – bitte prüfen: …“ und die Zeile „DACH-Profil: …“ enthalten. Beim ersten Aufruf von `/admin/legal-sites` durch einen berechtigten Admin entfernt das Modul genau diese Absätze einmalig aus den gespeicherten Texten (`legal_*`) und aus veröffentlichten Seiten. Jede geänderte Seite erhält vorher eine Revision, die Seite meldet die bereinigten Texte und Seiten, das Audit-Log enthält `legal.notice.cleanup`. Die Markierung `legal_template_notice_cleanup` verhindert eine Wiederholung; schlägt die Bereinigung fehl, bleibt sie offen und läuft beim nächsten Aufruf erneut. Zusätzlich entfernt jedes Speichern und Veröffentlichen diese Absätze.

### Rechtsprofil (`save_profile`)

Das Profil (`legal_profile_*`) füllt die Vorlagen automatisch:

| Gruppe | Felder |
|---|---|
| Anbieter | Rechtsform/Typ, Firmenname, Inhaber, Geschäftsführung, Straße, PLZ, Ort, Land, Telefon, E-Mail, Website |
| Register & Steuer | Registergericht, Registernummer, USt-IdNr. |
| Verantwortlich | Inhaltlich Verantwortlicher, Datenschutz-Kontakt (Name, E-Mail) |
| Hosting | Hosting-Anbieter und -Adresse |
| Eingesetzte Dienste | Analyse-Dienst (selbst gehostet?), Newsletter-Anbieter, Zahlungsanbieter, externe Medien, Webfonts (Anbieter/Quelle), essenzielles Cookie (Name, Zweck) |
| Optionen | Minimaler Datenschutzmodus |

**Vorlagenprofil** (`legal_template_profile`): `dach_de` (Deutschland), `dach_at` (Österreich), `dach_ch` (Schweiz), `dach_generic` (neutrales Skelett).

**Website-Funktionen:** Unter den Schaltern zeigt die Seite, was die Einstellungen der Website melden: Cookie-Banner (Cookie-Manager), Registrierung (Anmeldeseiten), Kommentare (Kommentar-Einstellung und Community-Modul) und Reichweitenmessung (SEO-Analytics). Weicht ein Schalter ab, erscheint ein Warnhinweis. „Erkannte Einstellungen in die Schalter übernehmen“ setzt die Schalter nur im Formular; gespeichert wird erst mit „Standardwerte speichern“, damit keine Angabe still überschrieben wird.

### Aktionen

| Aktion | Wirkung |
|---|---|
| `save` | Rechtstexte und Seitenzuordnungen speichern; mit `publish_type` zusätzlich die Seite dieses Bereichs erstellen oder aktualisieren |
| `generate` | Text eines Typs aus Vorlage und Profil speichern (nur mit Haken; in der Oberfläche lädt „Aus Standardwerten generieren“ die Vorlage nur in den Editor) |
| `create_page` | CMS-Seite für einen Typ mit dem gespeicherten Text anlegen bzw. aktualisieren und die Seiten-ID speichern |
| `create_all_pages` | alle Seiten in einem Schritt |

Veröffentlicht wird immer der gespeicherte, geprüfte Text. „Speichern und Seite erstellen/aktualisieren“ lehnt einen leeren Bereich ab, weil sonst ungeprüfter Vorlagentext erscheinen würde. `create_page` und „Alle Seiten erzeugen“ füllen einen leeren Bereich aus der Vorlage; auch das geht nur mit dem Haken.

### Cookie-Manager

Die Textfelder des Cookie-Managers (Bannertext, Matomo-Hinweis, Dienstbeschreibungen, Skripte) sind keine Rechtstext-Seiten. Sie werden als reiner Text bzw. als Code verwendet und bleiben deshalb einfache Textfelder: [COOKIES.md](COOKIES.md).

### Verwendung im System

- Hat die Seite eine Arbeitsfassung, bleibt sie beim Erzeugen bestehen und die Meldung nennt sie. Wurde derselbe Inhalt dort geändert, fragt der Editor vor dem Veröffentlichen nach (4.5.0).
- Die Seiten-IDs werden im Footer des Themes und auf den CMS-Login-Seiten verlinkt. Der Checkout verwendet eigene Einstellungen (`terms_page_id`, `cancellation_page_id` in den Paketeinstellungen, siehe [../subscription/PACKAGES.md](../subscription/PACKAGES.md)).
- Nach Änderungen an eingesetzten Diensten (z. B. neues Tracking) Profil aktualisieren, Text im Editor neu erzeugen oder anpassen, prüfen, Haken setzen und die Seite aktualisieren.

### Verwandte Dokumente

[README.md](README.md) · [COOKIES.md](COOKIES.md) · [DSGVO.md](DSGVO.md)
