<?php
declare(strict_types=1);

// Update-Sperre (Core-Update/FTP-Deployment): bewusst inline ohne core/, Autoloader, Datenbank und Session,
// weil die Installation währenddessen unvollständig sein kann. cache/.update.lock enthält die Ablaufzeit
// (Unix-Zeit); eine leere, manuell angelegte Datei gilt 60 Minuten. Höchstalter 60 Minuten ab Änderungszeit.
(static function (): void {
    // 4.3.4 (Audit 4.2 AP-09.3 INFO-4): Liegt das Tauschjournal eines mitten im Tausch abgebrochenen Core-Updates vor,
    // ist die Installation halb getauscht. Sperre ohne Ablauf, bis `php CMS/update-recover.php` sie auflöst; so bootet
    // nie ein halber Core und migriert nichts. Notausgang: cache/.update-swap.json von Hand löschen (nicht empfohlen).
    if (is_file(__DIR__ . '/cache/.update-swap.json')) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "365CMS: Update unterbrochen – Wiederherstellung erforderlich: php CMS/update-recover.php\n");
            exit(75);
        }
        http_response_code(503);
        header('Retry-After: 120');
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex');
        $swapPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
        if (preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2})?/)?api(?:/|$)#i', $swapPath) === 1 || basename(__FILE__) === 'cron.php') {
            header('Content-Type: application/json; charset=utf-8');
            echo '{"success":false,"error":"update_interrupted","retry_after":120}';
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex"><title>Wartung</title></head><body><h1>Wartung</h1><p>Update unterbrochen – Wiederherstellung erforderlich. Die Website ist vorübergehend nicht erreichbar.</p></body></html>';
        }
        exit;
    }
    // 4.4.6: Merker eines mitten im Datenbank-Import abgebrochenen `backup:restore`: Die Datenbank ist unvollständig. Sperre ohne
    // Ablauf, bis die Wiederherstellung durchgelaufen ist. Notausgang ohne Konsole: cache/.restore-journal.json löschen.
    $restorePending = is_file(__DIR__ . '/cache/.restore-journal.json');
    $lockFile = __DIR__ . '/cache/.update.lock';
    $lockMtime = is_file($lockFile) ? (int) @filemtime($lockFile) : 0;
    if ($lockMtime <= 0 && !$restorePending) {
        return;
    }
    $lockUntil = (int) trim((string) @file_get_contents($lockFile, false, null, 0, 32));
    $lockUntil = $lockUntil > 0 ? min($lockUntil, $lockMtime + 3600) : $lockMtime + 3600;
    if ($lockUntil <= time() && !$restorePending) {
        return; // abgelaufene bzw. hängen gebliebene Sperre ignorieren
    }
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $restorePending
            ? "365CMS: Wiederherstellung läuft oder wurde abgebrochen; Stand mit: php CMS/cli.php status\n"
            : "365CMS: Update läuft, bitte später erneut versuchen.\n");
        exit(75);
    }
    $retryAfter = (string) ($restorePending ? 120 : max(5, min(120, $lockUntil - time())));
    http_response_code(503);
    header('Retry-After: ' . $retryAfter);
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex');
    $lockPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
    if (preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2})?/)?api(?:/|$)#i', $lockPath) === 1 || basename(__FILE__) === 'cron.php') {
        header('Content-Type: application/json; charset=utf-8');
        echo '{"success":false,"error":"' . ($restorePending ? 'restore_pending' : 'maintenance') . '","retry_after":' . $retryAfter . '}';
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex"><title>Wartung</title></head><body><h1>Wartung</h1><p>' . ($restorePending
            ? 'Eine Sicherung wird wiederhergestellt. Die Website ist vorübergehend nicht erreichbar.'
            : 'Die Website wird gerade aktualisiert. Bitte in wenigen Augenblicken erneut versuchen.') . '</p></body></html>';
    }
    exit;
})();

$truncateForLog = static function (string $value, int $limit = 400): string {
    $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');
    if ($value === '') {
        return '';
    }

    if (function_exists('mb_substr')) {
        return (string) mb_substr($value, 0, $limit, 'UTF-8');
    }

    return substr($value, 0, $limit);
};

$normalizeCronTask = static function (mixed $task): string {
    $task = strtolower(trim((string) $task));
    if ($task === '' || $task === 'default') {
        return 'all';
    }

    if (str_starts_with($task, 'hook:')) {
        $task = substr($task, 5);
    }

    $task = preg_replace('/[^a-z0-9_-]+/', '', $task) ?? '';
    return $task !== '' ? $task : 'all';
};

$normalizeCronLimit = static function (mixed $limit): ?int {
    if ($limit === null || $limit === '') {
        return null;
    }

    $normalized = filter_var($limit, FILTER_VALIDATE_INT);
    if ($normalized === false) {
        return null;
    }

    return min(100, max(1, (int) $normalized));
};

$webCronTokenSource = 'none';

$getWebCronToken = static function () use (&$webCronTokenSource): string {
    $headerToken = trim((string) ($_SERVER['HTTP_X_CMS_CRON_TOKEN'] ?? $_SERVER['HTTP_X_CRON_TOKEN'] ?? ''));
    if ($headerToken !== '') {
        $webCronTokenSource = 'header';
        return $headerToken;
    }

    $queryToken = trim((string) ($_GET['token'] ?? ''));
    if ($queryToken !== '') {
        $webCronTokenSource = 'query';
    }

    return $queryToken;
};

$isHttpsRequest = static function (): bool {
    if (PHP_SAPI === 'cli') {
        return false;
    }

    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }

    $forwardedProto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    if (in_array($forwardedProto, ['https', 'wss'], true)) {
        return true;
    }

    $forwardedSsl = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? ''));
    if (in_array($forwardedSsl, ['on', '1', 'true'], true)) {
        return true;
    }

    $frontEndHttps = strtolower((string) ($_SERVER['HTTP_FRONT_END_HTTPS'] ?? ''));
    return in_array($frontEndHttps, ['on', '1'], true);
};

$normalizeOutputMode = static function (mixed $mode, bool $isCli): string {
    $mode = strtolower(trim((string) $mode));

    return match ($mode) {
        'json', 'application/json' => 'json',
        'text', 'plain', 'txt' => 'text',
        'quiet', 'silent', 'none' => 'quiet',
        default => $isCli ? 'quiet' : 'quiet',
    };
};

ob_start();

if (!defined('CMS_CRON_RUNNING')) {
    define('CMS_CRON_RUNNING', true);
}

require_once __DIR__ . '/config.php';

spl_autoload_register(function ($class) {
    $prefix = 'CMS\\';
    $baseDir = __DIR__ . '/core/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relativeClass = substr($class, $len);
    $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

if (PHP_SAPI !== 'cli') {
    \CMS\CacheManager::instance()->sendResponseHeaders('private');
}

$outputMode = 'quiet';

$respond = static function (array $payload, int $statusCode = 200) use (&$outputMode): void {
    $capturedOutput = trim((string) ob_get_clean());

    if ($capturedOutput !== '' && $outputMode !== 'quiet') {
        $payload['captured_output'] = $capturedOutput;
    }

    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code($outputMode === 'quiet' && $statusCode >= 200 && $statusCode < 300 ? 204 : $statusCode);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
    }

    if (PHP_SAPI !== 'cli' && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
        exit($statusCode === 200 ? 0 : 1);
    }

    if ($outputMode === 'quiet') {
        exit($statusCode === 200 ? 0 : 1);
    }

    if ($outputMode === 'text') {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Content-Type: text/plain; charset=UTF-8');
        }

        $lines = [
            'success=' . (!empty($payload['success']) ? '1' : '0'),
            'task=' . (string) ($payload['task'] ?? ''),
            'mode=' . (string) ($payload['mode'] ?? (PHP_SAPI === 'cli' ? 'cli' : 'web')),
        ];

        if (!empty($payload['error'])) {
            $lines[] = 'error=' . (string) $payload['error'];
        }

        if (!empty($payload['captured_output'])) {
            $lines[] = 'captured_output=' . (string) $payload['captured_output'];
        }

        echo implode(PHP_EOL, $lines) . PHP_EOL;
        exit($statusCode === 200 ? 0 : 1);
    }

    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('Content-Type: application/json; charset=UTF-8');
    }

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (!is_string($json)) {
        $json = '{"success":false,"error":"JSON-Ausgabe fehlgeschlagen."}';
    }

    echo $json . PHP_EOL;
    exit($statusCode === 200 ? 0 : 1);
};

try {
    $task = 'all';
    $limit = null;
    $force = false;
    $token = '';
    $outputMode = $normalizeOutputMode(null, PHP_SAPI === 'cli');

    if (PHP_SAPI === 'cli') {
        foreach (array_slice($_SERVER['argv'] ?? [], 1) as $argument) {
            if (str_starts_with($argument, '--task=')) {
                $task = $normalizeCronTask(substr($argument, 7));
                continue;
            }
            if (str_starts_with($argument, '--limit=')) {
                $limit = $normalizeCronLimit(substr($argument, 8));
                continue;
            }
            if ($argument === '--force=1' || $argument === '--force' || $argument === '--force=true') {
                $force = true;
                continue;
            }
            if (in_array($argument, ['--json', '--verbose'], true)) {
                $outputMode = 'json';
                continue;
            }
            if ($argument === '--text') {
                $outputMode = 'text';
                continue;
            }
            if ($argument === '--quiet' || $argument === '--silent') {
                $outputMode = 'quiet';
            }
        }
    } else {
        $requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($requestMethod, ['GET', 'HEAD'], true)) {
            $respond([
                'success' => false,
                'error' => 'HTTP-Methode für Cron nicht erlaubt.',
            ], 405);
        }

        $task = $normalizeCronTask($_GET['task'] ?? 'all');
        $limit = $normalizeCronLimit($_GET['limit'] ?? null);
        $force = !empty($_GET['force']);
        $token = $getWebCronToken();

        if ($webCronTokenSource === 'query' && !$isHttpsRequest()) {
            if (class_exists('CMS\\Logger')) {
                CMS\Logger::instance()->withChannel('cron')->warning('Web-Cron wurde mit Query-Token ohne HTTPS aufgerufen. Header-Token über X-CMS-Cron-Token wird empfohlen.', [
                    'task' => $task,
                    'remote_addr' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                ]);
            } else {
                error_log('365CMS Cron: Query-Token ohne HTTPS verwendet. Header-Token wird empfohlen.');
            }
        }

        if (!empty($_GET['verbose'])) {
            $outputMode = 'json';
        } elseif (!empty($_GET['text'])) {
            $outputMode = 'text';
        } elseif (!empty($_GET['quiet'])) {
            $outputMode = 'quiet';
        } else {
            $outputMode = $normalizeOutputMode($_GET['format'] ?? null, false);
        }
    }
    if (PHP_SAPI !== 'cli') {
        $config = CMS\Services\MailQueueService::getInstance()->getConfiguration();
        $expectedToken = (string) ($config['cron_token'] ?? '');
        if ($expectedToken === '' || !hash_equals($expectedToken, $token)) {
            $respond([
                'success' => false,
                'error' => 'Ungültiger oder fehlender Cron-Token.',
            ], 403);
        }
    }

    // Als root angelegte Dateien wären für PHP im Webserver nicht mehr schreibbar (Audit 4.3.6 UPD-04, Sperre seit 4.4.0).
    if (CMS\Services\CronRunnerService::refusesRoot(CMS\Ops\OpsContext::effectiveUid())) {
        CMS\Services\CronRunnerService::recordRefusedRootRun($task);
        fwrite(STDERR, "365CMS: cron.php läuft nicht als root. Den Cron in der Crontab des Webserver-Benutzers eintragen (crontab -u <Webserver-Benutzer> -e). Ausnahme: define('CMS_CRON_ALLOW_ROOT', true); in config/app.php\n");
        $respond([
            'success' => false,
            'task' => $task,
            'error_code' => 'root_refused',
            'error' => 'cron.php läuft nicht als root.',
        ], 403);
    }

    // Der Runner fängt Ausnahmen selbst; ein Ausfall der Datenbank soll unten mit Klartext enden.
    CMS\Database::instance();

    $runnerResult = CMS\Services\CronRunnerService::getInstance()->run([
        'task' => $task,
        'limit' => $limit,
        'force' => $force,
        'mode' => PHP_SAPI === 'cli' ? 'cli' : 'web',
        'source' => 'cron.php',
    ]);
    $runnerResult['scheduler_library'] = class_exists(\Poliander\Cron\CronExpression::class)
        ? 'poliander/cron'
        : 'fallback-interval';

    $statusCode = match ((string) ($runnerResult['error_code'] ?? '')) {
        'invalid_task' => 400,
        'lock_active' => 429,
        default => !empty($runnerResult['success']) ? 200 : 500,
    };

    $respond($runnerResult, $statusCode);
} catch (Throwable $e) {
    $message = $truncateForLog($e->getMessage());
    if (class_exists('CMS\\Logger')) {
        CMS\Logger::instance()->withChannel('cron')->error('Cron entrypoint failed.', [
            'exception_class' => get_class($e),
            'exception_message' => $message,
            'file' => $truncateForLog($e->getFile(), 220),
            'line' => (int) $e->getLine(),
        ]);
    } else {
        error_log('365CMS Cron entrypoint failed: ' . get_class($e) . ' - ' . $message);
    }

    // 4.4.6: Datenbank nicht erreichbar. Ohne Formatwunsch blieb die Antwort leer; der Grund gehört in die Mail des Cron-Dienstes.
    if (class_exists('CMS\\Database', false) && CMS\Database::isConnectionFailure($e)) {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Retry-After: 120');
        }
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "365CMS: cron.php: Die Datenbank ist nicht erreichbar oder lehnt die Zugangsdaten ab.\n");
        } elseif ($outputMode === 'quiet') {
            $outputMode = 'text';
        }
        $respond([
            'success' => false,
            'error_code' => 'database_unavailable',
            'error' => 'Die Datenbank ist nicht erreichbar.',
        ], 503);
    }

    $respond([
        'success' => false,
        'error' => 'Cron-Lauf fehlgeschlagen. Details wurden intern protokolliert.',
    ], 500);
}
