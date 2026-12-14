<?php
/**
 * Worker-Aktion der Neuberechnung (4.3.0, W4.6, `sections-recount.php`). Geladen von `worker.php`; sieht `$db`.
 *
 *  community.recount  (args: `rounds`, optional `forum`) `CounterRecount::run()` so oft nacheinander; Ergebnis: je Runde `changed`
 *                     (null = Sperre belegt)
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

use CMS\Services\Community\Service\CounterRecount;

return [
    'community.recount' => static function (array $args) use ($db): array {
        $service = new CounterRecount($db);
        $rounds = [];
        $examples = [];
        for ($i = 0; $i < max(1, (int) ($args['rounds'] ?? 1)); $i++) {
            $report = $service->run(isset($args['forum']) ? (int) $args['forum'] : null);
            $rounds[] = $report === null ? null : $report['changed'];
            $examples[] = $report['examples'] ?? null;
        }

        return ['success' => true, 'rounds' => $rounds, 'examples' => $examples];
    },
];
