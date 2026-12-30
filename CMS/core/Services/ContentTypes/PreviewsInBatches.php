<?php
/**
 * Zusatzfähigkeit eines ExchangeProvider (4.4.6): Abfragen der Import-Vorschau für einen ganzen Stapel vorab bündeln.
 *
 * Optional; ohne sie ruft die Vorschau wie bisher `preview()` je Datensatz auf.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\ContentTypes;

if (!defined('ABSPATH')) {
    exit;
}

interface PreviewsInBatches
{
    /**
     * Gilt für die folgenden `preview()`-Aufrufe. Eine leere Liste verwirft alles Vorgemerkte: `import()` ruft `preview()`
     * ebenfalls auf und muss den aktuellen Stand sehen.
     *
     * @param list<array<string, mixed>> $records
     */
    public function preparePreview(array $records): void;
}
