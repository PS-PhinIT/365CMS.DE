# 365CMS Projektdokumentation | Mitglieder-Sicherheit

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable | **Website:** [365CMS.DE](https://365cms.de/)
> **Kurzbeschreibung:** Sicherheitsreferenz für Authentifizierung, CSRF, Capabilities, privates Caching, benutzerbezogene Medien, sichere Ausgabe und die Trennung von Member- und Admin-Bereich. Sie entspricht der Implementierung von Version 4.3.2.

# 365CMS Member Security

## English: user guide

Use a unique password, enable TOTP/MFA or a passkey, review active sessions, and store backup codes offline. Treat uploaded files and profile data as private: the member area is scoped to the signed-in account, and actions that change data require the page's form token.

## English: technical reference

- `MemberController::requireAuth()` protects every runtime page. `MemberRouter` applies the same login check before rendering or dispatching.
- `bootstrap.php` calls `CacheManager::sendResponseHeaders('private')`; member responses must not be shared between users.
- `csrfToken($action)` generates `member_{action}` tokens through `Security`, it creates exactly one token per action and request and hands it to every form of the page, so long lists (e.g. 40 files in `/member/media`) no longer push the first rows' tokens out of the 20-entry session buffer. Tokens stay single-use; every POST ends with a redirect (PRG). `verifyCsrf()` accepts the form token or `X-CSRF-TOKEN` and verifies the same action namespace.
- Form actions use separate contexts: `profile_save`, `email_change_cancel`, `notifications_save`, `notifications_read`, `privacy_action`, `messages_action`, `media_action`, `favorites_action`, `security_password`, `security_mfa`, `security_passkey`, `security_sessions`, `security_sso`, `subscription_trial` (since 4.6.2), and `subscription_cancel`. Logout uses a dedicated `logout` token.
- Re-authentication with the current password is required for `totp_start`, `totp_disable`, `backup_generate`, `passkey_register`, `passkey_delete`, `sessions_revoke_all`, `sso_link`, `sso_unlink` and the account deletion request `privacy_delete_request`. Since 4.1.0 a Microsoft sign-in less than 10 minutes old may replace the password for `totp_start` and `passkey_register` (SSO accounts without a known password). `totp_confirm` is bound to the setup started in the same session.
- Profile input is validated: `birth_date` as a real calendar date not in the future, `phone` (digits, spaces, `+()/-.`, max. 40), `company`/`position`/`location` max. 120 characters, `notification_frequency` only `immediate|daily|weekly`, unknown notification preference keys are dropped, passkey names max. 100 characters.
- Security actions are allowlisted (`password_change`, `totp_start`, `totp_confirm`, `totp_disable`, `backup_generate`, `passkey_register`, `passkey_delete`, `sessions_revoke_all`, `sso_link`, `sso_unlink`) and select the matching CSRF context. `sso_unlink` is refused while local sign-in of the account is restricted; only an administrator can unlink then.
- Since 4.0.0, a new e-mail address entered on `/member/profile` (current password required) takes effect only after the link sent to that address is opened and the button **E-Mail-Adresse bestätigen** on that page is pressed (`/cms-confirm-email-change`, 48 hours, single use). Opening the link alone changes nothing, so mail filters that fetch links cannot confirm an address. The old address is notified and stays active until then. If the address already belongs to another account, the member sees the same response and the owner of that address gets a notice instead. Since 4.3.6 at most 3 mails per hour go to the same target address, across all accounts (`EmailChangeService::ADDRESS_LIMIT`); beyond that the change is saved without a new mail and the previously sent link stays valid.
- `sessions_revoke_all` (*Überall sonst abmelden*, current password required) ends all other sessions and invalidates issued API tokens; the current session stays signed in.
- TOTP secrets are stored encrypted (`CryptoService`).
- Media paths are normalized below `member/user-{id}`; traversal, foreign roots, and unbounded move targets are rejected. Uploads use `/api/upload`, a member token, configured size limits, and configured MIME/type allowlists. Since 4.2.6 each member has a storage quota (`CMS_MEMBER_UPLOAD_QUOTA_MB`, default 200 MB). Profile fields with the editor use `/api/media`: since 4.3.1 members can only add images there, only while `member_uploads_enabled` is on, stored publicly below `editorjs/user-{id}`. Since 4.3.6 these images count toward the same quota (`member/user-{id}` plus `editorjs/user-{id}`, also for images fetched by URL), and remote fetches (`fetch_link` link preview, `fetch_image`) are limited to 30 per account in 10 minutes (administrators 120), otherwise HTTP 429.
- Profile URLs, dynamic field types, dashboard links, colors, labels, and widget text are sanitized before persistence or output. Templates escape output with `htmlspecialchars`.
- Plugin sections require login and may declare a capability. `null`/`member` allows every logged-in member, `admin` maps to `Auth::isAdmin()`, and any other value must match the user's role or a granted role capability (`Auth::hasCapability()`); unknown names fail closed since 4.0.0.
- Admin configuration is separate from member access: it requires administrator status, an allowlisted capability, the enabled admin page module, and CSRF action `admin_member_dashboard`.
- Missing database tables, unavailable optional services, failed callbacks, unknown routes, invalid settings, and missing theme files use safe fallbacks; they do not grant cross-user access.

---

# 365CMS-Sicherheit im Mitgliederbereich

## Deutsch: Anwenderblock

Verwenden Sie ein einzigartiges Passwort, aktivieren Sie TOTP/MFA oder einen Passkey, prüfen Sie aktive Sitzungen und bewahren Sie Backup-Codes offline auf. Dateien unter `/member/media` und nicht veröffentlichte Profildaten bleiben privat; Bilder, die Sie in ein Profilfeld mit Editor einfügen, sind öffentlich abrufbar. Der Bereich ist auf das angemeldete Konto begrenzt und jede Änderung benötigt das Formular-Token der jeweiligen Seite.

## Deutsch: Technikblock

- `MemberController::requireAuth()` schützt jede Runtime-Seite; `MemberRouter` prüft vor Rendering und Dispatch ebenfalls den Login.
- `bootstrap.php` ruft `CacheManager::sendResponseHeaders('private')` auf; Antworten dürfen nicht zwischen Benutzern geteilt werden.
- `csrfToken($action)` erzeugt über `Security` Tokens im Namensraum `member_{action}`. Seit 4.0.0 entsteht je Aktion und Request genau ein Token, das alle Formulare der Seite nutzen; lange Listen (z. B. 40 Dateien unter `/member/media`) verdrängen die Tokens der ersten Zeilen nicht mehr aus dem 20er-Puffer der Session. Tokens bleiben Einmal-Tokens; jeder POST endet mit einer Weiterleitung (PRG). `verifyCsrf()` prüft Formular-Token oder `X-CSRF-TOKEN` im selben Kontext.
- Form-Aktionen verwenden getrennte Kontexte: `profile_save`, `email_change_cancel`, `notifications_save`, `notifications_read`, `privacy_action`, `messages_action`, `media_action`, `favorites_action`, `security_password`, `security_mfa`, `security_passkey`, `security_sessions`, `security_sso`, `subscription_trial` (seit 4.6.2) und `subscription_cancel`. Logout nutzt ein eigenes `logout`-Token.
- Das aktuelle Passwort verlangen `totp_start`, `totp_disable`, `backup_generate`, `passkey_register`, `passkey_delete`, `sessions_revoke_all`, `sso_link`, `sso_unlink` und der Löschantrag `privacy_delete_request`. Seit 4.1.0 ersetzt eine höchstens 10 Minuten alte Microsoft-Anmeldung das Passwort bei `totp_start` und `passkey_register` (SSO-Konten ohne bekanntes Passwort). `totp_confirm` ist an die Einrichtung derselben Sitzung gebunden.
- Profileingaben werden seit 4.0.0 geprüft: `birth_date` als echtes Kalenderdatum, nicht in der Zukunft; `phone` (Ziffern, Leerzeichen, `+()/-.`, max. 40 Zeichen); `company`, `position`, `location` max. 120 Zeichen; `notification_frequency` nur `immediate|daily|weekly`; unbekannte Schlüssel der Benachrichtigungs-Einstellungen werden verworfen; Passkey-Bezeichnungen max. 100 Zeichen.
- Sicherheitsaktionen sind aufgelistet (`password_change`, `totp_start`, `totp_confirm`, `totp_disable`, `backup_generate`, `passkey_register`, `passkey_delete`, `sessions_revoke_all`, `sso_link`, `sso_unlink`) und wählen den passenden CSRF-Kontext. `sso_unlink` wird abgelehnt, solange die lokale Anmeldung des Kontos eingeschränkt ist; dann trennt nur die Administration.
- Seit 4.0.0 gilt eine unter `/member/profile` eingegebene neue E-Mail-Adresse (aktuelles Passwort erforderlich) erst, wenn der Link an diese Adresse geöffnet und auf der Seite die Schaltfläche **E-Mail-Adresse bestätigen** gedrückt wird (`/cms-confirm-email-change`, 48 Stunden, einmal verwendbar). Das bloße Öffnen des Links ändert nichts. Mailfilter, die Links vorab abrufen, können so keine Adresse bestätigen. Die bisherige Adresse erhält einen Hinweis und bleibt bis dahin aktiv. Gehört die Adresse bereits einem anderen Konto, sieht das Mitglied dieselbe Antwort, und der Inhaber der Adresse erhält stattdessen einen Hinweis.
- `sessions_revoke_all` („Überall sonst abmelden“, aktuelles Passwort erforderlich) beendet alle anderen Sitzungen und macht ausgestellte API-Tokens ungültig; die aktuelle Sitzung bleibt angemeldet.
- TOTP-Secrets liegen seit 4.0.0 verschlüsselt in der Datenbank (`CryptoService`).
- Medienpfade bleiben unter `member/user-{id}`; Traversal, fremde Roots und unbegrenzte Verschiebeziele werden abgewiesen. Uploads verwenden `/api/upload`, Member-Token, Größenlimits und konfigurierte Typ-Allowlist. Seit 4.2.6 gilt ein Speicherkontingent je Mitglied (`CMS_MEMBER_UPLOAD_QUOTA_MB`, Standard 200 MB).
- Profilfelder mit Editor nutzen `/api/media`. Seit 4.3.1 (`EditorJsMediaPolicy`) dürfen Mitglieder dort nur Bilder hochladen oder per Adresse laden, nur bei `member_uploads_enabled`, mit den Typen und Größen der Mitglieder-Uploads und Ablage unter `editorjs/user-{id}`. Datei-Uploads, Beitragsbilder und die Bildliste sind Administratoren vorbehalten. Seit 4.3.6 zählen diese Bilder zum selben Speicherkontingent wie `/api/upload` (belegt sind `member/user-{id}` und `editorjs/user-{id}` zusammen, bei `fetch_image` mit der Größe der heruntergeladenen Datei). Abrufe fremder Adressen (`fetch_link` für die Link-Vorschau, `fetch_image`) sind je Konto auf 30 in 10 Minuten begrenzt (Administratoren 120); darüber antwortet `/api/media` mit HTTP 429. Gezählt wird in `login_attempts` (Aktion `editorjs_remote_fetch`, Kennung `user:<id>`), unabhängig von der IP.
- Profil-URLs, dynamische Feldtypen, Dashboard-Links, Farben, Labels und Widgettexte werden vor Speicherung oder Ausgabe bereinigt; Templates escapen mit `htmlspecialchars`.
- Plugin-Bereiche benötigen Login und können eine Capability verlangen. `null`/`member` erlaubt jedes angemeldete Mitglied, `admin` entspricht `Auth::isAdmin()`, jeder andere Wert muss der Rolle des Benutzers oder einer seiner Rollen-Capabilities entsprechen (`Auth::hasCapability()`). Unbekannte Capability-Namen werden seit 4.0.0 verweigert (vorher freigegeben).
- Die Admin-Konfiguration ist vom Member-Zugriff getrennt: Administratorstatus, Allowlist-Capability, aktiviertes Admin-Seitenmodul und CSRF-Aktion `admin_member_dashboard` sind erforderlich.
- Fehlende Tabellen, optionale Dienste, Callback-Fehler, unbekannte Routen, ungültige Einstellungen und fehlende Theme-Dateien nutzen sichere Fallbacks und ermöglichen keinen Benutzerübergriff.

---

## Ergänzung (Stand 2026-10-02)

### Sicherheitsseite (`/member/security`) im Überblick

- **Passwort ändern:** aktuelles Passwort erforderlich; neue Passwörter müssen die Richtlinie erfüllen (≥ 12 Zeichen, Groß-/Kleinbuchstabe, Ziffer, Sonderzeichen).
- **Zwei-Faktor (TOTP):** `totp_start` verlangt das aktuelle Passwort und zeigt Secret und QR-Code (`otpauth://`-URI), `totp_confirm` aktiviert nur das in dieser Sitzung erzeugte Secret nach gültigem Code und zeigt die Backup-Codes **einmalig** an; `totp_disable` schaltet ab. Ist TOTP bereits aktiv, wird eine Neueinrichtung abgelehnt (erst deaktivieren). `/mfa-setup` verlangt ebenfalls das aktuelle Passwort.
- **Backup-Codes:** Anzahl verbleibender Codes wird angezeigt; `backup_generate` erzeugt einen neuen Satz.
- **Passkeys:** Registrierung über WebAuthn im Browser (`passkey_register`), Entfernen einzelner Schlüssel (`passkey_delete`, mit aktuellem Passwort). Die Registrierungsanfrage gilt 5 Minuten; danach Seite neu laden. Erfolg wird nur gemeldet, wenn der Passkey gespeichert wurde; sonst erscheint „Der Passkey konnte nicht geprüft werden.“ bzw. „Der Passkey konnte nicht gespeichert werden.“ (jeweils „Bitte erneut versuchen.“). Fehler im Browser erscheinen als Meldung im Formular (`role="alert"`). Voraussetzung: HTTPS und korrekte `SITE_URL`.
- **2FA einrichten (seit 4.4.6):** Nach einem falschen Passwort oder Code unter `/mfa-setup` bleibt derselbe QR-Code zehn Minuten gültig. `/mfa-challenge` hat für Backup-Codes ein eigenes Feld („Kein Zugriff auf die App?“).
- **Firmenkonto (seit 4.4.6):** Passwortabfragen verlangen das Passwort des Firmenkontos; das Formular zum Ändern entfällt, außer bei Admins ([AUTH-SETTINGS.md](../admin/users-groups/AUTH-SETTINGS.md)).
- **Passkey als zweiter Faktor:** Ein Passkey mit Gerätesperre (PIN, Fingerabdruck, Gesichtserkennung; User Verification) zählt als zweiter Faktor. Wer ihn hat, bestätigt nach dem Passwort (auch LDAP oder Microsoft ohne MFA-Nachweis) unter `/mfa-challenge` mit dem Passkey oder, falls eingerichtet, mit dem Code der Authenticator-App bzw. einem Backup-Code.
- **Microsoft-Konto:** Verknüpfen (`sso_link`) und Trennen (`sso_unlink`) mit aktuellem Passwort, sofern Entra-ID-SSO eingerichtet ist.
- **Aktive Sitzungen:** Liste der eigenen Sessions (Gerät, IP, letzte Aktivität).
- **Überall sonst abmelden** (`sessions_revoke_all`): beendet nach Eingabe des aktuellen Passworts alle anderen Browser-Sitzungen und macht ausgestellte API-Tokens ungültig; das Passwort bleibt unverändert.
- **Bekannte Geräte** (seit 4.4.3): Liste der wiedererkannten Browser mit erster und letzter Anmeldung; `device_forget` entfernt einen Eintrag. Meldet sich dieser Browser erneut an, gilt er wieder als neu. Das Entfernen beendet keine Sitzung, dafür ist „Überall sonst abmelden“ da.

### E-Mail-Adresse ändern (`/member/profile`)

- Für eine neue Adresse ist das aktuelle Passwort nötig. Sie wird erst übernommen, wenn der Link aus der Bestätigungs-Mail an die neue Adresse geöffnet und dort die Schaltfläche **E-Mail-Adresse bestätigen** gedrückt wird (48 Stunden gültig). Bis dahin bleibt die alte Adresse aktiv und erhält einen Hinweis auf die angeforderte Änderung.
- Das Profil zeigt die ausstehende Adresse; **Änderung verwerfen** (`email_change_cancel`) löscht sie.
- Höchstens 5 Änderungsanfragen je Stunde; Bestätigungslinks höchstens 10-mal je IP in 15 Minuten.
- Seit 4.3.6 gehen an dieselbe Zieladresse höchstens 3 Mails je Stunde (Bestätigungslink oder Hinweis „Adresse schon vergeben“), gezählt über alle Konten (`EmailChangeService::ADDRESS_LIMIT`, `ADDRESS_WINDOW`). Darüber speichert das Profil die Änderung ohne neue Mail und meldet, dass in der letzten Stunde bereits ein Link an die Adresse ging; war es dieselbe ausstehende Adresse, gilt der zuletzt erhaltene Link weiter. Vorher ließ sich eine fremde Adresse über mehrere Konten mit Bestätigungsmails fluten. Beide Grenzen gelten auch bei gleichzeitigen Anfragen.
- Nach der Bestätigung gilt die Adresse als bestätigt, und Gastbestellungen mit dieser Adresse werden dem Konto zugeordnet.

### Token beim Datei-Upload

Die Upload-Maske unter `/member/media` übergibt ein Token der Aktion `media_action`, das `POST /api/upload` prüft (seit 3.4.12). Jede Antwort enthält ein neues Token für Folge-Uploads. Große Dateien kommen seit 4.4.1 in Teilstücken; Ordner, Größe, Typ und Kontingent gelten beim Start und beim Abschluss ([Ablauf](../workflow/MEDIA-UPLOAD-WORKFLOW.md#upload-in-teilstücken)).
