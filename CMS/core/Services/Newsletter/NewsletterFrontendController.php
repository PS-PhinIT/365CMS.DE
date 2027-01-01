<?php
/**
 * Öffentliche Newsletter-Seiten (jeweils auch unter `/en/…`):
 *
 * - `GET  /newsletter`                     Anmeldung, Hinweise, Archiv versendeter (öffentlicher) Ausgaben
 * - `POST /newsletter/subscribe`           Anmeldung (CSRF, Honeypot, Einwilligung, Rate-Limit)
 * - `GET  /newsletter/confirm/<token>`     Bestätigungsseite mit Knopf; `POST` bestätigt
 * - `GET  /newsletter/unsubscribe/<token>` Abmeldeseite mit Knopf; `POST` meldet ab (auch RFC-8058-One-Click)
 * - `GET  /newsletter/issue/<id>`          Webversion einer Ausgabe (öffentlich oder mit Empfänger-Token `?t=`)
 *
 * Bestätigen und Abmelden passieren bewusst erst per POST: Mailfilter (z. B. Microsoft Safe Links) rufen Links
 * vorab per GET auf und würden sonst Anmeldungen bestätigen oder Abonnenten abmelden.
 * Die Rückmeldung nach der Anmeldung ist für neue, bestehende und abgemeldete Adressen gleich, damit sich
 * nicht ausforschen lässt, wer den Newsletter bezieht.
 *
 * Aussehen seit 4.5.1 über `NewsletterLayouts`: Die Vorlagen erhalten `$newsletter['layout']` (Schlüssel), `['structure']`
 * (Grundgerüst) und `['class']` (Klassen der Wurzel). Angemeldete mit dem Recht `manage_newsletter` sehen mit `/newsletter?layout=…`
 * ein anderes Layout, ohne es einzustellen.
 *
 * @package CMS\Services\Newsletter
 */

declare(strict_types=1);

namespace CMS\Services\Newsletter;

use CMS\Security;
use CMS\ThemeManager;

if (!defined('ABSPATH')) {
    exit;
}

final class NewsletterFrontendController
{
    private const CSRF_ACTION = 'newsletter_subscribe';
    /** Rückmeldungen, die eine erneute Eingabe brauchen. */
    public const ERROR_NOTICES = ['invalid', 'consent', 'rate-limit', 'error', 'expired'];
    private const NOTICES = ['check-inbox', 'subscribed', 'confirmed', 'unsubscribed', 'invalid', 'consent', 'rate-limit', 'error', 'expired'];
    public const RATE_WINDOW = 3600;
    public const RATE_MAX = 6;
    /** Aktion in `login_attempts` für die Grenze je IP. */
    public const RATE_ACTION = 'newsletter_subscribe';

    /** @param object $router */
    public static function registerRoutes(object $router): void
    {
        foreach (['', '/en'] as $prefix) {
            $router->addRoute('GET', $prefix . '/newsletter', [self::class, 'page']);
            $router->addRoute('POST', $prefix . '/newsletter/subscribe', [self::class, 'subscribe']);
            $router->addRoute('GET', $prefix . '/newsletter/confirm/:token', [self::class, 'confirmPage']);
            $router->addRoute('POST', $prefix . '/newsletter/confirm/:token', [self::class, 'confirm']);
            $router->addRoute('GET', $prefix . '/newsletter/unsubscribe/:token', [self::class, 'unsubscribePage']);
            $router->addRoute('POST', $prefix . '/newsletter/unsubscribe/:token', [self::class, 'unsubscribe']);
            $router->addRoute('GET', $prefix . '/newsletter/issue/:id', [self::class, 'issue']);
        }
    }

    public static function page(): void
    {
        $locale = NewsletterI18n::requestLocale();
        $notice = self::notice();
        $preview = self::previewLayout();
        if ($preview !== '' && isset($_GET['frame'])) {
            // Verkleinerte Vorschau in den Einstellungen: nur in die eigene Website einbettbar, ohne Skripte.
            \CMS\Security::instance()->useLivePreviewPolicy();
        }
        NewsletterLayouts::usePage(NewsletterLayouts::design(['layout' => $preview]));
        self::render('page', NewsletterSettings::localized('archive_title', $locale) ?: 'Newsletter', [
            'locale' => $locale,
            'notice' => $notice,
            'form' => self::form($locale, 'page'),
            'archive' => self::archive($locale),
        ]);
    }

    /**
     * Ausgaben des Archivs: Betreff und Vorschautext ohne Platzhalter, im Layout „Magazin“ mit Bild.
     *
     * @return list<array<string, mixed>>
     */
    private static function archive(string $locale): array
    {
        if (!NewsletterSettings::flag('public_archive')) {
            return [];
        }
        $repo = NewsletterRepository::instance();
        $issues = $repo->publicCampaigns();
        $images = NewsletterLayouts::all()[NewsletterLayouts::pageKey()]['structure'] === 'magazin' ? $repo->campaignImages(array_map(static fn (array $issue): int => (int) $issue['id'], $issues)) : [];

        return array_map(static fn (array $issue): array => [
            'subject' => NewsletterMailer::publicText((string) $issue['subject'], $locale),
            'preview_text' => NewsletterMailer::publicText((string) ($issue['preview_text'] ?? ''), $locale),
            'image' => $images[(int) $issue['id']] ?? '',
        ] + $issue, $issues);
    }

    private static function notice(): string
    {
        return in_array($_GET['notice'] ?? '', self::NOTICES, true) ? (string) $_GET['notice'] : '';
    }

    /** Layout aus `?layout=`, nur für Angemeldete, die den Newsletter verwalten. */
    private static function previewLayout(): string
    {
        $layout = NewsletterLayouts::valid($_GET['layout'] ?? '');
        try {
            return $layout !== '' && \CMS\Auth::instance()->isAdmin() && \CMS\Auth::instance()->hasCapability('manage_newsletter') ? $layout : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Anmeldeformular. Mit einem anderen `$context` als `page` lässt es sich in eigene Seiten, Seitenleisten und Blöcke einbetten: Es
     * bringt dann Stylesheet, Farben und die Rückmeldung selbst mit und steht am Anker `#newsletter`, zu dem `subscribe()` zurückführt.
     */
    public static function form(string $locale, string $context = 'page', string $returnTo = ''): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $t = static fn (string $k): string => $e(NewsletterI18n::t($k, $locale));
        $segments = NewsletterSettings::segments();
        $embedded = $context !== 'page';
        $structure = NewsletterLayouts::all()[NewsletterLayouts::pageKey()]['structure'];
        $id = 'nl-' . substr(bin2hex(random_bytes(4)), 0, 8);
        $notice = self::notice();
        $isError = in_array($notice, self::ERROR_NOTICES, true);
        $invalid = static fn (string $field): string => $notice === $field ? ' aria-invalid="true" aria-describedby="' . $id . '-err"' : '';
        $error = static fn (string $field): string => $notice === $field ? '<span class="cms-newsletter-form__error" id="' . $id . '-err">' . $t('newsletter.notice.' . $field) . '</span>' : '';
        $html = ($embedded ? NewsletterLayouts::styles() : '')
            . '<form class="cms-newsletter-form cms-newsletter-form--' . $structure . ($embedded ? ' cms-newsletter-form--embedded" id="newsletter' : '') . '" method="post" action="' . $e(NewsletterI18n::path('/newsletter/subscribe', $locale)) . '">'
            . '<input type="hidden" name="csrf_token" value="' . $e(Security::instance()->generateToken(self::CSRF_ACTION)) . '">'
            . ($returnTo !== '' ? '<input type="hidden" name="return_to" value="' . $e($returnTo) . '">' : '')
            . '<div class="cms-newsletter-form__hp" aria-hidden="true"><label>Website <input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label></div>'
            . ($embedded && $notice !== '' ? '<div class="cms-newsletter__notice' . ($isError ? ' cms-newsletter__notice--error" role="alert"' : '" role="status"') . '>' . $t('newsletter.notice.' . $notice) . '</div>' : '')
            . '<div class="cms-newsletter-form__fields">'
            . '<p class="cms-newsletter-form__field cms-newsletter-form__field--email"><label for="' . $id . '-em">' . $t('newsletter.public.email') . '</label>'
            . '<input id="' . $id . '-em" type="email" name="email" maxlength="190" required autocomplete="email"' . $invalid('invalid') . '>' . $error('invalid') . '</p>';
        if (NewsletterSettings::flag('show_name_fields')) {
            $html .= '<div class="cms-newsletter-form__row">'
                . '<p class="cms-newsletter-form__field"><label for="' . $id . '-fn">' . $t('newsletter.public.first_name') . ' <span class="cms-newsletter-form__optional">' . $t('newsletter.public.optional') . '</span></label>'
                . '<input id="' . $id . '-fn" type="text" name="first_name" maxlength="120" autocomplete="given-name"></p>'
                . '<p class="cms-newsletter-form__field"><label for="' . $id . '-ln">' . $t('newsletter.public.last_name') . ' <span class="cms-newsletter-form__optional">' . $t('newsletter.public.optional') . '</span></label>'
                . '<input id="' . $id . '-ln" type="text" name="last_name" maxlength="120" autocomplete="family-name"></p></div>';
        }
        if (NewsletterSettings::flag('show_segment_choice') && count($segments) > 1) {
            $html .= '<p class="cms-newsletter-form__field cms-newsletter-form__field--topic"><label for="' . $id . '-sg">' . $t('newsletter.public.segment') . '</label><select id="' . $id . '-sg" name="segment">';
            $default = NewsletterSettings::defaultSegment();
            foreach ($segments as $slug => $labels) {
                $html .= '<option value="' . $e((string) $slug) . '"' . ((string) $slug === $default ? ' selected' : '') . '>' . $e($labels[$locale] ?? $labels['de']) . '</option>';
            }
            $html .= '</select></p>';
        }
        $consent = NewsletterSettings::localized('consent_text', $locale);
        $privacy = self::privacyUrl();
        $html .= '</div><p class="cms-newsletter-form__consent"><label for="' . $id . '-co"><input id="' . $id . '-co" type="checkbox" name="consent" value="1" required' . $invalid('consent') . '> <span>' . $e($consent) . '</span></label>'
            . $error('consent') . ($privacy !== '' ? ' <a class="cms-newsletter-form__privacy" href="' . $e($privacy) . '">' . $t('newsletter.public.privacy') . '</a>' : '') . '</p>'
            . '<p class="cms-newsletter-form__actions"><button type="submit" class="cms-newsletter-form__submit">' . $t('newsletter.public.submit') . '</button></p>';
        $note = NewsletterSettings::localized('footer_note', $locale);
        if ($note !== '') {
            $html .= '<p class="cms-newsletter-form__note">' . $e($note) . '</p>';
        }

        return $html . '</form>';
    }

    public static function subscribe(): void
    {
        $locale = NewsletterI18n::requestLocale();
        // Ohne gültiges Token (fremde Seite) wird return_to nicht ausgewertet – immer zurück auf /newsletter.
        if (!Security::instance()->verifyToken((string) ($_POST['csrf_token'] ?? ''), self::CSRF_ACTION)) {
            self::redirect($locale, 'error');
        }
        $returnTo = self::safeReturn($_POST['return_to'] ?? '');
        // Honeypot: so tun, als hätte es geklappt.
        if (trim((string) ($_POST['website'] ?? '')) !== '') {
            self::redirect($locale, 'check-inbox', $returnTo);
        }
        if (self::rateLimited()) {
            self::redirect($locale, 'rate-limit', $returnTo);
        }
        $email = NewsletterRepository::normalizeEmail((string) ($_POST['email'] ?? ''));
        if ($email === '') {
            self::redirect($locale, 'invalid', $returnTo);
        }
        if (empty($_POST['consent'])) {
            self::redirect($locale, 'consent', $returnTo);
        }

        $doubleOptIn = NewsletterSettings::flag('require_double_opt_in');
        $repo = NewsletterRepository::instance();
        $result = $repo->subscribe([
            'email' => $email,
            'first_name' => (string) ($_POST['first_name'] ?? ''),
            'last_name' => (string) ($_POST['last_name'] ?? ''),
            'segment' => (string) ($_POST['segment'] ?? ''),
            'locale' => $locale,
            'source' => $returnTo !== '' ? 'block' : 'public',
            'consent_text' => NewsletterSettings::localized('consent_text', $locale),
        ], $doubleOptIn);
        if (empty($result['success'])) {
            self::redirect($locale, 'error', $returnTo);
        }
        if (!empty($result['send_confirmation'])) {
            $subscriber = $repo->subscriber((int) $result['id']);
            if ($subscriber !== null) {
                self::confirmAfterResponse($subscriber);
            }
        }
        self::redirect($locale, $doubleOptIn ? 'check-inbox' : 'subscribed', $returnTo);
    }

    public static function confirmPage(string $token): void
    {
        $locale = NewsletterI18n::requestLocale();
        $subscriber = NewsletterRepository::instance()->subscriberByToken($token);
        if ($subscriber !== null && $subscriber['status'] === 'active') {
            self::redirect($locale, 'confirmed');
        }
        self::actionPage($locale, $subscriber !== null && $subscriber['status'] === 'pending', 'confirm', $token);
    }

    public static function confirm(string $token): void
    {
        $locale = NewsletterI18n::requestLocale();
        $subscriber = NewsletterRepository::instance()->confirm($token);
        if ($subscriber !== null && !empty($subscriber['confirmed_now'])) {
            // Einwilligungsverlauf (Audit-Log): Quelle der Anmeldung, bestätigt über den Link der Mail.
            NewsletterConsentLog::record('confirm', $subscriber, (string) ($subscriber['source'] ?? 'public'), ['channel' => 'confirm_link']);
        }
        self::redirect($locale, $subscriber !== null ? 'confirmed' : 'expired');
    }

    public static function unsubscribePage(string $token): void
    {
        $locale = NewsletterI18n::requestLocale();
        $subscriber = NewsletterRepository::instance()->subscriberByToken($token);
        if ($subscriber !== null && $subscriber['status'] === 'unsubscribed') {
            self::redirect($locale, 'unsubscribed');
        }
        self::actionPage($locale, $subscriber !== null, 'unsubscribe', $token);
    }

    /** Abmeldung per POST – vom Formular der Abmeldeseite oder als One-Click-Abmeldung des Postfachanbieters. */
    public static function unsubscribe(string $token): void
    {
        $subscriber = NewsletterRepository::instance()->unsubscribe($token);
        $oneClick = str_contains((string) ($_POST['List-Unsubscribe'] ?? ''), 'One-Click');
        if ($subscriber !== null && ($subscriber['status'] ?? '') !== 'unsubscribed') {
            NewsletterConsentLog::record('unsubscribe', ['status' => 'unsubscribed'] + $subscriber, (string) ($subscriber['source'] ?? 'public'), [
                'channel' => $oneClick ? 'one_click' : 'unsubscribe_link',
                'previous_status' => (string) ($subscriber['status'] ?? ''),
            ]);
        }
        if ($oneClick) {
            http_response_code($subscriber !== null ? 200 : 404);
            header('Content-Type: text/plain; charset=utf-8');
            echo $subscriber !== null ? 'Unsubscribed' : 'Unknown token';
            exit;
        }
        self::redirect(NewsletterI18n::requestLocale(), $subscriber !== null ? 'unsubscribed' : 'expired');
    }

    public static function issue(string $id): void
    {
        $locale = NewsletterI18n::requestLocale();
        $repo = NewsletterRepository::instance();
        $campaign = ctype_digit($id) ? $repo->campaign((int) $id) : null;
        $subscriber = is_string($_GET['t'] ?? null) ? $repo->subscriberByToken($_GET['t']) : null;
        // 4.4.6: Wer die Mail schon hat, sieht sie auch während des Versands und nach einem Stopp; das Archiv zeigt nur fertige Ausgaben.
        $public = $campaign !== null && $campaign['status'] === 'sent' && (int) $campaign['is_public'] === 1;
        $allowed = $public || ($campaign !== null && in_array($campaign['status'], ['sending', 'sent', 'cancelled'], true)
            && $subscriber !== null && self::received((int) $campaign['id'], (int) $subscriber['id']));
        if (!$allowed) {
            http_response_code(404);
            self::render('issue', NewsletterI18n::t('newsletter.public.not_found', $locale), ['locale' => $locale, 'campaign' => null, 'html' => '']);

            return;
        }
        header('X-Robots-Tag: ' . ($public ? 'index, follow' : 'noindex, nofollow'));
        // Aussehen wie beim Versand, auch wenn die Einstellung inzwischen ein anderes Layout nennt.
        NewsletterLayouts::usePage(NewsletterLayouts::design($campaign));
        $campaign['subject'] = NewsletterMailer::publicText((string) $campaign['subject'], $locale);
        self::render('issue', $campaign['subject'], [
            'locale' => $locale,
            'campaign' => $campaign,
            'html' => NewsletterMailer::renderWebVersion($campaign, $subscriber, $locale),
        ]);
    }

    public static function renderNavItem(string $context = 'desktop'): void
    {
        if (!NewsletterSettings::flag('show_nav_link')) {
            return;
        }
        $locale = NewsletterI18n::requestLocale();
        $label = NewsletterSettings::localized('nav_label', $locale) ?: 'Newsletter';
        echo \CMS\Services\FeatureHooks\Registry::navItem(NewsletterI18n::path('/newsletter', $locale), $label, self::isNewsletterRequest(), $context);
    }

    /** Liegt eine öffentliche Newsletter-Seite vor (Stylesheet laden)? */
    public static function isNewsletterRequest(): bool
    {
        $path = trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');

        return (bool) preg_match('#^(en/)?newsletter(/|$)#', $path);
    }

    // ── intern ──────────────────────────────────────────────────────────────

    private static function actionPage(string $locale, bool $valid, string $action, string $token): void
    {
        $title = NewsletterI18n::t('newsletter.public.' . $action . '_title', $locale);
        self::render('action', $title, [
            'locale' => $locale,
            'valid' => $valid,
            'action' => $action,
            'url' => NewsletterI18n::path('/newsletter/' . $action . '/' . rawurlencode(NewsletterRepository::normalizeToken($token)), $locale),
        ]);
    }

    /** @param array<string, mixed> $vars */
    private static function render(string $view, string $title, array $vars): void
    {
        header('Cache-Control: no-store, private');
        $theme = ThemeManager::instance();
        $theme->getHeader(['title' => $title]);
        $layout = NewsletterLayouts::pageKey();
        $newsletter = $vars + ['title' => $title, 'layout' => $layout, 'structure' => NewsletterLayouts::all()[$layout]['structure'], 'class' => NewsletterLayouts::classes($layout)];
        include self::viewPath($view);
        $theme->getFooter();
    }

    /** Vorlagen, die das aktive Theme selbst mitbringt (`newsletter/<name>.php`). @return list<string> */
    public static function themeTemplates(): array
    {
        return array_values(array_filter(['page', 'action', 'issue'], static fn (string $view): bool => self::viewPath($view) !== ABSPATH . 'views/newsletter/' . $view . '.php'));
    }

    private static function viewPath(string $view): string
    {
        try {
            $themeFile = rtrim(ThemeManager::instance()->getThemePath(), '/') . '/newsletter/' . $view . '.php';
            if (is_file($themeFile)) {
                return $themeFile;
            }
        } catch (\Throwable) {
        }

        return ABSPATH . 'views/newsletter/' . $view . '.php';
    }

    /**
     * Bestätigungsmail nach der Antwort versenden, wo der Server das erlaubt (FPM, LiteSpeed): Sonst verriete die Wartezeit auf den
     * Mailserver, ob die Adresse schon angemeldet ist. Der Versand läuft am Ende der Anfrage auch dann, wenn es das nicht erlaubt.
     *
     * @param array<string, mixed> $subscriber
     */
    private static function confirmAfterResponse(array $subscriber): void
    {
        register_shutdown_function(static function () use ($subscriber): void {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            ignore_user_abort(true);
            NewsletterMailer::sendConfirmation($subscriber);
        });
    }

    private static function redirect(string $locale, string $notice, string $returnTo = ''): never
    {
        // Auch intern übergebene Ziele laufen durch die Prüfung, bevor sie im Location-Header landen.
        $returnTo = self::safeReturn($returnTo);
        $base = $returnTo !== '' ? $returnTo : NewsletterI18n::path('/newsletter', $locale);
        $url = $base . (str_contains($base, '?') ? '&' : '?') . 'notice=' . rawurlencode($notice) . ($returnTo !== '' ? '#newsletter' : '');
        header('Location: ' . $url, true, 303);
        exit;
    }

    /** Nur Pfade dieser Website (für den Editor-Block), ohne Query und Fragment. */
    private static function safeReturn(mixed $path): string
    {
        $path = Security::safeLocalPath(is_string($path) ? trim($path) : '');

        return $path === '' ? '' : (string) strtok($path, '?#');
    }

    /**
     * Anmeldungen je IP (IPv6 je /64): höchstens RATE_MAX je RATE_WINDOW. Audit 4.3.6 CORE-16/RACE-03: atomar über
     * `Security::consumeDbRateLimit()` (erst eintragen, dann nachzählen) statt „Cache lesen, filtern, schreiben“, das parallele
     * Anfragen am Limit vorbei ließ.
     */
    public static function rateLimited(): bool
    {
        $ip = Security::getClientIp();
        if ($ip === '') {
            return false;
        }

        return !Security::consumeDbRateLimit($ip, self::RATE_ACTION, self::RATE_MAX, self::RATE_WINDOW);
    }

    private static function received(int $campaignId, int $subscriberId): bool
    {
        $db = \CMS\Database::instance();

        return (int) $db->get_var("SELECT COUNT(*) FROM {$db->getPrefix()}newsletter_sends WHERE campaign_id = ? AND subscriber_id = ? AND status = 'sent'", [$campaignId, $subscriberId]) > 0;
    }

    /**
     * Gleiche Datenschutz-Adresse wie bei den Formularen (Einstellungen → Formulare). '' = Text ohne Link (Audit 4.3.6,
     * REFS-18: kein Rückfall auf ein festes /datenschutz, das es nicht geben muss).
     */
    private static function privacyUrl(): string
    {
        try {
            return \CMS\Services\Forms\FormSettings::privacyUrl();
        } catch (\Throwable) {
            return '';
        }
    }
}
