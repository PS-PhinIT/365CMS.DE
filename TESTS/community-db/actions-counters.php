<?php
/**
 * Worker-Aktionen der Zählerabschnitte (Audit AP-10.3, `sections-counters.php`). Geladen von `worker.php`; sieht `$db`, `$settings`
 * und `$can`.
 *
 *  privacy.erase   (args: `user`) `CommunityPrivacy::erase()` mit dem Löschmodus aus den Einstellungen des Auftrags (`erase_mode`);
 *                  Ergebnis: Zeilen je Schritt
 *  trash.restore   (args: `topic`, `user`) `TopicTrashService::restore()`
 *  reaction.sweep  (args: `user`, `posts`, `steps`) je Beitrag nacheinander die Schritte (`remove` oder eine Reaktionsart) über
 *                  `ReactionService`; Ergebnis: Fehlercodes außer `post_not_found`
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

use CMS\Services\Community\CommunityPrivacy;
use CMS\Services\Community\Service\ReactionService;
use CMS\Services\Community\Service\TopicTrashService;

return [
    'privacy.erase' => static function (array $args) use ($db, $settings): array {
        $counts = (new CommunityPrivacy($db, $settings, static function (array $postIds): void {
        }))->erase((int) $args['user']);

        return ['success' => true, 'counts' => $counts];
    },
    'trash.restore' => static function (array $args) use ($db): array {
        $noop = static function (mixed ...$args): void {
        };

        return (new TopicTrashService($db, null, $noop, $noop, $noop))->restore((int) $args['topic'], (int) $args['user']);
    },
    'reaction.sweep' => static function (array $args) use ($db, $settings, $can): array {
        $service = new ReactionService($db, $settings, null, $can, static function (): void {
        }, static fn (): array => ['allowed' => true, 'retry_after' => 0]);
        $errors = [];
        foreach ((array) $args['posts'] as $post) {
            foreach ((array) $args['steps'] as $step) {
                $result = $step === 'remove' ? $service->remove((int) $args['user'], (int) $post) : $service->set((int) $args['user'], (int) $post, (string) $step);
                // Ein Beitrag im Papierkorb oder ein gesperrtes Thema lehnt ab; gezählt wird nur, was die Datenbank verweigert.
                if (empty($result['success']) && in_array((string) ($result['error'] ?? ''), ['db_error', 'busy'], true)) {
                    $errors[] = (string) $result['error'];
                }
            }
        }

        return ['success' => $errors === [], 'errors' => array_values(array_unique($errors))];
    },
];
