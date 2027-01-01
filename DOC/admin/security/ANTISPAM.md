# 365CMS Projektdokumentation | Admin: Anti-Spam

> **Stand:** 2027-01-01 | **Version:** 4.5.2 | **Status:** Stable
> **Route:** `/admin/antispam` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_antispam` | **Core-Modul:** `security`

## English (summary)

Central spam protection for comments, contact forms and plugin forms. Admin page: `CMS/admin/antispam.php` → `CMS/admin/modules/security/AntispamModule.php` → `CMS/admin/views/security/antispam.php`. Runtime check: `CMS\Services\AntispamService::evaluate()`. Settings: `antispam_enabled`, `antispam_honeypot`, `antispam_min_time`, `antispam_max_links`, `antispam_block_empty_ua`. Enabled by default when nothing is stored (since 4.2.12). Blacklist table `cms_spam_blacklist` (types `word`, `email`, `ip`, `domain`; a domain also matches linked hosts and subdomains). Comments additionally require a signed start time and are rejected while the sender's address or IP has a comment marked as spam. Actions: `save_settings`, `add_blacklist`, `delete_blacklist`. In 4.2.0, the local `CaptchaService` adds self-hosted proof-of-work, GD image and math challenges to high-protection forms, registration and community composition.

## Deutsch

### Prüfreihenfolge (`AntispamService::evaluate()`)

Nur wenn `antispam_enabled = 1` (ab Werk, siehe Standardwerte):

| # | Prüfung | Einstellung | Meldung an den Besucher |
|---|---|---|---|
| 1 | Honeypot-Feld ausgefüllt | `antispam_honeypot` | „Spam erkannt.“ |
| 2 | Startzeit fehlt, obwohl der Aufrufer sie verlangt (`require_started_at`, z. B. Kommentare) | `antispam_min_time` (0–60 s, 0 = aus) | „Das Formular ist abgelaufen …“ |
| 3 | Formular schneller abgeschickt als erlaubt | `antispam_min_time` | „Bitte warten Sie einen Moment …“ |
| 4 | Leerer User-Agent | `antispam_block_empty_ua` | „Die Anfrage wurde aus Sicherheitsgründen blockiert.“ |
| 5 | Zu viele Links im Inhalt: `http(s)://`, `href="//…"` und Adressen ab `www.` ohne Schema; entfällt mit `skip_link_limit` (Community, eigene Linkgrenze) | `antispam_max_links` (0–50, 0 = aus) | „Zu viele Links in der Anfrage.“ |
| 6 | Treffer in der Blacklist (E-Mail, IP, Domain, Wort in Name/Inhalt) | Blacklist | „Die Anfrage wurde aus Sicherheitsgründen blockiert.“ |
| 7 | Nur Kommentare: Absenderadresse (180 Tage) oder IP (14 Tage) hat einen Kommentar, den die Moderation als Spam markiert hat | – | „Die Anfrage wurde aus Sicherheitsgründen blockiert.“ |

Jede Ablehnung wird mit Grund (`honeypot`, `missing_timestamp`, `minimum_time`, `empty_user_agent`, `max_links`, `blacklist`, `known_spammer`) protokolliert und ist im Sicherheits-Log sichtbar.

**Standardwerte**, solange nichts gespeichert wurde: AntiSpam an (bis 4.2.11 aus, dann lief jede Einsendung ungeprüft durch), Honeypot an, Mindestzeit 3 s, leerer User-Agent wird blockiert, höchstens 3 Links. Wer AntiSpam ausdrücklich ausgeschaltet und gespeichert hat, behält diese Einstellung. Seit 4.0.0 zeigt das Formular genau diese wirksamen Werte; vorher waren Honeypot und User-Agent-Prüfung im Formular nicht angehakt und wurden beim ersten Speichern ausgeschaltet. Ein gespeicherter Wert `0` bei Mindestzeit oder Link-Limit wird als `0` angezeigt und bleibt beim nächsten Speichern erhalten (vorher erschien `3`, und ein erneutes Speichern schaltete die Prüfung wieder ein).

Seit 4.4.6 behält ein geleertes oder unbrauchbares Zahlenfeld den gespeicherten Wert, und IP-Einträge der Blacklist gelten unabhängig von der Schreibweise der Adresse.

Der Prüfpunkt *AntiSpam Runtime aktiv* im [Sicherheits-Audit](SECURITY-AUDIT.md) warnt, solange AntiSpam ausgeschaltet ist, aber Kommentare oder Kontaktformulare aktiv sind.

### Captcha des Core (`CaptchaService`)

Captcha ist eine zusätzliche Schicht, nicht Ersatz für Honeypot, Mindestzeit, Rate-Limits, Wortfilter oder Freigaben. Alle drei Verfahren sind lokal; es gibt keine Anfrage an einen Drittanbieter und damit keine Captcha-Einwilligung:

| Verfahren | Umsetzung | Rückfall |
|---|---|---|
| `pow` | Proof-of-Work nach dem ALTCHA-Prinzip: Der Server erzeugt Salz und eine Zahl, veröffentlicht nur `SHA-256(salz + n)`, und das Browsermodul sucht `n` mit Web Crypto. Der Server braucht anschließend nur einen Hash. | Eine Rechenaufgabe bleibt ohne JavaScript bzw. Web Crypto sichtbar oder wird nach einem Fehler eingeblendet. |
| `image` | Fünf lokale GD-Zeichen, als PNG-`data:`-URI mit Drehung, Störlinien und Verzerrung. Voraussetzung: `imagecreatetruecolor`, `imagepng` und `imagestring`. | Rechenaufgabe; bei fehlendem GD bereits beim Auswählen. |
| `math` | Addition/Subtraktion ohne JavaScript, Bild oder GD. Das Verfahren ist immer verfügbar. | – |

**Was das Captcha leistet:** Es bremst gezielte Skripte (Rechenzeit beim Proof-of-Work, Texterkennung beim Bild), hält sie aber nicht auf. Gegen einfache Massen-Bots wirkt es zusammen mit Honeypot und Mindestzeit; gegen gezielten Missbrauch helfen Ratenlimits, Freigaben und Sperrlisten.

**Rechenaufgabe als Alternative begrenzt (seit 4.3.6):** Bei `pow` und `image` nimmt die Prüfung die Rechenaufgabe je IP-Adresse (IPv6 je /64) höchstens dreimal in der Stunde an (`MathChallenge::ALTERNATIVE_LIMIT`, `ALTERNATIVE_WINDOW`, Aktion `captcha_math` in `cms_login_attempts`). Darüber gilt nur noch das eigentliche Verfahren: ein Proof-of-Work bzw. der Bildcode. Menschen ohne JavaScript oder mit Sehbehinderung kommen damit weiter durch, ein Skript kann den Proof-of-Work aber nicht mehr dauerhaft über die Rechenaufgabe umgehen. Das Verfahren `math` selbst hat diese Grenze nicht. Ohne ermittelbare Client-IP (z. B. Konsole) gilt keine Grenze; fällt die Datenbank aus, zählt die Sitzung.

`CaptchaService` kennt nur bekannte, verfügbare und nicht einwilligungspflichtige Anbieter. Ein unbekannter oder nicht verfügbarer Anbieter fällt still auf `math` zurück, **nicht** auf „kein Captcha“. `cms_captcha_providers` kann Anbieter ergänzen oder ersetzen; `math` bleibt immer erhalten. Die Kennung des tatsächlich gewählten Verfahrens steht serverseitig in der Aufgabe, nicht in der Anfrage.

#### Ablage, Ablauf und Kontext

- Offene Aufgaben liegen unter `$_SESSION['cms_captcha']`; maximal acht je Sitzung. Lazy Sessions und bereits aktive Sessions werden unterstützt. Ist weder eine aktive noch eine verzögerte Sitzung vorhanden, rendert der Dienst einen Hinweis und die Prüfung meldet `unavailable`.
- Eine Aufgabe gilt höchstens 7200 Sekunden (zwei Stunden) und ist an ihren Kontext gebunden. `take()` löscht sie beim Prüfen, also auch bei falscher Antwort, fremdem Kontext oder Ablauf. Eine weitere Antwort auf dieselbe Kennung ist nicht möglich.
- Private Daten (Lösung/Code) verbleiben in der Sitzung; nur Salz, Hash, Obergrenze und die öffentliche Rechenaufgabe gehen ins HTML. Alle Ausgabewerte sind maskiert; die lokalen Verfahren brauchen keine zusätzliche CSP-Quelle.
- Ergebnis-Codes sind `ok`, `missing`, `expired`, `context`, `invalid` und `unavailable`.

#### Einbindungen und Helfer

- **Formulare:** nur Antispam-Stufe `high`. `FormSpamGuard::captchaHtml($formKey)` nutzt standardmäßig `pow`, bindet an `forms.<formKey>` und lässt `cms_forms_captcha_provider` je Formular das Verfahren wählen. `verifyCaptcha()` verbraucht die Aufgabe; `FormRenderer` lädt CSS/JS nur für ein solches Formular.
- **Registrierung:** Einstellung `register_captcha` (Standard aus). Die Core- und `cms-default`-Vorlagen geben `cms_captcha_field('register', 'pow')` samt `cms_captcha_asset_tags()` aus; `PublicRouter` prüft mit dem Kontext `register` **vor** dem Anlegen eines Kontos. Aktivierte Prüfung plus eigenes Theme ohne diese Felder macht die Registrierung absichtlich nicht möglich.
- **Community:** `CaptchaGate` gilt nur für `create_topic` und `reply`, nie beim Bearbeiten. Modi `off`, `first_post`, `trust0`, `always`; globale Moderation ist ausgenommen. `captcha_provider` wählt `pow`, `image` oder `math`; `cms_community_captcha_required` darf nur verschärfen. Fehler landen als `captcha_failed` im Sicherheitsprotokoll. Kontext ist `community.compose`.
- **Eigene Theme-/Plugin-Formulare:** `cms_captcha_field($kontext, $verfahren)` rendert das Fragment, `cms_captcha_asset_tags()` liefert CSS und ES-Modul. Der Server muss dieselbe Kontext-Zeichenfolge und `CaptchaService::verify()` verwenden.

```php
<?= cms_captcha_asset_tags() ?>
<form method="post">
    <?= cms_captcha_field('mein-formular', 'pow') ?>
    <!-- ... -->
</form>

<?php
$ok = \CMS\Services\Security\CaptchaService::instance()
    ->verify($_POST, 'mein-formular')
    ->ok;
?>
```

### Kommentare

Das Kommentarformular (`themes/cms-default/blog-single.php`, Ziel `POST /comments/post`) enthält:

| Feld | Zweck |
|---|---|
| `csrf_token` | Gäste: signiertes Token `FormSpamGuard::timestampToken('comment-post|<Beitrags-ID>')` (Ausgabezeit, 24 Stunden gültig, an den Beitrag gebunden); Angemeldete: Sitzungs-Token `comment_<Beitrags-ID>` |
| `comment_started_at` | dasselbe signierte Token als Startzeit für die Mindestzeit. Eine frei gesendete Zahl oder ein fehlendes Feld zählt nicht; bei Gästen dient ersatzweise `csrf_token`. |
| `comment_hp`, `url` | unsichtbare Lockfelder (`aria-hidden`, `tabindex="-1"`, Klasse `visually-hidden`); ausgefüllt = Spam |

Danach prüft `CommentService` das Flood-Limit (5 Kommentare je 15 Minuten und Adresse, IP oder Konto) und die Tabelle oben. Wird ein Kommentar in der Moderation als Spam markiert, nimmt das System von derselben Adresse 180 Tage und von derselben IP 14 Tage keine Kommentare mehr an (Prüfung 7, kürzer für IPs wegen wechselnder und geteilter Adressen). Wird der Kommentar aus „Spam“ herausgenommen, entfällt die Sperre.

Eigene Themes übernehmen diese Felder. Bei Seiten aus dem öffentlichen Cache stammt die Startzeit aus der Ausgabe in den Cache; die Mindestzeit wirkt dann schwächer, Lockfelder, Blacklist und Spam-Gedächtnis bleiben voll wirksam.

Die [Firewall](FIREWALL.md) ist kein Inhaltsfilter: Sie begrenzt Anfragen je IP und Minute und sperrt IPs, Netze, Länder oder User-Agents. Einzelne Spam-Kommentare am Tag liegen weit unter ihrem Limit.

### Blacklist

| Typ | Validierung | Beispiel | Trifft |
|---|---|---|---|
| `word` | Freitext | `casino` | Name und Inhalt |
| `email` | gültige E-Mail | `spam@example.com` | Absenderadresse |
| `ip` | gültige IPv4/IPv6 | `203.0.113.7` | Client-IP |
| `domain` | gültiger Domainname | `spam-domain.tld` | Domain der Absenderadresse und verlinkte Rechner (`https://…`, `www.…`), jeweils samt Subdomains (`shop.spam-domain.tld`) |

Doppelte Einträge (gleicher Typ und Wert) werden erkannt; Tabelle `cms_spam_blacklist` (eindeutiger Schlüssel `type`, `value`). Seit 4.3.6 (Schema v29) gehört die Tabelle zum Kernschema und entsteht bei Neuinstallation und Datenbank-Update, nicht erst beim Öffnen dieser Seite. Fehlt sie (Datenbank-Update ausstehend), prüft der Antispam-Schutz ohne Sperrliste und schreibt dafür keinen Datenbankfehler ins Fehlerprotokoll. Ältere bedarfsweise angelegte Tabellen ohne eindeutigen Schlüssel verlieren beim Update exakte Duplikate.

Seit 4.5.1 löscht `bulk` mehrere ausgewählte Einträge ([Mehrfachauswahl](../BULK-ACTIONS.md)).

### Einbindung in eigene Formulare

```php
$result = \CMS\Services\AntispamService::getInstance()->evaluate([
    'honeypot_value' => $_POST['website'] ?? '',      // verstecktes Feld
    'started_at'     => \CMS\Services\Forms\FormSpamGuard::verifyTimestamp((string) ($_POST['form_ts'] ?? ''), 'mein-formular') ?? 0,
    'require_started_at' => true,                     // fehlende/gefälschte Startzeit = abgewiesen
    'content'        => $_POST['message'] ?? '',
    'email'          => $_POST['email'] ?? '',
    'author_name'    => $_POST['name'] ?? '',
    'ip_address'     => \CMS\Security::getClientIp(),
]);
if ($result['rejected']) {
    // $result['message'] anzeigen, nicht speichern
}
```

Das Formular gibt dazu `FormSpamGuard::timestampToken('mein-formular')` im Feld `form_ts` aus. Eine unsignierte Zahl als Startzeit kann ein Bot beliebig setzen oder weglassen.

Das Sicherheits-Audit ([SECURITY-AUDIT.md](SECURITY-AUDIT.md)) prüft, ob aktive Kontaktformular-Plugins diese Auswertung inklusive Zeitstempel nutzen.

### Verwandte Dokumente

[FIREWALL.md](FIREWALL.md) · [SECURITY-AUDIT.md](SECURITY-AUDIT.md) · [../pages-posts/COMMENTS.md](../pages-posts/COMMENTS.md)

### Tests

Automatische Tests decken Anbieter und Fallback, Browser-Proof-of-Work, Sitzung, Ablauf, Kontext, Ausgabe sowie die Integrationen in Formulare, Registrierung und Community ab.
