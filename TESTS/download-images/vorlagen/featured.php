<?php
// Eigene Vorlage eines Themes, geschrieben für 4.5.2: kennt nur deren Schlüssel.
if (!defined('ABSPATH')) {
    exit;
}
$eigen = [];
foreach (['id', 'title', 'slug', 'summary', 'category', 'category_url', 'ext', 'ext_label', 'file_group', 'file_name', 'is_external', 'version', 'version_pinned', 'release_date',
    'release_date_label', 'size', 'size_label', 'count', 'count_label', 'sha256', 'changelog', 'changelog_excerpt', 'requirements', 'license', 'author', 'is_signed', 'signature_info', 'cover_url',
    'external_links', 'properties', 'url', 'track_source', 'locked', 'lock_state', 'lock_message', 'login_url', 'has_page', 'single_url', 'button_label', 'aria_label', 'aria_label_sized', 'badge',
    'badge_label', 'status', 'mode'] as $schluessel) {
    $eigen[$schluessel] = $download[$schluessel];
}
?>
<div class="eigene-vorlage"><?php echo esc_html((string) json_encode($eigen, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></div>
