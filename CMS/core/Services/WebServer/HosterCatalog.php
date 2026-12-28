<?php
/**
 * Tipps für das Kundencenter bekannter Hoster (4.3.8).
 *
 * Grundlage sind die Hilfeseiten der Anbieter (Stand siehe {@see self::REVIEWED}). Jeder Tipp nennt seine Quelle, weil Hoster
 * Menüs und Tarife ändern. Nur Angaben aufnehmen, die sich so belegen lassen.
 *
 * @package CMSv2\Core\Services\WebServer
 */

declare(strict_types=1);

namespace CMS\Services\WebServer;

if (!defined('ABSPATH')) {
    exit;
}

final class HosterCatalog
{
    public const REVIEWED = '28.12.2026';

    /**
     * @return array<string, array{name:string,panel:string,server:string,tips:list<array{title:string,text:string,source:string}>}>
     */
    public static function all(): array
    {
        return [
            'hostinger' => ['name' => 'Hostinger', 'panel' => 'hPanel', 'server' => 'LiteSpeed', 'tips' => [
                ['title' => 'PHP-Version umstellen', 'text' => 'Im hPanel die Seite „PHP-Konfiguration“ öffnen und PHP 8.4 oder 8.5 wählen. Die Änderung gilt für alle Websites des Pakets.', 'source' => 'https://www.hostinger.com/support/1575755-how-to-change-the-php-version-of-your-hostinger-hosting-plan/'],
                ['title' => 'PHP-Limits', 'text' => 'Upload-Größe, Speicher und Laufzeit lassen sich hier auch mit php_value in der .htaccess anpassen. Vorher eine Kopie der Datei sichern.', 'source' => 'https://support.hostinger.com/en/articles/4622356-how-to-edit-php-values-via-htaccess-at-hostinger'],
                ['title' => 'Server-Cache leeren', 'text' => 'Unter „Erweitert → Cache-Manager“ den Cache nach größeren Änderungen leeren. Der automatische Cache leert sich sonst alle 30 Minuten.', 'source' => 'https://docs.hostinger.com/websites/cache'],
                ['title' => 'Cronjob anlegen', 'text' => 'Unter „Erweitert → Cronjobs“ einrichten, eine Vorlage für alle 5 Minuten ist vorhanden.', 'source' => 'https://docs.hostinger.com/websites/cron-jobs'],
            ]],
            'ionos' => ['name' => 'IONOS', 'panel' => 'Control-Center', 'server' => '', 'tips' => [
                ['title' => 'PHP-Version umstellen', 'text' => 'Im Control-Center unter „Hosting“ über die Kachel „PHP“ die Version je Domain wählen.', 'source' => 'https://www.ionos.com/help/hosting/managing-php-versions-in-the-control-panel/displaying-or-changing-php-versions/'],
                ['title' => 'RewriteBase', 'text' => 'IONOS empfiehlt „RewriteEngine On“ und „RewriteBase /“ am Anfang der Regeln. Die mitgelieferte .htaccess enthält beides.', 'source' => 'https://www.ionos.ca/help/hosting/htaccess/notes-on-creating-rewrite-rules/'],
                ['title' => 'Nur Linux-Pakete lesen .htaccess', 'text' => 'Windows-Pakete verwenden stattdessen die web.config. In dem Fall oben als Webserver „Microsoft IIS“ wählen.', 'source' => 'https://www.ionos.de/hilfe/hosting/glossar-hosting-fachbegriffe-verstaendlich-erklaert/htaccess-kurz-erklaert/'],
                ['title' => 'Cronjob per Adresse', 'text' => 'Unter „Hosting → Cronjobs → Verwalten“ läuft ein Aufruf per HTTP höchstens täglich und 60 Sekunden lang. Für kürzere Abstände eignet sich ein externer Cron-Dienst, der cron.php aufruft.', 'source' => 'https://www.ionos.com/help/hosting/cron-jobs/cron-job-manager/'],
            ]],
            'hetzner' => ['name' => 'Hetzner', 'panel' => 'konsoleH', 'server' => '', 'tips' => [
                ['title' => 'PHP-Version und PHP-Werte', 'text' => 'In der konsoleH den Menüpunkt „PHP“ öffnen und Version, Erweiterungen und Werte wie memory_limit anpassen.', 'source' => 'https://docs.hetzner.com/de/managed/general/konsoleh-navigation/'],
                ['title' => '.htaccess-Editor', 'text' => 'Der „.htaccess-Editor“ in der konsoleH ändert dieselbe Datei wie diese Seite. Nach Änderungen dort hier erneut prüfen.', 'source' => 'https://docs.hetzner.com/managed/webserver/webserver-configuration-konsoleh/'],
                ['title' => 'SSL-Zertifikat', 'text' => 'Unter „SSL/HTTPS“ ein kostenloses Zertifikat einrichten, es verlängert sich selbst.', 'source' => 'https://docs.hetzner.com/managed/ssl/certificates/'],
                ['title' => 'HTTPS und HSTS', 'text' => 'HTTP per 301 auf HTTPS leiten. HSTS mit includeSubDomains nur verwenden, wenn alle Subdomains per HTTPS erreichbar sind.', 'source' => 'https://docs.hetzner.com/managed/webserver/https-caching-security-configuration/'],
            ]],
            'siteground' => ['name' => 'SiteGround', 'panel' => 'Site Tools', 'server' => 'nginx vor dem Webserver', 'tips' => [
                ['title' => 'PHP-Version umstellen', 'text' => 'Unter „Site Tools → Devs → PHP Manager“ die Version ändern. Für eine feste Version von „Managed PHP“ auf manuelle Auswahl umstellen.', 'source' => 'https://www.siteground.com/kb/what-is-managed-php'],
                ['title' => 'Dynamic Cache', 'text' => 'Seiten bleiben standardmäßig 12 Stunden im Cache. /admin, /member und /cms-login vom Cache ausnehmen.', 'source' => 'https://www.siteground.com/kb/siteground-dynamic-caching-configuration'],
                ['title' => 'Cache leeren', 'text' => 'Nach Änderungen unter „Site Tools → Speed → Caching → Dynamic Cache“ auf „Flush Cache“ klicken.', 'source' => 'https://www.siteground.com/kb/disable-dynamic-caching-website'],
                ['title' => '.htaccess gilt nicht für alles', 'text' => 'Mit „NGINX Direct Delivery“ umgehen Bilder, CSS und JavaScript die .htaccess. Die Live-Prüfung zeigt, ob die Sperren greifen.', 'source' => 'https://www.siteground.com/kb/block-ai-crawlers'],
                ['title' => 'Cronjob', 'text' => 'Laut Nutzungsregeln mindestens 30 Minuten Abstand einhalten, passend ist die Vorlage „Twice Per Hour“.', 'source' => 'https://www.siteground.com/kb/fair-use-siteground-hosting'],
            ]],
            'strato' => ['name' => 'STRATO', 'panel' => 'Kunden-Login', 'server' => '', 'tips' => [
                ['title' => 'PHP-Version umstellen', 'text' => 'Unter „Datenbanken und Webspace → PHP-Version einstellen“ PHP 8.4 oder neuer wählen.', 'source' => 'https://www.strato.de/faq/hosting/so-stellen-sie-ihre-php-version-manuell-um/'],
                ['title' => 'Alte AddType-Zeilen', 'text' => 'Eine PHP-Version per AddType in der .htaccess hat Vorrang vor der Einstellung im Kunden-Login. Alte Zeilen entfernen.', 'source' => 'https://www.strato.de/faq/hosting/so-stellen-sie-ihre-php-version-manuell-um/'],
                ['title' => 'PHP Boost und php.ini', 'text' => 'Mit PHP Boost zählt nur die php.ini im Hauptverzeichnis. Änderungen greifen teils verzögert.', 'source' => 'https://www.strato.de/faq/hosting/wie-aendere-ich-meine-php-einstellungen-im-hosting-paket/'],
                ['title' => 'HTTPS erzwingen', 'text' => 'Unter „Sicherheit → STRATO SSL“ die Option „SSL erzwingen“ aktivieren. Eine eigene Regel in der .htaccess ist dann nicht nötig.', 'source' => 'https://www.strato.de/faq/domains/so-nutzen-sie-strato-ssl/'],
            ]],
            'hosteurope' => ['name' => 'Host Europe', 'panel' => 'KIS', 'server' => '', 'tips' => [
                ['title' => 'PHP-Version umstellen', 'text' => 'Im KIS unter „Produktverwaltung → Konfigurieren → Skripte & Datenbanken → PHP-Versionen“ je Domainpfad festlegen.', 'source' => 'https://www.hosteurope.de/faq/webhosting/skripte/php-version-wechseln/'],
                ['title' => 'php_value nur in größeren Tarifen', 'text' => 'php_value in der .htaccess ist erst ab WebPack L 4 bzw. WebHosting Medium erlaubt, sonst meldet der Server „php_value not allowed here“.', 'source' => 'https://www.hosteurope.de/faq/webhosting/skripte/htaccess-anlegen-und-verwenden'],
                ['title' => 'Ohne BOM speichern', 'text' => 'Die .htaccess nicht als „UTF-8 mit BOM“ speichern. Die Prüfung auf dieser Seite erkennt und entfernt eine BOM.', 'source' => 'https://www.hosteurope.de/faq/webhosting/skripte/skript-fehler-im-error-log-1'],
                ['title' => 'HTTPS erzwingen', 'text' => 'Die 301-Regel an den Anfang der .htaccess setzen und die https-Adresse im CMS eintragen.', 'source' => 'https://www.hosteurope.de/faq/webhosting/sicherheit-ssl/http-auf-https'],
            ]],
            'domainfactory' => ['name' => 'DomainFactory', 'panel' => 'Kundenmenü', 'server' => 'Apache', 'tips' => [
                ['title' => 'PHP-Version umstellen', 'text' => 'Im Kundenmenü unter „Webspace → PHP-Einstellungen“ bei der Domain „PHP-Version editieren“ wählen.', 'source' => 'https://www.df.eu/de/support/df-faq/webhosting/skriptsprachen/php/'],
                ['title' => 'Kein php_value in der .htaccess', 'text' => 'php_value und php_flag führen laut Hilfe zu „Internal Server Error“. Werte über den php.ini-Editor im Kundenmenü setzen.', 'source' => 'https://www.df.eu/de/support/df-faq/webhosting/weitere-technische-faq/htaccess/mod-rewrite/'],
                ['title' => 'RewriteBase', 'text' => 'Greifen Rewrite-Regeln nicht, fehlt oft „RewriteBase“. Die mitgelieferte .htaccess enthält „RewriteBase /“.', 'source' => 'https://www.df.eu/de/support/df-faq/webhosting/weitere-technische-faq/htaccess/mod-rewrite/'],
                ['title' => 'Cronjob anlegen', 'text' => 'Unter „Cronjobs“ einen Profi-Cronjob anlegen, er ist auf fünf Minuten genau planbar. Einfache Cronjobs laufen nur zwischen 3 und 5 Uhr.', 'source' => 'https://www.df.eu/de/support/df-faq/webhosting/weitere-technische-faq/cronjobs/'],
            ]],
            'allinkl' => ['name' => 'ALL-INKL', 'panel' => 'KAS', 'server' => 'Apache', 'tips' => [
                ['title' => 'PHP-Version umstellen', 'text' => 'Im KAS unter „Domain“ bzw. „Subdomain“ die Version je Domain wählen.', 'source' => 'https://all-inkl.com/wichtig/anleitungen/skripte/sonstiges/migration-der-php-version/pruefung-der-php-version-im-kas_436.html'],
                ['title' => 'Alte AddHandler-Zeilen', 'text' => 'Eine PHP-Version in der .htaccess hat Vorrang vor dem KAS. Alte AddHandler-Zeilen entfernen.', 'source' => 'https://all-inkl.com/wichtig/anleitungen/skripte/sonstiges/migration-der-php-version/pruefung-der-php-version-in-der-.htaccess_437.html'],
                ['title' => 'Cronjob anlegen', 'text' => 'Im KAS unter „Tools → Cronjobs“ die Adresse von cron.php eintragen. Aufrufe sind nur per HTTP möglich.', 'source' => 'https://all-inkl.com/en/support/tutorials/kas/tools/cronjobs/setup_479.html'],
            ]],
            'netcup' => ['name' => 'netcup', 'panel' => 'Webhosting Control Panel (Plesk)', 'server' => 'nginx vor Apache', 'tips' => [
                ['title' => 'PHP-Version umstellen', 'text' => 'Bei der Domain unter „Dev Tools → PHP“ die Version wählen, verfügbar bis 8.5.', 'source' => 'https://www.netcup.com/en/helpcenter/documentation/web-hosting/php-settings'],
                ['title' => 'Proxy-Modus anlassen', 'text' => 'Unter „Hosting & DNS → Apache & nginx“ den Proxy-Modus eingeschaltet lassen. Er ist für aktuelle PHP-Versionen Voraussetzung.', 'source' => 'https://www.netcup.com/en/helpcenter/documentation/web-hosting/php-settings'],
                ['title' => 'Geplante Aufgaben', 'text' => 'Unter „Geplante Aufgaben“ cron.php eintragen und dieselbe PHP-Version wie für die Website wählen.', 'source' => 'https://helpcenter.netcup.com/en/wiki/web-hosting/interface'],
            ]],
            'mittwald' => ['name' => 'Mittwald', 'panel' => 'mStudio', 'server' => '', 'tips' => [
                ['title' => 'PHP-Version umstellen', 'text' => 'Im mStudio bei der App im Tab „Software“ die PHP-Version ändern.', 'source' => 'https://www.mittwald.de/blog/webentwicklung-design/so-aktualisierst-du-die-php-version-deiner-wordpress-website'],
                ['title' => 'Eigene PHP-Werte', 'text' => 'Werte wie memory_limit als .ini-Datei in ~/.config/php/php.d ablegen. PHP-FPM startet danach selbst neu.', 'source' => 'https://developer.mittwald.de/docs/v2/platform/workloads/php/'],
                ['title' => 'OPcache nach Updates', 'text' => 'OPcache ist aktiv. Nach einem Update kann es kurz dauern, bis neuer Code gilt.', 'source' => 'https://developer.mittwald.de/docs/v2/platform/workloads/php/'],
                ['title' => 'Backups planen', 'text' => 'Backup-Zeitpläne sichern das Projekt automatisch, höchstens stündlich, mit einer Aufbewahrung von 7 bis 400 Tagen.', 'source' => 'https://developer.mittwald.de/docs/v2/cli/reference/backup/'],
            ]],
            'webgo' => ['name' => 'webgo', 'panel' => 'Kundenportal', 'server' => 'Apache mit PHP-FPM', 'tips' => [
                ['title' => 'PHP-Version umstellen', 'text' => 'Unter „Domains“ die Einstellungen der Domain öffnen und PHP 8.4 oder 8.5 wählen.', 'source' => 'https://webgo.de/faq/wie-aendere-ich-die-php-version-pro-domain-im-webhosting'],
                ['title' => 'Standardversion', 'text' => 'Die Auswahl unter „Webserver“ gilt nur für neue Domains. Bestehende Domains einzeln umstellen.', 'source' => 'https://webgo.de/faq/wie-aendere-ich-die-php-version'],
                ['title' => 'Kein php_value in der .htaccess', 'text' => 'Seit Mai 2026 funktionieren php_value und php_flag dort nicht mehr. Werte in die .user.ini oder die php.ini im Kundenportal übertragen.', 'source' => 'https://webgo.de/faq/php-einstellungen-in-der-htaccess-funktionieren-nicht-mehr'],
            ]],
            'ovhcloud' => ['name' => 'OVHcloud', 'panel' => 'OVHcloud Control Panel', 'server' => '', 'tips' => [
                ['title' => 'PHP-Version per .ovhconfig', 'text' => 'Die PHP-Version steht in der Datei .ovhconfig, verfügbar sind unter anderem 8.4 und 8.5. Mit „app.engine=php“ läuft PHP-FPM.', 'source' => 'https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/configure-your-web-hosting'],
                ['title' => 'Ort der .ovhconfig', 'text' => 'Die Datei wirkt nur im Stammverzeichnis des Pakets oder eine Ebene darunter, z. B. in /www.', 'source' => 'https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/configure-your-web-hosting'],
                ['title' => 'Cronjobs', 'text' => 'Eine Aufgabe läuft höchstens einmal pro Stunde. Nach 10 Fehlversuchen schaltet OVHcloud sie ab.', 'source' => 'https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/cron-tasks'],
                ['title' => 'CDN bei Änderungen', 'text' => 'Während Umbauten den Dev-Modus des CDN einschalten, er schaltet den Cache ab.', 'source' => 'https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/cdn-how-to-use-cdn'],
            ]],
        ];
    }

    /** Vorschlag aus Merkmalen der Installation, sonst leer. */
    public static function guess(string $root): string
    {
        $root = rtrim($root, '/\\');
        if ($root !== '' && (@is_file($root . '/.ovhconfig') || @is_file(dirname($root) . '/.ovhconfig'))) {
            return 'ovhcloud';
        }

        return '';
    }

    /**
     * Hinweise, die für jeden Hoster gelten.
     *
     * @return list<array{title:string,text:string}>
     */
    public static function general(): array
    {
        return [
            ['title' => 'PHP und OPcache', 'text' => '365CMS braucht PHP 8.4.1 oder neuer. OPcache einschalten, falls der Tarif es anbietet, und memory_limit auf mindestens 256 MB setzen.'],
            ['title' => 'HTTPS', 'text' => 'Zertifikat einrichten und HTTP dauerhaft (301) auf HTTPS leiten, am besten im Kundencenter statt in der .htaccess.'],
            ['title' => 'Server-Cache und CDN', 'text' => 'Adressen unter /admin, /member und /cms-login vom Cache ausnehmen, sonst sehen Angemeldete fremde oder veraltete Seiten.'],
            ['title' => 'Cronjob', 'text' => 'cron.php alle 5 Minuten aufrufen, wenn der Tarif das zulässt. Beispiele für den Aufruf stehen unter Diagnose → Cron-Status.'],
            ['title' => 'Backups und Protokolle', 'text' => 'CMS_BACKUP_PATH und CMS_PRIVATE_PATH auf Ordner außerhalb des Webroots legen, falls der Tarif das erlaubt.'],
        ];
    }
}
