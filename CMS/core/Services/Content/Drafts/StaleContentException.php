<?php
/** Der Inhalt hat sich zwischen Prüfen und Schreiben geändert (4.5.0): Der Dienst gleicht neu ab, statt den fremden Stand zu überschreiben. */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

if (!defined('ABSPATH')) {
    exit;
}

final class StaleContentException extends \RuntimeException
{
}
