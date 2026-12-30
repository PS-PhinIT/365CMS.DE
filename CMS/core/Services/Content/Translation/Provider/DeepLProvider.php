<?php
declare(strict_types=1);

namespace CMS\Services\Content\Translation\Provider;

if (!defined('ABSPATH')) {
    exit;
}

/** DeepL API, `POST /v2/translate`. Schlüssel mit der Endung `:fx` gehören zum kostenlosen Tarif mit eigenem Host. */
final class DeepLProvider extends AbstractHttpTranslationProvider
{
    /** Zielsprachen mit Region: `en` und `pt` legt DeepL sonst selbst fest. */
    private const array TARGETS = ['en' => 'EN-US', 'pt' => 'PT-PT', 'pt-br' => 'PT-BR'];

    #[\Override]
    public function slug(): string
    {
        return 'deepl';
    }

    #[\Override]
    public function label(): string
    {
        return 'DeepL';
    }

    #[\Override]
    public function translate(array $texts, string $source, string $target, string $apiKey): array
    {
        $host = str_ends_with($apiKey, ':fx') ? 'api-free.deepl.com' : 'api.deepl.com';
        $data = $this->request('https://' . $host . '/v2/translate', 'Authorization: DeepL-Auth-Key ' . $apiKey, [
            'text' => $texts,
            'source_lang' => strtoupper($source),
            'target_lang' => self::TARGETS[$target] ?? strtoupper($target),
            'tag_handling' => 'html',
        ]);

        return $this->texts($texts, $data['translations'] ?? null, 'text');
    }

    #[\Override]
    protected function message(int $status, array $data): string
    {
        return $status === 456 ? 'Das Zeichenkontingent bei DeepL ist aufgebraucht.' : parent::message($status, $data);
    }
}
