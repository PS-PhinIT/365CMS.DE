<?php
declare(strict_types=1);

namespace CMS\Services\AI\Providers;

use CMS\Http\Client;

if (!defined('ABSPATH')) {
    exit;
}

final class OllamaAiProvider extends AbstractPromptingAiProvider
{
    private Client $httpClient;
    private string $endpoint;
    private int $timeoutSeconds;
    /** @var list<string> */
    private array $allowedInternalHosts;

    public function __construct(
        string $providerId,
        string $label,
        string $defaultModel,
        string $endpoint,
        Client $httpClient,
        int $timeoutSeconds,
        array $allowedInternalHosts = []
    ) {
        parent::__construct($providerId, $label, $defaultModel);

        $this->endpoint = rtrim(trim($endpoint), '/');
        $this->httpClient = $httpClient;
        $this->timeoutSeconds = max(5, $timeoutSeconds);
        $this->allowedInternalHosts = array_values(array_unique(array_filter(array_map(
            static fn (mixed $host): string => strtolower(trim((string) $host)),
            $allowedInternalHosts
        ), static fn (string $host): bool => $host !== '')));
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
            'format' => 'json',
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
            'model' => $this->getDefaultModel(),
            'stream' => false,
            'format' => (string) ($options['format'] ?? ''),
            // Ollama erwartet Bilder als Base64-Liste an der Nachricht.
            'messages' => array_map(static fn (array $message): array => isset($message['images'])
                ? ['images' => array_column($message['images'], 'data')] + $message
                : $message, $messages),
            'options' => [
                'temperature' => (float) ($options['temperature'] ?? 0.2),
            ],
        ];
        if ($payload['format'] === '') {
            unset($payload['format']);
        }

        $response = $this->httpClient->post(
            $this->endpoint . '/api/chat',
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            [
                'headers' => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                'timeout' => $this->timeoutSeconds,
                'connectTimeout' => min(5, $this->timeoutSeconds),
                'maxBytes' => 2 * 1024 * 1024,
                'allowedContentTypes' => ['application/json', 'text/plain'],
                'allowedPrivateHosts' => $this->allowedInternalHosts,
            ]
        );

        if (!$response['success']) {
            throw new \RuntimeException($this->buildTransportError($response, 'Ollama'));
        }

        try {
            $decoded = json_decode((string) $response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new \RuntimeException('Ollama lieferte keine gültige JSON-Antwort zurück.');
        }

        // Audit 4.3.6 (AIHUB-15): nur Text übernehmen; ein Array/Objekt ergäbe sonst „Array to string conversion“ und „Array“.
        $content = $decoded['message']['content'] ?? $decoded['response'] ?? '';
        $content = is_string($content) ? trim($content) : '';
        if ($content === '') {
            throw new \RuntimeException('Ollama lieferte keine verwertbare Antwort zurück.');
        }

        return $content;
    }

    /** @param array<string, mixed> $response */
    private function buildTransportError(array $response, string $providerLabel): string
    {
        // Audit 4.3.6 (AIHUB-15): nur skalare Meldungen übernehmen, Fehlerobjekte nie in Text umwandeln.
        return $this->buildProviderErrorMessage(
            $response,
            $providerLabel,
            $providerLabel . '-Request ist fehlgeschlagen.',
            [['error'], ['message'], ['error', 'message']]
        );
    }
}