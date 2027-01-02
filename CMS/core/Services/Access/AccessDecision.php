<?php
declare(strict_types=1);

namespace CMS\Services\Access;

if (!defined('ABSPATH')) {
    exit;
}

/** Urteil von {@see ContentAccess::decide()} (4.6.1). */
final readonly class AccessDecision
{
    /** Ganzer Inhalt. */
    public const FULL = 'full';
    /** Titel, Auszug, Bild, Datum, Autor und Kategorie; Status 200. */
    public const TEASER = 'teaser';
    /** Verborgener Inhalt, Gast: zur Anmeldung, ohne Titel. */
    public const LOGIN = 'login';
    /** Verborgener Inhalt, angemeldet ohne Recht: 403 ohne Titel. */
    public const DENIED = 'denied';

    /** Von offen nach streng. */
    public const STATES = [self::FULL, self::TEASER, self::LOGIN, self::DENIED];

    public const NO_RULES = 'no_rules';
    public const ADMIN = 'admin';
    public const AUTHOR = 'author';
    /** Darf den Inhalt in der Verwaltung ansehen. */
    public const EDITOR = 'editor';
    /** Am Inhalt wirkt keine Regel. */
    public const NO_RULE = 'no_rule';
    /** Eine Bedingung der Regel ist erfüllt. */
    public const CONDITION = 'condition';
    /** Keine Bedingung ist erfüllt. */
    public const UNMET = 'unmet';
    /** Eine Bedingung ist erfüllt, der Inhalt ist für die Person aber noch nicht frei; `opensAt` nennt das Datum (4.6.2). */
    public const SCHEDULED = 'scheduled';
    /** Eine Bedingung ist erfüllt, die Zeit dafür ist abgelaufen (4.6.2). */
    public const EXPIRED = 'expired';
    /** Die Regel fehlt, hat keine Bedingung oder eine unbekannte. */
    public const INVALID_RULE = 'invalid_rule';
    /** Regeln, Kategorien oder der Inhalt lassen sich nicht lesen. */
    public const UNAVAILABLE = 'unavailable';
    /** Vorschau-Link oder Vorschau der Redaktion, {@see ContentAccess::asPreview()}. */
    public const PREVIEW = 'preview';
    /** Der Filter `cms_content_access_decision` hat verschärft. */
    public const FILTER = 'filter';

    /**
     * @param string $state einer von STATES
     * @param int|null $ruleId wirksame Regel; null = keine oder unbekannt
     * @param string $opensAt ab 4.6.2, nur bei SCHEDULED: frühestes Datum (`Y-m-d`), an dem der Inhalt aufgeht; '' = unbekannt
     * @param string $closesAt ab 4.6.2: erster Tag (`Y-m-d`), an dem der offene Inhalt zu ist oder der abgelaufene zu war; '' = kein Ende
     */
    public function __construct(
        public string $state,
        public string $reason = '',
        public ?int $ruleId = null,
        public string $opensAt = '',
        public string $closesAt = '',
    ) {
    }

    /** Ganzer Text? */
    public function isFull(): bool
    {
        return $this->state === self::FULL;
    }

    /** Darf nicht einmal der Titel erscheinen? */
    public function isHidden(): bool
    {
        return $this->state !== self::FULL && $this->state !== self::TEASER;
    }

    /** Ein neues Urteil mit anderem Zustand, für den Filter. */
    public function withState(string $state, string $reason = self::FILTER): self
    {
        return new self($state, $reason, $this->ruleId, $this->opensAt, $this->closesAt);
    }

    /** @internal Unbekannte Zustände gelten als strengster. */
    public function severity(): int
    {
        return (int) (array_search($this->state, self::STATES, true) ?: ($this->state === self::FULL ? 0 : count(self::STATES)));
    }
}
