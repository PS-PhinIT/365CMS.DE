<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Json;
use CMS\Logger;
use CMS\Services\AI\AiQuotaExceededException;
use CMS\Services\AI\AiService;
use CMS\Services\Content\Translation\EditorJsTextMap;

/** Kurztext aus dem Inhalt vorschlagen oder den vorhandenen überarbeiten (4.4.3, F8-8). */
final class AiAssistModule
{
    private const int MAX_EDITOR_JSON_LENGTH = 500000;
    /** Wie das Feld `excerpt` im Editor */
    private const int MAX_EXCERPT = 1000;

    /** @return array{success: bool, error?: string, text?: string} */
    public function draft(string $task, string $locale, string $title, string $excerpt, string $editorJson, int $userId): array
    {
        $title = mb_substr($title, 0, 255);
        $excerpt = mb_substr($excerpt, 0, self::MAX_EXCERPT);
        if (strlen($editorJson) > self::MAX_EDITOR_JSON_LENGTH) {
            return ['success' => false, 'error' => 'Der Text ist zu lang.'];
        }
        $source = $task === 'rewrite' ? $excerpt : self::plainText($editorJson);
        if (trim($source) === '') {
            return ['success' => false, 'error' => $task === 'rewrite' ? 'Der Kurztext ist noch leer.' : 'Der Inhalt ist noch leer.'];
        }
        try {
            $result = AiService::getInstance()->generateContentDraft([
                'user_id' => $userId,
                'task' => $task === 'rewrite' ? 'rewrite' : 'teaser',
                'brief' => $title,
                'context' => $source,
                'locale' => $locale,
            ]);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.ai-assist')->warning('KI-Hilfe im Editor fehlgeschlagen.', ['task' => $task, 'exception' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300), 'user_id' => $userId]);
            AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'ai.content.creator.failed', 'KI-Hilfe im Editor fehlgeschlagen.', 'content_entry', null, ['task' => $task, 'exception' => $e::class, 'user_id' => $userId], 'warning');

            return ['success' => false, 'error' => $e instanceof AiQuotaExceededException ? $e->getMessage() : 'Der KI-Dienst hat nicht geantwortet. Bitte später noch einmal versuchen.'];
        }
        $telemetry = (array) ($result['telemetry'] ?? []);
        AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'ai.content.creator.processed', 'KI-Hilfe im Editor genutzt.', 'content_entry', null, array_filter([
            'user_id' => $userId,
            'provider' => (string) ($result['provider']['slug'] ?? ''),
            'task' => $task,
            'locale' => $locale,
            'input_char_count' => $telemetry['input_char_count'] ?? null,
            'duration_ms' => (int) ($telemetry['duration_ms'] ?? 0),
        ], static fn (mixed $value): bool => $value !== '' && $value !== null), 'info');

        return ['success' => true, 'text' => mb_substr((string) ($result['draft']['content'] ?? ''), 0, self::MAX_EXCERPT)];
    }

    private static function plainText(string $editorJson): string
    {
        $document = Json::decodeArray($editorJson, []);
        $parts = [];
        EditorJsTextMap::map(is_array($document['blocks'] ?? null) ? $document : ['blocks' => []], static function (string $text) use (&$parts): string {
            $parts[] = trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return $text;
        });

        return implode("\n", array_filter($parts, static fn (string $part): bool => $part !== ''));
    }
}
