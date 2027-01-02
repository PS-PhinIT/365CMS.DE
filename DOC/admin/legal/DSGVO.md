# 365CMS Projektdokumentation | Admin: DSGVO-Anfragen (Auskunft & Löschung)

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Route:** `/admin/data-requests` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_data_requests` | **Core-Modul:** `legal`

## English (summary)

`/admin/data-requests` (`CMS/admin/data-requests.php`, view `CMS/admin/views/legal/data-requests.php`) combines two request types stored in `cms_privacy_requests`:

- **Access/export (Art. 15 GDPR)**: type `export`, module `PrivacyRequestsModule`; actions `process`, `complete`, `reject`, `escalate`, `delete`.
- **Erasure (Art. 17 GDPR)**: type `deletion`, module `DeletionRequestsModule`; actions `process`, `execute`, `reject`, `escalate`, `delete`. See [DELETION-REQUESTS.md](DELETION-REQUESTS.md).

Both use a 30-day deadline with a warning 7 days before it expires. Members can download their own data immediately at `/member/privacy` and file an erasure request there. The Community participates through `dsgvo_export_data`, `dsgvo_delete_data`, `cms_member_export_data`, and `cms_user_deleted`, even while its module switch is off.

## Deutsch

### Herkunft der Anfragen

| Weg | Ergebnis |
|---|---|
| Mitglied → `/member/privacy` → „Daten exportieren“ (`privacy_export`) | Sofortiger JSON-Download (`member-export-<id>.json`) über `MemberService::exportUserData()`: keine Admin-Bearbeitung nötig. Enthält Konto, Profilfelder und Einstellungen, über `UserDataExporter` Kommentare, Favoriten, Benachrichtigungen, Nachrichten, Bestellungen, Abos, Feed-Abos, Gruppen, SSO-Verknüpfungen, Passkeys (Name, Zeitpunkte), Sitzungen (IP, Browser, Zeitpunkte), Arbeitsfassungen (seit 4.5.0: Typ und Nummer des Inhalts, Sprache, Status und Zeitpunkte, ohne den Text), angelegte oder geänderte Downloads und ihre Versionen (seit 4.5.0), hinzugefügte Screenshots, eigene Verbindungen zu GitHub und gestartete Abgleiche (seit 4.5.3), Notizen, Aufgaben, Erwähnungen, Freigabe-Entscheidungen und Release-Pakete (seit 4.5.1, von fremden Notizen nur die Angaben, nicht der Text) und KI-Nutzung (Kontingent-Zähler je Zeitraum), dazu die Bereiche, die sich über `cms_member_export_data` anmelden (Rechnungen, Newsletter, Formulare, Community) |
| Mitglied → `/member/privacy` → „Konto löschen“ (`privacy_delete_request`) | Datensatz in `cms_privacy_requests` (`type = deletion`, `execute_after = jetzt + 30 Tage`) |
| Anfrage per E-Mail, Post oder Telefon | *Anfrage erfassen* (seit 4.4.4): Art, E-Mail-Adresse, Name und Eingangsdatum. Die Frist zählt ab dem Eingang. Gehört die Adresse zu einem Konto, wird der Antrag damit verknüpft |

### Oberfläche

- Zwei Bereiche (Scope `privacy` und `deletion`) mit Kennzahlen: offen, in Bearbeitung, abgeschlossen, abgelehnt, **überfällig** bzw. **bald fällig** (7 Tage vor Ablauf der 30-Tage-Frist).
- Je Anfrage: Name, E-Mail, verknüpfter Benutzer, Eingang, Frist, Status.

### Protokoll „Als Benutzer ansehen“ (seit 4.5.4)

Sehen Administratoren die Website als ein Mitglied an, stehen Zeit, Grund und aufgerufene Seiten in der Selbstauskunft des Mitglieds. Was in die Datenschutzerklärung gehört, beschreibt [VIEW-AS.md](../users-groups/VIEW-AS.md#datenschutz).

### Status

`pending` → `processing` → `completed` oder `rejected`; gelöschte Einträge werden als `deleted` protokolliert.

### Aktionen: Auskunft (`scope=privacy`)

| Aktion | Wirkung |
|---|---|
| `create` | Anfrage erfassen (`request_type` `export` oder `deletion`) |
| `process` | Status `processing`, Zeitpunkt `processed_at` |
| `complete` | Status `completed`; schreibt die Kern-Datei mit den Kontodaten (`AccountPrivacyExport`, siehe unten) und löst den Hook `dsgvo_export_data` (`$userId`, `$email`) aus, über den Funktionsbereiche und Plugins ihre eigenen Dateien beisteuern |
| `reject` | Status `rejected` mit Begründung (`reject_reason`) |
| `escalate` | Eskalations-E-Mail an die Admin-Adresse über die Mail-Queue |
| `delete` | Anfrage entfernen |

### Export-Datei mit den Kontodaten

Beim Abschließen einer Auskunft legt `AccountPrivacyExport` eine JSON-Datei `account-<Datum>-<Zeit>-<Kennung>.json` im privaten Speicher (`privacy/account-exports/`) ab. Sie enthält dieselben Kerndaten wie die Selbstauskunft unter `/member/privacy`: Konto, Profilfelder, Datenschutz- und Benachrichtigungs-Einstellungen sowie die Abschnitte aus `UserDataExporter` (Kommentare, Favoriten, Benachrichtigungen, Nachrichten, Bestellungen, Abos, Feed-Abos, Gruppen, SSO-Verknüpfungen, Passkeys, Sitzungen, KI-Nutzung, seit 4.4.6 Audit- und Sicherheitsprotokoll zum Konto, seit 4.6.2 genutzte Testphasen). Passwort-Hashes, Sitzungsinhalte, Passkey-Schlüssel und Anbieter-Kennungen sind nicht enthalten.

- **Ohne Konto** (Anfrage per Post oder E-Mail): Die Datei enthält nur die Abschnitte mit Adressbezug, also Gast-Kommentare und Gast-Bestellungen. Liefert die Adresse nichts, wird keine Datei angelegt; die Erfolgsmeldung nennt dann keinen Dateinamen.
- **Download:** Die Liste „Export-Dateien: Kontodaten“ unter der Auskunftstabelle zeigt die letzten 20 Dateien. Der Download prüft den Dateinamen gegen ein festes Muster und sendet die Datei mit `Cache-Control: no-store`.
- **Aufbewahrung:** Dateien werden nach 30 Tagen entfernt, seit 4.3.6 vom täglichen Cron (vorher erst beim nächsten Export); dasselbe gilt für die Rechnungsexporte (`invoices/privacy-exports/`). Jeder Export wird im Audit-Log als `legal.privacy.account_export` vermerkt.
- **Löschung (seit 4.3.6):** Wird das Konto endgültig gelöscht oder ein Löschantrag ausgeführt (`dsgvo_delete_data`), löscht `PrivacyExportFiles` sofort alle Exportdateien der Person aus Konto, Rechnungen, Formularen, Newsletter und Community; zugeordnet über `subject.user_id` bzw. `subject.email` der Datei. Audit-Eintrag `legal.privacy.exports_deleted`.
- Funktionsbereiche wie Community, Formulare, Newsletter und Rechnungen legen weiterhin eigene Dateien über `dsgvo_export_data` an (siehe unten).

### Aktionen: Löschung (`scope=deletion`)

Siehe [DELETION-REQUESTS.md](DELETION-REQUESTS.md).

### Community-Daten

- **Auskunft:** `CommunityPrivacy::collect()` liefert Themen, Beiträge, Revisionen (frühere Fassungen der **eigenen** Beiträge, auch wenn die Moderation sie bearbeitet hat), eigene Bearbeitungen fremder Beiträge (`edits_on_other_posts`: nur Beitrag, Grund und Zeitpunkt, kein fremder Text), Anhänge-Metadaten, Entwürfe, Reaktionen, Abos, Lesestatus, Stimmen, Ignorierliste, Abzeichen, Meldungen, Verwarnungen, Sperren, Moderationsaktionen und Community-Profil. Je Bereich werden höchstens 20 000 Zeilen exportiert (`MAX_ROWS`); die Selbstauskunft begrenzt je Bereich auf 500 und kennzeichnet Kürzungen. Der `ip_hash` selbst wird nicht ausgegeben, nur die Zahl der Beiträge mit gespeicherter Kennung.
- Admin-Auskunftsdateien liegen privat unter `community/privacy-exports/`, lassen sich in *Community-Verwaltung → Einstellungen* verwalten und werden nach 30 Tagen entfernt.
- **`erase_mode = anonymize` (Standard):** Kontobezüge werden auf `NULL` gesetzt, Inhalte bleiben unter „Gelöschtes Mitglied“. IP-Kennung, Abos, Lesestatus, Entwürfe, Reaktionen, Stimmen, Ignorierbeziehungen, Abzeichen, Warnungen/Sperren des Kontos, Statistik und Profileinstellungen werden entfernt bzw. anonymisiert.
- **`erase_mode = delete`:** zusätzlich werden Text/HTML-Cache eigener Beiträge geleert, `deleted_at` gesetzt, frühere Fassungen gelöscht, Anhänge vom Beitrag gelöst, deren Dateien von der 24-Stunden-Waisenregel entfernt und die Beiträge aus der Community-Suche genommen. Themen-Titel sowie Zitate in fremden Beiträgen bleiben unverändert.
- Die generierte Datenschutzerklärung der Website nennt diese Verarbeitung in **„8a. Forum (Community)“** und übernimmt die wirksamen Fristen, Gast-Sichtbarkeit, Captcha, Benachrichtigungen und den Löschmodus aus den Community-Einstellungen. Der Text ist eine prüfpflichtige Vorlage, keine Rechtsberatung.

Seit 4.4.5 nennt die Auskunft unter `uploads` auch die eigenen hochgeladenen Dateien mit Pfad, Größe und Datum (`MediaService::memberUploads()`).

### Tabelle `cms_privacy_requests`

`id`, `type` (`export`/`deletion`), `user_id`, `email`, `name`, `status`, `reject_reason`, `processed_at`, `completed_at`, `execute_after`, Zeitstempel. Die Tabelle wird bei Bedarf von den Modulen bzw. `MemberService` angelegt.

### Für Plugin-Entwickler

```php
\CMS\Hooks::addAction('dsgvo_export_data', static function (int $userId, string $email): void {
    // eigene personenbezogene Daten des Benutzers zusammenstellen und bereitstellen
});
```

### Verwandte Dokumente

[DELETION-REQUESTS.md](DELETION-REQUESTS.md) · [README.md](README.md) · [../../member/MEMBER-SECURITY.md](../../member/MEMBER-SECURITY.md)
