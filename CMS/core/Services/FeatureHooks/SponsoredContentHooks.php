<?php
/**
 * Hooks der Kennzeichnung „Gesponsert / Anzeige“ (4.3.5, S-01).
 *
 * Speichern: Filter `cms_prepare_post_save_payload` (Priorität 40). `PostsModule::save()` baut `post_meta_json` aus den
 * Vorlagenfeldern neu (ohne Vorlagenfelder `null`); dieser Hook führt den reservierten Block `_cms` danach wieder
 * zusammen:
 * - Formular mit `sponsored_present=1`: Zustand aus den Feldern (`SponsoredContentService::normalizeInput()`);
 *   `set_by`/`set_at` setzt der Server, nur wenn sich sichtbare Angaben ändern.
 * - Ohne `sponsored_present` (Mitglieder-Entwurf, Plugins, Importe über `save()`): `_cms` aus der gespeicherten Zeile
 *   bleibt unverändert erhalten.
 * Ist der Beitrag nicht gekennzeichnet und gab es keinen `_cms`-Block, bleibt `post_meta_json` unangetastet.
 *
 * Die letzte Entscheidung je Beitrag steht für Folgeschritte (Rechte beim Entfernen, Audit nach dem Speichern) über
 * `lastDecision()` bereit.
 *
 * @package CMSv2\Core\Services\FeatureHooks
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\SponsoredContentService;

if (!defined('ABSPATH')) {
    exit;
}

final class SponsoredContentHooks
{
    public const SAVE_PRIORITY = 40;

    /** @var array{id:int,old:?array,new:?array,present:bool,error:?string}|null */
    private static ?array $lastDecision = null;

    public static function register(): void
    {
        Hooks::addFilter('cms_prepare_post_save_payload', [self::class, 'filterSavePayload'], self::SAVE_PRIORITY);
        Hooks::addAction('cms_after_post_save', static function (mixed $id = 0): void {
            SponsoredContentService::getInstance()->forgetCache('post', (int) $id);
        }, 5);
    }

    /**
     * @param mixed $payload Speicher-Payload aus `PostsModule::save()`
     * @param mixed $post    Rohdaten des Formulars
     */
    public static function filterSavePayload(mixed $payload = [], mixed $post = [], mixed $id = 0, mixed $userId = 0): mixed
    {
        if (!is_array($payload) || !array_key_exists('post_meta_json', $payload)) {
            return $payload;
        }

        try {
            $service = SponsoredContentService::getInstance();
            $postId = (int) $id;
            $storedJson = $postId > 0 ? self::loadStoredMetaJson($postId) : null;
            $old = $service->fromMetaJson($storedJson);
            $input = $service->normalizeInput(is_array($post) ? $post : []);

            $new = $old;
            if ($input['present']) {
                $new = $input['value'];
                if ($new !== null) {
                    if ($old !== null && $service->sameDisclosure($old, $new)) {
                        $new['set_by'] = $old['set_by'];
                        $new['set_at'] = $old['set_at'];
                    } else {
                        $new['set_by'] = max(0, (int) $userId);
                        $new['set_at'] = date(DATE_ATOM);
                    }
                }
            }

            self::$lastDecision = [
                'id' => $postId,
                'old' => $old,
                'new' => $new,
                'present' => $input['present'],
                'error' => $input['error'],
            ];

            $templateJson = is_string($payload['post_meta_json']) ? $payload['post_meta_json'] : null;
            $hasReserved = $service->carryReservedNamespace(null, $storedJson) !== null;
            if ($new === null && !$hasReserved) {
                return $payload;
            }

            $merged = $service->carryReservedNamespace($templateJson, $storedJson);
            $payload['post_meta_json'] = $service->mergeIntoMetaJson($merged, $new);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('core.sponsored')->warning('Kennzeichnung „Anzeige“ konnte nicht übernommen werden.', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }

        return $payload;
    }

    /**
     * Ergebnis des letzten Speicherfilters (alt/neu, ob die Formulargruppe mitgeschickt wurde, Fehler der Sponsor-URL).
     *
     * @return array{id:int,old:?array,new:?array,present:bool,error:?string}|null
     */
    public static function lastDecision(): ?array
    {
        return self::$lastDecision;
    }

    private static function loadStoredMetaJson(int $id): ?string
    {
        $db = Database::instance();
        $value = $db->get_var("SELECT post_meta_json FROM {$db->getPrefix()}posts WHERE id = ? LIMIT 1", [$id]);

        return is_string($value) ? $value : null;
    }
}
