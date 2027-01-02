<?php
declare(strict_types=1);

namespace CMS\Services\SEO {
    final class SeoSettingsStore
    {
        /** @param array<string, string> $values */
        public function __construct(private array $values)
        {
        }

        public function getSetting(string $key, string $default = ''): string
        {
            return $this->values[$key] ?? $default;
        }
    }
}

namespace {
    $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
    define('ABSPATH', $root . 'CMS' . DIRECTORY_SEPARATOR);
    require ABSPATH . 'core/Http/ReadOnlyMode.php';
    require ABSPATH . 'core/Services/SEO/SeoAnalyticsRenderer.php';

    use CMS\Services\SEO\SeoAnalyticsRenderer;
    use CMS\Services\SEO\SeoSettingsStore;

    /** @throws RuntimeException */
    function analyticsAssert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    function analyticsRenderer(array $settings): SeoAnalyticsRenderer
    {
        return new SeoAnalyticsRenderer(new SeoSettingsStore($settings));
    }

    // 1) Ohne Konfiguration keine Ausgabe und keine CSP-Erweiterung
    $empty = analyticsRenderer([]);
    analyticsAssert($empty->getAnalyticsHeadCode() === '', 'Ohne Anbieter darf kein Analytics-Code ausgegeben werden.');
    analyticsAssert($empty->getCspSources() === [], 'Ohne Anbieter darf die CSP nicht erweitert werden.');

    // 2) Gültige IDs → JSON-Konfiguration + externer Loader, kein Inline-Tracking-Code
    $renderer = analyticsRenderer([
        'analytics_ga4_id' => 'g-abc12345',
        'analytics_gtm_id' => 'GTM-XY12Z',
        'analytics_fb_pixel_id' => '123456789',
        'analytics_matomo_url' => 'https://stats.example.org/matomo',
        'analytics_matomo_site_id' => '3',
        'analytics_anonymize_ip' => '1',
    ]);
    $config = $renderer->getClientConfig();
    analyticsAssert(array_keys($config['providers']) === ['matomo', 'ga4', 'gtm', 'metaPixel'], 'Aktive Anbieter wurden nicht erkannt.');
    analyticsAssert($config['providers']['ga4']['id'] === 'G-ABC12345' && $config['providers']['ga4']['category'] === 'analytics', 'GA4 falsch normalisiert.');
    analyticsAssert($config['providers']['gtm']['category'] === 'marketing' && $config['providers']['metaPixel']['category'] === 'marketing', 'GTM/Pixel müssen die Marketing-Einwilligung verlangen.');
    $head = $renderer->getAnalyticsHeadCode();
    analyticsAssert(str_contains($head, 'id="cms-analytics-config"') && str_contains($head, 'js/cms-analytics.js'), 'Konfiguration oder Loader fehlen.');
    analyticsAssert(!str_contains($head, 'gtag(') && !str_contains($head, '_paq') && !str_contains($head, 'fbq('), 'Es darf kein Inline-Tracking-Code ausgegeben werden.');

    // 3) CSP nur für die konfigurierten Hosts
    $csp = $renderer->getCspSources();
    analyticsAssert(in_array('https://stats.example.org', $csp['script-src'], true), 'Matomo-Origin fehlt in script-src.');
    analyticsAssert(in_array('https://www.googletagmanager.com', $csp['script-src'], true) && in_array('https://connect.facebook.net', $csp['script-src'], true), 'Anbieter-Hosts fehlen in script-src.');
    analyticsAssert(!in_array("'unsafe-inline'", array_merge(...array_values($csp)), true), 'CSP darf nicht aufgeweicht werden.');

    // 4.4.2 (V50-29): Consent Mode nur mit einem Google-Anbieter, ab Werk an, abschaltbar
    analyticsAssert($config['consentMode'] === true, 'Consent Mode fehlt trotz GA4 und GTM.');
    analyticsAssert(analyticsRenderer(['analytics_matomo_url' => 'https://stats.example.org/'])->getClientConfig()['consentMode'] === false, 'Consent Mode ohne Google-Anbieter.');
    analyticsAssert(analyticsRenderer(['analytics_ga4_id' => 'G-ABC12345', 'analytics_consent_mode' => '0'])->getClientConfig()['consentMode'] === false, 'Consent Mode lässt sich nicht abschalten.');

    // 4) Manipulierte IDs/URLs werden verworfen
    $evil = analyticsRenderer([
        'analytics_ga4_id' => "G-ABC');alert(1);//",
        'analytics_gtm_id' => 'GTM-"><script>',
        'analytics_fb_pixel_id' => '12ab',
        'analytics_matomo_url' => 'http://insecure.example.org/',
    ]);
    analyticsAssert($evil->getClientConfig()['providers'] === [], 'Ungültige IDs oder unsichere Matomo-URL wurden akzeptiert.');
    analyticsAssert($evil->getAnalyticsHeadCode() === '', 'Für ungültige Konfiguration wurde Code ausgegeben.');

    // 5) Explizit deaktivierte Alt-Flags werden respektiert, Admin-Ausschluss greift
    $disabled = analyticsRenderer(['analytics_ga4_id' => 'G-ABC12345', 'analytics_ga4_enabled' => '0']);
    analyticsAssert($disabled->getClientConfig()['providers'] === [], 'Explizit deaktivierter Anbieter wurde geladen.');
    $_SESSION['user_role'] = 'admin';
    $excluded = analyticsRenderer(['analytics_ga4_id' => 'G-ABC12345', 'analytics_exclude_admins' => '1']);
    analyticsAssert($excluded->getAnalyticsHeadCode() === '' && $excluded->getCspSources() === [], 'Admin-Ausschluss greift nicht.');
    unset($_SESSION['user_role']);

    // 6) Audit 4.2.0 (AP-17.2), Quelltext: Boolesche Attribute mit `false` werden im Consent-Dialog nicht gesetzt
    //    (sonst sind optionale Kategorien vorausgewählt und gesperrt), und ein Widerruf stoppt laufende Anbieter.
    $consentJs = (string) file_get_contents(ABSPATH . 'assets/js/cookieconsent-init.js');
    analyticsAssert(preg_match('/value === null \|\| typeof value === \'undefined\' \|\| value === false\)\s*\{\s*return;/', $consentJs) === 1, 'cookieconsent-init.js setzt false-Attribute (checked/disabled).');
    $loaderJs = (string) file_get_contents(ABSPATH . 'assets/js/cms-analytics.js');
    analyticsAssert(str_contains($loaderJs, 'function revokeIfNeeded(') && str_contains($loaderJs, 'window.location.reload()'), 'cms-analytics.js behandelt den Widerruf nicht.');
    // AP-17.6: Impressum im Banner (der Banner verdeckt den Seitenfuß); Ziel ist die zugeordnete, veröffentlichte Seite.
    $consentService = (string) file_get_contents(ABSPATH . 'core/Services/CookieConsentService.php');
    analyticsAssert(str_contains($consentService, "'imprintUrl' => Legal\\LegalPageLinks::published()['imprint']['path'] ?? ''"), 'CookieConsentService übergibt kein imprintUrl an den Banner.');
    analyticsAssert(str_contains($consentJs, 'cfg.imprintUrl') && substr_count($consentJs, 'imprintLink()') >= 2, 'cookieconsent-init.js verlinkt das Impressum nicht in Banner und Dialog.');

    // 7) Audit 4.2.0 (AP-17.2), Browser (nur mit node und Playwright samt Chromium, sonst übersprungen): echtes Verhalten
    //    beider Skripte. Ohne Entscheidung keine Dritt-Anfrage, „Auswahl speichern“ ohne Änderung nur notwendige Cookies,
    //    Teilzustimmung lädt nur die gewählte Kategorie, Widerruf löscht die Cookies des laufenden Anbieters und lädt neu.
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    $probe = $node !== '' ? trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) : '';
    if ($probe !== 'ok') {
        echo "Hinweis: Browser-Prüfung übersprungen (node und Playwright mit Chromium nötig).\n";
    } else {
        $lines = [];
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/browser.cjs') . ' ' . escapeshellarg(rtrim(ABSPATH, '/\\')) . ' 2>&1', $lines, $exitCode);
        $browser = json_decode((string) end($lines), true);
        analyticsAssert($exitCode === 0 && is_array($browser), 'Browser-Prüfung fehlgeschlagen: ' . implode(' ', $lines));
        analyticsAssert($browser['ohne']['external'] === [] && $browser['ohne']['banner'] === true, 'Vor der Entscheidung: Dritt-Anfragen oder kein Banner.');
        // AP-17.6: Der Banner verdeckt den Seitenfuß; Impressum und Datenschutz stehen deshalb im Banner und im Dialog.
        analyticsAssert(($browser['banner_links'] ?? []) === ['/datenschutz', '/impressum'], 'Banner verlinkt nicht Datenschutz und Impressum: ' . json_encode($browser['banner_links'] ?? null));
        analyticsAssert(($browser['dialog_links'] ?? []) === ['/datenschutz', '/impressum'], 'Dialog verlinkt nicht Datenschutz und Impressum: ' . json_encode($browser['dialog_links'] ?? null));
        foreach ($browser['dialog'] as $box) {
            analyticsAssert($box['checked'] === false && $box['disabled'] === false, 'Kategorie ' . $box['slug'] . ' im Dialog vorausgewählt oder gesperrt.');
        }
        analyticsAssert($browser['speichern_ohne_aenderung']['cookie'] === ['necessary'] && $browser['speichern_ohne_aenderung']['external'] === [], '„Auswahl speichern“ ohne Änderung erteilt Einwilligungen.');
        analyticsAssert($browser['statistik_waehlbar'] === true && $browser['statistik']['cookie'] === ['necessary', 'analytics'], 'Kategorie „analytics“ nicht einzeln wählbar.');
        analyticsAssert($browser['statistik']['external'] === ['stats.example.org/matomo.js'], 'Teilzustimmung lädt andere Anbieter: ' . implode(', ', $browser['statistik']['external']));
        analyticsAssert($browser['widerruf']['cookie'] === ['necessary'] && $browser['widerruf']['neu_geladen'] === 1 && $browser['widerruf']['external'] === [], 'Widerruf lädt nicht neu oder lädt weiter Anbieter.');
        // 4.4.2 (V50-29): erst Vorgabe „denied“, dann der Stand der Einwilligung, dann Google. Ohne Einwilligung weder Skript noch dataLayer.
        $granted = static function (array $layer): array {
            $states = array_values(array_filter($layer, static fn (array $entry): bool => ($entry[0] ?? '') === 'consent'));

            return array_map(static fn (array $entry): array => [$entry[1], array_keys(array_filter($entry[2], static fn (string $state): bool => $state === 'granted'))], $states);
        };
        analyticsAssert($browser['cm_ohne'] === ['layer' => 'undefined', 'external' => []], 'Consent Mode wirkt schon vor der Einwilligung: ' . json_encode($browser['cm_ohne']));
        analyticsAssert($granted($browser['cm_statistik']['layer']) === [['default', ['security_storage']], ['update', ['analytics_storage', 'security_storage']]], 'Einwilligung in Statistik falsch gemeldet: ' . json_encode($browser['cm_statistik']['layer']));
        analyticsAssert(array_column($browser['cm_statistik']['layer'], 0) === ['consent', 'set', 'consent', 'js', 'config'] && $browser['cm_statistik']['layer'][1][2] === true, 'Consent-Stand muss vor GA4 stehen: ' . json_encode($browser['cm_statistik']['layer']));
        analyticsAssert($browser['cm_statistik']['external'] === ['www.googletagmanager.com/gtag/js'], 'Statistik lädt mehr als GA4.');
        $states = $granted($browser['cm_beides']['layer']);
        analyticsAssert(count($states) === 3 && $states[2] === ['update', ['analytics_storage', 'ad_storage', 'ad_user_data', 'ad_personalization', 'security_storage']], 'Erweiterte Einwilligung falsch gemeldet: ' . json_encode($states));
        analyticsAssert($browser['cm_beides']['external'] === ['www.googletagmanager.com/gtm.js'], 'Marketing lädt den Tag Manager nicht genau einmal.');
        analyticsAssert($granted($browser['cm_marketing']['layer'])[1] === ['update', ['ad_storage', 'ad_user_data', 'ad_personalization', 'security_storage']], 'Nur Marketing: Statistik muss „denied“ bleiben.');
        analyticsAssert($granted($browser['cm_aus']['layer']) === [], 'Abgeschalteter Consent Mode sendet trotzdem.');
        analyticsAssert(!in_array('_pk_id.1.abcd', $browser['widerruf']['cookies'], true) && in_array('eigenes', $browser['widerruf']['cookies'], true), 'Widerruf löscht die Matomo-Cookies nicht oder fremde Cookies mit.');
        // AP-16.3 (TMP-AP16-6): Ohne gespeicherte Entscheidung rief sich getUserPreferences() endlos selbst auf.
        analyticsAssert(($browser['ohne']['fehler'] ?? null) === [], 'Seitenfehler ohne Entscheidung: ' . json_encode($browser['ohne']['fehler'] ?? null, JSON_UNESCAPED_UNICODE));
        analyticsAssert(array_key_exists('prefs', $browser['ohne']) && $browser['ohne']['prefs'] === null, 'getUserPreferences() ohne Entscheidung liefert nicht null.');

        // 8) Audit 4.2.0 (AP-17 INFO-4, AP-16.3): Einbettungen mit Einwilligung unter erzwungener CSP mit Trusted Types.
        //    Platzhalter aus EmbedConsent; vor dem Klick keine Anfrage beim Anbieter, nach dem Klick genau ein iframe mit der
        //    datensparsamen Adresse, „künftig ohne Rückfrage“ setzt die Kategorie external_media, Widerruf entlädt.
        require_once ABSPATH . 'core/Services/EditorJs/EmbedProviders.php';
        require_once ABSPATH . 'core/Services/EditorJs/EmbedConsent.php';
        $embeds = [
            ['https://www.youtube.com/embed/aqz-KE-bpKQ?autoplay=1&start=30', 'Big Buck Bunny', 'Mit Untertitel'],
            ['https://player.vimeo.com/video/76979871', 'Vimeo-Test', ''],
            ['https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d2!2d8.5!3d47.9', 'Karte', ''],
        ];
        $placeholders = '';
        foreach ($embeds as [$url, $title, $caption]) {
            $resolved = \CMS\Services\EditorJs\EmbedConsent::resolve($url);
            analyticsAssert($resolved !== null, 'Freigegebene Einbettung abgelehnt: ' . $url);
            $placeholders .= \CMS\Services\EditorJs\EmbedConsent::placeholder($resolved, $url, $title, 640, 360, htmlspecialchars($caption));
        }
        $embedInput = tempnam(sys_get_temp_dir(), 'cms-embed-');
        file_put_contents($embedInput, json_encode([
            'frameSources' => \CMS\Services\EditorJs\EmbedProviders::frameSources(),
            'allowed' => \CMS\Services\EditorJs\EmbedProviders::allowedFrames(),
            'placeholders' => $placeholders,
            'control' => '<iframe src="https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ" title="Kontrolle"></iframe>',
        ]));
        $lines = [];
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/embed-browser.cjs') . ' ' . escapeshellarg(rtrim(ABSPATH, '/\\')) . ' ' . escapeshellarg($embedInput) . ' 2>&1', $lines, $exitCode);
        @unlink($embedInput);
        $embed = json_decode((string) end($lines), true);
        analyticsAssert($exitCode === 0 && is_array($embed), 'Browser-Prüfung Einbettungen fehlgeschlagen: ' . implode(' ', $lines));
        $clean = static function (array $step, string $label): void {
            analyticsAssert($step['violations'] === [] && $step['errors'] === [], $label . ': CSP-Meldung oder Seitenfehler: ' . json_encode([$step['violations'], $step['errors']], JSON_UNESCAPED_UNICODE));
        };
        $youtube = 'https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ?start=30';
        $all = [$youtube, 'https://player.vimeo.com/video/76979871?dnt=1', 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d2!2d8.5!3d47.9'];
        $srcs = static fn (array $step): array => array_map(static fn (array $f): string => (string) $f['src'], $step['frames']);
        $clean($embed['vorher'], 'Vor dem Klick');
        analyticsAssert($embed['vorher']['external'] === [] && $embed['vorher']['frames'] === [] && $embed['vorher']['placeholders'] === 3, 'Vor dem Klick: Anfrage beim Anbieter oder iframe: ' . json_encode($embed['vorher']));
        analyticsAssert($embed['vorher']['remember'] === 3 && $embed['vorher']['prefs'] === null, 'Vor dem Klick: Option „künftig ohne Rückfrage“ fehlt oder Einwilligung vorhanden.');
        $clean($embed['klick'], 'Nach dem Klick');
        analyticsAssert($embed['klick']['frames'] === [['src' => $youtube, 'via' => 'click']], 'Nach dem Klick: falsches iframe: ' . json_encode($embed['klick']['frames']));
        analyticsAssert(array_values(array_unique($embed['klick']['external'])) === ['www.youtube-nocookie.com/embed/aqz-KE-bpKQ'] && $embed['klick']['cookie'] === null, 'Nach dem Klick: andere Anfragen oder Einwilligung gespeichert: ' . json_encode($embed['klick']));
        analyticsAssert($embed['neu']['frames'] === [] && $embed['neu']['external'] === [], 'Klick ohne Einwilligung wirkt über das Neuladen hinaus.');
        $clean($embed['einwilligung'], 'Einwilligung');
        analyticsAssert($embed['einwilligung']['cookie'] === ['necessary', 'external_media'] && $srcs($embed['einwilligung']) === $all
            // Chromium wiederholt abgebrochene Rahmen-Navigationen unter Last gelegentlich; geprüft wird die Menge der Ziele.
            && array_values(array_unique($embed['einwilligung']['external'])) === ['player.vimeo.com/video/76979871', 'www.google.com/maps/embed', 'www.youtube-nocookie.com/embed/aqz-KE-bpKQ'], 'Einwilligung lädt nicht alle Einbettungen: ' . json_encode($embed['einwilligung']));
        $clean($embed['automatisch'], 'Mit Einwilligung neu geladen');
        analyticsAssert($srcs($embed['automatisch']) === $all, 'Mit Einwilligung werden die Einbettungen nicht automatisch geladen.');
        $clean($embed['widerruf'], 'Widerruf');
        analyticsAssert($embed['widerruf']['frames'] === [] && $embed['widerruf']['placeholders'] === 3 && $embed['widerruf']['cookie'] === ['necessary'], 'Widerruf entlädt die Einbettungen nicht: ' . json_encode($embed['widerruf']));
        // Kontrolle der Messung: ein iframe im Server-HTML lädt ohne Klick, die Zählung erfasst das.
        analyticsAssert(array_values(array_unique($embed['kontrolle']['external'])) === ['www.youtube-nocookie.com/embed/aqz-KE-bpKQ'], 'Kontrolle: Anfrage eines Server-iframes nicht erfasst.');
    }

    echo "Analytics consent loader tests passed.\n";
}
