<?php
/**
 * Gerüst der Newsletter-Mails in den fünf Layouts (`NewsletterLayouts`).
 *
 * - Aufbau aus Tabellen mit festen Stilangaben je Element: hält in Outlook (Word-Darstellung), Gmail und Apple Mail. Der `<style>`-Block
 *   ergänzt nur schmale Bildschirme und dunkle Postfächer.
 * - `inline()` gibt dem bereinigten Inhalt einer Ausgabe seine Gestaltung (Überschriften, Absätze, Listen, Tabellen, Bilder, Links),
 *   macht Pfade der Website absolut und nimmt Bildern über der Mailbreite die Übergröße.
 * - Bausteine für Inhalte: `nl-button` (Link als Knopf), `nl-meta` (Datum, Kategorie), `nl-post` (ein Beitrag einer Liste),
 *   `nl-lead` (Einleitung). Auf den öffentlichen Seiten gestaltet sie `newsletter-public.css`.
 * - Gmail kürzt Mails ab 102 KB (`GMAIL_LIMIT`); Klassennamen ohne `nl-` und Angaben nur für Browser fallen deshalb weg.
 *
 * @package CMS\Services\Newsletter
 */

declare(strict_types=1);

namespace CMS\Services\Newsletter;

if (!defined('ABSPATH')) {
    exit;
}

final class NewsletterMailLayout
{
    /** Ab dieser Größe (Bytes) zeigt Gmail nur den Anfang und verbirgt damit den Abmeldelink. */
    public const GMAIL_LIMIT = 102400;

    private const SANS = "'Segoe UI',-apple-system,BlinkMacSystemFont,Roboto,Helvetica,Arial,sans-serif";
    private const SERIF = "Georgia,'Times New Roman',serif";
    private const GROTESK = 'Arial,Helvetica,sans-serif';

    /**
     * Maße und Schriften je Grundgerüst: Breite, Innenabstand, Text (Größe, Zeilenhöhe, Absatzabstand) und Überschriften (Größe, Stärke).
     *
     * @var array<string, array<string, mixed>>
     */
    private const SPECS = [
        'klar' => ['width' => 600, 'pad' => 24, 'font' => self::SANS, 'heading_font' => self::SANS, 'text' => [17, 1.65, 18], 'h1' => [30, 600, 1.22], 'h2' => [22, 600, 34], 'h3' => [18, 600, 28]],
        'magazin' => ['width' => 640, 'pad' => 36, 'font' => self::SANS, 'heading_font' => self::SERIF, 'text' => [16, 1.6, 16], 'h1' => [38, 700, 1.14], 'h2' => [27, 700, 36], 'h3' => [21, 700, 28]],
        'kompakt' => ['width' => 600, 'pad' => 20, 'font' => self::SANS, 'heading_font' => self::SANS, 'text' => [14, 1.5, 10], 'h1' => [19, 700, 1.3], 'h2' => [16, 700, 20], 'h3' => [14, 700, 14]],
        'brief' => ['width' => 560, 'pad' => 48, 'font' => self::SERIF, 'heading_font' => self::SERIF, 'text' => [17, 1.7, 20], 'h1' => [20, 700, 1.4], 'h2' => [19, 700, 32], 'h3' => [17, 700, 24]],
        'kontrast' => ['width' => 600, 'pad' => 32, 'font' => self::GROTESK, 'heading_font' => self::GROTESK, 'text' => [16, 1.6, 16], 'h1' => [40, 800, 1.06], 'h2' => [26, 800, 36], 'h3' => [19, 800, 26]],
    ];

    /** @var array<string, string> zuletzt gestaltete Inhalte (je Versandlauf nur einmal) */
    private static array $inlined = [];

    /**
     * Ganze Mail. `body` ist fertiges HTML, alles andere Text.
     *
     * @param array{body: string, title?: string, preheader?: string, locale: string, unsubscribe?: string, web?: string, footer?: string, date?: string} $parts
     * @param array{key: string, structure: string, accent: string, mail: array<string, string|int>} $design
     */
    public static function render(array $parts, array $design): string
    {
        $parts += ['title' => '', 'preheader' => '', 'unsubscribe' => '', 'web' => '', 'footer' => '', 'date' => ''];
        $s = self::spec($design);
        $c = $s['colors'];
        $structure = $design['structure'];
        $title = self::startsWithTitle($parts['body'], $parts['title']) ? '' : self::e($parts['title']);
        $page = $structure === 'klar' ? $c['surface'] : ($structure === 'brief' ? $c['tint'] : $c['ground']);
        $width = (int) $s['width'];
        $border = $structure === 'kompakt' ? 'border:1px solid ' . $c['rule'] . ';' : '';

        $rows = match ($structure) {
            'magazin' => self::magazin($parts, $s, $title),
            'kompakt' => self::kompakt($parts, $s, $title),
            'brief' => self::brief($parts, $s, $title),
            'kontrast' => self::kontrast($parts, $s, $title),
            default => self::klar($parts, $s, $title),
        };

        return '<!doctype html><html lang="' . self::e($parts['locale']) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark"><meta name="x-apple-disable-message-reformatting">'
            . '<title>' . self::e($parts['title'] !== '' ? $parts['title'] : self::siteName()) . '</title>' . self::styles($s, mb_strlen($parts['title']) > 80) . '</head>'
            . '<body class="nl-page" style="margin:0;padding:0;background:' . $page . ';color:' . $c['ink'] . ';font-family:' . $s['font'] . '">'
            . ($parts['preheader'] !== '' ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all">' . self::e($parts['preheader']) . '</div>' : '')
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="nl-page" bgcolor="' . $page . '" style="background:' . $page . '"><tr><td align="center" class="nl-outer" style="padding:'
            . ($structure === 'klar' ? '16px 0 32px' : '32px 12px') . '">'
            . '<!--[if mso]><table role="presentation" width="' . $width . '" align="center" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="nl-sheet" bgcolor="' . $c['surface'] . '" style="max-width:' . $width . 'px;background:' . $c['surface'] . ';' . $border . '">'
            . $rows . '</table><!--[if mso]></td></tr></table><![endif]-->'
            . '</td></tr></table></body></html>';
    }

    /**
     * Inhalt einer Ausgabe mit festen Stilangaben. Platzhalter wie `{{first_name}}` bleiben stehen.
     *
     * @param array{key: string, structure: string, accent: string, mail: array<string, string|int>} $design
     */
    public static function inline(string $html, array $design): string
    {
        if (trim($html) === '' || !class_exists(\Dom\HTMLDocument::class)) {
            return $html;
        }
        $key = hash('xxh128', $html . '|' . serialize($design));
        if (isset(self::$inlined[$key])) {
            return self::$inlined[$key];
        }
        $s = self::spec($design);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR, 'UTF-8');
        $tags = self::tagStyles($s);
        $classes = self::classStyles($s);
        foreach ($document->querySelectorAll('body *') as $element) {
            $tag = strtolower($element->tagName);
            $own = [];
            $style = $tags[$tag] ?? '';
            foreach (preg_split('/\s+/', (string) $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
                if (str_starts_with($class, 'nl-')) {
                    $own[] = $class;
                    $style .= $classes[$class] ?? '';
                }
            }
            // Beitragslisten: Der verlinkte Titel sieht wie eine Überschrift aus, die Zeile mit Datum und Kategorie wie eine Randnotiz.
            $auto = match (true) {
                $tag === 'a' && preg_match('/^h[1-6]$/i', (string) $element->parentElement?->tagName) === 1 => 'nl-title',
                $tag === 'em' && strtolower((string) $element->nextElementSibling?->tagName) === 'br' && $element->previousSibling === null => 'nl-meta',
                default => '',
            };
            if ($auto !== '' && !in_array($auto, $own, true)) {
                $own[] = $auto;
                $style .= $classes[$auto];
            }
            $own !== [] ? $element->setAttribute('class', implode(' ', $own)) : $element->removeAttribute('class');
            if ($style !== '') {
                $element->setAttribute('style', $style);
            }
            if ($tag === 'a' && $element->hasAttribute('href')) {
                $element->setAttribute('href', self::absolute((string) $element->getAttribute('href')));
                $element->removeAttribute('target');
                $element->removeAttribute('rel');
            } elseif ($tag === 'img') {
                self::image($element, (int) $s['width'] - 2 * (int) $s['pad']);
            } elseif ($tag === 'table') {
                foreach (['cellpadding' => '0', 'cellspacing' => '0', 'border' => '0', 'width' => '100%'] as $name => $value) {
                    $element->setAttribute($name, $value);
                }
            }
        }
        // Der erste Baustein schließt oben bündig ab.
        $first = $document->body?->firstElementChild;
        if ($first !== null && preg_match('/^h[1-6]$/i', $first->tagName) === 1) {
            $first->setAttribute('style', $first->getAttribute('style') . 'margin-top:0;');
        }
        $result = (string) $document->body?->innerHTML;
        if (!str_contains($result, '<pre')) {
            $result = (string) preg_replace('/\s*\n\s*/', "\n", $result);
        }
        if (count(self::$inlined) > 20) {
            self::$inlined = [];
        }

        return self::$inlined[$key] = trim($result);
    }

    /** Knopf, der auch in Outlook Fläche und Abstand behält. @param array{key: string, structure: string, accent: string, mail: array<string, string|int>} $design */
    public static function button(string $url, string $label, array $design): string
    {
        $s = self::spec($design);
        $c = $s['colors'];
        $radius = match ($design['structure']) {
            'klar' => 6, 'kompakt' => 4, default => 0
        };
        $pad = $design['structure'] === 'kompakt' ? '9px 16px' : '14px 24px';

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 24px"><tr><td class="nl-fill" bgcolor="' . $c['fill'] . '" style="background:' . $c['fill'] . ';border:1px solid ' . $c['edge'] . ';border-radius:' . $radius . 'px;padding:' . $pad . '">'
            . '<a class="nl-on-fill" href="' . self::e($url) . '" style="color:' . $c['on_fill'] . ';font-weight:700;text-decoration:none;display:inline-block">' . self::e($label) . '</a></td></tr></table>';
    }

    // ── Aufbau je Layout ────────────────────────────────────────────────────

    /** Ruhig: kein Kasten, Name und Datum in einer Zeile, viel Luft. */
    private static function klar(array $parts, array $s, string $title): string
    {
        $c = $s['colors'];

        return self::row('32px 24px 0', self::pair(self::brand($s, 15, 600), self::muted($parts['date'], $s, 14)))
            . ($title !== '' ? self::row('44px 24px 0', self::h1($title, $s)) : '')
            . self::row(($title !== '' ? '20' : '40') . 'px 24px 24px', $parts['body'], self::text($s), 'nl-body nl-ink')
            . self::row('24px 24px 40px', '<div class="nl-line" style="border-top:1px solid ' . $c['rule'] . ';font-size:1px;line-height:24px">&nbsp;</div>' . self::footer($parts, $s, $c['muted'], $c['muted']));
    }

    /** Zeitschrift: Titelkopf zwischen zwei Linien, große Serifen. */
    private static function magazin(array $parts, array $s, string $title): string
    {
        $c = $s['colors'];
        $name = NewsletterSettings::localized('archive_title', $parts['locale']) ?: 'Newsletter';

        return self::row('28px 36px 18px', self::brand($s, 34, 700, 'center'), 'text-align:center;border-top:5px solid ' . $c['ink'], 'nl-edge')
            . '<tr><td class="nl-pad" style="padding:0 36px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="nl-edge" style="border-top:1px solid ' . $c['ink'] . ';border-bottom:1px solid ' . $c['ink'] . ';padding:9px 0">'
            . self::pair('<span class="nl-muted" style="font-size:13px;color:' . $c['muted'] . '">' . self::e($name) . '</span>', self::muted($parts['date'], $s, 13)) . '</td></tr></table></td></tr>'
            . ($title !== '' ? self::row('36px 36px 0', self::h1($title, $s)) : '')
            . self::row(($title !== '' ? '20' : '32') . 'px 36px 28px', $parts['body'], self::text($s), 'nl-body nl-ink')
            . self::row('22px 36px 28px', self::footer($parts, $s, $c['muted'], $c['muted']), 'border-top:3px double ' . $c['ink'], 'nl-edge');
    }

    /** Dicht: kleine Schrift, kurze Abstände, feine Linien. */
    private static function kompakt(array $parts, array $s, string $title): string
    {
        $c = $s['colors'];

        return self::row('12px 20px', self::pair(self::brand($s, 14, 700), self::muted($parts['date'], $s, 13)), 'border-bottom:1px solid ' . $c['rule'], 'nl-line')
            . ($title !== '' ? self::row('18px 20px 0', self::h1($title, $s)) : '')
            . self::row(($title !== '' ? '8' : '18') . 'px 20px 12px', $parts['body'], self::text($s), 'nl-body nl-ink')
            . self::row('12px 20px 14px', self::footer($parts, $s, $c['muted'], $c['muted']), 'border-top:1px solid ' . $c['rule'], 'nl-line');
    }

    /** Brief: schmales Blatt, Datum rechts, Betreffzeile statt Titel, Absender am Ende. */
    private static function brief(array $parts, array $s, string $title): string
    {
        $c = $s['colors'];
        $sign = $parts['unsubscribe'] !== '' ? NewsletterSettings::senderName() : self::siteName();

        return self::row('44px 48px 0', self::brand($s, 18, 700))
            . ($parts['date'] !== '' ? self::row('28px 48px 0', self::muted($parts['date'], $s, 15), 'text-align:right') : '')
            . ($title !== '' ? self::row('28px 48px 0', self::h1($title, $s)) : '')
            . self::row('20px 48px 8px', $parts['body'], self::text($s), 'nl-body nl-ink')
            . self::row('12px 48px 40px', self::e($sign), 'font-family:' . $s['font'] . ';font-size:19px;font-style:italic;color:' . $c['ink'], 'nl-ink')
            . self::row('20px 48px 28px', self::footer($parts, $s, $c['muted'], $c['muted']), 'border-top:1px solid ' . $c['rule'], 'nl-line');
    }

    /** Kräftig: dunkler Kopf mit großem Titel, Balken in der Akzentfarbe, dunkler Fuß. */
    private static function kontrast(array $parts, array $s, string $title): string
    {
        $c = $s['colors'];
        $band = 'background:' . $c['band'];
        $head = self::pair(self::brand($s, 15, 800, 'left', '#ffffff'), '<span style="font-size:14px;color:#c9c9c6">' . self::e($parts['date']) . '</span>');

        return self::row('24px 32px ' . ($title !== '' ? '0' : '24px'), $head, $band, '', $c['band'])
            . ($title !== '' ? self::row('52px 32px 32px', self::h1($title, $s, '#ffffff'), $band, '', $c['band']) : '')
            . '<tr><td bgcolor="' . $c['band_accent'] . '" height="10" style="background:' . $c['band_accent'] . ';height:10px;font-size:1px;line-height:10px">&nbsp;</td></tr>'
            . self::row('32px 32px 24px', $parts['body'], self::text($s), 'nl-body nl-ink')
            . self::row('24px 32px 28px', self::footer($parts, $s, '#c9c9c6', '#ffffff'), $band, '', $c['band']);
    }

    // ── Bausteine ───────────────────────────────────────────────────────────

    /** Zeile des Gerüsts. `word-break` bricht lange Wörter und Adressen um, sonst zögen sie die Mail über den Bildschirm hinaus. */
    private static function row(string $padding, string $content, string $style = '', string $class = '', string $background = ''): string
    {
        return '<tr><td class="' . trim('nl-pad ' . $class) . '"' . ($background !== '' ? ' bgcolor="' . $background . '"' : '') . ' style="word-break:break-word;padding:' . $padding . ($style !== '' ? ';' . $style : '') . '">' . $content . '</td></tr>';
    }

    /** Zwei Angaben in einer Zeile: links und rechts. */
    private static function pair(string $left, string $right): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="left" valign="middle">' . $left . '</td><td align="right" valign="middle" style="padding-left:16px;white-space:nowrap">' . $right . '</td></tr></table>';
    }

    private static function muted(string $text, array $s, int $size): string
    {
        return '<span class="nl-muted" style="font-size:' . $size . 'px;color:' . $s['colors']['muted'] . '">' . self::e($text) . '</span>';
    }

    private static function h1(string $title, array $s, string $color = ''): string
    {
        [$size, $weight, $line] = $s['h1'];
        // Betreffzeilen über 80 Zeichen kleiner, sonst füllt der Titel allein den Bildschirm.
        if (mb_strlen(html_entity_decode($title, ENT_QUOTES, 'UTF-8')) > 80 && $size > 24) {
            [$size, $line] = [24, 1.25];
        }

        return '<h1 class="nl-h1" style="margin:0;font-family:' . $s['heading_font'] . ';font-size:' . $size . 'px;line-height:' . $line . ';font-weight:' . $weight . ($size >= 30 ? ';letter-spacing:-.01em' : '')
            . ($color !== '' ? ';color:' . $color : '') . '">' . $title . '</h1>';
    }

    private static function text(array $s): string
    {
        return 'font-family:' . $s['font'] . ';font-size:' . $s['text'][0] . 'px;line-height:' . $s['text'][1] . ';color:' . $s['colors']['ink'];
    }

    /** Logo der Website mit Alternativtext, sonst ihr Name; verlinkt auf die Startseite. */
    private static function brand(array $s, int $size, int $weight, string $align = 'left', string $color = ''): string
    {
        $name = self::e(self::siteName());
        $style = 'font-family:' . $s['heading_font'] . ';font-size:' . $size . 'px;font-weight:' . $weight . ';line-height:1.2;text-decoration:none;color:' . ($color !== '' ? $color : $s['colors']['ink']);
        $logo = self::logo();
        $content = $name;
        if ($logo !== null) {
            $content = '<img class="nl-logo" src="' . self::e($logo['src']) . '" alt="' . $name . '" height="' . $logo['height'] . '"' . ($logo['width'] > 0 ? ' width="' . $logo['width'] . '"' : '')
                . ' style="display:inline-block;border:0;height:' . $logo['height'] . 'px;max-width:100%' . ($color !== '' ? ';background:#ffffff;padding:6px' : '') . '">';
        }

        return '<a class="' . ($color === '' ? 'nl-ink' : 'nl-brand') . '" href="' . self::e(self::origin(true)) . '" style="' . $style . '">' . $content . '</a>';
    }

    /** Fußzeile: eigener Text, darunter „Im Browser ansehen“ und „Abmelden“. */
    private static function footer(array $parts, array $s, string $color, string $linkColor): string
    {
        $size = $s['text'][0] < 16 ? 12 : 13;
        $class = $linkColor === $s['colors']['muted'] ? ' class="nl-muted"' : '';
        $links = [];
        foreach (['web' => 'newsletter.mail.web_version', 'unsubscribe' => 'newsletter.mail.unsubscribe'] as $name => $label) {
            if ($parts[$name] !== '') {
                $links[] = '<a' . $class . ' href="' . self::e($parts[$name]) . '" style="color:' . $linkColor . ';text-decoration:underline;display:inline-block;padding:4px 0">' . self::e(NewsletterI18n::t($label, $parts['locale'])) . '</a>';
            }
        }
        $font = 'font-family:' . $s['font'] . ';font-size:' . $size . 'px;line-height:1.55;color:' . $color;

        return ($parts['footer'] !== '' ? '<p' . $class . ' style="margin:0 0 8px;' . $font . '">' . nl2br(self::e($parts['footer'])) . '</p>' : '')
            . ($links !== [] ? '<p' . $class . ' style="margin:0;' . $font . '">' . implode(' &nbsp;·&nbsp; ', $links) . '</p>' : '')
            . ($links === [] && $parts['footer'] === '' ? '<p' . $class . ' style="margin:0;' . $font . '">' . self::e(self::siteName()) . '</p>' : '');
    }

    // ── Gestaltung des Inhalts ──────────────────────────────────────────────

    /** @return array<string, string> Element => Stil */
    private static function tagStyles(array $s): array
    {
        $c = $s['colors'];
        $gap = (int) $s['text'][2];
        $heading = static fn (array $h): string => 'margin:' . $h[2] . 'px 0 ' . max(6, (int) round($gap * .6)) . 'px;font-family:' . $s['heading_font'] . ';font-size:' . $h[0] . 'px;line-height:1.3;font-weight:' . $h[1] . ';';
        $line = '1px solid ' . $c['rule'];

        return [
            'h1' => $heading($s['h2']), 'h2' => $heading($s['h2']), 'h3' => $heading($s['h3']),
            'h4' => $heading([$s['text'][0], 700, $s['h3'][2]]), 'h5' => $heading([$s['text'][0], 700, $s['h3'][2]]), 'h6' => $heading([$s['text'][0], 700, $s['h3'][2]]),
            'p' => 'margin:0 0 ' . $gap . 'px;',
            'a' => 'color:' . $c['link'] . ';text-decoration:underline;',
            'ul' => 'margin:0 0 ' . $gap . 'px;padding:0 0 0 22px;', 'ol' => 'margin:0 0 ' . $gap . 'px;padding:0 0 0 24px;',
            'li' => 'margin:0 0 ' . max(4, (int) round($gap * .4)) . 'px;',
            'blockquote' => 'margin:0 0 ' . $gap . 'px;padding:2px 0 2px 18px;border-left:2px solid ' . $c['rule'] . ';',
            'hr' => 'border:0;border-top:' . $line . ';height:0;margin:' . ($gap + 8) . 'px 0;',
            'img' => 'border:0;max-width:100%;height:auto;',
            'figure' => 'margin:0 0 ' . $gap . 'px;', 'figcaption' => 'padding-top:6px;font-size:13px;color:' . $c['muted'] . ';',
            'table' => 'margin:0 0 ' . $gap . 'px;border-collapse:collapse;',
            'td' => 'padding:8px 10px 8px 0;border-bottom:' . $line . ';vertical-align:top;font-size:' . $s['text'][0] . 'px;',
            'th' => 'padding:8px 10px 8px 0;border-bottom:2px solid ' . $c['rule'] . ';text-align:left;font-size:' . $s['text'][0] . 'px;',
            'pre' => 'margin:0 0 ' . $gap . 'px;padding:12px;background:' . $c['tint'] . ';font-family:Consolas,Menlo,monospace;font-size:14px;white-space:pre-wrap;',
            'code' => 'font-family:Consolas,Menlo,monospace;font-size:.92em;',
        ];
    }

    /** @return array<string, string> Baustein => Stil (ergänzt den des Elements) */
    private static function classStyles(array $s): array
    {
        $c = $s['colors'];
        $structure = $s['structure'];

        return [
            'nl-button' => 'display:inline-block;padding:' . ($structure === 'kompakt' ? '8px 14px' : '12px 22px') . ';background:' . $c['fill'] . ';color:' . $c['on_fill'] . ';font-weight:700;text-decoration:none;border:1px solid ' . $c['edge'] . ';border-radius:' . (['klar' => '6px', 'kompakt' => '4px'][$structure] ?? '0') . ';',
            'nl-meta' => 'font-size:' . max(12, (int) $s['text'][0] - 3) . 'px;font-style:normal;color:' . $c['muted'] . ';',
            'nl-title' => 'color:' . $c['ink'] . ';text-decoration:none;',
            'nl-lead' => 'font-size:' . ((int) $s['text'][0] + 2) . 'px;',
            'nl-post' => 'margin:0 0 ' . (2 * (int) $s['text'][2]) . 'px;',
        ];
    }

    /** Bild: absolute Adresse, höchstens so breit wie der Textbereich (Outlook beachtet nur das Attribut `width`). */
    private static function image(\Dom\Element $image, int $room): void
    {
        $source = (string) $image->getAttribute('src');
        $width = (int) $image->getAttribute('width');
        if ($width <= 0) {
            $file = self::localFile($source);
            $size = $file !== '' ? @getimagesize($file) : false;
            $width = $size !== false ? (int) $size[0] : 0;
        }
        $image->setAttribute('src', self::absolute($source));
        foreach (['height', 'loading', 'decoding', 'fetchpriority', 'width'] as $name) {
            $image->removeAttribute($name);
        }
        if ($width > 0) {
            $image->setAttribute('width', (string) min($width, $room));
        }
        if (!$image->hasAttribute('alt')) {
            $image->setAttribute('alt', '');
        }
    }

    // ── Werte ───────────────────────────────────────────────────────────────

    /** Maße, Schriften und Farben eines Layouts; Angaben eigener Layouts gehen vor. @return array<string, mixed> */
    private static function spec(array $design): array
    {
        $spec = self::SPECS[$design['structure']] ?? self::SPECS[NewsletterLayouts::DEFAULT];
        $colors = NewsletterColors::mail($design['accent']);
        foreach ($design['mail'] as $name => $value) {
            if (isset($colors[$name])) {
                $colors[$name] = (string) $value;
            } else {
                $spec[$name] = $value;
            }
        }
        $colors['edge'] = NewsletterColors::edge($colors['fill'], [$colors['ground'], $colors['surface'], $colors['tint']]);

        return ['structure' => $design['structure'], 'colors' => $colors] + $spec;
    }

    /** Schmale Bildschirme und dunkle Postfächer (Apple Mail, Outlook-Apps; `[data-ogsc]` für Outlook.com). */
    private static function styles(array $s, bool $long): string
    {
        $c = $s['colors'];
        $dark = [
            '.nl-page' => 'background:' . ($s['structure'] === 'klar' ? $c['dark_surface'] : $c['dark_ground']),
            '.nl-sheet' => 'background:' . $c['dark_surface'] . ';border-color:' . $c['dark_rule'],
            '.nl-ink' => 'color:' . $c['dark_ink'], '.nl-h1' => 'color:#ffffff',
            '.nl-muted' => 'color:' . $c['dark_muted'], '.nl-body .nl-meta' => 'color:' . $c['dark_muted'], '.nl-body figcaption' => 'color:' . $c['dark_muted'],
            '.nl-line' => 'border-color:' . $c['dark_rule'], '.nl-body td' => 'border-color:' . $c['dark_rule'], '.nl-body th' => 'border-color:' . $c['dark_rule'],
            '.nl-body blockquote' => 'border-color:' . $c['dark_rule'], '.nl-body hr' => 'border-color:' . $c['dark_rule'], '.nl-body pre' => 'background:#26282c',
            '.nl-edge' => 'border-color:' . $c['dark_ink'],
            '.nl-body a' => 'color:' . $c['dark_link'], '.nl-body a.nl-title' => 'color:' . $c['dark_ink'], '.nl-body a.nl-button' => 'color:' . $c['on_fill'], '.nl-body a.nl-on-fill' => 'color:' . $c['on_fill'],
            '.nl-logo' => 'background:#ffffff;padding:6px',
        ];
        $media = $web = '';
        foreach ($dark as $selector => $rules) {
            $important = str_replace(';', '!important;', $rules) . '!important';
            $media .= $selector . '{' . $important . '}';
            $web .= '[data-ogsc] ' . $selector . '{' . $important . '}';
        }

        return '<style>:root{color-scheme:light dark;supported-color-schemes:light dark}body{-webkit-text-size-adjust:100%}'
            . '@media (max-width:520px){.nl-outer{padding-left:0!important;padding-right:0!important}.nl-pad{padding-left:20px!important;padding-right:20px!important}'
            . '.nl-h1{font-size:' . min($long ? 22 : 30, (int) $s['h1'][0]) . 'px!important}}'
            . '@media (prefers-color-scheme:dark){' . $media . '}' . $web . '</style>';
    }

    /** Beginnt der Inhalt mit dem Betreff als Überschrift, steht er nicht noch einmal darüber. */
    private static function startsWithTitle(string $body, string $title): bool
    {
        if ($title === '' || preg_match('~^\s*(?:<(?:div|section)[^>]*>\s*)*<h[1-3][^>]*>(.*?)</h[1-3]>~is', $body, $m) !== 1) {
            return false;
        }
        $plain = static fn (string $v): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($v), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));

        return $plain($m[1]) === $plain($title);
    }

    /**
     * Logo der Website (Einstellungen → Allgemein, sonst das Bild-Logo des Themes). SVG und WebP zeigen Outlook und Gmail nicht
     * zuverlässig; dann steht der Name.
     *
     * @return array{src: string, width: int, height: int}|null
     */
    private static function logo(): ?array
    {
        $source = '';
        try {
            $source = function_exists('get_option') ? trim((string) \get_option('site_logo', '')) : '';
            if ($source === '') {
                $theme = \CMS\Services\ThemeCustomizer::instance()->getCategory('header');
                $source = ($theme['logo_type'] ?? '') === 'image' ? trim((string) ($theme['logo_url'] ?? '')) : '';
            }
        } catch (\Throwable) {
        }
        $path = (string) parse_url($source, PHP_URL_PATH);
        if ($source === '' || preg_match('/\.(png|jpe?g|gif)$/i', $path) !== 1) {
            return null;
        }
        $file = self::localFile($source);
        $size = $file !== '' ? @getimagesize($file) : false;
        $height = $size !== false ? min(40, (int) $size[1]) : 40;
        $width = $size !== false && $size[1] > 0 ? (int) round($size[0] * $height / $size[1]) : 0;
        if ($width > 260) {
            $height = (int) round($height * 260 / $width);
            $width = 260;
        }

        return ['src' => self::absolute($source), 'width' => $width, 'height' => max(1, $height)];
    }

    /** Datei zu einer Adresse unter /uploads dieser Website, sonst ''. */
    private static function localFile(string $source): string
    {
        $path = rawurldecode((string) parse_url($source, PHP_URL_PATH));
        $host = parse_url($source, PHP_URL_HOST);
        if (($host !== null && $host !== parse_url(self::origin(), PHP_URL_HOST)) || !str_contains($path, '/uploads/') || str_contains($path, '..')) {
            return '';
        }
        $file = ABSPATH . ltrim(substr($path, (int) strpos($path, '/uploads/')), '/');

        return is_file($file) ? $file : '';
    }

    private static function absolute(string $url): string
    {
        return str_starts_with($url, '/') && !str_starts_with($url, '//') ? self::origin() . $url : $url;
    }

    /** Schema und Host der Website, mit `$full` die ganze Adresse. */
    private static function origin(bool $full = false): string
    {
        $url = rtrim(defined('SITE_URL') ? (string) SITE_URL : '', '/');
        if ($full || preg_match('~^https?://[^/]+~i', $url, $m) !== 1) {
            return $url;
        }

        return $m[0];
    }

    private static function siteName(): string
    {
        return defined('SITE_NAME') && trim((string) SITE_NAME) !== '' ? (string) SITE_NAME : '365CMS';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
