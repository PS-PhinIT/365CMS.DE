<?php
declare(strict_types=1);

/**
 * Webserver & .htaccess – Aktionen und Daten der Adminseite (4.3.8). Die Prüfung liegt im WebServerConfigService.
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Services\WebServer\HosterCatalog;
use CMS\Services\WebServer\WebServerConfigService;
use CMS\Services\WebServer\WebServerDetector;

final class WebServerModule
{
    private readonly WebServerConfigService $service;

    public function __construct()
    {
        $this->service = new WebServerConfigService();
    }

    /** @return array<string, mixed> */
    public function getData(): array
    {
        $server = $this->service->server();
        $hoster = $this->service->hoster();

        return [
            'server' => $server,
            'servers' => WebServerDetector::catalog(),
            'overview' => $this->service->overview(),
            'live' => $this->service->lastLiveCheck(),
            'snippet' => $this->service->snippet($server['key']),
            'backups' => array_slice($this->service->backups(), 0, 15),
            'hoster' => $hoster,
            'hosters' => HosterCatalog::all(),
            'hoster_general' => HosterCatalog::general(),
            'hoster_reviewed' => HosterCatalog::REVIEWED,
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handleAction(array $post): array
    {
        if (!Auth::instance()->isAdmin() || !Auth::instance()->hasCapability('manage_settings')) {
            return ['success' => false, 'error' => 'Keine Berechtigung für diese Aktion.'];
        }
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';

        return match ($text('action')) {
            'save_server' => $this->saved($this->service->saveServer($text('server')), 'Webserver gespeichert.'),
            'save_hoster' => $this->saved($this->service->saveHoster($text('hoster')), 'Hoster gespeichert.'),
            'fix' => $this->service->fix($text('file')),
            'fix_all' => $this->service->fixAll(),
            'reset' => $this->service->reset($text('file')),
            'restore' => $this->service->restore($text('backup')),
            'live_check' => $this->liveCheck(),
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
    }

    /** @return array<string, mixed> */
    private function saved(bool $success, string $message): array
    {
        return $success ? ['success' => true, 'message' => $message] : ['success' => false, 'error' => 'Die Auswahl konnte nicht gespeichert werden.'];
    }

    /** @return array<string, mixed> */
    private function liveCheck(): array
    {
        $result = $this->service->liveCheck();
        $open = in_array('open', array_column($result['rows'], 'state'), true);

        return $result['reachable'] && !$open
            ? ['success' => true, 'message' => $result['message']]
            : ['success' => false, 'type' => $open ? 'danger' : 'warning', 'error' => $result['message']];
    }
}
