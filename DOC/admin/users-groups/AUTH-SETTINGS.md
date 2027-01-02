# 365CMS Projektdokumentation | Admin: Benutzer- & Auth-Einstellungen

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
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
- Since 4.3.2, each directory account (DN) also has a hard limit in the CMS, independent of IP, session and spelling: after a chain of `LDAP_LOCKOUT_THRESHOLD` failures (default 3, `0` = off, at most 10) whose gaps and whose latest failure are at most `LDAP_LOCKOUT_WINDOW` seconds old (default 1800, 60 to 7200), the CMS no longer binds that account, not even with the correct password, so the CMS login cannot lock the account in Active Directory. Locked attempts still count toward the per-IP limit `login`. `user:unlock --user=…` lifts the lock for directory accounts that have a local account (DN from `ldap_dn`); since 4.3.3 `user:unlock --ldap=<login name|e-mail|DN>` also lifts a locked first login without a local account (a name is resolved to the DN through the directory, which needs PHP extension `ldap` and network access to the directory on the console host; otherwise pass the DN). Without intervention the lock expires after `LDAP_LOCKOUT_WINDOW`. Unknown names cost the same directory operations as known ones (compensating bind to `cn=365cms-timing-dummy,<LDAP_BASE_DN>`). If the directory name is already taken by a local account, the new account is created as `<name>-xxxx`; a failed creation ends with the „nicht zugeordnet“ message instead of HTTP 500.
- Since 4.3.3, directory accounts are matched by a stable directory ID first (`objectGUID` in Active Directory, otherwise `entryUUID`; stored as `ldap_guid` in `user_meta`), then by the stored DN, then by e-mail address under the 4.3.1 rules. A moved or renamed entry keeps its local account and the stored DN follows it. A DN reused by a new directory object (account deleted and recreated) no longer takes over the old local account. `LDAP_UID_ATTRIBUTE` selects another attribute (e.g. `nsUniqueId`); `none` restores the 4.3.2 behaviour. The per-account lock stays keyed by DN.
- LDAP and JWT credentials are constants in `CMS/config/app.php`; SMTP credentials are stored encrypted via `/admin/mail-settings`.

## Deutsch

### Bereich „Registrierung & Konten“ (in der Datenbank gespeichert)

| Schalter | Option | Standard | Wirkung |
|---|---|---|---|
| Globale Benutzerregistrierung | `registration_enabled` | an | Öffentliche Registrierung (Standardpfad `/cms-register`, `/register` leitet weiter; Pfade konfigurierbar unter CMS-Loginseite) |
| Registrierung im Member-Bereich | `member_registration_enabled` | an | Registrierungseinstieg im Member-Kontext |
| E-Mail-Verifizierung erzwingen | `member_email_verification` | aus | Neue Registrierungen müssen den Bestätigungslink aus der Mail öffnen, bevor sie sich anmelden können (seit 4.0.0 durchgesetzt, vorher ohne Wirkung). Bestehende Konten bleiben unverändert; siehe [E-Mail-Verifizierung](#e-mail-verifizierung) |
| Standardrolle neuer Mitglieder | `member_default_role` | `member` | Nur Rollen ohne Adminrechte wählbar (`UserService::resolveRegistrationRole()`) |

Seit 4.5.4 steht darunter der Schalter *Als Benutzer ansehen* (`view_as_enabled`, ab Werk aus). Er hat einen eigenen Speichern-Knopf (Aktion `save_view_as`), siehe [VIEW-AS.md](VIEW-AS.md).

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
| Geleakte Passwörter | Passwort-Richtlinie, seit 4.4.3 | gesperrt (abschaltbar) |
| Hinweis bei neuem Gerät | *Einstellungen → Sicherheit*, seit 4.4.3 | alle Rollen außer „Mitglied“ |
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
// optional (seit 4.3.2): Sperre je Verzeichniskonto, Fehlversuche bis zur Sperre (0 = aus, höchstens 10, Standard 3)
define('LDAP_LOCKOUT_THRESHOLD', 3);
// optional (seit 4.3.2): höchster Abstand der Fehlversuche einer Kette und Dauer der Sperre in Sekunden (60 bis 7200, Standard 1800)
define('LDAP_LOCKOUT_WINDOW', 1800);
// optional (seit 4.3.3): Attribut der stabilen Verzeichniskennung (auto = objectGUID, sonst entryUUID; 'none' = aus)
define('LDAP_UID_ATTRIBUTE', 'auto');
```

`LDAP_USE_TLS` wertet eine `ldap://`-Verbindung per StartTLS auf, `LDAP_USE_SSL` verbindet über `ldaps://` (dann ohne zusätzliches StartTLS, Port meist 636). Das Serverzertifikat prüft die LDAP-Bibliothek des Systems gegen die dort hinterlegten Zertifizierungsstellen (`TLS_CACERT` in `ldap.conf`) und gegen den Hostnamen aus `LDAP_HOST`; ein nicht vertrauenswürdiges oder unpassendes Zertifikat beendet die Verbindung vor jeder Anmeldung. Sind beide Schalter aus, laufen Dienstkonto- und Benutzerpasswörter unverschlüsselt. Antwortet der Server nicht, brechen Verbindungstest und Erstsynchronisierung nach `LDAP_TIMEOUT` Sekunden mit einer Fehlermeldung ab, statt den Admin-Request festzuhalten. Seit 4.2.20 ist die Konfiguration an die gebündelte LdapRecord 3 angepasst (`LDAP_USE_SSL` wird zu `use_tls`/ldaps, `LDAP_USE_TLS` zu `use_starttls`), und das Zeitlimit gilt auch für StartTLS, Bind und Suche.

#### Anmeldung mit Firmenkonto (seit 4.3.0)

Ist LDAP eingerichtet (`LDAP_HOST`, `LDAP_BASE_DN`, PHP-Erweiterung `ldap`), melden sich Verzeichnisbenutzer am öffentlichen Login an:

| Einstellung „Im öffentlichen Login anzeigen“ (`ldap_login_visible`) | Wirkung |
|---|---|
| aus (Standard) | Kein Hinweis im Login. Das Formular ist nur unter `/cms-login?method=ldap` erreichbar, etwa als Link im Intranet. |
| an | `/cms-login` zeigt unter den anderen Anmeldewegen den Knopf **„Mit Firmenkonto anmelden“**, der auf `/cms-login?method=ldap` führt (ein Weiterleitungsziel `redirect` wird mitgenommen). |

Das Formular sendet `action=ldap_login` an `/cms-login`. Gesucht wird mit `LDAP_FILTER` (ohne Filter nach `sAMAccountName`, `uid` oder `mail`, Sonderzeichen nach RFC 4515 maskiert), danach bindet das CMS mit dem DN und dem eingegebenen Passwort. Ein leeres Passwort wird abgewiesen, bevor eine Anfrage an den Server geht (sonst wäre es ein anonymer Bind). Beim ersten Anmelden entsteht das lokale Konto mit `LDAP_DEFAULT_ROLE`; die Zuordnung zu bestehenden Konten folgt denselben Regeln wie die Erstsynchronisierung (siehe unten). Ist der Name aus dem Verzeichnis (`sAMAccountName`, `uid`, sonst die E-Mail-Adresse) lokal schon vergeben oder länger als 60 Zeichen, entsteht das Konto seit 4.3.2 mit einem freien Namen der Form `<name>-xxxx` (vier Hex-Zeichen); das gleichnamige lokale Konto bleibt unberührt und wird nicht übernommen. Seit 4.4.3 zählt die Verzögerung je Konto Fehlversuche mit Firmenkonto nur dann beim lokalen Konto, wenn es mit dem Verzeichnis verknüpft ist (`ldap_dn` oder `ldap_guid`), sonst unter dem eingegebenen Namen. Das gleichnamige lokale Konto wird also nicht mehr verzögert. Ist die E-Mail-Adresse des Eintrags länger als 100 Zeichen oder scheitert das Anlegen in der Datenbank, sieht die Person „…keinem Benutzerkonto dieser Website zugeordnet…“, im Audit steht `ldap_login_failed` mit Grund `sync` (bis 4.3.1 endete das mit HTTP 500).

- **Zuordnung über die Verzeichniskennung (seit 4.3.3):** Das CMS fordert bei jeder Suche die stabile Kennung des Eintrags an (`objectGUID` im Active Directory, sonst `entryUUID`, etwa in OpenLDAP) und speichert sie am lokalen Konto in `user_meta` unter `ldap_guid` (Form `<attribut>:<wert>`, z. B. `entryuuid:6f2c…`). Zugeordnet wird in dieser Reihenfolge: über die Kennung, dann über den gespeicherten DN (dabei wird die Kennung nachgetragen), dann über die E-Mail-Adresse nach den Regeln aus 4.3.1. Verschiebt oder benennt das Verzeichnis ein Konto um, bleibt die Anmeldung beim bisherigen lokalen Konto, und der gespeicherte DN wird nachgeführt (bis 4.3.2 war ein solches Konto „nicht zugeordnet“ oder erhielt bei neuer Adresse ein zweites Konto). Trägt ein lokales Konto unter dem DN eine andere Kennung desselben Attributs, gehört der DN jetzt einem anderen Verzeichnisobjekt (Konto gelöscht und neu angelegt): Es wird nicht übernommen, die E-Mail-Regeln entscheiden. Bei anderer Adresse entsteht ein neues Konto, und der DN wird vom alten Konto gelöst (es behält seine Kennung und gilt weiter als verknüpft); bei gleicher Adresse meldet die Anmeldung „…keinem Benutzerkonto dieser Website zugeordnet…“. Soll dieselbe Person ihr altes Konto behalten, löschen Sie dort die Kennung, etwa mit `DELETE FROM cms_user_meta WHERE meta_key = 'ldap_guid' AND user_id = <ID>;` (Tabellenpräfix anpassen); die nächste Anmeldung ordnet dann über den DN zu und speichert die neue Kennung. Ein Konto, das nur eine Kennung und keinen DN trägt, gilt als verknüpft und wird nie über die E-Mail-Adresse übernommen. Liefert ein Eintrag keine Kennung (etwa weil das Dienstkonto das Attribut nicht lesen darf), ordnet das CMS wie bis 4.3.2 über DN und Adresse zu und vermerkt das im Kanal `ldap`. `LDAP_UID_ATTRIBUTE` wählt ein anderes eindeutiges Attribut, z. B. `nsUniqueId` für 389 Directory Server ohne entryUUID; ein ungültiger Name gilt als `auto` (Warnung im Kanal `ldap`); `none` schaltet die Zuordnung über die Kennung ab (Verhalten von 4.3.2, keine Kennung wird gespeichert, vorhandene gelten weiter als Verknüpfung). Die Sperre je Verzeichniskonto zählt weiter je DN. Restrisiko: Wer im Verzeichnis seine eigene Adresse (`mail`) ändern darf, kann bei der ersten Anmeldung ein noch nicht verknüpftes, unprivilegiertes lokales Konto mit bestätigter Adresse übernehmen (Regeln aus 4.3.1). Personen sollten ihr Attribut `mail` deshalb nicht selbst ändern dürfen (ACL im Verzeichnis).
- **Anmeldesperre:** Unbekannter Name und falsches Passwort zählen im selben IP-Limit wie der Passwort-Login (Aktion `login`, Grenzen unter *Einstellungen → Sicherheit*) und in einer Verzögerung je Name. Seit 4.4.3 hat sie eine eigene Kette (`ldap:<name>`): Fehlversuche mit Firmenkonto bremsen kein gleichnamiges lokales Konto, Fehlversuche mit Passwort bremsen weiter beide Wege. Wechseln zwischen Passwort und Firmenkonto verdoppelt die erlaubten Versuche also nicht. Seit 4.3.2 zählen dort auch Versuche, die die Sperre je Verzeichniskonto abweist (siehe nächster Punkt). Ist die Sperre erreicht, prüft das CMS auch richtige Zugangsdaten nicht mehr (Audit `login_blocked` mit `method: ldap`).
- **Sperre je Verzeichniskonto (seit 4.3.2):** Jeder Bind mit einem falschen Passwort erhöht im Active Directory den Fehlerzähler des Kontos (`badPwdCount`); erreicht er die Kontosperrschwelle, ist das Konto für Arbeitsplatz, Mail und VPN gesperrt. IP-Limit und Verzögerung je Konto verhindern das nicht, weil mehrere IPs und Sitzungen sie umgehen. Deshalb zählt das CMS Fehlversuche zusätzlich je Verzeichniskonto (DN), unabhängig von IP, Sitzung und Schreibweise des Namens (`sAMAccountName`, `uid`, `mail`, Groß- und Kleinschreibung führen auf denselben Zähler; Aktion `ldap_account` in `login_attempts`). Bilden die letzten `LDAP_LOCKOUT_THRESHOLD` Fehlversuche (Standard 3) eine Kette, in der jeder Abstand und der letzte Fehlversuch höchstens `LDAP_LOCKOUT_WINDOW` Sekunden (Standard 1800) zurückliegen, bindet das CMS dieses Konto nicht mehr, auch nicht mit richtigem Passwort, und meldet „Zu viele fehlgeschlagene Anmeldeversuche mit diesem Firmenkonto. … vorübergehend gesperrt …“. Gesperrte Versuche binden nicht mit dem eingegebenen Passwort (nur Dienstkonto-Bind und Suche) und verlängern die Sperre nicht, zählen aber im IP-Limit `login` wie ein Fehlversuch (nicht in der Verzögerung je Konto): Auch ein gesperrter Versuch kostet eine Anfrage an das Verzeichnis und eine Audit-Zeile, ohne diese Zählung schickte eine IP für einen gesperrten Namen beliebig viele davon. Die Kettenregel bildet die Zählung des AD nach: Liegt die Schwelle unter der Kontosperrschwelle des AD und das Fenster mindestens bei „Kontosperrungszähler zurücksetzen nach“, kann der CMS-Login das AD-Konto nicht sperren (3 Versuche je 30 Minuten passt zu den gängigen Richtlinien 5/15 min, 10/10 min und 5/30 min). Fehlversuche, die direkt am Verzeichnis entstehen (etwa an der Windows-Anmeldung), kennt das CMS nicht. Ein gelungener Bind löscht die Kette, `LDAP_LOCKOUT_THRESHOLD` 0 schaltet sie ab. `user:unlock --user=<id|name|mail>` hebt die Sperre für Verzeichniskonten mit lokalem Konto auf: Den Schlüssel bildet der Befehl aus dem DN in `user_meta` (`ldap_dn`) und aus Benutzername und Adresse des lokalen Kontos. Seit 4.3.3 hebt `user:unlock --ldap=<anmeldename|mail|DN>` die Sperre auch für eine erste Anmeldung auf, zu der es noch kein lokales Konto gibt: Einen Namen oder eine Adresse löst die Konsole mit Dienstkonto und `LDAP_FILTER` wie die Anmeldung zum DN auf; dafür braucht die Konsole die PHP-Erweiterung `ldap` und Netzzugang zum Verzeichnis. Fehlt beides, hebt der Befehl nur die Sperre unter dem eingegebenen Namen auf und rät in einer Warnung zu `--ldap=<DN>`; einen DN (Groß- und Kleinschreibung sowie Leerzeichen um `,` und `=` zählen nicht) verwendet er direkt. Ohne Eingriff endet die Sperre `LDAP_LOCKOUT_WINDOW` Sekunden nach dem letzten Fehlversuch; `LDAP_LOCKOUT_THRESHOLD` 0 schaltet sie als letzter Ausweg ganz ab. Wer einen Kontonamen kennt, kann mit drei Anfragen je 30 Minuten die Anmeldung mit Firmenkonto für dieses Konto im CMS blockiert halten; andere Anmeldewege und das Konto im Verzeichnis bleiben davon unberührt. Unbekannte Namen zählen unter dem eingegebenen Namen und werden genauso gesperrt. Restkanal: Verschiedene Schreibweisen eines vorhandenen Eintrags teilen sich einen Zähler, die eines unbekannten Namens nicht; wer zwei Schreibweisen kennt, kann daran erkennen, ob der Eintrag existiert.
- **Antwortzeit (seit 4.3.2):** Bei einem unbekannten Namen bindet das CMS zum Ausgleich einmal mit dem DN `cn=365cms-timing-dummy,<LDAP_BASE_DN>` und dem eingegebenen Passwort und danach wieder als Dienstkonto, dieselbe Folge wie bei einem falschen Passwort, damit vorhandene Verzeichnisnamen nicht an der Antwortzeit erkennbar sind. Im Protokoll des Verzeichnisdienstes erscheint dafür je Versuch ein fehlgeschlagener Bind auf diesen DN; ein Eintrag dieses Namens darf nicht angelegt werden. Ein gesperrter Versuch bindet für bekannte und unbekannte Namen gar nicht.
- **Server nicht erreichbar:** Antwortet der Server nicht, scheitert der Bind des Dienstkontos oder bricht die Verbindung ab, meldet das Formular „Der Anmeldedienst Ihres Unternehmens ist gerade nicht erreichbar“. Das zählt nicht als Fehlversuch, damit ein Ausfall des Verzeichnisses niemanden aussperrt. Die Wartezeit begrenzt `LDAP_TIMEOUT` (gemessen mit einem Server, der die Verbindung annimmt und nie antwortet: Antwort nach 2,0 s bei `LDAP_TIMEOUT` 2).
- **Lokales Konto:** Ein deaktiviertes Konto bleibt gesperrt („Ihr Konto ist deaktiviert.“), auch mit gültigem Verzeichnispasswort. Gehört die Adresse des Verzeichniseintrags zu einem Konto mit erweiterten Rechten oder einer anderen Verzeichniszuordnung, wird nichts verknüpft („…keinem Benutzerkonto dieser Website zugeordnet…“). Die Einstellung „Lokale Anmeldung“ (Entra ID) gilt auch hier. Mit aktiver Zwei-Faktor-Anmeldung (Authenticator-App oder Passkey mit Gerätesperre) folgt die Abfrage unter `/mfa-challenge` wie beim Passwort-Login. Das Höchstalter der Passwort-Richtlinie gilt nicht, das Passwort liegt im Verzeichnis.
- **Passwort (seit 4.4.6):** Gilt, solange `LDAP_HOST` und `LDAP_BASE_DN` gesetzt sind. Passwortabfragen (Sicherheitsseite, E-Mail-Änderung, 2FA-Einrichtung) verlangen bei zugeordneten Konten das Passwort des Firmenkontos; Fehlversuche zählen in derselben Sperre je Verzeichniskonto, ein nicht erreichbarer Server zählt nicht. Bei Admins zählt die falsche Eingabe auch dann, denn sie haben daneben ein lokales Passwort. Ein eigenes lokales Passwort können sich diese Konten nicht setzen: „Passwort vergessen“ verschickt statt des Links einen Hinweis auf das Unternehmen, und `user:reset-password --send-link` lehnt ab. Sonst käme ein im Verzeichnis gesperrtes Konto über den Link zurück. Admins behalten den lokalen Notfallzugang; die Verwaltung und `--password-stdin` können weiter ein Passwort setzen. Früher gesetzte lokale Passwörter gelten weiter, bis sie das Höchstalter der Passwort-Richtlinie erreichen. **Wer im Verzeichnis gesperrt wird, bleibt in laufenden Sitzungen angemeldet:** Konto auch hier deaktivieren oder unter *Benutzer bearbeiten* alle Sitzungen beenden.
- **Audit:** `ldap_login_success`; `ldap_login_failed` mit `reason` `credentials`, `unavailable` (Schwere `error`), `sync`, `inactive` oder seit 4.3.2 `locked` (Sperre je Verzeichniskonto).

Der Button **„LDAP-Erstsynchronisierung“** (`action=sync_ldap`) legt bis zu **250** Verzeichnisbenutzer mit `LDAP_DEFAULT_ROLE` an. Ein bestehendes lokales Konto wird einem Verzeichniseintrag seit 4.3.3 zuerst über die gespeicherte Verzeichniskennung (`ldap_guid`), dann über den gespeicherten DN zugeordnet (siehe oben; der Lauf trägt die Kennung bei allen zugeordneten Konten nach), über die E-Mail-Adresse nur dann, wenn es noch keinem anderen DN zugeordnet ist, keine Rolle mit erweiterten Rechten (`admin`, `editor`, `author`, `moderator`) hat und (seit 4.3.1) aktiv ist, eine bestätigte Adresse hat und keinem MFA-Zwang unterliegt; andere Treffer werden übersprungen und im Kanal `ldap` protokolliert. Neue Konten erhalten wie bei der Anmeldung einen freien Namen (`<name>-xxxx`), wenn der Verzeichnisname lokal vergeben ist. Seit 4.3.2 zählt ein Eintrag, dessen Abgleich in der Datenbank scheitert, als Fehler, und der Lauf geht mit dem nächsten weiter (bis 4.3.1 brach er ab und meldete den Datenbankfehler). Das Ergebnis wird im Audit-Log (`user_settings.ldap.sync`) protokolliert. Der Button ist deaktiviert, solange LDAP nicht vollständig konfiguriert ist.

> **Hinweis:** Das Speichern unter `/admin/settings` ändert in `config/app.php` nur `SITE_NAME`, `SITE_URL`, `ADMIN_EMAIL` und `CMS_DEBUG`; `LDAP_*` und `JWT_*` bleiben erhalten. Nur wenn eine dieser vier Konstanten fehlt oder mehrfach definiert ist, erzeugt das CMS die Datei aus der Vorlage neu und setzt `LDAP_*`/`JWT_*` auf leere Standardwerte (Konstanten, die die Vorlage nicht kennt, übernimmt sie seit 4.3.6 in den Block „Eigene Konstanten“); die vorherige Fassung liegt dann als `config/app.backup-<Datum>.php` vor ([../system-settings/SYSTEM.md](../system-settings/SYSTEM.md#speichern-und-configappphp)).

### Sicherheitshinweise

- Zugangsdaten für LDAP-Service-Account und JWT-Secret gehören in `config/app.php`; SMTP-Zugangsdaten werden unter `/admin/mail-settings` verschlüsselt gespeichert ([../system-settings/MAIL.md](../system-settings/MAIL.md)). Keines davon zeigt die Oberfläche im Klartext an.
- Nach Änderungen an Registrierung oder Verifizierung den Ablauf einmal mit einem Testkonto prüfen.
- Die Anmeldeseite selbst (Branding, Texte) wird unter [../themes-design/CMS-LOGINPAGE.md](../themes-design/CMS-LOGINPAGE.md) gestaltet.

### Verwandte Dokumente

[USERS.md](USERS.md) · [RBAC.md](RBAC.md) · [../../member/MEMBER-SECURITY.md](../../member/MEMBER-SECURITY.md) · [../../core/SECURITY.md](../../core/SECURITY.md) · [../../assets/ldaprecord/README.md](../../assets/ldaprecord/README.md) · [../../assets/webauthn/README.md](../../assets/webauthn/README.md)
