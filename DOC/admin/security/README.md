# 365CMS Projektdokumentation | Admin: Sicherheit

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Stable

## English (summary)

This folder documents the admin area **Security** (core module `security`): anti-spam, application firewall and security audit. All pages require `manage_settings`.

## Deutsch

| Menüpunkt | Route | Dokument |
|---|---|---|
| Anti-Spam | `/admin/antispam` | [ANTISPAM.md](ANTISPAM.md) |
| Firewall | `/admin/firewall` | [FIREWALL.md](FIREWALL.md) |
| Audit | `/admin/security-audit` | [SECURITY-AUDIT.md](SECURITY-AUDIT.md) |
| Login & Sperren (Einstellungen) | `/admin/settings?tab=security` | [LOGIN-THRESHOLDS.md](LOGIN-THRESHOLDS.md) |
| SSO mit Microsoft Entra ID | `/admin/settings?tab=sso` | [SSO-ENTRA.md](SSO-ENTRA.md) |

### Schutzschichten im Überblick

| Schicht | Komponente |
|---|---|
| Transport | HTTPS-Erzwingung (`CMS_HTTPS_REDIRECT_STRATEGY`), HSTS |
| Header | CSP mit Nonces und Trusted Types (`frame-src` seit 4.2.17 nur für die Einbettungen aus dem Anbieterkatalog `EditorJs\EmbedProviders`), `X-Content-Type-Options`, `X-Frame-Options`, Referrer-Policy, Permissions-Policy, Cross-Origin-Resource-Policy (`CMS\Security`) |
| Anfrage | Firewall-Regeln und Rate-Limit (`SecurityRuntimeService`) |
| Anmeldung | Login-Sperre nach Fehlversuchen, MFA, Passkeys, Passwortrichtlinie ([../users-groups/AUTH-SETTINGS.md](../users-groups/AUTH-SETTINGS.md)), Entra-ID-SSO ([SSO-ENTRA.md](SSO-ENTRA.md)), LDAP im öffentlichen Login (seit 4.3.0) mit eigener Sperre je Verzeichniskonto (seit 4.3.2) |
| Formulare | CSRF-Token je Aktion, Anti-Spam |
| Daten | Prepared Statements, HTMLPurifier für Rich-Text, Upload-Prüfung |
| Nachweis | Audit-Log, Sicherheits-Log (seit 4.2.17 nach 7 Tagen gelöscht), Sicherheits-Audit |

Weitere Details zum Sicherheitsmodell: [../../core/SECURITY.md](../../core/SECURITY.md).
