<?php
/**
 * Audit 4.2.0 AP-17 (INFO-4, entschieden 13.12.2026): Einbettungen mit Einwilligung (Zwei-Klick-Lösung), ohne Browser.
 * Der Renderer gibt für YouTube, Vimeo und Google Maps nur einen Platzhalter aus, nie ein <iframe>; andere Dienste werden ein
 * Link. frame-src der CSP erlaubt genau die Hosts des Katalogs (seit 4.4.0 `EmbedProviders`; weitere Anbieter: TESTS/video). Das Verhalten im Browser prüft TESTS/analytics-consent (embed-browser.cjs).
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Services\EditorJs\EmbedConsent;
use CMS\Services\EditorJs\EmbedProviders;

T::run('Audit 4.2.0 AP-17 INFO-4: Freigabeliste der Einbettungen', static function (): void {
    $resolve = static fn (string $url): ?array => EmbedConsent::resolve($url);

    T::same(['provider' => 'youtube', 'src' => 'https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ'], $resolve('https://www.youtube.com/embed/aqz-KE-bpKQ'), 'YouTube wird auf youtube-nocookie.com umgestellt');
    T::same('https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ?start=30', $resolve('https://www.youtube.com/embed/aqz-KE-bpKQ?start=30&autoplay=1')['src'] ?? '', 'YouTube: nur start bleibt, andere Parameter fallen weg');
    T::same('https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ', $resolve('https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ?')['src'] ?? '', 'YouTube: Adresse aus dem Editor (youtube-nocookie, leere Abfrage)');
    T::same('https://player.vimeo.com/video/76979871?dnt=1', $resolve('https://player.vimeo.com/video/76979871?title=0&byline=0')['src'] ?? '', 'Vimeo erhält dnt=1');
    T::same('https://player.vimeo.com/video/76979871?h=abc123&dnt=1', $resolve('https://player.vimeo.com/video/76979871?h=abc123&dnt=0')['src'] ?? '', 'Vimeo: Freigabe-Hash bleibt, dnt immer 1');
    T::same('https://www.google.com/maps/embed?pb=!1m18!1m12!2d13.4', $resolve('https://www.google.com/maps/embed?pb=!1m18!1m12!2d13.4')['src'] ?? '', 'Google Maps über www.google.com/maps/embed');
    T::same('gmaps', $resolve('https://maps.google.com/maps/embed?pb=!1m2')['provider'] ?? '', 'maps.google.com wird auf www.google.com abgebildet');

    foreach ([
        'http://www.youtube.com/embed/aqz-KE-bpKQ' => 'ohne https',
        'https://www.youtube.com/watch?v=aqz-KE-bpKQ' => 'YouTube-Seite statt Einbettung',
        'https://www.youtube.com/embed/a"b<c>' => 'Sonderzeichen in der Kennung',
        'https://evil.example/embed/aqz-KE-bpKQ' => 'fremder Host',
        'https://www.youtube.com.evil.example/embed/aqz-KE-bpKQ' => 'Host mit Anhang',
        'https://user:pw@www.youtube.com/embed/aqz-KE-bpKQ' => 'Zugangsdaten in der Adresse',
        'https://www.youtube.com:8443/embed/aqz-KE-bpKQ' => 'eigener Port',
        'https://player.vimeo.com/video/abc' => 'Vimeo ohne Zahl',
        'https://www.google.com/search?q=x' => 'Google ohne Maps-Einbettung',
        'https://www.google.com/maps/embed?q=<script>' => 'Maps mit unzulässigen Zeichen',
        'https://www.google.com/maps/embed' => 'Maps ohne Abfrage',
        'https://codepen.io/team/codepen/embed/PNaGbb' => 'CodePen',
        'javascript:alert(1)' => 'javascript:',
    ] as $url => $label) {
        T::same(null, $resolve($url), 'abgelehnt: ' . $label);
    }
});

T::run('Audit 4.2.0 AP-17 INFO-4: Renderer gibt Platzhalter statt iframe aus', static function (): void {
    EmbedConsent::resetRendered();
    $renderer = \CMS\Services\EditorJsRenderer::getInstance();
    $html = $renderer->render(['blocks' => [
        ['type' => 'embed', 'data' => ['service' => 'youtube', 'source' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'embed' => 'https://www.youtube.com/embed/aqz-KE-bpKQ', 'width' => 640, 'height' => 360, 'caption' => 'Video <b>mit</b> "Titel"']],
        ['type' => 'embed', 'data' => ['service' => 'vimeo', 'source' => 'https://vimeo.com/76979871', 'embed' => 'https://player.vimeo.com/video/76979871?title=0&byline=0']],
        ['type' => 'embed', 'data' => ['service' => 'gmaps', 'source' => 'https://www.google.com/maps/place/Berlin', 'embed' => 'https://www.google.com/maps/embed?pb=!1m18!1m12']],
    ]]);

    T::check(!str_contains($html, '<iframe'), 'kein <iframe> in der Server-Ausgabe');
    T::same(3, substr_count($html, 'data-cms-embed-load'), 'drei Platzhalter mit Schaltfläche');
    T::check(str_contains($html, 'data-cms-embed-src="https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ"'), 'YouTube-Platzhalter mit youtube-nocookie.com');
    T::check(str_contains($html, 'data-cms-embed-src="https://player.vimeo.com/video/76979871?dnt=1"'), 'Vimeo-Platzhalter mit dnt=1');
    T::check(str_contains($html, 'data-cms-embed-src="https://www.google.com/maps/embed?pb=!1m18!1m12"'), 'Maps-Platzhalter');
    T::check(str_contains($html, 'data-cms-embed-service="youtube"') && str_contains($html, 'data-cms-embed-service="vimeo"') && str_contains($html, 'data-cms-embed-service="google_maps"'), 'Dienst-Slugs wie im Cookie-Manager (youtube, vimeo, google_maps)');
    T::check(str_contains($html, 'data-cms-embed-title="Video mit &quot;Titel&quot;"'), 'Titel ohne Tags und maskiert');
    T::check(str_contains($html, 'href="https://www.youtube.com/watch?v=aqz-KE-bpKQ"') && str_contains($html, 'rel="noopener noreferrer"'), 'Link zum Anbieter als Ausweg ohne Skript');
    T::check(!preg_match('/\sstyle\s*=/', $html), 'keine style-Attribute (CSP style-src-attr)');
    T::check(EmbedConsent::hasRendered(), 'Renderer meldet Platzhalter (Bootstrap lädt dann das Skript)');

    EmbedConsent::resetRendered();
    $other = $renderer->render(['blocks' => [
        ['type' => 'embed', 'data' => ['service' => 'codepen', 'source' => 'https://codepen.io/team/codepen/pen/PNaGbb', 'embed' => 'https://codepen.io/team/codepen/embed/PNaGbb?height=300']],
        ['type' => 'embed', 'data' => ['service' => 'youtube', 'source' => 'https://www.youtube.com/watch?v=x', 'embed' => 'https://www.youtube.com/embed/x"><script>']],
    ]]);
    T::check(!str_contains($other, '<iframe') && substr_count($other, 'editorjs-embed--link-only') === 2, 'nicht freigegebene oder ungültige Einbettung wird ein Link');
    T::check(!EmbedConsent::hasRendered(), 'ohne Platzhalter kein Skript');

    $raw = $renderer->render(['blocks' => [
        ['type' => 'raw', 'data' => ['html' => '<p>Text</p><iframe src="https://www.youtube.com/embed/aqz-KE-bpKQ" width="560" height="315" title="Roh"></iframe><iframe src="https://example.org/frame"></iframe>']],
    ]]);
    T::check(!str_contains($raw, 'youtube.com/embed') && str_contains($raw, 'data-cms-embed-src="https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ"'), 'HTML-Block: iframe eines freigegebenen Anbieters wird Platzhalter');
    T::check(str_contains($raw, '<iframe src="https://example.org/frame"'), 'HTML-Block: anderes iframe bleibt (die CSP blockiert es wie bisher)');
});

T::run('Audit 4.2.0 AP-17 INFO-4: frame-src, Skript und Consent-Kategorie', static function (): void {
    $security = (new ReflectionClass(\CMS\Security::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(\CMS\Security::class, 'getBaseCspDirectives');
    $directives = (array) $method->invoke($security, 'testnonce', false);
    $frame = array_values(array_filter($directives, static fn (string $d): bool => str_starts_with($d, 'frame-src ')));
    T::same(["frame-src 'self' https://www.youtube-nocookie.com https://player.vimeo.com https://www.google.com https://geo.dailymotion.com https://player.twitch.tv https://clips.twitch.tv https://fast.wistia.net https://www.loom.com https://www.tiktok.com https://www.facebook.com"], $frame, 'frame-src genau eigene Website und die Anbieter des Katalogs');
    T::check(in_array("default-src 'self'", $directives, true), "default-src bleibt 'self'");

    $js = (string) file_get_contents(ABSPATH . 'assets/js/cms-embed-consent.js');
    $code = (string) preg_replace('#/\*.*?\*/|(?<![:\'"])//[^\n]*#s', '', $js);
    foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'srcdoc', 'eval(', 'new Function', 'createContextualFragment'] as $sink) {
        T::check(!str_contains($code, $sink), 'cms-embed-consent.js ohne HTML-/Skript-Senke: ' . $sink);
    }
    T::check(str_contains($js, 'data-cms-embed-allowed') && !str_contains($code, 'youtube') && !str_contains($code, 'vimeo'), 'Skript liest die Freigabeliste vom Server und führt keine eigene');
    T::same(EmbedProviders::frameSources(), array_column(EmbedProviders::allowedFrames(), 0), 'Freigabeliste und frame-src nennen dieselben Hosts');
    T::check(str_contains($js, "var CATEGORY = 'external_media';") && str_contains($js, "'cms-cookie-consent-change'"), 'Skript folgt der Kategorie external_media und reagiert auf Widerruf');

    $bootstrap = (string) file_get_contents(ABSPATH . 'core/Bootstrap.php');
    T::check(str_contains($bootstrap, "Services\\EditorJs\\EmbedConsent::hasRendered()") && str_contains($bootstrap, 'EmbedConsent::scriptTag()'), 'Bootstrap lädt das Skript nur bei Platzhaltern');

    $consent = (string) file_get_contents(ABSPATH . 'core/Services/CookieConsentService.php');
    T::check(str_contains($consent, "'external_media' => ['enabled' => false, 'readOnly' => false, 'services' => []]"), 'Consent-Banner kennt external_media auch ohne Tabellen des Cookie-Managers');
    $manager = (string) file_get_contents(ABSPATH . 'admin/modules/legal/CookieManagerModule.php');
    T::check(str_contains($manager, "'slug' => 'external_media'"), 'Cookie-Manager legt die Kategorie external_media an');
    T::check(str_contains($manager, '...EmbedProviders::COOKIE_SERVICES'), 'Cookie-Manager übernimmt die Dienste des Katalogs');
    foreach (EmbedProviders::CATALOG as $provider) {
        T::same('external_media', EmbedProviders::COOKIE_SERVICES[$provider['service']]['category_slug'] ?? '', 'Dienst im Cookie-Manager vorhanden: ' . $provider['service']);
    }
});
