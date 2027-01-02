<?php
/**
 * Editor.js Media- und Link-API-Service.
 *
 * @package CMSv2\Services
 */

declare(strict_types=1);

namespace CMS\Services\EditorJs;

use CMS\Json;
use CMS\Logger;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Media\TemporaryUploads;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorJsMediaService
{
    private const MAX_JSON_BODY_BYTES = 65536;

    private readonly EditorJsRequestGuard $requestGuard;
    private readonly EditorJsUploadService $uploadService;
    private readonly EditorJsRemoteMediaService $remoteMediaService;
    private readonly EditorJsImageLibraryService $imageLibraryService;

    public function __construct()
    {
        $this->requestGuard = new EditorJsRequestGuard();
        $this->uploadService = new EditorJsUploadService();
        $this->remoteMediaService = new EditorJsRemoteMediaService($this->uploadService);
        $this->imageLibraryService = new EditorJsImageLibraryService();
    }

    public function handleMediaApiRequest(): void
    {
        try {
            $access = $this->requestGuard->ensureEditorAccess();
            $this->requestGuard->verifyMediaToken();

            $action = (string) ($_POST['action'] ?? $_GET['action'] ?? '');
            $payload = $this->getJsonInput();
            $requestContext = array_merge($_GET, $_POST, $payload);

            // Audit 4.3 QUER-02: Für Nicht-Admins nur Bilder nach den Regeln der Mitglieder-Uploads, in ihren eigenen
            // Ordner und ohne frei wählbares Ziel (content_type/content_slug); Datei-Uploads und Bildbibliothek nur Admins.
            if (!$access['admin'] && DelegatedAdminAccess::isEditor()) {
                $contentType = is_string($requestContext['content_type'] ?? null) ? $requestContext['content_type'] : '';
                if (TemporaryUploads::mayUpload($contentType, match ($action) { 'upload_featured' => 'image', 'upload_file' => 'text', default => '' })) {
                    $access['editor'] = $contentType;
                }
                $access['library'] = TemporaryUploads::opensLibrary();
            }
            EditorJsMediaPolicy::assertAllowed($action, $access, \CMS\Services\MediaService::getInstance()->getSettings());
            // Audit 4.3.6 INJECT-05: Abrufe fremder URLs (Link-Vorschau, Bild per URL) je Konto begrenzen.
            $this->requestGuard->enforceRemoteFetchLimit($action, $access);
            if (($access['editor'] ?? '') !== '' && in_array($action, EditorJsMediaPolicy::EDITOR_UPLOAD_ACTIONS, true)) {
                $this->json($this->uploadForEditor($action, TemporaryUploads::folder($access['editor'], $access['user_id']), $payload));
                return;
            }
            if (!$access['admin']) {
                $memberTarget = EditorJsMediaPolicy::memberTargetPath($access['user_id']);
                $remoteUrl = ['url' => (string) ($payload['url'] ?? $_POST['url'] ?? $_GET['url'] ?? '')];
                // Audit 4.3.6 FILES-05: Editor.js-Bilder zählen auf das Upload-Kontingent des Mitglieds.
                switch ($action) {
                    case 'upload_image':
                        $this->json($this->uploadService->uploadFile('image', true, $memberTarget, [], $_FILES, true, $access['user_id']));
                        return;
                    case 'fetch_image':
                        $this->json($this->remoteMediaService->fetchImageByUrl($payload, $remoteUrl, $memberTarget, true, $access['user_id']));
                        return;
                }
            }

            switch ($action) {
                case 'list_images':
                    $filenamePrefix = trim(\CMS\Http\Request::stringFromGet('filename_prefix'));
                    $pathPrefix = trim(\CMS\Http\Request::stringFromGet('path_prefix'));
                    $this->json($this->imageLibraryService->listImages($filenamePrefix, $pathPrefix));
                    break;

                case 'list_files':
                    $this->json($this->imageLibraryService->listFiles(is_string($_GET['type'] ?? null) ? $_GET['type'] : ''));
                    break;

                case 'upload_image':
                    $this->json($this->uploadService->uploadFile('image', true, 'editorjs', $_POST, $_FILES));
                    break;

                case 'upload_featured':
                    $this->json($this->uploadService->uploadFeaturedImage($_POST, $_FILES));
                    break;

                case 'upload_file':
                    $this->json($this->uploadService->uploadFile('file', false, 'editorjs', $_POST, $_FILES));
                    break;

                case 'fetch_image':
                    $this->json($this->remoteMediaService->fetchImageByUrl($payload, $requestContext));
                    break;

                case 'fetch_link':
                    $this->json($this->remoteMediaService->fetchLinkMetadata($payload, $requestContext));
                    break;

                default:
                    $this->json([
                        'success' => 0,
                        'message' => 'Unbekannte Editor.js-Media-Aktion.',
                    ], 400);
            }
        } catch (\Throwable $e) {
            $status = $e->getCode();
            if ($status < 400 || $status > 599) {
                $status = 500;
            }

            Logger::instance()->withChannel('editorjs.media')->warning('Editor.js-Media-Anfrage fehlgeschlagen', [
                'action' => (string) ($_POST['action'] ?? $_GET['action'] ?? ''),
                'status' => $status,
                'exception' => get_class($e),
                'message' => $this->sanitizeLogMessage($e->getMessage()),
            ]);

            $this->json([
                'success' => 0,
                'message' => $status >= 500
                    ? 'Editor.js-Media-Anfrage konnte nicht verarbeitet werden. Bitte Logs prüfen.'
                    : $this->sanitizeClientMessage($e->getMessage()),
            ], $status);
        }
    }

    /**
     * Hochladen mit `content.editors`: immer in den temporären Ordner des Kontos, ohne frei wählbares Ziel. Typen und Größe gelten wie für
     * die Redaktion.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function uploadForEditor(string $action, string $folder, array $payload): array
    {
        return match ($action) {
            'upload_featured' => $this->uploadService->uploadFeaturedImage($_POST, $_FILES, $folder),
            'fetch_image' => $this->remoteMediaService->fetchImageByUrl($payload, ['url' => (string) ($payload['url'] ?? $_POST['url'] ?? $_GET['url'] ?? '')], $folder),
            default => $this->uploadService->uploadFile($action === 'upload_file' ? 'file' : 'image', $action !== 'upload_file', $folder, [], $_FILES),
        };
    }

    private function sanitizeClientMessage(string $message): string
    {
        $message = trim(strip_tags(str_replace(["\r", "\n", "\0"], ' ', $message)));
        $message = preg_replace('/\s+/u', ' ', $message) ?? $message;

        return $message !== '' ? $message : 'Editor.js-Media-Anfrage ist nicht erlaubt.';
    }

    private function sanitizeLogMessage(string $message): string
    {
        $message = str_replace(["\r", "\n", "\0"], ' ', $message);
        $message = preg_replace('/\s+/u', ' ', $message) ?? $message;

        return function_exists('mb_substr') ? mb_substr(trim($message), 0, 300) : substr(trim($message), 0, 300);
    }

    private function getJsonInput(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, self::MAX_JSON_BODY_BYTES + 1);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        if (strlen($raw) > self::MAX_JSON_BODY_BYTES) {
            throw new \RuntimeException('Editor.js-Media-Payload ist zu groß.', 413);
        }

        return Json::decodeArray($raw, []);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function json(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo is_string($json) ? $json : '{"success":0,"message":"JSON-Antwort konnte nicht erzeugt werden."}';
        exit;
    }
}
