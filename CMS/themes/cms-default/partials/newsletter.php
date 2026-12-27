<?php
/**
 * Meridian CMS Default – Newsletter-Widget Partial
 *
 * Kann in Sidebar, Footer oder eigenständig eingebunden werden (Startseite, index.php und partials/sidebar.php nutzen es).
 *
 * THEME-20 (seit 1.2.0): Das Widget verlinkt die Anmeldeseite des Newsletter-Moduls (`/newsletter`, englisch
 * `/en/newsletter`) mit Einwilligung, Doppel-Opt-in und CSRF-Schutz. Bis 1.1.1 schickte ein GET-Formular die Adresse an die
 * Registrierung (`/cms-register?email=…`): Wer sich dort eintrug, bekam ein Benutzerkonto statt eines Abonnements, und die
 * E-Mail-Adresse stand in Server-Logs und Verlauf. Ein eingebettetes Formular würde auf jeder Seite eine Sitzung für das
 * CSRF-Token starten (kein Seiten-Cache für Gäste mehr).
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
?>
<div class="newsletter-widget sidebar-widget">
    <div class="widget-title"><?php echo esc_html(meridian_t('theme.newsletter.widget_label')); ?></div>
    <h3><?php echo htmlspecialchars($nlTitle, ENT_QUOTES, 'UTF-8'); ?></h3>
    <?php if ($nlDesc !== ''): ?>
    <p><?php echo htmlspecialchars($nlDesc, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    <a class="newsletter-widget__button" href="<?php echo htmlspecialchars(meridian_newsletter_url(), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($nlBtn, ENT_QUOTES, 'UTF-8'); ?></a>
</div>
