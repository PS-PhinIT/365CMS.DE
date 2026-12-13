# 365CMS Projektdokumentation | Admin: Recht & Datenschutz

> **Stand:** 2026-12-13 | **Version:** 4.2.24 | **Status:** Stable

## English (summary)

This folder documents the admin area **Legal** (*Recht & Datenschutz*, core module `legal`): legal texts (imprint, privacy policy, terms, revocation, accessibility statement) edited with the EditorJS block editor and saved only with the checkbox „Rechtstexte geprüft“, the cookie/consent manager, GDPR data requests (access/export Art. 15 and erasure Art. 17) and retention periods. All pages require `manage_settings`.

## Deutsch

| Menüpunkt | Route | Dokument |
|---|---|---|
| Rechtstexte | `/admin/legal-sites` | [LEGAL.md](LEGAL.md), Erklärung zur Barrierefreiheit: [ACCESSIBILITY.md](ACCESSIBILITY.md) |
| Cookie-Manager | `/admin/cookie-manager` (Alt-Route `/admin/cookies`) | [COOKIES.md](COOKIES.md) |
| Auskunft & Löschen | `/admin/data-requests` | [DSGVO.md](DSGVO.md), [DELETION-REQUESTS.md](DELETION-REQUESTS.md) |
| Löschfristen | `/admin/data-retention` | [DATA-RETENTION.md](DATA-RETENTION.md) |

Die Alt-Routen `/admin/privacy-requests` und `/admin/deletion-requests` (sowie `/admin/data-access`, `/admin/data-deletion`) leiten auf `/admin/data-requests` um.

### Zusammenspiel

```text
Rechtsprofil (Firma, Kontakt, Dienste) ──► Vorlagen ──► Block-Editor + Haken „Rechtstexte geprüft“ ──► zugeordnete Seiten „Impressum“, „Datenschutz“, „AGB“, „Widerruf“
                                                             │
Cookie-Manager (Kategorien, Dienste, Banner) ──► Consent im Frontend ──► Analytics/Marketing/Medien laden
                                                             │
Mitglied: /member/privacy ──► Export (sofort) / Löschantrag (30 Tage Frist) ──► /admin/data-requests
```

> **Hinweis:** Die mitgelieferten Vorlagen sind ein Startpunkt und ersetzen keine Rechtsberatung. Speichern und Veröffentlichen verlangen den Haken „Rechtstexte geprüft“; beim Speichern eines Bereichs erhält eine zugeordnete Seite den Text (siehe [LEGAL.md](LEGAL.md#pflicht-haken-rechtstexte-geprüft)).

### Verwandte Bereiche

- Lokale Schriften statt Google Fonts: [../themes-design/FONTS.md](../themes-design/FONTS.md)
- Tracking-Dienste: [../seo/ANALYTICS.md](../seo/ANALYTICS.md)
- Rechtliche Links auf den Login-Seiten: [../themes-design/CMS-LOGINPAGE.md](../themes-design/CMS-LOGINPAGE.md)
- Datenschutz im Member-Bereich: [../../member/MEMBER-SECURITY.md](../../member/MEMBER-SECURITY.md)
