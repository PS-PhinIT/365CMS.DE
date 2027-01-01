<?php
/**
 * Newsletter – Webversion einer Ausgabe im Layout, mit dem sie versendet wurde.
 * Im Theme überschreibbar: `themes/<theme>/newsletter/issue.php`.
 *
 * @var array{locale: string, campaign: array<string, mixed>|null, html: string, title: string, class?: string} $newsletter
 */

declare(strict_types=1);

use CMS\Services\Newsletter\NewsletterI18n;

if (!defined('ABSPATH')) {
    exit;
}

$nlLocale = $newsletter['locale'];
$nlE = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
// Während des Versands gibt es noch kein Versanddatum.
$nlSent = (string) (($newsletter['campaign']['sent_at'] ?? '') ?: ($newsletter['campaign']['started_at'] ?? ''));
$nlLong = mb_strlen((string) ($newsletter['campaign']['subject'] ?? '')) > 80 ? ' cms-newsletter__title--long' : '';
?>
<div class="cms-newsletter cms-newsletter--issue <?= $nlE((string) ($newsletter['class'] ?? '')) ?>">
    <?php if ($newsletter['campaign'] === null): ?>
        <h1 class="cms-newsletter__title"><?= $nlE($newsletter['title']) ?></h1>
        <p class="cms-newsletter__lead"><?= $nlE(NewsletterI18n::t('newsletter.public.not_found_text', $nlLocale)) ?></p>
    <?php else: ?>
        <article class="cms-newsletter__issue">
            <header class="cms-newsletter__issue-header">
                <h1 class="cms-newsletter__title<?= $nlLong ?>"><?= $nlE((string) $newsletter['campaign']['subject']) ?></h1>
                <p class="cms-newsletter__meta"><time datetime="<?= $nlE($nlSent) ?>"><?= $nlE(NewsletterI18n::date($nlSent, $nlLocale)) ?></time></p>
            </header>
            <div class="cms-newsletter__content"><?= $newsletter['html'] ?></div>
        </article>
    <?php endif; ?>
    <p class="cms-newsletter__back"><a href="<?= $nlE(NewsletterI18n::path('/newsletter', $nlLocale)) ?>"><?= $nlE(NewsletterI18n::t('newsletter.public.back', $nlLocale)) ?></a></p>
</div>
