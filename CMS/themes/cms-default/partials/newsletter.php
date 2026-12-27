<?php
/**
 * Meridian CMS Default – Newsletter-Widget Partial
 *
 * Kann in Sidebar, Footer oder eigenständig eingebunden werden.
 *
 * @package CMSv2\Themes\CmsDefault\Partials
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// Customizer-Texte bleiben wie eingegeben; nur die unveränderte deutsche Vorgabe folgt der Seitensprache (Audit 4.2 AP-14.5).
$nlTitle  = meridian_setting_text('newsletter', 'widget_title',    'theme.newsletter.title');
$nlDesc   = meridian_setting_text('newsletter', 'widget_desc',     'theme.newsletter.text_practice');
$nlBtn    = meridian_setting_text('newsletter', 'widget_btn_text', 'theme.newsletter.submit');
// Es gibt keine Route /newsletter/subscribe – wie in home.php zur Registrierung weiterleiten (E-Mail wird dort vorbelegt).
$nlAction = meridian_auth_url('register');
?>
<div class="newsletter-widget sidebar-widget">
    <div class="widget-title">Newsletter</div>
    <h3 style="font-family:var(--font-serif);font-size:1rem;margin:.25rem 0 .5rem;"><?php echo htmlspecialchars($nlTitle, ENT_QUOTES, 'UTF-8'); ?></h3>
    <?php if ($nlDesc): ?>
    <p style="font-size:.82rem;color:rgba(255,255,255,.75);margin:0 0 .9rem;line-height:1.5;"><?php echo htmlspecialchars($nlDesc, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    <form action="<?php echo htmlspecialchars($nlAction, ENT_QUOTES, 'UTF-8'); ?>" method="GET" class="newsletter-form">
        <div style="display:flex;gap:.4rem;flex-wrap:wrap;">
            <input type="email" name="email"
                   placeholder="<?php echo esc_html(meridian_t('theme.newsletter.email_placeholder')); ?>"
                   required
                   autocomplete="email"
                   aria-label="<?php echo esc_html(meridian_t('theme.newsletter.email_label')); ?>"
                   style="flex:1;min-width:140px;padding:.5rem .75rem;border:1.5px solid var(--rule);border-radius:var(--r);font-size:.85rem;background:var(--surface);color:var(--ink);">
            <button type="submit"
                    style="padding:.5rem 1rem;background:var(--accent-dark, #a06b18);color:#fff;border:none;border-radius:var(--r);font-size:.82rem;font-weight:600;cursor:pointer;white-space:nowrap;transition:background .2s;">
                <?php echo htmlspecialchars($nlBtn, ENT_QUOTES, 'UTF-8'); ?>
            </button>
        </div>
    </form>
</div>
