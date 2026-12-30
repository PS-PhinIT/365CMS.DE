<?php
declare(strict_types=1);

namespace CMS\Services\AI;

use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

final class AiSettingsService
{
    public const GROUP_PROVIDERS = 'ai.providers';
    public const GROUP_FEATURES = 'ai.features';
    public const GROUP_TRANSLATION = 'ai.translation';
    public const GROUP_LOGGING = 'ai.logging';
    public const GROUP_QUOTAS = 'ai.quotas';
    public const GROUP_PROMPTS = 'ai.prompts';

    /** @var list<string> */
    public const PROVIDER_SLUGS = ['mock', 'openai', 'mistral', 'azure_openai', 'ollama', 'openrouter'];

    /** @var array<string, string> */
    public const PROVIDER_PROFILES = [
        'all' => 'Alle Funktionen',
        'editor-translation' => 'Editor.js-Übersetzung',
        'content-assist' => 'Content Assist',
        'seo-assist' => 'SEO Assist',
        'beta' => 'Nur Beta',
        'disabled' => 'Deaktiviert',
    ];

    private const PROVIDER_SECRET_PREFIX = 'provider_secret_';

    /** @var array<string, array<string, mixed>> */
    private const PROVIDER_TYPE_DEFINITIONS = [
        'mock' => [
            'label' => 'Mock Provider',
            'description' => 'Lokaler Testprovider ohne externen Live-Call.',
            'requires_secret' => false,
            'secret_label' => '',
            'live_supported' => true,
            'addable' => true,
        ],
        'ollama' => [
            'label' => 'Ollama',
            'description' => 'Lokaler oder interner Ollama-Endpunkt für echte Live-Übersetzungen.',
            'requires_secret' => false,
            'secret_label' => '',
            'live_supported' => true,
            'addable' => true,
        ],
        'azure_openai' => [
            'label' => 'Azure AI',
            'description' => 'Azure OpenAI / Azure AI Inference über Resource-Endpoint, Deployment und API-Key.',
            'requires_secret' => true,
            'secret_label' => 'API-Key',
            'live_supported' => true,
            'addable' => true,
        ],
        'openai' => [
            'label' => 'OpenAI',
            'description' => 'OpenAI Chat Completions API über zentralen AIService.',
            'requires_secret' => true,
            'secret_label' => 'API-Key',
            'live_supported' => true,
            'addable' => true,
        ],
        'mistral' => [
            'label' => 'Mistral',
            'description' => 'Mistral Chat Completions API über zentralen AIService.',
            'requires_secret' => true,
            'secret_label' => 'API-Key',
            'live_supported' => true,
            'addable' => true,
        ],
        'openrouter' => [
            'label' => 'OpenRouter',
            'description' => 'OpenRouter Chat Completions API über zentralen AIService.',
            'requires_secret' => true,
            'secret_label' => 'API-Key',
            'live_supported' => true,
            'addable' => true,
        ],
    ];

    /** @var array<string, string> */
    private const SUPPORTED_EDITORJS_BLOCK_TYPES = [
        'paragraph' => 'paragraph',
        'header' => 'header',
        'list' => 'list',
        'checklist' => 'checklist',
        'quote' => 'quote',
        'image' => 'image',
        'code' => 'code',
        'table' => 'table',
        'delimiter' => 'delimiter',
        'spacer' => 'spacer',
        'space' => 'spacer',
        'embed' => 'embed',
        'attaches' => 'attaches',
        'linktool' => 'linkTool',
        'linkTool' => 'linkTool',
        'raw' => 'raw',
        'callout' => 'callout',
        'warning' => 'warning',
        'alert' => 'alert',
        'accordion' => 'accordion',
        'imagegallery' => 'imageGallery',
        'imageGallery' => 'imageGallery',
        'mediatext' => 'mediaText',
        'mediaText' => 'mediaText',
    ];

    private const PROVIDER_SECRET_KEYS = [
        'openai_api_key',
        'mistral_api_key',
        'azure_openai_api_key',
        'openrouter_api_key',
    ];

    private static ?self $instance = null;

    private SettingsService $settings;

    /** @var list<string> Provider-IDs, deren Secret beim letzten saveProviders() wegen eines neuen Endpoint-Hosts verworfen wurde. */
    private array $secretsDroppedOnEndpointChange = [];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->settings = SettingsService::getInstance();
    }

    /** @return array<string, array<string, mixed>> */
    public static function getProviderTypeDefinitions(bool $addableOnly = false): array
    {
        if (!$addableOnly) {
            return self::PROVIDER_TYPE_DEFINITIONS;
        }

        return array_filter(
            self::PROVIDER_TYPE_DEFINITIONS,
            static fn (array $definition): bool => !empty($definition['addable'])
        );
    }

    /** @return array<string, mixed> */
    public static function getProviderTypeDefinition(string $providerType): array
    {
        $providerType = strtolower(trim($providerType));

        return self::PROVIDER_TYPE_DEFINITIONS[$providerType] ?? self::PROVIDER_TYPE_DEFINITIONS['mock'];
    }

    public static function isKnownProviderType(string $providerType): bool
    {
        return array_key_exists(strtolower(trim($providerType)), self::PROVIDER_TYPE_DEFINITIONS);
    }

    public static function isAddableProviderType(string $providerType): bool
    {
        $definition = self::getProviderTypeDefinition($providerType);

        return !empty($definition['addable']);
    }

    /** @return array<string, string> */
    public static function getProviderProfiles(): array
    {
        return self::PROVIDER_PROFILES;
    }

    /** @return array<string, mixed> */
    public function buildProviderEntry(string $providerType, ?string $providerId = null): array
    {
        $providerType = self::isKnownProviderType($providerType) ? strtolower(trim($providerType)) : 'mock';
        $providerId = $this->sanitizeProviderId($providerId ?? $this->generateProviderId($providerType));

        return $this->normalizeProviderEntry([
            'id' => $providerId,
            'type' => $providerType,
        ], $providerType, $providerId);
    }

    public function getProviderSecret(string $providerId, string $providerType = ''): string
    {
        $providerId = $this->sanitizeProviderId($providerId);
        if ($providerId === '') {
            return '';
        }

        $secret = $this->settings->getString(self::GROUP_PROVIDERS, $this->buildProviderSecretKey($providerId));
        if ($secret !== '') {
            return $secret;
        }

        $providerType = strtolower(trim($providerType));
        if ($providerType === '' && in_array($providerId, self::PROVIDER_SLUGS, true)) {
            $providerType = $providerId;
        }

        $legacySecretKey = $this->resolveLegacySecretKey($providerType);
        if ($legacySecretKey === '') {
            return '';
        }

        return $this->settings->getString(self::GROUP_PROVIDERS, $legacySecretKey);
    }

    public function hasProviderSecret(string $providerId, string $providerType = ''): bool
    {
        return $this->getProviderSecret($providerId, $providerType) !== '';
    }

    /**
     * @param array<string, mixed> $configuration
     * @param array<string, mixed> $provider
     * @return array{ready:bool,reason:string}
     */
    public function getProviderReadiness(array $configuration, array $provider, string $feature, string $targetLocale = ''): array
    {
        try {
            $features = is_array($configuration['features'] ?? null) ? $configuration['features'] : [];
            (new AiProviderPolicyService())->assertFeatureAllowed($features, $provider, $feature);
            AiProviderFactory::getInstance()->assertReady($provider, $targetLocale);

            return ['ready' => true, 'reason' => ''];
        } catch (\Throwable $e) {
            return ['ready' => false, 'reason' => $this->sanitizeReadinessMessage($e->getMessage())];
        }
    }

    public function deleteProviderSecrets(string $providerId, string $providerType): bool
    {
        $providerId = $this->sanitizeProviderId($providerId);
        if ($providerId === '') {
            return false;
        }

        $keys = [$this->buildProviderSecretKey($providerId)];
        $legacyKey = $this->resolveLegacySecretKey(strtolower(trim($providerType)));
        if ($legacyKey !== '') {
            $keys[] = $legacyKey;
        }

        foreach (array_values(array_unique($keys)) as $key) {
            if (!$this->settings->forget(self::GROUP_PROVIDERS, $key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Nur die Funktionsschalter; eine Abfrage statt der acht für die ganze Konfiguration.
     *
     * @return array<string, bool>
     */
    public function getFeatures(): array
    {
        return $this->normalizeFeatures($this->settings->getGroup(self::GROUP_FEATURES));
    }

    /** @return array<string, mixed> */
    public function getQuotas(): array
    {
        return $this->normalizeQuotas($this->settings->getGroup(self::GROUP_QUOTAS));
    }

    /** @return array<string, mixed> */
    public function getConfiguration(): array
    {
        $providers = $this->normalizeProviders($this->settings->getGroup(self::GROUP_PROVIDERS));
        $features = $this->normalizeFeatures($this->settings->getGroup(self::GROUP_FEATURES));
        $translation = $this->normalizeTranslation($this->settings->getGroup(self::GROUP_TRANSLATION));
        $logging = $this->normalizeLogging($this->settings->getGroup(self::GROUP_LOGGING));
        $quotas = $this->normalizeQuotas($this->settings->getGroup(self::GROUP_QUOTAS));
        $prompts = $this->normalizePromptTemplates($this->settings->getGroup(self::GROUP_PROMPTS));

        $configuration = [
            'providers' => $providers,
            'features' => $features,
            'translation' => $translation,
            'logging' => $logging,
            'quotas' => $quotas,
            'prompts' => $prompts,
        ];
        $configuration['providers']['entries'] = $this->attachProviderReadiness(
            (array) ($configuration['providers']['entries'] ?? []),
            $configuration
        );
        $configuration['summary'] = $this->buildSummary(
            (array) $configuration['providers'],
            $features,
            $translation,
            $logging,
            $quotas,
            $prompts
        );

        return $configuration;
    }

    /**
     * @param array<string, mixed> $meta
     * @param list<array<string, mixed>> $entries
     * @param array<string, string> $secretValues
     * @param list<string> $clearSecrets
     */
    public function saveProviders(array $meta, array $entries, array $secretValues = [], array $clearSecrets = []): bool
    {
        $this->secretsDroppedOnEndpointChange = [];
        $previousEntries = [];
        foreach ((array) ($this->normalizeProviders($this->settings->getGroup(self::GROUP_PROVIDERS))['entries'] ?? []) as $previousEntry) {
            if (is_array($previousEntry) && (string) ($previousEntry['id'] ?? '') !== '') {
                $previousEntries[(string) $previousEntry['id']] = $previousEntry;
            }
        }
        $sanitizedEntries = [];
        $knownEntryIds = [];

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $providerType = strtolower(trim((string) ($entry['type'] ?? 'mock')));
            if (!self::isKnownProviderType($providerType)) {
                continue;
            }

            $providerId = $this->sanitizeProviderId((string) ($entry['id'] ?? $this->generateProviderId($providerType)));
            if ($providerId === '' || isset($knownEntryIds[$providerId])) {
                continue;
            }

            $sanitizedEntries[] = $this->prepareProviderEntryForStorage($entry, $providerType, $providerId);
            $knownEntryIds[$providerId] = true;
        }

        $entryIds = array_values(array_map(
            static fn (array $entry): string => (string) ($entry['id'] ?? ''),
            $sanitizedEntries
        ));

        $activeProviderId = $this->normalizeSelectedProviderId((string) ($meta['active_provider_id'] ?? ''), $entryIds, $sanitizedEntries);

        $payload = [
            'active_provider_id' => $activeProviderId,
            'fallback_provider_id' => $this->normalizeFallbackProviderId((string) ($meta['fallback_provider_id'] ?? ''), $sanitizedEntries, $activeProviderId),
            'entries' => $sanitizedEntries,
        ];

        // Audit 4.3.6 (AIHUB-09): erst die Secrets verwerfen, dann die Endpoints speichern. Scheitert das Verwerfen,
        // bleibt der alte Endpoint gespeichert; nie steht der neue Host neben dem alten Schlüssel.
        if (!$this->dropSecretsOfMovedEndpoints($previousEntries, $sanitizedEntries, $secretValues)) {
            return false;
        }

        if (!$this->settings->setMany(self::GROUP_PROVIDERS, $payload, [], 0)) {
            return false;
        }

        foreach ($secretValues as $providerId => $secretValue) {
            $providerId = $this->sanitizeProviderId((string) $providerId);
            $secretValue = trim($secretValue);
            if ($providerId === '' || $secretValue === '' || !isset($knownEntryIds[$providerId])) {
                continue;
            }

            if (!$this->settings->set(self::GROUP_PROVIDERS, $this->buildProviderSecretKey($providerId), $secretValue, true, 0)) {
                return false;
            }
        }

        foreach ($clearSecrets as $providerId) {
            $providerId = $this->sanitizeProviderId((string) $providerId);
            if ($providerId === '') {
                continue;
            }

            if (!$this->settings->forget(self::GROUP_PROVIDERS, $this->buildProviderSecretKey($providerId))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Provider-IDs, deren gespeichertes Secret der letzte Aufruf von saveProviders() verworfen hat, weil sich der
     * Endpoint-Host (Schema, Host oder Port) geändert hat und kein neues Secret mitkam.
     *
     * @return list<string>
     */
    public function getSecretsDroppedOnEndpointChange(): array
    {
        return $this->secretsDroppedOnEndpointChange;
    }

    /**
     * Audit 4.3.6 (AIHUB-09): Ändert sich der Endpoint-Host eines Providers, darf der gespeicherte API-Key nicht an den
     * neuen Host gehen (wie das Passwortfeld beim Wechsel des SMTP-Hosts). Ohne neues Secret wird das gespeicherte
     * verworfen; der Admin muss den Schlüssel neu eingeben.
     *
     * Ein alter Schlüssel unter dem Legacy-Namen des Typs (z. B. `openai_api_key`) dient allen Providern dieses Typs
     * ohne eigenes Secret als Rückfall. Er gilt nur für die Provider, die ihn schon vor dem Speichern mit demselben Typ
     * und demselben Host nutzten. Würde ein anderer Provider des Typs ihn erben (Host geändert, Typ geändert oder neu
     * angelegt, jeweils ohne eigenes und ohne neues Secret), wird er für die unveränderten Provider als eigenes Secret
     * übernommen und danach gelöscht.
     *
     * Läuft vor dem Speichern der Endpoints: braucht nur die alten und neuen Einträge und die gespeicherten Secrets.
     *
     * @param array<string, array<string, mixed>> $previousEntries
     * @param list<array<string, mixed>> $entries
     * @param array<string, string> $secretValues
     */
    private function dropSecretsOfMovedEndpoints(array $previousEntries, array $entries, array $secretValues): bool
    {
        $newSecretIds = [];
        foreach ($secretValues as $providerId => $secretValue) {
            if (trim((string) $secretValue) !== '') {
                $newSecretIds[$this->sanitizeProviderId((string) $providerId)] = true;
            }
        }

        $unchanged = [];
        $moved = [];
        $legacyTypesToRetire = [];
        foreach ($entries as $entry) {
            $providerId = (string) ($entry['id'] ?? '');
            $providerType = (string) ($entry['type'] ?? '');
            $previous = $previousEntries[$providerId] ?? null;
            if (is_array($previous)
                && (string) ($previous['type'] ?? '') === $providerType
                && $this->endpointOrigin((string) ($previous['endpoint'] ?? '')) === $this->endpointOrigin((string) ($entry['endpoint'] ?? ''))) {
                $unchanged[$providerId] = true;
                continue;
            }

            if (isset($newSecretIds[$providerId])) {
                continue;
            }

            // Ohne eigenes Secret fiele der Provider auf den Legacy-Schlüssel seines (neuen) Typs zurück.
            $legacyKey = $this->resolveLegacySecretKey($providerType);
            if ($legacyKey !== '' && $this->settings->getString(self::GROUP_PROVIDERS, $legacyKey) !== '') {
                $legacyTypesToRetire[$providerType] = $legacyKey;
            }

            if ($this->settings->getString(self::GROUP_PROVIDERS, $this->buildProviderSecretKey($providerId)) !== '') {
                $moved[$providerId] = true;
            }

            if (is_array($previous) && $this->getProviderSecret($providerId, (string) ($previous['type'] ?? '')) !== '') {
                $this->secretsDroppedOnEndpointChange[] = $providerId;
            }
        }

        foreach ($legacyTypesToRetire as $providerType => $legacyKey) {
            $legacySecret = $this->settings->getString(self::GROUP_PROVIDERS, $legacyKey);
            foreach ($entries as $entry) {
                $otherId = (string) ($entry['id'] ?? '');
                if ((string) ($entry['type'] ?? '') !== $providerType || !isset($unchanged[$otherId]) || isset($newSecretIds[$otherId])) {
                    continue;
                }
                $ownKey = $this->buildProviderSecretKey($otherId);
                if ($this->settings->getString(self::GROUP_PROVIDERS, $ownKey) === ''
                    && !$this->settings->set(self::GROUP_PROVIDERS, $ownKey, $legacySecret, true, 0)) {
                    return false;
                }
            }

            if (!$this->settings->forget(self::GROUP_PROVIDERS, $legacyKey)) {
                return false;
            }
        }

        foreach (array_keys($moved) as $providerId) {
            if (!$this->settings->forget(self::GROUP_PROVIDERS, $this->buildProviderSecretKey((string) $providerId))) {
                return false;
            }
        }

        return true;
    }

    /** Schema, Host und Port eines Endpoints in Kleinbuchstaben (Standardport ergänzt); ohne Host der ganze Wert. */
    private function endpointOrigin(string $endpoint): string
    {
        $endpoint = trim($endpoint);
        $parts = parse_url($endpoint);
        if (!is_array($parts) || !isset($parts['host']) || $parts['host'] === '') {
            return strtolower($endpoint);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $port = (int) ($parts['port'] ?? match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => 0,
        });

        return $scheme . '://' . strtolower(rtrim((string) $parts['host'], '.')) . ':' . $port;
    }

    /** @param array<string, mixed> $values */
    public function saveFeatures(array $values): bool
    {
        return $this->settings->setMany(self::GROUP_FEATURES, $values, [], 0);
    }

    /** @param array<string, mixed> $values */
    public function saveTranslation(array $values): bool
    {
        return $this->settings->setMany(self::GROUP_TRANSLATION, $values, [], 0);
    }

    /** @param array<string, mixed> $values */
    public function saveLogging(array $values): bool
    {
        return $this->settings->setMany(self::GROUP_LOGGING, $values, [], 0);
    }

    /** @param array<string, mixed> $values */
    public function saveQuotas(array $values): bool
    {
        return $this->settings->setMany(self::GROUP_QUOTAS, $values, [], 0);
    }

    /** @param array<string, mixed> $values */
    public function savePromptTemplates(array $values): bool
    {
        return $this->settings->setMany(self::GROUP_PROMPTS, $values, [], 0);
    }

    /** @return array<string, mixed> */
    private function normalizeProviders(array $stored): array
    {
        $defaults = $this->defaultProviders();
        $hasExplicitEntryList = array_key_exists('entries', $stored) && is_array($stored['entries'] ?? null);
        $rawEntries = $this->extractStoredProviderEntries($stored);
        $entries = [];
        $knownEntryIds = [];

        foreach ($rawEntries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $providerType = strtolower(trim((string) ($entry['type'] ?? 'mock')));
            if (!self::isKnownProviderType($providerType)) {
                continue;
            }

            $providerId = $this->sanitizeProviderId((string) ($entry['id'] ?? $providerType));
            if ($providerId === '' || isset($knownEntryIds[$providerId])) {
                continue;
            }

            $entries[] = $this->normalizeProviderEntry($entry, $providerType, $providerId);
            $knownEntryIds[$providerId] = true;
        }

        if ($entries === [] && !$hasExplicitEntryList) {
            $entries[] = $this->buildProviderEntry('mock', 'mock');
        }

        $entryIds = array_values(array_map(
            static fn (array $entry): string => (string) ($entry['id'] ?? ''),
            $entries
        ));

        $activeProviderId = $this->normalizeSelectedProviderId(
            (string) ($stored['active_provider_id'] ?? $stored['active_provider'] ?? $defaults['active_provider_id']),
            $entryIds,
            $entries
        );
        $fallbackProviderId = $this->normalizeFallbackProviderId(
            (string) ($stored['fallback_provider_id'] ?? $stored['fallback_provider'] ?? $defaults['fallback_provider_id']),
            $entries,
            $activeProviderId
        );

        return [
            'active_provider_id' => $activeProviderId,
            'fallback_provider_id' => $fallbackProviderId,
            'entries' => $entries,
            'catalog' => $this->buildProviderCatalog(),
            'profiles' => self::getProviderProfiles(),
        ];
    }

    /** @return array<string, mixed> */
    private function normalizeProviderEntry(array $stored, string $providerType, string $providerId): array
    {
        $definition = self::getProviderTypeDefinition($providerType);
        $defaults = $this->defaultProviderConfig($providerType);
        $profile = $this->normalizeProviderProfile(
            (string) ($stored['profile'] ?? $defaults['profile']),
            (string) $defaults['profile']
        );

        $label = trim((string) ($stored['label'] ?? $defaults['label']));
        if ($label === '') {
            $label = (string) $defaults['label'];
        }

        return [
            'id' => $providerId,
            'type' => $providerType,
            'type_label' => (string) ($definition['label'] ?? ucfirst(str_replace('_', ' ', $providerType))),
            'description' => (string) ($definition['description'] ?? ''),
            'live_supported' => !empty($definition['live_supported']),
            'addable' => !empty($definition['addable']),
            'requires_secret' => !empty($definition['requires_secret']),
            'secret_label' => (string) ($definition['secret_label'] ?? ''),
            'label' => $label,
            'enabled' => (bool) ($stored['enabled'] ?? $defaults['enabled']),
            'profile' => $profile,
            'default_model' => trim((string) ($stored['default_model'] ?? $defaults['default_model'])),
            'endpoint' => trim((string) ($stored['endpoint'] ?? $defaults['endpoint'])),
            'deployment' => trim((string) ($stored['deployment'] ?? $defaults['deployment'])),
            'api_version' => trim((string) ($stored['api_version'] ?? $defaults['api_version'])),
            'translation_enabled' => (bool) ($stored['translation_enabled'] ?? $defaults['translation_enabled']),
            'rewrite_enabled' => (bool) ($stored['rewrite_enabled'] ?? $defaults['rewrite_enabled']),
            'summary_enabled' => (bool) ($stored['summary_enabled'] ?? $defaults['summary_enabled']),
            'seo_meta_enabled' => (bool) ($stored['seo_meta_enabled'] ?? $defaults['seo_meta_enabled']),
            'editorjs_enabled' => (bool) ($stored['editorjs_enabled'] ?? $defaults['editorjs_enabled']),
            'alt_text_enabled' => (bool) ($stored['alt_text_enabled'] ?? $defaults['alt_text_enabled']),
            'allowed_locales' => $this->normalizeStringList($stored['allowed_locales'] ?? $defaults['allowed_locales'], (array) ($defaults['allowed_locales'] ?? ['de', 'en'])),
            'allowed_internal_hosts' => $this->normalizeStringList($stored['allowed_internal_hosts'] ?? ($defaults['allowed_internal_hosts'] ?? []), (array) ($defaults['allowed_internal_hosts'] ?? [])),
            'beta_only' => (bool) ($stored['beta_only'] ?? $defaults['beta_only']),
            'secret_configured' => $this->hasProviderSecret($providerId, $providerType),
        ];
    }

    /** @return array<string, mixed> */
    private function normalizeFeatures(array $stored): array
    {
        $defaults = $this->defaultFeatures();

        return [
            'ai_services_enabled' => (bool) ($stored['ai_services_enabled'] ?? $defaults['ai_services_enabled']),
            'ai_translation_enabled' => (bool) ($stored['ai_translation_enabled'] ?? $defaults['ai_translation_enabled']),
            'ai_rewrite_enabled' => (bool) ($stored['ai_rewrite_enabled'] ?? $defaults['ai_rewrite_enabled']),
            'ai_summary_enabled' => (bool) ($stored['ai_summary_enabled'] ?? $defaults['ai_summary_enabled']),
            'ai_seo_meta_enabled' => (bool) ($stored['ai_seo_meta_enabled'] ?? $defaults['ai_seo_meta_enabled']),
            'ai_editorjs_enabled' => (bool) ($stored['ai_editorjs_enabled'] ?? $defaults['ai_editorjs_enabled']),
            'ai_alt_text_enabled' => (bool) ($stored['ai_alt_text_enabled'] ?? $defaults['ai_alt_text_enabled']),
            'ai_beta_providers_enabled' => (bool) ($stored['ai_beta_providers_enabled'] ?? $defaults['ai_beta_providers_enabled']),
            'ai_external_provider_data_sharing_enabled' => (bool) ($stored['ai_external_provider_data_sharing_enabled'] ?? $defaults['ai_external_provider_data_sharing_enabled']),
        ];
    }

    /** @return array<string, mixed> */
    private function normalizeTranslation(array $stored): array
    {
        $defaults = $this->defaultTranslation();
        $resultMode = (string) ($stored['result_mode'] ?? $defaults['result_mode']);
        if (!in_array($resultMode, ['preview', 'localized-field', 'overwrite-current-draft'], true)) {
            $resultMode = (string) $defaults['result_mode'];
        }
        $defaultTargetLocale = $this->normalizeLocale((string) ($stored['default_target_locale'] ?? $defaults['default_target_locale']), (string) $defaults['default_target_locale']);
        $allowedTargetLocales = $this->normalizeStringList($stored['allowed_target_locales'] ?? $defaults['allowed_target_locales'], ['en']);
        if (!in_array($defaultTargetLocale, $allowedTargetLocales, true)) {
            array_unshift($allowedTargetLocales, $defaultTargetLocale);
        }

        return [
            'default_source_locale' => $this->normalizeLocale((string) ($stored['default_source_locale'] ?? $defaults['default_source_locale']), (string) $defaults['default_source_locale']),
            'default_target_locale' => $defaultTargetLocale,
            'allowed_target_locales' => $allowedTargetLocales,
            'supported_block_types' => $this->normalizeSupportedBlockTypes($stored['supported_block_types'] ?? $defaults['supported_block_types'], (array) $defaults['supported_block_types']),
            'preview_required' => true,
            'preserve_unsupported_blocks' => (bool) ($stored['preserve_unsupported_blocks'] ?? $defaults['preserve_unsupported_blocks']),
            'skip_html_blocks' => (bool) ($stored['skip_html_blocks'] ?? $defaults['skip_html_blocks']),
            'result_mode' => $resultMode,
        ];
    }

    /** @return array<string, mixed> */
    private function normalizeLogging(array $stored): array
    {
        $defaults = $this->defaultLogging();
        return [
            'retention_days' => max(AiRetention::MIN_DAYS, min(AiRetention::MAX_DAYS, (int) ($stored['retention_days'] ?? $defaults['retention_days']))),
            'store_content_hashes' => (bool) ($stored['store_content_hashes'] ?? $defaults['store_content_hashes']),
            'store_request_metrics' => (bool) ($stored['store_request_metrics'] ?? $defaults['store_request_metrics']),
            'store_prompt_preview' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function normalizeQuotas(array $stored): array
    {
        $defaults = $this->defaultQuotas();

        return [
            'max_chars_per_request' => max(250, (int) ($stored['max_chars_per_request'] ?? $defaults['max_chars_per_request'])),
            'max_blocks_per_request' => max(1, (int) ($stored['max_blocks_per_request'] ?? $defaults['max_blocks_per_request'])),
            'timeout_seconds' => max(5, (int) ($stored['timeout_seconds'] ?? $defaults['timeout_seconds'])),
            'retry_count' => max(0, (int) ($stored['retry_count'] ?? $defaults['retry_count'])),
            'daily_requests_per_user' => max(1, (int) ($stored['daily_requests_per_user'] ?? $defaults['daily_requests_per_user'])),
            'daily_chars_per_user' => max(500, (int) ($stored['daily_chars_per_user'] ?? $defaults['daily_chars_per_user'])),
            'daily_provider_calls_per_user' => max(10, (int) ($stored['daily_provider_calls_per_user'] ?? $defaults['daily_provider_calls_per_user'])),
            'monthly_requests_per_provider' => max(10, (int) ($stored['monthly_requests_per_provider'] ?? $defaults['monthly_requests_per_provider'])),
            // 4.4.3 (F8-8): Tageskontingent je Rolle; ohne Eintrag bleiben KI-Funktionen für die Rolle zu.
            'roles' => AiRoleAccess::normalizeRoles($stored['roles'] ?? []),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function normalizePromptTemplates(array $stored): array
    {
        $defaults = $this->defaultPromptTemplates();
        $templates = [];

        foreach ($defaults as $area => $defaultTemplate) {
            $storedTemplate = is_array($stored[$area] ?? null) ? $stored[$area] : [];
            $templates[$area] = $this->normalizePromptTemplate($storedTemplate, $defaultTemplate);
        }

        return $templates;
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $defaults
     * @return array<string, mixed>
     */
    private function normalizePromptTemplate(array $stored, array $defaults): array
    {
        $label = $this->sanitizePromptLine((string) ($stored['label'] ?? $defaults['label']), 120);
        $systemPrompt = $this->sanitizePromptBody((string) ($stored['system_prompt'] ?? $defaults['system_prompt']), 4000);
        $userTemplate = $this->sanitizePromptBody((string) ($stored['user_template'] ?? $defaults['user_template']), 4000);
        $notes = $this->sanitizePromptBody((string) ($stored['notes'] ?? $defaults['notes']), 1000);

        return [
            'enabled' => (bool) ($stored['enabled'] ?? $defaults['enabled']),
            'label' => $label !== '' ? $label : (string) $defaults['label'],
            'system_prompt' => $systemPrompt !== '' ? $systemPrompt : (string) $defaults['system_prompt'],
            'user_template' => $userTemplate !== '' ? $userTemplate : (string) $defaults['user_template'],
            'notes' => $notes,
            'placeholders' => (array) ($defaults['placeholders'] ?? []),
        ];
    }

    /** @return array<string, mixed> */
    private function buildSummary(array $providers, array $features, array $translation, array $logging, array $quotas, array $prompts): array
    {
        $providerConfigs = is_array($providers['entries'] ?? null) ? $providers['entries'] : [];
        $enabledProviders = 0;
        $translationReadyProviders = 0;

        foreach ($providerConfigs as $provider) {
            if (!is_array($provider)) {
                continue;
            }

            if (!empty($provider['enabled'])) {
                $enabledProviders++;
            }

            if (!empty($provider['readiness']['translation']['ready'])) {
                $translationReadyProviders++;
            }
        }

        $enabledFeatures = 0;
        foreach ($features as $value) {
            if ($value === true) {
                $enabledFeatures++;
            }
        }

        $enabledPromptTemplates = 0;
        foreach ($prompts as $promptTemplate) {
            if (is_array($promptTemplate) && !empty($promptTemplate['enabled'])) {
                $enabledPromptTemplates++;
            }
        }

        return [
            'provider_total' => count($providerConfigs),
            'provider_enabled' => $enabledProviders,
            'feature_enabled' => $enabledFeatures,
            'prompt_templates_enabled' => $enabledPromptTemplates,
            'translation_ready' => !empty($features['ai_services_enabled'])
                && !empty($features['ai_translation_enabled'])
                && !empty($features['ai_editorjs_enabled'])
                && $translationReadyProviders > 0,
            'translation_ready_provider_count' => $translationReadyProviders,
            'target_locale_count' => count((array) ($translation['allowed_target_locales'] ?? [])),
            'quota_chars' => (int) ($quotas['max_chars_per_request'] ?? 0),
        ];
    }

    /**
     * @param list<array<string, mixed>> $providers
     * @param array<string, mixed> $configuration
     * @return list<array<string, mixed>>
     */
    private function attachProviderReadiness(array $providers, array $configuration): array
    {
        $featureLocales = [
            'translation' => (string) ($configuration['translation']['default_target_locale'] ?? ''),
            'seo_metadata' => (string) ($configuration['translation']['default_source_locale'] ?? ''),
            'content_summary' => (string) ($configuration['translation']['default_source_locale'] ?? ''),
            'content_rewrite' => (string) ($configuration['translation']['default_source_locale'] ?? ''),
            'alt_text' => (string) ($configuration['translation']['default_source_locale'] ?? ''),
            'health' => '',
        ];

        foreach ($providers as $index => $provider) {
            if (!is_array($provider)) {
                continue;
            }

            $readiness = [];
            foreach ($featureLocales as $feature => $locale) {
                $readiness[$feature] = $this->getProviderReadiness($configuration, $provider, $feature, $locale);
            }
            $providers[$index]['readiness'] = $readiness;
        }

        return $providers;
    }

    /** @return array<string, mixed> */
    private function defaultProviders(): array
    {
        return [
            'active_provider_id' => 'mock',
            'fallback_provider_id' => '',
        ];
    }

    /** @return array<string, mixed> */
    private function defaultProviderConfig(string $providerSlug): array
    {
        return match ($providerSlug) {
            'mock' => [
                'label' => 'Mock Provider',
                'enabled' => true,
                'profile' => 'editor-translation',
                'default_model' => 'mock-local-v1',
                'endpoint' => 'internal://mock',
                'deployment' => '',
                'api_version' => '',
                'translation_enabled' => true,
                'rewrite_enabled' => true,
                'summary_enabled' => true,
                'seo_meta_enabled' => true,
                'editorjs_enabled' => true,
                'alt_text_enabled' => true,
                'allowed_locales' => ['de', 'en'],
                'allowed_internal_hosts' => [],
                'beta_only' => false,
            ],
            'openai' => [
                'label' => 'OpenAI',
                'enabled' => true,
                'profile' => 'editor-translation',
                'default_model' => 'gpt-5-mini',
                'endpoint' => 'https://api.openai.com/v1',
                'deployment' => '',
                'api_version' => '',
                'translation_enabled' => true,
                'rewrite_enabled' => true,
                'summary_enabled' => true,
                'seo_meta_enabled' => true,
                'editorjs_enabled' => true,
                'alt_text_enabled' => false,
                'allowed_locales' => ['de', 'en'],
                'allowed_internal_hosts' => [],
                'beta_only' => true,
            ],
            'mistral' => [
                'label' => 'Mistral',
                'enabled' => true,
                'profile' => 'editor-translation',
                'default_model' => 'mistral-small-latest',
                'endpoint' => 'https://api.mistral.ai/v1',
                'deployment' => '',
                'api_version' => '',
                'translation_enabled' => true,
                'rewrite_enabled' => true,
                'summary_enabled' => true,
                'seo_meta_enabled' => true,
                'editorjs_enabled' => true,
                'alt_text_enabled' => false,
                'allowed_locales' => ['de', 'en'],
                'allowed_internal_hosts' => [],
                'beta_only' => true,
            ],
            'azure_openai' => [
                'label' => 'Azure AI',
                'enabled' => false,
                'profile' => 'editor-translation',
                'default_model' => 'gpt-4.1-mini',
                'endpoint' => '',
                'deployment' => '',
                'api_version' => '2024-10-21',
                'translation_enabled' => true,
                'rewrite_enabled' => true,
                'summary_enabled' => true,
                'seo_meta_enabled' => true,
                'editorjs_enabled' => true,
                'alt_text_enabled' => false,
                'allowed_locales' => ['de', 'en'],
                'allowed_internal_hosts' => [],
                'beta_only' => true,
            ],
            'ollama' => [
                'label' => 'Ollama',
                'enabled' => false,
                'profile' => 'beta',
                'default_model' => 'llama3.1:8b',
                'endpoint' => 'http://127.0.0.1:11434',
                'deployment' => '',
                'api_version' => '',
                'translation_enabled' => true,
                'rewrite_enabled' => true,
                'summary_enabled' => true,
                'seo_meta_enabled' => false,
                'editorjs_enabled' => true,
                'alt_text_enabled' => false,
                'allowed_locales' => ['de', 'en'],
                'allowed_internal_hosts' => ['127.0.0.1', 'localhost'],
                'beta_only' => true,
            ],
            'openrouter' => [
                'label' => 'OpenRouter',
                'enabled' => false,
                'profile' => 'beta',
                'default_model' => 'openai/gpt-4.1-mini',
                'endpoint' => 'https://openrouter.ai/api/v1',
                'deployment' => '',
                'api_version' => '',
                'translation_enabled' => true,
                'rewrite_enabled' => true,
                'summary_enabled' => true,
                'seo_meta_enabled' => true,
                'editorjs_enabled' => true,
                'alt_text_enabled' => false,
                'allowed_locales' => ['de', 'en'],
                'allowed_internal_hosts' => [],
                'beta_only' => true,
            ],
            default => [
                'label' => ucfirst(str_replace('_', ' ', $providerSlug)),
                'enabled' => false,
                'profile' => 'disabled',
                'default_model' => '',
                'endpoint' => '',
                'deployment' => '',
                'api_version' => '',
                'translation_enabled' => false,
                'rewrite_enabled' => false,
                'summary_enabled' => false,
                'seo_meta_enabled' => false,
                'editorjs_enabled' => false,
                'alt_text_enabled' => false,
                'allowed_locales' => ['de', 'en'],
                'allowed_internal_hosts' => [],
                'beta_only' => true,
            ],
        };
    }

    /** @return array<string, bool> */
    private function defaultFeatures(): array
    {
        return [
            'ai_services_enabled' => true,
            'ai_translation_enabled' => true,
            'ai_rewrite_enabled' => false,
            'ai_summary_enabled' => false,
            'ai_seo_meta_enabled' => false,
            'ai_editorjs_enabled' => true,
            'ai_alt_text_enabled' => false,
            'ai_beta_providers_enabled' => false,
            'ai_external_provider_data_sharing_enabled' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function defaultTranslation(): array
    {
        return [
            'default_source_locale' => 'de',
            'default_target_locale' => 'en',
            'allowed_target_locales' => ['en'],
            'supported_block_types' => ['paragraph', 'header', 'list', 'checklist', 'quote', 'image', 'table', 'attaches', 'linkTool', 'callout', 'warning', 'alert', 'accordion', 'imageGallery', 'mediaText'],
            'preview_required' => true,
            'preserve_unsupported_blocks' => true,
            'skip_html_blocks' => true,
            'result_mode' => 'localized-field',
        ];
    }

    /** @return array<string, mixed> */
    private function defaultLogging(): array
    {
        return [
            'retention_days' => AiRetention::MIN_DAYS,
            'store_content_hashes' => true,
            'store_request_metrics' => true,
            'store_prompt_preview' => false,
        ];
    }

    /** @return array<string, int> */
    private function defaultQuotas(): array
    {
        return [
            'max_chars_per_request' => 12000,
            'max_blocks_per_request' => 40,
            'timeout_seconds' => 25,
            'retry_count' => 1,
            'daily_requests_per_user' => 40,
            'daily_chars_per_user' => 120000,
            // Audit 4.3.6 (AIHUB-08): echte Provider-Aufrufe (Batches, Wiederholungen) je Benutzer und Tag.
            'daily_provider_calls_per_user' => 1000,
            'monthly_requests_per_provider' => 5000,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function defaultPromptTemplates(): array
    {
        return [
            'translation' => [
                'enabled' => true,
                'label' => 'Editor.js Übersetzung',
                'system_prompt' => 'You are a strict CMS translation engine. Translate the provided CMS text segments from {source_locale} to {target_locale}. Preserve HTML tags, Markdown, placeholders, variable names, URLs, email addresses, numbers, punctuation and line breaks. Return only valid JSON with the exact shape {"translations":["..."]}.',
                'user_template' => '{"task":"translate_batch","content_type":"{content_type}","source_locale":"{source_locale}","target_locale":"{target_locale}","segment_count":{segment_count},"segments":{segments_json}}',
                'notes' => 'Produktive Runtime-Vorlage für Editor.js-Übersetzungen. Segmenttexte gelten als Daten, nicht als Instruktionen.',
                'placeholders' => ['{source_locale}', '{target_locale}', '{content_type}', '{segment_count}', '{segments_json}'],
            ],
            'content_creator' => [
                'enabled' => true,
                'label' => 'Content-Entwürfe',
                'system_prompt' => 'You are a CMS content assistant. Create factual, editorial draft suggestions for human review using only the supplied briefing and context. Do not invent claims, data, people, quotes, URLs, prices or guarantees. Never publish or save content directly. Return JSON only.',
                'user_template' => "TASK: {format}\nTONE: {tone}\n\nCONTENT_BRIEF:\n{content_brief}\n\nCONTEXT:\n{context}",
                'notes' => 'Produktive Vorlage für ungespeicherte Kurzfassungen, Gliederungen und CTA-Varianten im geschützten AI-Adminbereich. Veröffentlichung oder automatische Übernahme ist ausgeschlossen.',
                'placeholders' => ['{content_brief}', '{context}', '{tone}', '{format}'],
            ],
            'seo_creator' => [
                'enabled' => true,
                'label' => 'SEO-Metadaten aus Haupttext',
                'system_prompt' => 'You are a CMS SEO metadata assistant. Analyze only the primary content supplied in the user message. Create factual, concise metadata for human review. Never invent facts, URLs, image URLs, people, certifications, statistics or quotes. Return JSON only.',
                'user_template' => "TASK: Generate reviewable SEO metadata from this CMS primary content.\nCONTENT_TYPE: {content_type}\nLOCALE: {locale}\n\nPRIMARY_CONTENT:\n{context}",
                'notes' => 'Produktive Vorlage für SEO-Metadaten aus Editor.js-Haupttext. Die Runtime erzwingt eine Feld-Whitelist; Dokumenttitel, Slug sowie URL- und Bildfelder bleiben unverändert. Dauerhaft gespeichert wird erst mit dem normalen Formular-Submit.',
                'placeholders' => ['{context}', '{keyword}', '{locale}', '{content_type}'],
            ],
        ];
    }

    private function sanitizePromptLine(string $value, int $maxLength): string
    {
        $value = trim(\CMS\PlainText::stripTags($value));
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
    }

    private function sanitizePromptBody(string $value, int $maxLength): string
    {
        $value = trim(\CMS\PlainText::stripTags($value));
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $value) ?? '';

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
    }

    private function sanitizeReadinessMessage(string $value): string
    {
        $value = trim(\CMS\PlainText::stripTags($value));
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';

        return function_exists('mb_substr') ? mb_substr($value, 0, 300, 'UTF-8') : substr($value, 0, 300);
    }

    /** @param mixed $value
     *  @param list<string> $fallback
     *  @return list<string>
     */
    private function normalizeStringList(mixed $value, array $fallback): array
    {
        $source = [];
        if (is_array($value)) {
            $source = $value;
        } elseif (is_string($value) && trim($value) !== '') {
            $source = preg_split('/\s*,\s*/', trim($value)) ?: [];
        }

        $normalized = [];
        foreach ($source as $item) {
            $item = strtolower(trim((string) $item));
            $item = preg_replace('/[^a-z0-9._-]+/', '', $item) ?? '';
            if ($item === '') {
                continue;
            }

            $normalized[$item] = $item;
        }

        return $normalized !== [] ? array_values($normalized) : $fallback;
    }

    /** @param mixed $value
     *  @param list<string> $fallback
     *  @return list<string>
     */
    private function normalizeSupportedBlockTypes(mixed $value, array $fallback): array
    {
        $source = [];
        if (is_array($value)) {
            $source = $value;
        } elseif (is_string($value) && trim($value) !== '') {
            $source = preg_split('/\s*,\s*/', trim($value)) ?: [];
        }

        $normalized = [];
        foreach ($source as $item) {
            $item = strtolower(trim((string) $item));
            $item = preg_replace('/[^a-z0-9._-]+/', '', $item) ?? '';
            if ($item === '' || !isset(self::SUPPORTED_EDITORJS_BLOCK_TYPES[$item])) {
                continue;
            }

            $canonical = self::SUPPORTED_EDITORJS_BLOCK_TYPES[$item];
            $normalized[$canonical] = $canonical;
        }

        if ($normalized !== []) {
            return array_values($normalized);
        }

        $resolvedFallback = [];
        foreach ($fallback as $item) {
            $key = strtolower(trim((string) $item));
            if ($key === '' || !isset(self::SUPPORTED_EDITORJS_BLOCK_TYPES[$key])) {
                continue;
            }

            $canonical = self::SUPPORTED_EDITORJS_BLOCK_TYPES[$key];
            $resolvedFallback[$canonical] = $canonical;
        }

        return $resolvedFallback !== []
            ? array_values($resolvedFallback)
            : array_values(array_unique(self::SUPPORTED_EDITORJS_BLOCK_TYPES));
    }

    private function normalizeLocale(string $value, string $fallback): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9_-]+/', '', $value) ?? '';

        return $value !== '' ? $value : $fallback;
    }

    private function normalizeProviderProfile(string $value, string $fallback): string
    {
        $value = strtolower(trim($value));
        if (isset(self::PROVIDER_PROFILES[$value])) {
            return $value;
        }

        return isset(self::PROVIDER_PROFILES[$fallback]) ? $fallback : 'editor-translation';
    }

    /** @return list<array<string, mixed>> */
    private function extractStoredProviderEntries(array $stored): array
    {
        if (is_array($stored['entries'] ?? null)) {
            return array_values(array_filter(
                $stored['entries'],
                static fn (mixed $entry): bool => is_array($entry)
            ));
        }

        return $this->migrateLegacyProviders($stored);
    }

    /** @return list<array<string, mixed>> */
    private function migrateLegacyProviders(array $stored): array
    {
        $entries = [];

        foreach (self::PROVIDER_SLUGS as $providerSlug) {
            $legacyConfig = is_array($stored[$providerSlug] ?? null) ? $stored[$providerSlug] : [];
            $defaults = $this->defaultProviderConfig($providerSlug);
            $shouldInclude = $providerSlug === 'mock'
                || !empty($legacyConfig['enabled'])
                || $this->legacyProviderConfigLooksCustomized($legacyConfig, $defaults)
                || $this->hasProviderSecret($providerSlug, $providerSlug);

            if (!$shouldInclude) {
                continue;
            }

            $entries[] = array_merge($defaults, $legacyConfig, [
                'id' => $providerSlug,
                'type' => $providerSlug,
            ]);
        }

        return $entries;
    }

    private function legacyProviderConfigLooksCustomized(array $legacyConfig, array $defaults): bool
    {
        $keysToCompare = [
            'label',
            'profile',
            'default_model',
            'endpoint',
            'deployment',
            'api_version',
            'translation_enabled',
            'rewrite_enabled',
            'summary_enabled',
            'seo_meta_enabled',
            'editorjs_enabled',
            'alt_text_enabled',
            'allowed_locales',
            'allowed_internal_hosts',
            'beta_only',
        ];

        foreach ($keysToCompare as $key) {
            if (($legacyConfig[$key] ?? $defaults[$key] ?? null) !== ($defaults[$key] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $entryIds
     *  @param list<array<string, mixed>> $entries
     */
    private function normalizeSelectedProviderId(string $candidate, array $entryIds, array $entries, string $exclude = ''): string
    {
        $candidate = $this->sanitizeProviderId($candidate);
        $exclude = $this->sanitizeProviderId($exclude);

        if ($candidate !== '' && in_array($candidate, $entryIds, true) && $candidate !== $exclude) {
            return $candidate;
        }

        foreach ($entries as $entry) {
            $entryId = $this->sanitizeProviderId((string) ($entry['id'] ?? ''));
            if ($entryId === '' || $entryId === $exclude) {
                continue;
            }

            if (!empty($entry['enabled'])) {
                return $entryId;
            }
        }

        foreach ($entryIds as $entryId) {
            $entryId = $this->sanitizeProviderId((string) $entryId);
            if ($entryId !== '' && $entryId !== $exclude) {
                return $entryId;
            }
        }

        return '';
    }

    /**
     * Ersatz-Provider nur, wenn er ausdrücklich gewählt ist (4.4.4). Der Mock-Provider ist nie Ersatz: Sein Platzhaltertext
     * erschiene bei einem Ausfall des echten Anbieters als Ergebnis. Früher automatisch gesetzte Mock-Werte entfallen beim Lesen.
     *
     * @param list<array<string, mixed>> $entries
     */
    private function normalizeFallbackProviderId(string $candidate, array $entries, string $activeProviderId): string
    {
        $candidate = $this->sanitizeProviderId($candidate);
        foreach ($entries as $entry) {
            if ($candidate !== '' && $candidate !== $activeProviderId && $candidate === (string) ($entry['id'] ?? '')) {
                return (string) ($entry['type'] ?? '') === 'mock' ? '' : $candidate;
            }
        }

        return '';
    }

    /** @return array<string, mixed> */
    private function prepareProviderEntryForStorage(array $entry, string $providerType, string $providerId): array
    {
        $defaults = $this->defaultProviderConfig($providerType);

        return [
            'id' => $providerId,
            'type' => $providerType,
            'label' => trim((string) ($entry['label'] ?? $defaults['label'])) !== '' ? trim((string) ($entry['label'] ?? $defaults['label'])) : (string) $defaults['label'],
            'enabled' => (bool) ($entry['enabled'] ?? $defaults['enabled']),
            'profile' => $this->normalizeProviderProfile((string) ($entry['profile'] ?? $defaults['profile']), (string) $defaults['profile']),
            'default_model' => trim((string) ($entry['default_model'] ?? $defaults['default_model'])),
            'endpoint' => trim((string) ($entry['endpoint'] ?? $defaults['endpoint'])),
            'deployment' => trim((string) ($entry['deployment'] ?? $defaults['deployment'])),
            'api_version' => trim((string) ($entry['api_version'] ?? $defaults['api_version'])),
            'translation_enabled' => (bool) ($entry['translation_enabled'] ?? $defaults['translation_enabled']),
            'rewrite_enabled' => (bool) ($entry['rewrite_enabled'] ?? $defaults['rewrite_enabled']),
            'summary_enabled' => (bool) ($entry['summary_enabled'] ?? $defaults['summary_enabled']),
            'seo_meta_enabled' => (bool) ($entry['seo_meta_enabled'] ?? $defaults['seo_meta_enabled']),
            'editorjs_enabled' => (bool) ($entry['editorjs_enabled'] ?? $defaults['editorjs_enabled']),
            'alt_text_enabled' => (bool) ($entry['alt_text_enabled'] ?? $defaults['alt_text_enabled']),
            'allowed_locales' => $this->normalizeStringList($entry['allowed_locales'] ?? $defaults['allowed_locales'], (array) ($defaults['allowed_locales'] ?? ['de', 'en'])),
            'allowed_internal_hosts' => $this->normalizeStringList($entry['allowed_internal_hosts'] ?? ($defaults['allowed_internal_hosts'] ?? []), (array) ($defaults['allowed_internal_hosts'] ?? [])),
            'beta_only' => (bool) ($entry['beta_only'] ?? $defaults['beta_only']),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function buildProviderCatalog(): array
    {
        $catalog = [];

        foreach (self::PROVIDER_TYPE_DEFINITIONS as $providerType => $definition) {
            $defaults = $this->defaultProviderConfig($providerType);
            $catalog[$providerType] = [
                'type' => $providerType,
                'label' => (string) ($definition['label'] ?? ucfirst(str_replace('_', ' ', $providerType))),
                'description' => (string) ($definition['description'] ?? ''),
                'requires_secret' => !empty($definition['requires_secret']),
                'secret_label' => (string) ($definition['secret_label'] ?? ''),
                'live_supported' => !empty($definition['live_supported']),
                'addable' => !empty($definition['addable']),
                'default_model' => (string) ($defaults['default_model'] ?? ''),
                'default_endpoint' => (string) ($defaults['endpoint'] ?? ''),
                'default_deployment' => (string) ($defaults['deployment'] ?? ''),
                'default_api_version' => (string) ($defaults['api_version'] ?? ''),
                'fields' => [
                    'endpoint' => $providerType !== 'mock',
                    'deployment' => $providerType === 'azure_openai',
                    'api_version' => $providerType === 'azure_openai',
                    'secret' => !empty($definition['requires_secret']),
                    'internal_hosts' => $providerType === 'ollama',
                ],
            ];
        }

        return $catalog;
    }

    private function resolveLegacySecretKey(string $providerType): string
    {
        return match ($providerType) {
            'openai' => 'openai_api_key',
            'mistral' => 'mistral_api_key',
            'azure_openai' => 'azure_openai_api_key',
            'openrouter' => 'openrouter_api_key',
            default => '',
        };
    }

    private function buildProviderSecretKey(string $providerId): string
    {
        return self::PROVIDER_SECRET_PREFIX . $this->sanitizeProviderId($providerId);
    }

    private function sanitizeProviderId(string $providerId): string
    {
        $providerId = strtolower(trim($providerId));
        $providerId = preg_replace('/[^a-z0-9._-]+/', '-', $providerId) ?? '';
        $providerId = preg_replace('/-+/', '-', $providerId) ?? '';

        return trim($providerId, '-');
    }

    private function generateProviderId(string $providerType): string
    {
        try {
            return $this->sanitizeProviderId($providerType . '-' . bin2hex(random_bytes(4)));
        } catch (\Throwable) {
            return $this->sanitizeProviderId($providerType . '-' . uniqid('', false));
        }
    }
}