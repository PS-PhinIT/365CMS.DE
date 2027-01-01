<?php
/**
 * Layouts des Newsletters. Ein Layout gilt für die öffentlichen Seiten (Anmeldung mit Archiv, Bestätigen, Abmelden, Webversion)
 * und für die Mails.
 *
 * Mitgeliefert sind „Klar“ (Standard), „Magazin“, „Kompakt“, „Brief“ und „Kontrast“. Themes und Plugins ergänzen eigene über den
 * Filter `cms_newsletter_layouts`; sie bauen auf einem der fünf Grundgerüste (`structure`) auf:
 *
 *   Hooks::addFilter('cms_newsletter_layouts', static function (array $layouts): array {
 *       $layouts['hausfarben'] = [
 *           'label' => 'Hausfarben',
 *           'description' => 'Wie Klar, mit eigener Schrift.',
 *           'structure' => 'klar',                          // klar, magazin, kompakt, brief oder kontrast
 *           'css' => '/themes/mein-theme/newsletter.css',   // optional, nur Pfade dieser Website
 *           'mail' => ['width' => 600, 'font' => 'Verdana, sans-serif', 'surface' => '#ffffff'],
 *       ];
 *
 *       return $layouts;
 *   });
 *
 * Die Wurzel der Seiten trägt die Klassen `cms-newsletter--layout-<structure>` und bei eigenen Layouts zusätzlich
 * `cms-newsletter--layout-<schlüssel>`. Unbekannte oder nicht mehr vorhandene Layouts erscheinen wie „Klar“.
 *
 * @package CMS\Services\Newsletter
 */

declare(strict_types=1);

namespace CMS\Services\Newsletter;

use CMS\Database;
use CMS\Hooks;
use CMS\Security;

if (!defined('ABSPATH')) {
    exit;
}

final class NewsletterLayouts
{
    public const DEFAULT = 'klar';
    public const BUILT_IN = ['klar', 'magazin', 'kompakt', 'brief', 'kontrast'];
    /** Angaben, die ein eigenes Layout für Mails setzen darf (Farben, Schriften, Breite). */
    private const MAIL_COLORS = ['ground', 'surface', 'tint', 'ink', 'muted', 'rule', 'link', 'fill', 'on_fill', 'band', 'band_accent'];

    private static bool $styled = false;
    /** @var array{key: string, accent: string} Gestaltung der laufenden Seite (Webversion einer Ausgabe), leer = Einstellungen */
    private static array $page = ['key' => '', 'accent' => ''];

    /**
     * Alle Layouts in der Reihenfolge der Auswahl.
     *
     * @return array<string, array{label: string, description: string, structure: string, css: string, mail: array<string, string|int>}>
     */
    public static function all(): array
    {
        $layouts = [];
        // Ohne geladene Oberfläche (eigenständige Skripte) fehlen nur die Namen.
        $text = static fn (string $key): string => function_exists('__') ? (string) __($key) : $key;
        foreach (self::BUILT_IN as $key) {
            $layouts[$key] = [
                'label' => $text('newsletter.layout.' . $key),
                'description' => $text('newsletter.layout.' . $key . '_text'),
                'structure' => $key, 'css' => '', 'mail' => [],
            ];
        }
        $filtered = Hooks::applyFilters('cms_newsletter_layouts', $layouts);
        $result = [];
        foreach (is_array($filtered) ? $filtered : $layouts as $key => $layout) {
            if (!is_string($key) || preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $key) !== 1 || !is_array($layout)) {
                continue;
            }
            $text = static fn (string $name): string => is_string($layout[$name] ?? null) ? trim($layout[$name]) : '';
            $result[$key] = [
                'label' => $text('label') ?: $key,
                'description' => $text('description'),
                'structure' => in_array($layout['structure'] ?? '', self::BUILT_IN, true) ? (string) $layout['structure'] : self::DEFAULT,
                'css' => Security::safeLocalPath($text('css')),
                'mail' => self::mailTokens(is_array($layout['mail'] ?? null) ? $layout['mail'] : []),
            ];
        }

        return isset($result[self::DEFAULT]) ? $result : [self::DEFAULT => $layouts[self::DEFAULT]] + $result;
    }

    /** Gültiger Schlüssel oder ''. */
    public static function valid(mixed $key): string
    {
        return is_string($key) && $key !== '' && isset(self::all()[$key]) ? $key : '';
    }

    /** In den Einstellungen gewähltes Layout, unbekannte Werte wie „Klar“. */
    public static function current(): string
    {
        return self::valid(NewsletterSettings::get('layout')) ?: self::DEFAULT;
    }

    /**
     * Gestaltung einer Kampagne: eigenes Layout, sonst das der Einstellungen. Nach dem Versandstart gilt, was freeze() festhält.
     *
     * @param array<string, mixed>|null $campaign
     * @return array{key: string, structure: string, accent: string, mail: array<string, string|int>}
     */
    public static function design(?array $campaign = null): array
    {
        $key = self::valid($campaign['layout'] ?? '');
        if ($key === '') {
            // Ein festgehaltenes Layout, das es nicht mehr gibt, wechselt nicht auf das der Einstellungen.
            $key = (string) ($campaign['layout'] ?? '') !== '' ? self::DEFAULT : self::current();
        }
        $layout = self::all()[$key];

        return [
            'key' => $key,
            'structure' => $layout['structure'],
            'accent' => NewsletterColors::hex($campaign['accent'] ?? '') ?: NewsletterColors::accent(),
            'mail' => $layout['mail'],
        ];
    }

    /** Layout und Akzentfarbe beim Versandstart festhalten: Mails, Webversion und Archiv behalten danach ihr Aussehen. */
    public static function freeze(int $campaignId): void
    {
        $campaign = NewsletterRepository::instance()->campaign($campaignId);
        if ($campaign === null) {
            return;
        }
        $design = self::design($campaign);
        $db = Database::instance();
        $db->execute("UPDATE {$db->getPrefix()}newsletter_campaigns SET layout = ?, accent = ? WHERE id = ?", [$design['key'], $design['accent'], $campaignId]);
    }

    /** CSS-Klassen der Seitenwurzel. */
    public static function classes(string $key): string
    {
        $structure = self::all()[$key]['structure'] ?? self::DEFAULT;

        return 'cms-newsletter--layout-' . $structure . ($key !== $structure && self::valid($key) !== '' ? ' cms-newsletter--layout-' . $key : '');
    }

    /**
     * Stylesheets und Akzentfarbe (`<style>` mit Nonce), einmal je Seite: im Seitenkopf der Newsletter-Seiten oder vor einem
     * eingebetteten Formular.
     */
    public static function styles(): string
    {
        if (self::$styled) {
            return '';
        }
        self::$styled = true;
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $href = function_exists('cms_asset_url') ? cms_asset_url('css/newsletter-public.css') : rtrim((string) SITE_URL, '/') . '/assets/css/newsletter-public.css';
        $html = '<link rel="stylesheet" href="' . $e($href) . '">' . "\n";
        $own = self::all()[self::pageKey()]['css'] ?? '';
        if ($own !== '') {
            $html .= '<link rel="stylesheet" href="' . $e($own) . '">' . "\n";
        }

        return $html . '<style ' . Security::instance()->nonceAttr() . '>' . NewsletterColors::css(self::$page['accent'] ?: NewsletterColors::accent()) . '</style>' . "\n";
    }

    /** Gestaltung der laufenden Seite festlegen, vor dem Seitenkopf. @param array{key: string, accent: string} $design */
    public static function usePage(array $design): void
    {
        self::$page = ['key' => $design['key'], 'accent' => $design['accent']];
    }

    /** Layout der laufenden Seite. */
    public static function pageKey(): string
    {
        return self::$page['key'] ?: self::current();
    }

    public static function reset(): void
    {
        self::$styled = false;
        self::$page = ['key' => '', 'accent' => ''];
    }

    /**
     * Nur bekannte Angaben mit gültigen Werten: Farben als Hex, Schriftstapel ohne CSS-Sonderzeichen, Breite 320 bis 640 px.
     *
     * @param array<mixed> $mail
     * @return array<string, string|int>
     */
    private static function mailTokens(array $mail): array
    {
        $tokens = [];
        foreach (self::MAIL_COLORS as $name) {
            $color = NewsletterColors::hex($mail[$name] ?? '');
            if ($color !== '') {
                $tokens[$name] = $color;
            }
        }
        foreach (['font', 'heading_font'] as $name) {
            if (is_string($mail[$name] ?? null) && preg_match('/^[\p{L}0-9 ,\'_-]{3,200}$/u', $mail[$name]) === 1) {
                $tokens[$name] = $mail[$name];
            }
        }
        if (is_int($mail['width'] ?? null)) {
            $tokens['width'] = max(320, min(640, $mail['width']));
        }

        return $tokens;
    }
}
