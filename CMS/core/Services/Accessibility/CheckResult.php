<?php
/**
 * Ergebnis einer Prüfung auf Barrieren (4.5.4).
 *
 * @package CMSv2\Core\Services\Accessibility
 */

declare(strict_types=1);

namespace CMS\Services\Accessibility;

if (!defined('ABSPATH')) {
    exit;
}

final readonly class CheckResult
{
    /**
     * @param list<Finding> $findings in der Reihenfolge des Inhalts
     * @param array<string, int> $unchecked Blockart => nicht geprüfte Blöcke; `''` zählt, was über den Grenzen liegt
     * @param bool $truncated Die Prüfung hat eine Grenze erreicht, das Ergebnis ist unvollständig
     * @param int $images ausgegebene Bilder
     */
    public function __construct(
        public array $findings = [],
        public array $unchecked = [],
        public bool $truncated = false,
        public int $images = 0,
    ) {
    }

    public function errors(): int
    {
        return $this->count(AccessibilityRules::ERROR);
    }

    public function hints(): int
    {
        return $this->count(AccessibilityRules::HINT);
    }

    public function uncheckedBlocks(): int
    {
        return array_sum($this->unchecked);
    }

    public function imagesWithoutAlt(): int
    {
        return count(array_filter($this->findings, static fn (Finding $finding): bool => in_array($finding->rule, AccessibilityRules::IMAGE_RULES, true)));
    }

    /** Ergebnis eines weiteren Feldes derselben Fassung anhängen. */
    public function with(self $other): self
    {
        $unchecked = $this->unchecked;
        foreach ($other->unchecked as $type => $count) {
            $unchecked[$type] = ($unchecked[$type] ?? 0) + $count;
        }
        $findings = $this->findings;
        $known = array_fill_keys(array_map(static fn (Finding $finding): string => $finding->fingerprint, $findings), true);
        foreach ($other->findings as $finding) {
            // Mehrere eigene Felder heißen hier gleich: Derselbe Fund im nächsten Feld bekommt einen eigenen Fingerabdruck.
            $fingerprint = $finding->fingerprint;
            for ($number = 2; isset($known[$fingerprint]); $number++) {
                $fingerprint = sha1($finding->fingerprint . "\n" . $number);
            }
            $known[$fingerprint] = true;
            $findings[] = $fingerprint === $finding->fingerprint ? $finding
                : new Finding($finding->rule, $finding->locale, $finding->field, $fingerprint, $finding->blockIndex, $finding->blockId, $finding->excerpt);
        }

        return new self(
            array_slice($findings, 0, AccessibilityChecker::MAX_FINDINGS),
            $unchecked,
            $this->truncated || $other->truncated || count($findings) > AccessibilityChecker::MAX_FINDINGS,
            $this->images + $other->images
        );
    }

    private function count(string $severity): int
    {
        return count(array_filter($this->findings, static fn (Finding $finding): bool => $finding->severity() === $severity));
    }
}
