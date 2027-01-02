<?php
/**
 * Inventar für /admin/monitor-assets: gebündelte Fremdbibliotheken (ohne Schriften, CSS und JS des CMS) und eigene Editor.js-Module.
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

    /** Abfrage der neuesten Stable-Stände bei npm und Packagist (Spalte Upstream aktuell). */
    public const UPSTREAM_CHECKED = '2026-12-27';

    /** Paket => neuester Upstream-Stand zum Prüfdatum */
    private const UPSTREAM = [
        '@tabler/core' => '1.8.6',
        '@tabler/icons-webfont' => '3.62.0',
        'photoswipe' => '5.4.4',
        'dompurify' => '3.5.2',
        'suneditor' => '3.4.3',
        'firebase/php-jwt' => '7.3.1',
        'directorytree/ldaprecord' => '4.1.4',
        'robthree/twofactorauth' => '3.0.3',
        'bacon/bacon-qr-code' => '3.1.1',
        'dasprid/enum' => '1.0.7',
        'lbuchs/webauthn' => '2.2.0',
        'symfony/mailer' => '8.2.2',
        'symfony/mime' => '8.2.2',
        'egulias/email-validator' => '4.0.7',
        'doctrine/lexer' => '3.0.3',
        'teamtnt/tntsearch' => '5.4.0',
        'league/commonmark' => '2.11.5',
        'league/config' => '1.2.0',
        'dflydev/dot-access-data' => '3.0.3',
        'nette/schema' => '1.4.0',
        'nette/utils' => '4.1.7',
        'melbahja/seo' => '3.1.0',
        'ezyang/htmlpurifier' => '4.19.1',
        'poliander/cron' => '3.4.0',
        'symfony/translation' => '8.2.2',
        'symfony/yaml' => '8.2.2',
        'symfony/event-dispatcher' => '8.2.1',
        'nesbot/carbon' => '3.17.0',
        'symfony/clock' => '8.2.0',
        'symfony/contracts (service, translation, event-dispatcher, http-client, deprecation)' => '3.8.1',
        'symfony/polyfill-mbstring' => '1.44.1',
        'symfony/polyfill-ctype' => '1.37.0',
        'symfony/polyfill-intl-idn' => '1.43.0',
        'symfony/polyfill-intl-normalizer' => '1.43.0',
        'psr/log' => '3.0.2',
        'psr/container' => '2.0.2',
        'psr/event-dispatcher' => '1.0.0',
        'psr/clock' => '1.0.0',
        'psr/simple-cache' => '3.0.0',
        '@editorjs/editorjs' => '2.31.7',
        '@editorjs/paragraph' => '2.11.10',
        '@editorjs/header' => '2.8.9',
        '@editorjs/list' => '2.0.9',
        '@editorjs/image' => '2.10.3',
        '@editorjs/quote' => '2.7.6',
        '@editorjs/code' => '2.9.4',
        '@editorjs/table' => '2.4.6',
        '@coolbytes/editorjs-delimiter' => '1.0.4',
        '@editorjs/embed' => '2.8.0',
        '@editorjs/link' => '2.6.2',
        '@editorjs/attaches' => '1.3.2',
        '@editorjs/warning' => '1.4.1',
        'editorjs-alert' => '1.1.4',
        '@editorjs/raw' => '2.5.1',
        '@editorjs/inline-code' => '1.5.2',
        '@editorjs/underline' => '1.2.1',
        '@sotaproject/strikethrough' => '1.0.1',
        'editorjs-text-color-plugin' => '2.0.4',
        '@iizotikov/editor-js-tg-spoiler' => '1.0.6',
        '@coolbytes/editorjs-anchor' => '1.0.8',
        'editorjs-text-alignment-blocktune' => '1.0.3',
        'editorjs-indent-tune' => '1.4.4',
        '@editorjs/text-variant-tune' => '1.0.3',
        'editorjs-collapsible-block' => '1.0.1',
        'editorjs-undo' => '2.0.28',
        'editorjs-drag-drop' => '1.1.16',
        'dompdf/dompdf' => '3.1.6',
        'dompdf/php-font-lib' => '1.0.2',
        'dompdf/php-svg-lib' => '1.0.2',
        'masterminds/html5' => '2.15.1',
        'sabberworm/php-css-parser' => '9.5.0',
    ];

    /** Paket => lokale Anpassung; beim Update erhalten */
    private const CHANGES = [
        'lbuchs/webauthn' => 'WebAuthn.php: Origin nur exakte RP-ID oder Subdomain, ohne curl_close()',
        'melbahja/seo' => 'Fünf Dateien in src/ (u. a. HttpClient.php ohne curl_close())',
        'teamtnt/tntsearch' => 'ItalianStemmer.php: returnRV() gibt leeren Text statt null zurück',
        'poliander/cron' => 'Nur die Herkunftsangabe im Dateikopf von CronExpression.php',
        'league/commonmark' => 'Mit den vier Abhängigkeiten zu einer Datei unter CMS\\Vendor\\ gebündelt',
        '@editorjs/list' => 'Lokal geänderter Upstream-Build',
        '@editorjs/image' => 'Ohne new Function (CSP)',
        '@editorjs/quote' => 'Lokal geänderter Upstream-Build',
        '@editorjs/code' => 'Lokal geänderter Upstream-Build',
        '@coolbytes/editorjs-delimiter' => 'Standard-Linienbreite 35 statt 25',
        '@editorjs/embed' => 'Lokal geänderter Upstream-Build',
        '@editorjs/link' => 'Lokal gebaut, keinem Upstream-Build exakt zuzuordnen; ohne new Function',
        '@editorjs/attaches' => 'Ohne new Function (CSP)',
        '@editorjs/raw' => 'Lokal geänderter Upstream-Build',
        '@editorjs/underline' => 'Lokal geänderter Upstream-Build',
    ];

    /** PHP-Paket => Klasse oder Interface, das sich laden lassen muss */
    private const PROBES = [
        'firebase/php-jwt' => 'Firebase\\JWT\\JWT',
        'directorytree/ldaprecord' => 'LdapRecord\\Connection',
        'robthree/twofactorauth' => 'RobThree\\Auth\\TwoFactorAuth',
        'bacon/bacon-qr-code' => 'BaconQrCode\\Writer',
        'dasprid/enum' => 'DASPRiD\\Enum\\AbstractEnum',
        'lbuchs/webauthn' => 'lbuchs\\WebAuthn\\WebAuthn',
        'symfony/mailer' => 'Symfony\\Component\\Mailer\\Mailer',
        'symfony/mime' => 'Symfony\\Component\\Mime\\Email',
        'egulias/email-validator' => 'Egulias\\EmailValidator\\EmailValidator',
        'doctrine/lexer' => 'Doctrine\\Common\\Lexer\\AbstractLexer',
        'teamtnt/tntsearch' => 'TeamTNT\\TNTSearch\\TNTSearch',
        'league/commonmark' => 'CMS\\Vendor\\League\\CommonMark\\MarkdownConverter',
        'league/config' => 'CMS\\Vendor\\League\\Config\\Configuration',
        'dflydev/dot-access-data' => 'CMS\\Vendor\\Dflydev\\DotAccessData\\Data',
        'nette/schema' => 'CMS\\Vendor\\Nette\\Schema\\Processor',
        'nette/utils' => 'CMS\\Vendor\\Nette\\Utils\\Strings',
        'melbahja/seo' => 'Melbahja\\Seo\\Sitemap',
        'ezyang/htmlpurifier' => 'HTMLPurifier',
        'poliander/cron' => 'Poliander\\Cron\\CronExpression',
        'symfony/translation' => 'Symfony\\Component\\Translation\\Translator',
        'symfony/yaml' => 'Symfony\\Component\\Yaml\\Yaml',
        'symfony/event-dispatcher' => 'Symfony\\Component\\EventDispatcher\\EventDispatcher',
        'nesbot/carbon' => 'Carbon\\Carbon',
        'symfony/clock' => 'Symfony\\Component\\Clock\\Clock',
        'symfony/contracts (service, translation, event-dispatcher, http-client, deprecation)' => 'Symfony\\Contracts\\Service\\ServiceSubscriberInterface',
        'symfony/polyfill-mbstring' => 'Symfony\\Polyfill\\Mbstring\\Mbstring',
        'symfony/polyfill-ctype' => 'Symfony\\Polyfill\\Ctype\\Ctype',
        'symfony/polyfill-intl-idn' => 'Symfony\\Polyfill\\Intl\\Idn\\Idn',
        'symfony/polyfill-intl-normalizer' => 'Symfony\\Polyfill\\Intl\\Normalizer\\Normalizer',
        'psr/log' => 'Psr\\Log\\LoggerInterface',
        'psr/container' => 'Psr\\Container\\ContainerInterface',
        'psr/event-dispatcher' => 'Psr\\EventDispatcher\\EventDispatcherInterface',
        'psr/clock' => 'Psr\\Clock\\ClockInterface',
        'psr/simple-cache' => 'Psr\\SimpleCache\\CacheInterface',
        'dompdf/dompdf' => 'Dompdf\\Dompdf',
        'dompdf/php-font-lib' => 'FontLib\\Font',
        'dompdf/php-svg-lib' => 'Svg\\Document',
        'masterminds/html5' => 'Masterminds\\HTML5',
        'sabberworm/php-css-parser' => 'Sabberworm\\CSS\\Parser',
    ];

    /** Paket bzw. eigenes Modul => Funktion, die es braucht */
    private const USED_BY = [
        '@editorjs/link' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@tabler/core' => 'Admin- und Mitgliederbereich',
        '@tabler/icons-webfont' => 'Adminbereich',
        'photoswipe' => 'Frontend, wenn die Lightbox im Theme aktiviert ist',
        'dompurify' => 'CSP-Laufzeit im Browser (cms-csp-runtime.js)',
        'suneditor' => 'Mitgliederprofil und Community, nur mit Editor-Typ „SunEditor“',
        'firebase/php-jwt' => 'API-Anmeldung (JwtService) und Entra-ID-SSO',
        'directorytree/ldaprecord' => 'LDAP-Anmeldung',
        'robthree/twofactorauth' => 'Zwei-Faktor-Anmeldung',
        'bacon/bacon-qr-code' => 'Zwei-Faktor-Anmeldung',
        'dasprid/enum' => 'bacon-qr-code',
        'lbuchs/webauthn' => 'Passkey-Anmeldung',
        'symfony/mailer' => 'E-Mail-Versand (MailService)',
        'symfony/mime' => 'E-Mail-Versand (MailService)',
        'egulias/email-validator' => 'E-Mail-Versand (MailService)',
        'doctrine/lexer' => 'egulias/email-validator',
        'teamtnt/tntsearch' => 'Suche (SearchService) und Community-Suche',
        'league/commonmark' => 'Markdown der Community',
        'league/config' => 'league/commonmark',
        'dflydev/dot-access-data' => 'league/commonmark',
        'nette/schema' => 'league/commonmark',
        'nette/utils' => 'league/commonmark',
        'melbahja/seo' => 'SEO-Modul: Schema.org, Sitemaps, Indexierung',
        'ezyang/htmlpurifier' => 'HTML-Bereinigung: PurifierService, Kommentare, Community',
        'poliander/cron' => 'Cron und geplante Aufgaben',
        'symfony/translation' => 'Übersetzungen (TranslationService)',
        'symfony/yaml' => 'Sprachkataloge (TranslationService)',
        'symfony/event-dispatcher' => 'symfony/mailer',
        'nesbot/carbon' => 'Relative Zeitangaben (time_ago)',
        'symfony/clock' => 'nesbot/carbon',
        'symfony/contracts (service, translation, event-dispatcher, http-client, deprecation)' => 'Symfony-Pakete (Mailer, Translation u. a.)',
        'symfony/polyfill-mbstring' => 'Nur ohne PHP-Erweiterung mbstring',
        'symfony/polyfill-ctype' => 'Nur ohne PHP-Erweiterung ctype',
        'symfony/polyfill-intl-idn' => 'Nur ohne PHP-Erweiterung intl',
        'symfony/polyfill-intl-normalizer' => 'Nur ohne PHP-Erweiterung intl',
        'psr/log' => 'Mail- und LDAP-Bibliotheken',
        'psr/container' => 'symfony/contracts',
        'psr/event-dispatcher' => 'symfony/event-dispatcher, league/commonmark',
        'psr/clock' => 'symfony/clock',
        'psr/simple-cache' => 'directorytree/ldaprecord',
        '@editorjs/editorjs' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@editorjs/paragraph' => 'Wird mit dem Editor geladen; im Editor hat das eigene 365CMS-Modul Vorrang',
        '@editorjs/header' => 'Wird mit dem Editor geladen; im Editor hat das eigene 365CMS-Modul Vorrang',
        '@editorjs/list' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@editorjs/image' => 'Wird mit dem Editor geladen; im Editor hat das eigene 365CMS-Modul Vorrang',
        '@editorjs/quote' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@editorjs/code' => 'Wird mit dem Editor geladen; im Editor hat das eigene 365CMS-Modul Vorrang',
        '@editorjs/table' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@coolbytes/editorjs-delimiter' => 'Wird mit dem Editor geladen; im Editor hat das eigene 365CMS-Modul Vorrang',
        '@editorjs/embed' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@editorjs/attaches' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@editorjs/warning' => 'Wird mit dem Editor geladen; im Editor hat das eigene 365CMS-Modul Vorrang',
        'editorjs-alert' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@editorjs/raw' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@editorjs/inline-code' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@editorjs/underline' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@sotaproject/strikethrough' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'editorjs-text-color-plugin' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@iizotikov/editor-js-tg-spoiler' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@coolbytes/editorjs-anchor' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'editorjs-text-alignment-blocktune' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'editorjs-indent-tune' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        '@editorjs/text-variant-tune' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'editorjs-collapsible-block' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'editorjs-undo' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'editorjs-drag-drop' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'dompdf/dompdf' => 'PDF-Export und Rechnungen',
        'dompdf/php-font-lib' => 'Dompdf (PDF-Erzeugung)',
        'dompdf/php-svg-lib' => 'Dompdf (PDF-Erzeugung)',
        'masterminds/html5' => 'Dompdf (PDF-Erzeugung)',
        'sabberworm/php-css-parser' => 'Dompdf (PDF-Erzeugung)',
        'Text' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Überschrift' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Liste' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Bild' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Galerie' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Bild + Text' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Button' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Zitat' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Hinweisbox' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Code' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Abstand' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Trennlinie' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Markieren' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Link-Eigenschaften' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Zugriffsregel am Block' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Block kopieren/einfügen' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Download' => 'Editor.js-Editor und Download-Verwaltung',
        'Formular' => 'Editor.js-Editor und Formular-Baukasten',
        'Vorlagen' => 'Editor.js-Editor und wiederverwendbare Blöcke',
        'Zeitleiste' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Video' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
        'Vorfallsanzeige' => 'Editor.js-Editor (Beiträge, Seiten und weitere Inhalte)',
    ];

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
        ['egulias/email-validator', 'egulias-email-validator/', '4.0.7', 'https://github.com/egulias/EmailValidator', 'Mail', 'MIT', 'https://packagist.org/packages/egulias/email-validator', 'Prüfung von E-Mail-Adressen'],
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
        ['masterminds/html5', 'masterminds-html5/', '2.15.1', 'https://github.com/Masterminds/html5-php', 'PDF', 'MIT', 'https://masterminds.github.io/html5-php/', 'HTML5-Parser für Dompdf'],
        ['sabberworm/php-css-parser', 'sabberworm-php-css-parser/', '9.5.0', 'https://github.com/MyIntervals/PHP-CSS-Parser', 'PDF', 'MIT', 'https://packagist.org/packages/sabberworm/php-css-parser', 'CSS-Parser für Dompdf'],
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
        ['Link-Eigenschaften', 'editor-link-properties.js', 'Inline: Adresse, Ziel und Linkbeziehung (rel) von Links'],
        ['Zugriffsregel am Block', 'editor-access-rules.js', 'Blockmenü: wer einen Block sieht, mit Schloss am Block'],
        ['Block kopieren/einfügen', 'editor-init.js', 'Tune: Blöcke kopieren und einfügen'],
        ['Download', 'editor-blocks/download-block.js', 'Download aus der Download-Verwaltung'],
        ['Formular', 'editor-blocks/form-block.js', 'Formular aus dem Formular-Baukasten'],
        ['Vorlagen', 'editor-blocks/reusable-block.js', 'Wiederverwendbare Blöcke'],
        ['Zeitleiste', 'editor-blocks/timeline-block.js', 'Ereignisse als Zeitleiste'],
        ['Video', 'editor-blocks/video-block.js', 'Eigene Videos und Videos fremder Anbieter'],
        ['Vorfallsanzeige', 'editor-blocks/incident-block.js', 'Störungen und Sicherheitsvorfälle'],
    ];

    /**
     * Mitgelieferte Fremdpakete ohne Ladeprüfung und Dateigrößen (4.4.3: Stückliste).
     *
     * @return list<array{name: string, version: string, license: string, url: string, purpose: string, change: string}>
     */
    public static function libraries(): array
    {
        return array_map(static fn (array $library): array => [
            'name' => $library[0], 'version' => $library[2], 'license' => $library[5], 'url' => $library[3], 'purpose' => $library[7], 'change' => self::CHANGES[$library[0]] ?? '',
        ], self::LIBRARIES);
    }

    /**
     * @return list<array{name: string, path: string, version: string, url: string, category: string, license: string,
     *     website: string, purpose: string, own: bool, modified: bool, change: string, upstream: string, outdated: bool,
     *     loadable: ?bool, used_by: string, size: int, minified: int, available: bool}>
     */
    public static function all(): array
    {
        $autoload = ABSPATH . 'assets/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }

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
     *     website: string, purpose: string, own: bool, modified: bool, change: string, upstream: string, outdated: bool,
     *     loadable: ?bool, used_by: string, size: int, minified: int, available: bool}
     */
    private static function row(string $name, string $path, string $version, string $url, string $category, string $license, string $website, string $purpose, bool $own): array
    {
        $file = ABSPATH . 'assets/' . $path;
        $upstream = $own ? '' : (self::UPSTREAM[$name] ?? '');
        preg_match('/\d+(?:\.\d+)+/', $version, $number);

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
            'used_by' => self::USED_BY[$name] ?? '',
            'modified' => isset(self::CHANGES[$name]),
            'change' => self::CHANGES[$name] ?? '',
            'upstream' => $upstream,
            'outdated' => $upstream !== '' && version_compare($number[0] ?? '0', $upstream, '<'),
            'loadable' => isset(self::PROBES[$name]) ? self::loadable(self::PROBES[$name]) : null,
            'size' => self::size($file),
            // Eigene Module: Größe der ausgelieferten .min-Fassung (Audit 4.3.6, PERF-15), 0 ohne passende .min-Datei.
            'minified' => $own ? self::minifiedSize($path) : 0,
            'available' => file_exists($file),
        ];
    }

    private static function loadable(string $symbol): bool
    {
        try {
            return class_exists($symbol) || interface_exists($symbol);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function minifiedSize(string $path): int
    {
        if (!class_exists(\CMS\Services\AdminAssetMinifier::class) || !\CMS\Services\AdminAssetMinifier::covers($path)) {
            return 0;
        }
        $source = ABSPATH . 'assets/' . $path;
        $minified = ABSPATH . 'assets/' . \CMS\Services\AdminAssetMinifier::minPath($path);

        return is_file($minified) && is_file($source) && \CMS\Services\AdminAssetMinifier::isFresh($source, $minified) ? (int) filesize($minified) : 0;
    }

    private static function size(string $path): int
    {
        if (is_file($path)) {
            return (int) filesize($path);
        }
        if (!is_dir($path)) {
            return 0;
        }
        // Nicht lesbare Unterordner (CATCH_GET_CHILD) und Dateien ohne stat (z. B. verwaiste Symlinks) zählen nicht mit,
        // statt die Seite mit einer Ausnahme abzubrechen; die Größe ist dann eine Untergrenze.
        $size = 0;
        try {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($files as $file) {
                try {
                    $size += (int) $file->getSize();
                } catch (\RuntimeException) {
                    continue;
                }
            }
        } catch (\UnexpectedValueException) {
            return $size;
        }

        return $size;
    }
}
