# 365CMS Projektdokumentation | Admin: KI-Dienste (AI Services)

> **Stand:** 2026-12-30 | **Version:** 4.4.5 | **Status:** Stable
> **Routen:** `/admin/ai-services`, `/admin/ai-translation`, `/admin/ai-content-creator`, `/admin/ai-seo-creator`, `/admin/ai-settings` | **Core-Modul:** `ai_services` | **CSRF-Aktion:** `admin_ai_services`

## English (summary)

The optional sidebar group **AI Services** (*KI-Dienste*, visible only while the core module `ai_services` is active) holds four of the five admin screens. The fifth, *KI-Einstellungen*, is a tile under *Einstellungen* (Classic) or *Konfiguration* (Structured). All five share one controller, `CMS/admin/ai-page.php` (sections `overview`, `translation`, `content_creator`, `seo_creator`, `settings`), with `CMS/admin/modules/system/AiServicesModule.php` and the view `CMS/admin/views/system/ai-services.php`. Read access: administrator plus `manage_settings`, `manage_system` or `manage_ai_services`; write access: `manage_settings`. Two protected JSON endpoints serve the page/post editor: `POST /admin/ai-translate-editorjs` and `POST /admin/ai-generate-seo-metadata`. There are no public AI routes and AI output is never published automatically.

The complete user and technical documentation (providers, policies, quotas, contracts, prompts, security) is in **[../../ai/AI-SERVICES.md](../../ai/AI-SERVICES.md)**.

## Deutsch

### Seiten

| Menüpunkt | Route | Bereich | Aktionen |
|---|---|---|---|
| KI-Dashboard | `/admin/ai-services` | `overview` |: (Status, Nutzung, Quotas, letzte Läufe) |
| Übersetzung | `/admin/ai-translation` | `translation` | `save_translation`, `save_translation_prompts` |
| Inhaltsassistent | `/admin/ai-content-creator` | `content_creator` | `save_content_prompts`, `generate_content_draft` |
| SEO-Assistent | `/admin/ai-seo-creator` | `seo_creator` | `save_seo_prompts` |
| KI-Einstellungen (Kachel unter *Einstellungen* bzw. *Konfiguration*) | `/admin/ai-settings` | `settings` | `save_providers`, `delete_provider`, `save_features`, `save_logging`, `save_quotas`, `check_provider_health` |

Aktionen werden nur im passenden Bereich akzeptiert; unbekannte Aktionen werden abgelehnt.

### Berechtigungen

| Zweck | Capability |
|---|---|
| Seiten ansehen | `manage_settings`, `manage_system` oder `manage_ai_services` |
| Einstellungen ändern | `manage_settings` |
| Editor-Übersetzung | Rolle `admin`, dazu `manage_ai_services`, `manage_settings`, `use_ai_translation` oder Bearbeitungsrecht (`manage_pages` / `edit_all_posts`) |
| SEO-Metadaten im Editor | Rolle `admin`, dazu `manage_ai_services`, `manage_settings`, `use_ai_seo_meta` oder Bearbeitungsrecht |
| Alternativtext-Vorschlag in der Mediathek | Rolle `admin` und `manage_media` |

Alle KI-Seiten und die Endpunkte des Beitrags- und Seiteneditors setzen die Rolle `admin` voraus ([../users-groups/RBAC.md](../users-groups/RBAC.md)).

### KI für weitere Rollen (seit 4.4.3)

Im Editor [eigener Inhaltstypen](../pages-posts/CONTENT-TYPES.md) gibt es drei Schaltflächen: *Kurztext mit KI vorschlagen* (`use_ai_summary`), *Kurztext mit KI überarbeiten* (`use_ai_rewrite`) und *Mit KI aus dem Deutschen übersetzen* (`use_ai_translation`). Admins sehen sie, sobald die Funktion eingeschaltet und beim aktiven Provider freigegeben ist. Andere Rollen brauchen zusätzlich:

1. das Bearbeitungsrecht am Inhaltstyp (`edit_content_<typ>` oder `manage_content_<typ>`),
2. das Recht `use_ai_*` der Funktion,
3. ein Kontingent unter *KI-Einstellungen → Quotas & technische Limits → KI für weitere Rollen*: Anfragen und Zeichen je Konto und Tag. Es ersetzt für diese Konten das allgemeine Tageskontingent; ein leeres Feld lässt die KI für die Rolle zu.

Kontingente für Provider-Aufrufe je Konto und Anfragen je Provider und Monat gelten für alle. Eine Übersetzung läuft Block für Block und zählt je 40 Blöcke als eine Anfrage (bei Admins immer als eine); als Zeichen zählen auch die Strukturdaten der Blöcke. Ist das Kontingent verbraucht, sagt der Editor das. Die Vorschläge stehen nur im Formular, lassen sich rückgängig machen und werden erst mit dem Speichern übernommen. Datenweitergabe an externe Provider gilt auch hier nur nach ausdrücklicher Freigabe.

Endpunkt: `POST /admin/ai-assist` (CSRF-Aktion `admin_ai_assist`).

### Provider

Unterstützte Typen: `mock` (lokal, Standard), `openai`, `mistral`, `openrouter` (OpenAI-kompatibel), `azure_openai`, `ollama` (selbst gehostet). Pro Provider: Endpunkt, Modell bzw. Deployment, API-Version, Secret (verschlüsselt), freigegebene Funktionen (Übersetzung, Umschreiben, Zusammenfassung, SEO, Editor.js), erlaubte Sprachen, Profil/Beta, erlaubte interne Hosts (Ollama). Ein Fallback-Provider springt nur bei vorübergehenden Fehlern ein.

**Schutzmechanismen:** Cloud-Endpunkte nur über HTTPS, Ollama nur auf exakt freigegebenen internen Hosts, Datenweitergabe an externe Provider muss ausdrücklich aktiviert sein (`ai_external_provider_data_sharing_enabled`), atomare Quotas (Tabelle `cms_ai_quota_usage`, seit 4.3.6 auch Provider-Aufrufe je Nutzer und Tag und höchstens 40 Provider-Aufrufe je Anfrage), Retry max. 2, gespeicherter API-Key wird bei neuem Endpoint-Host verworfen, keine Speicherung von Rohprompts oder Volltexten im Log.

### Einbindung im Editor

- **Übersetzen:** Button „Mit AI nach EN übersetzen“ im Seiten-/Beitragseditor; blockweise Requests, Vorschau/Diff vor Übernahme.
- **SEO-Metadaten:** erzeugt Meta-Titel, -Beschreibung, Fokus-Keyphrase, Social-Texte u. a. aus dem Inhalt; nur sichtbar, wenn `ai_services_enabled`, `ai_seo_meta_enabled` und `ai_editorjs_enabled` aktiv sind und der Provider die Editor-Sprache erlaubt.
- **Alternativtexte (seit 4.4.1):** *Medien → Bild bearbeiten → Vorschlag erzeugen*. Ab Werk aus. Nötig sind `ai_alt_text_enabled`, die Freigabe *Bilder (Alternativtexte)* beim aktiven Anbieter und ein Modell, das Bilder verarbeitet; bei externen Anbietern zusätzlich die Datenweitergabe. Übertragen wird ein verkleinertes JPEG ohne Metadaten und Dateiname. Je Bild zählen 1000 Zeichen zum Kontingent.
- Ergebnisse sind immer Vorschläge; gespeichert wird erst mit dem normalen Speichern.

### Typische Einrichtung

1. `/admin/modules`: Modul `ai_services` aktiv.
2. `/admin/ai-settings`: Provider anlegen, Secret hinterlegen, Funktionen und Sprachen freigeben, `check_provider_health`.
3. Globale Feature-Schalter setzen, Quotas festlegen, Logging-Modus wählen.
4. Prompt-Vorlagen unter Übersetzung / Inhaltsassistent / SEO-Assistent anpassen (optional).
5. Im Editor testen und Ergebnisse redaktionell prüfen.

### Verwandte Dokumente

[../../ai/AI-SERVICES.md](../../ai/AI-SERVICES.md) (vollständige Referenz) · [../../ai/AI-ASSETS.md](../../ai/AI-ASSETS.md) · [../system-settings/MODULES.md](../system-settings/MODULES.md) · [../pages-posts/PAGES.md](../pages-posts/PAGES.md)
