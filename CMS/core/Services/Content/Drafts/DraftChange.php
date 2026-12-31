<?php
/**
 * Eine geprüfte Feldmenge auf dem Weg durch die Phasen prüfen, vorbereiten, schreiben und bekanntgeben (4.5.0).
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

if (!defined('ABSPATH')) {
    exit;
}

final class DraftChange
{
    /** Stand der Zeile (`DraftProvider::rowVersion()`), auf dem die Änderung beruht; `apply()` schreibt nur, wenn er noch gilt. Leer: ohne Prüfung. */
    public string $rowVersion = '';

    /**
     * @param array<string, mixed> $fields bereinigte Feldwerte
     * @param object $save Vorgang des Moduls, z. B. ContentSave
     */
    public function __construct(public readonly DraftKey $key, public array $fields, public readonly object $save)
    {
    }
}
