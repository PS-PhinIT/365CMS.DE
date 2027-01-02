<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Antwort von ContentRights: erlaubt oder nicht, mit genau einem Grund (4.6.1).
 *
 * `params` enthält Kennungen, keine fertigen Texte; text() macht daraus einen Satz. Wer den Inhalt nicht ansehen darf, bekommt weder
 * Satz noch Kennung zu sehen, sondern „nicht gefunden“.
 */
final readonly class RightsDecision
{
    /** Der Rolle fehlt das Recht am Typ. */
    public const CAPABILITY = 'capability';
    /** Der Rolle fehlt `content.editors`; diese Kennung vergibt der Zugang zur Verwaltung. */
    public const EDITOR_CLOSED = 'editor_closed';
    public const AREA = 'area';
    public const NO_CATEGORY = 'no_category';
    public const OWN_ONLY = 'own_only';
    public const ACTION = 'action';
    public const LOCALE = 'locale';
    public const FIELD = 'field';
    /** Die Feldgruppe eigener Felder gehört nicht zur Rolle; diese Kennung vergibt der Feldschutz. */
    public const FIELD_GROUP = 'field_group';
    /** Zielkategorie eines neuen oder verschobenen Inhalts */
    public const TARGET = 'target';
    /** Die Rolle darf, aber eine spätere Prüfung hält auf (Freigabe, Sperre, Papierkorb). */
    public const LATER = 'later';
    /** Regeln nicht lesbar: im Zweifel gesperrt. */
    public const UNAVAILABLE = 'unavailable';

    /** @param array<string, mixed> $params siehe text() */
    private function __construct(public bool $allowed, public string $reason, public ?int $ruleId, public array $params)
    {
    }

    public static function allow(?int $ruleId = null): self
    {
        return new self(true, '', $ruleId, []);
    }

    /** @param array<string, mixed> $params */
    public static function deny(string $reason, ?int $ruleId = null, array $params = []): self
    {
        return new self(false, $reason, $ruleId, $params);
    }

    /** Grund als Satz in der Sprache der Oberfläche, leer bei „erlaubt“. */
    public function text(): string
    {
        return $this->allowed ? '' : RightsText::reason($this);
    }
}
