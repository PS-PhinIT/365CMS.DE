# 365CMS Projektdokumentation | Admin: API-Integrationen

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Entwicklungsstand 4.4.0
> **Route:** `/admin/api-integrations` | **Capability:** `api.manage` | **CSRF-Aktion:** `admin_api_integrations`

## English (summary)

Other systems read published content through a managed API without a CMS account. The API is off by default; while it is off, its routes do not exist. Admins create an integration with scopes, optional limits to content types, locales and IP networks, a rate limit and an expiry date. The secret is shown once and stored only as a bcrypt hash. An OAuth client exchanges `client_id` and `client_secret` for a 15-minute token; a fixed key is available for simple read-only tools. Revoking, expiring or rotating takes effect on the next request, also for tokens already issued. The API returns only what a visitor without an account can see. Endpoints, parameters and errors are described in `/api/v1/openapi.json`, generated from the same list that registers the routes, and in [API-REFERENCE.md](../../core/API-REFERENCE.md#verwaltete-api-seit-440).

## Deutsch

Über die verwaltete API lesen andere Systeme veröffentlichte Inhalte, zum Beispiel eine Mitarbeiter-App, ein Infobildschirm oder eine zweite Website. Sie brauchen dafür kein Konto. Ab Werk ist die API aus, dann gibt es ihre Adressen nicht.

### Einrichten

1. *Einstellungen → API-Integrationen* öffnen, **API eingeschaltet** setzen und speichern.
2. Unter **Neue Integration** einen Namen vergeben und die Anmeldung wählen:
   - **Client-ID und Geheimnis** (empfohlen): Das System holt sich damit Tokens, die 15 Minuten gelten.
   - **Fester Schlüssel**: für Werkzeuge, die keine Tokens abholen können. Er darf nur lesen.
3. Scopes wählen, bei Bedarf Inhaltstypen, Sprachen, IP-Adressen und ein Ablaufdatum eingrenzen.
4. Das **Geheimnis** aus der Erfolgsmeldung sofort beim anderen System hinterlegen. Es erscheint nur dieses eine Mal; gespeichert ist allein sein Hash.

Tokens brauchen einen Schlüssel mit mindestens 32 Zeichen in der `config.php` (`JWT_SECRET`, sonst `AUTH_KEY`). Fehlt er, weist die Seite darauf hin; feste Schlüssel funktionieren trotzdem.

### Scopes

| Scope | Wirkung |
|---|---|
| `content:read` | Inhalte, Kategorien, Schlagwörter, Sprachen und Sitemap-Adressen |
| `media:read` | Angaben zu Dateien, die in veröffentlichten Inhalten stehen |
| `search:read` | Suche in veröffentlichten Inhalten |
| `posts:write`, `api:token:rotate` | vorgemerkt, in 4.4 ohne Wirkung: Es gibt keine schreibenden Endpunkte, und Tokens enthalten sie nicht |

Ein Scope ist kein Recht eines Kontos. Er öffnet weder den Adminbereich noch die Endpunkte unter `/api/v1/admin/`.

### Was eine Integration sieht

- veröffentlichte Inhalte, deren Termin erreicht ist. Entwürfe, geplante, private und gelöschte Inhalte antworten wie nicht vorhandene;
- nur die gewählten Inhaltstypen und Sprachen, ohne Auswahl alle. Fassungen in anderen Sprachen nennt die API dem Client nicht;
- fehlt einer Sprachfassung Titel, Auszug oder Text, bleibt die Angabe leer, statt wie auf der Website den deutschen Text zu zeigen. Eigene Felder und nicht übersetzte Kategorienamen gelten für alle Sprachen;
- nur öffentliche eigene Felder, und in Verweisfeldern nur Ziele mit erlaubtem Inhaltstyp;
- nur Kategorien und Schlagwörter mit veröffentlichten Beiträgen;
- nur Dateien, die als Beitragsbild oder im veröffentlichten Text stehen. Der Verwendungsindex der Mediathek muss dafür einmal aufgebaut sein (*Medien-Werkzeuge*).

### Verwalten

| Aktion | Wirkung |
|---|---|
| Bearbeiten | gilt ab der nächsten Anfrage, auch für schon ausgestellte Tokens |
| Aktiv aus | Pause; Geheimnis bleibt gültig, sobald die Integration wieder aktiv ist |
| Geheimnis erneuern | altes Geheimnis und alle damit geholten Tokens gelten sofort nicht mehr |
| Widerrufen | endgültig; der Eintrag bleibt stehen, damit eine weitere Verwendung auffällt |
| Löschen | erst nach dem Widerruf, samt Nutzungszahlen. Die Einträge im Audit-Protokoll bleiben |

Die Karte zeigt letzten Zugriff, letzte Ablehnung mit Grund und die Anfragen der letzten 30 Tage.

### Schutz vor Missbrauch

- **Limit je Integration:** 10 bis 600 Anfragen je Minute, Standard 60.
- **Fehlversuche:** Nach 20 fehlgeschlagenen Anmeldungen in 15 Minuten antwortet die API dieser IP-Adresse mit 429, ohne das Geheimnis zu prüfen. Eine Integration selbst wird dadurch nicht gesperrt, sonst könnte jeder sie lahmlegen.
- **Tokens:** höchstens 30 je Minute und IP-Adresse. Suchen zählen zusätzlich wie Suchen auf der Website.
- **Gleiche Antwort:** Unbekannte Kennung, falsches Geheimnis, Widerruf, Ablauf und nicht erlaubte IP-Adresse sind für den Aufrufer nicht zu unterscheiden. Den Grund zeigt nur die Verwaltung.
- **Alarme:** `api.client:<id>`, wenn jemand eine widerrufene, abgelaufene oder abgeschaltete Integration oder eine von falscher Adresse aus benutzt und wenn sich falsche Geheimnisse häufen; `api.login_failures`, wenn eine IP-Adresse gesperrt wird ([MONITORING.md](MONITORING.md#quellen)).

Anlegen, Ändern, Erneuern, Widerrufen, Löschen und der Schalter stehen im Audit-Protokoll, ohne Geheimnisse.

### Datenschutz

Gespeichert werden Anfragen je Integration und Tag, ohne IP-Adressen; nach 365 Tagen löscht sie die Regel `api.usage` ([DATA-RETENTION.md](../legal/DATA-RETENTION.md)). IP-Adressen aus Fehlversuchen liegen wie bei der Anmeldung im Kurzzeitspeicher der Limits. Die Datenauskunft eines Kontos nennt die Integrationen, die es angelegt hat; wird das Konto gelöscht, entfällt nur dieser Bezug.

### Technik

`CMS\Services\PublicApi\` (`ApiRegistry`, `ApiController`, `ApiClientService`, `ApiTokenService`, `ApiContentReader`, `OpenApiDocument`), `FeatureHooks\PublicApiHooks`, Tabellen `cms_api_clients` und `cms_api_client_usage` ([DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md)), Einstellung `api_public_enabled`.

### Verwandte Dokumente

[../../core/API-REFERENCE.md](../../core/API-REFERENCE.md) · [../../workflow/API-INTEGRATION-WORKFLOW.md](../../workflow/API-INTEGRATION-WORKFLOW.md) · [WEBHOOKS.md](WEBHOOKS.md)
