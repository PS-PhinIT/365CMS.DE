<?php
/**
 * Erkennt den Webserver aus den Servervariablen (4.3.8).
 *
 * @package CMSv2\Core\Services\WebServer
 */

declare(strict_types=1);

namespace CMS\Services\WebServer;

if (!defined('ABSPATH')) {
    exit;
}

final class WebServerDetector
{
    public const APACHE = 'apache';
    public const LITESPEED = 'litespeed';
    public const OPENLITESPEED = 'openlitespeed';
    public const NGINX = 'nginx';
    public const NGINX_APACHE = 'nginx_apache';
    public const IIS = 'iis';
    public const CADDY = 'caddy';
    public const OTHER = 'other';

    /** @return array<string, array{label:string,htaccess:bool,note:string}> */
    public static function catalog(): array
    {
        return [
            self::APACHE => ['label' => 'Apache', 'htaccess' => true, 'note' => 'Apache wertet .htaccess-Dateien aus, wenn AllowOverride dafür freigegeben ist.'],
            self::LITESPEED => ['label' => 'LiteSpeed Enterprise', 'htaccess' => true, 'note' => 'LiteSpeed wertet .htaccess-Dateien weitgehend wie Apache aus. Ausnahmen wie „Header setifempty“ meldet die Prüfung.'],
            self::OPENLITESPEED => ['label' => 'OpenLiteSpeed', 'htaccess' => true, 'note' => 'OpenLiteSpeed übernimmt aus .htaccess-Dateien im Wesentlichen nur Rewrite-Regeln. Dafür muss im WebAdmin beim virtuellen Host unter „Rewrite“ die Option „Auto Load from .htaccess“ aktiv sein. Nach Änderungen ist ein Neustart nötig („Graceful Restart“).'],
            self::NGINX => ['label' => 'nginx', 'htaccess' => false, 'note' => 'nginx wertet .htaccess-Dateien nicht aus. Die Regeln gehören in die Server-Konfiguration (server-Block).'],
            self::NGINX_APACHE => ['label' => 'nginx vor Apache', 'htaccess' => true, 'note' => 'Apache wertet .htaccess-Dateien aus. Liefert nginx Bilder, CSS und JavaScript selbst aus, gelten Header- und Sperrregeln der .htaccess dafür nicht. Die Live-Prüfung zeigt das.'],
            self::IIS => ['label' => 'Microsoft IIS', 'htaccess' => false, 'note' => 'IIS wertet statt der .htaccess eine web.config aus. Voraussetzung ist das IIS-Modul „URL Rewrite“.'],
            self::CADDY => ['label' => 'Caddy', 'htaccess' => false, 'note' => 'Caddy wertet .htaccess-Dateien nicht aus. Die Regeln gehören in das Caddyfile.'],
            self::OTHER => ['label' => 'Anderer Webserver', 'htaccess' => false, 'note' => 'Für diesen Webserver gibt es keine fertigen Regeln. Die Live-Prüfung zeigt, welche Ordner offen erreichbar sind.'],
        ];
    }

    /**
     * @param array<string, mixed> $server in der Regel `$_SERVER`
     * @return array{key:string,source:string,detected:bool} key ist leer, wenn nichts erkannt wurde
     */
    public static function detect(array $server, string $sapi = PHP_SAPI): array
    {
        $software = trim((string) ($server['SERVER_SOFTWARE'] ?? ''));
        $edition = (string) ($server['LSWS_EDITION'] ?? '');
        $key = match (true) {
            stripos($edition, 'openlitespeed') !== false, stripos($software, 'openlitespeed') !== false => self::OPENLITESPEED,
            stripos($software, 'litespeed') !== false, $edition !== '', $sapi === 'litespeed' => self::LITESPEED,
            stripos($software, 'microsoft-iis') !== false, isset($server['APP_POOL_ID']), isset($server['IIS_UrlRewriteModule']) => self::IIS,
            stripos($software, 'caddy') !== false => self::CADDY,
            stripos($software, 'nginx') !== false, stripos($software, 'openresty') !== false => self::NGINX,
            stripos($software, 'apache') !== false, $sapi === 'apache2handler' => self::APACHE,
            default => '',
        };

        return ['key' => $key, 'source' => $software !== '' ? $software : ($edition !== '' ? $edition : 'PHP-Schnittstelle ' . $sapi), 'detected' => $key !== ''];
    }
}
