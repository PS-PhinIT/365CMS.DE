<?php
/**
 * Hooks des Editor.js-Blocks „Zeitleiste“ (`timeline`).
 *
 * - Block in der EditorJsBlockRegistry (Tool-Skript, Sanitizer, Renderer),
 * - Frontend-Assets (`css/timeline.css`, `js/timeline.js`) nur auf Seiten, auf denen eine Zeitleiste gerendert wurde:
 *   Stylesheet im `<head>` (Inhalte rendert der Router vor dem Theme-Template), sonst spätestens in `body_end`.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Services\EditorJs\EditorJsBlockRegistry;
use CMS\Services\Timeline\TimelineBlock;

if (!defined('ABSPATH')) {
    exit;
}

final class TimelineHooks
{
    public const STYLE = 'css/timeline.css';
    public const FRONTEND_SCRIPT = 'js/timeline.js';

    private static bool $stylesPrinted = false;
    private static bool $scriptPrinted = false;

    public static function register(): void
    {
        EditorJsBlockRegistry::register(
            TimelineBlock::TYPE,
            'Zeitleiste',
            // Fehlt das Tool-Skript (unvollständiges Deployment), rendert der Block weiter vorhandene Inhalte.
            is_file(ABSPATH . 'assets/' . TimelineBlock::SCRIPT) ? TimelineBlock::SCRIPT : '',
            [TimelineBlock::class, 'sanitize'],
            [TimelineBlock::class, 'render']
        );

        Hooks::addAction('head', [self::class, 'printHeadAssets'], 45);
        Hooks::addAction('body_end', [self::class, 'printFooterAssets'], 25);
    }

    public static function printHeadAssets(): void
    {
        if (self::$stylesPrinted || !TimelineBlock::assetsNeeded()) {
            return;
        }
        self::$stylesPrinted = true;
        echo '<link rel="stylesheet" href="' . htmlspecialchars(self::assetUrl(self::STYLE), ENT_QUOTES, 'UTF-8') . '">' . "\n";
    }

    public static function printFooterAssets(): void
    {
        if (self::$scriptPrinted || !TimelineBlock::assetsNeeded()) {
            return;
        }
        self::printHeadAssets();
        self::$scriptPrinted = true;

        $nonce = '';
        try {
            $nonce = (string) \CMS\Security::instance()->getNonce();
        } catch (\Throwable) {
        }
        echo '<script src="' . htmlspecialchars(self::assetUrl(self::FRONTEND_SCRIPT), ENT_QUOTES, 'UTF-8') . '"'
            . ($nonce !== '' ? ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') . '"' : '') . ' defer></script>' . "\n";
    }

    private static function assetUrl(string $relative): string
    {
        if (function_exists('cms_asset_url')) {
            return cms_asset_url($relative);
        }

        return rtrim(defined('SITE_URL') ? (string) SITE_URL : '', '/') . '/assets/' . ltrim($relative, '/');
    }
}
