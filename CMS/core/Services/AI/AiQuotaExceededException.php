<?php
declare(strict_types=1);

namespace CMS\Services\AI;

if (!defined('ABSPATH')) {
    exit;
}

/** Kontingent ausgeschöpft (4.4.3): Die Meldung darf der Benutzer sehen, anders als Fehler des Anbieters. */
final class AiQuotaExceededException extends \RuntimeException
{
}
