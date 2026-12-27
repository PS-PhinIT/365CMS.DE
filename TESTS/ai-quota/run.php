<?php
/**
 * KI-Kontingente, Aufrufgrenze und Provider-Secrets gegen eine echte MariaDB/MySQL (Audit 4.3.6, AP-436-18).
 *
 * - AIHUB-14: `AiQuotaService` legt die Tabelle `ai_quota_usage` nicht mehr bei jeder Instanz an (keine Anweisung im
 *   Konstruktor); die Tabelle liefert das Schema (`SchemaManager::getSchemaQueries()`).
 * - AIHUB-08: jeder echte Provider-Aufruf zählt gegen das Tageskontingent „Provider-Aufrufe pro Nutzer“; geplante Aufrufe
 *   werden vorab reserviert und Reste freigegeben; `AiCallBudget` begrenzt eine Anfrage einschließlich Wiederholung der
 *   ganzen Operation auf 40 Aufrufe; die Übersetzungs-Pipeline bucht über `QuotaAwareAiProvider` genau die echten Aufrufe.
 * - AIHUB-09: `AiSettingsService::saveProviders()` verwirft den gespeicherten API-Key, wenn sich der Endpoint-Host ändert
 *   und kein neuer Schlüssel mitkommt; Legacy-Schlüssel des Typs gehen an die übrigen Provider über.
 *
 * Verbindung über `CMS_TEST_DB_HOST`, `CMS_TEST_DB_USER`, `CMS_TEST_DB_PASS` (ohne: Suite übersprungen).
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/ai-quota/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
define('SITE_URL', 'https://cms.example.test');
define('AUTH_KEY', str_repeat('a', 64));
define('SECURE_AUTH_KEY', str_repeat('b', 64));

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';

use CMS\Database;
use CMS\SchemaManager;
use CMS\Services\AI\AiCallBudget;
use CMS\Services\AI\AiExecutionService;
use CMS\Services\AI\AiProviderFactory;
use CMS\Services\AI\AiProviderInterface;
use CMS\Services\AI\AiProviderPolicyService;
use CMS\Services\AI\AiQuotaService;
use CMS\Services\AI\AiSettingsService;
use CMS\Services\AI\EditorJsTranslationPipeline;
use CMS\Services\AI\QuotaAwareAiProvider;
use CMS\Services\SettingsService;

T::$verbose = in_array('-v', $argv ?? [], true);

if (!MariaDbTestDatabase::configured()) {
    T::info(MariaDbTestDatabase::skipNotice());
    T::finish();
}

$db = MariaDbTestDatabase::create();
(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);
foreach ([SettingsService::class, AiSettingsService::class, AiProviderFactory::class] as $singleton) {
    (new ReflectionProperty($singleton, 'instance'))->setValue(null, null);
}

/** Zähler-Provider: zählt jeden echten Aufruf, gibt den Quelltext zurück (Modell übersetzt nicht). */
final class AiQuotaCountingProvider implements AiProviderInterface
{
    public int $calls = 0;

    public function getSlug(): string { return 'counting'; }
    public function getLabel(): string { return 'Counting'; }
    public function isMock(): bool { return false; }
    public function getDefaultModel(): string { return 'counting'; }

    public function complete(array $messages, array $options = []): string
    {
        ++$this->calls;

        return 'OK';
    }

    public function translateBatch(array $segments, array $context = []): array
    {
        ++$this->calls;

        return array_values($segments);
    }
}

function aiQuotaTableExists(MariaDbTestDatabase $db): bool
{
    return $db->getPdo()->query("SHOW TABLES LIKE 'cms_ai_quota_usage'")->fetchColumn() !== false;
}

T::run('AIHUB-14: kein DDL je Instanz von AiQuotaService', static function () use ($db): void {
    T::same(false, aiQuotaTableExists($db), 'Vorbedingung: Tabelle ai_quota_usage fehlt');
    $before = $db->statementCount;
    new AiQuotaService($db);
    new AiQuotaService($db);
    T::same(0, $db->statementCount - $before, 'Konstruktor führt keine Anweisung aus');
    T::same(false, aiQuotaTableExists($db), 'Konstruktor legt die Tabelle nicht an (CREATE TABLE gehört ins Schema)');

    $db->getPdo()->exec(SchemaManager::getSchemaQueries('cms_', 'utf8mb4')['ai_quota_usage']);
    T::same(true, aiQuotaTableExists($db), 'Schema legt die Tabelle an');
});

$quotaConfig = ['daily_provider_calls_per_user' => 12, 'monthly_requests_per_provider' => 1000, 'daily_requests_per_user' => 40, 'daily_chars_per_user' => 120000];

T::run('AIHUB-08: Provider-Aufrufe zählen gegen das Benutzerkontingent, Reservierung vor dem Start', static function () use ($db, $quotaConfig): void {
    $quota = new AiQuotaService($db);
    $inner = new AiQuotaCountingProvider();
    $provider = new QuotaAwareAiProvider($inner, $quota, $quotaConfig, 7, new AiCallBudget());

    $provider->reserveCalls(5);
    $usage = $quota->getCurrentUsage(7, 'counting', $quotaConfig);
    T::same([5, 5, 12], [$usage['provider_calls_24h'] ?? null, $usage['requests_30d'] ?? null, $usage['provider_call_limit'] ?? null], 'fünf geplante Aufrufe vorab gegen Benutzer- und Providerkontingent gebucht');

    $provider->translateBatch(['a']);
    $provider->translateBatch(['b']);
    $provider->complete([['role' => 'user', 'content' => 'x']]);
    $usage = $quota->getCurrentUsage(7, 'counting', $quotaConfig);
    T::same([3, 5, 5], [$inner->calls, $usage['provider_calls_24h'], $usage['requests_30d']], 'Aufrufe verbrauchen zuerst die Reservierung');

    $provider->releaseReservedCalls();
    $usage = $quota->getCurrentUsage(7, 'counting', $quotaConfig);
    T::same([3, 3], [$usage['provider_calls_24h'], $usage['requests_30d']], 'nicht verbrauchte Reservierung wieder freigegeben');

    $error = '';
    try {
        for ($i = 0; $i < 20; $i++) {
            $provider->translateBatch(['c']);
        }
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
    T::same(12, $inner->calls, 'Tageskontingent 12 Provider-Aufrufe je Benutzer: der 13. Aufruf erreicht den Provider nicht');
    T::check(str_contains($error, 'Provider-Aufrufen für diesen Benutzer'), 'Meldung nennt das Benutzerkontingent', $error);

    $other = new QuotaAwareAiProvider(new AiQuotaCountingProvider(), $quota, $quotaConfig, 8, new AiCallBudget());
    $other->translateBatch(['d']);
    T::same(1, $quota->getCurrentUsage(8, 'counting', $quotaConfig)['provider_calls_24h'], 'anderer Benutzer hat ein eigenes Kontingent');

    $rejected = false;
    try {
        (new QuotaAwareAiProvider(new AiQuotaCountingProvider(), $quota, $quotaConfig, 9, new AiCallBudget()))->reserveCalls(13);
    } catch (RuntimeException) {
        $rejected = true;
    }
    T::same([true, 0], [$rejected, $quota->getCurrentUsage(9, 'counting', $quotaConfig)['provider_calls_24h']], 'Reservierung über dem Kontingent scheitert vor dem Start und bucht nichts');
});

T::run('AIHUB-08: Aufrufbudget je Anfrage, geteilt mit Wiederholungen der ganzen Operation', static function () use ($db): void {
    $quota = new AiQuotaService($db);
    $config = [
        'providers' => ['active_provider_id' => 'mock', 'fallback_provider_id' => '', 'entries' => [['id' => 'mock', 'type' => 'mock', 'enabled' => true, 'label' => 'Mock', 'profile' => 'all']]],
        'features' => ['ai_services_enabled' => true],
        'quotas' => ['retry_count' => 2, 'daily_provider_calls_per_user' => 100000, 'monthly_requests_per_provider' => 100000, 'daily_requests_per_user' => 100, 'daily_chars_per_user' => 100000],
    ];
    $execution = new AiExecutionService(AiProviderFactory::getInstance(), $quota, new AiProviderPolicyService());

    $calls = 0;
    $attempt = 0;
    $error = '';
    try {
        $execution->execute($config, 'health', 11, 10, static function (AiProviderInterface $provider) use (&$calls, &$attempt): string {
            ++$attempt;
            for ($i = 0; $i < 30; $i++) {
                $provider->translateBatch(['x']);
                ++$calls;
            }
            if ($attempt === 1) {
                throw new RuntimeException('Probe: Connection timed out');
            }

            return 'fertig';
        });
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
    T::same(AiCallBudget::MAX_CALLS_PER_OPERATION, $calls, 'Wiederholung nach Timeout teilt das Budget: höchstens 40 Aufrufe statt 60');
    T::check(str_contains($error, 'Obergrenze von 40 Provider-Aufrufen'), 'Abbruch mit Hinweis auf die Obergrenze', $error);
    T::same(40, $quota->getCurrentUsage(11, 'mock', $config['quotas'])['provider_calls_24h'], 'gebucht sind genau die echten Aufrufe');
});

T::run('AIHUB-08: Übersetzung bucht über QuotaAwareAiProvider nur echte Aufrufe', static function () use ($db, $quotaConfig): void {
    $quota = new AiQuotaService($db);
    $inner = new AiQuotaCountingProvider();
    $config = array_merge($quotaConfig, ['daily_provider_calls_per_user' => 1000]);
    $provider = new QuotaAwareAiProvider($inner, $quota, $config, 21, new AiCallBudget());
    $blocks = [];
    for ($index = 0; $index < 300; $index++) {
        $blocks[] = ['type' => 'paragraph', 'data' => ['text' => 'Absatz Nummer ' . $index . ' mit deutschem Text']];
    }
    $result = EditorJsTranslationPipeline::getInstance()->translate(['editor_data' => ['blocks' => $blocks]], $provider, ['supported_block_types' => ['paragraph']]);
    $planned = (int) ($result['stats']['planned_batches'] ?? 0);
    $usage = $quota->getCurrentUsage(21, 'counting', $config);
    T::check($planned > 0 && $inner->calls <= min(40, 3 * $planned), '300 Absätze, Echo-Antwort: ' . $inner->calls . ' Aufrufe für ' . $planned . ' geplante Batches (vorher 325)');
    T::same($inner->calls, $usage['provider_calls_24h'], 'Benutzerkontingent zählt jeden echten Aufruf (keine Restreservierung)');

    $tight = new QuotaAwareAiProvider(new AiQuotaCountingProvider(), $quota, $config, 22, new AiCallBudget(3));
    $rejected = '';
    try {
        EditorJsTranslationPipeline::getInstance()->translate(['editor_data' => ['blocks' => $blocks]], $tight, ['supported_block_types' => ['paragraph']]);
    } catch (InvalidArgumentException $e) {
        $rejected = $e->getMessage();
    }
    T::check(str_contains($rejected, 'höchstens 3 je Anfrage'), 'Restbudget kleiner als der Plan: Abbruch vor dem ersten Aufruf', $rejected);
    T::same(0, $quota->getCurrentUsage(22, 'counting', $config)['provider_calls_24h'], 'nichts gebucht');
});

T::run('AIHUB-09: neuer Endpoint-Host verwirft den gespeicherten API-Key', static function (): void {
    $settings = AiSettingsService::getInstance();
    $entry = static fn (string $id, string $endpoint): array => ['id' => $id, 'type' => 'openai', 'label' => $id, 'enabled' => true, 'endpoint' => $endpoint, 'default_model' => 'gpt-4o-mini'];
    $meta = ['active_provider_id' => 'openai-a', 'fallback_provider_id' => ''];

    T::check($settings->saveProviders($meta, [$entry('openai-a', 'https://api.openai.com/v1')], ['openai-a' => 'sk-alt']), 'Provider mit Schlüssel gespeichert');
    T::same('sk-alt', $settings->getProviderSecret('openai-a', 'openai'), 'Schlüssel gespeichert');

    $settings->saveProviders($meta, [$entry('openai-a', 'https://API.openai.com:443/v2')]);
    T::same(['sk-alt', []], [$settings->getProviderSecret('openai-a', 'openai'), $settings->getSecretsDroppedOnEndpointChange()], 'gleicher Host (anderer Pfad, Groß-/Kleinschreibung, Standardport): Schlüssel bleibt');

    $settings->saveProviders($meta, [$entry('openai-a', 'https://evil.example/v1')]);
    T::same(['', ['openai-a']], [$settings->getProviderSecret('openai-a', 'openai'), $settings->getSecretsDroppedOnEndpointChange()], 'anderer Host ohne neuen Schlüssel: gespeicherter Schlüssel verworfen');

    $settings->saveProviders($meta, [$entry('openai-a', 'https://other.example/v1')], ['openai-a' => 'sk-neu']);
    T::same(['sk-neu', []], [$settings->getProviderSecret('openai-a', 'openai'), $settings->getSecretsDroppedOnEndpointChange()], 'anderer Host mit neuem Schlüssel: neuer Schlüssel gilt');

    $settings->saveProviders($meta, [$entry('openai-a', 'https://other.example:8443/v1')]);
    T::same('', $settings->getProviderSecret('openai-a', 'openai'), 'anderer Port gilt als anderer Host');

    // Legacy-Schlüssel des Typs dient Providern ohne eigenes Secret als Rückfall.
    SettingsService::getInstance()->set(AiSettingsService::GROUP_PROVIDERS, 'openai_api_key', 'sk-legacy', true, 0);
    $entries = [$entry('openai-a', 'https://other.example:8443/v1'), $entry('openai-c', 'https://api.openai.com/v1'), $entry('openai-d', 'https://api.openai.com/v1')];
    $settings->saveProviders($meta, $entries);
    T::same(['sk-legacy', 'sk-legacy'], [$settings->getProviderSecret('openai-c', 'openai'), $settings->getProviderSecret('openai-d', 'openai')], 'Vorbedingung: Legacy-Schlüssel als Rückfall');

    $entries[1] = $entry('openai-c', 'https://evil.example/v1');
    $settings->saveProviders($meta, $entries);
    T::same('', $settings->getProviderSecret('openai-c', 'openai'), 'verschobener Provider erhält auch den Legacy-Schlüssel nicht mehr');
    T::same('sk-legacy', $settings->getProviderSecret('openai-d', 'openai'), 'Provider mit unverändertem Host behält den Schlüssel (als eigenes Secret übernommen)');
    T::same('', SettingsService::getInstance()->getString(AiSettingsService::GROUP_PROVIDERS, 'openai_api_key'), 'Legacy-Schlüssel gelöscht');
    T::check(in_array('openai-c', $settings->getSecretsDroppedOnEndpointChange(), true), 'verworfener Schlüssel wird gemeldet');

    $module = (string) file_get_contents(ABSPATH . 'admin/modules/system/AiServicesModule.php');
    T::check(str_contains($module, 'getSecretsDroppedOnEndpointChange()') && str_contains($module, 'Bitte den Schlüssel für den neuen Endpoint neu eingeben.'), 'Admin-Modul meldet den verworfenen Schlüssel');
});

T::finish();
