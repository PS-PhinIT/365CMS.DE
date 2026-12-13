<?php
/**
 * Rendert die Download-Partials mit Beispieldaten (ohne Datenbank) für den Browser-Test.
 *
 *   php render-partials.php block '<Blockdaten als JSON>'   HTML eines Blocks (Daten laufen durch sanitizeBlock)
 *   php render-partials.php page                             HTML-Seite mit allen vier Templates
 *   php render-partials.php timeline '<Blockdaten als JSON>' HTML einer Zeitleiste (Editor-Vorschau)
 *   php render-partials.php timeline-page                    HTML-Seite mit den drei Zeitleisten-Layouts (Frontend)
 *   php render-partials.php incidents '<Blockdaten als JSON>' HTML einer Vorfallsanzeige (Editor-Vorschau)
 *   php render-partials.php incidents-page                   HTML-Seite mit den drei Layouts der Vorfallsanzeige (Frontend)
 */

declare(strict_types=1);

use CMS\Services\Downloads\DownloadRenderer;
use CMS\Services\Downloads\DownloadSettings;

define('ABSPATH', dirname(__DIR__, 3) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
require ABSPATH . 'includes/functions/escaping.php';

/** Übersetzung direkt aus der deutschen Sprachdatei (Zeilenformat `"schlüssel": "text"`). */
function __(string $key): string
{
    static $map = null;
    if ($map === null) {
        $map = [];
        preg_match_all('/^\s*"([^"]+)":\s*"((?:[^"\\\\]|\\\\.)*)"\s*$/m', (string) file_get_contents(ABSPATH . 'lang/de.yaml'), $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $map[$match[1]] = stripcslashes($match[2]);
        }
    }

    return $map[$key] ?? $key;
}

/**
 * @param array<string,mixed> $options
 * @return array<string,mixed>
 */
function sampleModel(int $id, array $options): array
{
    $samples = [
        11 => ['Benutzerhandbuch', 'benutzerhandbuch', 'pdf', 'document', 'benutzerhandbuch-2.1.pdf', '2.1', '1,4 MB', 'Alle Funktionen des Systems Schritt für Schritt erklärt.'],
        12 => ['Installationspaket', 'installationspaket', 'zip', 'archive', '365cms-4.0.0.zip', '4.0.0', '18,2 MB', 'Vollständiges Paket für die Neuinstallation.'],
    ];
    [$title, $slug, $ext, $group, $file, $version, $size, $summary] = $samples[$id] ?? ['Hochgeladene Datei', 'hochgeladene-datei', 'pdf', 'document', 'datei.pdf', '1.0', '1 KB', ''];
    $title = (string) ($options['titleOverride'] ?? '') !== '' ? (string) $options['titleOverride'] : $title;
    $known = ['plattform' => ['Plattform', 'Windows'], 'sprache' => ['Sprache', 'Deutsch'], 'lizenznummer' => ['Lizenznummer', 'AB-123']];
    $properties = [];
    foreach ((array) ($options['showProperties'] ?? []) as $key) {
        if (isset($known[$key])) {
            $properties[] = ['key' => $key, 'label' => $known[$key][0], 'type' => 'text', 'value' => $known[$key][1], 'url' => ''];
        }
    }
    $button = (string) ($options['buttonLabel'] ?? '') !== '' ? (string) $options['buttonLabel'] : __('downloads.button.download');

    return [
        'id' => $id, 'title' => $title, 'slug' => $slug, 'summary' => $summary, 'category' => 'Handbücher', 'category_url' => '/downloads/category/handbuecher',
        'ext' => $ext, 'ext_label' => strtoupper($ext), 'file_group' => $group, 'file_name' => $file, 'is_external' => false,
        'version' => $version, 'version_pinned' => false, 'release_date' => '2026-11-02', 'release_date_label' => '02.11.2026',
        'size' => 1468006, 'size_label' => $size, 'count' => 128, 'count_label' => '128',
        'sha256' => str_repeat('a1b2c3d4', 8), 'changelog' => 'Kapitel „Downloads“ ergänzt.', 'changelog_excerpt' => 'Kapitel „Downloads“ ergänzt.',
        'requirements' => 'PHP 8.4', 'license' => 'MIT', 'author' => '', 'is_signed' => false, 'signature_info' => '', 'cover_url' => '',
        'external_links' => [], 'properties' => $properties, 'url' => '/download/' . $slug, 'track_source' => false,
        'locked' => false, 'lock_state' => '', 'lock_message' => '', 'login_url' => '', 'single_url' => '/downloads/' . $slug,
        'button_label' => $button, 'aria_label' => sprintf(__('downloads.aria.download'), $title, $file, $size),
        'badge' => 'new', 'badge_label' => __('downloads.badge.new'), 'status' => 'published', 'mode' => 'preview',
    ];
}

/**
 * @param array<string,mixed> $data
 */
function renderBlock(array $data): string
{
    $block = DownloadRenderer::sanitizeBlock($data);
    $downloads = array_map(static fn (int $id): array => sampleModel($id, $block['options']), $block['downloadIds']);
    if ($downloads === []) {
        return '';
    }
    $options = $block['options'];
    $template = $block['template'];
    $download = $downloads[0];
    $mode = 'preview';
    ob_start();
    include ABSPATH . 'views/partials/download/' . $template . '.php';

    return (string) ob_get_clean();
}

if (($argv[1] ?? '') === 'timeline') {
    echo \CMS\Services\Timeline\TimelineBlock::render((array) json_decode((string) ($argv[2] ?? '{}'), true), [], ['mode' => 'preview']);
    exit;
}

if (($argv[1] ?? '') === 'incidents') {
    echo \CMS\Services\Incident\IncidentBlock::render((array) json_decode((string) ($argv[2] ?? '{}'), true), [], ['mode' => 'preview']);
    exit;
}

if (($argv[1] ?? '') === 'incidents-page') {
    $incidents = [
        ['title' => 'Exchange Online: verzögerte Zustellung', 'start' => '2026-12-13T08:30', 'end' => '2026-12-13T11:45', 'status' => 'resolved', 'type' => 'outage', 'severity' => 'high', 'environment' => 'cloud',
            'services' => ['Exchange Online', 'Outlook im Web'], 'regions' => 'EU', 'reference' => 'EX123456',
            'impact' => 'E-Mails kamen mit bis zu <b>3 Stunden</b> Verzögerung an.', 'causeVendor' => 'Fehlerhafte Konfigurationsänderung an der Transportinfrastruktur.',
            'workaround' => 'Keiner nötig; die Warteschlangen wurden abgearbeitet.', 'links' => [['label' => 'Statusseite', 'url' => 'https://status.example.org']],
            'updates' => [['time' => '2026-12-13T09:05', 'status' => 'identified', 'text' => 'Ursache gefunden, Rücknahme läuft.'], ['time' => '2026-12-13T11:45', 'status' => 'resolved', 'text' => 'Alle Nachrichten zugestellt.']]],
        ['title' => 'Exchange Server: Remotecodeausführung', 'start' => '2026-12-10', 'status' => 'identified', 'type' => 'vulnerability', 'severity' => 'critical', 'environment' => 'onprem',
            'services' => ['Exchange Server 2019', 'Exchange Server SE'], 'cves' => ['CVE-2026-21345'], 'cvss' => '9.8', 'cvssVector' => 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H', 'exploited' => true,
            'authority' => 'BSI', 'causeAuthority' => 'IT-Sicherheitswarnung, Bedrohungslage <b>2 / Orange</b>.', 'causeVendor' => 'Fehlende Prüfung serialisierter Daten.', 'fixedIn' => 'SU Dezember 2026',
            'links' => [['label' => 'Advisory', 'url' => 'https://msrc.example.org/CVE-2026-21345']]],
        ['title' => 'Teams: geplante Wartung', 'start' => '2026-12-20T22:00', 'end' => '2026-12-21T02:00', 'status' => 'scheduled', 'type' => 'maintenance', 'severity' => 'info', 'environment' => 'cloud', 'services' => ['Microsoft Teams']],
        ['title' => 'Entra ID: Anmeldungen langsam', 'start' => '2026-07-14T07:10', 'end' => '2026-07-14T07:55', 'status' => 'resolved', 'type' => 'degradation', 'severity' => 'medium', 'environment' => 'hybrid', 'services' => ['Entra ID', 'Entra Connect']],
    ];
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Vorfallsanzeige</title>'
        . '<link rel="stylesheet" href="/assets/css/editorjs-content.css"><link rel="stylesheet" href="/assets/css/incidents.css">'
        . '<style>body{font-family:system-ui,sans-serif;background:#f7f6f2;color:#1a1a18;max-width:1040px;margin:0 auto;padding:2rem 1rem}h2.demo{font-size:.85rem;text-transform:uppercase;letter-spacing:.08em;color:#6b6b65;margin:3rem 0 0}</style></head><body>';
    foreach (['timeline', 'compact', 'cards'] as $layout) {
        echo '<h2 class="demo" data-demo="' . $layout . '">' . $layout . '</h2>';
        echo \CMS\Services\Incident\IncidentBlock::render(['title' => 'Störungen und Sicherheitsmeldungen', 'provider' => 'Microsoft 365', 'layout' => $layout, 'items' => $incidents]);
    }
    echo '<script src="/assets/js/incidents.js" defer></script></body></html>';
    exit;
}

if (($argv[1] ?? '') === 'timeline-page') {
    $entries = [
        ['year' => '2016', 'month' => 4, 'title' => 'Gründung in Freiburg', 'text' => 'Zwei Admins, ein Keller, <b>eine Idee</b>: Microsoft 365 verständlich machen.', 'media' => ['type' => 'image', 'url' => '/uploads/demo-1.svg', 'alt' => 'Erstes Büro', 'caption' => 'Das erste Büro']],
        ['year' => '2018', 'title' => 'Erstes Kundenprojekt', 'text' => 'Migration von 400 Postfächern nach Exchange Online.'],
        ['year' => '2020', 'month' => 3, 'title' => 'Remote first', 'text' => 'Das ganze Team arbeitet verteilt.<br>Teams wird zur Zentrale.', 'highlight' => true, 'media' => ['type' => 'image', 'url' => '/uploads/demo-2.svg', 'alt' => 'Videokonferenz']],
        ['label' => 'Sommer 2023', 'year' => '2023', 'title' => '365CMS 1.0', 'text' => 'Das eigene CMS geht live.', 'link' => '/ueber-uns', 'media' => ['type' => 'image', 'url' => '/uploads/demo-1.svg', 'alt' => 'Startseite']],
        ['year' => '2026', 'month' => 12, 'title' => 'Zeitleiste im Editor', 'text' => 'Bis zu 25 Einträge mit Text und Medien.', 'media' => ['type' => 'image', 'url' => '/uploads/demo-3.svg', 'alt' => 'Zeitleiste']],
        ['year' => '2028', 'title' => 'Eigene Cloud-Region', 'text' => 'Geplant: Hosting in einem deutschen Rechenzentrum.', 'outlook' => true],
    ];
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Zeitleiste</title>'
        . '<link rel="stylesheet" href="/assets/css/editorjs-content.css"><link rel="stylesheet" href="/assets/css/timeline.css">'
        . '<style>:root{--accent:#c0862a;--accent-text:#8f5f15;--ink:#1a1a18;--ink-muted:#6b6b65;--surface:#fff;--surface-tint:#f2f1ec;--rule:#e2e0d8}'
        . 'body{font-family:system-ui,sans-serif;background:#f7f6f2;color:#1a1a18;max-width:1040px;margin:0 auto;padding:2rem 1rem 60vh}h2.demo{font-size:.85rem;text-transform:uppercase;letter-spacing:.08em;color:#6b6b65;margin:4rem 0 0}</style></head><body>';
    $only = (string) ($argv[2] ?? '');
    foreach ([['alternating', 'theme'], ['left', 'violet'], ['horizontal', 'blue'], ['compact', 'green'], ['cards', 'theme'], ['story', 'red']] as [$layout, $accent]) {
        if ($only !== '' && $only !== $layout) {
            continue;
        }
        echo '<h2 class="demo" data-demo="' . $layout . '">' . $layout . '</h2>';
        echo \CMS\Services\Timeline\TimelineBlock::render(['title' => 'Unsere Geschichte', 'layout' => $layout, 'accent' => $accent, 'items' => $entries]);
    }
    echo '<script src="/assets/js/timeline.js" defer></script></body></html>';
    exit;
}

if (($argv[1] ?? '') === 'block') {
    echo renderBlock((array) json_decode((string) ($argv[2] ?? '{}'), true));
    exit;
}

echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Download-Layouts</title><link rel="stylesheet" href="/assets/css/downloads.css">'
    . '<style>body{font-family:system-ui,sans-serif;max-width:760px;margin:2rem auto;padding:0 1rem;color:#1f2933}h2{font-size:1rem;margin:2rem 0 0;color:#5b6472}</style></head><body>';
foreach (DownloadSettings::TEMPLATES as $template) {
    echo '<section data-template="' . $template . '"><h2>' . esc_html(__('downloads.template.' . $template)) . ' (' . $template . ')</h2>';
    if ($template === 'button') {
        echo '<p>Das aktuelle Handbuch steht hier bereit:</p>';
    }
    echo renderBlock(['downloadIds' => $template === 'compact' ? [11, 12] : [11], 'template' => $template, 'options' => ['showProperties' => ['plattform', 'sprache']]]);
    echo '</section>';
}
echo '</body></html>';
