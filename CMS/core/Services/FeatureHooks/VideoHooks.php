<?php
/**
 * Editor.js-Block „Video“ (4.4.0, V44-14): Anmeldung in der EditorJsBlockRegistry. Darstellung und Regeln: `VideoBlock`;
 * das Skript der Zwei-Klick-Einbettung lädt Bootstrap wie bei `embed`, sobald ein Platzhalter ausgegeben wurde.
 *
 * @package CMSv2\Core\Services\FeatureHooks
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Services\EditorJs\EditorJsBlockRegistry;
use CMS\Services\Video\VideoBlock;

if (!defined('ABSPATH')) {
    exit;
}

final class VideoHooks
{
    public static function register(): void
    {
        EditorJsBlockRegistry::register(
            VideoBlock::TYPE,
            'Video',
            // Fehlt das Tool-Skript (unvollständiges Deployment), rendert der Block weiter vorhandene Inhalte.
            is_file(ABSPATH . 'assets/' . VideoBlock::SCRIPT) ? VideoBlock::SCRIPT : '',
            [VideoBlock::class, 'sanitize'],
            [VideoBlock::class, 'render']
        );
    }
}
