<?php
/**
 * Newsletter – öffentliche Seite `/newsletter`: Anmeldung und Archiv versendeter Ausgaben.
 * Im Theme überschreibbar: `themes/<theme>/newsletter/page.php`.
 *
 * `structure` ist das Grundgerüst des gewählten Layouts (klar, magazin, kompakt, brief, kontrast), `class` seine Klassen. Die Farben,
 * Schriften und Spalten stehen in `assets/css/newsletter-public.css`; hier unterscheiden sich nur Reihenfolge und Zutaten.
 *
 * @var array{locale: string, notice: string, form: string, archive: list<array<string, mixed>>, title: string, layout?: string, structure?: string, class?: string} $newsletter
 */

declare(strict_types=1);

use CMS\Services\Newsletter\NewsletterFrontendController;
use CMS\Services\Newsletter\NewsletterI18n;
use CMS\Services\Newsletter\NewsletterSettings;

if (!defined('ABSPATH')) {
    exit;
}

$nlLocale = $newsletter['locale'];
$nlStructure = (string) ($newsletter['structure'] ?? 'klar');
$nlE = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$nlT = static fn (string $k, mixed ...$a): string => $nlE(NewsletterI18n::t($k, $nlLocale, ...$a));
$nlError = in_array($newsletter['notice'], NewsletterFrontendController::ERROR_NOTICES, true);
$nlSite = defined('SITE_NAME') ? (string) SITE_NAME : '';
$nlTexts = array_values(array_filter(array_map(static fn (string $k): string => NewsletterSettings::localized($k, $nlLocale), ['archive_description', 'subscribe_intro'])));
$nlTime = static fn (array $i): string => '<time datetime="' . $nlE((string) $i['sent_at']) . '">' . $nlE(NewsletterI18n::date((string) $i['sent_at'], $nlLocale)) . '</time>';
$nlUrl = static fn (array $i): string => $nlE(NewsletterI18n::path('/newsletter/issue/' . (int) $i['id'], $nlLocale));
$nlArchive = array_values($newsletter['archive']);
// Magazin: Die neueste Ausgabe steht groß neben der Anmeldung, das Archiv zeigt die übrigen.
$nlLead = $nlStructure === 'magazin' ? array_shift($nlArchive) : null;
// Kontrast: Tag und Monat als Zahlenblock vor jeder Ausgabe.
$nlDay = static function (array $i) use ($nlE): string {
    $ts = strtotime((string) $i['sent_at']);

    return $ts === false ? '' : '<span class="cms-newsletter__day" aria-hidden="true"><span>' . date('d', $ts) . '</span>' . $nlE(date('m/Y', $ts)) . '</span>';
};
// Magazin: ohne Bild steht das Datum als Titelblatt.
$nlCover = static fn (array $i): string => ($i['image'] ?? '') !== ''
    ? '<span class="cms-newsletter__cover"><img src="' . $nlE((string) $i['image']) . '" alt="" loading="lazy" decoding="async"></span>'
    : '<span class="cms-newsletter__cover cms-newsletter__cover--date" aria-hidden="true">' . $nlE(date($nlLocale === 'en' ? 'M j' : 'd.m.', (int) strtotime((string) $i['sent_at']))) . '</span>';
?>
<div class="cms-newsletter <?= $nlE((string) ($newsletter['class'] ?? '')) ?>" id="newsletter">
    <div class="cms-newsletter__top">
        <header class="cms-newsletter__header">
            <?php if ($nlStructure === 'brief' && $nlSite !== ''): ?><p class="cms-newsletter__sender"><?= $nlE($nlSite) ?></p><?php endif; ?>
            <h1 class="cms-newsletter__title"><?= $nlE($newsletter['title']) ?></h1>
            <?php if ($nlTexts !== []): ?>
                <div class="cms-newsletter__intro">
                    <?php foreach ($nlTexts as $nlText): ?><p class="cms-newsletter__lead"><?= nl2br($nlE($nlText)) ?></p> <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </header>

        <?php if ($newsletter['notice'] !== ''): ?>
            <div class="cms-newsletter__notice<?= $nlError ? ' cms-newsletter__notice--error' : '' ?>" role="<?= $nlError ? 'alert' : 'status' ?>">
                <?= $nlT('newsletter.notice.' . $newsletter['notice']) ?>
            </div>
        <?php endif; ?>

        <?php if ($nlLead !== null): ?>
            <section class="cms-newsletter__current" aria-labelledby="newsletter-current-title">
                <h2 class="cms-newsletter__label" id="newsletter-current-title"><?= $nlT('newsletter.public.current_title') ?></h2>
                <a class="cms-newsletter__current-link" href="<?= $nlUrl($nlLead) ?>">
                    <?php if (($nlLead['image'] ?? '') !== ''): ?><?= $nlCover($nlLead) ?><?php endif; ?>
                    <h3><?= $nlE((string) $nlLead['subject']) ?></h3>
                </a>
                <?php if ((string) ($nlLead['preview_text'] ?? '') !== ''): ?><p><?= $nlE((string) $nlLead['preview_text']) ?></p><?php endif; ?>
                <p class="cms-newsletter__meta"><?= $nlTime($nlLead) ?></p>
            </section>
        <?php endif; ?>

        <section class="cms-newsletter__signup" aria-labelledby="newsletter-signup-title">
            <h2 id="newsletter-signup-title"><?= $nlT('newsletter.public.signup_title') ?></h2>
            <?= $newsletter['form'] ?>
        </section>
    </div>

    <?php if ($nlArchive !== []): ?>
        <section class="cms-newsletter__archive" aria-labelledby="newsletter-archive-title">
            <h2 id="newsletter-archive-title"><?= $nlT('newsletter.public.archive_title') ?></h2>
            <ul class="cms-newsletter__issues">
                <?php foreach ($nlArchive as $nlIssue): ?>
                    <li>
                        <?php if ($nlStructure === 'magazin'): ?><?= $nlCover($nlIssue) ?><?php elseif ($nlStructure === 'kontrast'): ?><?= $nlDay($nlIssue) ?><?php endif; ?>
                        <?= $nlTime($nlIssue) ?>
                        <a href="<?= $nlUrl($nlIssue) ?>"><?= $nlE((string) $nlIssue['subject']) ?></a>
                        <?php if ((string) ($nlIssue['preview_text'] ?? '') !== ''): ?><p><?= $nlE((string) $nlIssue['preview_text']) ?></p><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php elseif ($nlLead === null && NewsletterSettings::flag('public_archive')): ?>
        <section class="cms-newsletter__archive cms-newsletter__archive--empty" aria-labelledby="newsletter-archive-title">
            <h2 id="newsletter-archive-title"><?= $nlT('newsletter.public.archive_title') ?></h2>
            <p><?= $nlT('newsletter.public.archive_empty') ?></p>
        </section>
    <?php endif; ?>
</div>
