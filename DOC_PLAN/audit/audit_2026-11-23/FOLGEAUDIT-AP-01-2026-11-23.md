# AP-01 – Anmeldung und Sitzung

**Zwischenstand vom 23.11.2026.** Geprüft wurde der Quellstand `dcd3187a` auf `main`
(`V4.2.0-33-gdcd3187a`, Version 4.2.0, Schema v27), nicht allein das Release-Paket vom Tag `V4.2.0`.
Maßstab: [Audit-Katalog, AP-01](../AUDIT-KATALOG-4.2.0.md#ap-01-anmeldung-und-sitzung).
Der Bericht betrifft nur AP-01; er ist keine Freigabe des Anmeldesystems.

**Ergebnis:** Die zwei belegten Abweichungen (01.3 und 01.4) wurden nach dem Audit behoben und ihre
Regressionstests bestehen. Ein Prüfpunkt ist auf dem API-Pfad statisch erfüllt (01.8); neun bleiben
für die umfassendere Laufzeitprüfung offen. Es wurden keine Benutzerkonten, externen Identitätsanbieter
oder Produktivsysteme verwendet. Alle Fundstellen sind relativ zur Repository-Wurzel.

**Nachtrag 10.12.2026:** Die neun offenen Punkte wurden zur Laufzeit geprüft: eigene MariaDB 10.11, PHP 8.3.6 mit eingebautem Server (8 Worker, damit Anfragen wirklich gleichzeitig laufen), Chromium mit virtuellem Authenticator (CDP `WebAuthn.addVirtualAuthenticator`), eine OIDC-Attrappe für `login.microsoftonline.com` in einem abgeschotteten Netz-Namensraum und ein OpenLDAP 2.6 (`slapd` aus dem Ubuntu-Paket, nur `127.0.0.1`). Synthetische Testkonten, Mails aus der Warteschlange gelesen. Acht Befunde, alle umgesetzt und mit Regression: Rollenwechsel ohne neue Sitzungs-ID (TMP-AP01-1, LOW), IP-Grenze des Passwort-Logins im Wettlauf überschritten (TMP-AP01-2, MEDIUM), Passkey-Anmeldung auf der CMS-Anmeldeseite funktionslos (TMP-AP01-3, LOW), Passkey-Origin nur über die RP-ID geprüft (TMP-AP01-4, LOW), LDAP-Verbindung scheiterte immer (TMP-AP01-5, MEDIUM), LDAP-Abgleich übernimmt privilegierte Konten per E-Mail (TMP-AP01-6, LOW), alter Bestätigungslink übernimmt eine neue, unbestätigte Adresse im Wettlauf (TMP-AP01-7, MEDIUM), Registrierung im Wettlauf mit eigener Fehlermeldung (TMP-AP01-8, LOW). Dazu INFO-1 bis INFO-3. Alle zehn Prüfpunkte stehen jetzt auf „ja“; Grenzen nennt die Matrix.

**Nachtrag 13.12.2026:** Der letzte offene Rest aus TMP-K02a-3 (Rehash-Wettlauf gleichzeitiger Logins) ist auf MariaDB 10.11 belegt: eigene Instanz, Testinstallation mit PHP-Server (6 Worker), Testkonto mit bcrypt-Hash der Kosten 10. Zwei und sechs gleichzeitige Anmeldungen (je eigene Sitzung und eigenes CSRF-Token, gemeinsamer Start): alle Anmeldungen erfolgreich, danach genau ein gültiger Hash mit Kosten 12 (`password_verify` mit dem Passwort wahr), und jede der zwei bzw. sechs Sitzungen öffnet anschließend das Dashboard (200). Der Compare-and-Swap verhindert also, dass ein später schreibender Login die Sitzungen der früheren über den geänderten Passwort-Fingerprint beendet. Kein Befund, keine Codeänderung.

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 01.1 Sitzung | ja, mit Befund (Nachtrag 10.12.2026) | `CMS/index.php:245–249`: HttpOnly, Secure bei erkanntem HTTPS, SameSite=Strict und Strict Mode. `CMS/core/Auth.php:1559–1574`: neue Sitzungs-ID beim Login. `CMS/core/Auth.php:107–137`: absolute Laufzeit und Passwortbindung. **Laufzeit (10.12.2026):** fremd gesetzte Sitzungs-ID wird ersetzt; Login vergibt eine neue ID, die alte ist danach ungültig; Mitgliedssitzung nach 31 Tagen beendet; Abmelden mit Token löscht die Sitzungsdatei; „Überall abmelden“ (mit Passwort) beendet die zweite Sitzung, die eigene bleibt. Beförderung Mitglied → Admin behielt ID und Mitgliedsdauer (TMP-AP01-1); seit der Korrektur neue ID, alte ungültig, eine 9 Stunden alte Sitzung endet. Rückstufung: `/admin` leitet auf `/member`. | Abmelden-überall mit mehr als zwei Geräten und „Angemeldet bleiben“ über einen Rollenwechsel hinweg nicht gemessen (die Rotation setzt das Sitzungscookie neu, die lange Cookie-Laufzeit entfällt dann). |
| 01.2 Anmeldelimits | ja, mit Befund (Nachtrag 10.12.2026) | `CMS/core/Auth.php:420–459` (Eintrag vor der Prüfung, Rücknahme nur ohne Fehlversuch), `:461–515`. **Laufzeit:** 30 gleichzeitige Fehlversuche einer IP führten zu 9 Passwortprüfungen bei Grenze 5 (TMP-AP01-2); nach der Korrektur in zwei Läufen genau 5, die übrigen 25 gesperrt. Erfolgreiche und unbestätigte Anmeldungen hinterlassen keinen Eintrag. Unbekanntes, aktives und unbestätigtes Konto mit falschem Passwort: gleiche Antwort „Ungültige Anmeldedaten.“, Antwortzeiten 233–267 ms für alle drei. Unbestätigtes Konto mit richtigem Passwort erhält den Bestätigungshinweis (gewollt, reservierte Registrierungen antworten gleich). MFA-Grenze getrennt (`mfa_verify`, siehe 01.4). | Kontobezogene Verzögerung im Wettlauf (INFO-1). |
| 01.3 Passwort und Reset | ja (Nachtrag 10.12.2026, 13.12.2026) | Beim erfolgreichen Passwortnachweis aktualisiert `CMS/core/Auth.php` alte Hashes per Compare-and-Swap; Richtlinie und Unicode-Zählung: `CMS/core/Services/Security/PasswordPolicyService.php:243–264,383–386`; Reset: `CMS/core/Services/CmsAuthPageService.php:675–684,787–827`. **Laufzeit:** 6 gleichzeitige Logins eines Kontos mit Hash-Kosten 10: alle angemeldet, danach ein gültiger Hash mit Kosten 12, alle 6 Sitzungen bleiben (Nachtrag 13.12.2026: mit 2 und 6 Logins wiederholt, gleiches Ergebnis; TMP-K02a-3 damit belegt). Login mit altem Passwort während eines Passwortwechsels: abgelehnt, neuer Hash bleibt. Reset-Token: 64 Hex-Zeichen in der Mail, in der Datenbank nur SHA-256, 2 Stunden gültig; zwei gleichzeitige Einlösungen: eine erfolgreich, eine abgelehnt, nur das erste Passwort gilt, Token-Zeile gelöscht, beide alten Sitzungen beendet; Wiederverwendung und abgelaufener Token abgelehnt. | Kein Befund. |
| 01.4 MFA | ja (Nachtrag 10.12.2026) | `CMS/core/Auth/AuthManager.php:499–553` lehnt nicht bestätigten TOTP-Verbrauch ab; Versuchslimit `:318–344`; Backup-Codes `CMS/core/Auth/MFA/BackupCodesManager.php:52–69,81–108`. **Laufzeit:** Einrichtung über die Oberfläche, Geheimnis verschlüsselt (`enc:v2:`), 10 Backup-Codes als bcrypt-Hash. Ausstehende MFA: Mitgliederbereich gesperrt, API-Token 401; danach 200. Falscher Code abgelehnt, derselbe TOTP-Code kein zweites Mal, vorheriger Zeitschritt angenommen, ±90 s abgelehnt; derselbe Code gleichzeitig in zwei Sitzungen: nur eine angemeldet. Backup-Code einmalig (auch klein und mit Bindestrich). 5 Fehlversuche, dann neuer Login nötig. Abschalten nur mit Passwort. SSO (amr) und Passkey (UV) siehe 01.5 und 01.6. | Kein Befund. |
| 01.5 Passkey | ja, mit Befund (Nachtrag 10.12.2026) | RP-ID aus `SITE_URL`: `CMS/core/Auth/Passkey/WebAuthnAdapter.php`; Origin exakt: `:59–85,141,215`; Login-Skript `CMS/views/auth/cms-auth.php:665–666`. **Laufzeit (Chromium, virtueller Authenticator):** Registrierung im Mitgliederbereich funktionierte, die Anmeldung auf `/cms-login` nicht (TMP-AP01-3); nach der Korrektur Anmeldung im Browser, Signaturzähler gespeichert. Mit dem exportierten Schlüssel selbst signierte Antworten: Wiederholung, gleicher oder kleinerer Zähler, fremde RP-ID, `webauthn.create`, ohne UP-Flag, Challenge einer anderen Sitzung und Challenge älter als 300 s abgelehnt; Origin `http://localhost:9999` angenommen (TMP-AP01-4), seit der Korrektur abgelehnt. UV=0 bei aktiver MFA führt zu `/mfa-challenge`, UV=1 meldet an. Löschen: fremder Schlüssel bleibt, ohne oder mit falschem Passwort bleibt, mit Passwort gelöscht. | IP-Grenze der Passkey-Anmeldung zählt erst nach der Prüfung (INFO-1). |
| 01.6 Entra-SSO | ja (Nachtrag 10.12.2026) | `CMS/core/Auth/SSO/OidcFlowState.php`, `EntraSsoService.php`, `EntraIdProvider.php`, `IdentityLinker.php`, `CMS/core/Routing/SsoRouter.php`. **Laufzeit gegen eine OIDC-Attrappe** (HTTPS mit Test-CA unter dem festen Host `login.microsoftonline.com`, nur im Netz-Namensraum der Prüfung): Einstellungen über die Admin-Oberfläche; Anfrage mit `state` und `nonce` (je 43 Zeichen), PKCE S256, Scope `openid profile email`; Token-Abruf mit Geheimnis und Verifier. Nicht verknüpftes Konto abgelehnt (`not_linked`); Verknüpfen nur mit Passwort; Anmeldung danach mit SSO-Merkmalen in der Sitzung. Callback wiederholt, ohne eigenen Start, mit gefälschtem `state` (400) und Code von Sitzung A mit `state` von B (PKCE falsch) abgelehnt. Abgelehnte Tokens: falsche `nonce`, nicht erlaubter `tid`, falscher `iss`, falscher `aud`, abgelaufen, `iat` in der Zukunft, `ver` 1.0, ohne `oid`, `alg` none und HS256, fremder Schlüssel, unbekannte `kid`. Auto-Link nur mit `xms_edov` und nur für Mitglieder; Admin- und Moderatoradresse: `link_conflict`. Lokale MFA: ohne `amr=mfa` Code verlangt, mit `amr=mfa` angemeldet. Sperre der lokalen Anmeldung beendet die lokale Sitzung, die SSO-Sitzung bleibt, neuer Passwort-Login abgewiesen. | Kein Befund. Echter Entra-Tenant nicht verwendet. |
| 01.7 LDAP | ja, mit Befund (Nachtrag 10.12.2026) | Filter-Maskierung `CMS/core/Auth/LDAP/LdapAuthProvider.php`; Transport `:397,416`; Übernahme per E-Mail `:145,450`. **Laufzeit gegen OpenLDAP 2.6:** vor der Korrektur scheiterte jede Verbindung (TMP-AP01-5). Danach: StartTLS und ldaps mit vertrauter CA melden an; nicht vertraute CA, unpassender Hostname und selbst signiertes Zertifikat liefern keinen Benutzer (vor jedem Bind). Falsches Passwort, leeres Passwort, `*`, `lena)(uid=*` und `*)(uid=lena` abgelehnt; der wörtliche Benutzer `a*` nur mit eigenem Passwort; eigener Filter mit `{username}` maskiert. Falsches Dienstkonto-Passwort: Verbindungstest meldet „Invalid credentials“. Abgleich: Eintrag mit der Adresse des Admins übernahm dessen Konto (TMP-AP01-6), seit der Korrektur übersprungen. Ohne TLS-Schalter läuft die Anmeldung unverschlüsselt (ausdrücklich konfigurierbar, dokumentiert). | Active Directory nicht geprüft. LDAP-Anmeldung hat keinen Aufrufer (INFO-2). |
| 01.8 JWT | ja | Der API-Pfad stellt Tokens mit `exp` aus und prüft sie mit festem HS256-Schlüsseltyp (`CMS/core/Services/JwtService.php:33,118–129,149–167`). Bearer und Refresh prüfen das aktive Konto und die Bindung (`CMS/core/Auth.php:892–910,952–959`; `CMS/core/Routing/ApiRouter.php:133–148`). Passwortstand und Widerrufsversion fließen in den mit `hash_equals` verglichenen Fingerprint ein (`CMS/core/Auth.php:255–284,309–317,1042–1067`). | Aussage gilt für die CMS-API, nicht für eigene Token-Verbraucher in Plugins. |
| 01.9 E-Mail | ja, mit Befund (Nachtrag 10.12.2026) | `CMS/core/Services/EmailChangeService.php:87,142,199,244`; Registrierung `CMS/core/Auth.php:787–805`. **Laufzeit:** Link an die neue Adresse (Token 64 Hex), Hinweis an die bisherige mit maskierter neuer Adresse; Adresse bleibt bis zur Bestätigung. GET zeigt nur die Seite, POST übernimmt; falscher Token und Wiederholung abgelehnt; Reset-Links der alten Adresse gelöscht. Belegte Adresse (auch in anderer Schreibweise): gleiche Antwort, die Inhaberin erhält einen Hinweis statt Link. Zwei Konten bestätigen gleichzeitig dieselbe Adresse: genau ein Besitzer. Registrierung und Bestätigung gleichzeitig (6 Läufe): immer genau ein Besitzer, aber in 3 Läufen eine abweichende Registrierungsantwort (TMP-AP01-8). Bestätigung des alten Links gleichzeitig mit einer neuen Anforderung übernahm die neue, unbestätigte Adresse (TMP-AP01-7). | Kein weiterer offener Teil. |
| 01.10 Öffentliche Formulare | ja (Nachtrag 10.12.2026) | Captcha im Kontext `register` (`CMS/core/Routing/PublicRouter.php:628–649`); `redirect` normalisiert (`resolveAllowedRedirectParts()`). **Laufzeit in beiden Pfadmodi** (`/cms-register` mit CMS-Ansicht, `/register` mit Theme-Vorlage): freie, belegte, anders geschriebene und unbestätigte Adresse erhalten dieselbe Weiterleitung und Meldung; nur die freie Adresse erzeugt ein Konto, die Inhaber erhalten einen Hinweis. Antwortzeit über je 12 Messungen: Median 350 ms (frei) und 332 ms (belegt) bei Streuung von rund 280 bis 450 ms, kein verwertbarer Unterschied. Belegter Benutzername meldet „Benutzername bereits vergeben.“ (gewollt, Reservierung gleicht ab). Captcha an: ohne und mit falscher Lösung für freie und belegte Adresse dieselbe Ablehnung, kein Konto. Rücksprung nach Login in beiden Modi: `//evil.test`, `https://evil.test`, `/\evil.test`, Zeilenumbruch und `/../admin` enden bei `/member`; `javascript:alert(1)` und `/%2F%2Fevil.test` werden zu lokalen Pfaden. | Proof-of-Work-Lösung nicht im Browser gelöst (nur Ablehnung geprüft). |

## Abweichungen

### TMP-K02a-1 · Bestehende Passwort-Hashes beim Login aktualisieren (LOW, umgesetzt)

- **Korrektur:** Nach erfolgreicher Passwortprüfung erkennt `Security::passwordNeedsRehash()` Hashes mit veralteten Parametern. `Auth::login()` speichert den neuen Hash nur, wenn Benutzer-ID **und** alter Hash noch stimmen. Bei einem konkurrierenden Update wird der aktuelle Hash erneut geprüft, statt ein zwischenzeitlich geändertes Passwort zu überschreiben. Der aktualisierte Hash wird für die anschließende Sitzungsbindung übernommen.
- **Regression:** `TESTS/password-policy/run.php` deckt einen alten bcrypt-Hash, einen Hash nach aktueller Richtlinie sowie den atomaren Login-Updatepfad ab. **Status:** umgesetzt; Passwort-/MFA-Regressionstests grün. **Konfidenz:** hoch für die Hash-Richtlinie und den geprüften Anwendungspfad; kein Datenbank-Konkurrenztest.

### TMP-K02a-2 · TOTP-Verbrauch bei Speicherfehler ablehnen (LOW, umgesetzt)

- **Korrektur:** `AuthManager::claimTotpCode()` protokolliert bei einer Speicher-Ausnahme nur Konto-ID und Ausnahmeklasse (keinen Code oder Hash) und liefert `false`. Damit wird die MFA-Prüfung nicht abgeschlossen, wenn der atomare Verbrauch nicht bestätigt werden kann.
- **Wirkung und Grenze:** Der Fehlerpfad verweigert jetzt den Login über diesen TOTP-Code; Passwort, TOTP-Validierung und Versuchslimits bleiben erforderlich. Kein Nachweis einer Umgehung der Anmeldung.
- **Abgrenzung:** [SEC-410-15/22](../audits/RELEASEAUDIT-2026-11-15_4.1.0.md#sec-410-1522-low-totp--und-backup-codes) betrifft den atomaren Verbrauch bei funktionierendem Speicher. Der vorhandene Test `TESTS/security/audit-410.php:46–52` prüft die SQL-Struktur, nicht den Rückgabewert im Ausnahmefall.
- **Regression:** `TESTS/mfa-enforcement/run.php` ruft die Methode mit einem Test-Datenspeicher auf, der beim Lesen gezielt eine Ausnahme wirft, und prüft Ablehnung sowie redigierte Protokollierung. **Status:** umgesetzt; MFA-Regressionstest grün. **Konfidenz:** hoch für den Fehlerpfad.

### TMP-AP01-1 · Rollenwechsel ohne neue Sitzungs-ID und ohne Höchstdauer der neuen Rolle (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Auth.php`, `checkSession()`. Die Sitzung merkt sich die Rolle beim Login (`user_role`) und misst die absolute Laufzeit an dieser Rolle (Admin 8 Stunden, Mitglied 30 Tage).
- **Ablauf (gemessen):** Mitglied angemeldet, danach per Admin zur Rolle `admin` befördert. Die Sitzung behielt ihre ID und `user_role=member`; eine 9 Stunden alte Sitzung öffnete `/admin` (200), obwohl Admin-Sitzungen nach 8 Stunden enden.
- **Auswirkung:** Rechte wechseln ohne neue Sitzungs-ID; eine vorher erbeutete ID erhält die neuen Rechte. Für die neue Rolle gilt die längere Laufzeit der alten. Kein Zugang ohne bestehende Sitzung.
- **Korrektur:** `Auth::sessionRoleDecision()` vergleicht Sitzungsrolle und Kontorolle bei jeder Sitzungsprüfung: gleich → weiter; anders und für die neue Rolle zu alt → Sitzung endet; sonst neue Sitzungs-ID (`session_regenerate_id(true)`, alter Registereintrag entfernt, Gerätebindung erneuert) und Rolle in der Sitzung nachgezogen.
- **Regression:** `TESTS/security/login-flow.php`, Block „AP-01 / 01.1“ (Entscheidungstabelle und Einbindung in `checkSession()`). Gegenprobe: ohne Korrektur rot (Methode fehlt, Einbindung fehlt). Laufzeit danach: neue ID, alte ungültig, 9 Stunden alte Sitzung endet mit `session_required`.
- **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP01-2 · IP-Grenze des Passwort-Logins im Wettlauf überschritten (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Auth.php`, `login()` (vorher: prüfen, Passwort vergleichen, erst danach den Fehlversuch eintragen); gleiches Muster in `verifyCurrentPassword()` (Re-Authentifizierung).
- **Ablauf (gemessen):** 30 gleichzeitige Anmeldungen mit falschem Passwort von einer IP bei Grenze 5: 9 Passwortprüfungen, 21 gesperrt. Jede gleichzeitige Anfrage las denselben alten Zählerstand; der Überschuss wächst mit der Zahl der PHP-Worker.
- **Auswirkung:** Mehr Passwortversuche je Sperrfenster als eingestellt (Katalog: Wettlauf mit falschem Ergebnis).
- **Korrektur:** Versuch vor der Prüfung eintragen, gegen Grenze + 1 prüfen, bei Sperre den eigenen Eintrag zurücknehmen; nach der Anmeldung den Eintrag nur behalten, wenn ein Fehlversuch vorlag (`$loginAttemptCounts`), sonst in `finally` zurücknehmen. Dasselbe Verfahren nutzt `AuthManager::verifyMfa()` schon. Re-Authentifizierung (10 Versuche je Konto und IP in 15 Minuten) gleich umgestellt.
- **Regression:** `TESTS/security/login-flow.php`, Block „AP-01 / 01.2“; `TESTS/security/auth.php` (Re-Auth). Gegenprobe: ohne Korrektur rot. Laufzeit danach: zweimal genau 5 Prüfungen, 25 gesperrt; Erfolg und unbestätigtes Konto hinterlassen keinen Eintrag.
- **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP01-3 · Passkey-Anmeldung auf der CMS-Anmeldeseite funktionslos (LOW, umgesetzt)

- **Fundstelle:** `CMS/views/auth/cms-auth.php`, Skript der Passkey-Anmeldung.
- **Ablauf (gemessen):** `WebAuthn::getGetArgs()` liefert `{"publicKey": {…}}`. Das Skript las `challenge` direkt aus der äußeren Hülle, übergab dem Browser damit keine Challenge und zeigte eine Fehlermeldung. Die Registrierung im Mitgliederbereich entpackt die Hülle und funktionierte.
- **Auswirkung:** Anmeldung per Passkey auf der Standard-Anmeldeseite nicht möglich; keine Sicherheitswirkung.
- **Korrektur:** Hülle `publicKey` entpacken (wie `member/passkey.js`), ältere Form ohne Hülle weiter angenommen.
- **Regression:** `TESTS/login-showcase/run.php` (Block LS-08 bis LS-13) erzeugt echte Optionen mit der Bibliothek, führt das Skript aus der gerenderten Seite in Node mit nachgebildetem `navigator.credentials` aus und erwartet eine Challenge von 32 Byte und das Absenden des Formulars. Gegenprobe: ohne Korrektur rot (Challenge leer). Im Browser danach angemeldet.
- **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP01-4 · Passkey-Origin nur über die RP-ID geprüft (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Auth/Passkey/WebAuthnAdapter.php` vor `processCreate()` und `processGet()`.
- **Ablauf (gemessen):** Mit dem Schlüssel des virtuellen Authenticators selbst signierte Anmeldung mit `origin: http://localhost:9999` wurde angenommen. Die Bibliothek vergleicht nur den Host der Origin mit der RP-ID; Subdomains und andere Ports derselben Domain gelten damit als gültig.
- **Auswirkung:** Eine Anwendung auf einer Subdomain oder einem anderen Port derselben Domain könnte Passkey-Antworten für diese Website einholen. Setzt eigene Inhalte auf diesem Ursprung voraus; Härtung.
- **Korrektur:** `expectedOrigin()` bildet Schema, Host und Port aus `SITE_URL` (Standardports entfallen); `isExpectedOrigin()` verlangt genau diese Origin in `clientDataJSON`, bevor die Bibliothek prüft.
- **Regression:** `TESTS/security/login-flow.php`, Block „AP-01 / 01.5“ (Subdomain, anderer Port, anderes Schema, Suffix- und Präfix-Domains, App-Origin, leer, kein JSON; Prüfung vor beiden Bibliotheksaufrufen). Gegenprobe: ohne Korrektur rot. Laufzeit danach: fremde Origin abgelehnt, Anmeldung im Browser weiter möglich.
- **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP01-5 · LDAP-Verbindung scheiterte immer, TLS-Schalter falsch zugeordnet (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Auth/LDAP/LdapAuthProvider.php`, `getConnection()`.
- **Ablauf (gemessen):** Gegen OpenLDAP lieferte jede Anmeldung `null`, der Verbindungstest „Option use_ssl does not exist.“ Die gebündelte LdapRecord-Fassung kennt `use_ssl` nicht mehr; dort bedeutet `use_tls` ldaps:// und `use_starttls` die Aufwertung per StartTLS. Ohne `use_ssl` hätte `LDAP_USE_TLS` (im CMS StartTLS) ldaps:// auf Port 389 ausgelöst.
- **Auswirkung:** LDAP-Verbindungstest und Erstsynchronisierung im Admin-Bereich unbrauchbar (Dienstausfall der Funktion). Kein unverschlüsselter Ersatzweg.
- **Korrektur:** `transportOptions()` übersetzt `LDAP_USE_SSL` in `use_tls` (ldaps://) und `LDAP_USE_TLS` in `use_starttls`, nur wenn ldaps:// nicht gilt. Die Doku nennt die Bedeutung beider Schalter und die Zertifikatsprüfung. Beim Zusammenführen am 10.12.2026 mit TMP-AP20-3 (gleicher Fehler, dort mit Zeitlimit) vereint: `connectionConfig()` nutzt `transportOptions()`.
- **Regression:** `TESTS/security/login-flow.php`, Block „AP-01 / 01.7: LDAP-Verbindung …“ (Zuordnung, Annahme durch `DomainConfiguration` der gebündelten Bibliothek, keine alten Schlüssel in `getConnection()`). Gegenprobe: ohne Korrektur rot. Laufzeit danach siehe Matrix 01.7.
- **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP01-6 · LDAP-Abgleich übernimmt privilegierte Konten über die E-Mail-Adresse (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Auth/LDAP/LdapAuthProvider.php`, `syncLocalUserDetailed()`.
- **Ablauf (gemessen):** Ein Verzeichniseintrag `uid=mallory` mit `mail: admin@example.test` wurde beim Abgleich dem lokalen Admin-Konto zugeordnet: Anzeigename überschrieben, `ldap_dn` gesetzt. `AuthManager::authenticateViaLdap()` meldet nach diesem Abgleich das zugeordnete Konto an.
- **Auswirkung:** Wer im Verzeichnis eine Adresse eines lokalen Admins tragen kann, bestimmt, welches lokale Konto sein Eintrag übernimmt. Heute nur über den Admin-Abgleich erreichbar, weil die LDAP-Anmeldung keinen Aufrufer hat (INFO-2); mit angebundener Anmeldung wäre es eine Rechteausweitung. Entra-SSO verbietet dieselbe automatische Verknüpfung für privilegierte Rollen schon (`IdentityLinker::PRIVILEGED_ROLES`).
- **Korrektur:** Über die E-Mail-Adresse wird ein lokales Konto nur übernommen, wenn es keinem anderen DN zugeordnet ist und keine Rolle aus `IdentityLinker::PRIVILEGED_ROLES` hat (`mayAdoptByEmail()`); sonst „übersprungen“ mit Protokolleintrag im Kanal `ldap`. Zuordnung über den gespeicherten DN unverändert.
- **Regression:** `TESTS/security/login-flow.php`, Block „AP-01 / 01.7: LDAP-Abgleich …“. Gegenprobe: ohne Korrektur rot. Laufzeit danach: Admin-Konto unverändert, Erstsynchronisierung zählt den Eintrag als übersprungen.
- **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP01-7 · Alter Bestätigungslink übernimmt im Wettlauf eine neue, unbestätigte Adresse (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Services/EmailChangeService.php`, `request()` schreibt nacheinander `pending_email` und `pending_email_token`; `confirm()` las erst den Hash, dann die ausstehende Adresse.
- **Ablauf (gemessen):** Konto fordert Adresse X an (Link an X), sendet dann gleichzeitig den Link an X ab und fordert Adresse Y an. Liegt die Bestätigung zwischen den beiden Schreibvorgängen der neuen Anforderung, passt der alte Hash noch, gelesen wird aber schon Y. In 2 von rund 280 Läufen mit verzögertem Start wurde Y übernommen; den Zwischenzustand nachgestellt (Y gespeichert, Hash des Links an X) jedes Mal.
- **Auswirkung:** Eine nie bestätigte Adresse wird Kontoadresse und gilt als bestätigt (`email_verified_at`); `assignGuestOrders()` ordnet danach Gastbestellungen mit dieser Adresse dem Konto zu. Voraussetzung: eigenes Konto, Zugriff auf Postfach X, viele Versuche (5 Anforderungen je Konto und Stunde, 10 Bestätigungen je IP in 15 Minuten).
- **Korrektur:** Der gespeicherte Hash bindet Token und Adresse (`tokenHash()`); `confirm()` und `peek()` lesen die ausstehende Adresse und vergleichen den Hash mit genau dieser Adresse. Ein Link bestätigt damit nur die Adresse, an die er ging. Folge: Links, die vor dem Update verschickt wurden, gelten nicht mehr; die Änderung ist erneut anzufordern.
- **Regression:** `TESTS/security/email-links.php`, Block „AP-01 / 01.9“. Gegenprobe: ohne Korrektur rot. Laufzeit danach: nachgestellter Zwischenzustand abgelehnt, derselbe Link bei ausstehender Adresse X übernimmt X; 40 gleichzeitige Paare ohne Treffer.
- **Status:** umgesetzt. **Konfidenz:** hoch für Ursache und Korrektur; die Trefferquote hängt von Last und Worker-Zahl ab.

### TMP-AP01-8 · Registrierung im Wettlauf um eine Adresse mit eigener Fehlermeldung (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Auth.php`, `register()`: Prüfung auf belegte Adresse, danach Einfügen; der eindeutige Index auf `users.email` lehnt ab, wenn die Adresse dazwischen belegt wird.
- **Ablauf (gemessen):** Registrierung und Bestätigung einer Adressänderung auf dieselbe Adresse gleichzeitig, 6 Läufe: immer genau ein Besitzer, aber dreimal „Registrierung fehlgeschlagen.“ statt der Antwort, die belegte Adressen sonst erhalten.
- **Auswirkung:** Abweichende Antwort nur im Wettlauf; verrät, dass die Adresse gerade vergeben wurde. Kein doppelter Besitzer.
- **Korrektur:** Nach gescheitertem Einfügen Adresse erneut prüfen: belegt → derselbe Weg wie bei belegter Adresse (Reservierung, Hinweis an den Inhaber, gleiche Antwort); Name belegt → „Benutzername bereits vergeben.“
- **Regression:** `TESTS/security/login-flow.php`, Block „AP-01 / 01.9: Registrierung …“, angepasst `TESTS/security/auth.php` (drei Aufrufe von `claimRegistrationSlot()`). Gegenprobe: ohne Korrektur rot. Laufzeit danach: alle 6 Läufe mit derselben Antwort.
- **Status:** umgesetzt. **Konfidenz:** hoch.

### Hinweise (Nachtrag 10.12.2026)

- **INFO-1:** Die kontobezogene Verzögerung (`Auth.php`, Zähler je Benutzername) und die IP-Grenze der Passkey-Anmeldung (`AuthManager.php:151–179`) zählen erst nach der Prüfung. Gleichzeitige Anfragen können sie wie in TMP-AP01-2 überschreiten. Beim Passkey begrenzt die einmalige Challenge je Sitzung den Nutzen, bei der Kontoverzögerung die IP-Grenze. Nicht geändert.
- **INFO-2:** `AuthManager::authenticateViaLdap()` hat keinen Aufrufer; Anmeldeformular und API nutzen LDAP nicht. LDAP wirkt heute nur über Verbindungstest und Erstsynchronisierung im Admin-Bereich, die Doku nennt LDAP aber unter den Anbietern. Anbindung oder Klarstellung ist eine Produktentscheidung.
- **INFO-3:** Der Hinweis an den Inhaber einer belegten Adresse geht an die Schreibweise aus dem Formular (`MARIA@Example.test`), nicht an die gespeicherte. Zustellung gleich, kein Fehlverhalten.


## Testlauf und Übergabe

Lokaler Windows-Checkout, PHP **8.4.28 CLI (NTS, x64)**, Einzelaufruf je Suite aus der
Repository-Wurzel: `php TESTS/<suite>/run.php`. Ergebnisse mit geladenem `mbstring`, OpenSSL
und `pdo_sqlite`. Geänderte PHP-Dateien zusätzlich mit `php -l` geprüft. Kein Gesamtlauf und keine CI-Abnahme.

| Suite | Exit | Beobachtet |
|---|---:|---|
| `password-policy` | 0 | **58 bestanden** (inkl. Rehash-Regression) |
| `mfa-enforcement` | 0 | **184 bestanden** (inkl. TOTP-Fehlerpfad-Regression mit fehlschlagendem Test-Datenspeicher) |
| `login-showcase` | 0 | 153 bestanden (vor den Änderungen) |
| `sso-entra` | 1 | 230 bestanden, 1 fehlgeschlagen: statischer Integrationscheck der Sitzungssperre (01.6). |
| `security` | 255 | Kein vollständiges Ergebnis. Nach mehreren fehlgeschlagenen Prüfungen Abbruch wegen erneuter Deklaration von `emailLinkMethod()` (`TESTS/security/email-links.php:12`). |
| `user-role-hook` | 1 | Unter anderem fehlgeschlagene Quelltextvergleiche; die Mutanten-Gegenprobe scheitert unter Windows beim Öffnen von `/dev/null` (`TESTS/user-role-hook/run.php:1097`). Kein belastbarer Nachweis der Sitzungsrotation aus dieser Suite. |

Nachtrag 10.12.2026: Linux, PHP 8.3.6 CLI, Basis `d0cdffa9`. `security` 1436 bestanden, `sso-entra` 239, `login-showcase` 155, `password-policy` 60, `mfa-enforcement` 184, jeweils ohne Fehlschlag; Gesamtlauf siehe Übergabe des Prüflaufs. Gegenproben: ohne die jeweilige Korrektur schlagen in `security` die Prüfungen zu TMP-AP01-1/2 (10), TMP-AP01-4, TMP-AP01-5, TMP-AP01-6, TMP-AP01-7 und TMP-AP01-8 fehl, in `login-showcase` die Prüfung zu TMP-AP01-3. Laufzeitskripte (HTTP-Client, Attrappen, `slapd`-Konfiguration) lagen nur in der Prüfumgebung und sind nicht Teil des Repositorys.

Nachtrag 13.12.2026: Rehash-Wettlauf (TMP-K02a-3) mit eigener MariaDB 10.11 und PHP-Server: 2 und 6 gleichzeitige Logins, jeweils alle Sitzungen gültig, ein Hash mit Kosten 12. Skript nur in der Prüfumgebung; keine Codeänderung.

**Nächster Schritt:** Die drei nicht grünen Suiten auf demselben Commit in einer Linux-Umgebung mit
LF-Checkout wiederholen. Zusätzlich die Rehash-Konkurrenz mit MariaDB/Testkonten prüfen. Danach zuerst 01.1 und 01.6 gemeinsam prüfen: parallele Sitzungen über Rollenwechsel und
SSO-Richtlinienwechsel hinweg beobachten. Testfehler ohne bestätigten Produktpfad sind nicht als neue
Sicherheitsbefunde gezählt.

## Nachprüfung unter Linux (23.11.2026)

Quellstand `main` nach `8679a05` (PHP 8.3.6 CLI, LF-Checkout, ohne Datenbank), `php TESTS/run-all.php`.

| Suite | Ergebnis auf Linux | Einordnung |
|---|---|---|
| `password-policy`, `mfa-enforcement`, `login-showcase` | grün | wie im Bericht |
| `sso-entra` | **grün** | der rote Textvergleich in 01.6 war ein Zeilenumbruch-Artefakt des Windows-Checkouts, kein Produktfehler |
| `user-role-hook` | **grün** (inklusive Mutanten-Gegenprobe), mit den Korrekturen aus PR #194; auf `main` allein 2 rote Doku-Prüfungen (Signaturzeile von `user_role_changed` in der Hook-Referenz, Pfade nach dem Umbau nach `DOC_PLAN`) | die Windows-Fehler in AP-02 sind Zeilenumbruch- und `/dev/null`-Artefakte, die Verhaltensprüfungen bestanden schon dort |
| `security` | rot, 1 Prüfung: `CMS_ASSETS/suneditor-3.4.3.zip` fehlt | Folge des Umzugs von `CMS_ASSETS/` in ein privates Repository, kein Anmeldeproblem; kein Abbruch durch `emailLinkMethod()` unter Linux |

Gemessen auf `main` plus PR #194: alle übrigen Suiten sind grün (66 Suiten, nur `security` rot). Auf `main` allein sind zusätzlich `functions`, `schema-v27`, `release-4.1.0`, `user-role-hook` und `community-mutants` rot; die Ursachen liegen in der Doku (Umbau nach `DOC_PLAN`), nicht im Anmeldecode.

### TMP-K02a-3 · Rehash beendet fremde Sitzungen schon vor der MFA (LOW, umgesetzt)

- **Befund:** Der Sitzungs- und Token-Fingerprint ist `HMAC(Passwort-Hash [+ Token-Version])` (`CMS/core/Auth.php:309–317`, geprüft in `:129–136` und `:966`). Der Rehash aus TMP-K02a-1 stand in `Auth::login()` **vor** Status-, Sperr- und MFA-Prüfung. Ein Konto mit altem Hash (Kosten unter 12) verlor damit beim ersten Passwortnachweis alle anderen Sitzungen und alle API-Tokens, auch wenn die MFA danach scheiterte.
- **Wer kann auslösen:** Wer das Passwort kennt, aber keinen zweiten Faktor hat, kann den Rehash einmalig auslösen und so die Sitzungen des Inhabers beenden. Es entsteht kein Zugriff auf das Konto; Wirkung: einmaliger Abmeldeeffekt je Konto.
- **Korrektur:** Der Rehash steht jetzt unmittelbar vor `completeAuthenticatedSession()`, also nach Status- und Sperrprüfung und nach der MFA-Weiche. Konten mit aktiver MFA behalten ihren alten Hash bis zur nächsten Passwortänderung (dort wird ohnehin mit Kosten 12 gehasht). Die Compare-and-Swap-Logik bleibt unverändert.
- **Regression:** `TESTS/password-policy/run.php` prüft die Reihenfolge (Rehash nach `MFA_REQUIRED` und Statusprüfung, vor dem Sitzungsaufbau); ohne die Korrektur schlägt der Test fehl. **Konfidenz:** hoch (Ablauf aus dem Code, kein Datenbanklauf).
- **Laufzeit (Nachtrag 13.12.2026):** Rehash-Wettlauf mit zwei und sechs gleichzeitigen Logins eines Testkontos auf MariaDB 10.11 belegt (siehe Nachtrag oben und 01.3): alle angemeldet, ein Hash mit Kosten 12, alle Sitzungen gültig. Erledigt.

## Weitere Nachprüfung der offenen Punkte (23.11.2026)

Drei der neun offenen Punkte wurden ohne Datenbank und Browser so weit bestätigt, wie es statisch und per Funktionsaufruf geht. Kein Punkt wechselt
auf „ja“, weil jeweils ein Laufzeitnachweis fehlt; die Zeilen der Matrix nennen den bestätigten Teil.

| ID | Bestätigt | Nachweis | Weiterhin offen |
|---|---|---|---|
| 01.2 Anmeldelimits | Unbekannter Benutzername und falsches Passwort liefern dieselbe Antwort („Ungültige Anmeldedaten.“), laufen beide durch eine Hash-Prüfung und zählen beide in die Konto-Verzögerung (`CMS/core/Auth.php:408–451`). Der Vergleichs-Hash für unbekannte Konten hat dieselben Kosten (bcrypt, Kosten 12) wie neu erzeugte Hashes (`Auth.php:27`, `Security.php:599–609`). | Neue Prüfung `TESTS/security/login-flow.php` (Verfahren, Kosten, Soll der Hash-Parameter). Mutante „Dummy-Hash mit Kosten 10“ lässt zwei Prüfungen fehlschlagen. | Zeitverteilung und Zählerstände für unbekanntes, aktives und unbestätigtes Testkonto auf MariaDB; Trennung der Passwort- und MFA-Zähler. |
| 01.6 Entra-SSO | Der rote Test lag nicht am Sitzungscode: `TESTS/sso-entra/run.php` verglich Quelltext mit `\n` und scheiterte, wenn ein Checkout CRLF-Zeilenenden hat (Windows). Mit `core.autocrlf=true` ausgecheckt war genau die Prüfung „Sitzungsprüfung beendet lokale Sitzungen bei eingeschalteter Sperre“ rot (230 von 231), nach Normalisierung der Zeilenenden beim Lesen grün (231 von 231), ebenso unter Linux. | Änderung nur an den beiden Lesehilfen der Suite; keine Prüfung entfernt oder abgeschwächt. | Sitzungsverhalten mit zwei synthetischen Sitzungen (lokal und SSO) statt Textvergleich. |
| 01.10 Öffentliche Formulare | Das Ziel nach der Anmeldung (`redirect`) wird auf einen lokalen Pfad reduziert: fremde Hosts, `//`, `///`, `\`, Rückwärtspfade, Steuerzeichen, Zeilenumbrüche, `javascript:` und `data:` enden bei `/member`, `/admin` oder einem Pfad ohne Host (`CMS/core/Routing/PublicRouter.php`, `resolveAllowedRedirectParts()`). `return_to` (Newsletter) und `_return` (Formulare) sind bereits durch `TESTS/security/redirects.php` abgedeckt. | Zweite Prüfung in `TESTS/security/login-flow.php` (13 feindliche Eingaben, je drei Eigenschaften). Mutante „Ziel ungeprüft zurückgeben“ lässt sie fehlschlagen. | Gleichartige Antworten bei belegten Adressen in der Registrierung und Captcha an/aus; Prüfung der konfigurierbaren Anmeldeseiten. |

Die übrigen sechs offenen Punkte (01.1, 01.3, 01.4, 01.5, 01.7, 01.9) brauchen Datenbank, Browser mit virtuellem Authenticator oder einen LDAP-Testserver und bleiben unverändert.
