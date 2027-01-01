<?php
/**
 * Eine Aktion an einer GitHub-Verbindung geht nicht (4.5.3). `reason` ist stabil, die Meldung kommt aus `downloads.source.error.<reason>`.
 * Fehler beim Abruf selbst sind eine GithubException; beide nennen in getMessage() den Text für die Verwaltung.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Services\PublicUpload\UploadText;

if (!defined('ABSPATH')) {
    exit;
}

final class SourceException extends \RuntimeException
{
    /** @param array<string, string> $replace `{name}` => Wert, nicht maskiert */
    public function __construct(public readonly string $reason, private readonly array $replace = [], ?\Throwable $previous = null)
    {
        parent::__construct($this->text(), 0, $previous);
    }

    /** @param string|null $locale null = Sprache der Website */
    public function text(?string $locale = null): string
    {
        return UploadText::t('downloads.source.error.' . $this->reason, $locale, $this->replace);
    }
}
