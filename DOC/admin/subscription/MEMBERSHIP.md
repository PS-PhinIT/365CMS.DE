# 365CMS Projektdokumentation | Admin: Mitgliedschaft, Zeitangaben und Testphase

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable | **Schema:** v38

## English (summary)

Guide for operators and members to the membership features of 4.6.2: content that opens on day X of a membership and closes after Y days, pausing a subscription, changing its start, trials without payment details, the daily message about newly available content, and what happens to the data of deleted accounts. All of it is off until you enter a value. The check value that prevents a second trial is kept for 12 months after the account is deleted (`membership.person_key`, 0 to 60 months, 0 deletes it at once). Before you offer trials, update your privacy policy from the template under *Recht & Datenschutz → Rechtstexte*. The cron status page shows the last runs; failures raise the alert `membership.run_failed`.

## Deutsch

Ab Werk ist alles aus. Eine Website ohne Zeitangaben, Pausen und Testtage verhält sich wie mit 4.6.1.

### Was Du einrichten kannst

| Ziel | Wo | Beschreibung |
|---|---|---|
| Inhalt erst ab Tag 7 oder nur 30 Tage lang zeigen | Karte „Zugriff“ im Editor | [ACCESS-RULES.md](../pages-posts/ACCESS-RULES.md) |
| Paket kostenlos testen lassen | *Abos → Pakete*, Feld „Testtage“ | [PACKAGES.md](PACKAGES.md#testphase-seit-462) |
| Testphase verlängern oder beenden, Abo pausieren oder fortsetzen | *Abos → Bestellungen* | [ORDERS.md](ORDERS.md#aktionen) |
| Beginn einer Mitgliedschaft ändern | Benutzerkonto | [USERS.md](../users-groups/USERS.md#beginn-der-mitgliedschaft-seit-462) |
| Tage beim Wechsel des Pakets neu zählen | *Abos → Einstellungen* | [CONTENT-ACCESS.md](../../core/CONTENT-ACCESS.md#beginn-und-tage-seit-462) |
| Mitglieder täglich über neu freie Inhalte informieren | *Abos → Einstellungen* | [CONTENT-ACCESS.md](../../core/CONTENT-ACCESS.md#nachricht-über-neu-freie-inhalte-seit-462) |
| Prüfwert gelöschter Konten früher oder später löschen | *Abos → Pakete* | [unten](#daten-und-fristen) |

### Bevor Du Testphasen anbietest

1. Trage die Testtage am Paket ein.
2. Erzeuge die Datenschutzerklärung unter *Recht & Datenschutz → Rechtstexte* neu oder ergänze den Abschnitt „Kostenlose Testphase“ von Hand. Die Vorlage enthält ihn, sobald ein aktives Paket mit Preis Testtage hat. Sie nennt auch die Frist für gelöschte Konten; änderst Du die Frist, ändere auch den Text.
3. Prüfe unter *Website-Zustand → Cron-Job-Status*, ob der Cron läuft. Der Zugang endet auch ohne ihn pünktlich, die Erinnerung braucht ihn.

Der Abschnitt ist eine Vorlage und ersetzt keine Rechtsberatung.

### Daten und Fristen

Zu jeder Testphase speichert `trial_uses` Paket, Beginn und Ende, das Konto und einen Prüfwert der E-Mail-Adresse. Er ist mit dem Schlüssel Deiner Installation berechnet, die Adresse lässt sich daraus nicht ablesen. Trotzdem ist er ein personenbezogenes Merkmal: Er erscheint weder in der Verwaltung noch in Protokollen oder in der Auskunft.

| Vorgang | Was geschieht |
|---|---|
| Auskunft | nennt Paket, Beginn und Ende der Testphase, am Abo auch Beginn der Mitgliedschaft und Pause. Die frühere Testphase eines gelöschten Kontos gehört dazu, wenn das bestätigte Postfach dasselbe ist |
| Konto löschen | Abo gelöscht, Bezug zum Konto aus der Testphase entfernt, wartende Erinnerungen verworfen. Der Prüfwert bleibt bis zum Ende der Frist |
| Frist vorbei | Die Löschregel `membership.person_key` leert den Prüfwert. Ab Werk nach 12 Monaten, gezählt ab dem Löschen des Kontos |

Die Frist stellst Du unter *Abos → Pakete* bei „Testphasen gelöschter Konten merken“ ein, 0 bis 60 Monate. Solange der Prüfwert besteht, bekommt dasselbe Postfach keine zweite Testphase. Bei 0 geht er mit dem Konto; wer sein Konto löscht und neu anlegt, kann dann sofort wieder testen. Beim Speichern von 0 löscht das CMS auch die Prüfwerte schon gelöschter Konten.

Wird der Schlüssel der Installation (`NONCE_KEY`) getauscht, passen alte Prüfwerte nicht mehr. Dann schützt nur noch das Konto vor einer zweiten Testphase.

### Läufe und Alarm

Der Tageslauf schließt abgelaufene Testphasen, verschickt Erinnerungen und die Nachricht über neu freie Inhalte. Sobald es etwas zu tun gab, zeigt *Website-Zustand → Cron-Job-Status* die Karte „Mitgliedschaft“ mit Zeitpunkt und Ergebnis, der Health-Check dieselbe Angabe.

| Anzeige | Bedeutung |
|---|---|
| In Ordnung | letzter Lauf ohne Fehler |
| Mit Fehlern, „2 Fehler“ | So viele Testphasen ließen sich nicht abschließen oder erinnern; der nächste Tageslauf versucht es erneut |
| „Lauf abgebrochen“ | Die Nachricht ging nicht an alle; der nächste stündliche oder tägliche Lauf macht weiter |
| „im Rückstand seit …“ | Die Nachricht wird seit mindestens drei Tagen nicht fertig. Führe den Cron stündlich aus |

Bei Fehlern kommt der Alarm `membership.run_failed:trials` oder `membership.run_failed:contents` ([MONITORING.md](../system-settings/MONITORING.md)). Die Ursache steht unter *Logs & Protokolle*, Kanal `subscriptions` oder `access`.

### Häufige Fragen

| Frage | Antwort |
|---|---|
| Ein Mitglied sieht einen Inhalt noch nicht | Am Benutzerkonto steht der Beginn der Mitgliedschaft. Ab diesem Tag zählen die Tage, Tag 0 ist der Beginn |
| „Kostenlos testen“ fehlt | Das Paket braucht Testtage und einen Preis, das Mitglied eine bestätigte Adresse. Wer schon getestet hat oder ein bezahltes Abo besitzt, sieht das Angebot nicht |
| Jemand testet mit einer zweiten Adresse noch einmal | Das lässt sich nicht verhindern. Der Prüfwert erkennt nur andere Schreibweisen desselben Postfachs |
| Ein Abo lässt sich nicht pausieren | Abos, die Stripe oder Mollie abbucht, und Testphasen lassen sich nicht pausieren |

### Für Mitglieder

Diesen Text kannst Du in Deine Hilfe übernehmen.

> **Deine Inhalte:** Im Mitgliederbereich findest Du unter „Deine Inhalte“, was Du lesen kannst und was als Nächstes frei wird. Der Tag, an dem Deine Mitgliedschaft beginnt, ist Tag 0. Jeder neue Tag beginnt um 0:00 Uhr.
>
> **Kostenlos testen:** Unter „Abonnement“ kannst Du Pakete mit Testphase ausprobieren, ohne Zahlungsdaten anzugeben. Bestätige vorher Deine E-Mail-Adresse. Die Testphase endet von selbst an dem Tag, der an der Schaltfläche steht, und kostet nichts. Kündigst Du früher, behältst Du den Zugang bis zu diesem Tag. Testen kannst Du einmal.
>
> **Pause:** Während einer Pause hast Du keinen Zugang. Danach geht es an dem Tag weiter, an dem Du aufgehört hast, und das Ende verschiebt sich um die Dauer der Pause.
>
> **Nachrichten:** Unter „Benachrichtigungen“ stellst Du ein, ob wir Dich über neu freie Inhalte informieren. In jeder E-Mail steht auch ein Link zum Abbestellen.
>
> **Deine Daten:** Unter „Datenschutz“ lädst Du Deine Daten herunter oder beantragst die Löschung Deines Kontos.

### Verwandte Dokumente

[PACKAGES.md](PACKAGES.md) · [SUBSCRIPTION-SYSTEM.md](SUBSCRIPTION-SYSTEM.md) · [DATA-RETENTION.md](../legal/DATA-RETENTION.md) · [DELETION-REQUESTS.md](../legal/DELETION-REQUESTS.md) · [CONTENT-ACCESS.md](../../core/CONTENT-ACCESS.md)
