<?php
declare(strict_types=1);

namespace CMS\Services\AI\Providers;

use CMS\Http\Client;

if (!defined('ABSPATH')) {
    exit;
}

final class AzureOpenAiProvider extends AbstractPromptingAiProvider
{
    private Client $httpClient;
    private string $endpoint;
    private string $deployment;
    private string $apiVersion;
    private string $apiKey;
    private int $timeoutSeconds;

    public function __construct(
        string $providerId,
        string $label,
        string $defaultModel,
        string $endpoint,
        string $deployment,
        string $apiVersion,
        string $apiKey,
        Client $httpClient,
        int $timeoutSeconds
    ) {
        parent::__construct($providerId, $label, $defaultModel);

        $this->endpoint = rtrim(trim($endpoint), '/');
        $this->deployment = trim($deployment);
        $this->apiVersion = trim($apiVersion);
        $this->apiKey = trim($apiKey);
        $this->httpClient = $httpClient;
        $this->timeoutSeconds = max(5, $timeoutSeconds);
    }

    /**
     * @param list<string> $segments
     * @param array<string, mixed> $context
     * @return list<string>
     */
    public function translateBatch(array $segments, array $context = []): array
    {
        if ($segments === []) {
            return [];
        }

        $prompt = $this->buildTranslationPrompt($segments, $context);
        $content = $this->complete([
            ['role' => 'system', 'content' => $prompt['system']],
            ['role' => 'user', 'content' => $prompt['user']],
        ], [
            'temperature' => 0.1,
        ]);

        return $this->extractTranslationsFromResponse($content, $segments);
    }

    /**
     * @param list<array{role:string,content:string}> $messages
     * @param array<string, mixed> $options
     */
    public function complete(array $messages, array $options = []): string
    {
        $payload = [
            'messages' => self::openAiMessages($messages),
            'temperature' => (float) ($options['temperature'] ?? 0.2),
        ];

        $response = $this->httpClient->post(
            $this->buildRequestUrl(),
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            [
                'headers' => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'api-key: ' . $this->apiKey,
                ],
                'timeout' => $this->timeoutSeconds,
                'connectTimeout' => min(5, $this->timeoutSeconds),
                'maxBytes' => 2 * 1024 * 1024,
                'allowedContentTypes' => ['application/json', 'text/plain'],
            ]
        );

        if (!$response['success']) {
            throw new \RuntimeException($this->buildTransportError($response, 'Azure OpenAI'));
        }

        try {
            $decoded = json_decode((string) $response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new \RuntimeException('Azure OpenAI lieferte keine gültige JSON-Antwort zurück.');
        }

        $content = $this->extractAssistantContent($decoded);
        if ($content === '') {
            throw new \RuntimeException('Azure OpenAI lieferte keine verwertbare Antwort zurück.');
        }

        return $content;
    }

    private function buildRequestUrl(): string
    {
        $baseEndpoint = preg_replace('#/openai(?:/.*)?$#i', '', $this->endpoint) ?? $this->endpoint;
        $baseEndpoint = rtrim($baseEndpoint, '/');

        return $baseEndpoint
            . '/openai/deployments/' . rawurlencode($this->deployment)
            . '/chat/completions?api-version=' . rawurlencode($this->apiVersion);
    }

    /** @param array<string, mixed> $payload */
    private function extractAssistantContent(array $payload): string
    {
        $content = $payload['choices'][0]['message']['content'] ?? '';

        if (is_string($content)) {
            return trim($content);
        }

        if (!is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $entry) {
            if (is_array($entry) && isset($entry['text']) && is_string($entry['text'])) {
                $parts[] = $entry['text'];
            }
        }

        return trim(implode("\n", $parts));
    }

    /** @param array<string, mixed> $response */
    private function buildTransportError(array $response, string $providerLabel): string
    {
        // Audit 4.3.6 (AIHUB-15): nur skalare Meldungen übernehmen, Fehlerobjekte nie in Text umwandeln.
        return $this->buildProviderErrorMessage(
            $response,
            $providerLabel,
            $providerLabel . '-Request ist fehlgeschlagen.',
            [['error', 'message'], ['message'], ['error']]
        );
    }
}