# 365CMS – Lizenz und Drittanbieter-Komponenten

365CMS – Copyright (C) 2026 Andreas Hepp / PhinIT (PS-easyIT, phinit.de)

This program is free software: you can redistribute it and/or modify it under the terms of the GNU Affero General
Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any
later version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU Affero General Public License for more
details. You should have received a copy of the GNU Affero General Public License along with this program (`LICENSE`).
If not, see <https://www.gnu.org/licenses/>.

**Lizenz von 365CMS:** GNU Affero General Public License, Version 3 oder später (`AGPL-3.0-or-later`), Volltext in
[`LICENSE`](LICENSE). Das gilt für alle Dateien von 365CMS selbst einschließlich des Standard-Themes `cms-default` und
des Plugins `cms-importer`. Die unten aufgeführten Komponenten Dritter behalten ihre eigene Lizenz; sie liegen
unverändert oder mit gekennzeichneten Anpassungen bei.

## Warum AGPL-3.0

365CMS bindet `poliander/cron` ein, das unter `GPL-3.0-or-later` steht. Ein Gesamtwerk, das GPL-3.0-Code enthält, darf
nur unter GPL-3.0-kompatiblen Bedingungen weitergegeben werden. AGPL-3.0 ist nach GPL-3.0 §13 mit GPL-3.0 verbindbar.
Alle übrigen Lizenzen der Komponenten (MIT, BSD-2-/BSD-3-Clause, ISC, Apache-2.0, MPL-2.0 als Alternative bei DOMPurify,
LGPL-2.1/-3.0, SIL OFL 1.1, Bitstream-Vera-Lizenz) sind mit (A)GPL-3.0 vereinbar.

## Was das für Betreiber und Weitergabe bedeutet

- **Nutzung, Änderung, Weitergabe, auch kommerziell:** erlaubt, solange der Quellcode unter derselben Lizenz mitgegeben
  oder angeboten wird und alle Lizenz- und Copyright-Hinweise erhalten bleiben (AGPL §§ 4–6).
- **Betrieb einer geänderten Fassung als Website (AGPL § 13):** Wer 365CMS ändert und die geänderte Fassung Nutzern über
  ein Netzwerk anbietet, muss diesen Nutzern den Quellcode der geänderten Fassung zugänglich machen (z. B. Link auf ein
  öffentliches Repository). Für den Betrieb der unveränderten Fassung genügt der Verweis auf dieses Repository.
- **Komponenten Dritter:** Deren Lizenztexte liegen bei (Spalte *Lizenztext*) und dürfen nicht entfernt werden.
  LGPL-Komponenten (HTMLPurifier, Dompdf) liegen als Quelltext vor und lassen sich durch geänderte Fassungen ersetzen.
  Für `dompdf/php-svg-lib` (LGPL-3.0) gilt ergänzend der GPL-3.0-Text in `licenses/poliander-cron.txt`.
- **Angepasste Komponenten:** Lokal geänderte Dateien sind in `DOC/assets/README.md` (Spalte *Runtime-Stand*,
  „lokal angepasst“) aufgeführt, darunter `poliander/cron` (`CronExpression.php`), `lbuchs/webauthn` (`WebAuthn.php`),
  `melbahja/seo` und mehrere Editor.js-Tools. Die Änderungen stehen unter der Lizenz der jeweiligen Komponente.

Frühere Versionen bis einschließlich 4.2.0 wurden mit anderen Lizenzangaben veröffentlicht (Wurzel: MIT, `CMS/LICENSE`:
„365CMS License (Source-Available, No-Resale)“). Für bereits bezogene Kopien dieser Versionen gelten deren Bedingungen
weiter; ab dieser Fassung gilt `AGPL-3.0-or-later`.

## Komponenten

Pfade relativ zu `CMS/`. `assets/css/`, `assets/js/`, `assets/images/` und `assets/autoload.php` sind Teil von 365CMS (AGPL-3.0-or-later). Versionen und Upstream-Stand: [DOC/assets/README.md](../DOC/assets/README.md).

| Komponente | Pfad | Version | Lizenz | Lizenztext | Quelle |
|---|---|---|---|---|---|
| `@tabler/core` | `assets/tabler/` | 1.6.1 | MIT | `licenses/tabler.txt`, `licenses/bootstrap.txt`, `licenses/popper.txt` | [github.com/tabler/tabler](https://github.com/tabler/tabler) |
| `@tabler/icons-webfont` | `assets/tabler-icons/` | 3.48.0 | MIT | `licenses/tabler-icons.txt` | [github.com/tabler/tabler-icons](https://github.com/tabler/tabler-icons) |
| `photoswipe` | `assets/photoswipe/` | 5.4.4 | MIT | `licenses/photoswipe.txt` | [github.com/dimsemenov/PhotoSwipe](https://github.com/dimsemenov/PhotoSwipe) |
| `dompurify` | `assets/dompurify/` | 3.5.0 | Apache-2.0 / MPL-2.0 | `assets/dompurify/LICENSE` | [github.com/cure53/DOMPurify](https://github.com/cure53/DOMPurify) |
| `suneditor` | `assets/suneditor/` | 3.4.3 | MIT | `licenses/suneditor.txt` | [github.com/JiHong88/suneditor](https://github.com/JiHong88/suneditor) |
| `firebase/php-jwt` | `assets/php-jwt/` | 7.2.1 | BSD-3-Clause | `licenses/php-jwt.txt` | [github.com/googleapis/php-jwt](https://github.com/googleapis/php-jwt) |
| `directorytree/ldaprecord` | `assets/ldaprecord/` | 4.0.8 | MIT | `licenses/ldaprecord.txt` | [github.com/DirectoryTree/LdapRecord](https://github.com/DirectoryTree/LdapRecord) |
| `robthree/twofactorauth` | `assets/twofactorauth/` | 3.0.3 | MIT | `licenses/twofactorauth.txt` | [github.com/RobThree/TwoFactorAuth](https://github.com/RobThree/TwoFactorAuth) |
| `bacon/bacon-qr-code` | `assets/bacon-qr-code/` | 3.1.1 | BSD-2-Clause | `assets/bacon-qr-code/LICENSE` | [github.com/Bacon/BaconQrCode](https://github.com/Bacon/BaconQrCode) |
| `dasprid/enum` | `assets/dasprid-enum/` | 1.0.7 | BSD-2-Clause | `assets/dasprid-enum/LICENSE` | [github.com/DASPRiD/Enum](https://github.com/DASPRiD/Enum) |
| `lbuchs/webauthn` | `assets/webauthn/` | 2.2.0 (lokal angepasst) | MIT | `licenses/webauthn.txt` | [github.com/lbuchs/WebAuthn](https://github.com/lbuchs/WebAuthn) |
| `symfony/mailer` | `assets/mailer/` | 8.1.12 | MIT | `assets/mailer/LICENSE` | [github.com/symfony/mailer](https://github.com/symfony/mailer) |
| `symfony/mime` | `assets/mime/` | 8.1.10 | MIT | `assets/mime/LICENSE` | [github.com/symfony/mime](https://github.com/symfony/mime) |
| `egulias/email-validator` | `assets/egulias-email-validator/` | 4.0.4 | MIT | `assets/egulias-email-validator/LICENSE` | [github.com/egulias/EmailValidator](https://github.com/egulias/EmailValidator) |
| `doctrine/lexer` | `assets/doctrine-lexer/` | 3.0.3 | MIT | `assets/doctrine-lexer/LICENSE` | [github.com/doctrine/lexer](https://github.com/doctrine/lexer) |
| `teamtnt/tntsearch` | `assets/tntsearchsrc/`, `assets/tntsearchhelper/` | 5.3.0 | MIT | `licenses/tntsearch.txt` | [github.com/teamtnt/tntsearch](https://github.com/teamtnt/tntsearch) |
| `league/commonmark` | `assets/commonmark/commonmark.php` | 2.10.7 | BSD-3-Clause | `assets/commonmark/LICENSE` | [github.com/thephpleague/commonmark](https://github.com/thephpleague/commonmark) |
| `league/config` | `assets/commonmark/commonmark.php` | 1.2.0 | BSD-3-Clause | `assets/commonmark/LICENSE` | [github.com/thephpleague/config](https://github.com/thephpleague/config) |
| `dflydev/dot-access-data` | `assets/commonmark/commonmark.php` | 3.0.3 | MIT | `assets/commonmark/LICENSE` | [github.com/dflydev/dflydev-dot-access-data](https://github.com/dflydev/dflydev-dot-access-data) |
| `nette/schema` | `assets/commonmark/commonmark.php` | 1.4.0 | BSD-3-Clause (gewählt; auch GPL-2.0/GPL-3.0) | `assets/commonmark/LICENSE` | [github.com/nette/schema](https://github.com/nette/schema) |
| `nette/utils` | `assets/commonmark/commonmark.php` | 4.1.6 | BSD-3-Clause (gewählt; auch GPL-2.0/GPL-3.0) | `assets/commonmark/LICENSE` | [github.com/nette/utils](https://github.com/nette/utils) |
| `melbahja/seo` | `assets/melbahja-seo/` | 3.0.3 | MIT | `assets/melbahja-seo/LICENSE` | [github.com/melbahja/seo](https://github.com/melbahja/seo) |
| `ezyang/htmlpurifier` | `assets/htmlpurifier/` | 4.19.0 | LGPL-2.1-or-later | `licenses/htmlpurifier.txt` | [github.com/ezyang/htmlpurifier](https://github.com/ezyang/htmlpurifier) |
| `poliander/cron` | `assets/cron/` | 3.3.1 | GPL-3.0-or-later | `licenses/poliander-cron.txt` | [github.com/poliander/cron](https://github.com/poliander/cron) |
| `symfony/translation` | `assets/translation/` | 8.1.5 | MIT | `assets/translation/LICENSE` | [github.com/symfony/translation](https://github.com/symfony/translation) |
| `symfony/yaml` | `assets/yaml/` | 8.1.11 | MIT | `assets/yaml/LICENSE` | [github.com/symfony/yaml](https://github.com/symfony/yaml) |
| `symfony/ai-platform` | `assets/ai-platform/` | 0.14.1 | MIT | `assets/ai-platform/LICENSE` | [github.com/symfony/ai-platform](https://github.com/symfony/ai-platform) |
| `symfony/serializer` | `assets/serializer/` | 8.1.12 | MIT | `assets/serializer/LICENSE` | [github.com/symfony/serializer](https://github.com/symfony/serializer) |
| `symfony/property-info` | `assets/property-info/` | 8.1.8 | MIT | `assets/property-info/LICENSE` | [github.com/symfony/property-info](https://github.com/symfony/property-info) |
| `symfony/property-access` | `assets/property-access/` | 8.1.4 | MIT | `assets/property-access/LICENSE` | [github.com/symfony/property-access](https://github.com/symfony/property-access) |
| `symfony/type-info` | `assets/type-info/` | 8.1.8 | MIT | `assets/type-info/LICENSE` | [github.com/symfony/type-info](https://github.com/symfony/type-info) |
| `symfony/uid` | `assets/uid/` | 8.1.8 | MIT | `assets/uid/LICENSE` | [github.com/symfony/uid](https://github.com/symfony/uid) |
| `symfony/string` | `assets/string/` | 8.1.7 | MIT | `assets/string/LICENSE` | [github.com/symfony/string](https://github.com/symfony/string) |
| `symfony/event-dispatcher` | `assets/event-dispatcher/` | 8.1.5 | MIT | `assets/event-dispatcher/LICENSE` | [github.com/symfony/event-dispatcher](https://github.com/symfony/event-dispatcher) |
| `oskarstark/enum-helper` | `assets/oskarstark-enum-helper/` | 1.8.4 | MIT | `assets/oskarstark-enum-helper/LICENSE` | [github.com/OskarStark/enum-helper](https://github.com/OskarStark/enum-helper) |
| `phpdocumentor/reflection-common` | `assets/phpdocumentor-reflection-common/` | 2.2.0 | MIT | `assets/phpdocumentor-reflection-common/LICENSE` | [github.com/phpDocumentor/ReflectionCommon](https://github.com/phpDocumentor/ReflectionCommon) |
| `phpdocumentor/reflection-docblock` | `assets/phpdocumentor-reflection-docblock/` | 5.6.7 | MIT | `assets/phpdocumentor-reflection-docblock/LICENSE` | [github.com/phpDocumentor/ReflectionDocBlock](https://github.com/phpDocumentor/ReflectionDocBlock) |
| `phpdocumentor/type-resolver` | `assets/phpdocumentor-type-resolver/` | 1.12.0 | MIT | `assets/phpdocumentor-type-resolver/LICENSE` | [github.com/phpDocumentor/TypeResolver](https://github.com/phpDocumentor/TypeResolver) |
| `phpstan/phpdoc-parser` | `assets/phpstan-phpdoc-parser/` | 2.3.5 | MIT | `assets/phpstan-phpdoc-parser/LICENSE` | [github.com/phpstan/phpdoc-parser](https://github.com/phpstan/phpdoc-parser) |
| `webmozart/assert` | `assets/webmozart-assert/` | 1.12.1 | MIT | `assets/webmozart-assert/LICENSE` | [github.com/webmozarts/assert](https://github.com/webmozarts/assert) |
| `doctrine/deprecations` | `assets/doctrine-deprecations/` | 1.1.6 | MIT | `assets/doctrine-deprecations/LICENSE` | [github.com/doctrine/deprecations](https://github.com/doctrine/deprecations) |
| `nesbot/carbon` | `assets/Carbon/` | 3.15.2 | MIT | `licenses/carbon.txt` | [github.com/CarbonPHP/carbon](https://github.com/CarbonPHP/carbon) |
| `symfony/clock` | `assets/clock/` | 8.1.0 | MIT | `assets/clock/LICENSE` | [github.com/symfony/clock](https://github.com/symfony/clock) |
| `symfony/contracts (service, translation, event-dispatcher, http-client, deprecation)` | `assets/symfony-contracts/` | 3.6.1 | MIT | `assets/symfony-contracts/LICENSE` | [github.com/symfony/contracts](https://github.com/symfony/contracts) |
| `symfony/polyfill-mbstring` | `assets/polyfill-mbstring/` | 1.43.0 | MIT | `assets/polyfill-mbstring/LICENSE` | [github.com/symfony/polyfill-mbstring](https://github.com/symfony/polyfill-mbstring) |
| `symfony/polyfill-ctype` | `assets/polyfill-ctype/` | 1.37.0 | MIT | `assets/polyfill-ctype/LICENSE` | [github.com/symfony/polyfill-ctype](https://github.com/symfony/polyfill-ctype) |
| `symfony/polyfill-intl-idn` | `assets/polyfill-intl-idn/` | 1.43.0 | MIT | `assets/polyfill-intl-idn/LICENSE` | [github.com/symfony/polyfill-intl-idn](https://github.com/symfony/polyfill-intl-idn) |
| `symfony/polyfill-intl-normalizer` | `assets/polyfill-intl-normalizer/` | 1.43.0 | MIT | `assets/polyfill-intl-normalizer/LICENSE` | [github.com/symfony/polyfill-intl-normalizer](https://github.com/symfony/polyfill-intl-normalizer) |
| `symfony/polyfill-intl-grapheme` | `assets/polyfill-intl-grapheme/` | 1.43.0 | MIT | `assets/polyfill-intl-grapheme/LICENSE` | [github.com/symfony/polyfill-intl-grapheme](https://github.com/symfony/polyfill-intl-grapheme) |
| `symfony/polyfill-uuid` | `assets/polyfill-uuid/` | 1.43.0 | MIT | `assets/polyfill-uuid/LICENSE` | [github.com/symfony/polyfill-uuid](https://github.com/symfony/polyfill-uuid) |
| `psr/log` | `assets/psr/Log/` | 3.0.2 | MIT | `assets/psr/Log/LICENSE` | [github.com/php-fig/log](https://github.com/php-fig/log) |
| `psr/container` | `assets/psr/Container/` | 2.0.2 | MIT | `assets/psr/Container/LICENSE` | [github.com/php-fig/container](https://github.com/php-fig/container) |
| `psr/event-dispatcher` | `assets/psr/EventDispatcher/` | 1.0.0 | MIT | `assets/psr/EventDispatcher/LICENSE` | [github.com/php-fig/event-dispatcher](https://github.com/php-fig/event-dispatcher) |
| `psr/clock` | `assets/psr/Clock/` | 1.0.0 | MIT | `assets/psr/Clock/LICENSE` | [github.com/php-fig/clock](https://github.com/php-fig/clock) |
| `psr/simple-cache` | `assets/psr/SimpleCache/` | 3.0.0 | MIT | `assets/psr/SimpleCache/LICENSE.md` | [github.com/php-fig/simple-cache](https://github.com/php-fig/simple-cache) |
| `@editorjs/editorjs` | `assets/editorjs/editorjs.umd.js` | 2.31.7 | Apache-2.0 | `licenses/editorjs.txt` | [github.com/codex-team/editor.js](https://github.com/codex-team/editor.js) |
| `@editorjs/paragraph` | `assets/editorjs/paragraph.umd.js` | 2.11.7 | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/paragraph](https://github.com/editor-js/paragraph) |
| `@editorjs/header` | `assets/editorjs/header.umd.js` | 2.8.8 | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/header](https://github.com/editor-js/header) |
| `@editorjs/list` | `assets/editorjs/editorjs-list.umd.js` | 2.0.9 (lokal angepasst) | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/list](https://github.com/editor-js/list) |
| `@editorjs/image` | `assets/editorjs/image.umd.js` | 2.10.3 (lokal angepasst, ohne `new Function`) | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/image](https://github.com/editor-js/image) |
| `@editorjs/quote` | `assets/editorjs/quote.umd.js` | 2.7.6 (lokal angepasst) | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/quote](https://github.com/editor-js/quote) |
| `@editorjs/code` | `assets/editorjs/code.umd.js` | 2.9.4 (lokal angepasst) | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/code](https://github.com/editor-js/code) |
| `@editorjs/table` | `assets/editorjs/table.umd.js` | 2.4.5 | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/table](https://github.com/editor-js/table) |
| `@coolbytes/editorjs-delimiter` | `assets/editorjs/delimiter.umd.js` | 1.0.4 (lokal angepasst: Standard-Linienbreite 35 statt 25) | MIT | `licenses/editorjs-plugins.txt` | [github.com/CoolBytesIN/editorjs-delimiter](https://github.com/CoolBytesIN/editorjs-delimiter) |
| `@editorjs/embed` | `assets/editorjs/embed.umd.js` | 2.8.0 (lokal angepasst) | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/embed](https://github.com/editor-js/embed) |
| `@editorjs/link` | `assets/editorjs/link.umd.js` | lokal gebaut (Basis ≈ 2.6.2, nicht exakt zuordenbar, ohne `new Function`) | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/link](https://github.com/editor-js/link) |
| `@editorjs/attaches` | `assets/editorjs/attaches.umd.js` | 1.3.2 (lokal angepasst, ohne `new Function`) | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/attaches](https://github.com/editor-js/attaches) |
| `@editorjs/warning` | `assets/editorjs/warning.umd.js` | 1.4.1 | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/warning](https://github.com/editor-js/warning) |
| `editorjs-alert` | `assets/editorjs/alert.umd.js` | 1.1.4 | MIT | `licenses/editorjs-plugins.txt` | [github.com/vishaltelangre/editorjs-alert](https://github.com/vishaltelangre/editorjs-alert) |
| `@editorjs/raw` | `assets/editorjs/raw.umd.js` | 2.5.1 (lokal angepasst) | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/raw](https://github.com/editor-js/raw) |
| `@editorjs/inline-code` | `assets/editorjs/inline-code.umd.js` | 1.5.2 | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/inline-code](https://github.com/editor-js/inline-code) |
| `@editorjs/underline` | `assets/editorjs/underline.umd.js` | 1.2.1 (lokal angepasst) | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/underline](https://github.com/editor-js/underline) |
| `@sotaproject/strikethrough` | `assets/editorjs/strikethrough.umd.js` | 1.0.1 | MIT | `licenses/editorjs-plugins.txt` | [github.com/sotaproject/strikethrough](https://github.com/sotaproject/strikethrough) |
| `editorjs-hyperlink` | `assets/editorjs/hyperlink.umd.js` | lokal gebaut (Basis ≈ 1.0.6, nicht exakt zuordenbar) | MIT | `licenses/editorjs-plugins.txt` | [github.com/trinhtam/editorjs-hyperlink](https://github.com/trinhtam/editorjs-hyperlink) |
| `editorjs-text-color-plugin` | `assets/editorjs/text-color.umd.js` | 2.0.4 | MIT | `licenses/editorjs-plugins.txt` | [github.com/flaming-cl/editorjs-text-color-plugin](https://github.com/flaming-cl/editorjs-text-color-plugin) |
| `@iizotikov/editor-js-tg-spoiler` | `assets/editorjs/spoiler.umd.js` | 1.0.6 | MIT | `licenses/editorjs-plugins.txt` | [github.com/izotikov/editor-js-tg-spoiler](https://github.com/izotikov/editor-js-tg-spoiler) |
| `@coolbytes/editorjs-anchor` | `assets/editorjs/anchor.umd.js` | 1.0.8 | MIT | `licenses/editorjs-plugins.txt` | [github.com/CoolBytesIN/editorjs-anchor](https://github.com/CoolBytesIN/editorjs-anchor) |
| `editorjs-text-alignment-blocktune` | `assets/editorjs/alignment-tune.umd.js` | 1.0.3 | MIT | `licenses/editorjs-plugins.txt` | [github.com/kaaaaaaaaaaai/editorjs-alignment-blocktune](https://github.com/kaaaaaaaaaaai/editorjs-alignment-blocktune) |
| `editorjs-indent-tune` | `assets/editorjs/indent-tune.umd.js` | 1.4.4 | MIT | `licenses/editorjs-plugins.txt` | [github.com/sebmeister2077/editorjs-indent-tune](https://github.com/sebmeister2077/editorjs-indent-tune) |
| `@editorjs/text-variant-tune` | `assets/editorjs/text-variant-tune.umd.js` | 1.0.3 | MIT | `licenses/editorjs-plugins.txt` | [github.com/editor-js/text-variant-tune](https://github.com/editor-js/text-variant-tune) |
| `editorjs-collapsible-block` | `assets/editorjs/accordion.umd.js` | 1.0.1 | MIT | `licenses/editorjs-plugins.txt` | [github.com/sebmeister2077/editorjs-accordion](https://github.com/sebmeister2077/editorjs-accordion) |
| `editorjs-undo` | `assets/editorjs/undo.umd.js` | 2.0.28 | MIT | `licenses/editorjs-plugins.txt` | [github.com/kommitters/editorjs-undo](https://github.com/kommitters/editorjs-undo) |
| `editorjs-drag-drop` | `assets/editorjs/drag-drop.umd.js` | 1.1.16 | MIT | `licenses/editorjs-plugins.txt` | [github.com/kommitters/editorjs-drag-drop](https://github.com/kommitters/editorjs-drag-drop) |
| `dompdf/dompdf` | `vendor/dompdf/dompdf/dompdf/` | 3.1.6 | LGPL-2.1 | `vendor/dompdf/dompdf/dompdf/LICENSE.LGPL` | [github.com/dompdf/dompdf](https://github.com/dompdf/dompdf) |
| `dompdf/php-font-lib` | `vendor/dompdf/dompdf/php-font-lib/` | 1.0.2 | LGPL-2.1-or-later | `vendor/dompdf/dompdf/php-font-lib/LICENSE` | [github.com/dompdf/php-font-lib](https://github.com/dompdf/php-font-lib) |
| `dompdf/php-svg-lib` | `vendor/dompdf/dompdf/php-svg-lib/` | 1.0.2 | LGPL-3.0-or-later | `vendor/dompdf/dompdf/php-svg-lib/LICENSE` | [github.com/dompdf/php-svg-lib](https://github.com/dompdf/php-svg-lib) |
| `masterminds/html5` | `vendor/dompdf/masterminds/html5/` | 2.11.0 | MIT | `vendor/dompdf/masterminds/html5/LICENSE.txt` | [github.com/Masterminds/html5-php](https://github.com/Masterminds/html5-php) |
| `sabberworm/php-css-parser` | `vendor/dompdf/sabberworm/php-css-parser/` | 9.5.0 | MIT | `vendor/dompdf/sabberworm/php-css-parser/LICENSE` | [github.com/MyIntervals/PHP-CSS-Parser](https://github.com/MyIntervals/PHP-CSS-Parser) |
| Bootstrap (in `tabler.min.js`) | `assets/tabler/js/` | 5.3.8 | MIT | `licenses/bootstrap.txt` | [github.com/twbs/bootstrap](https://github.com/twbs/bootstrap) |
| Popper (in `tabler.min.js`) | `assets/tabler/js/` | 2.11.8 | MIT | `licenses/popper.txt` | [github.com/floating-ui/floating-ui](https://github.com/floating-ui/floating-ui) |
| Schrift Inter | `assets/fonts/inter/` | – | OFL-1.1 | `assets/fonts/inter/LICENSE` | [github.com/rsms/inter](https://github.com/rsms/inter) |
| Schrift JetBrains Mono | `assets/fonts/jetbrains-mono/` | – | OFL-1.1 | `assets/fonts/jetbrains-mono/LICENSE` | [github.com/JetBrains/JetBrainsMono](https://github.com/JetBrains/JetBrainsMono) |
| Schrift Source Serif 4 | `assets/fonts/source-serif-4/` | – | OFL-1.1 | `assets/fonts/source-serif-4/LICENSE` | [github.com/adobe-fonts/source-serif](https://github.com/adobe-fonts/source-serif) |
| DejaVu-Schriften (Dompdf) | `vendor/dompdf/dompdf/dompdf/lib/fonts/` | 2.37 | Bitstream Vera / Arev, DejaVu-Änderungen gemeinfrei | `licenses/dompdf-dejavu-fonts.txt` | [github.com/dejavu-fonts/dejavu-fonts](https://github.com/dejavu-fonts/dejavu-fonts) |
| Adobe Core-14 AFM (Dompdf) | `vendor/dompdf/dompdf/dompdf/lib/fonts/*.afm` | – | Adobe AFM-Lizenz (Hinweis in jeder Datei) | `vendor/dompdf/dompdf/dompdf/lib/fonts/mustRead.html` | – |
