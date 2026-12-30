<?php
/**
 * Eine gespeicherte Arbeitsfassung (4.5.0). `fields` sind die Werte der Fassung, `base` der veröffentlichte Stand, von dem sie ausgeht.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

if (!defined('ABSPATH')) {
    exit;
}

final readonly class ContentDraft
{
    public const FORMAT = 1;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending';
    /** Schon in die Zeile geschrieben, Folgeaktionen stehen aus. Bleibt nur nach einem Abbruch stehen. */
    public const STATUS_PUBLISHING = 'publishing';
    /** Diese Folgeaktionen laufen gerade ein zweites Mal. Bricht auch das ab, gibt es keinen dritten Versuch. */
    public const STATUS_RESUMING = 'resuming';

    /** Veröffentlicht, nur noch nicht aufgeräumt: keine Arbeit, die jemand weiterführen kann. */
    public const FINISHED = [self::STATUS_PUBLISHING, self::STATUS_RESUMING];

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $base
     * @param string $version Fingerabdruck der Felder („de.en.shared“); ihn nennt der Editor beim Speichern und Veröffentlichen
     * @param string $storedVersion Marke in der Datenbank, Bedingung für jedes Schreiben
     * @param list<int> $editors alle Konten, die diese Fassung gespeichert haben
     * @param bool $readable false bei beschädigtem JSON oder dem Format eines neueren CMS: nur Verwerfen ist möglich
     */
    public function __construct(
        public int $id,
        public DraftKey $key,
        public array $fields,
        public array $base,
        public string $version,
        public string $storedVersion,
        public string $status,
        public string $source,
        public array $editors,
        public int $createdBy,
        public int $updatedBy,
        public int $submittedBy,
        public string $createdAt,
        public string $updatedAt,
        public string $submittedAt,
        public bool $readable = true,
    ) {
    }

    public function isFinished(): bool
    {
        return in_array($this->status, self::FINISHED, true);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $base
     */
    public function withContent(array $fields, array $base, string $version): self
    {
        return new self($this->id, $this->key, $fields, $base, $version, $this->storedVersion, $this->status, $this->source, $this->editors, $this->createdBy, $this->updatedBy, $this->submittedBy, $this->createdAt, $this->updatedAt, $this->submittedAt, $this->readable);
    }
}
