<?php
/**
 * Optionale Fähigkeit eines Papierkorb-Typs: Vorarbeit für einen Block, bevor `TrashService` die Einträge einzeln endgültig löscht (4.4.6).
 *
 * Gedacht für abhängige Daten, die sich gesammelt viel schneller entfernen lassen als je Eintrag. Die Vorarbeit läuft vor dem Löschen:
 * Bricht der Aufruf dazwischen ab, liegen die Einträge noch im Papierkorb und der nächste Lauf holt den Rest nach. Einzelne Aufrufe
 * von `deletePermanently()` ohne Vorarbeit müssen weiterhin vollständig löschen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\ContentTypes;

if (!defined('ABSPATH')) {
    exit;
}

interface BatchDeleteProvider extends TrashProvider
{
    /** @param list<int> $ids höchstens 100 Einträge, die gleich gelöscht werden sollen; nicht geprüft, ob sie im Papierkorb liegen */
    public function prepareDeletion(array $ids): void;
}
