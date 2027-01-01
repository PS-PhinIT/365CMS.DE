<?php
/**
 * Ein Inhalt lässt sich so nicht mit dem Paket veröffentlichen (4.5.1). Der Text steht in der Oberfläche.
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

if (!defined('ABSPATH')) {
    exit;
}

final class ReleaseBlocked extends \DomainException
{
    /** @param array<string, mixed>|null $report Ergebnis der Prüfung, wenn es eines gibt */
    public function __construct(string $message, public readonly ?array $report = null)
    {
        parent::__construct($message);
    }
}
