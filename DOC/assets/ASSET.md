# ASSET-Übersicht 365CMS
> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Aktuell

## Inhaltsverzeichnis
- <a>Aktive Runtime-Bundles</a>
- <a>Synchronisationsregeln</a>
- <a>CSS- und JavaScript-Architektur</a>
- <a>Build- und Update-Workflow</a>
- <a>Interne Bild-Assets</a>
- <a>Neue Kandidaten außerhalb der Runtime</a>

---

## Aktive Runtime-Bundles <!-- UPDATED: 2026-10-04 -->
Führende Quelle für **aktive Laufzeitpfade** ist `CMS/assets/`. Nachprüfbare Herkunft ist die Registry-Angabe in der Spalte *Quelle* (npm bzw. Packagist mit Version; Prüfsummen liefert die Registry, z. B. `npm view <paket>@<version> dist.integrity`). Die Upstream-Archive (ZIP) der Maintainer lagen früher im Root-Verzeichnis `CMS_ASSETS/` (davor `ASSETS/`); seit Commit `f67289011` liegt `CMS_ASSETS/` in einem **privaten Repository** und ist nicht Teil dieses Repositories. Es ist **Staging-/Quellmaterial**, nicht die produktive Wahrheit.

| Library | Runtime-Stand | Zweck | Produktiver Pfad | Quelle (Registry; Archive im privaten `CMS_ASSETS/`) | Hinweis | Website | GitHub |
|---|---|---|---|---|---|---|---|
| `tabler` | `1.8.6` | Admin-/Member-UI | `CMS/assets/tabler/` | npm `@tabler/core@1.8.6` (`dist/`) | nur `css/tabler.min.css` und `js/tabler.min.js` übernehmen, jeweils ohne abschließenden `sourceMappingURL`-Kommentar (keine `.map`-Dateien in der Runtime); Flags/Payments/Marketing/`img/`/`libs/` werden nicht geladen | [tabler.io](https://tabler.io/) | [tabler/tabler](https://github.com/tabler/tabler) |
| `editorjs` | `2.31.7` | Block-Editor | `CMS/assets/editorjs/` | npm `@editorjs/editorjs@2.31.7` `dist/editorjs.umd.js` (Quellarchiv `editor.js-2.31.7.zip` nur im privaten `CMS_ASSETS/`) | kuratierter Runtime-Satz aus Core-Dateien und gezielt gebauten Plugin-Artefakten wie `delimiter.umd.js` | [editorjs.io](https://editorjs.io/) | [codex-team/editor.js](https://github.com/codex-team/editor.js) |
| `suneditor` | `3.4.3` | Legacy-WYSIWYG | `CMS/assets/suneditor/` | npm `suneditor@3.4.3` inkl. `dist/` (Registry-Integrität siehe [`suneditor/README.md`](suneditor/README.md); Archiv `suneditor-3.4.3.zip` nur im privaten `CMS_ASSETS/`) | Runtime wird aus `dist/` + `src/langs/de.js` übernommen; 3.4.x schließt die Sanitizer-Advisories aus 3.3.x | [suneditor.com](https://suneditor.com/) | [JiHong88/suneditor](https://github.com/JiHong88/suneditor) |
| `photoswipe` | `5.4.4` | Lightbox | `CMS/assets/photoswipe/` | npm `photoswipe@5.4.4` (`dist/*.esm.min.js`, `dist/photoswipe.css`) | nur produktive Frontend-Dateien übernehmen | [photoswipe.com](https://photoswipe.com/) | [dimsemenov/PhotoSwipe](https://github.com/dimsemenov/PhotoSwipe) |
| `Carbon` | `3.17.0` | Datum / Zeit | `CMS/assets/Carbon/src/Carbon/`, `CMS/assets/Carbon/lazy/Carbon/` | Packagist `nesbot/carbon` 3.17.0 (`src/Carbon/`, `lazy/`) | Upstream-Layout `src/` + `lazy/` beibehalten (relative `lazy/`-Requires); ohne `Laravel/`, `PHPStan/`, `Cli/`; `symfony/polyfill-time` nicht übernommen (nur für `\Time\Duration`, im CMS ungenutzt) | [carbonphp.github.io/carbon](https://carbonphp.github.io/carbon/) | [CarbonPHP/carbon](https://github.com/CarbonPHP/carbon) |
| `ldaprecord` | `4.1.4` | LDAP / Active Directory | `CMS/assets/ldaprecord/` | Packagist `directorytree/ldaprecord` 4.1.4 (`src/`) | kompletter Source-Ordner für PSR-4, ohne `Testing/` | [ldaprecord.com](https://ldaprecord.com/) | [DirectoryTree/LdapRecord](https://github.com/DirectoryTree/LdapRecord) |
| `mailer` | `8.2.2` | Mailversand | `CMS/assets/mailer/` | Packagist `symfony/mailer` 8.2.2 | Symfony-Komponente | [symfony.com/components/Mailer](https://symfony.com/components/Mailer) | [symfony/mailer](https://github.com/symfony/mailer) |
| `mime` | `8.2.2` | MIME / Anhänge | `CMS/assets/mime/` | Packagist `symfony/mime` 8.2.2 | Symfony-Komponente | [symfony.com/components/Mime](https://symfony.com/components/Mime) | [symfony/mime](https://github.com/symfony/mime) |
| `translation` | `8.2.2` | i18n | `CMS/assets/translation/` | Packagist `symfony/translation` 8.2.2 | Symfony-Komponente, ohne Command/DataCollector/DI/Extractor | [symfony.com/components/Translation](https://symfony.com/components/Translation) | [symfony/translation](https://github.com/symfony/translation) |
| `yaml` | `8.2.2` | YAML-Parser (Sprachkataloge) | `CMS/assets/yaml/` | Packagist `symfony/yaml` 8.2.2 | ohne `Command/` | [symfony.com/components/Yaml](https://symfony.com/components/Yaml) | [symfony/yaml](https://github.com/symfony/yaml) |
| `clock` | `8.2.0` | Clock für Carbon | `CMS/assets/clock/` | Packagist `symfony/clock` 8.2.0 | inkl. `Resources/now.php` (files-Autoload) | [symfony.com/components/Clock](https://symfony.com/components/Clock) | [symfony/clock](https://github.com/symfony/clock) |
| `egulias-email-validator` | `4.0.7` | E-Mail-Validierung | `CMS/assets/egulias-email-validator/` | Packagist `egulias/email-validator` | Pflicht für `Mime\Address`/SMTP; benötigt `doctrine-lexer` 3.0.3 | [packagist.org/packages/egulias/email-validator](https://packagist.org/packages/egulias/email-validator) | [egulias/EmailValidator](https://github.com/egulias/EmailValidator) |
| `polyfill-*` | `1.44.1` (mbstring), `1.43.0` (intl-idn, intl-normalizer), `1.37.0` (ctype) | mbstring, ctype, intl-idn/-normalizer | `CMS/assets/polyfill-*/` | Packagist `symfony/polyfill-*` | `bootstrap.php` über `files`-Liste im Autoloader | [symfony.com/components/Polyfill Mbstring](https://symfony.com/components/Polyfill%20Mbstring) | [symfony/polyfill](https://github.com/symfony/polyfill) |
| `symfony-contracts` | `3.8.1` | Service-/Translation-/EventDispatcher-/HttpClient-/Deprecation-Contracts | `CMS/assets/symfony-contracts/` | Packagist `symfony/contracts` 3.8.1 | ersetzt den früheren Minimal-Shim; `Cache/` nicht übernommen (kein psr/cache) | [symfony.com](https://symfony.com/) | [symfony/contracts](https://github.com/symfony/contracts) |
| `tntsearch` | `5.4.0` | Volltextsuche | `CMS/assets/tntsearchsrc/`, `CMS/assets/tntsearchhelper/` | Packagist `teamtnt/tntsearch` 5.4.0 | `src/` und `helper/helpers.php` getrennt gespiegelt | [packagist.org/packages/teamtnt/tntsearch](https://packagist.org/packages/teamtnt/tntsearch) | [teamtnt/tntsearch](https://github.com/teamtnt/tntsearch) |
| `commonmark` (Bündel) | `2.11.5` (mit `league/config` 1.2.0, `dflydev/dot-access-data` 3.0.3, `nette/schema` 1.4.0, `nette/utils` 4.1.7) | Markdown-Renderer der Community | `CMS/assets/commonmark/commonmark.php`, `CMS/assets/commonmark/LICENSE` | Composer-Install nach der früheren Lockdatei `.github/deps/composer.lock` (seit 27.12.2026 nicht mehr im Repository) | **eine gescopte, generierte Datei** (Namensraum `CMS\Vendor\…`, 247 von 378 Dateien, Kommentare entfernt); nie von Hand ändern, gebaut mit dem früheren Skript `.github/deps/build-commonmark-bundle.php` (nicht mehr im Repository), Ablauf und Prüfsummen in [`commonmark/README.md`](commonmark/README.md) | [commonmark.thephpleague.com](https://commonmark.thephpleague.com/) | [thephpleague/commonmark](https://github.com/thephpleague/commonmark) |
| `php-jwt` | `7.3.1` | JWT | `CMS/assets/php-jwt/` | Packagist `firebase/php-jwt` 7.3.1 (`src/`) | produktiv lokal gebündelt | [packagist.org/packages/firebase/php-jwt](https://packagist.org/packages/firebase/php-jwt) | [googleapis/php-jwt](https://github.com/googleapis/php-jwt) |
| `twofactorauth` | `3.0.3` (Tag `v3.0.3`, Commit `85408c4`) | TOTP / 2FA | `CMS/assets/twofactorauth/` | Packagist `robthree/twofactorauth` (`lib/`) | sicherheitskritisch, nur kapseln | [robthree.github.io/TwoFactorAuth](https://robthree.github.io/TwoFactorAuth/) | [RobThree/TwoFactorAuth](https://github.com/RobThree/TwoFactorAuth) |
| `webauthn` | `2.2.0` (Tag `v2.2.0`, Commit `20adb4a`; `src/WebAuthn.php` lokal angepasst: Herkunftsprüfung, ohne `curl_close()`) | Passkeys / WebAuthn | `CMS/assets/webauthn/` | Packagist `lbuchs/webauthn` (`src/`) | sicherheitskritisch, nur kapseln | [packagist.org/packages/lbuchs/webauthn](https://packagist.org/packages/lbuchs/webauthn) | [lbuchs/WebAuthn](https://github.com/lbuchs/WebAuthn) |
| `htmlpurifier` | `4.19.1` (Tag `v4.19.1`) | XSS-Schutz | `CMS/assets/htmlpurifier/` | Packagist `ezyang/htmlpurifier` (`library/`) | produktive Sanitizer-Basis | [htmlpurifier.org](https://htmlpurifier.org/) | [ezyang/htmlpurifier](https://github.com/ezyang/htmlpurifier) |
| `melbahja-seo` | `3.1.0` (Tag `v3.1.0`, Commit `2e2f35c`; 5 Dateien unter `src/Sitemap/`, `src/Utils/` (inkl. `HttpClient.php` ohne `curl_close()`), `src/Interfaces/` lokal angepasst) | SEO-Helfer | `CMS/assets/melbahja-seo/` | Packagist `melbahja/seo` | mittelfristig in Core-Services zerlegbar | [packagist.org/packages/melbahja/seo](https://packagist.org/packages/melbahja/seo) | [melbahja/seo](https://github.com/melbahja/seo) |
| `psr` | Log 3.0.2, EventDispatcher 1.0.0, Container 2.0.2, Clock 1.0.0, SimpleCache 3.0.0 | PSR-Interfaces | `CMS/assets/psr/` | Packagist `psr/*` | vollständige Originalpakete statt Minimal-Shim | [php-fig.org/psr](https://www.php-fig.org/psr/) | [php-fig](https://github.com/php-fig) |
| `dompdf` | `3.1.6` | PDF-Erzeugung | `CMS/assets/dompdf*/`, `CMS/assets/masterminds-html5/`, `CMS/assets/sabberworm-php-css-parser/` | Packagist `dompdf/dompdf` 3.1.6, `dompdf/php-font-lib` 1.0.2, `dompdf/php-svg-lib` 1.0.2, `sabberworm/php-css-parser` 9.5.0, `masterminds/html5` 2.15.1 (Archive `dompdf-3.1.6.zip`, `PHP-CSS-Parser-9.5.0.zip`, `html5-php-2.15.1.zip` nur im privaten `CMS_ASSETS/`) | je Paket ein Ordner, geladen über `assets/autoload.php`; `sabberworm/php-css-parser` 9.5.0 und `masterminds/html5` 2.15.1 ersetzen die im Dompdf-Archiv enthaltenen 8.9.0/2.10.0; seit 4.3.6 nur `src/`/`lib/`, Lizenz-, Autoren- und `VERSION`-Dateien, ohne `bin/`, `phpunit.xml`, `README`/`CHANGELOG`/`RELEASE`/`UPGRADING` und `composer.json` | [dompdf.github.io](https://dompdf.github.io/) | [dompdf/dompdf](https://github.com/dompdf/dompdf) |
| `fonts` | Inter `5.3.0`, JetBrains Mono `5.3.0`, Source Serif 4 `5.3.1` (Fontsource-Variable-Pakete) | Admin-Schriften: UI, Code, Beitragstitel im Editor | `CMS/assets/fonts/<schrift>/` | npm `@fontsource-variable/inter`, `@fontsource-variable/jetbrains-mono`, `@fontsource-variable/source-serif-4` (`files/*-latin-wght-normal.woff2`, `*-latin-ext-wght-normal.woff2`) | nur die variablen WOFF2-Dateien (latin, latin-ext) plus `LICENSE` (SIL OFL 1.1); eingebunden per `@font-face` in `admin-tabler.css`, keine externen Font-Requests | [fontsource.org](https://fontsource.org/) | [fontsource/font-files](https://github.com/fontsource/font-files) |
| `css/js/images` | intern | 365CMS-eigene Runtime-Assets | `CMS/assets/css/`, `CMS/assets/js/`, `CMS/assets/images/` | eigene Quelle ist `CMS/assets/` selbst (der frühere Staging-Ordner `ASSETS/` ist nicht mehr im Repository) | kein Third-Party-Bundle; Bildinventar siehe [`DOC/assets/images/README.md`](images/README.md) | – | – |

Zusätzlich produktiv relevant:

- `CMS/assets/autoload.php` als zentraler PHP-Asset-Autoloader
- `CMS/core/VendorRegistry.php` als Diagnose-/Ladevertrag für gebündelte Libraries
- `CMS/core/Services/PdfService.php` als dokumentierter Dompdf-Einstieg

Die Website-/GitHub-Spalten nennen das Hauptprojekt. Die vollständige Upstream-Liste je Paket (inklusive aller Editor.js-Plugins, PSR-Pakete und Dompdf-Pakete, Stand 2026-10-04) steht in [README.md → Upstream-Quellen](README.md#upstream-quellen-website--github).

---

## Synchronisationsregeln <!-- UPDATED: 2026-10-04 -->

Die Synchronisation aus dem Staging (früher `/ASSETS`, heute das private `CMS_ASSETS/`) bzw. aus dem Registry-Paket nach `/CMS/assets` ist **selektiv**, nicht spiegelnd. Ein vollständiges Rekursiv-Kopieren ganzer Upstream-Repositories würde Tests, Build-Tooling, `node_modules`, Dokumentation oder falsche Laufzeitpfade mit in die Runtime tragen.

Wichtige Regeln im aktuellen Stand:

1. **`CMS_ASSETS/` (privates Repository, früher `ASSETS/` hier im Repository) ist Staging, `CMS/assets/` ist Runtime.**
2. **Frontend-Bundles nur als Build-Artefakte übernehmen.** Das gilt insbesondere für `tabler`, `PhotoSwipe`, `editor.js` und `suneditor`.
3. **`editorjs` bleibt kuratiert.** Der Core `editorjs.umd.js` wird bytegleich aus dem offiziellen Build übernommen (aktuell 2.31.7); die lokal angepassten Plugin-Bundles (z. B. `link.umd.js`, `delimiter.umd.js`) sind davon unabhängig. Die Runtime orientiert sich an `CMS/core/Services/EditorJs/EditorJsAssetService.php`, nicht am gesamten Plugin-Baum; Zusatzartefakte wie `delimiter.umd.js` müssen bei neuen Plugin-Ständen gezielt gebaut oder aktualisiert werden.
4. **`suneditor` ist ein Sonderfall.** Für die Runtime werden `suneditor.min.js`, `suneditor.min.css` und `src/langs/de.js` (das ungenutzte `suneditor-contents.min.css` ist seit 3.4.19 nicht mehr Teil der Runtime) aus dem gebauten Paketstand übernommen; fehlt `dist/` nach einem frischen Upstream-Download, kommen die Artefakte aus dem npm-Paket gleicher Version oder SunEditor wird lokal gebaut. Einziger CMS-Aufrufer ist `EditorService::render()` (Member-Profil, nur bei `setting_editor_type = suneditor`); er nutzt die 3.x-API: Plugins explizit übergeben, `value`, `events.onChange`, `$.html.get()`/`$.html.set()`.
5. **`dompdf` liegt seit 4.3.4 unter `CMS/assets/`** und lädt wie alle anderen Pakete über `CMS/assets/autoload.php`.
6. **Sicherheits- und Standard-Bibliotheken nicht umstrukturieren, solange der Autoload-Vertrag stabil bleiben muss.** Das betrifft u. a. `htmlpurifier`, `php-jwt`, `webauthn`, `twofactorauth`, `ldaprecord`, `mailer`, `mime` und `translation`.
7. **Keine Entwicklerdateien übernehmen (seit 4.3.6 geprüft).** Nicht nach `CMS/assets/`: `bin/`-Skripte, `phpunit.xml*`, Tests, Build-Tooling und Paket-Doku (`README`, `CHANGELOG`, `RELEASE`, `UPGRADING`). `LICENSE`-, `AUTHORS`-/`CREDITS`-Dateien bleiben. Ein automatischer Test lehnt `*/bin/*.php` und `phpunit.xml*` unter `CMS/assets/` ab, für die Dompdf-Pakete auch die Paket-Doku.

---

## CSS- und JavaScript-Architektur <!-- UPDATED: 2026-09-06 -->

### CSS

- **Basis:** `Tabler` plus 365CMS-spezifische Overrides in `CMS/assets/css/`
- **Produktive Styles:** `admin.css`, `admin-tabler.css`, `admin-hub-*`, `hub-sites.css`, `member-dashboard.css`, `cms-cookie-consent.css`
- **Admin-Shell:** Design-Tokens `--cms-*` (auf `--tblr-*` abgebildet), Site-Akzente und `@font-face` in `admin-tabler.css`; Layout in `admin-shell.css`; bereichsbezogen `admin-post-editor.css`, `admin-editor-tools.css`, `admin-plugin-assignment.css`
- **Editor-Sonderfälle:** `SunEditor` bringt eigenes CSS mit; `Editor.js` nutzt eigene Tool-/Block-Assets. Die Core-Blöcke „Zeitleiste“ und „Vorfallsanzeige“ haben je ein Frontend-Stylesheet (`timeline.css`, `incidents.css`), das nur auf Seiten mit dem Block geladen wird, und ein Editor-Stylesheet (`timeline-editor.css`, `incidents-editor.css`), das ihr Tool-Skript nachlädt; Übersicht in [`css/README.md`](css/README.md)
- **Theme-Trennung:** Themes liefern zusätzliches Frontend-CSS in `CMS/themes/<theme>/`; globale Runtime-Assets bleiben davon getrennt

### JavaScript

- **Zentrale Runtime-Zone:** `CMS/assets/js/`
- **Wichtige produktive Dateien:** `admin.js`, `admin-content-editor.js`, `admin-media-integrations.js`, `admin-seo-redirects.js`, `admin-system-cron.js`, `admin-plugin-assignment.js`, `member-dashboard.js`, `photoswipe-init.js`, `cookieconsent-init.js`
- **ES-Module ohne Build-Schritt:** `js/admin-shell/` (Seitenleiste, Drawer, Site-Umschalter, Benutzermenü/Systemhinweise; Einstieg `shell.js`) und `js/post-editor/` (Checkliste, Fokusmodus, Autosave, Revisionen; Einstieg `editor.js`). Die Importmap in `admin/partials/header.php` bildet `cms-admin/<datei>.js` auf `js/admin-shell/` und `cms-editor/<datei>.js` auf `js/post-editor/` ab (versionierte URLs); Seiten binden Module über `page_assets['modules']` ein
- **Editor.js-Core-Blöcke:** Tool-Skripte in `js/editor-blocks/` (`download-block.js`, `form-block.js`, `reusable-block.js`, `timeline-block.js`, `incident-block.js`, `video-block.js`, gemeinsame Server-Vorschau `block-preview.js`), registriert über `EditorJsBlockRegistry`; Frontend-Skripte `timeline.js` und `incidents.js` nur auf Seiten mit dem Block. Details in [`js/README.md`](js/README.md) und [`editorjs/README.md`](editorjs/README.md)
- **Editor-Zonen:**
  - `Editor.js` = kuratierter Block-Editor mit mehreren Plugin-Builds
  - `SunEditor` = Legacy-WYSIWYG für HTML-Eingabe
- **Ladeverträge:** Admin-/Frontend-Templates referenzieren Assets weiterhin manuell über `ASSETS_URL`, `SITE_URL . '/assets'`, `cms_asset_url()` oder `filemtime()`-basierte Varianten

---

## Build- und Update-Workflow <!-- UPDATED: 2026-09-06 -->

Es gibt **keine zentrale Repo-weite Bundling-Pipeline**. Asset-Updates sind weiterhin ein dokumentierter manueller bzw. teilmanueller Pfad.

Empfohlener Ablauf pro Update:

1. Quellstand im Upstream-Paket prüfen (npm/Packagist mit Version und Registry-Prüfsumme); die ZIP-Archive in `CMS_ASSETS/` gibt es nur im privaten Asset-Repository der Maintainer
2. Nur den tatsächlich produktiven Runtime-Scope nach `CMS/assets/` übernehmen
3. `CMS/assets/autoload.php` sowie Core-Verträge (`VendorRegistry`, `PdfService`, Editor-Services) gegen Pfadänderungen prüfen
4. Falls ein Upstream nur Source-Dateien enthält, den Build lokal erzeugen und **erst dann** die Artefakte übernehmen
5. Doku synchron halten:
   - `DOC/assets/ASSET.md`
   - `DOC/assets/README.md`
   - bereichsspezifische `DOC/assets/<paket>/README.md`
6. Advisories prüfen; die Spiegel-Manifeste (früher `.github/deps/`) sind seit 27.12.2026 nicht mehr im Repository, siehe [`README.md`](README.md#versionsüberwachung)

---

## Interne Bild-Assets <!-- UPDATED: 2026-09-06 -->

`CMS/assets/images/` ist der produktive interne Bildbestand der Runtime. Der
aktuelle Bestand umfasst 6 PNG-Dateien und `plugin-not-found.svg`:

- zwei Dashboard-Icons für Admin und Member
- zwei Logos mit Text (`LOGO_365CMS-75px.png`, `LOGO_365CMS-150px.png`)
- zwei Markenzeichen ohne Schriftzug (`LOGO_365CMS-wo_Text-50px.png`, `LOGO_365CMS-wo_Text-75px.png`)

Ungenutzte Logo-Varianten (100, 120, 125 px, `wo_Text-150px`) und die reinen
Schriftzüge (`onlyText-*`) wurden in 4.3.4 entfernt.

Die verbindliche Einzelauflistung mit Abmessungen und Verwendungszweck steht in
[`DOC/assets/images/README.md`](images/README.md). Neue Bilddateien sind
dort und in [`DOC/FILELIST.md`](../FILELIST.md) gemeinsam zu ergänzen.

---

## Neue Kandidaten außerhalb der Runtime <!-- UPDATED: 2026-10-04 -->

Folgende Pakete liegen als Archiv im privaten `CMS_ASSETS/` (nicht in diesem Repository), sind aber **nicht** produktiv in `CMS/assets/` integriert:

- `symfony/cache` 8.1.8 (Packagist, Archiv `cache-8.1.8.zip`)
- `phpstan/phpstan` 2.2.16 (Packagist, Archiv `phpstan-2.2.16.zip`): Entwicklungswerkzeug, nie Teil der Runtime

Hinweis seit `3.3.42`: Tabler Icons wurden aus dem Beobachtungskandidaten-Status in die produktive Runtime übernommen. Die lokale Kopie unter `CMS/assets/tabler-icons/` ersetzt externe jsDelivr-/Tabler-Icon-Webfont-Requests im Admin-Header.

Für diese Kandidaten gilt:

- **nicht blind in die Runtime kopieren**
- zunächst Service-/Adapter-Schnittstellen im Core definieren
- transitive Abhängigkeiten vollständig bewerten
- Betriebsrisiken, Provider-Abhängigkeiten und Secrets-/Rate-Limits vor Integration dokumentieren

Zusätzlich wichtig im aktuellen Stand:

- Das zuvor mitgeführte Paket `stichoza/google-translate-php` wurde **bewusst aus dem früheren Staging-Ordner `/ASSETS` entfernt** und wird nicht weiter als aktiver Integrationskandidat geführt.
- Die früheren Beobachtungskandidaten `guzzlehttp/guzzle`, `adhocore/jwt`, `monolog-bundle` und `msgraph-sdk-php` lagen nur im alten Staging-Ordner `ASSETS/`, der nicht mehr im Repository ist. Sie werden nicht weiter geführt; der Graph-Mailversand nutzt eigene HTTP-Aufrufe (`AzureMailTokenProvider`). Die zugehörigen Staging-/Referenz-Einträge in `CMS/core/VendorRegistry.php` sind seit 3.4.19 entfernt.
- Für Übersetzungs- und Rewrite-Funktionen gilt der **providerbasierte AI-Services-Ansatz**; Details stehen in [ai/AI-SERVICES.md](../ai/AI-SERVICES.md) und im Admin-Kontext unter [admin/system-settings/AI-SERVICES.md](../admin/system-settings/AI-SERVICES.md).

Die produktiven Verträge werden in den jeweiligen Service- und Asset-Dokumenten gepflegt.

---

## Audit-Notiz zur Runtime-Integration <!-- UPDATED: 2026-10-04 -->

- Die produktive PHP-Dependency-Ladung erfolgt über `CMS/assets/autoload.php`.
- Die produktiv eingebundenen Symfony-8.2-Bundles (`mailer`, `mime`, `translation`, `yaml`, `clock` u. a.) deklarieren `PHP >= 8.4.1`; diese Mindestplattform ist Teil des offiziellen Runtime-Vertrags. Seit `3.4.18` liefert der Code sie als `CMS\Version::MIN_PHP` mit; `Version::minimumPhp()` nimmt das Maximum aus diesem Wert und `CMS_MIN_PHP_VERSION` aus `config.php`, damit ältere Installationen (deren `config.php` Core-Updates nicht ersetzen) nicht an der Plattformprüfung scheitern.
- Besonders update-sensibel bleiben Editor- und UI-Bundles mit Build-Artefakten (`editorjs`, `suneditor`, `tabler`, `photoswipe`).
- Die exakten Stände aller Fremd-Bundles stehen in [`README.md`](README.md). Die maschinenlesbaren Manifeste (früher `.github/deps/`), Dependabot und der Sicherheits-Workflow mit Trivy wurden am 27.12.2026 entfernt.
- Für künftige Pflege wäre eine kleine zentrale Asset-/Versionierungs-Registry sinnvoll, damit Pfadlogik, Existenzprüfung und Cache-Busting nicht über viele Dateien verstreut bleiben.
