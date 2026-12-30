<?php
declare(strict_types=1);

namespace CMS\Services\AI;

if (!defined('ABSPATH')) {
    exit;
}

interface AiProviderInterface
{
    public function getSlug(): string;

    public function getLabel(): string;

    public function isMock(): bool;

    public function getDefaultModel(): string;

    /**
     * Nachrichten dürfen Bilder tragen (`images`, 4.4.1); jeder Anbieter wandelt sie in sein Format um.
     *
     * @param list<array{role:string,content:string,images?:list<array{mime:string,data:string}>}> $messages `data` = Base64
     * @param array<string, mixed> $options
     */
    public function complete(array $messages, array $options = []): string;

    /**
     * @param list<string> $segments
     * @param array<string, mixed> $context
     * @return list<string>
     */
    public function translateBatch(array $segments, array $context = []): array;
}