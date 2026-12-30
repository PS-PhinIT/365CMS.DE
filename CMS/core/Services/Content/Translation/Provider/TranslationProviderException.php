<?php
declare(strict_types=1);

namespace CMS\Services\Content\Translation\Provider;

if (!defined('ABSPATH')) {
    exit;
}

/** Fehler eines Übersetzungsdienstes; die Meldung ist für die Redaktion bestimmt und enthält nie den Schlüssel. */
final class TranslationProviderException extends \RuntimeException
{
    /** @param bool $billed true, wenn der Anbieter den Text schon berechnet haben kann (Zeitüberschreitung, unlesbare Antwort) */
    public function __construct(string $message, public readonly bool $billed = false)
    {
        parent::__construct($message);
    }
}
