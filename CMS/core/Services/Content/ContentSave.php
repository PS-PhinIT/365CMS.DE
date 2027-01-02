<?php
/**
 * Ein geprüfter Speichervorgang eines Beitrags oder einer Seite (4.5.0). Er entsteht beim Prüfen der Eingabe und wandert durch die
 * Phasen Vorbereiten (`prepareSave`), Schreiben (`applySave`) und Bekanntgeben (`announceSave`) des Moduls.
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Services\Content\Access\FieldGuard;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentSave
{
    public const AUTOSAVE = 'autosave';

    /** @var array<string, mixed> Werte der Zeile; ab `prepareSave` mit endgültigen Medienadressen und nach dem Filter */
    public array $payload = [];
    /** Zeile vor dem Speichern; null bei neuen Inhalten */
    public ?object $existing = null;
    /** Adresse nach der Prüfung, auch wenn ein Filter sie danach ändert */
    public string $slug = '';
    /** @var list<int> Kategorien eines Beitrags */
    public array $categoryIds = [];
    public string $temporaryImage = '';
    /** Unvollständiges Formular: gespeicherte SEO-Angaben bleiben */
    public bool $keepSeo = false;
    public bool $canPublish = false;
    /** Aus „Veröffentlichen“ wurde mangels Recht eine Einreichung */
    public bool $submittedForReview = false;

    /** „Privat“ gewünscht, wegen der Freigabestufen als Entwurf gespeichert (4.5.1). */
    public bool $privateHeld = false;
    public string $publishIntent = '';
    public string $workflowComment = '';
    /** Meldung statt „… aktualisiert“ (4.5.0), etwa nach der Freigabe einer Arbeitsfassung */
    public string $savedMessage = '';
    public ?string $treatAsNewPublishedAt = null;
    public ?string $publishedAt = null;
    public ?string $expiresAt = null;
    /** false: Das Schreiben hat an der Zeile eines Beitrags nichts geändert (4.6.1). */
    public bool $rowChanged = true;
    /** Nummer nach dem Schreiben, bei neuen Inhalten erst dann bekannt */
    public int $savedId;
    /**
     * Bekommt die Texte und das Beitragsbild, sobald temporäre Medien verschoben sind (4.5.0): Scheitert das Speichern danach,
     * muss die Arbeitsfassung schon auf die neuen Orte zeigen.
     *
     * @var (\Closure(array{content: string, content_en: string, featured_image: string}): void)|null
     */
    public ?\Closure $mediaMoved = null;
    /**
     * Arbeitsfassung (4.5.0): eigene Felder, wie sie bisher darin stehen. Sie gelten statt der veröffentlichten Werte, wenn eine Eingabe
     * fehlt oder ungültig ist. null beim direkten Speichern.
     *
     * @var array<string, mixed>|null
     */
    public ?array $draftCustomFields = null;
    /** Feldschutz der Bereichsregeln (4.6.1); null ohne Regeln für die Rolle und bei Arbeitsfassungen, die ihn schon beim Ablegen anwenden */
    public ?FieldGuard $guard = null;
    /** @var array<string, mixed> Angaben für das Protokoll, falls das Speichern scheitert */
    public array $logContext = [];

    /** @param array<string, mixed> $post Eingabe, wie sie auch die Hooks bekommen */
    public function __construct(
        public readonly string $type,
        public readonly int $id,
        public readonly array $post,
        public readonly int $userId,
        public readonly string $revisionType = 'manual',
    ) {
        $this->savedId = $id;
    }

    public function isNew(): bool
    {
        return $this->id <= 0;
    }

    public function isAutosave(): bool
    {
        return $this->revisionType === self::AUTOSAVE;
    }

    public function currentStatus(): string
    {
        return (string) ($this->existing->status ?? '');
    }
}
