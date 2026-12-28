# RELEASE/PUBLIC

Inhalt für `https://365cms.de/marketplace/`. Der Ordner wird 1:1 in das Marketplace-Verzeichnis der Website hochgeladen (`CMS/marketplace/` der Installation, die das Plugin cms-marketplace betreibt). Danach finden alle 365CMS-Installationen die neuen Versionen über ihre Standard-Endpunkte.

Stand: 365CMS 4.3.8, 6 Plugins, 13 Themes, erzeugt am 28.12.2026 (Plugins neu aus dem Repository 365CMS.DE-PLUGINS nach dem Audit gegen 365CMS 4.3.8, Themes unverändert aus dem Stand vom 13.12.2026).

## Aufbau

```
PUBLIC/
├── index.json                         Übersicht: sections (plugins, themes, cms) und latest
├── SHA256SUMS                         Prüfsummen aller Dateien in diesem Ordner
├── plugins/
│   ├── index.json                     Plugin-Feed (Schlüssel plugins)
│   └── <slug>/
│       ├── <slug>-<version>.zip       Paket, Root-Ordner = Slug
│       ├── manifest.json              Metadaten des Pakets
│       └── update.json                gleicher Inhalt wie manifest.json
├── themes/                            wie plugins/ (Schlüssel themes)
└── core/365cms/
    ├── index.json                     CMS-Feed (Schlüssel packages)
    ├── update.json                    vom Core gelesen, zeigt auf die höchste Version
    ├── manifest.json                  gleicher Inhalt wie update.json
    ├── 365CMS-<version>-update.zip    Update-Paket (download_url)
    └── 365CMS-<version>-full.zip      Vollpaket für Neuinstallationen (full_package_url)
```

Der Core liest diese Adressen (`CMS/core/Services/MarketplaceEndpoints.php`):

| Feed | Adresse |
|---|---|
| Plugins | `https://365cms.de/marketplace/plugins/index.json` |
| Themes | `https://365cms.de/marketplace/themes/index.json` |
| Core-Update | `https://365cms.de/marketplace/core/365cms/update.json` |

Der Core folgt keinen Weiterleitungen und lädt nur über https von 365cms.de, www.365cms.de, 365network.de und www.365network.de.

## Inhalt

### Core

| Paket | Version | SHA-256 |
|---|---|---|
| 365CMS-4.3.8-update.zip | 4.3.8 | `72e789306fda51bb1c2712a950d9f4923866f151c4760dc6fc49782553537db2` |
| 365CMS-4.3.8-full.zip | 4.3.8 | `8f3e64640024e4689be9dddd0330e5c948a07ca4a83ae074fba845ec2aaf6005` |

`update.json` trägt `critical: true` und `schema_version: v29` aus `CMS/update.json`. Die Pakete sind nicht signiert, der Core prüft die SHA-256.

### Plugins

| Slug | Version |
|---|---|
| cms-365neteventsandspeaker | 4.2.3 |
| cms-365netexpertsandcompanie | 2.2.3 |
| cms-beratung | 3.2.3 |
| cms-booking | 4.2.4 |
| cms-projects | 4.1.3 |
| cms-promos | 4.2.3 |

### Themes

| Slug | Version |
|---|---|
| academy365 | 4.1.2 |
| buildbase | 4.1.2 |
| business | 4.1.2 |
| cms-newspaper | 2.1.1 |
| feder | 2.1.2 |
| kompass | 2.1.1 |
| kontor | 2.1.1 |
| logilink | 2.1.1 |
| medcarepro | 2.1.1 |
| personalflow | 2.1.1 |
| ptc | 4.1.1 |
| rundschau | 2.1.1 |
| technexus | 2.1.1 |

Die Plugins sind mit 365CMS 4.3.8 geprüft, die Themes mit 4.2.24 (`tested_up_to`, mit 4.3.0 bis 4.3.8 nicht erneut geprüft und deshalb unverändert). Alle setzen 365CMS 4.0.0 sowie PHP 8.4.1 voraus.

## Neu bauen

Die Werkzeuge liegen unter `RELEASE/tools/` (mit 47c15ed05 zwischenzeitlich entfernt, wiederhergestellt): `build-release.php` baut die Core-Pakete, `build-public.php` diesen Ordner, `sign-update.php` signiert und prüft Core-Pakete ([DOC/core/SECURITY.md](../../DOC/core/SECURITY.md) §8a).

Ablauf seit 4.3.4:

```bash
php RELEASE/tools/build-release.php                  # RELEASE/365CMS-<version>-update.zip, -full.zip, -update.json, -SHA256SUMS.txt; Prüfsumme in CMS/update.json
php RELEASE/tools/build-public.php --keep-catalog    # übernimmt die Core-Pakete nach RELEASE/PUBLIC/core/365cms/, Feeds und SHA256SUMS
php RELEASE/tools/build-release.php --check=<version>   # prüft die Pakete gegen HEAD (oder --ref=<commit>): die lokalen Zwischendateien, sonst RELEASE/PUBLIC/core/365cms/
```

Committet werden nur `RELEASE/PUBLIC/`, `RELEASE/README-<version>.md` und `CMS/update.json`. Die Zwischendateien `RELEASE/365CMS-<version>-*` bleiben lokal (`.gitignore`); ohne sie prüft `--check` die Pakete in `RELEASE/PUBLIC/core/365cms/` und liest das Manifest aus dem Vollpaket. Die Pakete früherer Versionen stehen nur in der Git-Historie.

**Stand 28.12.2026:** Die sechs Plugin-Pakete kommen direkt aus dem Repository 365CMS.DE-PLUGINS und stehen noch nicht im Seed-Katalog. Vor dem nächsten Seed-Import den Seed dort neu bauen, sonst schreibt der Sync die Plugins mit den alten Versionen zurück.

Sonst stammen die Plugin- und Theme-Pakete unverändert aus dem Seed-Katalog des Plugins cms-marketplace (Repository 365CMS.DE-PhinIT_PLUGINS, `cms-marketplace/seed/`). Die SHA-256 stimmt deshalb mit dem Seed-Import des Marketplace überein. Das Core-Paket kommt aus den Zwischendateien `RELEASE/365CMS-<version>-*` von `build-release.php`.

```bash
php RELEASE/tools/build-public.php --seed=../365CMS.DE-PhinIT_PLUGINS/cms-marketplace/seed
```

Optionen:

| Option | Standard | Bedeutung |
|---|---|---|
| `--seed` | (Pflicht, außer mit `--keep-catalog`) | Pfad zu `cms-marketplace/seed` |
| `--keep-catalog` | aus | Plugins und Themes unverändert aus dem vorhandenen Zielordner übernehmen (Feeds und Pakete, SHA-256 geprüft), nur den Core neu bauen; für ein Core-Release ohne neue Plugins oder Themes, auch ohne Zugriff auf den Seed |
| `--core-version` | Version aus `CMS/update.json` | Core-Release, das veröffentlicht wird |
| `--site` | `https://365cms.de` | Basis aller Adressen |
| `--out` | `RELEASE/PUBLIC` | Zielordner |
| `--release-dir` | `RELEASE` | Ordner mit den Zwischendateien `365CMS-<version>-*` von `build-release.php` (seit 4.3.6) |
| `--no-full` | aus | ohne Vollpaket bauen, etwa für einen reinen Marketplace-Upload; sonst bricht das Werkzeug ab, wenn das Vollpaket fehlt (seit 4.3.6) |

Das Werkzeug prüft zuerst alle Eingaben (Katalog mit Paketen, Core-Manifest, Prüfsumme des Update-Pakets, Vollpaket), baut in einem Arbeitsordner `<out>.build-<zufall>` und tauscht `index.json`, `SHA256SUMS`, `plugins/`, `themes/` und `core/` im Zielordner erst am Ende aus; diese README bleibt. Bei einem Fehler bleibt der Zielordner unverändert (seit 4.3.6). Es bricht ab, wenn eine Prüfsumme nicht zum Katalog oder zur `update.json` passt, `download_url` des Core-Releases nicht auf `core/365cms/` zeigt oder das Vollpaket fehlt. `generated_at` und die Zeitstempel folgen aus den Veröffentlichungsdaten, zwei Läufe mit denselben Quellen ergeben dieselben Dateien.

Reihenfolge bei einer neuen Version:

1. Plugins und Themes in ihren Repositories freigeben, im cms-marketplace den Seed neu bauen (`php tools/build-seed-catalog.php`).
2. Core-Release mit `php RELEASE/tools/build-release.php` in `RELEASE/` bauen (`365CMS-<version>-update.zip`, `-full.zip`, `-update.json`, `-SHA256SUMS.txt`; nicht committet), bei signierten Releases danach mit `sign-update.php` signieren.
3. `build-public.php` ausführen und `RELEASE/PUBLIC/`, `RELEASE/README-<version>.md` und `CMS/update.json` committen. Ändert sich nur der Core: `php RELEASE/tools/build-public.php --keep-catalog`; dann ändern sich bei Plugins und Themes nur `generated_at` in den Feeds.

## Hochladen

1. Prüfen: `cd RELEASE/PUBLIC && sha256sum -c SHA256SUMS`
2. Den Inhalt (ohne README.md) per SFTP nach `marketplace/` der Website kopieren. Vorhandene Ordner anderer Pakete bleiben unberührt.
3. Im Backend der Website unter Marketplace den Seed-Katalog importieren. Der Sync schreibt danach `plugins/` und `themes/` aus der Datenbank neu (mit echter `id`, Zeitstempeln und Sicherheitsmelde-Adresse, falls aktiviert). Die Pakete bleiben gleich.
   Die Core-Dateien unter `core/365cms/` tragen kein `submission_source`. Der Sync behandelt `update.json` und `manifest.json` dort deshalb als von Hand abgelegt und lässt sie stehen, solange im Marketplace keine CMS-Version eingetragen ist. `core/365cms/index.json` und `latest.cms` in der Übersicht schreibt er dann leer, der Core liest beide nicht.
4. Kontrolle von außen:

```bash
curl -s https://365cms.de/marketplace/core/365cms/update.json | head -5
```

In einer Installation unter `/admin/updates` auf „Nach Updates suchen“ klicken: Core, Plugins und Themes sollten die Versionen aus dieser Liste zeigen.

## Abweichungen zum Marketplace-Sync

- `id` ist 0, die Zeitstempel sind das Veröffentlichungsdatum um 00:00 UTC. Der Sync ersetzt beides durch die Werte aus der Datenbank.
- `security_report_url` ist leer. Der Sync setzt sie, wenn Sicherheitsmeldungen in den Marketplace-Einstellungen aktiv sind.
- Der Core-Eintrag hat kein `submission_source` (siehe Hochladen, Schritt 3) und trägt zusätzlich `critical`, `schema_version` und `full_package_url`, `full_package_sha256`, `full_package_size`. Der Core liest davon `critical`, die anderen Felder sind Zusatzangaben.
