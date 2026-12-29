# 365CMS Projektdokumentation | KI-Assets

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Stable | **Website:** [365CMS.DE](https://365cms.de/)
> **Kurzbeschreibung:** User and technical reference for the AI-related JavaScript and the server-side AI layer.

# 365CMS AI: Assets

## English

### User-friendly guide

The AI administration uses two browser assets:

- `CMS/assets/js/admin-ai-services.js` powers provider form field switching, content-draft copy-to-clipboard, and provider deletion confirmation.
- `CMS/assets/js/admin-content-editor.js` connects the page/post editor with block-by-block translation (`/admin/ai-translate-editorjs`), the SEO metadata generator (`/admin/ai-generate-seo-metadata`) and preview/diff workflows.

The server side is implemented by the CMS itself (`CMS/core/Services/AI/`). Since 4.3.4 the unused Symfony AI Platform library is no longer shipped.

Administrators do not install or update these files through the CMS. Use the documented admin routes and normal deployment process. If an AI screen loses its dynamic behavior, first verify that the corresponding asset is present, loaded with the current asset loader, and not blocked by the Content Security Policy.

### Technical reference

`CMS/assets/js/admin-ai-services.js` is loaded for the shared AI admin view. It reads provider catalog/value JSON from `data-*` attributes, toggles provider-specific fields, preserves configured values, handles clipboard fallback, and confirms deletion of the active provider and its stored secret. It contains no provider credentials and does not call an AI endpoint directly.

`CMS/assets/js/admin-content-editor.js` is the editor integration layer for the protected translation endpoint, preview/diff handling, localized result fields, and request state. The endpoint and CSRF contract remain server-side; JavaScript is not an authorization boundary.

| Asset or integration | Responsibility |
|---|---|
| `CMS/assets/js/admin-ai-services.js` | AI settings and content-draft UI behavior |
| `CMS/assets/js/admin-content-editor.js` | Editor.js AI translation and review UI |
| `CMS/core/Services/AI/` | CMS provider adapters, policy, quota, execution, and pipelines |
| `CMS/admin/ai-page.php` | AI admin route shell, actions, capabilities, and CSRF |

The provider adapters implement their own `AiProviderInterface` and call the providers through `CMS\Http\Client`.

### Maintenance and security rules

Keep the JavaScript CSP-compatible and external; do not add inline scripts or secrets. Keep AI calls in the PHP service layer, preserve private/no-index response headers, and validate every request server-side.

## Deutsch

### Anwenderleitfaden

Die AI-Administration verwendet zwei Browser-Assets:

- `CMS/assets/js/admin-ai-services.js` steuert Provider-Felder, das Kopieren von Content-Entwürfen und die Löschbestätigung für Provider.
- `CMS/assets/js/admin-content-editor.js` verbindet den Seiten-/Beitragseditor mit der blockweisen Übersetzung (`/admin/ai-translate-editorjs`), dem SEO-Metadaten-Generator (`/admin/ai-generate-seo-metadata`) sowie Preview-/Diff-Abläufen.

Die Serverseite setzt das CMS selbst um (`CMS/core/Services/AI/`). Seit 4.3.4 wird die ungenutzte Bibliothek Symfony AI Platform nicht mehr mitgeliefert.

Administratoren installieren oder aktualisieren diese Dateien nicht im CMS. Verwenden Sie die dokumentierten Admin-Routen und den regulären Deployment-Prozess. Wenn eine AI-Seite ihre dynamischen Funktionen verliert, prüfen Sie zuerst das Vorhandensein des Assets, die Einbindung über den aktuellen Asset-Loader und mögliche CSP-Blockierungen.

### Technische Referenz

`CMS/assets/js/admin-ai-services.js` wird für die gemeinsame AI-Adminansicht geladen. Das Script liest Provider-Katalog- und Wertdaten aus `data-*`-Attributen, schaltet typabhängige Felder, erhält konfigurierte Werte, bietet eine Clipboard-Alternative und bestätigt das Löschen des aktiven Providers mitsamt Secret. Es enthält keine Zugangsdaten und ruft AI-Provider nicht direkt auf.

`CMS/assets/js/admin-content-editor.js` bildet die Editor-Integration für den geschützten Übersetzungsendpoint, Preview-/Diff-Verarbeitung, lokalisierte Ergebnisfelder und Request-Zustände. Endpoint- und CSRF-Vertrag bleiben serverseitig; JavaScript ist keine Berechtigungsgrenze.

| Asset oder Integration | Aufgabe |
|---|---|
| `CMS/assets/js/admin-ai-services.js` | UI-Verhalten für AI-Einstellungen und Content-Entwürfe |
| `CMS/assets/js/admin-content-editor.js` | AI-Übersetzung und Review-UI im Editor.js |
| `CMS/core/Services/AI/` | CMS-Adapter, Policy, Quotas, Ausführung und Pipelines |
| `CMS/admin/ai-page.php` | Admin-Routes, Actions, Capabilities und CSRF |

Die Provider-Adapter implementieren ein eigenes `AiProviderInterface` und sprechen die Provider über `CMS\Http\Client` an.

### Wartungs- und Sicherheitsregeln

JavaScript bleibt CSP-kompatibel und extern; Inline-Scripts und Secrets sind unzulässig. AI-Aufrufe bleiben in der PHP-Service-Schicht, private/no-index-Header bleiben erhalten und jeder Request wird serverseitig validiert.
