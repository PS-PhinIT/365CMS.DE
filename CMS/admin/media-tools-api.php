<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Medien-Werkzeuge – JSON-Endpunkt „Vorschaubilder neu erzeugen“
 * Route: /admin/media-tools-api (POST, Token `admin_media_tools_api`, Capability `manage_media`)
 *
 * Aktionen: start (webp=0|1; übernimmt einen laufenden Auftrag), step, cancel, status.
 * Vertrag von step/cancel: assets/js/admin-batch-runner.js.
 */

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Logger;
use CMS\Security;
use CMS\Services\BatchJobService;
use CMS\Services\Media\AvifDerivativeService;
use CMS\Services\Media\AvifRegenerationService;
use CMS\Services\Media\MediaUsageRebuildService;
use CMS\Services\Media\ThumbnailRegenerationService;
use CMS\Services\Media\WebpConversionService;

\CMS\CacheManager::instance()->sendResponseHeaders('private');

header('Content-Type: application/json; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow, noarchive');

function cms_admin_media_tools_api_respond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function cms_admin_media_tools_api_error(int $status, string $key): never
{
    cms_admin_media_tools_api_respond($status, ['success' => false, 'error' => (string) __($key)]);
}

if (!Auth::instance()->isAdmin() || !Auth::instance()->hasCapability('manage_media')) {
    cms_admin_media_tools_api_error(403, 'media_tools.error.forbidden');
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    cms_admin_media_tools_api_error(405, 'media_tools.error.post_only');
}
if (!Security::instance()->verifyPersistentToken((string) ($_POST['csrf_token'] ?? ''), 'admin_media_tools_api')) {
    cms_admin_media_tools_api_error(403, 'media_tools.error.token');
}

$userId = (int) (Auth::instance()->getCurrentUser()->id ?? 0);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$action = strtolower(trim((string) ($_POST['action'] ?? '')));
$jobId = max(0, (int) ($_POST['job_id'] ?? 0));
$jobs = BatchJobService::getInstance();
// 4.1.0: drei Aufträge – Vorschaubilder (Standard), „AVIF nachgenerieren“ (job=avif, 2a) und „Verwendungsindex neu
// aufbauen“ (job=usage, 2b). Für step/cancel entscheidet der Typ des gespeicherten Auftrags, nicht das Formularfeld.
// 4.3.7: job=webp (WebP-Massenkonvertierung) startet nur die Performance-Seite; hier wird fortgesetzt und abgebrochen.
$jobKinds = [AvifRegenerationService::JOB_TYPE => 'avif', MediaUsageRebuildService::JOB_TYPE => 'usage', WebpConversionService::JOB_TYPE => 'webp'];
$requestedKind = (string) ($_POST['job'] ?? '');
$kind = in_array($requestedKind, ['avif', 'usage', 'webp'], true) ? $requestedKind : 'thumbnails';
if ($jobId > 0 && in_array($action, ['step', 'cancel'], true)) {
    $storedJob = $jobs->find($jobId);
    $kind = $jobKinds[(string) ($storedJob['type'] ?? '')] ?? 'thumbnails';
}
if ($kind === 'webp' && !Auth::instance()->hasCapability('manage_settings')) {
    cms_admin_media_tools_api_error(403, 'media_tools.error.forbidden');
}
$service = match ($kind) {
    'webp' => WebpConversionService::getInstance(),
    'avif' => AvifRegenerationService::getInstance(),
    'usage' => MediaUsageRebuildService::getInstance(),
    default => ThumbnailRegenerationService::getInstance(),
};
$auditPrefix = 'media.' . $kind;
$public = static fn (?array $job): ?array => $job !== null ? $jobs->toPublic($job) : null;

try {
    switch ($action) {
        case 'start':
            if ($kind === 'webp') {
                $activeWebpJob = $service->activeJob();
                if ($activeWebpJob === null) {
                    cms_admin_media_tools_api_error(404, 'media_tools.error.unknown_job');
                }
                cms_admin_media_tools_api_respond(200, ['success' => true, 'resumed' => true, 'job' => $public($activeWebpJob)]);
            }
            if ($kind === 'usage') {
                $started = $service->start($userId > 0 ? $userId : null);
                if (!$started['resumed']) {
                    AuditLogger::instance()->log(AuditLogger::CAT_SYSTEM, 'media.usage.start', 'Verwendungsindex neu aufbauen gestartet', 'batch_job', (int) $started['job']['id'], ['total' => (int) $started['job']['total']]);
                }
                cms_admin_media_tools_api_respond(200, ['success' => true, 'resumed' => $started['resumed'], 'job' => $public($started['job'])]);
            }
            if ($kind === 'avif') {
                if (!AvifDerivativeService::getInstance()->isSupported()) {
                    cms_admin_media_tools_api_error(409, 'media_tools.avif.unsupported');
                }
                $started = $service->start($userId > 0 ? $userId : null);
                if (!$started['resumed']) {
                    AuditLogger::instance()->log(AuditLogger::CAT_SYSTEM, 'media.avif.start', 'AVIF nachgenerieren gestartet', 'batch_job', (int) $started['job']['id'], ['total' => (int) $started['job']['total']]);
                }
                cms_admin_media_tools_api_respond(200, ['success' => true, 'resumed' => $started['resumed'], 'job' => $public($started['job'])]);
            }
            if (!\CMS\Services\ImageService::getInstance()->isAvailable()) {
                cms_admin_media_tools_api_error(409, 'media_tools.thumbs.no_library');
            }
            $webp = !empty($_POST['webp']) && (string) $_POST['webp'] !== '0';
            $started = $service->start($webp, $userId > 0 ? $userId : null);
            if (!$started['resumed']) {
                AuditLogger::instance()->log(AuditLogger::CAT_SYSTEM, 'media.thumbnails.start', 'Vorschaubilder neu erzeugen gestartet', 'batch_job', (int) $started['job']['id'], ['total' => (int) $started['job']['total'], 'webp' => $webp]);
            }
            cms_admin_media_tools_api_respond(200, ['success' => true, 'resumed' => $started['resumed'], 'job' => $public($started['job'])]);

        case 'step':
            cms_admin_media_tools_api_respond(200, ['success' => true, 'job' => $public($service->step($jobId))]);

        case 'cancel':
            $job = $service->cancel($jobId);
            if ($job === null) {
                cms_admin_media_tools_api_error(404, 'media_tools.error.unknown_job');
            }
            AuditLogger::instance()->log(AuditLogger::CAT_SYSTEM, $auditPrefix . '.cancel', match ($kind) { 'webp' => 'WebP-Konvertierung abgebrochen', 'avif' => 'AVIF nachgenerieren abgebrochen', 'usage' => 'Verwendungsindex neu aufbauen abgebrochen', default => 'Vorschaubilder neu erzeugen abgebrochen' }, 'batch_job', $jobId, ['processed' => (int) $job['processed'], 'total' => (int) $job['total']], 'warning');
            cms_admin_media_tools_api_respond(200, ['success' => true, 'job' => $public($job)]);

        case 'status':
            cms_admin_media_tools_api_respond(200, ['success' => true, 'active_job' => $public($service->activeJob()), 'latest_job' => $public($service->latestJob())]);
    }

    cms_admin_media_tools_api_error(400, 'media_tools.error.unknown_action');
} catch (\InvalidArgumentException) {
    cms_admin_media_tools_api_error(404, 'media_tools.error.unknown_job');
} catch (\Throwable $e) {
    Logger::instance()->withChannel('media')->error('Medien-Werkzeuge: Aktion fehlgeschlagen.', ['action' => $action, 'job_id' => $jobId, 'exception' => $e->getMessage()]);
    cms_admin_media_tools_api_error(500, 'media_tools.error.internal');
}
