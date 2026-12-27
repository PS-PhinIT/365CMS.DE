<?php
/**
 * Kontext für die Linkregel beim Ausgeben (4.3.5, S-06): Inhaltstyp, ID und – falls gekennzeichnet – die
 * normalisierte Kennzeichnung aus `SponsoredContentService`.
 *
 * - `fromRow()` nutzt eine bereits geladene Zeile (`SELECT p.*`), ohne Datenbankabfrage.
 * - `forContent()` lädt die Kennzeichnung per ID (Cache pro Anfrage), z. B. wenn ein Plugin
 *   `Router::prepareRenderableContent()` ohne Option `link_context` aufruft.
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkContext
{
    /**
     * @param array<string,mixed>|null $sponsorship normalisiert (`SponsoredContentService::normalizeStored()`)
     */
    public function __construct(
        public readonly string $type,
        public readonly int $id = 0,
        public readonly ?array $sponsorship = null
    ) {
    }

    /** @param array<string,mixed>|object $row */
    public static function fromRow(string $type, array|object $row): self
    {
        $data = is_object($row) ? get_object_vars($row) : $row;

        return new self($type, (int) ($data['id'] ?? 0), SponsoredContentService::getInstance()->fromRow($row, $type));
    }

    public static function forContent(string $type, int $id): self
    {
        return new self($type, $id, SponsoredContentService::getInstance()->forContent($type, $id));
    }

    public function isSponsored(): bool
    {
        return $this->sponsorship !== null;
    }
}
