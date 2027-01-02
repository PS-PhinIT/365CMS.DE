<?php
declare(strict_types=1);

namespace CMS\Services\Access;

if (!defined('ABSPATH')) {
    exit;
}

/** Eine Zugriffsregel (4.6.1, `access_rules`). Die Bedingungen sind mit ODER verbunden. */
final readonly class AccessRule
{
    public const LOGGED_IN = 'logged_in';
    public const ROLE = 'role';
    public const GROUP = 'group';
    public const PLAN = 'plan';
    public const KINDS = [self::LOGGED_IN, self::ROLE, self::GROUP, self::PLAN];

    /** Als Wert von PLAN: irgendein Paket. */
    public const ANY_PLAN = '*';

    /**
     * @param list<array{kind: string, value: string}> $conditions
     * @param bool $indexTeaser Teaser in Suchmaschinen; aus = `noindex`, nicht in Sitemap und Meldediensten
     * @param bool $valid Ohne Bedingung oder mit einer unbekannten sperrt die Regel
     */
    public function __construct(
        public int $id,
        public string $name,
        public array $conditions,
        public string $noticeDe = '',
        public string $noticeEn = '',
        public string $buttonUrl = '',
        public bool $indexTeaser = true,
        public int $version = 1,
        public string $updatedAt = '',
        public bool $valid = true,
    ) {
    }

    /** @param list<array{kind: string, value: string}> $conditions */
    public static function fromRow(object $row, array $conditions): self
    {
        $settings = json_decode((string) $row->settings_json, true);
        $valid = $conditions !== [];
        foreach ($conditions as $condition) {
            $valid = $valid && self::isCondition($condition['kind'], $condition['value']);
        }

        return new self(
            (int) $row->id,
            (string) $row->name,
            $conditions,
            (string) $row->notice_de,
            (string) $row->notice_en,
            (string) $row->button_url,
            !is_array($settings) || ($settings['index_teaser'] ?? true) !== false,
            (int) $row->version,
            (string) $row->updated_at,
            $valid,
        );
    }

    /** Passt der Wert zur Art? Ob Rolle, Gruppe oder Paket noch da sind, prüft das Speichern. */
    public static function isCondition(string $kind, string $value): bool
    {
        return match ($kind) {
            self::LOGGED_IN => $value === '',
            self::ROLE => $value !== '',
            self::GROUP => self::isNumber($value),
            self::PLAN => $value === self::ANY_PLAN || self::isNumber($value),
            default => false,
        };
    }

    /**
     * Ist eine Bedingung erfüllt? Gäste erfüllen keine.
     *
     * @param \Closure(): list<int> $plans erst gerufen, wenn eine Bedingung danach fragt
     * @param \Closure(): list<int> $groups
     */
    public function isMetBy(int $userId, string $role, \Closure $plans, \Closure $groups): bool
    {
        if (!$this->valid || $userId <= 0) {
            return false;
        }
        // Ohne Abfrage zuerst.
        foreach ($this->conditions as $condition) {
            if ($condition['kind'] === self::LOGGED_IN || ($condition['kind'] === self::ROLE && $role !== '' && strcasecmp($condition['value'], $role) === 0)) {
                return true;
            }
        }
        foreach ($this->conditions as $condition) {
            if (($condition['kind'] === self::GROUP && in_array((int) $condition['value'], $groups(), true))
                || ($condition['kind'] === self::PLAN && ($condition['value'] === self::ANY_PLAN ? $plans() !== [] : in_array((int) $condition['value'], $plans(), true)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Seit wann erfüllt die Person die Regel? Für Inhalte mit Zeitangabe (4.6.2).
     *
     * @param \Closure(): ?MembershipTerm $account Registrierung des Kontos, für „angemeldet“
     * @param \Closure(): list<MembershipTerm> $memberships alle Mitgliedschaften des Kontos
     * @return true|list<MembershipTerm> true: über eine Rolle, die hat kein Datum und zählt sofort. Sonst jede Mitgliedschaft, die eine
     *     Bedingung erfüllt; leer = keine
     */
    public function metSince(int $userId, string $role, \Closure $account, \Closure $memberships): true|array
    {
        if (!$this->valid || $userId <= 0) {
            return [];
        }
        if (array_any($this->conditions, static fn (array $condition): bool => $condition['kind'] === self::ROLE && $role !== '' && strcasecmp($condition['value'], $role) === 0)) {
            return true;
        }
        $terms = [];
        foreach ($this->conditions as $condition) {
            if ($condition['kind'] === self::LOGGED_IN) {
                // Ohne lesbares Konto bleibt der Beginn unbekannt.
                $terms[] = $account() ?? new MembershipTerm(MembershipTerm::ACCOUNT, $userId, null, null);
            } elseif ($condition['kind'] === self::GROUP || $condition['kind'] === self::PLAN) {
                $kind = $condition['kind'] === self::GROUP ? MembershipTerm::GROUP : MembershipTerm::PLAN;
                foreach ($memberships() as $term) {
                    if ($term->kind === $kind && $term->id > 0 && $term->grantsAccess() && ($condition['value'] === self::ANY_PLAN || $term->id === (int) $condition['value'])) {
                        $terms[] = $term;
                    }
                }
            }
        }

        return $terms;
    }

    /** Hat die Regel eine Bedingung mit Beginn? Nur dann wirkt eine Zeitangabe; Rollen lesen sofort (4.6.2). */
    public function hasBegin(): bool
    {
        return array_any($this->conditions, static fn (array $condition): bool => $condition['kind'] !== self::ROLE);
    }

    /** Hinweis an der Stelle des Textes; Englisch fällt auf Deutsch zurück, weitere Sprachen auf Englisch. */
    public function notice(string $locale): string
    {
        return $locale !== 'de' && trim($this->noticeEn) !== '' ? $this->noticeEn : $this->noticeDe;
    }

    private static function isNumber(string $value): bool
    {
        return preg_match('/^[1-9]\d{0,9}$/D', $value) === 1;
    }
}
