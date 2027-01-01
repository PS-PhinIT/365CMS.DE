<?php
// Eigene Einzelseite eines Themes, geschrieben für 4.5.2.
if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="eigene-seite"><?php echo \CMS\Services\Downloads\DownloadRenderer::getInstance()->renderPartial('featured', [$data['download']], \CMS\Services\Downloads\DownloadRenderer::DEFAULT_OPTIONS, 'page'); ?></div>
