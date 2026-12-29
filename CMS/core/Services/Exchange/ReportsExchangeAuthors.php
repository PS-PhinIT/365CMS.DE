<?php
/**
 * Optional für ExchangeProvider (4.4.0): Konten, die der Export im Manifest nennt, damit der Import sie zuordnen kann.
 * Beiträge und Seiten sind immer dabei.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

if (!defined('ABSPATH')) {
    exit;
}

interface ReportsExchangeAuthors
{
    /** @return list<int> */
    public function exchangeAuthorIds(): array;
}
