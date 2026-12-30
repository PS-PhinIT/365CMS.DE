# 365CMS – Release-Pakete 4.4.3

Stand 30.12.2026, Datenbankschema `v30`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.1. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

Von 4.4.0 oder neuer genügen die Schritte 1 und 2. Schritte 3 und 4 und die Hinweise darunter gelten beim Update von 4.3.x.

1. Backup anlegen und `php cli.php check` als Benutzer des Webservers ausführen.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen (Schema `v30`).
4. *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen.

Vor dem Update beachten:

- Läuft der Cron als root, ihn vor dem Update in die Crontab des Webserver-Benutzers umziehen (`crontab -u www-data -e`). `php cli.php check` meldet einen Lauf als root in der Zeile `cron_user`.
- Sollen Menülinks auf englischen Seiten weiter zu einer anderen Seite führen, im *Menü-Editor* unter *Weitere Sprachen* die gewünschte URL eintragen.
- *Einstellungen → Zeitzone* prüfen: Steht dort eine andere Zone als in `config/app.php`, zeigen Editor und Website ab dem Update die Uhrzeiten dieser Zone. Geplante Beiträge erscheinen zum selben Moment wie zuvor.
- `published_at` und `post_tag_rel.sort_at` werden von `TIMESTAMP` auf `DATETIME` umgestellt. Bei Tabellen über 5.000 Zeilen übernimmt das *Updates → Datenbank*; vorher eine Sicherung anlegen.
- Schema v30: Tabellen `custom_field_groups`, `custom_fields`, `content_types`, `content_entries`, `content_entry_revisions`, `content_translations`, `content_translation_revisions`, `link_targets`, `link_usages`, `content_edit_locks`, `api_clients` und `api_client_usage`, Spalte `custom_fields_json` an Beiträgen, Seiten, ihren Revisionen, Downloads und Einträgen der Wissensdatenbank.
- Untertitel: Sind die Einstellungen der Mediathek schon einmal gespeichert worden, dort den Dateityp `vtt` erlauben.
- Haben englische Seiten eigene Suchtitel nötig, diese nach dem Update unter *Übersetzungen → SEO* eintragen; bisher erschienen dort die deutschen Angaben.

Beim Update von 4.3.10 oder älter gelten zusätzlich die Hinweise zu den übersprungenen Versionen im Changelog.

## Hinzugefügt
- Fehlerschutz für Plugins: Stürzt ein Plugin beim Laden ab, läuft die Seite ohne es weiter. Sperrt es Website oder Adminbereich, pausiert es sich selbst. Es behält seine Einstellungen; *Plugins → Fortsetzen* lädt es wieder. Alarm `plugin.paused`.
- Abgesicherter Modus unter `/cms-emergency`: zwei Stunden ohne Plugins, nur für die eigene Sitzung. Sperrt ein Plugin die Anmeldung, kommt ein Einmal-Link per Mail. Auf der Konsole `plugin:list`, `plugin:pause`, `plugin:resume` und `plugin:emergency-link`, im Notfall `CMS_SAFE_MODE` in `config/app.php`.
- *Sicherheits-Audit → Dateien gegen das Release prüfen*: vergleicht alle Dateien des CMS mit den Prüfsummen im Paket und meldet geänderte, fehlende und fremde ausführbare Dateien. Läuft täglich über den Cron, auf der Konsole mit `files:verify`.
- *Diagnose → Assets*: Stückliste der mitgelieferten Bibliotheken (SBOM) als CycloneDX 1.6, auf der Konsole mit `sbom:export`.
- Mail bei der Anmeldung von einem neuen Gerät, einstellbar für niemanden, alle Rollen außer *Mitglied* oder alle Konten. Der Mitgliederbereich zeigt die bekannten Geräte unter *Sicherheit*.
- KI-Hilfe im Editor eigener Inhaltstypen: Kurztext vorschlagen, Kurztext überarbeiten, aus dem Deutschen ins Englische übersetzen, jeweils mit *Rückgängig*.
- KI-Hilfe für weitere Rollen: Unter *KI-Einstellungen → KI für weitere Rollen* bekommt jede Rolle ein eigenes Tageskontingent. Ohne Kontingent bleibt die KI für sie zu.

## Geändert
- Neue Passwörter werden mit bekannten Datenlecks verglichen und dort gefundene abgelehnt. Das CMS sendet dafür fünf Zeichen eines Prüfwerts an `api.pwnedpasswords.com`, nie das Passwort. Antwortet der Dienst nicht, gilt das Passwort. Abschaltbar in der Passwort-Richtlinie.
- KI-Übersetzung: Ist das Kontingent verbraucht, sagt die Meldung das.

## Sicherheit
- LDAP-Anmeldung: Fehlversuche mit einem Verzeichnisnamen verzögern nicht mehr die Anmeldung eines lokalen Kontos mit demselben Namen.

Alle Änderungen aus 4.4.0 bis 4.4.2 stehen im Changelog.
