# 365CMS: Admin: Erklärung zur Barrierefreiheit

> **Stand:** 2026-12-13 | **Version:** 4.2.0 (Arbeitsstand 4.2.17) | **Status:** Stable
> **Route:** `/admin/legal-sites` (Karte *Erklärung zur Barrierefreiheit*) | **Capability:** `manage_settings`

## English (summary)

The legal pages module creates an accessibility statement (German and English) from a few fields: compliance status,
standard, legal basis, known issues, creation/review date and method, feedback contact and enforcement body. Saving can
update the assigned page (`/barrierefreiheit`, `/en/accessibility`) and add a footer link. A yearly reminder asks for a
review. Saving and confirming a review require the checkbox „Rechtstexte geprüft“. Pages are stored as EditorJS JSON.

## Deutsch

### Felder

| Feld | Hinweis |
|---|---|
| Stand der Vereinbarkeit | vollständig, teilweise (Standard) oder nicht vereinbar |
| Standard | Standard `WCAG 2.1 AA (EN 301 549)` |
| Rechtsgrundlage | z. B. BFSG oder Landesgesetz |
| Nicht barrierefreie Inhalte | je Zeile ein Punkt, DE und EN (höchstens 50) |
| Erstellt am / zuletzt geprüft / Prüfmethode | Erstelldatum ist Pflicht; Methode Selbstbewertung oder externe Prüfung |
| Feedback | Name, E-Mail, Telefon, Formular-Adresse |
| Durchsetzungsverfahren | Stelle, Anschrift, E-Mail, Adresse |
| Footer-Link | Link „Barrierefreiheit“ im Footer-Menü (`footer_legal`, sonst `footer`) |
| Seite aktualisieren | schreibt den Text in die zugeordnete Seite (`accessibility_page_id`) |

### Ablauf

1. Felder ausfüllen, den Haken „Rechtstexte geprüft“ setzen und speichern. Ohne Haken lehnt der Server ab und die Felder
   bleiben erhalten. Die Seite wird wie Impressum und Datenschutz angelegt bzw. zugeordnet (DE `/barrierefreiheit`,
   EN `/en/accessibility`), beide Fassungen als EditorJS-JSON.
2. Einmal im Jahr erinnert ein Hinweis im Admin an die Prüfung; *Heute überprüft* setzt das Prüfdatum und braucht ebenfalls
   den Haken. Jede Bestätigung steht mit Benutzer und Zeitpunkt im Audit-Log (`legal.texts.reviewed`).
3. Der Bereich „Erklärung zur Barrierefreiheit“ in der Liste der Rechtstexte zeigt den erzeugten Text nur lesend, weil er
   aus den Feldern entsteht. Er enthält keinen Prüf- oder Herkunftshinweis.


### Dateien

`CMS/core/Services/Legal/AccessibilityStatementService.php`, `CMS/admin/views/legal/accessibility-card.php`,
`CMS/admin/legal-sites.php`, `CMS/admin/modules/legal/LegalSitesModule.php`
