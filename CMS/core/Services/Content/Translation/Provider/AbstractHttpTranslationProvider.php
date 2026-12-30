<?php
declare(strict_types=1);

namespace CMS\Services\Content\Translation\Provider;

use CMS\Http\Client;
use CMS\Json;

if (!defined('ABSPATH')) {
    exit;
}

/** Gemeinsamer Teil der Anbieter mit JSON-Schnittstelle: Anfrage, Wiederholung bei Überlast, Meldungen. */
abstract class AbstractHttpTranslationProvider implements TranslationProviderInterface
{
    private const int TIMEOUT = 30;
    private const int MAX_BYTES = 4_194_304;

    /** @var \Closure(string, string, array<string, mixed>): array<string, mixed> */
    private readonly \Closure $post;

    /** @param (callable(string, string, array<string, mixed>): array<string, mixed>)|null $post Ersatz für den HTTP-Client (Tests) */
    public function __construct(?callable $post = null, private readonly int $retryDelayMs = 1000)
    {
        $this->post = \Closure::fromCallable($post ?? Client::getInstance()->post(...));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    protected function request(string $url, string $authHeader, array $body): array
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        for ($attempt = 1; ; $attempt++) {
            $response = ($this->post)($url, (string) $json, [
                'headers' => [$authHeader, 'Content-Type: application/json', 'Accept: application/json'],
                'timeout' => self::TIMEOUT,
                'connectTimeout' => 5,
                'maxBytes' => self::MAX_BYTES,
                'allowedContentTypes' => ['application/json'],
            ]);
            $status = (int) ($response['status'] ?? 0);
            if (!in_array($status, [429, 503], true) || $attempt >= 3) {
                break;
            }
            usleep($this->retryDelayMs * 1000 * $attempt);
        }

        $data = Json::decodeArray((string) ($response['body'] ?? ''), []);
        if (!empty($response['success'])) {
            return is_array($data) ? $data : [];
        }
        // Ohne Status kann die Anfrage angekommen sein; dann zählt sie zum Kostenlimit.
        throw new TranslationProviderException($this->message($status, is_array($data) ? $data : []), $status === 0 || ($status >= 200 && $status < 300));
    }

    /** @param array<string, mixed> $data */
    protected function message(int $status, array $data): string
    {
        return match (true) {
            $status === 0 => $this->label() . ' ist nicht erreichbar.',
            $status === 401, $status === 403 => $this->label() . ' lehnt den API-Schlüssel ab.',
            $status === 413 => 'Der Text ist für eine Anfrage an ' . $this->label() . ' zu lang.',
            $status === 429 => $this->label() . ' nimmt gerade keine weiteren Anfragen an. Bitte später erneut versuchen.',
            $status >= 500 => $this->label() . ' ist gestört. Bitte später erneut versuchen.',
            default => sprintf('%s lehnt die Anfrage ab (Status %d).', $this->label(), $status),
        };
    }

    /**
     * @param list<string> $texts
     * @param list<mixed> $rows
     * @return list<string>
     */
    protected function texts(array $texts, mixed $rows, string $field): array
    {
        $result = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && is_string($row[$field] ?? null)) {
                $result[] = $row[$field];
            }
        }
        if (count($result) !== count($texts)) {
            throw new TranslationProviderException($this->label() . ' hat unvollständig geantwortet.', true);
        }

        return $result;
    }
}
