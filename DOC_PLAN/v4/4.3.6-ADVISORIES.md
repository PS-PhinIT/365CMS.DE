# Advisory-Abgleich der gebündelten Bibliotheken – 365CMS 4.3.6 (Entscheidung F8-2)

Stand: 28.12.2026. Prüfgegenstand: `CMS/assets/` auf HEAD 1fb8009ad (Zweig cld/dreamy-allen-sc4emv).

## Quellen und Vorgehen

- **GitHub Advisory Database:** `gh api /advisories` und `https://api.github.com/advisories` (auch mit Token) liefern weiterhin HTTP 403 (Sitzung ist an Repositorys gebunden). Ersatz: die Datenbank selbst, `github/advisory-database` (Commit 13a0c5c739b6, 28.12.2026 03:35 UTC), Sparse-Checkout von `advisories/github-reviewed` (38 877 Advisories). Das ist der Datenbestand hinter dem REST-Endpunkt `/advisories` (geprüfte Advisories). Abgleich je Paket über `affected[].package` (Ökosystem Packagist/npm, Name ohne Groß-/Kleinschreibung) und Auswertung von `ranges` (introduced/fixed/last_affected) sowie `versions`; zusätzlich Stichwortsuche über alle Paketnamen (Namensvarianten) und Gegenprobe `symfony/symfony` 8.2.2 und `symfony/polyfill`.
- **Packagist:** `https://packagist.org/api/security-advisories/?packages[]=…` für alle 44 Composer-Pakete (80 Advisories, Quellen GitHub + FriendsOfPHP + Repository-Advisories).
- **npm:** `POST https://registry.npmjs.org/-/npm/v1/security/advisories/bulk` für alle 34 npm-Pakete: Antwort `{}` (keine Treffer). Positivkontrolle mit dompurify 3.3.0 / suneditor 3.1.3 / bootstrap 3.4.1 liefert 23 / 1 / 2 Treffer, der Endpunkt arbeitet also.
- **Versionen:** aus Dateiköpfen/Konstanten, wo vorhanden (HTMLPurifier::VERSION, dompdf/VERSION, cron/composer.json, Banner in DOMPurify, Tabler, Tabler Icons, PhotoSwipe, Bootstrap-`VERSION` in tabler.min.js, Editor.js-Kern `version`), sonst aus `CMS/THIRD-PARTY-NOTICES.md` = Spalte „Runtime-Stand“ in `DOC/assets/README.md` (beide stimmen für alle Pakete überein). Für die Pakete, deren Version genau auf einer Fix-Grenze liegt, wurde die Version gegen Upstream geprüft (Spalte Quelle).
- Ein `composer.lock`/`installed.json` oder `package.json` gibt es unter `CMS/assets/` nicht. Chart-Bibliotheken oder PHPMailer sind nicht gebündelt; PHPMailer ist durch `symfony/mailer` ersetzt, TOTP läuft über `robthree/twofactorauth`.

## Ergebnis

**Kein gebündeltes Paket ist von einem bekannten Advisory betroffen** (GitHub Advisory Database, Packagist, npm). Fünf Pakete liegen genau auf bzw. knapp über der Fix-Version jüngster Advisories (dompdf 3.1.6, symfony/mailer und symfony/mime 8.2.2, nesbot/carbon 3.17.0, DOMPurify 3.5.2 > 3.5.0) und sind damit gepatcht; für dompdf, Symfony mailer/mime/yaml, Carbon und SunEditor ist der Stand gegen Upstream belegt.

| Bibliothek | Version | Quelle der Version | Advisories (GHSA/CVE, betroffener Bereich → Fix) | Unsere Version betroffen? | Urteil |
|---|---|---|---|---|---|
| `ezyang/htmlpurifier` (composer) | 4.19.1 | HTMLPurifier::VERSION | GHSA-6fh7-fwqj-mv49 (<2.0.1), GHSA-3p68-m5qw-9g9w (<4.1.0), GHSA-6rm6-mjmh-86jq (<4.1.1), GHSA-jw86-5cjf-mv79 (<=4.2.0) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `dompdf/dompdf` (composer) | 3.1.6 | assets/dompdf/VERSION; Upstream-Tag v3.1.6 dateigleich (src/) | 20 GHSA; neueste 6 (CVE-2026-55554/-55555/-56722/-59941/-59942/-59943, u. a. GHSA-cx96-42px-69fm Local File Read via SVG, GHSA-wvh6-f5jh-8gw4 Chroot-Bypass): alle <3.1.6, Fix 3.1.6; übrige <=2.0.4 | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `dompdf/php-font-lib` (composer) | 1.0.2 | THIRD-PARTY-NOTICES / DOC/assets/README.md | keine | nein | unbedenklich (keine Advisories) |
| `dompdf/php-svg-lib` (composer) | 1.0.2 | THIRD-PARTY-NOTICES / DOC/assets/README.md | Nur Packagist: PKSA-65p7-jdhh-nmhv / CVE-2023-50252 (<=0.5.0); in der GHSA-Datenbank unter keinem Paketnamen dieses Pakets | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `masterminds/html5` (composer) | 2.13.0 | THIRD-PARTY-NOTICES / DOC/assets/README.md | Nur Packagist: PKSA-cnsr-z4mf-dxg5, PKSA-hwqc-tm2g-7g35 (<=2.11.0) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `sabberworm/php-css-parser` (composer) | 9.5.0 | THIRD-PARTY-NOTICES / DOC/assets/README.md | GHSA-phrq-v4q2-hmq6 / CVE-2020-13756 (Zweige 1.x–8.3.0, Fix 8.3.1) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `firebase/php-jwt` (composer) | 7.3.1 | THIRD-PARTY-NOTICES | GHSA-h533-5v22-8vcp (<2.0.0), GHSA-8xf4-w7qw-pjjw / CVE-2021-46743 (<6.0.0), GHSA-2x45-7fc3-mxwq / CVE-2025-45769 (<7.0.0) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `directorytree/ldaprecord` (composer) | 4.1.4 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `robthree/twofactorauth` (composer) | 3.0.3 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `bacon/bacon-qr-code` (composer) | 3.1.1 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `dasprid/enum` (composer) | 1.0.7 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `lbuchs/webauthn` (composer) | 2.2.0 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `symfony/mailer` (composer) | 8.2.2 | THIRD-PARTY-NOTICES; Upstream-Tag v8.2.2 dateigleich | GHSA-xx3c-qf5g-hc39 / CVE-2026-45068 (8.x <8.0.12). Nur Packagist (Repo-Advisories, noch ohne GHSA): CVE-2026-149610, CVE-2026-151733 (8.2.0–<8.2.2), CVE-2026-133751, CVE-2026-133755 (<8.1.12) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `symfony/mime` (composer) | 8.2.2 | THIRD-PARTY-NOTICES; Upstream-Tag v8.2.2 dateigleich | GHSA-qpmx-3rfj-7rhv / CVE-2026-45067, GHSA-vqc8-7275-q272 / CVE-2026-45070 (8.x <8.0.12), GHSA-xhh6-956q-4q69 (4.3.x). Nur Packagist: CVE-2026-149604/-149605/-149606/-149607/-149608 (8.2.0–<8.2.2) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `egulias/email-validator` (composer) | 4.0.5 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `doctrine/lexer` (composer) | 3.0.3 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `teamtnt/tntsearch` (composer) | 5.4.0 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `league/commonmark` (composer) | 2.11.5 | THIRD-PARTY-NOTICES / VendorRegistry | 18 GHSA; jüngste GHSA-97jj-33gv-5xf9, GHSA-3q6v-r5mr-hxv8 (<2.10.2), GHSA-8rr7-cvq3-gmfh (<2.10.0). Nur Packagist: CVE-2026-149507 (<=2.10.8), CVE-2026-136615, CVE-2026-147646 (<2.10.8), PKSA-pfdn-kcbw-n4m7 (<2.11.1) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `league/config` (composer) | 1.2.0 | THIRD-PARTY-NOTICES / VendorRegistry | keine | nein | unbedenklich (keine Advisories) |
| `dflydev/dot-access-data` (composer) | 3.0.3 | THIRD-PARTY-NOTICES / VendorRegistry | keine | nein | unbedenklich (keine Advisories) |
| `nette/schema` (composer) | 1.4.0 | THIRD-PARTY-NOTICES / VendorRegistry | keine | nein | unbedenklich (keine Advisories) |
| `nette/utils` (composer) | 4.1.7 | THIRD-PARTY-NOTICES / VendorRegistry | keine | nein | unbedenklich (keine Advisories) |
| `melbahja/seo` (composer) | 3.1.0 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `poliander/cron` (composer) | 3.4.0 | assets/cron/composer.json | keine | nein | unbedenklich (keine Advisories) |
| `symfony/translation` (composer) | 8.2.2 | THIRD-PARTY-NOTICES | GHSA-f75p-x5vm-83qp (2.0.x <2.0.17) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `symfony/yaml` (composer) | 8.2.2 | THIRD-PARTY-NOTICES; Upstream-Tag v8.2.2 dateigleich | GHSA-2v3c-qxhr-7vpv / CVE-2026-109413 (8.x <8.1.6), GHSA-c2p3-7m5p-cv8x, GHSA-4qpc-3hr4-r2p4, GHSA-9frc-8383-795m (8.x <8.0.12), Alt-Advisories 2.x. Nur Packagist: CVE-2026-123792 (8.1.x <8.1.11) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `symfony/event-dispatcher` (composer) | 8.2.1 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `nesbot/carbon` (composer) | 3.17.0 | THIRD-PARTY-NOTICES; Upstream-Tag 3.17.0 dateigleich (src/) | GHSA-2v85-79j8-g549 / CVE-2026-141398, GHSA-5m4p-gmwq-gpww / CVE-2026-140253 (<3.15.2), GHSA-j3f9-p6hm-5w6q / CVE-2025-22145 (3.x <3.8.4). Nur Packagist: PKSA-b3p7-s4gx-q5h5, PKSA-nd2j-dhbc-377c (<3.17.0) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `symfony/clock` (composer) | 8.2.0 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `symfony/service-contracts` (composer) | 3.8.1 | THIRD-PARTY-NOTICES (symfony/contracts) | keine | nein | unbedenklich (keine Advisories) |
| `symfony/translation-contracts` (composer) | 3.8.1 | THIRD-PARTY-NOTICES (symfony/contracts) | keine | nein | unbedenklich (keine Advisories) |
| `symfony/event-dispatcher-contracts` (composer) | 3.8.1 | THIRD-PARTY-NOTICES (symfony/contracts) | keine | nein | unbedenklich (keine Advisories) |
| `symfony/http-client-contracts` (composer) | 3.8.1 | THIRD-PARTY-NOTICES (symfony/contracts) | keine | nein | unbedenklich (keine Advisories) |
| `symfony/deprecation-contracts` (composer) | 3.8.1 | THIRD-PARTY-NOTICES (symfony/contracts) | keine | nein | unbedenklich (keine Advisories) |
| `symfony/contracts` (composer) | 3.8.1 | THIRD-PARTY-NOTICES (Meta-Paket) | keine | nein | unbedenklich (keine Advisories) |
| `symfony/polyfill-mbstring` (composer) | 1.44.1 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `symfony/polyfill-ctype` (composer) | 1.37.0 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `symfony/polyfill-intl-idn` (composer) | 1.43.0 | THIRD-PARTY-NOTICES | GHSA-2xf4-cg6j-vhgq / CVE-2026-46644 (1.17.1–<1.38.1) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `symfony/polyfill-intl-normalizer` (composer) | 1.43.0 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `psr/log` (composer) | 3.0.2 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `psr/container` (composer) | 2.0.2 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `psr/event-dispatcher` (composer) | 1.0.0 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `psr/clock` (composer) | 1.0.0 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `psr/simple-cache` (composer) | 3.0.0 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `@tabler/core` (npm) | 1.8.6 | Banner tabler.min.js | keine | nein | unbedenklich (keine Advisories) |
| `@tabler/icons-webfont` (npm) | 3.62.0 | Banner tabler-icons.min.css | keine | nein | unbedenklich (keine Advisories) |
| `bootstrap` (npm) | 5.3.8 | VERSION in tabler.min.js | 17 GHSA, alle 2.x–4.x bzw. 6.0.0-alpha.1 (GHSA-pj28-6c95-2682, GHSA-hhp5-vh47-5858); GHSA-q58r-hwc8-rm9j / CVE-2025-1647 nur 3.4.1 | nein | unbedenklich (kein Advisory für 5.x) |
| `@popperjs/core` (npm) | 2.11.8 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `photoswipe` (npm) | 5.4.4 | Banner photoswipe.esm.min.js | keine | nein | unbedenklich (keine Advisories) |
| `dompurify` (npm) | 3.5.2 | Banner purify.min.js | 41 GHSA (1 zurückgezogen); jüngste GHSA-hrxw-jjj6-2g2j / CVE-2026-144292 (<3.5.0), GHSA-qm7q-q8h9-jg8q (<3.4.18), GHSA-c6gr-qvv4-5v3f, GHSA-cg2g-xh64-v4q7, GHSA-mrv2-3pqr-j5jr (<3.4.17); GHSA-94h2-9755-qfgp ohne Fix-Grenze ist als Duplikat zurückgezogen (<3.4.18) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `suneditor` (npm) | 3.4.3 | THIRD-PARTY-NOTICES; SHA-256 = npm-Tarball 3.4.3 | GHSA-w93q-cq9w-58p7 / CVE-2026-54606 (3.0.0–<3.1.4), GHSA-6rf4-v2fh-m6p4 / CVE-2026-59167 (<2.47.11) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `@editorjs/editorjs` (npm) | 2.31.7 | version in editorjs.umd.js | GHSA-6mvj-2569-3mcm / CVE-2022-23474 (<2.26.0) | nein | unbedenklich (alle Advisories in älteren Versionen behoben) |
| `@editorjs/paragraph` (npm) | 2.11.10 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/header` (npm) | 2.8.9 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/list` (npm) | 2.0.9 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/image` (npm) | 2.10.3 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/quote` (npm) | 2.7.6 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/code` (npm) | 2.9.4 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/table` (npm) | 2.4.6 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `@coolbytes/editorjs-delimiter` (npm) | 1.0.4 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/embed` (npm) | 2.8.0 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/link` (npm) | 2.6.2 | THIRD-PARTY-NOTICES (lokal gebaut, Basis ca. 2.6.2) | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/attaches` (npm) | 1.3.2 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/warning` (npm) | 1.4.1 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `editorjs-alert` (npm) | 1.1.4 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/raw` (npm) | 2.5.1 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/inline-code` (npm) | 1.5.2 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/underline` (npm) | 1.2.1 | THIRD-PARTY-NOTICES (lokal angepasst) | keine | nein | unbedenklich (keine Advisories) |
| `@sotaproject/strikethrough` (npm) | 1.0.1 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `editorjs-text-color-plugin` (npm) | 2.0.4 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `@iizotikov/editor-js-tg-spoiler` (npm) | 1.0.6 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `@coolbytes/editorjs-anchor` (npm) | 1.0.8 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `editorjs-text-alignment-blocktune` (npm) | 1.0.3 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `editorjs-indent-tune` (npm) | 1.4.4 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `@editorjs/text-variant-tune` (npm) | 1.0.3 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `editorjs-collapsible-block` (npm) | 1.0.1 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `editorjs-undo` (npm) | 2.0.28 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |
| `editorjs-drag-drop` (npm) | 1.1.16 | THIRD-PARTY-NOTICES | keine | nein | unbedenklich (keine Advisories) |

## Grenzen

- Ausgewertet sind die geprüften GitHub-Advisories (`github-reviewed`). Ungeprüfte Einträge (`unreviewed`) tragen in der Regel kein Paket und lassen sich nicht nach Paketversion abgleichen.
- Lokal angepasste bzw. lokal gebaute Editor.js-Tools (list, image, quote, code, embed, link ≈ 2.6.2, attaches, raw, underline, delimiter), `lbuchs/webauthn` 2.2.0 und `melbahja/seo` 3.1.0 sind unter ihrer Basisversion abgeglichen; für keines dieser Pakete gibt es in irgendeiner Version ein Advisory.
- `symfony/polyfill` (Meta-Paket) 1.17.1–<1.38.1 ist von GHSA-2xf4-cg6j-vhgq betroffen; gebündelt ist aber nur `symfony/polyfill-intl-idn` 1.43.0 (behoben).
- Die Symfony-Advisories, die nur bei Packagist stehen (Repository-Advisories, CVE-2026-149604 … -151733), haben noch keinen GHSA-Eintrag; sie sind ab 8.2.2 behoben.

## Empfehlung F8-2

Gegencheck gegen die GitHub-Advisory-Datenbank erledigt, ohne Treffer: **keine Änderung** an den Bundles für 4.3.6. Der Hinweis in AUDIT-4.3.6 (Abfrage per `gh api` gesperrt) kann um „Gegencheck über den Datenbestand `github/advisory-database` vom 28.12.2026: ohne Treffer“ ergänzt werden.
