# 365CMS Projektdokumentation | Core: Sicherheitsmodell

> **Stand:** 2026-12-27 | **Version:** 4.3.5 | **Status:** Stable

## English (summary)

Security is layered: transport (HTTPS redirect strategy, HSTS), response headers and a nonce-based CSP with Trusted Types (`CMS\Security`), hardened sessions (HttpOnly, Secure, SameSite=Strict, strict mode, ID regeneration, role-based lifetimes, device binding), authentication with per-IP rate limiting and a growing per-account delay, sign-out everywhere (`Auth::revokeAllSessions()`), confirmed email changes (`EmailChangeService`), MFA (TOTP, backup codes), passkeys and LDAP (`CMS\Auth`, `CMS\Auth\AuthManager`), per-action one-time CSRF tokens (1 h TTL, 20 per action), a global CSRF guard for public POST requests, proxy/CDN-aware client IP detection (`TrustedProxyService`), an application firewall (`SecurityRuntimeService`), anti-spam, prepared statements, HTML sanitising (HTMLPurifier, Editor.js sanitizer), upload validation, encrypted secrets and audit logging. Release 4.2.0 adds the local `CaptchaService`: self-hosted proof-of-work, GD image and math providers with a session-bound two-hour, single-use task; integrations cover high-protection forms (`FormSpamGuard`), registration and community compose (`CaptchaGate`). Images now strip metadata without reencoding where the original is preserved, while GD reencoding applies all EXIF orientations and retains alpha. Since 4.2.9 core update packages can carry an Ed25519 signature (libsodium) over package name, type, version and SHA-256; the public keys (trust anchors) ship in the code (`UpdateTrustAnchors`), separate from the update feed, and are enforced as soon as one is present (`CMS_UPDATE_SIGNATURE_MODE`, §8a). Key generation and signing: `RELEASE/tools/sign-update.php` (§8a). Since 4.3.4 a key rotation also re-encrypts webhook secrets (besides encrypted settings and TOTP secrets), a restore makes the next request migrate the restored secrets again, and the security audit check *Gespeicherte Geheimnisse und Schlüsselring* shows whether stored values still need a previous key (only then keep `CMS_ENCRYPTION_KEYS_PREVIOUS`).

## Deutsch

### 1. Transport

| Konstante (`config/app.php`) | Standard | Wirkung |
|---|---|---|
| `CMS_HTTPS_REDIRECT_STRATEGY` | `upstream` | wer HTTP→HTTPS umleitet: vorgelagerter Proxy/Webserver (`upstream`), Apache-`.htaccess` oder Core-PHP; `disabled` möglich |
| `CMS_HSTS_MODE` | `https-only` | HSTS nur bei HTTPS-Anfragen |
| `CMS_HSTS_MAX_AGE` | 31536000 | Gültigkeit in Sekunden |
| `CMS_TRUSTED_PROXIES` | nicht gesetzt (= `cloudflare`) | Komma-Liste vertrauenswürdiger Proxys/CDNs: IPs, CIDR (IPv4 /8–/32, IPv6 /16–/128) und Schlüsselwörter `cloudflare`, `private` (lokaler Reverse Proxy, der `X-Forwarded-For` selbst setzt), `auto` (`private` + `cloudflare`), `*`, `off`. Eine gesetzte Konstante hat Vorrang vor der Admin-Einstellung (*Sicherheit → Firewall → Proxy / CDN & Client-IP*, Option `security_trusted_proxies`); leerer Wert = `off`. Details: Abschnitt 7a. Betrifft Rate-Limits, Firewall, Audit-Log |

HTTPS wird auch hinter Proxys erkannt (`X-Forwarded-Proto`, `X-Forwarded-SSL`, `Front-End-Https`, Port 443).

Runtime-URLs (`cms_runtime_base_url()`, Asset-, Theme- und Script-URLs) nutzen nur Hosts der eigenen Installation: `SITE_URL`-Host, dessen `www`-Variante und hinterlegte Hub-Domains; andere `Host`-Werte fallen auf `SITE_URL` zurück. `X-Forwarded-Host` und eine Herabstufung per `X-Forwarded-Proto: http` gelten nur hinter vertrauenswürdigen Proxys (`CMS_TRUSTED_PROXIES`). Das verhindert Web-Cache-Poisoning über gefälschte Header.

### 2. Sicherheitsheader (`Security::setSecurityHeaders()`)

`X-Content-Type-Options: nosniff`, `X-Frame-Options` (Standard `DENY`), `X-XSS-Protection: 0`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()`, `Cross-Origin-Opener-Policy: same-origin`, `Cross-Origin-Resource-Policy: same-site`, `Strict-Transport-Security` (bei HTTPS). Admin und API zusätzlich `Cache-Control: no-store`, `Pragma: no-cache`, `X-Robots-Tag: noindex, nofollow`. Unter Apache ergänzt `CMS/.htaccess` dieselben Header nur dort, wo der Core keinen gesendet hat (`setifempty`); Routen mit abweichendem Wert, etwa `X-Frame-Options: SAMEORIGIN` für die Newsletter-Vorschau, behalten ihren Wert.

### 3. Content-Security-Policy

Pro Request wird ein Nonce erzeugt (`Security::getNonce()`, im Template `Security::nonceAttr()`).

```text
default-src 'self';
script-src 'self' 'nonce-…' [+ freigegebene Quellen];
style-src 'self' 'nonce-…' https://fonts.googleapis.com;
img-src 'self' data: blob: […]; font-src 'self' data: https://fonts.gstatic.com;
connect-src 'self' […]; media-src 'self' data: blob:;
frame-src 'self' https://www.youtube-nocookie.com https://player.vimeo.com https://www.google.com;
object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; manifest-src 'self';
upgrade-insecure-requests;
trusted-types cms365 default sanitize-html dompurify; require-trusted-types-for 'script'
```

- Mit `CMS_DEBUG = true` wird die Richtlinie nur als `Content-Security-Policy-Report-Only` gesendet.
- Zusätzliche HTTPS-Hosts für `script-src`, `connect-src`, `img-src` (z. B. Matomo) gibt Code über `Security::allowCspSources()` frei, typischerweise im Hook `cms_csp_prepare`.
- **Inline-Styles:** `style-src` enthält kein `'unsafe-inline'`, der Browser blockiert also `style="…"`-Attribute. In vollständigen HTML-Antworten schreibt `Http\InlineStyleRewriter` sie in nonce-geschützte Klassen um (`style-src-attr`); die Editor.js-Ausgabe trägt seit 4.1.0 ihr Layout nur über Klassen und `data`-Attribute.
- **Einbettungen** (`frame-src`): nur YouTube (`youtube-nocookie.com`), Vimeo und Google Maps aus `EditorJs\EmbedConsent::FRAME_SOURCES`, geladen erst nach Klick oder Einwilligung.
- Konsequenz für Entwickler: keine Inline-Skripte, keine `on*=`-Attribute, kein `eval`; JavaScript als Datei, DOM-Zuweisungen über Trusted-Types-Policies.

### 4. Sessions

- `session.cookie_httponly = 1`, `cookie_secure` bei HTTPS, `cookie_samesite = Strict`, `use_only_cookies`, `use_strict_mode`; neue Session-ID beim ersten Start und beim Login.
- Laufzeiten je Rolle: Admin 8 h (`perf_session_timeout_admin`), Mitglied 30 Tage (`perf_session_timeout_member`); abgelaufene Sessions werden beim Laden verworfen.
- Session-Bindung an ein HMAC-signiertes Geräte-Cookie (`cms_device`, 2 h, enthält Benutzer-ID, Zeitstempel und Hash der Session-ID) erschwert Session-Diebstahl.
- Cookie-Domain wird bei Alias-/Hub-Domains bewusst host-only gesetzt (`CMS/index.php`).
- Seit 3.5.0 startet die Session für anonyme GET-/HEAD-Seiten erst, wenn sie gebraucht wird (Formular-Token, Login, Warenkorb): kein `Set-Cookie`, Antwort bleibt `public` und damit CDN-cachebar. Wird `$_SESSION` im Request beschrieben, startet `index.php` die Session am Ende des Requests und schaltet die Antwort auf `private`. Sofort gestartet wird bei vorhandenem Session- oder `cms_device`-Cookie, allen Nicht-GET-Anfragen, CLI sowie unter `/admin`, `/member`, `/api`, `/install`, Login/Registrierung/Passwort-Reset/MFA, `/order`, `/checkout`. Abschalten: `define('CMS_LAZY_SESSIONS', false);`.

### 5. Authentifizierung

| Baustein | Umsetzung |
|---|---|
| Passwort-Hash | `password_hash(…, PASSWORD_BCRYPT, cost 12)` |
| Passwortrichtlinie (konfigurierbar) | `Security\PasswordPolicyService` (Einstellungsgruppe `password_policy`, *Einstellungen → Sicherheit*): Mindestlänge 8–128 (Standard 12), jede der vier Zeichenklassen einzeln (Unicode: `\p{Lu}`, `\p{Ll}`, `\p{Nd}`, Sonderzeichen = alles außer Buchstaben/Ziffern, Umlaute zählen als Buchstaben), Historie 0–24 (Standard 5, nur bcrypt-Hashes in `cms_password_history`) und Höchstalter 0–730 Tage (`users.password_changed_at`, 0 = nie). Gilt für Registrierung, Admin, Mitgliederbereich und Reset; `Auth::getPasswordPolicyDefinition()` liefert die wirksame Richtlinie. Hook `cms_password_changed`, Filter `cms_password_policy` (darf nur verschärfen). Bei abgelaufenem Passwort erlaubt die Konto-Weiche nur noch die Passwortänderung |
| Login-Sperre | `MAX_LOGIN_ATTEMPTS` (5) in `LOGIN_TIMEOUT` (300 s) je IP über `Security::checkDbRateLimit()` |
| Verzögerung je Konto | Fehlversuche werden zusätzlich je Konto gezählt (Aktion `login_account`, 15 min, unabhängig von der IP; unbekannte Namen ebenso). Ab dem 6. Fehlversuch wartet die Anmeldung vor der Passwortprüfung 1, 2, 4, 8, 16 und höchstens 30 s; eine Anmeldung mit richtigem Passwort setzt den Zähler zurück. Bewusst keine harte Sperre, damit Dritte Konten nicht aussperren können. Ausnahme seit 4.3.2: die Anmeldung mit Firmenkonto (LDAP) hat zusätzlich eine harte Grenze je Verzeichniskonto (siehe Zeile LDAP), denn dort sperrt sonst das Active Directory das Konto für alle Dienste, nicht nur für das CMS. Seit 4.1.0 ohne `sleep()` (`Auth::resolveAccountDelayTicket()`): Die Wartezeit läuft als Freigabe in der Session des Anfragenden ab, die Antwort kommt sofort mit der Restzeit, nach Ablauf ist genau eine Passwortprüfung frei. Kein PHP-Worker wartet mehr; ohne aktive Session bleibt die Wartezeit im Request |
| Generische Fehlermeldung | „Ungültige Anmeldedaten.“: kein Hinweis, ob Benutzer existiert |
| Kontostatus | nur `active` darf sich anmelden; `unverified` (E-Mail-Adresse unbestätigt, bei aktiver Option `member_email_verification`) erhält nach richtigem Passwort einen neuen Bestätigungslink: siehe [../admin/users-groups/AUTH-SETTINGS.md](../admin/users-groups/AUTH-SETTINGS.md#e-mail-verifizierung) |
| MFA | TOTP (`Totp`, `TotpAdapter`) + Backup-Codes; Login liefert `MFA_REQUIRED` → `/mfa-challenge`. Passkey-Logins ohne User Verification (UV-Flag) verlangen bei aktiver MFA zusätzlich den TOTP-Code; Einrichtung/Neueinrichtung nur mit aktuellem Passwort |
| MFA-Zwang je Rolle | `Security\MfaEnforcementService` (Gruppe `mfa_policy`): Konten gewählter Rollen ohne anerkannten zweiten Faktor (TOTP oder Passkey mit `user_verified = 1`; Entra-MFA-Nachweis nur für die laufende Sitzung) erreichen nur `/mfa-setup`, `/member/security`, `/logout` und statische Dateien; sonst 303 bzw. bei API `403 mfa_setup_required`. Die Weiche `Router::enforceAccountGates()` läuft in `Router::dispatch()` vor dem CSRF-Block; ein abgelaufenes Passwort geht vor. Bearer-Aufrufe laufen nicht über die Weiche; ihre Tokens lehnt `Auth::authenticateBearerToken()` seit 4.1.1 ab, solange der Faktor fehlt oder das Passwort abgelaufen ist. Der letzte Faktor ist nicht entfernbar. Filter `cms_mfa_enforcement_required`, Audit `mfa_enforcement_redirect` |
| Passkeys | WebAuthn (`WebAuthnAdapter`, `cms_passkey_credentials`, mit Spalte `user_verified`) |
| SSO Microsoft Entra ID | `Auth\SSO\EntraSsoService` / `EntraIdProvider`: Authorization Code Flow mit PKCE, `state` (einmalig, 10 min) und `nonce`; ID-Token nur RS256 mit Schlüssel aus dem JWKS des Tenants (`alg=none`/HS256 abgelehnt), `iss`, `aud`, `exp`/`nbf`/`iat`, `tid`/`oid` im GUID-Format. Zuordnung ausschließlich über Tenant-ID + Objekt-ID (`cms_user_identities`); eine E-Mail zählt nur mit `xms_edov = true`, `preferred_username` und `upn` werden nie zur Zuordnung benutzt (Schutz vor Kontoübernahme). Automatisches Verknüpfen und Anlegen sind standardmäßig aus, Rolle `admin` nie automatisch. Option „Lokale Anmeldung“ (`all`, `disabled_for_linked`, `admins_only`); Admins behalten den lokalen Notfallzugang. Keine Tokens gespeichert, Aufrufe nur an `login.microsoftonline.com` über `Http\Client` (SSRF-Schutz). Hooks `cms_sso_login`, `cms_sso_user_provisioned`. Handbuch: [../admin/security/SSO-ENTRA.md](../admin/security/SSO-ENTRA.md) |
| LDAP | `LdapAuthProvider` (LdapRecord). Seit 4.3.0 Anmeldung mit Firmenkonto unter `/cms-login?method=ldap` (`Auth::loginViaLdap()`): gleiches IP-Limit `login` und gleiche Kontoverzögerung wie der Passwort-Login, nur unbekannter Name und falsches Passwort zählen (seit 4.3.2 im IP-Limit auch gesperrte Versuche); ein nicht erreichbarer Server (Zeitlimit `LDAP_TIMEOUT`) zählt nicht. Leeres Passwort wird vor jedem Bind abgewiesen (kein anonymer Bind), Filterwerte nach RFC 4515 maskiert. Deaktivierte lokale Konten bleiben gesperrt, MFA wie beim Passwort-Login. Seit 4.3.2: harte Grenze je Verzeichniskonto (DN, unabhängig von IP und Schreibweise; Kettenregel mit `LDAP_LOCKOUT_THRESHOLD` 3 und `LDAP_LOCKOUT_WINDOW` 1800 s, `0` = aus; Aktion `ldap_account`; gesperrte Versuche binden nicht, verlängern die Kette nicht und zählen im IP-Limit `login`, damit eine IP für einen gesperrten Namen nicht unbegrenzt Verzeichnisanfragen und Audit-Zeilen auslöst; `user:unlock --user` hebt auf, wenn ein lokales Konto mit `ldap_dn` besteht, seit 4.3.3 `user:unlock --ldap=<name|DN>` auch ohne lokales Konto, sonst endet die Sperre nach `LDAP_LOCKOUT_WINDOW`), unbekannter Name mit Ausgleichs-Bind auf `cn=365cms-timing-dummy,<LDAP_BASE_DN>` (gleiche Bind-Folge und Antwortzeit wie falsches Passwort), eindeutiger lokaler Benutzername (`<name>-xxxx`, wenn der Verzeichnisname lokal vergeben ist; ein gleichnamiges Konto wird nie übernommen) und Anlegefehler als Grund `sync` statt HTTP 500. Seit 4.3.3 Zuordnung zuerst über die stabile Verzeichniskennung (`objectGUID`, sonst `entryUUID`; `user_meta` `ldap_guid`; `LDAP_UID_ATTRIBUTE`, `none` = aus), dann DN, dann E-Mail-Adresse: Ein verschobener Eintrag behält sein Konto, ein wiederverwendeter DN eines neuen Verzeichnisobjekts übernimmt das alte Konto nicht und wird von ihm gelöst; ein Konto mit Kennung wird nie über die Adresse übernommen. Audit `ldap_login_success`, `ldap_login_failed` mit Grund (`credentials`, `unavailable`, `sync`, `inactive`, `locked`). Handbuch: [../admin/users-groups/AUTH-SETTINGS.md](../admin/users-groups/AUTH-SETTINGS.md#anmeldung-mit-firmenkonto-seit-430) |
| Passwort-Reset | Token in `cms_password_resets`, einmalig, Ablauf 60 min, Rate-Limits, konstante Antwortzeit, auch für unbestätigte Konten, ein abgeschlossener Reset bestätigt die E-Mail-Adresse |
| E-Mail-Bestätigung | Link `/cms-verify-email`, Token 256 Bit, nur SHA-256-Hash gespeichert, 48 h gültig, einmalig. Zweistufig: `GET` prüft nur lesend und zeigt eine Schaltfläche, erst deren `POST` bestätigt (Mailfilter rufen Links vorab ab); der POST ist vom `form_guard`-Schutz ausgenommen, Geheimnis ist der Token im Formularfeld, Antworten mit `Referrer-Policy: no-referrer`. 10 Versuche je IP in 15 min, neuer Link höchstens 3-mal je Konto und Stunde (`EmailVerificationService`) |
| Abmeldung | nur mit CSRF-Token `logout` |
| Überall abmelden | `Auth::revokeAllSessions($userId, $initiator)` erhöht die Token-Version (`user_meta.auth_token_version`), löscht die Einträge in `cms_sessions` und schreibt `sessions_revoked` ins Audit-Log (Hook `user_sessions_revoked`). Sitzungen und API-Tokens sind an Passwort-Hash **und** Token-Version gebunden und enden damit beim nächsten Request; die auslösende Sitzung bleibt angemeldet. Auslöser: Mitglied unter *Sicherheit* (mit aktuellem Passwort), Admin unter *Benutzer bearbeiten → Sitzungen & API-Tokens* oder seit 4.3.2 die Konsole (`user:mfa-reset --end-sessions`) |
| E-Mail-Änderung | Neue Adresse gilt erst, wenn der Link an die neue Adresse geöffnet und dort die Schaltfläche gedrückt wird (`/cms-confirm-email-change`, Token 256 Bit, gespeichert nur als SHA-256-Hash über Token und neue Adresse, 48 h, einmalig; ein Link bestätigt nur die Adresse, an die er ging; `GET` prüft nur, `POST` übernimmt: wie bei der E-Mail-Bestätigung). Die bisherige Adresse bleibt bis dahin aktiv und erhält sofort einen Hinweis. Limits: 5 Anfragen je Konto und Stunde, 10 Bestätigungsversuche je IP in 15 min. Gastbestellungen werden erst nach Bestätigung zugeordnet (`EmailChangeService`) |
| Audit | `loginSuccess`, `loginFailed`, Rollenwechsel, Sperren |
| API-Bearer (seit 3.4.13) | `Authorization: Bearer <JWT>` nur mit `JWT_SECRET` (≥ 32 Zeichen); Ausgabe nur an angemeldete Sessions (kein MFA-Bypass), Refresh-Tokens nicht als Access-Token nutzbar, Konto muss aktiv sein und darf weder unter MFA-Zwang ohne Faktor noch unter abgelaufenem Passwort stehen (seit 4.1.1); seit 3.5.0 an den Passwort-Fingerabdruck gebunden (Claim `pwf`, Passwortänderung entwertet alle Tokens): siehe [API-REFERENCE.md](API-REFERENCE.md#jwt-anmeldung-seit-3413) |

Rollen- und Rechtemodell: [../admin/users-groups/RBAC.md](../admin/users-groups/RBAC.md).

### 6. CSRF

- `Security::generateToken($aktion)` erzeugt 64 Hex-Zeichen; je Aktion werden bis zu **20** Tokens für **1 Stunde** in der Session gehalten (mehrere Tabs möglich).
- `verifyToken()` prüft zeitkonstant (`hash_equals`) und **entwertet** das Token (Einmalverwendung).
- `verifyPersistentToken()` prüft ohne Entwertung (Editor-Uploads `editorjs_media`, KI-Endpunkte, Favoriten).
- Jede Admin-Seite hat eine eigene Aktion (z. B. `admin_pages`); öffentliche Formulare nutzen `form_guard` (globale Prüfung im Router), Kommentare `comment_<postId>`, Checkout `checkout_process`.
- Plugin-Bereiche im Member-Dashboard (seit 3.4.13): Jeder POST muss eine passende Herkunft haben (`Origin`/`Referer`, falls gesendet). Mit `'csrf' => 'core'` bei der Registrierung erzwingt der Core zusätzlich das Token `member_plugin_<slug>` (`PluginDashboardRegistry::csrfField()`).

### 7. Anfrageschutz

- **Firewall** mit IP-/CIDR-/User-Agent-/Länderregeln, Simulationsmodus und Rate-Limit ([../admin/security/FIREWALL.md](../admin/security/FIREWALL.md)).
- **API-Rate-Limit** 60 Anfragen/60 s je IP (`CMS\Api`), Web-Vitals mit eigenem Limit und Same-Origin-Prüfung.
- **Registrierung**: seit 3.4.12 höchstens 5 Versuche je IP in 15 Minuten (`Security::checkDbRateLimit(…, 'register', 5, 900)`). Seit 4.0.0 verrät sie keine registrierten E-Mail-Adressen: Bei einer vorhandenen Adresse wird kein Konto angelegt, die Antwort gleicht einer erfolgreichen Registrierung, und der Inhaber erhält höchstens 3 Hinweise je Stunde. Vollständig wirkt das nur mit aktiver E-Mail-Verifizierung (`member_email_verification`), sonst zeigt der fehlschlagende Login den Unterschied. Vergebene Benutzernamen werden weiterhin gemeldet.
- **Kontaktformular** (`cms-default`): seit 3.4.13 höchstens 5 Nachrichten je IP und Stunde (Aktion `contact_form`).
- **DB-Rate-Limits unter Gleichzeitigkeit (4.3.6):** `Security::checkDbRateLimit()` und `checkDbIdentifierRateLimit()` belegen den Platz in `cms_login_attempts` vor dem Zählen (eintragen, dann einschließlich des eigenen Eintrags zählen, bei Überschreitung den eigenen Eintrag sofort löschen). Ein späteres `recordDbRateLimitAttempt()` derselben Anfrage bestätigt diese Reservierung statt eine zweite Zeile zu schreiben; ohne Bestätigung (z. B. erfolgreicher Passkey-Login) wird sie am Ende der Anfrage gelöscht. Damit kommen auch bei vielen gleichzeitigen Anfragen nie mehr als das Limit durch (Registrierung, Suche, Passkey-Login, Kontaktformular, Anmeldung, API und alle übrigen Aufrufer); vorher kamen alle parallelen Anfragen durch, die vor dem ersten Eintrag prüften (im Test 30 von 30 statt 5). Eintragen und Nachzählen laufen unter einer benannten Sperre der Datenbank je Aktion und Schlüssel (`GET_LOCK`, höchstens `Security::RATE_LIMIT_LOCK_WAIT` = 2 s, danach ohne Sperre, aber weiterhin nie über dem Limit; ohne Sperrfunktion, z. B. Galera, ebenso); so ergeben auch gleichzeitige Anfragen genau das Limit (Registrierung, Passkey-Login, Passwort-Reset, Zahlungs-Webhook, Formulare). Die Sperre kostet eine Abfrage mehr. Ausgenommen sind die häufigen Aktionen in `Security::RATE_LIMIT_UNLOCKED_ACTIONS` (`api`, `site_search`, `login`): Sie prüfen ohne Sperre mit so vielen Abfragen wie vorher (Eintrag, Zählung). Treffen dort mehr gleichzeitige Anfragen derselben IP als erlaubt zusammen, könnten die kurz sichtbaren Reservierungen der abgelehnten Anfragen auch Anfragen ablehnen, für die noch Platz wäre; deshalb prüft eine Ablehnung einmal unter der Sperre nach (nur abgelehnte Anfragen kosten die zusätzlichen Abfragen). Unter einer Sperre zählen außerdem: `checkDbIdentifierRateLimit()` (je Kennung, über alle IP-Adressen: Kontogrenze der E-Mail-Änderung, Passwort-Reset je Konto und je Token, erneuter Versand der Bestätigungsmail je Konto; vorher zählten Passwort-Reset und Bestätigungsmail mit einer eigenen Abfrage ohne Reservierung, und 30 gleichzeitige Anfragen von 30 IP-Adressen für ein Konto lösten bis zu 17 statt 5 Reset-Mails aus. Ohne nutzbare Datenbank erlaubt `checkDbIdentifierRateLimit()` den Versuch, es sei denn, der Aufrufer übergibt als 5. Parameter eine Ersatzgrenze; Passwort-Reset und Bestätigungsmail zählen dann wie bisher in der Sitzung), `Security::consumeDbRateLimit()` (je IP; Newsletter-Anmeldung, Rechenaufgabe des Captchas), `consumeDbIdentifierRateLimit()` (je Kennung; Mails je Zieladresse der E-Mail-Änderung) und `consumeDbRateLimitEither()` (IP oder Kennung; Kommentare). `releaseDbRateLimitAttempt()` löscht die eigene Zeile der Anfrage, nicht mehr die jüngste passende Zeile einer parallelen Anfrage.
- **IPv6 je /64 (4.3.6):** Alle IP-Ratenlimits in `cms_login_attempts` zählen IPv6-Adressen je /64-Netz (`Security::RATE_LIMIT_IPV6_PREFIX`, `Security::rateLimitIp()`); gespeichert wird die Netzadresse (z. B. `2001:db8:1:2::`). Ein Anschluss erhält üblicherweise ein ganzes /64 und konnte vorher mit jeder Adresse neu anfangen. IPv4 zählt weiter je Adresse, IPv4 in IPv6 (`::ffff:203.0.113.7`) wie die IPv4-Adresse. Folge: Geräte hinter einem gemeinsamen /64 (z. B. ein Firmen- oder Hotelnetz) teilen sich das Limit.
- **Zeitbasis der DB-Rate-Limits:** Einträge in `cms_login_attempts` entstehen mit `NOW()`, geprüft wird gegen PHP-Zeit. Seit 3.4.13 gleicht `CMS\Database` die MySQL-Sitzungszeitzone an PHP an; vorher zählten die Limits auf Servern mit UTC-Datenbank und `Europe/Berlin`-PHP nie.
- **Statistik „Fehlgeschlagene Logins“:** `cms_login_attempts` speichert auch die übrigen Rate-Limit-Aktionen (jeder API-Aufruf, Suche, Registrierung, Kontaktformular …). Dashboard (Kachel, Prioritätshinweis, Sicherheits-Score), *Diagnose → Übersicht* und *Performance → Datenbank* zählen seit 4.0.0 nur die Aktionen aus `Security::FAILED_LOGIN_ACTIONS` (`login`, `mfa_verify`); vorher erschien jeder API-Aufruf als fehlgeschlagener Login.
- **API-Token**: `POST /api/v1/auth/token` 10/h, `POST /api/v1/auth/refresh` 30/h je IP.
- **Anti-Spam** für Formulare ([../admin/security/ANTISPAM.md](../admin/security/ANTISPAM.md)).
- **Captcha** als zusätzliche, lokale Schicht: `pow`, `image` (GD) oder `math`; die Aufgaben liegen nur in der Sitzung, sind einmalig, kontextgebunden und laufen nach 7200 Sekunden ab. Es bremst gezielte Skripte, hält sie aber nicht auf (Abschnitt 7b). Details und Theme-Helfer: Abschnitt 7b.
- **Sichere Weiterleitungen**: `Router::redirect()` und Login-Redirects lassen nur interne/erlaubte Ziele zu.
- **Ausgehende Requests** (`Http\Client`): Host-Allowlists für Updates/Marketplace/KI, HTTPS-Pflicht für Cloud-Ziele, keine privaten Netze außer explizit freigegebenen (Ollama).

### 7a. Client-IP hinter Proxy oder CDN (`TrustedProxyService`, seit 3.5.0)

- `Security::getClientIp()` liefert die IP aus `TrustedProxyService::clientIp()`. Weiterleitungs-Header werden **nur** ausgewertet, wenn `REMOTE_ADDR` vertrauenswürdig ist.
- Reihenfolge: `CF-Connecting-IP` (nur bei Cloudflare-Adressen) → `X-Forwarded-For` von rechts, vertrauenswürdige Hops werden übersprungen → `Forwarded` (RFC 7239) → `X-Real-IP` → `True-Client-IP`. Ports werden entfernt.
- `*` vertraut jedem direkten Gegenüber und nimmt den ersten nicht vertrauenswürdigen Hop von rechts. Nur verwenden, wenn der Server ausschließlich über das CDN erreichbar ist, sonst kann jeder Besucher seine IP fälschen.
- **Standard `cloudflare`:** Ohne Einstellung werden nur die offiziellen Cloudflare-Netze vertraut, weil Cloudflare die Header selbst setzt. Private Netze (`private`) sind bewusst Opt-in: Ein lokaler nginx, der nur `X-Real-IP` setzt und ein vom Client mitgeschicktes `X-Forwarded-For` durchreicht, würde sonst gefälschte IPs übernehmen.
- **Unbekannte CDN-Adressen (z. B. Hostinger-CDN):** Kommt eine Anfrage mit Weiterleitungs-Headern von einer nicht vertrauenswürdigen Adresse (öffentlich oder privat), merkt sich das CMS deren Netz (IPv4 /24, IPv6 /48) samt Anzahl Beobachtungen und anonymisierter Client-Stichprobe in `cache/trusted_proxy_candidates.json` (max. 30 Netze, 14 Tage, Schreibzugriff höchstens einmal pro Minute). Die Firewall-Seite zeigt die Kandidaten; **Vertrauen** übernimmt das Netz mit einem Klick. Verlässliches Signal ist nur die eigene Admin-Anfrage: Kam sie über ein solches Netz, ist es als **Ihre Anfrage** markiert und das Sicherheits-Audit warnt. Beobachtungen und Client-Anzahl stammen aus Request-Headern und sind fälschbar; sie lösen keine Empfehlung aus. Eine automatische Übernahme gibt es bewusst nicht, weil gefälschte Header sonst Rate-Limits aushebeln würden.
- Ersetzt der Webserver `REMOTE_ADDR` bereits selbst (z. B. LiteSpeed mit „Use Client IP in Header“), entstehen keine Kandidaten; die Diagnose auf der Firewall-Seite zeigt `REMOTE_ADDR`, Header und die ermittelte IP der aktuellen Anfrage.
- Länder-Header (`CF-IPCountry`, `X-Country-Code`, …) für die Firewall-Regel `block_country` gelten nur bei Anfragen über einen vertrauenswürdigen Proxy (`TrustedProxyService::countryCode()`).

### 7b. Lokales Captcha (`CaptchaService`, 4.2.0)

- **Keine Drittanbieter:** Standardverfahren sind `pow` (ALTCHA-Prinzip, SHA-256/Web Crypto), `image` (lokales GD-PNG) und `math` (keine Abhängigkeit). `pow` und `image` enthalten die Rechenaufgabe als barrierefreie Alternative. Unbekannte oder nicht verfügbare Anbieter fallen auf `math`; Schutz wird nie still abgeschaltet.
- **Grenze der Rechenaufgabe als Alternative (4.3.6):** Bei `pow` und `image` zählt jede richtig gelöste Rechenaufgabe je IP (IPv6 je /64) in `cms_login_attempts` (Aktion `captcha_math`); höchstens `MathChallenge::ALTERNATIVE_LIMIT` = 3 je `ALTERNATIVE_WINDOW` = 3600 s. Darüber nimmt die Prüfung nur noch das eigentliche Verfahren an (Proof-of-Work bzw. Bildcode), die Rechenaufgabe ergibt `invalid`. Vorher war die Alternative ein Umweg, der `pow` und `image` für Skripte wertlos machte (eine Summe zweier kleiner Zahlen ist trivial zu lösen). Das Verfahren `math` selbst ist davon nicht betroffen; wer es wählt, entscheidet sich bewusst für die schwächste Stufe. Eigene Schranke: 6. Parameter `$alternativeGate` von `CaptchaService` bzw. Konstruktor von `ProofOfWorkProvider`/`ImageProvider`. Offen gesagt: Auch `pow` und `image` bremsen gezielte Skripte nur (Rechenzeit, Texterkennung), sie halten sie nicht auf. Gegen gezielten Missbrauch wirken Ratenlimits, Freigaben und Sperrlisten.
- **Lebenszyklus:** `CaptchaStore` hält bis zu acht offene Aufgaben unter `$_SESSION['cms_captcha']`. Die 32-stellige ID ist zufällig, private Daten bleiben in der Sitzung, das Ablaufdatum ist höchstens 7200 Sekunden entfernt. `verify()` verbraucht die Aufgabe und prüft danach Ablauf, gespeicherten Kontext und Anbieter. Ergebnis: `ok`, `missing`, `expired`, `context`, `invalid` oder `unavailable`.
- **Sitzungen:** aktiv oder durch die Lazy-Session-Infrastruktur verzögert ist ausreichend. Ohne eine speicherbare Sitzung wird kein vertrauenswürdiger Schutz erzeugt; das Fragment zeigt einen Hinweis und die Prüfung scheitert.
- **Formulare:** `FormSpamGuard::captchaHtml()`/`verifyCaptcha()` gelten bei Antispam-Stufe `high` mit Kontext `forms.<formKey>`. Das Verfahren kann über `cms_forms_captcha_provider` je Formular gewählt werden; Standard ist `pow`. `FormRenderer` lädt `captcha.css` und das ES-Modul nur bei Bedarf.
- **Registrierung:** `register_captcha` ist standardmäßig aus. Ist es an, rendert die Core- und Standardvorlage `pow` mit Kontext `register`; `PublicRouter` prüft vor dem Konto-Anlegen. `cms_captcha_field()` und `cms_captcha_asset_tags()` sind der verbindliche Theme-Helfer. Ein eigenes Theme darf bei aktivierter Option das Fragment nicht weglassen.
- **Community:** `CaptchaGate` schützt nur `create_topic`/`reply` mit Kontext `community.compose`, nach `captcha_mode` (`off`, `first_post`, `trust0`, `always`) und `captcha_provider` (`pow`, `image`, `math`). Gäste schreiben nicht, Bearbeiten ist frei und globale Moderation ausgenommen; `cms_community_captcha_required` kann nur verschärfen.
- **Erweiterung:** `cms_captcha_providers` akzeptiert nur gültige `CaptchaProvider`-Instanzen. Die Rechenaufgabe bleibt stets registriert; Anbieter mit Einwilligung werden nie automatisch gewählt. Vollständige Entwicklerdokumentation: [../admin/security/ANTISPAM.md](../admin/security/ANTISPAM.md).

### 8. Daten

- Datenbank nur über PDO mit nativen Prepared Statements (`ATTR_EMULATE_PREPARES = false`).
- Rich-Text über `PurifierService` (HTMLPurifier), Editor.js über `EditorJsSanitizer`/`EditorJsHtmlSanitizer`, Frontend zusätzlich DOMPurify.
- Links im Editor (seit 4.3.5): `rel` nur aus der Allowlist `LinkRelPolicy::ALLOWED_REL`, im Client-Sanitizer von Editor.js wie im Server-Sanitizer; `target` nur `_blank`/`_self`, `_blank` immer mit `noopener noreferrer`. Das Panel „Link-Eigenschaften“ (`js/editor-link-properties.js`) baut sein DOM ohne HTML-Strings und läuft unter der Produktiv-CSP mit Trusted Types ([../assets/editorjs/README.md](../assets/editorjs/README.md#link-eigenschaften-seit-435)).
- Ausgabe-Escaping über `htmlspecialchars` bzw. Helfer in `includes/functions/escaping.php`.
- Uploads: Endungs-Allowlist, gefährliche Endungen gesperrt (seit 3.4.12 auch als innere Doppelendung, z. B. `datei.php.jpg`), MIME- und Bildinhaltsprüfung, Dateinamen-Bereinigung, `.htaccess` im Upload-Ordner ([../admin/media/MEDIA.md](../admin/media/MEDIA.md)). Bei `strip_exif` entfernt `ImageMetadataStripper` EXIF/GPS, XMP, IPTC, Kommentare und Anhänge aus JPEG/PNG/WebP. Erhaltene Originale werden dabei **ohne Neukodierung** umgeschrieben; komprimierte Pixel, ICC-Profil und (als einziges notwendiges EXIF-Tag) Ausrichtung bleiben. Neu kodierte GD-Bilder korrigieren alle acht JPEG-EXIF-Orientierungen vor dem Speichern und setzen `imagesavealpha(true)`. `ImageOrientation::read()` liest per `exif_read_data` bewusst nur JPEG; fehlendes `ext-exif` gilt als Orientierung 1.
- Geheimnisse in der Datenbank (`CryptoService`): Einstellungs-Secrets (SMTP, Azure, Graph, KI-Provider, Cron-Token) über `SettingsService`, die TOTP-Secrets (`mfa_secret`, `mfa_pending_secret`) und die Geheimnisse der Webhook-Empfänger (`webhook_endpoints.secret_encrypted`) werden authentifiziert verschlüsselt. XChaCha20-Poly1305 (libsodium), ohne sodium AES-256-GCM. Format `enc:v2:<alg>:<Schlüssel-ID>:<Daten>`; der Kontext (Einstellung bzw. Benutzer und Feld) ist mitauthentifiziert, ein Wert lässt sich also nicht in ein anderes Feld kopieren.
  - **Schlüssel** nur in `config/app.php`, nie in der Datenbank: `CMS_ENCRYPTION_KEY` (der Installer erzeugt ihn seit 4.0.0). Ohne diese Konstante wird der Schlüssel wie bisher aus `AUTH_KEY` und `SECURE_AUTH_KEY` abgeleitet; ist sie gesetzt, bleibt der abgeleitete Schlüssel zum Lesen im Schlüsselring.
  - **Rotation:** neuen Schlüssel in `CMS_ENCRYPTION_KEY`, den bisherigen in `CMS_ENCRYPTION_KEYS_PREVIOUS` (Komma-Liste). Werte mit älterer Schlüssel-ID werden beim Lesen und einmal je Schlüsselstand beim Start (`Bootstrap::migrateStoredSecrets()`) neu verschlüsselt: Einstellungen, TOTP-Secrets und seit 4.3.4 auch Webhook-Geheimnisse (vorher blieben sie auf dem alten Schlüssel; nach dem Leeren von PREVIOUS wurden Zustellungen mit „Geheimnis nicht lesbar“ aufgegeben). Ablauf:
    1. neuen Schlüssel setzen, den bisherigen in `CMS_ENCRYPTION_KEYS_PREVIOUS` eintragen;
    2. eine Seite aufrufen (die Start-Migration läuft beim ersten Request);
    3. unter *Sicherheit → Sicherheits-Audit* die Prüfung *Gespeicherte Geheimnisse und Schlüsselring* (seit 4.3.4) ansehen: Warnung = es liegen noch Werte auf dem früheren Schlüssel (PREVIOUS nicht leeren), kritisch = ein Schlüssel fehlt, OK = alles auf dem aktuellen Schlüssel;
    4. erst dann PREVIOUS leeren. Verschlüsselte Backups von vor dem Wechsel brauchen den alten Schlüssel weiter: ihn getrennt aufbewahren und zum Prüfen oder Wiederherstellen wieder in PREVIOUS eintragen.
  - **Wiederherstellung:** Spielt eine Wiederherstellung (Admin oder `backup:restore`) eine Sicherung von vor einem Schlüsselwechsel ein, bringt der nächste Request die eingespielten Geheimnisse seit 4.3.4 erneut auf den aktuellen Schlüssel (vorher blieben TOTP- und Webhook-Geheimnisse auf dem alten Schlüssel und waren nach dem Leeren von PREVIOUS nicht mehr lesbar).
  - **Ohne `CMS_ENCRYPTION_KEY`** (Schlüssel aus `AUTH_KEY`/`SECURE_AUTH_KEY` abgeleitet): Wer `AUTH_KEY` oder `SECURE_AUTH_KEY` ändert, wechselt damit den Schlüssel. Den bisherigen abgeleiteten Schlüssel als Eintrag `<alter AUTH_KEY>|<alter SECURE_AUTH_KEY>` in `CMS_ENCRYPTION_KEYS_PREVIOUS` setzen, dann wie oben. Besser vorher einen eigenen `CMS_ENCRYPTION_KEY` setzen: der abgeleitete Schlüssel bleibt dann zum Lesen im Schlüsselring, bis die Prüfung OK meldet.
  - Wird ein Schlüssel entfernt, der noch gebraucht wird, sind die betroffenen Secrets nicht mehr lesbar und müssen neu eingegeben, MFA neu eingerichtet bzw. Webhook-Geheimnisse neu erzeugt werden.
  - **Grenze (Plugins):** Start-Migration und Audit-Prüfung kennen nur die drei Speicher des Cores (Einstellungen über `SettingsService`, TOTP-Secrets, Webhook-Geheimnisse). Werte, die ein Plugin selbst mit `CryptoService` verschlüsselt und in eigenen Tabellen oder Optionen ablegt, werden weder gezählt noch umgeschlüsselt. Sie bleiben lesbar, solange ihr Schlüssel im Schlüsselring steht; ein OK der Prüfung heißt also nicht, dass auch Plugin-Werte auf dem aktuellen Schlüssel liegen. Vor dem Leeren von `CMS_ENCRYPTION_KEYS_PREVIOUS` prüfen, ob Plugins eigene verschlüsselte Werte führen, und diese über das Plugin neu speichern.
  - **Altwerte:** AES-256-CBC-Werte (`enc:` ohne `v2`, aus Versionen vor 4.0.0) und Klartext-TOTP-Secrets werden automatisch übernommen und neu verschlüsselt.
- Backups können verschlüsselt werden (libsodium secretstream, gleicher Schlüsselring) und außerhalb des Webroots liegen (`CMS_BACKUP_PATH`), siehe [../admin/system-settings/BACKUP.md](../admin/system-settings/BACKUP.md).
- ZIP-Verarbeitung (Updates, Marketplace, Backups): Grenzen für Einträge/Größe, Pfadprüfung, SHA-256-Pflicht; Core-Pakete zusätzlich mit Signaturprüfung (§8a).

### 8a. Signierte Core-Update-Pakete (seit 4.2.9, 42X-06)

Die SHA-256-Prüfsumme steht im selben Manifest wie die Download-Adresse; wer den Feed kontrolliert, kann beides tauschen. Die Signatur schließt diese Lücke, weil der Prüfschlüssel nicht aus dem Feed kommt.

| Baustein | Umsetzung |
|---|---|
| Verfahren | Ed25519, detached (libsodium `sodium_crypto_sign_verify_detached`), Klasse `CMS\Services\Security\UpdateSignatureVerifier` |
| Signierte Nachricht | `365cms-update-signature-v1`, `package:365cms-core`, `type:update` bzw. `type:full`, `version:<x.y.z>`, `sha256:<64 hex>`, je eine Zeile, LF. Eine Signatur gilt damit nur für genau dieses Paket dieser Version; Signaturen anderer Versionen, des Vollpakets oder anderer Dateien passen nicht. |
| Ablage der Signatur | Manifest `update.json`, Feld `signatures` (Liste aus `scheme`, `key_id`, `signature` in Base64, höchstens vier) und als `<paket>.zip.sig` neben dem Paket |
| Vertrauensanker | öffentliche Schlüssel in `CMS\Services\Security\UpdateTrustAnchors::ANCHORS` (im Code, getrennt vom Feed) mit `key_id`, `public_key`, `valid_from`, `valid_until` (UTC, einschließlich), `revoked`. Selbsthoster ergänzen Anker oder widerrufen Code-Anker in `config/app.php` mit `CMS_UPDATE_TRUST_ANCHORS`; Schlüssel und Laufzeit eines Code-Ankers lassen sich dort nicht ändern. **Stand 4.2.24: Liste leer**, der Herausgeber hat noch keinen Release-Schlüssel erzeugt; die Pakete sind unsigniert. |
| Zeitpunkt | nach Download und SHA-256-Prüfung, **vor** dem Öffnen und Entpacken des Archivs (`UpdateService::verifyPackageBeforeExtraction()`); zusätzlich muss die Version neuer als die installierte sein. |
| Modus | `CMS_UPDATE_SIGNATURE_MODE` in `config/app.php`: `enforce` (Standard, sobald ein Anker eingetragen ist, auch wenn alle abgelaufen oder widerrufen sind), `warn` (prüfen, nur protokollieren), `off` (nicht prüfen). Ohne Anker und ohne Angabe: Verhalten wie 4.2.0 (nur SHA-256) mit Hinweis „Kein Vertrauensanker hinterlegt“ in der Update-Vorabprüfung. Ein ausdrückliches `enforce` ohne Anker sperrt automatische Core-Updates. |
| Protokoll | Audit-Log `updates.install.signature_verified` (info, mit `key_id`), `updates.install.signature_unverified` (warning: Modus `warn`/`off`/ohne Anker), `updates.install.signature_rejected` und `updates.install.core_not_newer` (error, Installation abgebrochen) |
| Umfang | nur Core-Pakete. Plugin- und Theme-Pakete aus dem Marketplace bleiben bei SHA-256 (42X-06, „nicht im Scope“). |

**Werkzeug:** `RELEASE/tools/sign-update.php` im Repository (mit 47c15ed05 zwischenzeitlich entfernt, wiederhergestellt); es findet `CMS/` relativ zu seinem Ordner.

**Schlüssel erzeugen (Herausgeber, einmalig):** auf einem vertrauenswürdigen Rechner ohne Repository-Checkout im Zielordner

```bash
php RELEASE/tools/sign-update.php keygen --key-id=365cms-release-2027a --out-dir=/media/offline-stick --valid-from=2027-01-01 --valid-until=2029-12-31
```

Das Werkzeug schreibt `<key_id>.secret.json` (Rechte 0600) und `<key_id>.pub.json`, verweigert Zielordner innerhalb des Repositorys und gibt den Eintrag für `UpdateTrustAnchors::ANCHORS` aus. Den Eintrag per Pull Request übernehmen; das Release mit dem ersten Anker muss selbst schon signiert sein (die Release-Paket-Prüfung der Test-Suiten verlangt dann gültige Signaturen für Update- und Vollpaket).

**Privaten Schlüssel ablegen:** nur offline (verschlüsselter Datenträger, zweite Kopie getrennt verwahrt), nie im Repository, nie auf Webservern oder in CI-Variablen. Zum Signieren wird er nur aus einer Datei oder von STDIN gelesen, nie als Argument (Prozessliste, Shell-Historie); das Werkzeug lehnt `--secret-key=…` ab.

**Release-Schnitt:** nach dem Bau der Pakete und `SHA256SUMS` mit `build-release.php` (die Dateien unter `RELEASE/`), vor `build-public.php`, das sie nach `RELEASE/PUBLIC/core/365cms/` übernimmt

```bash
php RELEASE/tools/sign-update.php sign --key-id=365cms-release-2027a --secret-key-file=- --package=RELEASE/365CMS-<v>-update.zip --version=<v> --type=update --manifest=RELEASE/365CMS-<v>-update.json < /media/offline-stick/365cms-release-2027a.secret.json
php RELEASE/tools/sign-update.php sign --key-id=365cms-release-2027a --secret-key-file=- --package=RELEASE/365CMS-<v>-full.zip --version=<v> --type=full < /media/offline-stick/365cms-release-2027a.secret.json
php RELEASE/tools/sign-update.php verify --package=RELEASE/365CMS-<v>-update.zip --manifest=RELEASE/365CMS-<v>-update.json
```

`sign` prüft, dass Manifest-Version und -Prüfsumme zum Paket passen, ergänzt `signatures` im Manifest (vorhandene Signaturen anderer Schlüssel bleiben) und schreibt `.sig`. `verify` ohne `--public-key*` prüft gegen die Anker im Code. Betreiber prüfen ein manuell geladenes Paket ebenso (`verify --package=… --sig=…` mit dem Werkzeug aus dem Checkout); ohne Signatur bleibt der Vergleich der SHA-256 mit `sha256` bzw. `full_package_sha256` aus dem Update-Feed.

**Rotation (geplant):**

1. Neues Schlüsselpaar erzeugen und als zweiten Anker eintragen (`valid_from` = Umstellungstag); dem alten Anker ein `valid_until` geben. Empfohlen: mindestens zwölf Monate Überlappung.
2. Solange beide gültig sind, jedes Release mit **beiden** Schlüsseln signieren (`sign` zweimal). Installationen, die nur den alten Anker kennen, prüfen dessen Signatur; neuere prüfen eine von beiden.
3. Nach Ablauf den alten Anker auf `revoked => true` setzen (nicht löschen, damit `enforce` nicht wegen leerer Liste wegfällt, und damit die Kennung nicht neu vergeben wird).
4. Installationen, die bis zum Ablauf des alten Schlüssels kein Update eingespielt haben, lehnen neue Pakete ab (`abgelaufen`); sie werden einmal manuell mit dem Vollpaket aktualisiert (vorher `verify`). Die Update-Vorabprüfung nennt in diesem Fall `RELEASE/tools/sign-update.php verify` und, ohne Signatur, den Abgleich der SHA-256 mit `full_package_sha256` aus dem Update-Feed.

**Widerruf bei Kompromittierung:**

1. Sofort ein neues Schlüsselpaar erzeugen; Release-Signierung mit dem kompromittierten Schlüssel einstellen.
2. Notfall-Release mit `revoked => true` für den alten und dem neuen Anker; signiert mit dem neuen **und** (nur dieses eine Mal) dem alten Schlüssel, damit bestehende Installationen es annehmen. Danach lehnen sie alles ab, was nur der alte Schlüssel signiert.
3. Sicherheitshinweis veröffentlichen: Betreiber, die nicht auf das Notfall-Release warten wollen, tragen in `config/app.php` `define('CMS_UPDATE_TRUST_ANCHORS', [['key_id' => '<alt>', 'revoked' => true], ['key_id' => '<neu>', 'public_key' => '<Base64>']]);` ein.
4. Grenze: Bis eine Installation den Widerruf kennt, nimmt sie Pakete mit gültiger Signatur des alten Schlüssels an. Ein Angreifer braucht dafür zusätzlich den Feed oder den Download-Host (HTTPS, Host-Liste).

**Rollback:**

- Signaturprüfung blockiert ein berechtigtes Update (z. B. falscher Anker im Release): vorübergehend `define('CMS_UPDATE_SIGNATURE_MODE', 'warn');` in `config/app.php`, Update einspielen, Eintrag danach entfernen; der Audit-Log vermerkt jede ungeprüfte Installation. Alternativ den richtigen Anker über `CMS_UPDATE_TRUST_ANCHORS` ergänzen.
- Fehlerhafte Signatur im Feed: Paket bleibt, nur Manifest und `.sig` neu signieren und veröffentlichen; Installationen holen das Manifest nach höchstens einer Stunde (oder „Jetzt prüfen“).
- Code-Rückkehr nach einem fehlgeschlagenen Tausch übernimmt weiterhin der atomare Tausch mit Rücksicherung ([../admin/system-settings/UPDATES.md](../admin/system-settings/UPDATES.md)).

**Alte, unsignierte Pakete (4.1.x, 4.2.0–4.2.8):** Installationen bis 4.2.8 kennen keine Signaturprüfung und spielen 4.2.9 wie bisher nur mit SHA-256 ein (Einstieg in die Vertrauenskette). Ab 4.2.9 ohne Anker gilt dasselbe. Ab dem ersten ausgelieferten Anker lehnt der Updater unsignierte Pakete ab; ältere Pakete scheiden ohnehin aus, weil der Updater nur neuere Versionen installiert (`updates.install.core_not_newer`). Manifeste mit `signatures` sind für ältere Updater unschädlich (unbekannte Felder werden ignoriert).

### 9. Protokollierung

`AuditLogger` (Tabelle `cms_audit_log`), `Logger` (Dateien je Kanal), `cms_security_log` (Firewall/Anti-Spam), `SecurityAlertService` (E-Mail-Alarme). Diagnoseausgaben werden bereinigt (`Bearer`-Tokens, Passwörter → `***`).

### 10. Prüfen

Sicherheits-Audit unter `/admin/security-audit` ([../admin/security/SECURITY-AUDIT.md](../admin/security/SECURITY-AUDIT.md)), Checkliste [../admin/PRUEF-CHECKLISTE.md](../admin/PRUEF-CHECKLISTE.md).


### Verwandte Dokumente

[ARCHITECTURE.md](ARCHITECTURE.md) · [../admin/security/README.md](../admin/security/README.md) · [../member/MEMBER-SECURITY.md](../member/MEMBER-SECURITY.md)
