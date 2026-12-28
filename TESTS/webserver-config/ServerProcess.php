<?php
/**
 * Apache, nginx und PHP-FPM als eigene Prozesse auf freien Ports, mit Konfiguration in einem Temp-Verzeichnis.
 */

declare(strict_types=1);

final class ServerProcess
{
    /** @param resource $process */
    private function __construct(private $process, private readonly string $dir, public readonly int $port, public readonly string $base)
    {
        register_shutdown_function([$this, 'stop']);
    }

    public static function apacheBinary(): string
    {
        return self::find('apache2') ?: self::find('httpd');
    }

    public static function fpmBinary(): string
    {
        foreach ([dirname(PHP_BINARY) . '/php-fpm', dirname(PHP_BINARY, 2) . '/sbin/php-fpm'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        return self::find('php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
    }

    public static function find(string $name): string
    {
        foreach (array_merge(explode(':', (string) getenv('PATH')), ['/usr/sbin', '/usr/local/sbin']) as $folder) {
            if ($folder !== '' && is_executable($folder . '/' . $name)) {
                return $folder . '/' . $name;
            }
        }

        return '';
    }

    public static function apache(string $root, int $fpmPort = 0): self
    {
        $dir = self::workDir();
        $port = self::freePort();
        $modules = '';
        foreach (['/usr/lib/apache2/modules', '/usr/lib64/httpd/modules', '/usr/local/apache2/modules'] as $folder) {
            foreach (is_dir($folder) ? ['mpm_event', 'authz_core', 'authz_host', 'access_compat', 'mime', 'dir', 'alias', 'env', 'setenvif', 'rewrite', 'headers', 'expires', 'filter', 'deflate', 'brotli', 'autoindex', 'version', 'unixd', 'proxy', 'proxy_fcgi'] : [] as $module) {
                if (is_file($folder . '/mod_' . $module . '.so')) {
                    $modules .= 'LoadModule ' . $module . '_module ' . $folder . '/mod_' . $module . ".so\n";
                }
            }
        }
        $user = function_exists('posix_getuid') && posix_getuid() === 0 ? "User www-data\nGroup www-data\n" : '';
        file_put_contents($dir . '/mime.types', "text/plain txt\ntext/css css\n");
        file_put_contents($dir . '/a.conf', $modules . $user . "ServerName 127.0.0.1\nServerRoot " . $dir . "\nListen 127.0.0.1:" . $port . "\nPidFile " . $dir . "/a.pid\nErrorLog " . $dir . "/error.log\n"
            . "DocumentRoot " . $root . "\nTypesConfig " . $dir . "/mime.types\n<Directory />\n  Options FollowSymLinks\n  AllowOverride All\n  Require all granted\n</Directory>\n"
            . ($fpmPort > 0 ? "<FilesMatch \"\\.php$\">\n  SetHandler \"proxy:fcgi://127.0.0.1:" . $fpmPort . "\"\n</FilesMatch>\n" : ''));

        return self::launch([self::apacheBinary(), '-f', $dir . '/a.conf', '-DFOREGROUND'], $dir, $port);
    }

    public static function nginx(string $binary, string $root, string $rules, int $fpmPort): self
    {
        $dir = self::workDir();
        $port = self::freePort();
        $user = function_exists('posix_getuid') && posix_getuid() === 0 ? "user www-data;\n" : '';
        $temp = '';
        foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $name) {
            $temp .= $name . '_temp_path ' . $dir . '/' . $name . ";\n";
        }
        file_put_contents($dir . '/n.conf', $user . "daemon off;\nworker_processes 1;\npid " . $dir . "/n.pid;\nerror_log " . $dir . "/error.log;\nevents { worker_connections 64; }\nhttp {\ntypes { text/plain txt; text/css css; }\naccess_log off;\n" . $temp
            . "server {\nlisten 127.0.0.1:" . $port . ";\nroot " . $root . ";\nindex index.php;\n" . $rules . "\nlocation ~ \\.php$ {\nfastcgi_pass 127.0.0.1:" . $fpmPort . ";\n"
            . "fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;\nfastcgi_param SCRIPT_NAME \$fastcgi_script_name;\nfastcgi_param DOCUMENT_ROOT \$document_root;\nfastcgi_param REQUEST_URI \$request_uri;\n"
            . "fastcgi_param QUERY_STRING \$query_string;\nfastcgi_param REQUEST_METHOD \$request_method;\nfastcgi_param CONTENT_TYPE \$content_type;\nfastcgi_param CONTENT_LENGTH \$content_length;\n"
            . "fastcgi_param SERVER_SOFTWARE nginx/\$nginx_version;\nfastcgi_param REMOTE_ADDR \$remote_addr;\nfastcgi_param SERVER_NAME \$server_name;\nfastcgi_param SERVER_PORT \$server_port;\nfastcgi_param SERVER_PROTOCOL \$server_protocol;\nfastcgi_param GATEWAY_INTERFACE CGI/1.1;\n}\n}\n}\n");

        return self::launch([$binary, '-c', $dir . '/n.conf', '-p', $dir], $dir, $port);
    }

    public static function fpm(string $binary): self
    {
        $dir = self::workDir();
        $port = self::freePort();
        $root = function_exists('posix_getuid') && posix_getuid() === 0;
        file_put_contents($dir . '/f.conf', "[global]\nerror_log = " . $dir . "/fpm.log\ndaemonize = no\n[www]\n" . ($root ? "user = root\ngroup = root\n" : '')
            . "listen = 127.0.0.1:" . $port . "\npm = static\npm.max_children = 4\ncatch_workers_output = yes\n");

        return self::launch(array_merge([$binary, '-F', '-y', $dir . '/f.conf'], $root ? ['-R'] : []), $dir, $port);
    }

    public function status(string $path): int
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        curl_exec($ch);

        return (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            self::removeTree($this->dir);
        }
    }

    public static function removeTree(string $dir): void
    {
        foreach (is_dir($dir) && !is_link($dir) ? array_diff(scandir($dir) ?: [], ['.', '..']) : [] as $entry) {
            is_dir($dir . '/' . $entry) && !is_link($dir . '/' . $entry) ? self::removeTree($dir . '/' . $entry) : @unlink($dir . '/' . $entry);
        }
        @rmdir($dir);
    }

    private static function launch(array $command, string $dir, int $port): self
    {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . '/out.log', 'a'], 2 => ['file', $dir . '/out.log', 'a']], $pipes, $dir);
        $server = new self($process, $dir, $port, 'http://127.0.0.1:' . $port);
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return $server;
            }
            usleep(50000);
        }
        $log = (string) @file_get_contents($dir . '/out.log') . (string) @file_get_contents($dir . '/error.log');
        $server->stop();
        throw new \RuntimeException(basename($command[0]) . ' startet nicht: ' . $log);
    }

    private static function workDir(): string
    {
        $dir = sys_get_temp_dir() . '/cms-server-' . bin2hex(random_bytes(5));
        mkdir($dir, 0755);

        return $dir;
    }

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
