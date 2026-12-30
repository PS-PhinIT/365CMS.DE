<?php
declare(strict_types=1);

namespace CMS\Services\Content\Translation\Provider;

if (!defined('ABSPATH')) {
    exit;
}

/** Google Cloud Translation, Basic (v2). Der Schlüssel steht im Kopf der Anfrage, damit er in keiner Adresse und keinem Protokoll landet. */
final class GoogleTranslateProvider extends AbstractHttpTranslationProvider
{
    private const string ENDPOINT = 'https://translation.googleapis.com/language/translate/v2';
    private const array CODES = ['pt' => 'pt-PT', 'pt-br' => 'pt-BR', 'nb' => 'no'];

    #[\Override]
    public function slug(): string
    {
        return 'google';
    }

    #[\Override]
    public function label(): string
    {
        return 'Google Translate';
    }

    #[\Override]
    public function translate(array $texts, string $source, string $target, string $apiKey): array
    {
        $data = $this->request(self::ENDPOINT, 'X-Goog-Api-Key: ' . $apiKey, [
            'q' => $texts,
            'source' => $source,
            'target' => self::CODES[$target] ?? $target,
            'format' => 'html',
        ]);

        return $this->texts($texts, $data['data']['translations'] ?? null, 'translatedText');
    }

    #[\Override]
    protected function message(int $status, array $data): string
    {
        $error = is_array($data['error'] ?? null) ? $data['error'] : [];
        $reasons = [];
        foreach ([...(is_array($error['details'] ?? null) ? $error['details'] : []), ...(is_array($error['errors'] ?? null) ? $error['errors'] : [])] as $row) {
            $reasons[] = is_array($row) && is_string($row['reason'] ?? null) ? $row['reason'] : '';
        }
        if (in_array('API_KEY_INVALID', $reasons, true)) {
            return 'Google Translate lehnt den API-Schlüssel ab.';
        }
        if (array_intersect(['dailyLimitExceeded', 'userRateLimitExceeded', 'rateLimitExceeded', 'quotaExceeded'], $reasons) !== []) {
            return 'Das Kontingent bei Google Translate ist aufgebraucht.';
        }

        return $status === 403 ? 'Google Translate lehnt den API-Schlüssel ab, oder die Cloud Translation API ist im Google-Projekt nicht eingeschaltet.' : parent::message($status, $data);
    }
}
