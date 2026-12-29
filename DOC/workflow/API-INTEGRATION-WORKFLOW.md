# 365CMS Projektdokumentation | Workflow: API-Integration
> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Stable | **Statusquelle:** [STATUS.md](../../DOC_PLAN/STATUS.md)
> **Quellen:** `CMS/core/Routing/ApiRouter.php`, `CMS/core/Api.php`, `CMS/core/Router.php`, `CMS/core/Bootstrap.php`, `CMS/core/Services/FileUploadService.php`, `CMS/core/Services/JwtService.php`

## English (summary)

This workflow describes how to consume the shipped JSON endpoints and how a plugin adds its own API route. Requests below `/api` run in bootstrap mode `api` (`Cache-Control: no-store`). Authentication is the CMS session cookie or, if `JWT_SECRET` (at least 32 characters) is set, a Bearer JWT issued by `POST /api/v1/auth/token` for a logged-in session; there is no public write API and no CORS layer. Plugins register routes in the `register_routes` hook (fired in `Bootstrap::run()` before dispatch) with `$router->addRoute($method, $path, $callback)`; `:param` placeholders match `[a-zA-Z0-9_-]+` and are passed to the callback in order. Every state-changing endpoint must check login/capability, a CSRF token (`Security::verifyToken()`), validate input and return JSON errors with an `error` field.

## Deutsch

### 1. Vorhandene Endpunkte nutzen

| Methode | Route | Zugriff |
|---|---|---|
| GET | `/api/v1/status` | öffentlich: `{"status":"ok"}`; nur für Administratoren zusätzlich `version` (Wert aus `CMS_VERSION` bzw. `Version::CURRENT`) |
| GET | `/api/v1/pages?q=…`, `/api/v1/pages/:slug` | angemeldet |
| POST | `/api/v1/analytics/web-vitals` | gleiche Herkunft, max. 8 KB |
| GET | `/api/v1/admin/posts`, `/pages`, `/users`, `/mail/logs` | Admin + Capability |
| POST | `/api/v1/admin/mail/test`, `/api/v1/admin/graph/test` | Admin + CSRF `admin_mail_api` |
| POST | `/api/upload` | angemeldet + CSRF `media_action` |
| GET/POST | `/api/media` | Editor.js-Token `editorjs_media`; Nicht-Admins seit 4.3.1 nur Bilder und nur bei eingeschalteten Mitglieder-Uploads |
| POST | `/api/v1/auth/token` | angemeldete Session, gleiche Herkunft, 10 je Stunde und IP; nur mit `JWT_SECRET` |
| POST | `/api/v1/auth/refresh` | Refresh-Token, 30 je Stunde und IP; nur mit `JWT_SECRET` |

Vollständige Parameterlisten: [core/API-REFERENCE.md](../core/API-REFERENCE.md).

**Ablauf für einen Browser-Client (gleiche Domain):**

1. Benutzer meldet sich regulär an (`/cms-login` bzw. `/login`); der Session-Cookie wird automatisch mitgeschickt (`credentials: 'same-origin'`).
2. Für schreibende Aufrufe das passende Token im serverseitigen Template erzeugen (`Security::instance()->generateToken('<action>')`) und als Feld `csrf_token` oder Header `X-CSRF-Token` mitsenden.
3. Antwort auswerten: Fehler enthalten das Feld `error` (bei den `/api/v1/…`-Routen zusätzlich `"success":false`) und einen HTTP-Status (400/401/403/404/413/422/429/500). Bei `429` den Header `Retry-After` beachten (`CMS\Api`: 60 Anfragen/Minute je IP).
4. Uploads liefern ein frisches Token in `new_token`: dieses für den nächsten Request verwenden.

```js
const fd = new FormData();
fd.append('file', input.files[0]);
fd.append('csrf_token', token);
const res = await fetch('/api/upload', { method: 'POST', body: fd, credentials: 'same-origin' });
const json = await res.json();
if (!res.ok) throw new Error(json.error);
token = json.new_token;            // Token rotieren
console.log(json.url, json.path);  // Auslieferungs-URL, relativer Pfad
```

**Server-zu-Server:** Für das Lesen veröffentlichter Inhalte ab 4.4.0 eine Integration der verwalteten API anlegen (siehe 4.). Sonst ein JWT-Paar verwenden (siehe 3.), nur `/api/v1/status` abfragen oder einen eigenen Endpunkt per Plugin bereitstellen (siehe 2.).

### 2. Eigenen Endpunkt per Plugin registrieren

```php
<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

\CMS\Hooks::addAction('register_routes', static function (\CMS\Router $router): void {
    $router->addRoute('GET', '/api/v1/events', 'my_events_api_list');
    $router->addRoute('POST', '/api/v1/events/:id/rsvp', 'my_events_api_rsvp');
});

function my_events_api_list(): void
{
    header('Content-Type: application/json; charset=utf-8');
    $rows = \CMS\Database::instance()->get_results(
        'SELECT id, title FROM ' . \CMS\Database::instance()->getPrefix() . 'my_events WHERE status = ?',
        ['published']
    );
    echo json_encode(['data' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

function my_events_api_rsvp(string $id): void
{
    header('Content-Type: application/json; charset=utf-8');
    $auth = \CMS\Auth::instance();
    if (!$auth->isLoggedIn()) {
        http_response_code(401);
        echo json_encode(['error' => 'Nicht angemeldet']);
        exit;
    }
    $token = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!\CMS\Security::instance()->verifyToken($token, 'my_events_rsvp')) {
        http_response_code(403);
        echo json_encode(['error' => 'Sicherheitsprüfung fehlgeschlagen']);
        exit;
    }
    // … $id validieren (ctype_digit), speichern, Audit …
    echo json_encode(['success' => true]);
    exit;
}
```

**Regeln:**

- Routen werden exakt oder per Muster (`:name` → `[a-zA-Z0-9_-]+`) gematcht; eine statische Route hat Vorrang vor Mustern. Callbacks müssen `callable` sein (Funktionsname, Closure oder `[Objekt, 'methode']`).
- Pfade unter `/api/` laufen im Modus `api`: kein Theme, keine Session-Weiterleitungen, `no-store`. Pfade außerhalb von `/api` laufen im Modus `web`, dann greift für POST die globale `form_guard`-Prüfung des Routers.
- Admin-Endpunkte: `Auth::instance()->isAdmin()` **und** `Auth::instance()->hasCapability('<cap>')` prüfen.
- Keine Fehlerdetails ausgeben; Ausnahmen über `Logger::instance()->withChannel('<plugin>')` protokollieren.
- Rate-Limiting bei Bedarf über `Security::checkRateLimit($id, $max, $window)` (Session-basiert) oder `Security::checkDbRateLimit()` / `recordDbRateLimitAttempt()` (Tabelle `cms_login_attempts`).

### 3. JWT (optional)

Seit 3.4.13 meldet der Router API-Anfragen (`/api/*`) mit `Authorization: Bearer <JWT>` an, sofern `JWT_SECRET` in `config/app.php` mit mindestens 32 Zeichen gesetzt ist (`JwtService::isApiAuthEnabled()`; der Rückfall auf `AUTH_KEY` reicht zum Signieren, schaltet die Anmeldung aber nicht frei).

1. Im Browser regulär anmelden (einschließlich MFA), dann `POST /api/v1/auth/token` von derselben Herkunft aufrufen. Antwort: `token_type`, `access_token`, `expires_in` (`JWT_TTL`, Standard 3600 s), `refresh_token`.
2. Folgeanfragen mit `Authorization: Bearer <access_token>` senden. Refresh-Tokens werden dafür nicht akzeptiert, nur aktive Konten.
3. Vor Ablauf `POST /api/v1/auth/refresh` mit Feld `refresh_token` (Formular oder JSON) aufrufen.
4. Abgelehnt werden Tokens von vor 3.5.0, Konten mit MFA-Zwang ohne Faktor, abgelaufenem Passwort oder der Sperre „Lokale Anmeldung“ (seit 4.1.1). Unter Apache mit PHP-FPM reicht die ausgelieferte `.htaccess` den `Authorization`-Kopf weiter (seit 4.2.5).

Plugin-Routen prüfen wie gewohnt `Auth::instance()->isLoggedIn()`; `Auth::instance()->isBearerAuthenticated()` zeigt, ob die Anfrage per Token statt Session kam. `CMS\Services\JwtService` (`generateToken()`, `generateRefreshToken()`, `validateToken()`) steht Plugins für eigene Abläufe zur Verfügung.

### 4. Verwaltete API (ab 4.4.0)

1. Unter *Einstellungen → API-Integrationen* die API einschalten und eine Integration mit den nötigen Scopes anlegen; Client-ID und Geheimnis im anderen System als Umgebungsvariablen hinterlegen, nie im Quelltext.
2. Token holen und bis kurz vor `expires_in` wiederverwenden, nicht je Anfrage ein neues.
3. Bei 401 einmal ein neues Token holen, bei 429 `Retry-After` abwarten.
4. Endpunkte und Felder aus `/api/v1/openapi.json` übernehmen; daraus lassen sich Clients erzeugen. Unbekannte Felder ignorieren, denn neue kommen innerhalb von `/api/v1` hinzu.

Einrichten und Schutz: [../admin/system-settings/API-INTEGRATIONS.md](../admin/system-settings/API-INTEGRATIONS.md), Endpunkte: [../core/API-REFERENCE.md](../core/API-REFERENCE.md#verwaltete-api-seit-440).

### 5. Checkliste vor dem Go-live

- [ ] Methode und Pfad gegen bestehende Routen geprüft (keine Kollision mit `/api/v1/*` des Core).
- [ ] Auth, Capability und CSRF für alle schreibenden Aufrufe.
- [ ] Eingaben typisiert/validiert, Ausgaben als JSON mit `JSON_UNESCAPED_UNICODE`.
- [ ] Fehler → HTTP-Status + `{"error":"…"}`; keine Stacktraces.
- [ ] Logging/Audit für sicherheitsrelevante Aktionen.
- [ ] CSP: Frontend-JavaScript als Datei mit Nonce bzw. über Theme/Plugin-Assets, kein Inline-Script.

## Verwandte Dokumente

- [core/API-REFERENCE.md](../core/API-REFERENCE.md) · [core/SECURITY.md](../core/SECURITY.md) · [core/HOOKS-REFERENCE.md](../core/HOOKS-REFERENCE.md)
- [admin/ADMIN-API-AJAX.md](../admin/ADMIN-API-AJAX.md) · [plugins/PLUGIN-DEVELOPMENT.md](../plugins/PLUGIN-DEVELOPMENT.md)
