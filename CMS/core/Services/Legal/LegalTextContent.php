<?php
/**
 * Inhalt der Rechtstexte (Impressum, Datenschutzerklärung, AGB, Widerruf, Barrierefreiheitserklärung) als EditorJS-JSON.
 *
 * Audit 4.2.0 (AP-17.5, Nachtrag 13.12.2026): Die Rechtstexte unter `/admin/legal-sites` werden mit EditorJS bearbeitet und
 * als EditorJS-JSON gespeichert, wie Seiteninhalte. Bestandsinhalte (HTML aus der früheren Textarea oder aus dem Generator)
 * überführt der vorhandene `EditorJsContentNormalizer` in Blöcke; gerendert wird über den `EditorJsRenderer`. Seit 4.2.22 sind
 * für Rechtstexte dieselben Blöcke erlaubt wie für Seiten (auch Abstand, Spalten, Bild, Button, Akkordeon, Bild + Text) und
 * werden mit demselben `EditorJsSanitizer` bereinigt, denn der Text landet unverändert in der zugeordneten Seite. Verworfen
 * und gemeldet werden nur Blocktypen, die auch eine Seite nicht speichert. Der frühere Absatz „Technische Vorlage – bitte prüfen …“ und die Zeile „DACH-Profil: …“ (Herkunft der Vorlage)
 * werden bei jedem Speichern und bei der einmaligen Bereinigung entfernt.
 *
 * @package CMSv2\Core\Services\Legal
 */

declare(strict_types=1);

namespace CMS\Services\Legal;

use CMS\Json;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJs\EditorJsBlockIdentity;
use CMS\Services\EditorJs\EditorJsSanitizer;

if (!defined('ABSPATH')) {
    exit;
}

final class LegalTextContent
{
    /** Obergrenze für den gespeicherten bzw. eingehenden Inhalt eines Bereichs (Zeichen, JSON oder Bestands-HTML). */
    public const MAX_LENGTH = 200000;

    /** Erlaubte Blocktypen für Rechtstexte: dieselben wie für Seiten (seit 4.2.22). */
    public const ALLOWED_BLOCKS = EditorJsSanitizer::ALLOWED_TYPES;

    /** Klartext-Anfänge der früheren Herkunfts- und Prüfhinweise. */
    private const LEGACY_NOTICE_PATTERNS = [
        '/^Technische\s+Vorlage\s*[–—-]\s*bitte\s+prüfen\s*:/iu',
        '/^DACH-Profil\s*:/iu',
    ];

    private function __construct()
    {
    }

    /**
     * Eingabe (EditorJS-JSON oder Bestands-HTML) in bereinigtes EditorJS-JSON überführen.
     *
     * @return array{json: string, removed_types: list<string>, notice_removed: bool, too_long: bool}
     */
    public static function fromInput(string $raw): array
    {
        $raw = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $raw);
        if (self::length($raw) > self::MAX_LENGTH) {
            return ['json' => self::emptyJson(), 'removed_types' => [], 'notice_removed' => false, 'too_long' => true];
        }

        $blocks = EditorJsContentNormalizer::normalize($raw)['blocks'] ?? [];
        $kept = [];
        $removedTypes = [];
        $noticeRemoved = false;
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = (string) ($block['type'] ?? '');
            if (!EditorJsSanitizer::isAllowedType($type)) {
                $removedTypes[$type] = true;
                continue;
            }
            if (self::isLegacyNoticeBlock($block)) {
                $noticeRemoved = true;
                continue;
            }
            $kept[] = $block;
        }

        $json = $kept === []
            ? self::emptyJson()
            : EditorJsBlockIdentity::stripJson((new EditorJsSanitizer())->sanitize((string) json_encode(['blocks' => $kept], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        if (self::length($json) > self::MAX_LENGTH) {
            return ['json' => self::emptyJson(), 'removed_types' => [], 'notice_removed' => $noticeRemoved, 'too_long' => true];
        }

        return [
            'json' => $json,
            'removed_types' => array_values(array_map('strval', array_keys($removedTypes))),
            'notice_removed' => $noticeRemoved,
            'too_long' => false,
        ];
    }

    /** Bereinigtes EditorJS-JSON aus HTML des Generators. */
    public static function fromHtml(string $html): string
    {
        return self::fromInput($html)['json'];
    }

    public static function emptyJson(): string
    {
        return '{"blocks":[]}';
    }

    public static function isEmpty(string $content): bool
    {
        $content = trim($content);
        if ($content === '') {
            return true;
        }

        return (EditorJsContentNormalizer::normalize($content)['blocks'] ?? []) === [];
    }

    /**
     * Entfernt die früheren Herkunfts- und Prüfhinweise aus einem gespeicherten Inhalt und behält dessen Format
     * (EditorJS-JSON bleibt JSON, HTML bleibt HTML). Alles andere bleibt unverändert.
     *
     * @return array{content: string, changed: bool}
     */
    public static function stripLegacyNotice(string $content): array
    {
        if (!self::containsLegacyMarker($content)) {
            return ['content' => $content, 'changed' => false];
        }

        $decoded = Json::decodeArray(trim($content), []);
        if (isset($decoded['blocks']) && is_array($decoded['blocks'])) {
            $blocks = [];
            $changed = false;
            foreach ($decoded['blocks'] as $block) {
                if (is_array($block) && self::isLegacyNoticeBlock($block)) {
                    $changed = true;
                    continue;
                }
                $blocks[] = $block;
            }
            if (!$changed) {
                return ['content' => $content, 'changed' => false];
            }
            $decoded['blocks'] = $blocks;

            return ['content' => (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'changed' => true];
        }

        $changed = false;
        $html = preg_replace_callback('~<p\b[^>]*>(.*?)</p>~isu', static function (array $match) use (&$changed): string {
            if (self::isLegacyNoticeText($match[1])) {
                $changed = true;

                return '';
            }

            return $match[0];
        }, $content);

        return is_string($html) && $changed ? ['content' => $html, 'changed' => true] : ['content' => $content, 'changed' => false];
    }

    /** Schneller Vorfilter: enthält der Inhalt überhaupt einen der früheren Hinweise? */
    public static function containsLegacyMarker(string $content): bool
    {
        return preg_match('/Technische\s+Vorlage|DACH-Profil/u', $content) === 1;
    }

    /** Klartext (oder Inline-HTML) eines Absatzes ist einer der früheren Herkunfts- oder Prüfhinweise. */
    public static function isLegacyNoticeText(string $html): bool
    {
        $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        foreach (self::LEGACY_NOTICE_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $block */
    private static function isLegacyNoticeBlock(array $block): bool
    {
        if ((string) ($block['type'] ?? '') !== 'paragraph') {
            return false;
        }

        $data = is_array($block['data'] ?? null) ? $block['data'] : [];

        return self::isLegacyNoticeText((string) ($data['text'] ?? ''));
    }

    private static function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }
}
