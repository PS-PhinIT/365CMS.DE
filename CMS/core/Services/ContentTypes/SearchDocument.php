<?php
/**
 * Ein indexierbares Dokument, wie es ein `SearchDocumentProvider` liefert.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\ContentTypes;

if (!defined('ABSPATH')) {
    exit;
}

final class SearchDocument
{
    /**
     * @param string $content   reiner Text (ohne HTML/Editor.js-JSON)
     * @param string $url       absoluter oder wurzelrelativer Link auf die öffentliche Seite
     * @param string $updatedAt Zeitpunkt `Y-m-d H:i:s` der letzten inhaltlichen Änderung
     * @param string $fullExcerpt ungekürzter Auszug als reiner Text, falls `$excerpt` für die Anzeige gekürzt ist (seit 4.3.6):
     *                            der Suchindex nimmt ihn statt `$excerpt` auf, damit Wörter hinten im Auszug gefunden werden
     * @param string|null $openText seit 4.6.1: der Teil von `$content`, den auch sieht, wer den Inhalt nicht ganz lesen darf. Der Index führt
     *                              `$content` dann getrennt. null = der Inhalt trägt nie eine Zugriffsregel
     * @param bool $excerptFromText seit 4.6.1: `$excerpt` ist aus dem Text gekürzt, kein eigener Auszug
     */
    public function __construct(
        public readonly string $type,
        public readonly int $id,
        public readonly string $locale,
        public readonly string $title,
        public readonly string $content,
        public readonly string $url,
        public readonly string $excerpt = '',
        public readonly string $updatedAt = '',
        public readonly string $fullExcerpt = '',
        public readonly ?string $openText = null,
        public readonly bool $excerptFromText = false,
    ) {
    }
}
