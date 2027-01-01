<?php
/**
 * Ein Abruf von GitHub oder eine Adresse passt nicht (4.5.3). `reason` ist stabil und steht auch im Bericht; die Meldung kommt aus
 * `downloads.github.error.<reason>`. Der Zugangsschlüssel steht nie darin.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Services\PublicUpload\UploadText;

if (!defined('ABSPATH')) {
    exit;
}

final class GithubException extends \RuntimeException
{
    /** Gründe, die von selbst vergehen: Die Verbindung bleibt an, der nächste Lauf versucht es wieder. */
    private const TEMPORARY = ['limit', 'reserve', 'requests', 'time', 'server', 'network', 'invalid_response', 'unexpected', 'checksum', 'file_missing'];

    /**
     * @param string $reason Name ohne Anfang, zum Beispiel `not_found`
     * @param array<string, string> $replace `{name}` => Wert, nicht maskiert
     * @param int $retryAt Zeitpunkt, ab dem es weitergeht (Unixzeit), 0 = unbekannt
     */
    public function __construct(public readonly string $reason, private readonly array $replace = [], public readonly int $retryAt = 0, public readonly int $status = 0)
    {
        parent::__construct($this->text());
    }

    /** @param string|null $locale null = Sprache der Website */
    public function text(?string $locale = null): string
    {
        $time = $this->retryAt > 0 ? date(date('Y-m-d', $this->retryAt) === date('Y-m-d') ? 'H:i' : 'd.m. H:i', $this->retryAt) : '';

        return UploadText::t('downloads.github.error.' . $this->reason, $locale, $this->replace + ['{time}' => $time, '{status}' => (string) $this->status]);
    }

    public function isTemporary(): bool
    {
        return in_array($this->reason, self::TEMPORARY, true);
    }
}
