# 365CMS 4.2.x: Katalog

> **Stand:** 2026-12-13 | **Baseline:** 4.2.0 / Schema v27 | **Ausgeliefert mit:** 4.2.21

## A. Verbindliche Restabnahme

| ID | Pri. | Status | Punkt | Nachweis | 4.2.x-Ergebnis |
|---|---|---|---|---|---|
| 42X-01 | MUST | [x] | Core-Vorlagen gegen das reale externe `cms-phinit`-Theme integrieren und abnehmen | v4.2/ROADMAP.md (archiviert: `git show 7070b4eaf^:DOC_PLAN/v4.2/ROADMAP.md`), WP-C10 | Community bleibt im Fremd-Theme optisch, barrierefrei und funktional nutzbar; Overrides dokumentiert. **Erledigt 08.12.2026 (Core 4.2.11):** Mit drei Core-Korrekturen (DDL in Transaktion, Vorlagenvariablen in jedem Modus, `community.css` gegen globale `header`/`footer`-Regeln) und dem Theme-Patch: axe 0 serious/critical in 44 Läufen (Desktop, mobil, dunkel), keine JS-/CSP-Fehler, 404 bei fehlendem Leserecht, Tastatur. Overrides in `DOC/theme/THEME-DEVELOPMENT.md` §10. **Offen (Theme-Repository, spielt der Betreiber selbst ein, Entscheidung 13.12.2026):** Patch `nachweise/42X-01-cms-phinit.patch` einspielen, vor allem T1 (Forenkennzahlen zeigten Gästen Titel aus dem Admin-Forum), danach Theme-Version und `tested_up_to` anheben ([Nachweis](nachweise/42X-01-2026-12-08.md)). |
| 42X-02 | MUST | [x] | 10.000 Themen / 500.000 Beiträge auf realer MariaDB/MySQL messen | v4.2/ROADMAP.md (archiviert: `git show 7070b4eaf^:DOC_PLAN/v4.2/ROADMAP.md`), WP-C13 | reproduzierbarer Lastlauf, Abfragebudget, EXPLAIN-Befunde und Schwellenwerte dokumentiert. **Erledigt 08.12.2026:** Suite `community-load` (nur mit `CMS_TEST_LOAD=1`) gegen MariaDB 10.11 mit 10.000 Themen und 500.000 Beiträgen, kein fehlender Index. Ein Befund (behoben 4.2.12): Seiten hinter Position 5.000 eines Themas lieferten 404. Admin-Übersicht (lineare Zählung) und Einzelabfragen der Moderationsansicht gehen als Vorschlag in 4.3 ([Nachweis](nachweise/42X-02-2026-12-08.md)). |
| 42X-03 | MUST | [x] | MariaDB-Prüflauf in CI verankern | v4.2/ROADMAP.md (archiviert: `git show 7070b4eaf^:DOC_PLAN/v4.2/ROADMAP.md`), WP-C13 | Schema, Upgrades, Community-Pfade und Zeichensatzkollation gegen MariaDB geprüft. **Erledigt 07.12.2026:** CI-Job „Test-Suiten mit MariaDB 10.11“ (Workflow `security.yml`) führt alle Suiten mit Datenbank aus, erster Lauf grün; Ausgangsstände für die Upgrade-Prüfung kommen aus den Release-Tags. MySQL 8.0 läuft als Beobachtungsjob mit (Prüfbericht AP-10 (archiviert: `git show 7070b4eaf^:DOC_PLAN/audit/audit_2026-11-23/FOLGEAUDIT-AP-10-2026-11-23.md`)). |
| 42X-04 | MUST | [ ] | manuelles Screenreader-Sampling dokumentieren | v4.2/ROADMAP.md (archiviert: `git show 7070b4eaf^:DOC_PLAN/v4.2/ROADMAP.md`), WP-C13 | Start, Forum, Thema, Schreiben, Vorschau, Moderation und Fehlerdialoge mit nachvollziehbarem Protokoll. **Stand 08.12.2026:** Automatisch vorbereitet (axe-core ohne `bypassCSP`, Tastatur, Dialoge, ARIA-Snapshot aller Abläufe, 73/73); drei Befunde behoben in 4.2.14 (Werkzeugleisten-Knöpfe ohne Namen, Kontrast der Beitragsaktionen, Dialog ohne Namen). **Offen:** Stichprobe mit NVDA und VoiceOver durch einen Menschen, Protokollformular im [Nachweis](nachweise/42X-04-2026-12-08.md). |
| 42X-05 | SHOULD | [x] | Bild-Einbettung im visuellen Community-Editor prüfen bzw. schließen | v4.2/ROADMAP.md (archiviert: `git show 7070b4eaf^:DOC_PLAN/v4.2/ROADMAP.md`), WP-C4 | Upload, bestehender Anhang, Vorschau, Markdown-Quelle und Rechteprüfung funktionieren konsistent. **Erledigt 08.12.2026 (4.2.11):** Bilder eigener Anhänge erscheinen im visuellen Editor, gespeichert wird weiter `![Alt](attachment:ID)`; Laufzeittest 50/50. Dabei behoben: DDL in offener Schreibtransaktion beim Nachlesen der Rollenrechte (Antworten endeten mit 422, Sperren aufgehoben) ([Nachweis](nachweise/42X-05-2026-12-08.md)). |

Die Punkte 42X-01 bis 42X-05 erweitern den Community-Umfang nicht. Sie schließen
ausdrücklich dokumentierte P1-Abnahmen ab.

## B. Sicherheits- und Release-Nacharbeiten

### 42X-06 – Signierte Update-Pakete

**Priorität:** MUST als Sicherheitsziel; Umsetzung nur, wenn Signaturprüfung und
Schlüsselverteilung rückwärtskompatibel ausrollbar sind.
**Status:** [x] umgesetzt am 08.12.2026 (4.2.9, [Nachweis](nachweise/42X-06-2026-12-08.md)); wirksam erst mit dem
ersten Vertrauensanker (Betreiberschritt, siehe unten).

**Ausgangsstand:** SHA-256-Prüfung ist vorhanden, stammt aber aus derselben
Update-Quelle wie das Paket. Die separate Signatur fehlt.

**Umsetzung:** Ed25519-Signatur (libsodium) über Paket, Typ, Version und SHA-256, geprüft vor dem Entpacken
gegen Vertrauensanker im Code (`UpdateTrustAnchors`, getrennt vom Feed, ergänzbar und widerrufbar über
`CMS_UPDATE_TRUST_ANCHORS`). Modus `CMS_UPDATE_SIGNATURE_MODE` (`enforce`/`warn`/`off`); ohne Anker Verhalten wie
4.2.0 mit Hinweis in der Update-Vorabprüfung. Audit-Einträge `updates.install.signature_*`, Werkzeug
`RELEASE/tools/sign-update.php`, `TESTS/release-package` verlangt Signaturen, sobald ein Anker ausgeliefert wird.
Ablauf für Schlüssel, Rotation, Widerruf und Rollback: `DOC/core/SECURITY.md` §8a.
**Offen (Betreiber):** Release-Schlüssel offline erzeugen, Anker eintragen, erstes Release signieren. Bis dahin
schützt nur SHA-256; 4.2.21 wird nach Entscheidung vom 13.12.2026 unsigniert ausgeliefert. Installationen bis 4.2.8 spielen 4.2.9 noch ohne Signaturprüfung ein.

**4.2.x-Scope:**

- Signaturformat und Vertrauensanker festlegen;
- öffentliche Schlüssel über einen vom Update-Feed getrennten Pfad verteilen;
- gültige Pakete akzeptieren, fehlende/falsche Signaturen vor Entpacken ablehnen;
- alte, noch nicht signierte 4.1/4.2-Pakete ausdrücklich behandeln;
- Schlüsselrotation, Kompromittierung und Rollback dokumentieren;
- `TESTS/release-package` und Update-Preflight erweitern.

**Nicht im Scope:** neuer Marketplace oder signierte Plugin-Themes, sofern beides
nicht zwingend mit dem Core-Vertrag verbunden ist.

### 42X-07 – Umfragen: Ist-Stand und Vertrag eindeutig machen

**Priorität:** MUST · **Status:** [x] geklärt am 07.12.2026

**Ergebnis:** Umfragen sind in 4.2.0 nur vorbereitet: Tabellen, Rechte (`poll`, `vote`), Export der eigenen Stimmen, Löschung und Papierkorb. Anlegen, Bearbeiten, Abstimmen und Anzeigen fehlen vollständig. Das ist kein Fehler im Vorhandenen, sondern fehlender Umfang; er bleibt in Community P2 (WP-C15). Die 4.2.0-Ankündigung im Changelog wurde in 4.2.11 richtiggestellt, die beiden Rechte sind in der Oberfläche als „folgt mit Community P2“ gekennzeichnet (Prüfbericht AP-11, TMP-AP11-1 (archiviert: `git show 7070b4eaf^:DOC_PLAN/audit/audit_2026-11-23/FOLGEAUDIT-AP-11-2026-11-23.md`)). Die folgende Prüfliste gilt für die P2-Umsetzung.

Die v27-Tabellen, Berechtigungsprüfungen und Changelog behaupten Umfragen,
während die Community-Roadmap Umfragen weiterhin unter P2 führt. Vor einem
4.2.x-Release ist ein Ende-zu-Ende-Nachweis erforderlich:

- Anlegen und Bearbeiten einer Umfrage;
- Einfach-/Mehrfachwahl und Ablaufdatum;
- Abstimmen, erneute Abstimmung soweit erlaubt, Berechnung und Sichtbarkeit;
- Rechte, private Foren, Löschung und Export/Retention;
- Verhalten auf kleinen/mobilen Ansichten und mit Tastatur.

Fehlt nur eine Doku-Zeile, wird 42X-07 als erledigt dokumentiert. Fehlt produktiver
Code, wird es als 4.2.x-Bug bewertet, wenn die bereits angekündigte 4.2.0-Funktion
betroffen ist; sonst wandert der Umfang in die separat priorisierte Community-P2.

## C. Regressionsschutz für ausgelieferte 4.2.0-Verträge

Die folgenden Einträge sind **keine vorab bestätigten Fehler**. Sie werden nur mit
reproduzierbarem Befund oder bei einem fehlschlagenden Regressionstest in einen
Patch aufgenommen.

| ID | Pri. | Status | Bereich | Pflichtprüfung vor Einstufung | Ergebnis |
|---|---|---|---|---|---|
| 42X-08 | MUST | [x] | Schema v27 / Upgrade | Neuinstallation, Upgrade v26/v27, reparierte Schema-Elemente, `capabilities_v27`, 118/28/284/65-Vertrag | Vertrag gegen Code und MariaDB bestätigt; `schema-upgrade` um v26, v27 und Rückfall auf alten Code erweitert (749 → 1009 Prüfungen); kein Befund ([Nachweis](nachweise/42X-08-2026-12-08.md)) |
| 42X-09 | MUST | [x] | Rollen / SSO | `moderator`, Auto-Link-Ausschluss, Rollen-Mapping, `cms_role_renamed`, `cms_role_deleted`, `user_role_changed` | Ein Befund (LOW, behoben 4.2.2): ein werfender Verbraucher von `cms_role_renamed`/`cms_role_deleted` verhinderte die Community-Bereinigung; jetzt `doActionIsolated()` ([Nachweis](nachweise/42X-09-2026-12-08.md)). `user_role_changed` ohne Isolation blieb für 4.3; erledigt mit 4.3.4 (AP-434-03): jeder Verbraucher einzeln abgesichert, auch beim Rollen-Mapping der Entra-Anmeldung, Suiten `user-role-hook` und `sso-entra` |
| 42X-10 | SHOULD | [x] | Captcha | `pow`/`image`/`math`, Fallback, Einmalverbrauch, Kontext, Registrierung, Formulare, Community, JS-Ausfall | Laufzeittest 52/52 plus gleichzeitiges Absenden, kein Befund ([Nachweis](nachweise/42X-10-2026-12-08.md)) |
| 42X-11 | SHOULD | [x] | Medien | verlustfreier Strip, ICC/Ausrichtung, 8 EXIF-Orientierungen, Alpha, Original-vs.-Derivat-Pfade | Ein Befund (behoben 4.2.6): `urlaub.jpg` neben einem hochgeladenen `urlaub.webp` überschrieb oder löschte dieses über seine WebP-Begleitdatei; Rest zur Laufzeit bestanden ([Nachweis](nachweise/42X-11-2026-12-08.md)) |
| 42X-12 | SHOULD | [x] | Redirects | 250/Seite, stabile Reihenfolge, kein Hintergrund-Reload, `updated_at` bei Treffer unverändert | Mit 620 Regeln auf MariaDB belegt (21/21 plus 5/5), kein Befund. „Ohne JavaScript“ gilt für Liste und Blättern, nicht für Zeilenaktionen ([Nachweis](nachweise/42X-12-2026-12-08.md)) |
| 42X-13 | MUST | [x] | Payments | provisorische/finale Bestellnummer, Webhook-Idempotenz, Refund, `current_period_end` UTC, lokale Kern-Zeitspalten | Ein Befund (behoben 4.2.8): „Nächste Verlängerung“ las `current_period_end` (UTC) als Ortszeit; Rest auf MariaDB bestanden. Erstattung einer Stripe-Abo-Folgerechnung mit der Anbieter-Attrappe abgenommen (Entscheidung 13.12.2026: keine Sandbox) ([Nachweis](nachweise/42X-13-2026-12-08.md)) |
| 42X-14 | MUST | [x] | Community-Privacy | `anonymize`/`delete`, `deleted_at`, Export, Papierkorb, 24-h-verwaiste Anhänge, aktive Fristen bei Modul `off` | Ein Befund (HIGH, behoben 4.2.11): Die Datenauskunft gab Moderatoren Vorfassungen fremder Beiträge; Rest im echten Tageslauf bestanden ([Nachweis](nachweise/42X-14-2026-12-08.md)) |
| 42X-15 | SHOULD | [x] | Hooks | Triggerreihenfolge, Parameter, Commit-Nähe, Fehlerisolierung und Dokumentation der 4.2-Hooks | 37 neue Hooks inventarisiert, 2788 Auslösungen auf MariaDB, keine in einer Transaktion; Doku dreier Community-Events korrigiert ([Nachweis](nachweise/42X-15-2026-12-08.md)) |

Ein Patch erhält nur die konkrete, nachgewiesene Korrektur. Kein Eintrag aus dieser
Matrix rechtfertigt eine pauschale Neuimplementierung.

**Stand 07.12.2026:** Für 42X-08 bis 42X-14 hat jede Pflichtprüfung eine automatische Regressionsprüfung (Schema-Vertrag und
Upgrade ab 4.0.0 und v26, Rollen- und SSO-Hooks samt Commit-Nähe, Captcha-Arten mit Einmalverbrauch, EXIF-Orientierungen,
ICC und Alpha, Weiterleitungen mit Seitengröße und unverändertem `updated_at`, Bestellnummer, Webhook-Idempotenz, Erstattung
und UTC-Periodenende, Community-Anonymisierung, Papierkorb und Fristen). Alle laufen seit 42X-03 in der CI gegen MariaDB 10.11
grün; kein reproduzierbarer Befund, kein Patch nötig. Offen bleibt bei 42X-11 der Pfadvergleich Original gegen Derivat
(nur mit Testinstallation prüfbar). 42X-15: Ein werfender Listener in `cms_cron_hourly` oder `cms_cron_daily` brach den Hook
bzw. den restlichen Lauf ab; seit 4.2.15 läuft jeder Listener einzeln abgesichert (Prüfbericht AP-15, TMP-AP15-11 (archiviert: `git show 7070b4eaf^:DOC_PLAN/audit/audit_2026-11-23/FOLGEAUDIT-AP-15-2026-11-23.md`)).

**Nachtrag 08.12.2026:** Die Laufzeitprüfung gegen eine Testinstallation mit MariaDB 10.11 ging über die automatischen
Regressionsprüfungen hinaus und fand trotzdem Fehler in 42X-09, 42X-11, 42X-13 und 42X-14, alle behoben (Spalte
*Ergebnis*, Nachweise unter [`nachweise/`](nachweise/)). Der Pfadvergleich Original gegen Derivat bei 42X-11 ist damit
erledigt.

## D. Ausschlüsse

Folgende Punkte sind **nicht** Bestandteil von 4.2.x:

- neue CLI und `alert.raised`;
- eigene Feldgruppen, Inhaltstypen oder beliebige Sprachen;
- Community-P2/P3;
- Config-as-Code, Managed API, OpenAPI oder neue API-Schlüsseltypen;
- neue Medien-Speichertreiber, Low-Code-Automationen oder große Schema-Migrationen;
- Marktvergleichs-Wünsche ohne 4.2-Vertragsbruch.
