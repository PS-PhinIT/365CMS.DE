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

    /** Name, Pfad unter CMS/assets/, Version, Repository */
    private const LIBRARIES = [
        ['@tabler/core', 'tabler/', '1.8.6', 'https://github.com/tabler/tabler'],
        ['@tabler/icons-webfont', 'tabler-icons/', '3.62.0', 'https://github.com/tabler/tabler-icons'],
        ['photoswipe', 'photoswipe/', '5.4.4', 'https://github.com/dimsemenov/PhotoSwipe'],
        ['dompurify', 'dompurify/', '3.5.2', 'https://github.com/cure53/DOMPurify'],
        ['suneditor', 'suneditor/', '3.4.3', 'https://github.com/JiHong88/suneditor'],
        ['firebase/php-jwt', 'php-jwt/', '7.3.1', 'https://github.com/googleapis/php-jwt'],
        ['directorytree/ldaprecord', 'ldaprecord/', '4.1.4', 'https://github.com/DirectoryTree/LdapRecord'],
        ['robthree/twofactorauth', 'twofactorauth/', '3.0.3', 'https://github.com/RobThree/TwoFactorAuth'],
        ['bacon/bacon-qr-code', 'bacon-qr-code/', '3.1.1', 'https://github.com/Bacon/BaconQrCode'],
        ['dasprid/enum', 'dasprid-enum/', '1.0.7', 'https://github.com/DASPRiD/Enum'],
        ['lbuchs/webauthn', 'webauthn/', '2.2.0 (lokal angepasst)', 'https://github.com/lbuchs/WebAuthn'],
        ['symfony/mailer', 'mailer/', '8.2.2', 'https://github.com/symfony/mailer'],
        ['symfony/mime', 'mime/', '8.2.2', 'https://github.com/symfony/mime'],
        ['egulias/email-validator', 'egulias-email-validator/', '4.0.5', 'https://github.com/egulias/EmailValidator'],
        ['doctrine/lexer', 'doctrine-lexer/', '3.0.3', 'https://github.com/doctrine/lexer'],
        ['teamtnt/tntsearch', 'tntsearchsrc/', '5.4.0', 'https://github.com/teamtnt/tntsearch'],
        ['league/commonmark', 'commonmark/commonmark.php', '2.11.5', 'https://github.com/thephpleague/commonmark'],
        ['league/config', 'commonmark/commonmark.php', '1.2.0', 'https://github.com/thephpleague/config'],
        ['dflydev/dot-access-data', 'commonmark/commonmark.php', '3.0.3', 'https://github.com/dflydev/dflydev-dot-access-data'],
        ['nette/schema', 'commonmark/commonmark.php', '1.4.0', 'https://github.com/nette/schema'],
        ['nette/utils', 'commonmark/commonmark.php', '4.1.7', 'https://github.com/nette/utils'],
        ['melbahja/seo', 'melbahja-seo/', '3.1.0', 'https://github.com/melbahja/seo'],
        ['ezyang/htmlpurifier', 'htmlpurifier/', '4.19.1', 'https://github.com/ezyang/htmlpurifier'],
        ['poliander/cron', 'cron/', '3.4.0', 'https://github.com/poliander/cron'],
        ['symfony/translation', 'translation/', '8.2.2', 'https://github.com/symfony/translation'],
        ['symfony/yaml', 'yaml/', '8.2.2', 'https://github.com/symfony/yaml'],
        ['symfony/event-dispatcher', 'event-dispatcher/', '8.2.1', 'https://github.com/symfony/event-dispatcher'],
        ['nesbot/carbon', 'Carbon/', '3.17.0', 'https://github.com/CarbonPHP/carbon'],
        ['symfony/clock', 'clock/', '8.2.0', 'https://github.com/symfony/clock'],
        ['symfony/contracts (service, translation, event-dispatcher, http-client, deprecation)', 'symfony-contracts/', '3.8.1', 'https://github.com/symfony/contracts'],
        ['symfony/polyfill-mbstring', 'polyfill-mbstring/', '1.44.1', 'https://github.com/symfony/polyfill-mbstring'],
        ['symfony/polyfill-ctype', 'polyfill-ctype/', '1.37.0', 'https://github.com/symfony/polyfill-ctype'],
        ['symfony/polyfill-intl-idn', 'polyfill-intl-idn/', '1.43.0', 'https://github.com/symfony/polyfill-intl-idn'],
        ['symfony/polyfill-intl-normalizer', 'polyfill-intl-normalizer/', '1.43.0', 'https://github.com/symfony/polyfill-intl-normalizer'],
        ['psr/log', 'psr/Log/', '3.0.2', 'https://github.com/php-fig/log'],
        ['psr/container', 'psr/Container/', '2.0.2', 'https://github.com/php-fig/container'],
        ['psr/event-dispatcher', 'psr/EventDispatcher/', '1.0.0', 'https://github.com/php-fig/event-dispatcher'],
        ['psr/clock', 'psr/Clock/', '1.0.0', 'https://github.com/php-fig/clock'],
        ['psr/simple-cache', 'psr/SimpleCache/', '3.0.0', 'https://github.com/php-fig/simple-cache'],
        ['@editorjs/editorjs', 'editorjs/editorjs.umd.js', '2.31.7', 'https://github.com/codex-team/editor.js'],
        ['@editorjs/paragraph', 'editorjs/paragraph.umd.js', '2.11.10', 'https://github.com/editor-js/paragraph'],
        ['@editorjs/header', 'editorjs/header.umd.js', '2.8.9', 'https://github.com/editor-js/header'],
        ['@editorjs/list', 'editorjs/editorjs-list.umd.js', '2.0.9 (lokal angepasst)', 'https://github.com/editor-js/list'],
        ['@editorjs/image', 'editorjs/image.umd.js', '2.10.3 (lokal angepasst)', 'https://github.com/editor-js/image'],
        ['@editorjs/quote', 'editorjs/quote.umd.js', '2.7.6 (lokal angepasst)', 'https://github.com/editor-js/quote'],
        ['@editorjs/code', 'editorjs/code.umd.js', '2.9.4 (lokal angepasst)', 'https://github.com/editor-js/code'],
        ['@editorjs/table', 'editorjs/table.umd.js', '2.4.6', 'https://github.com/editor-js/table'],
        ['@coolbytes/editorjs-delimiter', 'editorjs/delimiter.umd.js', '1.0.4 (lokal angepasst)', 'https://github.com/CoolBytesIN/editorjs-delimiter'],
        ['@editorjs/embed', 'editorjs/embed.umd.js', '2.8.0 (lokal angepasst)', 'https://github.com/editor-js/embed'],
        ['@editorjs/link', 'editorjs/link.umd.js', '≈ 2.6.2 (lokal gebaut)', 'https://github.com/editor-js/link'],
        ['@editorjs/attaches', 'editorjs/attaches.umd.js', '1.3.2 (lokal angepasst)', 'https://github.com/editor-js/attaches'],
        ['@editorjs/warning', 'editorjs/warning.umd.js', '1.4.1', 'https://github.com/editor-js/warning'],
        ['editorjs-alert', 'editorjs/alert.umd.js', '1.1.4', 'https://github.com/vishaltelangre/editorjs-alert'],
        ['@editorjs/raw', 'editorjs/raw.umd.js', '2.5.1 (lokal angepasst)', 'https://github.com/editor-js/raw'],
        ['@editorjs/inline-code', 'editorjs/inline-code.umd.js', '1.5.2', 'https://github.com/editor-js/inline-code'],
        ['@editorjs/underline', 'editorjs/underline.umd.js', '1.2.1 (lokal angepasst)', 'https://github.com/editor-js/underline'],
        ['@sotaproject/strikethrough', 'editorjs/strikethrough.umd.js', '1.0.1', 'https://github.com/sotaproject/strikethrough'],
        ['editorjs-hyperlink', 'editorjs/hyperlink.umd.js', '≈ 1.0.6 (lokal gebaut)', 'https://github.com/trinhtam/editorjs-hyperlink'],
        ['editorjs-text-color-plugin', 'editorjs/text-color.umd.js', '2.0.4', 'https://github.com/flaming-cl/editorjs-text-color-plugin'],
        ['@iizotikov/editor-js-tg-spoiler', 'editorjs/spoiler.umd.js', '1.0.6', 'https://github.com/izotikov/editor-js-tg-spoiler'],
        ['@coolbytes/editorjs-anchor', 'editorjs/anchor.umd.js', '1.0.8', 'https://github.com/CoolBytesIN/editorjs-anchor'],
        ['editorjs-text-alignment-blocktune', 'editorjs/alignment-tune.umd.js', '1.0.3', 'https://github.com/kaaaaaaaaaaai/editorjs-alignment-blocktune'],
        ['editorjs-indent-tune', 'editorjs/indent-tune.umd.js', '1.4.4', 'https://github.com/sebmeister2077/editorjs-indent-tune'],
        ['@editorjs/text-variant-tune', 'editorjs/text-variant-tune.umd.js', '1.0.3', 'https://github.com/editor-js/text-variant-tune'],
        ['editorjs-collapsible-block', 'editorjs/accordion.umd.js', '1.0.1', 'https://github.com/sebmeister2077/editorjs-accordion'],
        ['editorjs-undo', 'editorjs/undo.umd.js', '2.0.28', 'https://github.com/kommitters/editorjs-undo'],
        ['editorjs-drag-drop', 'editorjs/drag-drop.umd.js', '1.1.16', 'https://github.com/kommitters/editorjs-drag-drop'],
        ['dompdf/dompdf', 'dompdf/', '3.1.6', 'https://github.com/dompdf/dompdf'],
        ['dompdf/php-font-lib', 'dompdf-php-font-lib/', '1.0.2', 'https://github.com/dompdf/php-font-lib'],
        ['dompdf/php-svg-lib', 'dompdf-php-svg-lib/', '1.0.2', 'https://github.com/dompdf/php-svg-lib'],
        ['masterminds/html5', 'masterminds-html5/', '2.13.0', 'https://github.com/Masterminds/html5-php'],
        ['sabberworm/php-css-parser', 'sabberworm-php-css-parser/', '9.5.0', 'https://github.com/MyIntervals/PHP-CSS-Parser'],
        ['Inter (Schrift)', 'fonts/inter/', '5.3.0', 'https://github.com/fontsource/font-files'],
        ['JetBrains Mono (Schrift)', 'fonts/jetbrains-mono/', '5.3.0', 'https://github.com/fontsource/font-files'],
        ['Source Serif 4 (Schrift)', 'fonts/source-serif-4/', '5.3.1', 'https://github.com/fontsource/font-files'],
    ];

    /** Eigene Editor.js-Blöcke und -Werkzeuge: Name, Skript unter CMS/assets/js/. Version = CMS-Version. */
    private const EDITOR_MODULES = [
        ['Text', 'editor-init.js'],
        ['Überschrift', 'editor-init.js'],
        ['Liste', 'editor-init.js'],
        ['Bild', 'editor-init.js'],
        ['Galerie', 'editor-init.js'],
        ['Bild + Text', 'editor-init.js'],
        ['Button', 'editor-init.js'],
        ['Zitat', 'editor-init.js'],
        ['Hinweisbox', 'editor-init.js'],
        ['Code', 'editor-init.js'],
        ['Abstand', 'editor-init.js'],
        ['Trennlinie', 'editor-init.js'],
        ['Markieren', 'editor-init.js'],
        ['Block kopieren/einfügen', 'editor-init.js'],
        ['Download', 'editor-blocks/download-block.js'],
        ['Formular', 'editor-blocks/form-block.js'],
        ['Vorlagen', 'editor-blocks/reusable-block.js'],
        ['Zeitleiste', 'editor-blocks/timeline-block.js'],
        ['Vorfallsanzeige', 'editor-blocks/incident-block.js'],
    ];

    /**
     * @return list<array{name: string, path: string, version: string, url: string, own: bool, available: bool}>
     */
    public static function all(): array
    {
        $rows = [];
        foreach (self::LIBRARIES as [$name, $path, $version, $url]) {
            $rows[] = self::row($name, $path, $version, $url, false);
        }
        foreach (self::EDITOR_MODULES as [$name, $script]) {
            $rows[] = self::row('365CMS Editor.js: ' . $name, 'js/' . $script, Version::CURRENT, self::CMS_REPOSITORY, true);
        }
        usort($rows, static fn(array $a, array $b): int => [$a['own'], strtolower(ltrim($a['name'], '@'))] <=> [$b['own'], strtolower(ltrim($b['name'], '@'))]);

        return $rows;
    }

    /**
     * @return array{name: string, path: string, version: string, url: string, own: bool, available: bool}
     */
    private static function row(string $name, string $path, string $version, string $url, bool $own): array
    {
        return [
            'name' => $name,
            'path' => $path,
            'version' => $version,
            'url' => $url,
            'own' => $own,
            'available' => file_exists(ABSPATH . 'assets/' . $path),
        ];
    }
}
