# 365CMS 4.3.6: Audit über die Linie 4.3.x

> **Stand:** 2026-12-28 | **Ausgangsbasis:** 4.3.5 / Schema v28 / `main` = `c67fe11c2` | **Zielversion:** 4.3.6 / Schema v29 (F8-1) | **Status:** ✅ umgesetzt und mit 4.3.6 ausgeliefert (28.12.2026, unsigniert)

Dieser Ordner enthält das Audit der gesamten Linie 4.3.x am Stand 4.3.5, einschließlich des Vorzeige-Themes
`cms-default`. Geprüft wurden:
- Sicherheit, Fehler und Best Practice;
- bekannte Lücken der Bibliotheken;
- Umgehung und Einschleusen;
- Leistung, Funktion und Verweise.

Maßgeblich für das Verhalten bleiben Code und `DOC/`.

[AUDIT-4.3.6.md](AUDIT-4.3.6.md) enthält:
- Vorgehen in 18 Prüfrunden;
- Ergebnis;
- alle Befunde mit Fundstelle, Ablauf, Beleg, Fix und Test;
- Arbeitspakete AP-436-01 … AP-436-23;
- geprüft ohne Befund, widerlegte Befunde und offene Fragen.

## Ergebnis in Kürze

208 gemeldete Befunde aus zwölf Bereichen und sechs Nachprüfungen. 9 sind widerlegt, 20 Duplikate sind zusammengeführt. Es bleiben **179 bestätigte Befunde**:

| Schwere | Anzahl |
|---|---:|
| kritisch | 0 |
| hoch | 4 |
| mittel | 26 |
| niedrig | 75 |
| Hinweis | 74 |

Die vier Befunde „hoch“:
- **AUTH-01:** MFA-Zwang umgangen bei Konten, deren einziger Faktor ein Passkey ist.
- **RACE-01:** Checkout `orders.php` ohne Bootstrap und Sitzung; niemand kann bestellen.
- **PERF-01:** Sitemap-Index ab 25.000 URLs leer, Neuaufbau bei jedem Aufruf.
- **PERF-19:** Schlagwort-Übersicht mit HTTP 500 ab etwa 55.000 Beiträgen.

**Alle bestätigten Befunde sind mit 4.3.6 umgesetzt**, jede Schwere einschließlich der Hinweise.

## Arbeitspakete

23 Pakete für die parallele Umsetzung in getrennten Worktrees, nach Schwere geordnet. AP-436-23 bündelt alle Schemaänderungen und wird zuerst zusammengeführt. Regeln für gemeinsam berührte Dateien und die Zusammenführungsreihenfolge stehen im Katalog, Abschnitt 5.

| Paket | Inhalt | Befunde |
|---|---|---:|
| AP-436-01 | Anmeldung: MFA-Zwang für Passkey-Konten, Passkey-Registrierung, Login-Weiterleitung | 5 |
| AP-436-02 | Checkout `orders.php` und Rechnungsrechte | 3 |
| AP-436-03 | Sitemap und SEO-Dienste | 4 |
| AP-436-04 | Blog, Archive und Schlagwörter | 8 |
| AP-436-05 | Router, Sichtbarkeit, Weiterleitungen, Cache-Header | 10 |
| AP-436-06 | Sicherung, Datenbankwartung, Datenbankschicht | 7 |
| AP-436-07 | Core-Update, Installer, Betrieb, Release-Werkzeuge | 11 |
| AP-436-08 | Medien und Uploads | 8 |
| AP-436-09 | Site-Tables, Hub-Sites, Nachrichten, API | 7 |
| AP-436-10 | Datenschutz | 8 |
| AP-436-11 | `cms-default`: Barrierefreiheit, Darstellung, Skript | 10 |
| AP-436-12 | `cms-default`: Sprache `/en`, Navigation, Standardtexte | 10 |
| AP-436-13 | `cms-default`: Vorlagen, Bilder, Auszüge, Theme-Version | 13 |
| AP-436-14 | Suche, Autolinker, Kommentare, Frontend-Ladeleistung | 10 |
| AP-436-15 | Admin-Listen, Dashboard, Benutzerliste | 5 |
| AP-436-16 | Plugin `cms-importer` | 6 |
| AP-436-17 | Missbrauchsschutz: Ratenlimits, Newsletter, E-Mail-Änderung, Captcha | 7 |
| AP-436-18 | KI-Dienste | 6 |
| AP-436-19 | Admin-Editor JavaScript und Admin-Assets | 13 |
| AP-436-20 | Sanitizer, Bibliotheken, PDF | 6 |
| AP-436-21 | System, Einstellungen, Hooks, toter Code, Sprachkataloge | 9 |
| AP-436-22 | Dokumentation und Verweise | 11 |
| AP-436-23 | Datenbankschema v29 (Basis) | 2 |

## Ergebnis

- **4.3.6 ausgeliefert** (28.12.2026, unsigniert, Schema v29): alle 179 Befunde in den 23 Paketen AP-436-01 … AP-436-23 umgesetzt, je mit Regressionstest; Stand im Katalog: „umgesetzt mit 4.3.6“.
- Entscheidungen: Schema v29 nur hinzufügend (F8-1); für F8-3 … F8-13 gilt der Vorschlag des Katalogs.
- Nachprüfung der zusammengeführten Pakete mit Korrekturen in einer Folgerunde (Commits `073e443ab` … `1fb8009ad`): Tests zu AUTH-01, Ziele nach der Anmeldung (REFS-19), 304 für `/blog` (PERF-06), Archivprüfung (FILES-07), `/en`-Links und Suche (CORE-04, THEME-11), Uploads-CSP neben Report-Only (FILES-09), Konstantenprüfung beim Neuschreiben von `config/app.php` (UPD-03), Mail-Queue-Lauf als root (UPD-04), Prüfreihenfolge und TablePress beim Tabellenexport (ACCESS-02), CSP-Laufzeit mit mehrzeiligen Zeichenketten (PERF-14), Wiederherstellung und Schema-Cache (PERF-08), Detail der AntiSpam-Zeile (REFS-13), Sprung zu einem Kommentar (PERF-07).
- Gesamtlauf aller Suiten auf MariaDB 10.11 und MySQL 8.0 vor dem Bau der Pakete; Changelog-Abschnitt [4.3.6] mit Upgrade-Hinweisen; Release-Notiz `RELEASE/README-4.3.6.md`.
- Gegencheck gegen die GitHub-Advisory-Datenbank (F8-2): erledigt am 28.12.2026 über den Datenbestand `github/advisory-database`, dazu Packagist und npm; kein gebündeltes Paket betroffen ([ADVISORIES-4.3.6.md](ADVISORIES-4.3.6.md)).
- Offen beim Betreiber: Upload von `RELEASE/PUBLIC/` auf den Marketplace.

## Offene Probleme aus der Umsetzung

Gesammelt aus den Rückmeldungen der Pakete („Offene Probleme“). Stand nach der Folgerunde (`073e443ab` … `1fb8009ad`) und der Release-Pflege.

**Erledigt:**

- Changelog 2.6.x zum Geräte-Cookie `cms_device`: mit Verweis auf 4.3.6 korrigiert (AUTH-02, Release-Pflege).
- Ratenlimits des Checkouts zählten nicht atomar: erledigt mit AP-436-17 (RACE-02), Zählung vor dem INSERT unter Sperre.
- `Pragma: no-cache` im öffentlichen Cache-Profil nur für Sitemaps entfernt: allgemein erledigt mit AP-436-05 (PERF-11).
- Prüfung des Sicherheits-Audits auf das Kontakt-Plugin `CMS_Contact_Frontend`: entfernt mit AP-436-21 (REFS-13), die Ausnahme in der Quelltextprüfung ist entfallen.
- Feste Pfade `/datenschutz` in Standardmenüs und Fuß des Themes: Fuß und Standardmenüs verlinken optionale Seiten nur noch, wenn sie veröffentlicht sind (AP-436-12/13); die Registrierung nutzt die zugeordnete Datenschutzerklärung (REFS-18).
- Datenschutz-Adresse unter *Einstellungen → Formulare*: leer bedeutet jetzt die zugeordnete Datenschutzerklärung; eine eingetragene Adresse gilt nur, wenn sie extern ist oder auf eine veröffentlichte Seite zeigt (REFS-18). Unter `/en` gilt sie weiter wie eingetragen.
- Theme-Changelog 1.2.0 (`CMS/themes/cms-default/update.json`): enthält die Punkte aus Druckansicht, JavaScript, Titel/hreflang und `/en`.
- Rückfall-Link „Newsletter“ im Fuß ohne Sprachpräfix: nutzt jetzt `meridian_localized_url()`.
- Schreiber der Statistiktabellen: `TrackingService`, `CoreWebVitalsService` und `FeatureUsageService` schreiben `VisitorKey::forCurrentSession()`; die Marke `schema_v29_visitor_keys` bleibt gültig, `feature_usage` speichert keine rohe Sitzungskennung mehr (PRIV-01).
- `post_tag_rel.sort_at` beim Schreiben: Beitragseditor über `cms_after_post_save`, Rest über den täglichen Cron (PERF-18).
- Hinweise der Pakete zu gemeinsam berührten Dateien: bei der Zusammenführung berücksichtigt.
- Zählung in `DOC/CMSFILESTRUCTUR.md`: bei der Release-Pflege neu gezählt (`git ls-files`).

**Bleibt offen:**

- Harte Sperre für `cron.php` als root mit `CMS_CRON_ALLOW_ROOT` (F8-5), globale Zeitzone (F8-4, CORE-09), KI-Funktionen für Redakteure mit Kontingent je Rolle (F8-8; `use_ai_rewrite`/`use_ai_summary` prüft noch keine Stelle): für 4.4 vorgemerkt. Kein Dunkelmodus im Standard-Theme.
- `cms_device` wird bewusst nicht durchgesetzt (F8-3). Der MFA-Zwang prüft an der Konto-Weiche, ob ein Faktor vorhanden ist, nicht, mit welchem die Sitzung begann; neue Anmeldewege müssen `Auth::requiresSecondFactor()` aufrufen.
- Checkout: Namen aus reinen Buchstaben bleiben in der Anrede (60 Zeichen), kein Double-Opt-in für Gastbestellungen, Kassenseite nicht über den Router (`cms_before_route`), verschiedene Postfächer desselben Empfängers zählen getrennt.
- Keine 301-Umleitung für Aufrufe mit abschließendem oder doppeltem Schrägstrich (nur der Canonical ist bereinigt). Der Broken-Link-Scan prüft nur die je 1.000 zuletzt geänderten Seiten und Beiträge.
- Schreiber ohne `cms_after_post_save` (Importe, Inhaltsaustausch, Zusammenführen von Schlagwörtern) lassen `sort_at` leer; importierte Beiträge ohne Veröffentlichungsdatum sortieren bis zum täglichen Cron ohne Index.
- Vorgemerkte Beitragsaufrufe schreibt nur der nächste Beitragsaufruf; ein stündlicher Abgleich `PostViewCounter::flush()` im Cron fehlt. „Beliebt“ auf der Startseite ändert sich für Browser mit ETag erst nach einer Inhaltsänderung oder 12 Stunden. Autorenseiten ohne ETags. `cms-booking` nutzt weiter den festen Admin-Fallback des Cores.
- Bestehende `LIKE ?`-Abfragen im Core nutzen weiter Backslash-Maskierung ohne `ESCAPE` (korrekt, weil `NO_BACKSLASH_ESCAPES` entfernt wird). Reste im Linkziel symlinkter Wiederherstellungen räumt die Aufräumprüfung nicht auf. Trigger, Routinen und Ereignisse aus fremden Dumps werden nicht eingespielt. FILES-07 ist nur auf Linux getestet.
- Der Schutz eigener Dateien im CMS-Verzeichnis wirkt erst ab einem Update durch den 4.3.6-Updater (Upgrade-Hinweis im Changelog). `core/core-root-entries.json` muss gepflegt werden. Konstanten mit PHP-Variablen im Wert verhindern das automatische Neuschreiben von `config/app.php`.
- `media:repair-paths` kennt nur Pfade aus dem Verwendungsindex und verschiebt Dateien statt URLs umzuschreiben. Die Abrufgrenze für Link-Vorschau und Bild per URL greift nicht bei Datenbankfehlern. Unter nginx gelten die Regeln aus `uploads/.htaccess` nicht.
- Mitgliedernachrichten ohne Tagesgrenze für neue Empfänger. Shortcodes von Seitentabellen in wiederverwendbaren Blöcken oder Plugin-Inhalten gelten nicht als öffentlich. `SiteTableHubRenderer::isHubDomainRequest()` rendert für einen Hub-Host weiter zwei Hub-Seiten.
- Kein Hashing der Adressen abgemeldeter Newsletter-Abonnenten (PRIV-04, optional). Verschlüsselte Backups bei schwachem Schlüssel ungeschützt. Platzhalter „Bild entfernt“ nur für Editor.js-Bildblöcke.
- Standard-Theme: Untermenüs ohne eigenen Aufklapp-Knopf; Impressum, Datenschutz und „Über uns“ ohne englische Fassung werden unter `/en` deutsch verlinkt; Autorenseite weiter unter `/author/<login-name>` erreichbar, die Admin-Beitragsliste zeigt ohne Anzeigenamen den Login-Namen; die Sprachschlüssel `theme.post.author_focus` und `theme.post.author_bio` sind ungenutzt und noch im Katalog. Die Browser-Prüfung der Theme-Suite braucht `node`, Playwright und `axe-core`.
- Suche: Inhalte ohne Hook-Änderung findet sie erst nach dem stündlichen Abgleich. Seitenweise Kommentare nur in `cms-default`. Glossar-Änderungen per eigenem SQL wirken nach höchstens 60 Sekunden.
- Kein Index für `comments.post_date` und `pages.created_at`; die Mitglieder-Übersicht nutzt ihr Abfragebudget von 35 ganz aus.
- Plugin `cms-importer`: Die vorgeschlagene Versionsanhebung 3.2.2 → 3.2.3 ist nicht vorgenommen; die Suite `security` (Einstellungsablage) erwartet die Version 3.2.2 genau. `DOC/core/STATUS.md` nennt weiter 3.2.2.
- Ratenlimits von API, Suche und Anmeldung ohne Datenbanksperre (nie mehr als das Limit), auf Galera ohne `GET_LOCK` für alle Aktionen. Rechenaufgabe des Captchas im Klartext. Die Meldung über der Grenze je Zieladresse verrät eine kürzliche Anfrage.
- KI: feste Obergrenze von 40 Anbieter-Aufrufen je Anfrage, das KI-Dashboard zeigt das neue Kontingent nicht, Endpunktwechsel auf demselben Host behält den Schlüssel.
- `.min`-Dateien und Icon-Teilmenge müssen nach jeder Änderung an einer Quelle neu erzeugt werden. `AssetOptimizerService::minifyJs()` für Theme-Assets beachtet die automatische Semikolon-Einfügung nicht.
- Bibliotheken: Kopfkommentar des CommonMark-Bündels nennt noch `.github/deps/`; Quelle und Build-Weg von `editorjs/link.umd.js` nicht im Repository; Upstream-Archive nur im privaten Repository; `PurifierService` nutzt für die Link-Nachbearbeitung weiter `DOMDocument::loadHTML()`.
- Schlüssel externer Plugins bleiben im Core-Katalog; der Mitgliederbereich der Community zeigt die Auswahl beim Erledigen von Meldungen mit festen deutschen Texten.
- Einzelindizes `post_tag_rel.idx_tag_id` und `spam_blacklist.idx_type` können in einer späteren Schema-Version entfallen.
- Archivierte Git-Verweise prüft die Suite `functions` nur mit verfügbarem `git`; der Linkcheck überspringt Ziele, die keine Pfade sein können.
