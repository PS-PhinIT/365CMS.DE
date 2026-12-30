<?php
/**
 * Adresse einer Arbeitsfassung (4.5.0): Typ aus `TranslationRepository::TYPES`, Nummer des Inhalts und Sprache. Ohne Sprache enthält sie
 * Deutsch, Englisch und die gemeinsamen Angaben, sonst eine Fassung aus `content_translations`.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

final readonly class DraftKey
{
    public function __construct(public string $type, public int $id, public string $locale = '')
    {
        if (!isset(TranslationRepository::TYPES[$type]) || $id <= 0 || preg_match('/^(?:[a-z]{2,3}(?:-[a-z0-9]{2,6})?)?$/iD', $locale) !== 1) {
            throw new \InvalidArgumentException('Ungültiger Schlüssel einer Arbeitsfassung.');
        }
    }

    /** Schlüssel der Speichersperre, derselbe wie beim direkten Speichern (ContentLock). */
    public function lockKey(): string
    {
        return $this->locale !== '' ? "translation:{$this->type}:{$this->id}:{$this->locale}" : match ($this->type) {
            'post', 'page' => $this->type . $this->id,
            'content_entry' => 'entry:' . $this->id,
            'kb_entry' => 'kb:' . $this->id,
            default => $this->type . ':' . $this->id,
        };
    }

    public function __toString(): string
    {
        return "{$this->type}:{$this->id}" . ($this->locale !== '' ? ':' . $this->locale : '');
    }
}
