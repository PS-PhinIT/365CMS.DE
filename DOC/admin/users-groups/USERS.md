# 365CMS Projektdokumentation | Admin: Benutzer

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Rolle:** `moderator` als Community-Systemrolle | **Status:** Stable
> **Route:** `/admin/users` | **Capability:** `manage_users` | **CSRF-Aktion:** `admin_users`

## English (summary)

User accounts are managed at `/admin/users` (`CMS/admin/users.php` → `CMS/admin/modules/users/UsersModule.php` → `CMS/admin/views/users/list.php`, `edit.php`; persistence in `CMS/core/Services/UserService.php`).

- Views: `list` (filters `role`, `status`, `q`, pagination `page`) and `edit`.
- Actions: `save`, `delete`, `revoke_sessions`, `cancel_email_change`, `bulk` (`activate`, `deactivate`, `revoke_sessions` since 4.5.1, `delete`, `hard_delete`).
- Since 4.0.0, a changed e-mail address takes effect only after the user opens the confirmation link sent to the new address and presses the button on that page (`/cms-confirm-email-change`, valid 48 hours; opening the link alone changes nothing). The old address is notified and stays active until then. The checkbox *Neue Adresse ohne Bestätigung übernehmen* (`email_skip_confirmation`) applies the address immediately; `cancel_email_change` discards a pending change.
- *Überall abmelden* (`revoke_sessions`) signs the user out on all devices and invalidates all issued API tokens without changing the password.
- Statuses: `active`, `inactive`, `banned`, `unverified` (e-mail address not confirmed yet, since 4.0.0; see [AUTH-SETTINGS.md](AUTH-SETTINGS.md#e-mail-verifizierung)).
- Single-item delete and bulk `hard_delete` are permanent; bulk `delete` is a soft delete that sets the account inactive. Use `deactivate` explicitly to keep the account inactive as an account-management action.
- Since 4.5.1, bulk `hard_delete` only runs with `bulk_confirmed=1`. The admin script asks in a dialog and sends the field; without JavaScript the server shows a confirmation page with number, names and e-mail addresses. All checks run again on confirmation.
- The own account can never be deleted or changed by a bulk action. Since 4.0.0, the edit form also refuses to demote, deactivate or ban it.
- New accounts get a display name from first and last name, otherwise the username. Before 4.0.0, creating users failed on MySQL/MariaDB in strict mode.

## Deutsch

### Überblick

| Bestandteil | Datei |
|---|---|
| Einstieg | `CMS/admin/users.php` |
| Modul | `CMS/admin/modules/users/UsersModule.php` |
| Views | `CMS/admin/views/users/list.php`, `edit.php` |
| Service | `CMS/core/Services/UserService.php` |
| Tabellen | `cms_users`, `cms_user_meta`, `cms_user_group_members`, `cms_user_subscriptions` |

### Liste

- **Filter:** Rolle (`?role=`), Status (`?status=active|inactive|banned|unverified`), Suche (`?q=` Benutzername, E-Mail, Name), Seite (`?page=`).
- 25 Benutzer je Seite, Seitenleiste mit Gesamtzahl unter der Tabelle. Seit 4.3.6 ist `?page` auf 1 bis 1.000.000 und danach auf die letzte vorhandene Seite begrenzt; Werte wie `?page=1e20` oder `?page=99999999999999999999` zeigen die letzte Seite statt einer PHP-Warnung („float … not representable as an int“) und einer leeren Liste.
- Spalten: Benutzer, E-Mail, Rolle, Status, Gruppen, letzter Login, Registrierung.
- Die Kopfzeile zählt unbestätigte Konten („N E-Mail unbestätigt“), sobald es welche gibt.
- **Sammelaktionen:**

| `bulk_action` | Wirkung |
|---|---|
| `activate` | Status `active` (schaltet auch unbestätigte Konten ohne Bestätigungslink frei) |
| `deactivate` | Status `inactive` (Login gesperrt, Daten bleiben erhalten) |
| `revoke_sessions` | Seit 4.5.1: alle Sitzungen und API-Tokens beenden, wie *Überall abmelden* beim einzelnen Konto |
| `delete` | Soft-Delete: Status `inactive` (seit 3.4.12; vorher endgültig) |
| `hard_delete` | Benutzer **endgültig** löschen (einzige Löschaktion in der Oberfläche) |

Endgültiges Löschen fragt einmal nach: mit JavaScript in einem Fenster, ohne JavaScript seit 4.5.1 auf einer Zwischenseite mit Anzahl, Namen und
E-Mail-Adressen. Rechte und Schutz gelten beim Bestätigen neu; Filter und Seite bleiben erhalten.

Ist der eigene Account in der Auswahl, lehnt die Sammelaktion ab; die Zwischenseite lässt ihn von vornherein aus. So bleibt auch immer mindestens ein
Administrator übrig. Gibt es ein Konto nicht mehr, führt das zu einer Fehlermeldung; nur endgültiges Löschen macht seit 4.5.1 mit den übrigen weiter und sagt es. Seit 4.0.0 lehnt auch das Bearbeiten-Formular ab, das eigene Konto herabzustufen, zu deaktivieren oder zu sperren.

### Bearbeiten / Anlegen

| Feld | Hinweis |
|---|---|
| Benutzername (`username`) | eindeutig |
| E-Mail (`email`) | eindeutig, validiert; beim Bearbeiten gilt eine neue Adresse seit 4.0.0 erst nach Bestätigung, siehe [E-Mail-Adresse ändern](#e-mail-adresse-ändern) |
| Vorname / Nachname | optional; beim Anlegen bilden sie den Anzeigenamen (`display_name`), ohne Namen wird der Benutzername verwendet (max. 100 Zeichen). Bis 3.5.6 fehlte der Anzeigename, und das Anlegen scheiterte auf MySQL/MariaDB im Strict-Mode mit „Datenbankfehler beim Erstellen“ |
| Passwort (`password`) | beim Anlegen Pflicht; beim Bearbeiten leer lassen = unverändert. Es gilt die Passwortrichtlinie (Standard mind. 12 Zeichen, Groß-/Kleinbuchstaben, Ziffer, Sonderzeichen), siehe [AUTH-SETTINGS.md](AUTH-SETTINGS.md) |
| Rolle (`role`) | `admin`, `editor`, `author`, `member`, seit 4.2.0 die Systemrolle `moderator` (Community-Moderation, kein Zugang zu `/admin`, nie als Registrierungsrolle wählbar, siehe [RBAC.md](RBAC.md#community-rechte-und-rolle-moderator-seit-420)) sowie eigene Rollen aus [RBAC.md](RBAC.md); unbekannte Werte werden zu `member` |
| Status (`status`) | `active`, `inactive`, `banned`, `unverified` („E-Mail unbestätigt“: Anmeldung erst nach Bestätigungslink, siehe [AUTH-SETTINGS.md](AUTH-SETTINGS.md#e-mail-verifizierung)); unbekannte Werte werden beim Anlegen zu `active` und beim Bearbeiten ignoriert |

Die Bearbeitungsansicht zeigt zusätzlich Gruppen, Abo, MFA-/Passkey-Status und letzte Aktivitäten. Die Community-Systemrolle `moderator` ist im Rollen-Auswahldialog zulässig, aber nie als Registrierungsrolle: Sie erhält Mitgliedsrechte plus `community.moderate`, keinen Adminzugang und keine befristungsfreie Sperrgewalt (`community.ban` bleibt bei `admin`). Entra SSO vergibt `moderator` nicht als Standardrolle und schließt bestehende Moderatorenkonten von der automatischen E-Mail-Verknüpfung aus; die Rolle ist nur über eine ausdrückliche Mapping-Regel erreichbar.

### E-Mail-Adresse ändern

Umgesetzt in `CMS/core/Services/EmailChangeService.php`.

- **Mit Bestätigung (Standard):** Eine geänderte Adresse wird nicht sofort übernommen. Der Benutzer erhält an die **neue** Adresse einen Link (`/cms-confirm-email-change?uid=…&token=…`, 48 Stunden gültig, einmal verwendbar) und bestätigt dort mit der Schaltfläche **E-Mail-Adresse bestätigen**, das bloße Öffnen des Links ändert nichts. Die bisherige Adresse erhält einen Hinweis. Bis zur Bestätigung bleibt die alte Adresse aktiv. Die Bearbeitungsansicht zeigt „Ausstehend: …“ mit Ablaufzeit und den Button **Änderung verwerfen** (`action=cancel_email_change`).
- **Neue Adresse ohne Bestätigung übernehmen** (`email_skip_confirmation`): Die Adresse gilt sofort, die bisherige Adresse wird benachrichtigt. Der Bestätigungsstatus (`email_verified_at`) wird zurückgesetzt, Gastbestellungen werden nicht zugeordnet.
- Nach der Bestätigung per Link werden Gastbestellungen mit der neuen Adresse dem Konto zugeordnet.
- Gehört die Adresse bereits einem anderen Konto, meldet der Adminbereich einen Fehler. Ändert sich nur die Groß-/Kleinschreibung, wird die Adresse sofort übernommen.
- Höchstens 5 Änderungsanfragen je Konto und Stunde (gemeinsam mit dem Mitgliederbereich). Scheitert die Anfrage, speichert das Formular auch keine anderen Änderungen.
- Seit 4.3.6 höchstens 3 Mails je Zieladresse und Stunde über alle Konten (`EmailChangeService::ADDRESS_LIMIT`). Darüber wird die Änderung ohne neue Mail gespeichert (Audit `user.email_change_requested` mit `address_limited`); ein zuvor versendeter Link an dieselbe ausstehende Adresse bleibt gültig. *Neue Adresse ohne Bestätigung übernehmen* ist davon nicht betroffen.
- Audit-Einträge `user.email_change_requested`, `user.email_changed`, `user.email_change_cancelled`; Hooks siehe [../../core/HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md).

### Sitzungen & API-Tokens

**Überall abmelden** (`action=revoke_sessions`) meldet den Benutzer auf allen Geräten ab und macht ausgestellte API-Tokens (Access und Refresh) ungültig, ohne das Passwort zu ändern, etwa bei Verdacht auf eine übernommene Sitzung. `Auth::revokeAllSessions()` erhöht dazu die Token-Version (`user_meta` `auth_token_version`) und löscht die Sitzungszeilen; Audit-Eintrag `sessions_revoked`. Ein neues Passwort beendet die anderen Sitzungen weiterhin automatisch.

### Beginn der Mitgliedschaft (seit 4.6.2)

Auf Websites mit Zugriffsregeln zeigt die Bearbeitungsansicht, seit wann eigene Abos, Gruppen und Pakete über Gruppen zählen und welcher Tag heute ist. Danach richten sich Inhalte, die erst ab einem bestimmten Tag frei sind ([CONTENT-ACCESS.md](../../core/CONTENT-ACCESS.md#beginn-und-tage-seit-462)).

Den Beginn eines eigenen Abos kannst Du ändern (`action=change_begin`). Er darf nicht in der Zukunft liegen, bei einem pausierten Abo nicht nach dem Beginn der Pause. Eine Begründung mit mindestens 5 Zeichen ist Pflicht; sie steht mit altem und neuem Tag im Audit-Log (`subscription.begin.changed`). Laufzeit und Preis bleiben. Gruppen und Registrierung lassen sich hier nicht ändern.

### Als Benutzer ansehen (seit 4.5.4)

Ist die Funktion eingeschaltet, steht bei aktiven Mitgliedern *Ansehen* in der Liste und *Als Benutzer ansehen* im Konto. Du siehst die Website dann 15 Minuten lang wie das Mitglied, ohne etwas ändern zu können. Einzelheiten und Datenschutz: [VIEW-AS.md](VIEW-AS.md).

### Löschen

Seit 4.4.6 beendet das endgültige Löschen zuerst die Abos des Kontos bei Stripe und Mollie. Gelingt das nicht, wird trotzdem gelöscht; die Meldung und der Alarm `payment.recurring_open:<abo>` nennen das Abo, das beim Anbieter von Hand zu beenden ist.

Beim endgültigen Löschen werden Benutzer und Metadaten (per `ON DELETE CASCADE`) entfernt; offene DSGVO-Löschanträge des Benutzers werden aufgeräumt. Seit 4.3.6 löst das endgültige Löschen vorher den Hook `dsgvo_delete_data` aus, wie ein ausgeführter Löschantrag: Formulareingänge, Newsletter-Abonnement, Feed-Abo und -Digest, Community-Daten, Datenschutz-Exportdateien und der Sperrvermerk der Rechnungen werden damit behandelt. Daten ohne Kontobezug (etwa Formulareingänge als Gast, Newsletter, Digests) werden nur über eine **bestätigte** E-Mail-Adresse zugeordnet (`EmailVerificationService::matchableEmail()`); bei unbestätigter Adresse bleiben sie stehen und müssen über einen Löschantrag mit ausdrücklicher Bestätigung gelöscht werden. Seit 4.2.17 löscht `UserDataEraser` zusätzlich Sitzungsregister, Passkeys, SSO-Verknüpfungen, Passwort-Verlauf, Abos samt Nutzung, Gruppenzuordnung und KI-Nutzung, seit 4.3.6 auch kontobezogene Theme-Anpassungen, offene Passwort-Links und Anmeldeversuche des Kontos (über Adresse, Benutzername und die kontobezogenen Sperrschlüssel) sowie die Upload-Ordner `uploads/member/user-<id>/` und `uploads/editorjs/user-<id>/` samt Medienzeilen (unumkehrbar; Beiträge zeigen statt solcher Bilder „Bild entfernt“). Seitenaufrufe, Core Web Vitals und Funktionsnutzung bleiben ohne Kontobezug. Bestellungen, Rechnungen und Protokolle bleiben erhalten. Allgemeine Seiten und Beiträge bleiben erhalten. Kommentare behalten ihren Text, verlieren aber Name, E-Mail, IP und Kontobezug und erscheinen unter „Gelöschtes Konto“. Community-Daten werden durch `CommunityPrivacy` zusätzlich über den Hook `cms_user_deleted` behandelt: Standard ist Anonymisieren, alternativ können eigene Beitragsinhalte nach `erase_mode = delete` entleert und aus der Community-Suche entfernt werden. Für DSGVO-konforme Löschungen mit Nachweis den Weg über [../legal/DELETION-REQUESTS.md](../legal/DELETION-REQUESTS.md) nutzen.

Alle Änderungen werden im Audit-Log protokolliert (`user_deleted`, `user_deactivated` u. a.).

### Hinweis zum Admin-Zugang

Der Adminbereich (`/admin/*`) ist ausschließlich für Benutzer mit der Rolle **`admin`** zugänglich (`AdminRouter` prüft `Auth::isAdmin()`). Andere Rollen werden mit einer Weiterleitung direkt auf die Startseite des Mitgliederbereichs geführt (`/member/dashboard` bzw. `/member/profile`). Details: [RBAC.md](RBAC.md).

### Konsole (seit 4.3.0)

Für den Notfall, etwa wenn kein Admin-Konto mehr erreichbar ist, gibt es auf dem Server:

- `php CMS/cli.php user:create --username=<name> --email=<adresse> --role=admin --password-stdin` legt ein aktives
  Konto an; die Passwort-Richtlinie gilt wie hier.
- `user:reset-password --user=<id|name|mail>` mit `--password-stdin` (neues Passwort) oder `--send-link` (Link wie
  *Passwort vergessen*). Ist ein rein numerischer Benutzername zugleich die ID eines anderen Kontos, lehnt die Konsole
  `--user=<zahl>` als mehrdeutig ab (seit 4.3.2); dann die E-Mail-Adresse angeben.
- `user:unlock` hebt eine Anmeldesperre auf (seit 4.3.2 auch die Sperre der Anmeldung mit Firmenkonto;
  `--ip=<adresse>` gibt zusätzlich die Sperre je IP für diese Adresse frei; seit 4.3.3 `--ldap=<anmeldename|DN>` statt
  `--user` für Verzeichniskonten ohne lokales Konto),
  `user:mfa-reset --yes` setzt die Zwei-Faktor-Anmeldung zurück, entfernt seit 4.3.3 auch alle Passkeys des Kontos
  (`--keep-passkeys` behält sie) und benachrichtigt das Konto per Mail; `--end-sessions` beendet alle Sitzungen und
  API-Tokens.

Passwörter kommen nur über STDIN, nie als Argument. Jeder Lauf steht im Audit-Log (`cli.user:*` mit `target_user_id`).
Einzelheiten in [../../core/CLI.md](../../core/CLI.md#konten).

### Verwandte Dokumente

[GROUPS.md](GROUPS.md) · [RBAC.md](RBAC.md) · [AUTH-SETTINGS.md](AUTH-SETTINGS.md) · [../../member/MEMBER-SECURITY.md](../../member/MEMBER-SECURITY.md)
