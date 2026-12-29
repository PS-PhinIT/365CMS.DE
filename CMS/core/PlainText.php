<?php
declare(strict_types=1);

namespace CMS;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Entfernt HTML-Tags aus einzeiligen und mehrzeiligen Klartextfeldern, ohne Text zu verlieren.
 *
 * `strip_tags()` hält jedes „<“ für den Anfang eines Tags und verwirft den Rest: aus „TLS <1.2 deaktivieren“ wurde „TLS“, aus
 * „Danke <3 toller Beitrag“ wurde „Danke“. Ein Tag beginnt in HTML aber nur mit „<“ und direkt folgendem Buchstaben, „/“, „!“
 * oder „?“ und endet mit „>“. Alles andere ist Text und bleibt stehen.
 *
 * Das Ergebnis enthält nie „<“ vor einem Zeichen, mit dem ein Tag beginnen könnte. Die Ausgabe muss trotzdem weiter escapen.
 */
final class PlainText
{
    /** Platzhalter für „<“ als Text; Steuerzeichen, das vorher aus der Eingabe entfernt wird. */
    private const LESS_THAN = "\x02";

    private function __construct()
    {
    }

    public static function stripTags(string $text): string
    {
        if (!str_contains($text, '<')) {
            return $text;
        }

        $text = str_replace(self::LESS_THAN, '', $text);
        // Ein „<“ ohne späteres „>“ schließt kein Tag ab: mit Leerzeichen bleibt es lesbar und kann nie ein Tag werden.
        $lastClose = strrpos($text, '>');
        $tailStart = $lastClose === false ? 0 : $lastClose + 1;
        $tail = (string) preg_replace('#<(?=[a-zA-Z/!?])#', '< ', substr($text, $tailStart));
        $text = substr($text, 0, $tailStart) . $tail;

        $text = (string) preg_replace('#<(?![a-zA-Z/!?])#', self::LESS_THAN, $text);
        $text = strip_tags($text);
        // „<<b>script>“: Nach dem Entfernen von <b> stünde das erste „<“ direkt vor „script>“.
        $text = (string) preg_replace('#' . self::LESS_THAN . '+(?=[a-zA-Z/!?])#', '', $text);

        return str_replace(self::LESS_THAN, '<', $text);
    }
}
