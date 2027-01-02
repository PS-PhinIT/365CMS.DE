# 365CMS Projektdokumentation | Admin: Löschanträge (Art. 17 DSGVO)

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Route:** `/admin/data-requests` (Bereich „Löschung“; `/admin/deletion-requests` leitet um) | **Capability:** `manage_settings` | **Core-Modul:** `legal`

## English (summary)

Erasure requests (`type = deletion` in `cms_privacy_requests`) are handled by `CMS/admin/modules/legal/DeletionRequestsModule.php`. A member request sets `execute_after` to 30 days in the future (cool-down). `execute` refuses to run before that date; afterwards it permanently deletes the user via `UserService::deleteUser($id, true)` and marks the request `completed`. Comments of the account and guest comments with the verified address keep their text but lose name, e-mail, IP and account link (shown as „Gelöschtes Konto“). Other actions: `process`, `reject` (with reason), `escalate` (mail to admin), `delete`.

## Deutsch

### Ablauf

1. **Antrag:** Mitglied klickt unter `/member/privacy` auf „Konto löschen“ → `MemberService::requestAccountDeletion()` setzt den Benutzerstatus auf `pending_deletion` und legt den Antrag mit `execute_after = +30 Tage` an.
2. **Prüfung (`process`):** Administrator übernimmt den Antrag (Status `processing`).
3. **Frist:** Bis `execute_after` kann der Antrag noch abgelehnt oder geklärt werden. Die Übersicht warnt 7 Tage vor Fristablauf und markiert überfällige Anträge.
4. **Ausführung (`execute`):** Erst nach Ablauf der Frist möglich („Die Löschfrist ist noch nicht abgelaufen. Früheste Ausführung ab …“). Dann:
   - ein Antrag für das eigene Konto wird abgelehnt, bevor etwas gekündigt oder gelöscht ist (seit 4.4.6),
   - Abos des Kontos bei Stripe und Mollie werden beendet (seit 4.4.6). Gelingt das nicht, läuft die Löschung weiter; Meldung und Alarm `payment.recurring_open:<abo>` nennen das Abo, das beim Anbieter von Hand zu beenden ist,
   - danach wird der Hook `dsgvo_delete_data` (`$userId`, `$email`) ausgelöst, damit Plugins ihre Daten entfernen,
   - Kommentare werden anonymisiert: die des Kontos und Gast-Kommentare mit der geprüften Adresse,
   - Benutzerkonto wird endgültig gelöscht (`UserService::deleteUser(..., true)`), Metadaten per Fremdschlüssel, die übrigen Tabellen mit Kontobezug über `UserDataEraser`,
   - Antrag erhält Status `completed` und `completed_at` und bleibt als Nachweis stehen; Name, E-Mail und Kontobezug werden entfernt (seit 4.4.4),
   - Aktion wird im Audit-Log protokolliert.
5. **Ablehnung (`reject`):** mit Begründung, z. B. wenn gesetzliche Aufbewahrungspflichten entgegenstehen.
6. **Eskalation (`escalate`):** E-Mail an die Admin-Adresse (Mail-Queue, Header `X-365CMS-Source: legal-data-request-escalation`).

### Was gelöscht wird: und was nicht

| Daten | Verhalten |
|---|---|
| Benutzerkonto | gelöscht |
| `cms_user_meta` (inkl. MFA-Daten), Nachrichten, Favoriten, Benachrichtigungen | per `ON DELETE CASCADE` mitgelöscht |
| Sitzungsregister, Passkeys, SSO-Verknüpfungen, Passwort-Verlauf, Abos samt Nutzung, Gruppenzuordnung, KI-Nutzung | ohne Fremdschlüssel, werden beim endgültigen Löschen ausdrücklich gelöscht |
| Genutzte Testphase (`cms_trial_uses`, seit 4.6.2) | Konto und Abo werden entfernt. Der Prüfwert der E-Mail-Adresse bleibt ab Werk 12 Monate, damit dasselbe Postfach nicht noch einmal testet, und wird dann geleert; die Frist ist einstellbar ([MEMBERSHIP.md](../subscription/MEMBERSHIP.md#daten-und-fristen)) |
| Kontobezogene Theme-Anpassungen, offene Passwort-Links und Anmeldeversuche des Kontos (über Adresse, Benutzername und kontobezogene Sperrschlüssel, seit 4.3.6) | gelöscht |
| Seitenaufrufe, Core Web Vitals und Funktionsnutzung (seit 4.3.6) | die Zeile bleibt für die Statistik, der Kontobezug (`user_id`) wird entfernt |
| Uploads unter `uploads/member/user-<id>/` und Editor-Bilder unter `uploads/editorjs/user-<id>/` (seit 4.3.6) | Ordner samt Dateien und Medienzeilen gelöscht, unumkehrbar. Beiträge, die solche Bilder einbinden, zeigen an ihrer Stelle „Bild entfernt“ |
| Listenansichten, Protokoll „Als Benutzer ansehen“ und ausgeblendete Funde zur Barrierefreiheit (seit 4.5.4) | Eigene Listenansichten gelöscht, geteilte bleiben ohne Konto. Im Protokoll entfallen beim angesehenen Konto Bezug und Grund, beim Admin Bezug und Name („Gelöschtes Konto“). Ausgeblendete Funde bleiben ausgeblendet. Bricht das Löschen ab, räumt der tägliche Lauf auf |
| Datenschutz-Exportdateien der Person (Konto, Rechnungen, Formulare, Newsletter, Community; seit 4.3.6) | gelöscht, auch vor Ablauf der 30 Tage |
| Beiträge/Seiten des Benutzers | bleiben bestehen (Autor-Zuordnung prüfen, ggf. Anzeigename ändern) |
| Kommentare | Text bleibt, weil Antworten anderer sich darauf beziehen; Name, E-Mail, IP und Kontobezug werden entfernt, der Kommentar erscheint unter „Gelöschtes Konto“. Gast-Kommentare mit der geprüften Adresse ebenso. Soll auch der Text weg, den Kommentar unter `/admin/comments` löschen |
| Bestellungen (`cms_orders`) mit Zahlung oder Rechnung | bleiben wegen handels-/steuerrechtlicher Aufbewahrungspflichten bestehen |
| Bestellungen ohne Zahlung und ohne Rechnung (seit 4.4.6) | gelöscht, auch Bestellungen ohne Konto mit der geprüften Adresse: storniert oder fehlgeschlagen sofort, mit begonnener Online-Zahlung ab 14 Tagen. Offene Käufe auf Rechnung, laufende Online-Zahlungen und ungeklärte Zahlungen bleiben; die Meldung nennt ihre Anzahl, damit Du sie unter `/admin/orders` prüfst |
| Rechnungen (`cms_invoices`) | bleiben mit Sperrvermerk; seit 4.4.6 auch Rechnungen ohne Konto, deren Bestellung die geprüfte Adresse trägt |
| Bestätigte Alarme (seit 4.3.0) | der Alarm bleibt, der Bezug zum bestätigenden Konto wird entfernt |
| Wartende Mails an die Person: Newsletter, Feed-Zusammenfassung, Forenbenachrichtigungen (seit 4.4.6), Erinnerung an das Ende der Testphase und Nachricht über neu freie Inhalte (seit 4.6.2) | aus der Mail-Warteschlange entfernt |
| Logs (Audit, 404, Mail) | werden nach ihren eigenen Aufbewahrungsregeln bereinigt |
| Protokolle als Nachweis (Sicherheitsprotokoll, Audit-Protokoll, Freigabe-Verlauf des Redaktions-Workflows) | bleiben bis zu ihrer Frist unter *Einstellungen → Löschfristen*; sie belegen Sicherheitsereignisse und Entscheidungen und werden nicht je Person gelöscht. Das Audit-Protokoll hat ab Werk keine Frist. Die Auskunft enthält seit 4.4.6 die Einträge zum Konto aus Audit- und Sicherheitsprotokoll (`activity_log`, `security_log`) |

Vor der Ausführung prüfen, ob weitere Daten (Kommentartexte mit Personenbezug, Plugin-Daten, Uploads außerhalb der Mitgliedsordner) manuell entfernt werden müssen.

Seit 4.3.6 löst auch das endgültige Löschen eines Kontos unter *Benutzer* den Hook `dsgvo_delete_data` aus (siehe [../users-groups/USERS.md](../users-groups/USERS.md#löschen)). Der Löschantrag löst ihn einmal mit der geprüften Adresse des Antrags aus und löscht das Konto danach ohne zweiten Aufruf.

### Verwandte Dokumente

[DSGVO.md](DSGVO.md) · [../users-groups/USERS.md](../users-groups/USERS.md) · [../../member/MEMBER-SECURITY.md](../../member/MEMBER-SECURITY.md)
