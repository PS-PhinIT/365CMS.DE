<?php
declare(strict_types=1);

namespace CMS\Services\AI;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Verständliche Ursache eines gescheiterten KI-Aufrufs für den Adminbereich (4.4.4).
 *
 * Meldungen des Anbieters bleiben im Log; angezeigt werden nur eigene Texte zum HTTP-Status und zum Kontingent.
 */
final class AiErrorText
{
    public static function describe(\Throwable $error): string
    {
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof AiQuotaExceededException) {
                return $current->getMessage();
            }
            $message = strtolower($current->getMessage());
            if (preg_match('/http-status (\d{3})\b/', $message, $match) === 1) {
                return self::forStatus((int) $match[1]);
            }
            if (str_contains($message, 'timeout') || str_contains($message, 'timed out') || str_contains($message, 'curl error 28')) {
                return 'Der Anbieter hat nicht rechtzeitig geantwortet. Bitte später noch einmal versuchen.';
            }
        }

        return 'Bitte Einstellungen und Logs prüfen.';
    }

    private static function forStatus(int $status): string
    {
        return match (true) {
            $status === 401, $status === 403 => 'Der Anbieter lehnt den API-Schlüssel ab (HTTP ' . $status . '). Bitte den Schlüssel unter „Provider“ prüfen.',
            $status === 402, $status === 429 => 'Der Anbieter nimmt gerade keine Anfragen an (HTTP ' . $status . '): Limit erreicht oder Guthaben verbraucht.',
            $status === 404 => 'Der Anbieter kennt das Modell oder die Adresse nicht (HTTP 404). Bitte Modell und Endpoint prüfen.',
            $status >= 500 => 'Der Anbieter meldet eine Störung (HTTP ' . $status . '). Bitte später noch einmal versuchen.',
            default => 'Der Anbieter hat die Anfrage abgelehnt (HTTP ' . $status . '). Einzelheiten stehen im Log.',
        };
    }
}
