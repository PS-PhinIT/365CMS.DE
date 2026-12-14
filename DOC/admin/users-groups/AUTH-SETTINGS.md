# 365CMS Projektdokumentation | Admin: Benutzer- & Auth-Einstellungen

> **Stand:** 2026-12-14 | **Version:** 4.3.0 | **Status:** Stable
> **Route:** `/admin/user-settings` | **Capability:** `manage_users` | **CSRF-Aktion:** `admin_user_settings`

## English (summary)

`/admin/user-settings` (`CMS/admin/user-settings.php` → `CMS/admin/modules/users/UserSettingsModule.php` → `CMS/admin/views/users/settings.php`) controls registration and shows the technical state of all authentication providers.

- Database settings: `registration_enabled`, `member_registration_enabled`, `member_email_verification`, `member_default_role`, `ldap_login_visible` (since 4.3.0).
- Since 4.0.0, `member_email_verification` is enforced: new registrations get the status `unverified` and a confirmation link (`/cms-verify-email`, valid for 48 hours, single use). The link opens a page with the button **E-Mail-Adresse bestätigen**; only pressing it (POST) confirms the address, so mail filters that fetch links cannot confirm it. They can sign in only after confirming. A completed password reset also confirms the address.
- Since 4.0.0, registering with an e-mail address that already has an account shows the same success message as a new registration; the owner of the address gets a notice instead (at most 3 per address and hour). Username conflicts are still reported. Full protection requires `member_email_verification`.
- Since 4.0.0, failed logins are also counted per account (independent of the IP): after 5 failures within 15 minutes each further attempt is delayed by 1, 2, 4, 8, 16 and at most 30 seconds.
- Read-only status: effective login protection and password policy (both set under *Settings → Security*, see [../security/LOGIN-THRESHOLDS.md](../security/LOGIN-THRESHOLDS.md)), session lifetimes, providers (password, TOTP, backup codes, passkeys/WebAuthn, LDAP), JWT.
- Action `sync_ldap` imports up to 250 directory users.
- Since 4.3.0, LDAP users sign in at `/cms-login?method=ldap` (action `ldap_login`); `ldap_login_visible` adds the button „Mit Firmenkonto anmelden“ to the regular login. Failures count towards the same per-IP limit and per-account delay as password logins; an unreachable directory does not count and aborts after `LDAP_TIMEOUT`.
- LDAP and JWT credentials are constants in `CMS/config/app.php`; SMTP credentials are stored encrypted via `/admin/mail-settings`.

## Deutsch

### Bereich „Registrierung & Konten“ (in der Datenbank gespeichert)

| Schalter | Option | Standard | Wirkung |
|---|---|---|---|
| Globale Benutzerregistrierung | `registration_enabled` | an | Öffentliche Registrierung (Standardpfad `/cms-register`, `/register` leitet weiter; Pfade konfigurierbar unter CMS-Loginseite) |
| Registrierung im Member-Bereich | `member_registration_enabled` | an | Registrierungseinstieg im Member-Kontext |
| E-Mail-Verifizierung erzwingen | `member_email_verification` | aus | Neue Registrierungen müssen den Bestätigungslink aus der Mail öffnen, bevor sie sich anmelden können (seit 4.0.0 durchgesetzt, vorher ohne Wirkung). Bestehende Konten bleiben unverändert; siehe [E-Mail-Verifizierung](#e-mail-verifizierung) |
| Standardrolle neuer Mitglieder | `member_default_role` | `member` | Nur Rollen ohne Adminrechte wählbar (`UserService::resolveRegistrationRole()`) |

### E-Mail-Verifizierung

Umgesetzt in `CMS/core/Services/EmailVerificationService.php`.

1. **Registrierung:** Ist die Option an, legt `Auth::register()` das Konto mit dem Status `unverified` an und sendet eine Bestätigungsmail an die angegebene Adresse.
2. **Link:** `/cms-verify-email?uid=<id>&token=<64 Hex-Zeichen>` (englische Anfragen mit `/en`-Präfix), 48 Stunden gültig und nur einmal verwendbar. In der Datenbank liegt nur der SHA-256-Hash des Tokens (`user_meta` `email_verification_token`, Ablauf in `email_verification_expires`). Der Aufruf des Links (`GET`) prüft nur und zeigt eine Seite mit der Schaltfläche **E-Mail-Adresse bestätigen**; erst deren `POST` bestätigt die Adresse. Mailfilter, die Links vorab abrufen (z. B. Microsoft Safe Links), können ein Konto so nicht bestätigen.
3. **Bestätigung:** Der Link setzt den Status auf `active`, löscht das Token, speichert `email_verified_at`, schreibt den Audit-Eintrag `auth.email_verified` und löst den Hook `user_email_verified` (Parameter: Benutzer-ID) aus. Gastbestellungen mit dieser Adresse werden dem Konto zugeordnet (Hook `guest_orders_assigned`). Anschließend leitet er mit Hinweis auf die Anmeldeseite.
4. **Anmeldung vor der Bestätigung:** Mit richtigem Passwort erscheint der Hinweis „E-Mail-Adresse noch nicht bestätigt“, und ein neuer Link wird gesendet (höchstens 3 Mails je Konto und Stunde; der alte Link wird ungültig). Mit falschem Passwort bleibt es bei der allgemeinen Fehlermeldung.
5. **Passwort vergessen:** Funktioniert auch für unbestätigte Konten. Ein abgeschlossener Reset belegt den Zugriff auf das Postfach und aktiviert das Konto. So kann niemand eine fremde Adresse dauerhaft blockieren.
6. **Rate-Limit:** höchstens 10 Bestätigungsversuche je IP in 15 Minuten.

Unbestätigte Konten erscheinen in der Benutzerliste mit dem Status „E-Mail unbestätigt“ (Filter `?status=unverified`, Zähler in der Kopfzeile). Freischalten ohne Link: Status auf `active` setzen oder Sammelaktion *Aktivieren*. Wird die Option ausgeschaltet, sind neue Konten sofort aktiv; bereits unbestätigte Konten bleiben unbestätigt, können ihren Link aber weiter nutzen.

Voraussetzung ist ein funktionierender Mailversand. Bei aktiver Mail-Warteschlange muss der Cron laufen.

### Registrierung mit bereits verwendeter E-Mail-Adresse

Die Registrierung verrät nicht mehr, ob eine Adresse schon ein Konto hat. Ist die Adresse vergeben, zeigt sie dieselbe Erfolgsmeldung wie bei einer neuen Registrierung, legt aber kein Konto an. Der Inhaber der Adresse erhält stattdessen eine Hinweis-Mail mit Links zur Anmeldung und zu „Passwort vergessen“ (höchstens 3 Hinweise je Adresse und Stunde, Aktion `register_existing`; Audit-Eintrag `register_existing_email`). Ein bereits vergebener **Benutzername** wird weiterhin gemeldet.

Den vollen Schutz gegen das Ausprobieren von Adressen gibt es nur mit aktiver E-Mail-Verifizierung. Ohne sie ist ein neues Konto sofort aktiv, und ein anschließender Anmeldeversuch zeigt weiterhin, ob die Adresse frei war.

### Login-Schutz und Passwortrichtlinie (Anzeige)

| Wert | Quelle | Standard |
|---|---|---|
| Max. Fehlversuche | `LoginThrottleSettings::maxAttempts()`: Einstellung unter *Einstellungen → Sicherheit* (3–20), sonst `MAX_LOGIN_ATTEMPTS` aus `config/app.php` | 5 |
| Sperrdauer | `LoginThrottleSettings::lockoutSeconds()`: Einstellung (60–3600 s), sonst `LOGIN_TIMEOUT` | 300 s |
| Verzögerung je Konto | `Auth::accountFailureDelaySeconds()` (Aktion `login_account`) | nach 5 Fehlversuchen in 15 min: 1, 2, 4, 8, 16, max. 30 s je weiterem Versuch, unabhängig von der IP; ein richtiges Passwort setzt den Zähler zurück. Seit 4.1.0 ohne `sleep()`: Der erste Versuch startet die Wartezeit in der eigenen Session und antwortet sofort mit „Bitte versuchen Sie es in N Sekunden erneut.“, nach Ablauf ist genau eine Passwortprüfung frei (10 Minuten gültig). Dritte können diese Freigabe nicht verschieben |
| Passwort-Mindestlänge | Passwort-Richtlinie (`PasswordPolicyService`, seit 4.1.0 unter *Einstellungen → Sicherheit* einstellbar) | 12 |
| Zeichenklassen | Passwort-Richtlinie | Groß-, Kleinbuchstabe, Ziffer, Sonderzeichen |
| Session Admin | Option `perf_session_timeout_admin` | 8 Stunden |
| Session Mitglied | Option `perf_session_timeout_member` | 30 Tage |

Die Seite zeigt diese Werte nur an. Login-Sperre und Passwort-Richtlinie werden unter `/admin/settings?tab=security` geändert ([../security/LOGIN-THRESHOLDS.md](../security/LOGIN-THRESHOLDS.md)), Session-Laufzeiten unter `/admin/performance-sessions` ([../performance/PERFORMANCE.md](../performance/PERFORMANCE.md)).

### Auth-Provider

`AuthManager::getAvailableProviders()` liefert den Status aller Verfahren:

| Provider | Implementierung | Voraussetzung |
|---|---|---|
| Passwort | `CMS/core/Auth.php` | – |
| TOTP (Authenticator-App) | `CMS/core/Auth/MFA/TotpAdapter.php`, `CMS/core/Totp.php` | Benutzer aktiviert im Member-Bereich |
| Backup-Codes | `CMS/core/Auth/MFA/BackupCodesManager.php` | zusammen mit TOTP |
| Passkeys (WebAuthn) | `CMS/core/Auth/Passkey/WebAuthnAdapter.php`, Tabelle `cms_passkey_credentials` | `SITE_URL` gesetzt, OpenSSL, HTTPS |
| LDAP / Active Directory | `CMS/core/Auth/LDAP/LdapAuthProvider.php` | PHP-Erweiterung `ldap`, Konstanten `LDAP_*` |
| JWT (API) | `CMS/core/Services/JwtService.php` | `JWT_SECRET` (Fallback `AUTH_KEY`), `JWT_TTL` (3600 s), `JWT_ISSUER` |

Die Seite zeigt außerdem Kennzahlen: Benutzer gesamt/aktiv, Benutzer mit MFA, mit Backup-Codes und Anzahl registrierter Passkeys.

### LDAP

Konfiguration in `CMS/config/app.php`:

```php
define('LDAP_HOST', 'ldap.example.com');
define('LDAP_PORT', 389);
define('LDAP_BASE_DN', 'dc=example,dc=com');
define('LDAP_USERNAME', 'cn=svc-cms,ou=Service,dc=example,dc=com');
define('LDAP_PASSWORD', '…');
define('LDAP_USE_SSL', false);
define('LDAP_USE_TLS', true);
define('LDAP_FILTER', '(sAMAccountName={username})');
define('LDAP_DEFAULT_ROLE', 'member');
// optional: Sekunden für Verbindungsaufbau und jede LDAP-Operation (1 bis 60, Standard 5)
define('LDAP_TIMEOUT', 5);
```

`LDAP_USE_TLS` wertet eine `ldap://`-Verbindung per StartTLS auf, `LDAP_USE_SSL` verbindet über `ldaps://` (dann ohne zusätzliches StartTLS, Port meist 636). Das Serverzertifikat prüft die LDAP-Bibliothek des Systems gegen die dort hinterlegten Zertifizierungsstellen (`TLS_CACERT` in `ldap.conf`) und gegen den Hostnamen aus `LDAP_HOST`; ein nicht vertrauenswürdiges oder unpassendes Zertifikat beendet die Verbindung vor jeder Anmeldung. Sind beide Schalter aus, laufen Dienstkonto- und Benutzerpasswörter unverschlüsselt. Antwortet der Server nicht, brechen Verbindungstest und Erstsynchronisierung nach `LDAP_TIMEOUT` Sekunden mit einer Fehlermeldung ab, statt den Admin-Request festzuhalten. Seit 4.2.20 ist die Konfiguration an die gebündelte LdapRecord 3 angepasst (`LDAP_USE_SSL` wird zu `use_tls`/ldaps, `LDAP_USE_TLS` zu `use_starttls`), und das Zeitlimit gilt auch für StartTLS, Bind und Suche.

#### Anmeldung mit Firmenkonto (seit 4.3.0)

Ist LDAP eingerichtet (`LDAP_HOST`, `LDAP_BASE_DN`, PHP-Erweiterung `ldap`), melden sich Verzeichnisbenutzer am öffentlichen Login an:

| Einstellung „Im öffentlichen Login anzeigen“ (`ldap_login_visible`) | Wirkung |
|---|---|
| aus (Standard) | Kein Hinweis im Login. Das Formular ist nur unter `/cms-login?method=ldap` erreichbar, etwa als Link im Intranet. |
| an | `/cms-login` zeigt unter den anderen Anmeldewegen den Knopf **„Mit Firmenkonto anmelden“**, der auf `/cms-login?method=ldap` führt (ein Weiterleitungsziel `redirect` wird mitgenommen). |

Das Formular sendet `action=ldap_login` an `/cms-login`. Gesucht wird mit `LDAP_FILTER` (ohne Filter nach `sAMAccountName`, `uid` oder `mail`, Sonderzeichen nach RFC 4515 maskiert), danach bindet das CMS mit dem DN und dem eingegebenen Passwort. Ein leeres Passwort wird abgewiesen, bevor eine Anfrage an den Server geht (sonst wäre es ein anonymer Bind). Beim ersten Anmelden entsteht das lokale Konto mit `LDAP_DEFAULT_ROLE`; die Zuordnung zu bestehenden Konten folgt denselben Regeln wie die Erstsynchronisierung (siehe unten).

- **Anmeldesperre:** Unbekannter Name und falsches Passwort zählen im selben IP-Limit wie der Passwort-Login (Aktion `login`, Grenzen unter *Einstellungen → Sicherheit*) und in derselben Verzögerung je Konto (`uid:<ID>` des lokalen Kontos, sonst der eingegebene Name). Wechseln zwischen Passwort und Firmenkonto verdoppelt die erlaubten Versuche also nicht. Ist die Sperre erreicht, prüft das CMS auch richtige Zugangsdaten nicht mehr (Audit `login_blocked` mit `method: ldap`).
- **Server nicht erreichbar:** Antwortet der Server nicht, scheitert der Bind des Dienstkontos oder bricht die Verbindung ab, meldet das Formular „Der Anmeldedienst Ihres Unternehmens ist gerade nicht erreichbar“. Das zählt nicht als Fehlversuch, damit ein Ausfall des Verzeichnisses niemanden aussperrt. Die Wartezeit begrenzt `LDAP_TIMEOUT` (gemessen mit einem Server, der die Verbindung annimmt und nie antwortet: Antwort nach 2,0 s bei `LDAP_TIMEOUT` 2).
- **Lokales Konto:** Ein deaktiviertes Konto bleibt gesperrt („Ihr Konto ist deaktiviert.“), auch mit gültigem Verzeichnispasswort. Gehört die Adresse des Verzeichniseintrags zu einem Konto mit erweiterten Rechten oder einer anderen Verzeichniszuordnung, wird nichts verknüpft („…keinem Benutzerkonto dieser Website zugeordnet…“). Die Einstellung „Lokale Anmeldung“ (Entra ID) gilt auch hier. Mit aktiver Zwei-Faktor-Anmeldung folgt die Abfrage unter `/mfa-challenge` wie beim Passwort-Login. Das Höchstalter der Passwort-Richtlinie gilt nicht, das Passwort liegt im Verzeichnis.
- **Audit:** `ldap_login_success`; `ldap_login_failed` mit `reason` `credentials`, `unavailable` (Schwere `error`), `sync` oder `inactive`.

Der Button **„LDAP-Erstsynchronisierung“** (`action=sync_ldap`) legt bis zu **250** Verzeichnisbenutzer mit `LDAP_DEFAULT_ROLE` an. Ein bestehendes lokales Konto wird einem Verzeichniseintrag über den gespeicherten DN zugeordnet, über die E-Mail-Adresse nur dann, wenn es noch keinem anderen DN zugeordnet ist und keine Rolle mit erweiterten Rechten (`admin`, `editor`, `author`, `moderator`) hat; andere Treffer werden übersprungen und im Kanal `ldap` protokolliert. Das Ergebnis wird im Audit-Log (`user_settings.ldap.sync`) protokolliert. Der Button ist deaktiviert, solange LDAP nicht vollständig konfiguriert ist.

> **Hinweis:** Das Speichern unter `/admin/settings` ändert in `config/app.php` nur `SITE_NAME`, `SITE_URL`, `ADMIN_EMAIL` und `CMS_DEBUG`; `LDAP_*` und `JWT_*` bleiben erhalten. Nur wenn eine dieser vier Konstanten fehlt oder mehrfach definiert ist, erzeugt das CMS die Datei aus der Vorlage neu und setzt `LDAP_*`/`JWT_*` auf leere Standardwerte; die vorherige Fassung liegt dann als `config/app.backup-<Datum>.php` vor ([../system-settings/SYSTEM.md](../system-settings/SYSTEM.md#speichern-und-configappphp)).

### Sicherheitshinweise

- Zugangsdaten für LDAP-Service-Account und JWT-Secret gehören in `config/app.php`; SMTP-Zugangsdaten werden unter `/admin/mail-settings` verschlüsselt gespeichert ([../system-settings/MAIL.md](../system-settings/MAIL.md)). Keines davon zeigt die Oberfläche im Klartext an.
- Nach Änderungen an Registrierung oder Verifizierung den Ablauf einmal mit einem Testkonto prüfen.
- Die Anmeldeseite selbst (Branding, Texte) wird unter [../themes-design/CMS-LOGINPAGE.md](../themes-design/CMS-LOGINPAGE.md) gestaltet.

### Verwandte Dokumente

[USERS.md](USERS.md) · [RBAC.md](RBAC.md) · [../../member/MEMBER-SECURITY.md](../../member/MEMBER-SECURITY.md) · [../../core/SECURITY.md](../../core/SECURITY.md) · [../../assets/ldaprecord/README.md](../../assets/ldaprecord/README.md) · [../../assets/webauthn/README.md](../../assets/webauthn/README.md)
