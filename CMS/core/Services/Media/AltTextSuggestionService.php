<?php
/**
 * Alternativtext-Vorschläge für Bilder der Mediathek (V50-19, 4.4.1).
 *
 * Nur auf Knopfdruck und nur als Vorschlag: Der Text steht im Feld, gespeichert wird er erst durch die Person am Bildschirm.
 * An den Anbieter geht eine verkleinerte Fassung ohne Metadaten, ohne Dateinamen und ohne Pfad. Dateien von Mitgliedern sind
 * ausgeschlossen (`MediaService::imageForDescription()`).
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

use CMS\AuditLogger;
use CMS\Logger;
use CMS\Services\AI\AiService;
use CMS\Services\AI\AiSettingsService;
use CMS\Services\CoreModuleService;
use CMS\Services\MediaService;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class AltTextSuggestionService
{
    /** @return array{enabled: bool, ready: bool, reason: string} */
    public static function availability(): array
    {
        try {
            $settings = AiSettingsService::getInstance();
            $features = CoreModuleService::getInstance()->isModuleEnabled('ai_services') ? $settings->getFeatures() : [];
            if (empty($features['ai_services_enabled']) || empty($features['ai_alt_text_enabled'])) {
                return ['enabled' => false, 'ready' => false, 'reason' => ''];
            }
            $configuration = $settings->getConfiguration();
            $providers = (array) ($configuration['providers'] ?? []);
            foreach ((array) ($providers['entries'] ?? []) as $provider) {
                if (is_array($provider) && ($provider['id'] ?? '') === ($providers['active_provider_id'] ?? null)) {
                    $readiness = $settings->getProviderReadiness($configuration, $provider, 'alt_text', (string) ($configuration['translation']['default_source_locale'] ?? 'de'));

                    return ['enabled' => true, 'ready' => (bool) $readiness['ready'], 'reason' => (string) $readiness['reason']];
                }
            }
        } catch (\Throwable) {
        }

        return ['enabled' => false, 'ready' => false, 'reason' => ''];
    }

    public static function suggest(string $path, int $userId): string|WP_Error
    {
        $availability = self::availability();
        if (!$availability['ready']) {
            return new WP_Error('ai_unavailable', $availability['reason'] !== '' ? $availability['reason'] : 'Alternativtext-Vorschläge sind nicht aktiviert.');
        }
        $image = MediaService::getInstance()->imageForDescription($path);
        if ($image instanceof WP_Error) {
            return $image;
        }

        try {
            $result = AiService::getInstance()->suggestAltText($image, $userId);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.media')->warning('Alternativtext konnte nicht vorgeschlagen werden.', ['exception' => $e::class, 'message' => $e->getMessage()]);
            AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'ai.media.alt_text.failed', 'Alternativtext konnte nicht vorgeschlagen werden.', 'media', null, ['path' => $path, 'exception' => $e::class], 'warning');

            return new WP_Error('ai_failed', 'Der KI-Dienst hat keinen Vorschlag geliefert. Einzelheiten stehen im Protokoll.');
        }
        AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'ai.media.alt_text.processed', 'Alternativtext für ein Bild vorgeschlagen.', 'media', null, [
            'path' => $path,
            'user_id' => $userId,
            'provider' => (string) ($result['provider']['slug'] ?? ''),
            'locale' => $result['telemetry']['locale'],
            'duration_ms' => $result['telemetry']['duration_ms'],
        ], 'info');

        return $result['text'];
    }
}
