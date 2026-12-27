<?php
/**
 * Inventar für /admin/monitor-assets: gebündelte Fremdbibliotheken und eigene Editor.js-Module.
 * Die Versionen müssen DOC/assets/README.md entsprechen (TESTS/asset-inventory); DOC/ wird nicht ausgeliefert.
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

if (!defined('ABSPATH')) {
    exit;
}

final class AssetInventory
{
    private const CMS_REPOSITORY = 'https://github.com/PS-PhinIT/365CMS.DE';

    /** Name, Pfad unter CMS/assets/, Version, Repository, Kategorie, Lizenz, Website, Zweck */
    private const LIBRARIES = [
        ['@tabler/core', 'tabler/', '1.8.6', 'https://github.com/tabler/tabler', 'UI', 'MIT', 'https://tabler.io/', 'Oberfläche (CSS/JS) des Admin- und Mitgliederbereichs'],
        ['@tabler/icons-webfont', 'tabler-icons/', '3.62.0', 'https://github.com/tabler/tabler-icons', 'UI', 'MIT', 'https://tabler.io/icons', 'Icon-Schrift im Admin'],
        ['photoswipe', 'photoswipe/', '5.4.4', 'https://github.com/dimsemenov/PhotoSwipe', 'UI', 'MIT', 'https://photoswipe.com/', 'Bild-Lightbox im Frontend'],
        ['dompurify', 'dompurify/', '3.5.2', 'https://github.com/cure53/DOMPurify', 'Security', 'Apache-2.0 / MPL-2.0', 'https://cure53.de/purify', 'Bereinigt HTML im Browser'],
        ['suneditor', 'suneditor/', '3.4.3', 'https://github.com/JiHong88/suneditor', 'Editor', 'MIT', 'https://suneditor.com/', 'Alternativer WYSIWYG-Editor im Mitgliederprofil'],
        ['firebase/php-jwt', 'php-jwt/', '7.3.1', 'https://github.com/googleapis/php-jwt', 'Auth', 'BSD-3-Clause', 'https://packagist.org/packages/firebase/php-jwt', 'JWT für die API-Anmeldung'],
        ['directorytree/ldaprecord', 'ldaprecord/', '4.1.4', 'https://github.com/DirectoryTree/LdapRecord', 'Auth', 'MIT', 'https://ldaprecord.com/', 'LDAP-Anmeldung'],
        ['robthree/twofactorauth', 'twofactorauth/', '3.0.3', 'https://github.com/RobThree/TwoFactorAuth', 'Auth', 'MIT', 'https://robthree.github.io/TwoFactorAuth/', 'Zwei-Faktor-Codes (TOTP)'],
        ['bacon/bacon-qr-code', 'bacon-qr-code/', '3.1.1', 'https://github.com/Bacon/BaconQrCode', 'Auth', 'BSD-2-Clause', 'https://packagist.org/packages/bacon/bacon-qr-code', 'QR-Codes für die Zwei-Faktor-Einrichtung'],
        ['dasprid/enum', 'dasprid-enum/', '1.0.7', 'https://github.com/DASPRiD/Enum', 'Auth', 'BSD-2-Clause', 'https://packagist.org/packages/dasprid/enum', 'Abhängigkeit von bacon-qr-code'],
        ['lbuchs/webauthn', 'webauthn/', '2.2.0 (lokal angepasst)', 'https://github.com/lbuchs/WebAuthn', 'Auth', 'MIT', 'https://packagist.org/packages/lbuchs/webauthn', 'Anmeldung mit Passkeys'],
        ['symfony/mailer', 'mailer/', '8.2.2', 'https://github.com/symfony/mailer', 'Mail', 'MIT', 'https://symfony.com/components/Mailer', 'E-Mail-Versand'],
        ['symfony/mime', 'mime/', '8.2.2', 'https://github.com/symfony/mime', 'Mail', 'MIT', 'https://symfony.com/components/Mime', 'E-Mail-Aufbau und Anhänge'],
        ['egulias/email-validator', 'egulias-email-validator/', '4.0.5', 'https://github.com/egulias/EmailValidator', 'Mail', 'MIT', 'https://packagist.org/packages/egulias/email-validator', 'Prüfung von E-Mail-Adressen'],
        ['doctrine/lexer', 'doctrine-lexer/', '3.0.3', 'https://github.com/doctrine/lexer', 'Mail', 'MIT', 'https://www.doctrine-project.org/projects/lexer.html', 'Abhängigkeit des E-Mail-Validators'],
        ['teamtnt/tntsearch', 'tntsearchsrc/', '5.4.0', 'https://github.com/teamtnt/tntsearch', 'Search', 'MIT', 'https://packagist.org/packages/teamtnt/tntsearch', 'Volltext-Suchindex'],
        ['league/commonmark', 'commonmark/commonmark.php', '2.11.5', 'https://github.com/thephpleague/commonmark', 'Markdown', 'BSD-3-Clause', 'https://commonmark.thephpleague.com/', 'Markdown-Renderer der Community'],
        ['league/config', 'commonmark/commonmark.php', '1.2.0', 'https://github.com/thephpleague/config', 'Markdown', 'BSD-3-Clause', 'https://config.thephpleague.com/', 'Abhängigkeit von CommonMark'],
        ['dflydev/dot-access-data', 'commonmark/commonmark.php', '3.0.3', 'https://github.com/dflydev/dflydev-dot-access-data', 'Markdown', 'MIT', 'https://packagist.org/packages/dflydev/dot-access-data', 'Abhängigkeit von CommonMark'],
        ['nette/schema', 'commonmark/commonmark.php', '1.4.0', 'https://github.com/nette/schema', 'Markdown', 'BSD-3-Clause (gewählt; auch GPL-2.0/GPL-3.0)', 'https://nette.org/', 'Abhängigkeit von CommonMark'],
        ['nette/utils', 'commonmark/commonmark.php', '4.1.7', 'https://github.com/nette/utils', 'Markdown', 'BSD-3-Clause (gewählt; auch GPL-2.0/GPL-3.0)', 'https://nette.org/', 'Abhängigkeit von CommonMark'],
        ['melbahja/seo', 'melbahja-seo/', '3.1.0', 'https://github.com/melbahja/seo', 'SEO', 'MIT', 'https://packagist.org/packages/melbahja/seo', 'Sitemaps, Schema.org und Indexierung'],
        ['ezyang/htmlpurifier', 'htmlpurifier/', '4.19.1', 'https://github.com/ezyang/htmlpurifier', 'Security', 'LGPL-2.1-or-later', 'https://htmlpurifier.org/', 'Serverseitige HTML-Bereinigung'],
        ['poliander/cron', 'cron/', '3.4.0', 'https://github.com/poliander/cron', 'Cron', 'GPL-3.0-or-later', 'https://packagist.org/packages/poliander/cron', 'Auswertung von Cron-Ausdrücken'],
        ['symfony/translation', 'translation/', '8.2.2', 'https://github.com/symfony/translation', 'i18n', 'MIT', 'https://symfony.com/components/Translation', 'Übersetzungen'],
        ['symfony/yaml', 'yaml/', '8.2.2', 'https://github.com/symfony/yaml', 'i18n', 'MIT', 'https://symfony.com/components/Yaml', 'Liest die Sprachkataloge'],
        ['symfony/event-dispatcher', 'event-dispatcher/', '8.2.1', 'https://github.com/symfony/event-dispatcher', 'Mail', 'MIT', 'https://symfony.com/components/EventDispatcher', 'Ereignisse für den Mailer'],
        ['nesbot/carbon', 'Carbon/', '3.17.0', 'https://github.com/CarbonPHP/carbon', 'Util', 'MIT', 'https://carbonphp.github.io/carbon/', 'Datums- und Zeitfunktionen'],
        ['symfony/clock', 'clock/', '8.2.0', 'https://github.com/symfony/clock', 'Util', 'MIT', 'https://symfony.com/components/Clock', 'Uhr für Carbon'],
        ['symfony/contracts (service, translation, event-dispatcher, http-client, deprecation)', 'symfony-contracts/', '3.8.1', 'https://github.com/symfony/contracts', 'Util', 'MIT', 'https://symfony.com/', 'Schnittstellen der Symfony-Pakete'],
        ['symfony/polyfill-mbstring', 'polyfill-mbstring/', '1.44.1', 'https://github.com/symfony/polyfill-mbstring', 'Util', 'MIT', 'https://symfony.com/components/Polyfill%20Mbstring', 'Ersatz für mbstring-Funktionen'],
        ['symfony/polyfill-ctype', 'polyfill-ctype/', '1.37.0', 'https://github.com/symfony/polyfill-ctype', 'Util', 'MIT', 'https://symfony.com/components/Polyfill%20Ctype', 'Ersatz für ctype-Funktionen'],
        ['symfony/polyfill-intl-idn', 'polyfill-intl-idn/', '1.43.0', 'https://github.com/symfony/polyfill-intl-idn', 'Util', 'MIT', 'https://symfony.com/components/Polyfill%20Intl%20Idn', 'Internationale Domainnamen'],
        ['symfony/polyfill-intl-normalizer', 'polyfill-intl-normalizer/', '1.43.0', 'https://github.com/symfony/polyfill-intl-normalizer', 'Util', 'MIT', 'https://symfony.com/components/Polyfill%20Intl%20Normalizer', 'Unicode-Normalisierung'],
        ['psr/log', 'psr/Log/', '3.0.2', 'https://github.com/php-fig/log', 'PSR', 'MIT', 'https://www.php-fig.org/psr/psr-3/', 'Logger-Schnittstelle'],
        ['psr/container', 'psr/Container/', '2.0.2', 'https://github.com/php-fig/container', 'PSR', 'MIT', 'https://www.php-fig.org/psr/psr-11/', 'Container-Schnittstelle'],
        ['psr/event-dispatcher', 'psr/EventDispatcher/', '1.0.0', 'https://github.com/php-fig/event-dispatcher', 'PSR', 'MIT', 'https://www.php-fig.org/psr/psr-14/', 'Ereignis-Schnittstelle'],
        ['psr/clock', 'psr/Clock/', '1.0.0', 'https://github.com/php-fig/clock', 'PSR', 'MIT', 'https://www.php-fig.org/psr/psr-20/', 'Uhr-Schnittstelle'],
        ['psr/simple-cache', 'psr/SimpleCache/', '3.0.0', 'https://github.com/php-fig/simple-cache', 'PSR', 'MIT', 'https://www.php-fig.org/psr/psr-16/', 'Cache-Schnittstelle'],
        ['@editorjs/editorjs', 'editorjs/editorjs.umd.js', '2.31.7', 'https://github.com/codex-team/editor.js', 'Editor', 'Apache-2.0', 'https://editorjs.io/', 'Block-Editor (Kern)'],
        ['@editorjs/paragraph', 'editorjs/paragraph.umd.js', '2.11.10', 'https://github.com/editor-js/paragraph', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/paragraph', 'Block: Absatz'],
        ['@editorjs/header', 'editorjs/header.umd.js', '2.8.9', 'https://github.com/editor-js/header', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/header', 'Block: Überschrift'],
        ['@editorjs/list', 'editorjs/editorjs-list.umd.js', '2.0.9 (lokal angepasst)', 'https://github.com/editor-js/list', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/list', 'Block: Listen und Checklisten'],
        ['@editorjs/image', 'editorjs/image.umd.js', '2.10.3 (lokal angepasst)', 'https://github.com/editor-js/image', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/image', 'Block: Bild'],
        ['@editorjs/quote', 'editorjs/quote.umd.js', '2.7.6 (lokal angepasst)', 'https://github.com/editor-js/quote', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/quote', 'Block: Zitat'],
        ['@editorjs/code', 'editorjs/code.umd.js', '2.9.4 (lokal angepasst)', 'https://github.com/editor-js/code', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/code', 'Block: Code'],
        ['@editorjs/table', 'editorjs/table.umd.js', '2.4.6', 'https://github.com/editor-js/table', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/table', 'Block: Tabelle'],
        ['@coolbytes/editorjs-delimiter', 'editorjs/delimiter.umd.js', '1.0.4 (lokal angepasst)', 'https://github.com/CoolBytesIN/editorjs-delimiter', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@coolbytes/editorjs-delimiter', 'Block: Trennlinie'],
        ['@editorjs/embed', 'editorjs/embed.umd.js', '2.8.0 (lokal angepasst)', 'https://github.com/editor-js/embed', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/embed', 'Block: Einbettungen (Video u. a.)'],
        ['@editorjs/link', 'editorjs/link.umd.js', '≈ 2.6.2 (lokal gebaut)', 'https://github.com/editor-js/link', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/link', 'Block: Link mit Vorschau'],
        ['@editorjs/attaches', 'editorjs/attaches.umd.js', '1.3.2 (lokal angepasst)', 'https://github.com/editor-js/attaches', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/attaches', 'Block: Dateianhang'],
        ['@editorjs/warning', 'editorjs/warning.umd.js', '1.4.1', 'https://github.com/editor-js/warning', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/warning', 'Block: Warnhinweis'],
        ['editorjs-alert', 'editorjs/alert.umd.js', '1.1.4', 'https://github.com/vishaltelangre/editorjs-alert', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/editorjs-alert', 'Block: Meldungsbox'],
        ['@editorjs/raw', 'editorjs/raw.umd.js', '2.5.1 (lokal angepasst)', 'https://github.com/editor-js/raw', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/raw', 'Block: rohes HTML'],
        ['@editorjs/inline-code', 'editorjs/inline-code.umd.js', '1.5.2', 'https://github.com/editor-js/inline-code', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/inline-code', 'Inline: Code'],
        ['@editorjs/underline', 'editorjs/underline.umd.js', '1.2.1 (lokal angepasst)', 'https://github.com/editor-js/underline', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@editorjs/underline', 'Inline: Unterstreichen'],
        ['@sotaproject/strikethrough', 'editorjs/strikethrough.umd.js', '1.0.1', 'https://github.com/sotaproject/strikethrough', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@sotaproject/strikethrough', 'Inline: Durchstreichen'],
        ['editorjs-hyperlink', 'editorjs/hyperlink.umd.js', '≈ 1.0.6 (lokal gebaut)', 'https://github.com/trinhtam/editorjs-hyperlink', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/editorjs-hyperlink', 'Inline: Link mit Ziel und rel'],
        ['editorjs-text-color-plugin', 'editorjs/text-color.umd.js', '2.0.4', 'https://github.com/flaming-cl/editorjs-text-color-plugin', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/editorjs-text-color-plugin', 'Inline: Textfarbe'],
        ['@iizotikov/editor-js-tg-spoiler', 'editorjs/spoiler.umd.js', '1.0.6', 'https://github.com/izotikov/editor-js-tg-spoiler', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/@iizotikov/editor-js-tg-spoiler', 'Inline: Spoiler'],
        ['@coolbytes/editorjs-anchor', 'editorjs/anchor.umd.js', '1.0.8', 'https://github.com/CoolBytesIN/editorjs-anchor', 'Editor.js-Tune', 'MIT', 'https://www.npmjs.com/package/@coolbytes/editorjs-anchor', 'Tune: Sprungmarke'],
        ['editorjs-text-alignment-blocktune', 'editorjs/alignment-tune.umd.js', '1.0.3', 'https://github.com/kaaaaaaaaaaai/editorjs-alignment-blocktune', 'Editor.js-Tune', 'MIT', 'https://www.npmjs.com/package/editorjs-text-alignment-blocktune', 'Tune: Textausrichtung'],
        ['editorjs-indent-tune', 'editorjs/indent-tune.umd.js', '1.4.4', 'https://github.com/sebmeister2077/editorjs-indent-tune', 'Editor.js-Tune', 'MIT', 'https://www.npmjs.com/package/editorjs-indent-tune', 'Tune: Einrückung'],
        ['@editorjs/text-variant-tune', 'editorjs/text-variant-tune.umd.js', '1.0.3', 'https://github.com/editor-js/text-variant-tune', 'Editor.js-Tune', 'MIT', 'https://www.npmjs.com/package/@editorjs/text-variant-tune', 'Tune: Textvariante'],
        ['editorjs-collapsible-block', 'editorjs/accordion.umd.js', '1.0.1', 'https://github.com/sebmeister2077/editorjs-accordion', 'Editor.js-Tool', 'MIT', 'https://www.npmjs.com/package/editorjs-collapsible-block', 'Block: Akkordeon'],
        ['editorjs-undo', 'editorjs/undo.umd.js', '2.0.28', 'https://github.com/kommitters/editorjs-undo', 'Editor.js-Plugin', 'MIT', 'https://www.npmjs.com/package/editorjs-undo', 'Rückgängig/Wiederholen'],
        ['editorjs-drag-drop', 'editorjs/drag-drop.umd.js', '1.1.16', 'https://github.com/kommitters/editorjs-drag-drop', 'Editor.js-Plugin', 'MIT', 'https://www.npmjs.com/package/editorjs-drag-drop', 'Blöcke per Ziehen verschieben'],
        ['dompdf/dompdf', 'dompdf/', '3.1.6', 'https://github.com/dompdf/dompdf', 'PDF', 'LGPL-2.1', 'https://dompdf.github.io/', 'Erzeugt PDF-Dateien'],
        ['dompdf/php-font-lib', 'dompdf-php-font-lib/', '1.0.2', 'https://github.com/dompdf/php-font-lib', 'PDF', 'LGPL-2.1-or-later', 'https://packagist.org/packages/dompdf/php-font-lib', 'Schriften für Dompdf'],
        ['dompdf/php-svg-lib', 'dompdf-php-svg-lib/', '1.0.2', 'https://github.com/dompdf/php-svg-lib', 'PDF', 'LGPL-3.0-or-later', 'https://packagist.org/packages/dompdf/php-svg-lib', 'SVG für Dompdf'],
        ['masterminds/html5', 'masterminds-html5/', '2.13.0', 'https://github.com/Masterminds/html5-php', 'PDF', 'MIT', 'https://masterminds.github.io/html5-php/', 'HTML5-Parser für Dompdf'],
        ['sabberworm/php-css-parser', 'sabberworm-php-css-parser/', '9.5.0', 'https://github.com/MyIntervals/PHP-CSS-Parser', 'PDF', 'MIT', 'https://packagist.org/packages/sabberworm/php-css-parser', 'CSS-Parser für Dompdf'],
        ['Inter (Schrift)', 'fonts/inter/', '5.3.0', 'https://github.com/fontsource/font-files', 'Schrift', 'OFL-1.1', 'https://fontsource.org/fonts/inter', 'Selbst gehostete Webschrift'],
        ['JetBrains Mono (Schrift)', 'fonts/jetbrains-mono/', '5.3.0', 'https://github.com/fontsource/font-files', 'Schrift', 'OFL-1.1', 'https://fontsource.org/fonts/jetbrains-mono', 'Selbst gehostete Webschrift'],
        ['Source Serif 4 (Schrift)', 'fonts/source-serif-4/', '5.3.1', 'https://github.com/fontsource/font-files', 'Schrift', 'OFL-1.1', 'https://fontsource.org/fonts/source-serif-4', 'Selbst gehostete Webschrift'],
    ];

    /** Eigene Editor.js-Blöcke und -Werkzeuge: Name, Skript unter CMS/assets/js/, Zweck. Version = CMS-Version. */
    private const EDITOR_MODULES = [
        ['Text', 'editor-init.js', 'Absatz'],
        ['Überschrift', 'editor-init.js', 'Zwischenüberschriften'],
        ['Liste', 'editor-init.js', 'Aufzählungen und Nummerierungen'],
        ['Bild', 'editor-init.js', 'Einzelbild aus der Mediathek'],
        ['Galerie', 'editor-init.js', 'Bildergalerie'],
        ['Bild + Text', 'editor-init.js', 'Bild neben Text'],
        ['Button', 'editor-init.js', 'Schaltfläche mit Link'],
        ['Zitat', 'editor-init.js', 'Zitat mit Quelle'],
        ['Hinweisbox', 'editor-init.js', 'Hervorgehobener Hinweis'],
        ['Code', 'editor-init.js', 'Quelltext'],
        ['Abstand', 'editor-init.js', 'Senkrechter Abstand'],
        ['Trennlinie', 'editor-init.js', 'Trenner zwischen Abschnitten'],
        ['Markieren', 'editor-init.js', 'Inline: Textmarker'],
        ['Block kopieren/einfügen', 'editor-init.js', 'Tune: Blöcke kopieren und einfügen'],
        ['Download', 'editor-blocks/download-block.js', 'Download aus der Download-Verwaltung'],
        ['Formular', 'editor-blocks/form-block.js', 'Formular aus dem Formular-Baukasten'],
        ['Vorlagen', 'editor-blocks/reusable-block.js', 'Wiederverwendbare Blöcke'],
        ['Zeitleiste', 'editor-blocks/timeline-block.js', 'Ereignisse als Zeitleiste'],
        ['Vorfallsanzeige', 'editor-blocks/incident-block.js', 'Störungen und Sicherheitsvorfälle'],
    ];

    /**
     * @return list<array{name: string, path: string, version: string, url: string, category: string, license: string,
     *     website: string, purpose: string, own: bool, modified: bool, size: int, available: bool}>
     */
    public static function all(): array
    {
        $rows = [];
        foreach (self::LIBRARIES as [$name, $path, $version, $url, $category, $license, $website, $purpose]) {
            $rows[] = self::row($name, $path, $version, $url, $category, $license, $website, $purpose, false);
        }
        foreach (self::EDITOR_MODULES as [$name, $script, $purpose]) {
            $rows[] = self::row($name, 'js/' . $script, Version::CURRENT, self::CMS_REPOSITORY, '365CMS-Modul', 'AGPL-3.0-or-later', '', $purpose, true);
        }
        // Eigene Module zuerst, danach nach Name ohne Rücksicht auf "@".
        usort($rows, static fn(array $a, array $b): int => [$b['own'], strtolower(ltrim($a['name'], '@'))] <=> [$a['own'], strtolower(ltrim($b['name'], '@'))]);

        return $rows;
    }

    /**
     * @return array{name: string, path: string, version: string, url: string, category: string, license: string,
     *     website: string, purpose: string, own: bool, modified: bool, size: int, available: bool}
     */
    private static function row(string $name, string $path, string $version, string $url, string $category, string $license, string $website, string $purpose, bool $own): array
    {
        $file = ABSPATH . 'assets/' . $path;

        return [
            'name' => $name,
            'path' => $path,
            'version' => $version,
            'url' => $url,
            'category' => $category,
            'license' => $license,
            'website' => $website,
            'purpose' => $purpose,
            'own' => $own,
            'modified' => str_contains($version, 'angepasst') || str_contains($version, 'lokal gebaut'),
            'size' => self::size($file),
            'available' => file_exists($file),
        ];
    }

    private static function size(string $path): int
    {
        if (is_file($path)) {
            return (int) filesize($path);
        }
        if (!is_dir($path)) {
            return 0;
        }
        $size = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $size += $file->getSize();
        }

        return $size;
    }
}
