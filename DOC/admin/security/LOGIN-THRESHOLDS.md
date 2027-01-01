# 365CMS: Admin: Login & Sperren

> **Stand:** 2027-01-01 | **Version:** 4.5.1 | **Status:** Stable

## English (summary)

*Settings → Login & lockout* (`/admin/settings?tab=security`, `manage_settings`) sets the number of failed attempts
before an IP address is locked out (3–20) and the lockout period (60–3600 seconds). Without a setting, the constants
`MAX_LOGIN_ATTEMPTS` and `LOGIN_TIMEOUT` from `config/app.php` apply. The page shows the effective value and its
source. The limits apply to admin and member login and additionally cap password resets via link.
The page also holds the password policy and role-based MFA enforcement (accounts of selected roles without
TOTP or a user-verified passkey are confined to the MFA setup until they add a factor).

## Deutsch

| Feld | Bereich | ohne Eintrag |
|---|---|---|
| Fehlversuche bis zur Sperre | 3–20 | `MAX_LOGIN_ATTEMPTS` aus `config/app.php` (Standard 5) |
| Sperrzeit | 60–3600 Sekunden | `LOGIN_TIMEOUT` aus `config/app.php` (Standard 300) |

- Die Seite zeigt den wirksamen Wert und seine Quelle (*Einstellung* oder *Konstante*). Auch Konstanten außerhalb des
  erlaubten Bereichs werden begrenzt. *Wieder Werte aus config/app.php verwenden* entfernt die Einstellung.
- Gezählt werden Fehlversuche je IP-Adresse in der Tabelle `login_attempts`. Das gilt für die Admin- und die
  Mitglieder-Anmeldung (`Auth::login()`) und seit 4.3.0 für die Anmeldung mit Firmenkonto (`Auth::loginViaLdap()`,
  gemeinsamer Zähler, ein nicht erreichbares Verzeichnis zählt nicht, seit 4.3.2 zählen Versuche mit, die die Sperre je
  Verzeichniskonto abweist); die Passwort-Zurücksetzung per Link wird höchstens so großzügig begrenzt wie
  der Login. Die zusätzliche Verzögerung je Konto nach 5 Fehlversuchen bleibt unabhängig davon aktiv. Seit 4.2.1 hält
  die IP-Grenze von Passwort-Login und Re-Authentifizierung auch bei gleichzeitigen Anfragen.
- Seit 4.3.2 hat die Anmeldung mit Firmenkonto zusätzlich eine harte Grenze je Verzeichniskonto (DN), unabhängig von
  IP und Schreibweise: nach 3 Fehlversuchen in einer Kette mit Abständen von höchstens 30 Minuten bindet das CMS das
  Konto bis 30 Minuten nach dem letzten Fehlversuch nicht mehr (Aktion `ldap_account`, Konstanten
  `LDAP_LOCKOUT_THRESHOLD` und `LDAP_LOCKOUT_WINDOW`, keine Einstellung auf dieser Seite). Sie schützt das Konto vor
  einer Sperre im Active Directory. Gesperrte Versuche verlängern diese Kette nicht, zählen aber im IP-Limit oben.
  `user:unlock --user=<id|name|mail>` hebt sie für Verzeichniskonten mit lokalem Konto auf (DN in `ldap_dn`), seit
  4.3.3 hebt `user:unlock --ldap=<anmeldename|mail|DN>` sie auch für eine gesperrte erste Anmeldung ohne lokales Konto
  auf; ohne Eingriff endet sie nach `LDAP_LOCKOUT_WINDOW`. Einzelheiten unter
  [../users-groups/AUTH-SETTINGS.md](../users-groups/AUTH-SETTINGS.md#anmeldung-mit-firmenkonto-seit-430).
- Änderungen werden im Audit-Log festgehalten (`security.login_thresholds_updated`).
- Dienst: `CMS\Services\LoginThrottleSettings` (`maxAttempts()`, `lockoutSeconds()`, `describe()`, `save()`).
- **Konsole (seit 4.3.0):** `php CMS/cli.php user:unlock --user=<id|name|mail>` hebt die Sperre eines Kontos auf
  (Fehlversuche je Konto, Fehlversuche des zweiten Faktors, seit 4.3.2 auch die Sperre je Verzeichniskonto der
  Anmeldung mit Firmenkonto, sofern das Verzeichniskonto schon ein lokales Konto hat); Einträge anderer Konten von
  derselben IP bleiben. Seit 4.3.3 hebt `php CMS/cli.php user:unlock --ldap=<anmeldename|mail|DN>` die Sperre je
  Verzeichniskonto auch ohne lokales Konto auf (etwa `--ldap=m.muster` oder
  `--ldap="uid=m.muster,ou=people,dc=example,dc=com"`); einen Namen löst die Konsole über das Verzeichnis zum DN auf.
  Anmeldeversuche mit dessen Benutzername oder Adresse, die in die Sperre je IP zählen, entfernt der Befehl seit 4.3.2
  nur mit `--ip=<adresse>` und nur von dieser Adresse, sonst bekäme ein Angreifer gegen das Konto neue Versuche.
  Verbleibende Zeilen nennt er als Warnung (`data.per_address_attempts_kept`); ohne `--ip` endet die Sperre je IP des
  Kontoinhabers mit der Sperrdauer. Dienst: `CMS\Services\Security\LoginLockoutService`. Der
  Passwort-Login selbst setzt den Zähler des zweiten Faktors weiterhin nicht zurück.

## Passwort-Richtlinie

Zweites Formular auf derselben Seite (eigenes CSRF-Token `admin_password_policy`, Audit-Log `password_policy_saved`).
Die Standardwerte entsprechen dem Verhalten bis 4.0.0.

| Feld | Bereich | Standard |
|---|---|---|
| Mindestlänge | 8–128 Zeichen | 12 |
| Zeichenklassen | Groß-, Kleinbuchstabe, Ziffer, Sonderzeichen (je abschaltbar) | alle an |
| Passwort-Historie | 0–24 (0 = aus) | 5 |
| Höchstalter | 0–730 Tage (0 = nie) | 0 |

- **Zeichenklassen sind Unicode-fähig:** Umlaute zählen als Groß- bzw. Kleinbuchstaben, als Sonderzeichen gilt alles außer
  Buchstaben und Ziffern (bis 4.0.0 nur `A–Z`/`a–z`; `ß` zählte als Sonderzeichen). Der Live-Tester unter
  *Benutzer → Einstellungen* prüft mit denselben Mustern.
- **Geltungsbereich:** Registrierung, Passwortänderung im Mitgliederbereich, Anlegen/Bearbeiten im Admin, Zurücksetzen per
  Link. Die Historie wird geprüft, sobald das Konto feststeht (Änderung, Admin-Bearbeitung, Zurücksetzen); gespeichert werden
  nur bcrypt-Hashes (`password_history`). Historie 0 löscht die gespeicherten Hashes beim nächsten Wechsel.
- **Höchstalter:** Nach dem Passwort-Login mit abgelaufenem Passwort führt jede Seite zur Passwortänderung, bis ein neues
  Passwort gesetzt ist. Grundlage ist `users.password_changed_at` (Bestandskonten: Registrierungsdatum).
- **Erweiterungen** können die Richtlinie über den Filter `cms_password_policy` nur verschärfen; jede Änderung löst
  `cms_password_changed` aus.
- Dienst: `CMS\Services\Security\PasswordPolicyService`; Spezifikation:
  [DOC_PLAN/v4/4.1-01-IDENTITY.md](../../../DOC_PLAN/v4/4.1-01-IDENTITY.md) §1a.

### Geleakte Passwörter (seit 4.4.3)

Das Kontrollkästchen „Geleakte Passwörter ablehnen“ in der Karte der Passwort-Richtlinie ist ab Werk eingeschaltet. Jedes neue Passwort wird mit der Sammlung von *Have I Been Pwned* verglichen. Das CMS sendet dafür nur die ersten fünf Zeichen des SHA-1-Hashes an `api.pwnedpasswords.com`; aus den zurückgegebenen Hash-Enden prüft es selbst, ob das Passwort dabei ist. Weder das Passwort noch der Benutzername verlassen den Server, die IP-Adresse des Servers sieht der Dienst.

- Antwortet der Dienst nicht innerhalb von drei Sekunden, wird das Passwort angenommen. Ein Ausfall sperrt also niemanden aus.
- Wer keine ausgehende Verbindung möchte, schaltet das Kästchen ab.
- Vorhandene Passwörter bleiben gültig; geprüft wird beim Setzen und Ändern.

## Hinweis bei Anmeldung von einem neuen Gerät (seit 4.4.3)

Die Karte „Neue Geräte“ legt fest, wer eine Mail bekommt, wenn sein Konto von einem unbekannten Browser aus benutzt wird: niemand, alle Rollen außer „Mitglied“ (Standard) oder alle Konten. Die Mail nennt Zeitpunkt, Browser und IP-Adresse und verweist auf die Seite *Sicherheit* im Mitgliederbereich.

- Erkannt wird der Browser am Cookie `cms_known_device`, nicht an Merkmalen des Geräts. Gelöschte Cookies und private Fenster gelten deshalb als neues Gerät.
- Die erste Anmeldung nach dem Einschalten legt das Gerät ohne Mail an.
- Je Konto gehen höchstens drei Hinweise am Tag hinaus. Im Audit-Log steht jede Anmeldung von einem neuen Gerät (`login_new_device`).
- Das Cookie dient allein der Kontosicherheit. Nimm es trotzdem in deine Datenschutz- und Cookie-Hinweise auf.

## MFA-Zwang je Rolle

Drittes Formular auf derselben Seite (eigenes CSRF-Token `admin_mfa_policy`, Audit-Log `mfa_policy_saved` mit
Vorher/Nachher). Standard: keine Rolle.

- **Wirkung:** Ein angemeldetes Konto einer gewählten Rolle ohne anerkannten zweiten Faktor erreicht nur noch
  `/mfa-setup`, `/member/security` (TOTP einrichten, Passkey registrieren), `/logout` und statische Assets. Alle anderen
  Seiten leiten mit 303 auf `/mfa-setup` um, API-Aufrufe mit Sitzung erhalten `403 {"error":"mfa_setup_required"}`.
  Aufrufe mit Bearer-Token (API-Clients) sind ausgenommen. Seit 4.1.1 gilt der Zwang auch für die direkt ausgelieferten
  Einstiegsdateien `update.php` und `orders.php` (`MfaEnforcementService::enforceOnEntryPoint()`). Die erste Umleitung je
  Sitzung schreibt `mfa_enforcement_redirect` ins Audit-Log.
- **Anerkannte Faktoren:** aktive Authenticator-App (TOTP) oder ein Passkey mit User Verification (PIN/Biometrie,
  `passkey_credentials.user_verified = 1`). Passkeys aus der Zeit vor 4.1.0 zählen nach der nächsten Anmeldung mit
  PIN/Biometrie. Eine Entra-ID-Anmeldung mit MFA-Nachweis (`amr`) gilt nur für die laufende Sitzung ([SSO-ENTRA.md](SSO-ENTRA.md)).
  Seit 4.3.6 fragen Passwort-, LDAP- und Entra-Anmeldung ohne `amr`-Nachweis diesen Faktor unter `/mfa-challenge` ab
  (Passkey nur mit `user_verified = 1` und gesetztem UV-Bit, Challenge höchstens 300 Sekunden gültig, nach fünf
  Fehlversuchen beginnt die Anmeldung von vorn); ohne nutzbaren Passkey bleiben Backup-Codes oder `user:mfa-reset`.
- **Kein Aussperren:** Die eigene Rolle lässt sich nur wählen, wenn das eigene Konto bereits einen Faktor hat. Bei aktivem
  Zwang lehnen `/mfa-disable`, „2FA deaktivieren“ und „Passkey entfernen“ das Entfernen des letzten Faktors ab.
- **Reihenfolge der Weiche** (`Router::enforceAccountGates()`, aufgerufen aus `Router::dispatch()` nach dem Wartungsmodus und vor dem CSRF-Block): erst abgelaufenes
  Passwort (nur Sicherheitsseite mit Aktion `password_change`), dann MFA-Zwang.
- **Erweiterungen** können den Zwang über den Filter `cms_mfa_enforcement_required` zusätzlich einschalten, aber für eine
  gewählte Rolle nicht aufheben.
- Dienst: `CMS\Services\Security\MfaEnforcementService`; Spezifikation:
  [4.1-01-IDENTITY.md](../../../DOC_PLAN/v4/4.1-01-IDENTITY.md) §1b.
