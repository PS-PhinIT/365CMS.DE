<?php
declare(strict_types=1);

namespace CMS\Cli;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Benutzungsfehler der Konsole (Exit 2) mit stabilem Code: `unknown_command`, `invalid_option`, `invalid_value`,
 * `missing_value`, `missing_argument`, `unexpected_argument`, `confirmation_required`, `confirmation_declined`;
 * seit 4.3.2 bei der Passworteingabe `password_mismatch`, `echo_unavailable` und `input_aborted`, außerdem
 * `output_in_webroot` (`diagnose --output`) und `ambiguous_user` (`--user` passt auf zwei Konten).
 */
final class UsageException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
