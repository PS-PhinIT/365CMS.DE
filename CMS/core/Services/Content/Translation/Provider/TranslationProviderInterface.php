<?php
/**
 * Übersetzungsdienst eines Anbieters (4.4.0, V44-11.4). Weitere Anbieter meldet ein Plugin über den Filter `cms_translation_providers`.
 */
declare(strict_types=1);

namespace CMS\Services\Content\Translation\Provider;

if (!defined('ABSPATH')) {
    exit;
}

interface TranslationProviderInterface
{
    /** Kennung aus a–z, 0–9 und Bindestrich, höchstens 40 Zeichen. */
    public function slug(): string;

    public function label(): string;

    /**
     * Übersetzt HTML-Ausschnitte. Reihenfolge und Anzahl bleiben gleich, Tags und Attribute bleiben erhalten.
     *
     * @param list<string> $texts
     * @param string $source Sprachkürzel des CMS, z. B. `de`
     * @param string $target Sprachkürzel des CMS, z. B. `pt-br`
     * @return list<string>
     * @throws TranslationProviderException mit einer Meldung für die Redaktion
     */
    public function translate(array $texts, string $source, string $target, string $apiKey): array;
}
