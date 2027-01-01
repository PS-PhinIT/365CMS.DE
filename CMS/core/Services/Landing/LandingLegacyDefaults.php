<?php
declare(strict_types=1);

namespace CMS\Services\Landing;

use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Frühere Vorgaben der Landingpage (4.5.1). Installer und `ensureDefaults()` haben bis 4.5.0 Texte über 365CMS, 18 Karten, einen
 * Projektlink, die Versionsnummer, Farben und Aufbauwerte gespeichert. Hier stehen die Prüfsummen der Texte und die Werte der
 * Gestaltung, damit das Datenbank-Update unveränderte Vorgaben erkennt. Alles andere gilt als Eingabe des Betreibers.
 */
final class LandingLegacyDefaults
{
    /** @var array<string, list<string>> Feld => Prüfsummen {@see self::hash()} */
    private const HEADER = [
        'title' => ['a656c9f4631c9bc0', 'eda8ce791a255e42'],
        'subtitle' => ['fd2ea19bd1efffe5', 'd81a305b87cde04c'],
        'description' => ['e42700c06372ae7e', '11213cc80bb1665c', '7cb857fbf2fc761a'],
    ];
    private const PROJECT_URL = 'bbedf3737726f47f';
    private const FOOTER_CONTENT = ['31f21ec389218dfc', '319ed53cce20077d'];
    /** Jahreszahl durch `{year}` ersetzt */
    private const COPYRIGHT = ['532461b045977838', '04cdae44a8cf9ddd'];
    private const LINK_TEXTS = ['github' => '💻 GitHub Projekt', 'gitlab' => '🦊 GitLab Projekt'];

    /** Bis 4.5.0 immer dieselben Werte; sie gelten auch heute als Standard, entfernt ändert sich am Aussehen nichts. */
    private const PLAIN = [
        'header' => ['logo_position' => 'top', 'header_layout' => 'standard'],
        'colors' => [
            'hero_gradient_start' => '#1e293b', 'hero_gradient_end' => '#0f172a', 'hero_border' => '#3b82f6', 'hero_text' => '#ffffff',
            'features_bg' => '#f8fafc', 'feature_card_bg' => '#ffffff', 'feature_card_hover' => '#3b82f6', 'primary_button' => '#3b82f6',
        ],
        'content' => ['content_type' => 'features', 'posts_count' => '5'],
        'design' => [
            'card_border_radius' => '18', 'button_border_radius' => '12', 'card_icon_layout' => 'top', 'card_border_color' => '#e2e8f0',
            'card_border_width' => '1px', 'card_shadow' => 'md', 'feature_columns' => 'auto', 'hero_padding' => 'md', 'feature_padding' => 'md',
            'footer_bg' => '#0f172a', 'footer_text_color' => '#cbd5e1', 'content_section_bg' => '#ffffff',
        ],
    ];

    /** @var array<string, string> Prüfsumme aus `Titel|Beschreibung` => Symbol */
    private const CARDS = [
        'f1513384b29fcfca' => '🧩', 'b12a6adc1c8bb030' => '🧱', '6926717f147262f9' => '🎨', '4a8d23fff36216f8' => '🖼️',
        '8dc2ab27d04131c2' => '🔌', '6aa9c99b0eeb3690' => '👤', 'e4648c15cb0b998d' => '🔐', 'a7c6566590106e33' => '🌐',
        '564e8402967cf5c8' => '🔎', '655b64ae7917e854' => '✉️', '4a84560684fbd81d' => '📣', '7322f691d905714b' => '⚙️',
        'fc170f48fbd705fe' => '🚀', 'ec2b2bcb56a50f62' => '📊', 'b91e0136117c1e29' => '♻️', '3ed721c6c13c57d2' => '🧾',
        '3b1293d8ce0f05c3' => '🧭', 'dcd7f050176d9647' => '🧠',
    ];
    /** Die zwölf Karten der 1.x-Reihe; überliefert sind nur ihre Titel, deshalb zählt nur der vollständige Satz. */
    private const OLD_CARD_TITLES = '78266bf668b11b42';

    /**
     * Felder eines Abschnitts, die noch eine frühere Vorgabe enthalten.
     *
     * @param array<string, mixed> $data gespeicherte Daten; `colors` sind die Farben aus dem Kopf
     * @return list<string>
     */
    public static function fields(string $type, array $data): array
    {
        $fields = match ($type) {
            'header' => self::headerFields($data),
            'footer' => self::footerFields($data),
            default => [],
        };
        foreach (self::PLAIN[$type] ?? [] as $field => $value) {
            if (strtolower(self::text($data[$field] ?? '')) === $value) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * Felder des Kopfs, die noch eine frühere Vorgabe enthalten.
     *
     * @param array<string, mixed> $data gespeicherte Daten des Abschnitts
     * @return list<string>
     */
    private static function headerFields(array $data): array
    {
        $fields = [];
        foreach (self::HEADER as $field => $hashes) {
            if (self::matches($data[$field] ?? '', $hashes)) {
                $fields[] = $field;
            }
        }
        // Die Versionsnummer stand doppelt: als `version` und als Text der Marke. Eine eigene Marke weicht davon ab.
        $version = self::text($data['version'] ?? '');
        if (preg_match('/^\d+\.\d+\.\d+$/D', $version) === 1 && version_compare($version, Version::CURRENT, '<=')) {
            $fields[] = 'version';
            if (self::text($data['badge_text'] ?? '') === $version) {
                $fields[] = 'badge_text';
            }
        }
        // Die Beschriftung geht nur mit, wenn keine eigene Adresse daran hängt.
        foreach (self::LINK_TEXTS as $service => $defaultText) {
            $url = self::text($data[$service . '_url'] ?? '');
            $legacyUrl = self::isProjectUrl($url);
            if ($legacyUrl) {
                $fields[] = $service . '_url';
            }
            if (($url === '' || $legacyUrl) && self::text($data[$service . '_text'] ?? '') === $defaultText) {
                $fields[] = $service . '_text';
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function footerFields(array $data): array
    {
        $fields = self::matches($data['content'] ?? '', self::FOOTER_CONTENT) ? ['content'] : [];
        if (self::text($data['button_text'] ?? '') === 'Zum Login' && self::text($data['button_url'] ?? '') === '/cms-login') {
            array_push($fields, 'button_text', 'button_url');
        }
        if (self::matches(preg_replace('/^(© )\d{4} /u', '$1{year} ', self::text($data['copyright'] ?? '')) ?? '', self::COPYRIGHT)) {
            $fields[] = 'copyright';
        }

        return $fields;
    }

    /**
     * @param array<int, array<string, mixed>> $cards Nummer => gespeicherte Daten, in der Reihenfolge der Ausgabe
     * @param list<int> $edited Nummern der Karten, die nach dem Anlegen noch einmal gespeichert wurden
     * @return list<int> Nummern der unveränderten Karten
     */
    public static function cards(array $cards, array $edited = []): array
    {
        $titles = implode('|', array_map(static fn (array $card): string => self::text($card['title'] ?? ''), $cards));
        if (count($cards) === 12 && self::hash($titles) === self::OLD_CARD_TITLES) {
            // Ohne überlieferten Text ist nicht zu sehen, was an einer bearbeiteten Karte geändert wurde; sie bleibt.
            return array_values(array_diff(array_keys($cards), $edited));
        }

        return array_keys(array_filter($cards, static function (array $card): bool {
            $icon = self::CARDS[self::hash(self::text($card['title'] ?? '') . '|' . self::text($card['description'] ?? ''))] ?? null;

            // Ohne Symbol: Die Verwaltung bis 4.5.0 verwarf Emojis beim Speichern.
            return $icon !== null && in_array(self::text($card['icon'] ?? ''), ['', $icon], true);
        }));
    }

    private static function isProjectUrl(string $url): bool
    {
        return self::hash(rtrim(preg_replace('~^https?://(www\.)?~', '', strtolower($url)) ?? '', '/')) === self::PROJECT_URL;
    }

    /** @param list<string> $hashes */
    private static function matches(mixed $value, array $hashes): bool
    {
        $text = self::text($value);

        return $text !== '' && in_array(self::hash($text), $hashes, true);
    }

    private static function hash(string $text): string
    {
        return substr(hash('sha256', $text), 0, 16);
    }

    /** Vergleichbare Form: Entitäten aufgelöst, Leerraum vereinheitlicht, ein einzelner Absatz ohne seine Klammer. */
    private static function text(mixed $value): string
    {
        $text = html_entity_decode(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? '');

        return preg_match('~^<p>((?:(?!</?p[ >]).)*)</p>$~u', $text, $match) === 1 ? trim($match[1]) : $text;
    }
}
