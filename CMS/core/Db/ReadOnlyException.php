<?php
declare(strict_types=1);

namespace CMS\Db;

if (!defined('ABSPATH')) {
    exit;
}

/** Schreibversuch, während die Anfrage nur lesen darf ({@see \CMS\Http\ReadOnlyMode}, 4.5.4). */
final class ReadOnlyException extends \RuntimeException
{
    public function __construct(string $message = 'Diese Anfrage darf nur lesen.', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
