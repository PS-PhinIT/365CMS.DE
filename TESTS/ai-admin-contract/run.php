<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
$cms = $root . 'CMS' . DIRECTORY_SEPARATOR;

/** @throws RuntimeException */
function aiAdminContractAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$files = [
    'aiPage' => $cms . 'admin/ai-page.php',
    'adminView' => $cms . 'admin/views/system/ai-services.php',
    'adminAsset' => $cms . 'assets/js/admin-ai-services.js',
    'publicRouter' => $cms . 'core/Routing/PublicRouter.php',
    'execution' => $cms . 'core/Services/AI/AiExecutionService.php',
    'policy' => $cms . 'core/Services/AI/AiProviderPolicyService.php',
    'quota' => $cms . 'core/Services/AI/AiQuotaService.php',
    'quotaAwareProvider' => $cms . 'core/Services/AI/QuotaAwareAiProvider.php',
    'settings' => $cms . 'core/Services/AI/AiSettingsService.php',
    'factory' => $cms . 'core/Services/AI/AiProviderFactory.php',
    'ollama' => $cms . 'core/Services/AI/Providers/OllamaAiProvider.php',
    'openAiCompatible' => $cms . 'core/Services/AI/Providers/OpenAiCompatibleProvider.php',
    'abstractProvider' => $cms . 'core/Services/AI/Providers/AbstractPromptingAiProvider.php',
    'azure' => $cms . 'core/Services/AI/Providers/AzureOpenAiProvider.php',
    'rolesModule' => $cms . 'admin/modules/users/RolesModule.php',
    'rolesView' => $cms . 'admin/views/users/roles.php',
    'roleDefinitions' => $cms . 'includes/functions/roles.php',
    'translateEndpoint' => $cms . 'admin/ai-translate-editorjs.php',
    'seoEndpoint' => $cms . 'admin/ai-generate-seo-metadata.php',
    'rbacDoc' => $root . 'DOC/admin/users-groups/RBAC.md',
    'translationModule' => $cms . 'admin/modules/system/AiEditorJsTranslationModule.php',
    'seoModule' => $cms . 'admin/modules/system/AiEditorJsSeoMetadataModule.php',
    'service' => $cms . 'core/Services/AI/AiService.php',
];
foreach ($files as $label => $file) {
    aiAdminContractAssert(is_file($file), 'Erforderliche AI-Vertragsdatei fehlt: ' . $label);
    $content = file_get_contents($file);
    aiAdminContractAssert(is_string($content) && $content !== '', 'AI-Vertragsdatei ist nicht lesbar: ' . $label);
    $files[$label] = $content;
}

aiAdminContractAssert(str_contains($files['aiPage'], "'check_provider_health'"), 'Provider-Healthcheck ist nicht nur auf der AI-Adminseite registriert.');
aiAdminContractAssert(str_contains($files['aiPage'], "'delete_provider'"), 'Sichere Provider-Löschung ist nicht nur auf der AI-Adminseite registriert.');
aiAdminContractAssert(!str_contains($files['publicRouter'], 'ai-generate-seo-metadata'), 'SEO-AI-Endpunkt darf nicht im PublicRouter registriert sein.');
aiAdminContractAssert(!str_contains($files['publicRouter'], 'generate_content_draft'), 'Content-Creator darf nicht im PublicRouter registriert sein.');
aiAdminContractAssert(!str_contains($files['publicRouter'], 'ai-translate-editorjs'), 'Translation darf nicht im PublicRouter registriert sein.');
aiAdminContractAssert(!str_contains(strtolower($files['adminView']), '<script'), 'Die AI-Admin-View darf kein CSP-inkompatibles Inline-Skript enthalten.');
aiAdminContractAssert(str_contains($files['adminAsset'], 'bindProviderDeletionConfirm'), 'Die Provider-Löschbestätigung fehlt im dedizierten Admin-Asset.');
aiAdminContractAssert(str_contains($files['execution'], 'quotaService->reserve'), 'AI-Ausführung reserviert kein Kontingent vor Provider-Aufrufen.');
aiAdminContractAssert(str_contains($files['execution'], 'QuotaAwareAiProvider'), 'AI-Ausführung zählt keine einzelnen Provider-Aufrufe.');
aiAdminContractAssert(str_contains($files['execution'], '$quotaAwareProvider->complete'), 'Live-Healthchecks werden nicht gegen die Provider-Quota gezählt.');
aiAdminContractAssert(str_contains($files['execution'], "'fallback'"), 'AI-Ausführung enthält keinen Fallback-Pfad.');
aiAdminContractAssert(str_contains($files['policy'], 'ai_external_provider_data_sharing_enabled'), 'External-Egress-Gate wird nicht erzwungen.');
aiAdminContractAssert(str_contains($files['policy'], 'ai_beta_providers_enabled'), 'Beta-Gate wird nicht erzwungen.');
aiAdminContractAssert(str_contains($files['quota'], 'FOR UPDATE'), 'AI-Quota-Reservierung ist nicht atomar gesperrt.');
aiAdminContractAssert(str_contains($files['quota'], 'reserveProviderCall'), 'AI-Quota trennt Provider-Aufrufe nicht von Benutzeroperationen.');
// Audit 4.2.0 (AP-19): INSERT IGNORE + FOR UPDATE stuft eine geteilte Sperre hoch; parallele Anfragen auf derselben
// Anbieterzeile brachen auf MariaDB mit Deadlock ab. Exklusive Sperre beim Anlegen, Wiederholung nur bei Deadlock.
aiAdminContractAssert(!str_contains($files['quota'], 'INSERT IGNORE'), 'AI-Quota legt Zählerzeilen mit geteilter Sperre an (Deadlock bei parallelen Anfragen).');
aiAdminContractAssert(str_contains($files['quota'], 'ON DUPLICATE KEY UPDATE id = id'), 'AI-Quota sperrt vorhandene Zählerzeilen nicht exklusiv beim Anlegen.');
aiAdminContractAssert(substr_count($files['quota'], 'FOR UPDATE') === 1, 'AI-Quota hat mehr als einen Reservierungsweg.');
aiAdminContractAssert(str_contains($files['quota'], "=== '40001'") && str_contains($files['quota'], '=== 1213'), 'AI-Quota wiederholt eine Reservierung nach Deadlock nicht.');
aiAdminContractAssert(str_contains($files['quotaAwareProvider'], 'reserveProviderCall'), 'Provider-Aufrufe werden nicht vor jeder Batch-/Completion-Anfrage reserviert.');
aiAdminContractAssert(str_contains($files['factory'], 'assertHttpsEndpoint'), 'Cloud-AI-Endpoints werden nicht auf HTTPS erzwungen.');
aiAdminContractAssert(str_contains($files['settings'], 'getProviderReadiness'), 'AI-Admin besitzt keine zentrale Readiness-Prüfung.');
aiAdminContractAssert(str_contains($files['settings'], "'all' => 'Alle Funktionen'"), 'Das Betriebsprofil „Alle Funktionen“ ist nicht zentral definiert.');
aiAdminContractAssert(str_contains($files['adminView'], '$providerProfiles'), 'Die AI-Admin-View rendert Betriebsprofile nicht zentral.');
aiAdminContractAssert(substr_count($files['service'], '$locale') >= 8, 'SEO-/Content-Entwürfe erzwingen keine Provider-Locale-Policy.');
// Audit 4.3.6 (AIHUB-15): Die Fehlermeldung baut seither die Basisklasse für alle Provider; der Verhaltenstest unten prüft das Format.
aiAdminContractAssert(
    str_contains($files['abstractProvider'], "'HTTP-Status '") && str_contains($files['openAiCompatible'], 'buildProviderErrorMessage'),
    'Providerfehler bewahren HTTP-Status nicht für Retry/Fallback.'
);
aiAdminContractAssert(!str_contains($files['ollama'], "'allowPrivateHosts' => true"), 'Ollama darf den globalen SSRF-Schutz nicht deaktivieren.');
aiAdminContractAssert(str_contains($files['ollama'], 'allowedPrivateHosts'), 'Ollama benötigt eine explizite Private-Host-Allowlist.');
aiAdminContractAssert(str_contains($files['translationModule'], "'user_id' => \$userId"), 'Translation übergibt keinen Benutzer an die Quota-Schicht.');
aiAdminContractAssert(str_contains($files['seoModule'], "'user_id' => \$userId"), 'SEO-Generator übergibt keinen Benutzer an die Quota-Schicht.');
aiAdminContractAssert(str_contains($files['service'], 'sanitizeTranslationResult'), 'Provider-Übersetzungen werden nicht serverseitig erneut sanitisiert.');
aiAdminContractAssert(str_contains($files['translationModule'], 'resolveChunkSession'), 'Blockweise Übersetzung besitzt keine serverseitige Sitzungsprüfung.');
aiAdminContractAssert(str_contains($files['quota'], '[self::USER_DAILY_CHARACTERS, $today, $userId, \'\', 0, $characterCount]'), 'Folge-Chunks der blockweisen Übersetzung reservieren keine Zeichen-Quota.');

// Audit 4.3.6 (AIHUB-14): AiQuotaService legt die Tabelle nicht mehr bei jeder Instanz an (DDL je Request); das tun
// Installation, Migration und SchemaManager::ensureRuntimeSchema(). Laufzeitprüfung mit Anweisungsprotokoll: TESTS/ai-quota.
aiAdminContractAssert(preg_match('/CREATE\s+TABLE|->exec\(/i', $files['quota']) !== 1, 'AiQuotaService führt bei jeder Instanziierung DDL aus.');
aiAdminContractAssert(!str_contains($files['quota'], 'ensureTable'), 'AiQuotaService ruft weiterhin ensureTable() auf.');

// Audit 4.3.6 (AIHUB-10, Entscheidung F8-8): use_ai_* sind derzeit nur für Admins wirksam und so gekennzeichnet.
foreach (['translateEndpoint' => 'use_ai_translation', 'seoEndpoint' => 'use_ai_seo_meta'] as $endpoint => $capability) {
    $adminCheck = strpos($files[$endpoint], 'isAdmin()');
    $capabilityCheck = strpos($files[$endpoint], "'" . $capability . "'");
    aiAdminContractAssert($adminCheck !== false && $capabilityCheck !== false && $adminCheck < $capabilityCheck, $endpoint . ': Die Admin-Prüfung muss vor der Capability-Prüfung stehen.');
}
$adminOnly = ['use_ai_translation', 'use_ai_rewrite', 'use_ai_summary', 'use_ai_seo_meta'];
aiAdminContractAssert(
    preg_match("/ADMIN_ONLY_CAPABILITIES\s*=\s*\[([^\]]*)\]/", $files['rolesModule'], $adminOnlyMatch) === 1
        && array_diff($adminOnly, array_map(static fn (string $value): string => trim($value, " '\""), explode(',', $adminOnlyMatch[1]))) === [],
    'RolesModule kennzeichnet use_ai_* nicht als „derzeit nur Admin“.'
);
aiAdminContractAssert(str_contains($files['rolesModule'], "'adminOnlyCapabilities' => self::ADMIN_ONLY_CAPABILITIES"), 'Die Rollenansicht erhält die nur für Admins wirksamen Rechte nicht.');
aiAdminContractAssert(str_contains($files['rolesView'], 'derzeit nur Admin') && str_contains($files['rolesView'], '$adminOnlyCapabilities[$cap]'), 'Die Rollenmatrix zeigt den Hinweis „derzeit nur Admin“ nicht an.');
aiAdminContractAssert(preg_match('/derzeit nur Admin.*\n(?:.*\n){0,2}\s*\'use_ai_translation\' => true/u', $files['roleDefinitions']) === 1, 'roles.php kennzeichnet die use_ai_*-Rechte des Redakteurs nicht als „derzeit nur Admin“.');
aiAdminContractAssert(preg_match('/\| KI \|[^\n]*use_ai_seo_meta[^\n]*derzeit nur Admin/u', $files['rbacDoc']) === 1, 'RBAC.md führt use_ai_* ohne den Hinweis „derzeit nur Admin“.');
aiAdminContractAssert(
    preg_match_all('/^\|[^\n]*use_ai_[^\n]*$/mu', $files['rbacDoc'], $rbacAiRows) > 0
        && array_filter($rbacAiRows[0], static fn (string $row): bool => !str_contains($row, 'derzeit nur Admin')) === [],
    'RBAC.md: eine Tabellenzeile mit use_ai_* (z. B. Rolle editor) trägt den Hinweis „derzeit nur Admin“ nicht.'
);

// Audit 4.3.6 (AIHUB-15): Fehlerobjekte ohne Meldung erzeugen keine „Array to string conversion“-Warnung und keine Meldung „Array“.
// Erfolgsantwort von Ollama mit Array statt Text: Verhaltenstest über HTTP mit der Ollama-Attrappe der Suite ai-injection.
if (!defined('ABSPATH')) {
    define('ABSPATH', $cms);
}
require_once $cms . 'core/Services/AI/AiProviderInterface.php';
require_once $cms . 'core/Services/AI/Providers/AbstractPromptingAiProvider.php';
require_once $cms . 'core/Services/AI/Providers/OpenAiCompatibleProvider.php';
require_once $cms . 'core/Services/AI/Providers/AzureOpenAiProvider.php';
require_once $cms . 'core/Services/AI/Providers/OllamaAiProvider.php';
$providerError = static function (string $class, array $response): array {
    $provider = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    (new ReflectionMethod(\CMS\Services\AI\Providers\AbstractPromptingAiProvider::class, '__construct'))->invoke($provider, 'probe', 'Probe', 'model');
    $method = new ReflectionMethod($class, 'buildTransportError');
    $warnings = [];
    set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
        $warnings[] = $errstr;
        return true;
    });
    try {
        $message = $method->getNumberOfParameters() > 1 ? $method->invoke($provider, $response, 'Probe') : $method->invoke($provider, $response);
    } finally {
        restore_error_handler();
    }

    return [(string) $message, $warnings];
};
foreach ([
    \CMS\Services\AI\Providers\OpenAiCompatibleProvider::class,
    \CMS\Services\AI\Providers\AzureOpenAiProvider::class,
    \CMS\Services\AI\Providers\OllamaAiProvider::class,
] as $providerClass) {
    $short = substr($providerClass, strrpos($providerClass, '\\') + 1);
    foreach (['{"error":{"code":500}}', '{"error":{"message":{"text":"x"}}}', '{"message":["a"],"error":[]}', '["Array"]'] as $body) {
        [$message, $warnings] = $providerError($providerClass, ['status' => 500, 'body' => $body, 'error' => '']);
        aiAdminContractAssert($warnings === [], $short . ': Fehlerantwort ' . $body . ' erzeugt PHP-Warnungen: ' . implode('; ', $warnings));
        aiAdminContractAssert(!str_contains($message, 'Array'), $short . ': Fehlerantwort ' . $body . ' ergibt die Meldung „' . $message . '“.');
        aiAdminContractAssert(str_contains($message, 'HTTP-Status 500.'), $short . ': HTTP-Status fehlt in „' . $message . '“ (Retry/Fallback erkennt 5xx nicht).');
    }
    [$message] = $providerError($providerClass, ['status' => 503, 'body' => '{"error":{"code":"overloaded"}}', 'error' => '']);
    aiAdminContractAssert(str_contains($message, 'Fehlercode overloaded'), $short . ': skalarer Fehlercode fehlt in „' . $message . '“.');
    [$message] = $providerError($providerClass, ['status' => 429, 'body' => ($short === 'OllamaAiProvider' ? '{"error":"Rate limit"}' : '{"error":{"message":"Rate limit"}}'), 'error' => '']);
    aiAdminContractAssert(str_contains($message, 'HTTP-Status 429. Rate limit'), $short . ': skalare Fehlermeldung fehlt in „' . $message . '“.');
    [$message, $warnings] = $providerError($providerClass, ['status' => 0, 'body' => '', 'error' => ['curl' => 28]]);
    aiAdminContractAssert($warnings === [] && !str_contains($message, 'Array'), $short . ': Transportfehler als Array ergibt „' . $message . '“.');
}

echo "AI admin contract tests passed.\n";
