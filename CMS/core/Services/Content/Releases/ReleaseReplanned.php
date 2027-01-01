<?php
/**
 * Der Termin des Pakets hat sich während des Laufs geändert (4.5.1). Der Lauf hört auf, das Paket bleibt, wie es jetzt ist.
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

if (!defined('ABSPATH')) {
    exit;
}

final class ReleaseReplanned extends \RuntimeException
{
}
