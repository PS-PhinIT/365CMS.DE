<?php
declare(strict_types=1);

namespace CMS\Cli;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Standardwerte für Konsolenbefehle (4.3, W2.0): lesend, ohne Optionen, Argumente und Vorprüfung, Audit-Kategorie `system`.
 * Ein Befehl überschreibt nur, was er braucht, und implementiert {@see Command::description()} und {@see Command::execute()}.
 */
abstract class AbstractCommand implements Command
{
    public function options(): array
    {
        return [];
    }

    public function arguments(): array
    {
        return [];
    }

    public function writes(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function auditCategory(): string
    {
        return 'system';
    }

    public function preflightProfile(): ?string
    {
        return null;
    }
}
