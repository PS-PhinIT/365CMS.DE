<?php
declare(strict_types=1);

namespace CMS\Services\Access;

if (!defined('ABSPATH')) {
    exit;
}

/** Die gewählte Regel lässt sich an einem neuen Inhalt nicht setzen (4.6.1). Der Text gehört in die Oberfläche; angelegt wird dann nichts. */
final class AccessRefused extends \DomainException
{
}
