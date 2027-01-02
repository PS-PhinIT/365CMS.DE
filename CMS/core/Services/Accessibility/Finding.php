<?php
/**
 * Ein Fund des Prüfers für Barrierefreiheit (4.5.4).
 *
 * @package CMSv2\Core\Services\Accessibility
 */

declare(strict_types=1);

namespace CMS\Services\Accessibility;

if (!defined('ABSPATH')) {
    exit;
}

final readonly class Finding
{
    /**
     * @param string $fingerprint hängt nicht an der Blockposition: Ein verschobener Block behält ihn
     * @param int|null $blockIndex Nummer des Blocks auf der obersten Ebene ab 0; null bei Inhalten ohne Blöcke
     * @param string $blockId Kennung dieses Blocks, soweit er eine hat
     * @param string $excerpt kurzer Auszug der Stelle als reiner Text
     */
    public function __construct(
        public string $rule,
        public string $locale,
        public string $field,
        public string $fingerprint,
        public ?int $blockIndex,
        public string $blockId,
        public string $excerpt,
    ) {
    }

    public function severity(): string
    {
        return AccessibilityRules::SEVERITIES[$this->rule] ?? AccessibilityRules::HINT;
    }

    /** @return array{rule: string, severity: string, label: string, help: string, locale: string, field: string, fingerprint: string, block_index: ?int, block_id: string, excerpt: string} */
    public function toArray(): array
    {
        return [
            'rule' => $this->rule,
            'severity' => $this->severity(),
            'label' => AccessibilityRules::label($this->rule),
            'help' => AccessibilityRules::help($this->rule),
            'locale' => $this->locale,
            'field' => $this->field,
            'fingerprint' => $this->fingerprint,
            'block_index' => $this->blockIndex,
            'block_id' => $this->blockId,
            'excerpt' => $this->excerpt,
        ];
    }
}
