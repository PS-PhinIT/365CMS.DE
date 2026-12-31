<?php
/**
 * Editor.js-Block „Vorfallsanzeige“ (`incidents`): Zeitstrahl für Störungen, Ausfälle, Sicherheitsvorfälle,
 * Sicherheitslücken, Wartungen und Updates eines Anbieters (Cloud, On-Premises, hybrid).
 *
 * Daten:
 * ```
 * {
 *   "title": "Störungen Microsoft 365",       // optional, reiner Text
 *   "provider": "Microsoft",                 // optional: Anbieter / Hersteller
 *   "layout": "timeline",                    // timeline | compact | cards
 *   "order": "desc",                         // desc (neueste zuerst) | asc | manual (Reihenfolge im Editor)
 *   "timezone": "Europe/Berlin",             // Europe/Berlin | UTC: Zeitzone der eingegebenen Zeiten
 *   "showFilter": true,                      // Filter nach Schweregrad, Art und Status im Frontend
 *   "items": [{
 *     "title": "Exchange Online: Verzögerte Zustellung",
 *     "start": "2026-12-13T08:30", "end": "2026-12-13T11:45",   // „end“ leer = andauernd bzw. offen
 *     "status": "resolved",                  // investigating | identified | monitoring | resolved | scheduled
 *     "type": "outage",                      // outage | degradation | security | vulnerability | dataBreach |
 *                                            // maintenance | update | change | other
 *     "severity": "high",                    // critical | high | medium | low | info
 *     "environment": "cloud",                // "" | cloud | onprem | hybrid
 *     "services": ["Exchange Online", "Outlook"],
 *     "regions": "EU, Nordamerika",
 *     "reference": "EX123456",               // Kennung des Anbieters (Meldung, KB-Artikel)
 *     "impact": "Inline-<b>HTML</b>",        // Auswirkung
 *     "causeVendor": "…",                    // Ursache laut Hersteller
 *     "authority": "BSI",                    // Behörde (BSI, CISA, ENISA …)
 *     "causeAuthority": "…",                 // Ursache / Bewertung laut Behörde
 *     "workaround": "…",                     // Workaround / Maßnahmen
 *     "cves": ["CVE-2026-12345"],
 *     "cvss": "9.8", "cvssVector": "CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H",
 *     "exploited": false,                    // wird aktiv ausgenutzt
 *     "fixedIn": "Build 15.2.1544.14",       // behoben in Version / Patch
 *     "links": [{ "label": "Statusseite", "url": "https://…" }],
 *     "updates": [{ "time": "2026-12-13T09:10", "status": "identified", "text": "…" }]   // Verlauf
 *   }]
 * }
 * ```
 *
 * Im Frontend entsteht eine semantische Liste (`<ol>`, `<time datetime>` mit Zeitzonen-Offset, `<dl>` für die
 * Angaben, `<details>` für den Verlauf). Filter und Zähler ergänzt `assets/js/incidents.js`; ohne JavaScript bleibt
 * die Liste vollständig lesbar. Darstellung ausschließlich über Klassen (CSP: keine style-Attribute).
 *
 * @package CMSv2\Core\Services\Incident
 */

declare(strict_types=1);

namespace CMS\Services\Incident;

use CMS\Services\EditorJs\EditorJsHtmlSanitizer;

if (!defined('ABSPATH')) {
    exit;
}

final class IncidentBlock
{
    public const TYPE = 'incidents';
    public const SCRIPT = 'js/editor-blocks/incident-block.js';
    public const MAX_ITEMS = 50;
    public const MAX_UPDATES = 20;
    public const MAX_LINKS = 6;
    public const MAX_SERVICES = 20;
    public const MAX_CVES = 20;

    public const LAYOUTS = ['timeline', 'compact', 'cards'];
    public const ORDERS = ['desc', 'asc', 'manual'];
    public const TIMEZONES = ['Europe/Berlin', 'UTC'];
    public const STATUSES = ['investigating', 'identified', 'monitoring', 'resolved', 'scheduled'];
    public const TYPES = ['outage', 'degradation', 'security', 'vulnerability', 'dataBreach', 'maintenance', 'update', 'change', 'other'];
    public const SEVERITIES = ['critical', 'high', 'medium', 'low', 'info'];
    public const ENVIRONMENTS = ['', 'cloud', 'onprem', 'hybrid'];

    private const MAX_TITLE = 180;
    private const MAX_SHORT = 120;
    private const MAX_SERVICE = 80;
    private const MAX_TEXT = 4000;
    private const MAX_UPDATE_TEXT = 2000;

    /** Felder mit Inline-HTML (wie Absätze bereinigt). */
    private const RICH_FIELDS = ['impact', 'causeVendor', 'causeAuthority', 'workaround'];

    private const STRINGS = [
        'de' => [
            'region' => 'Vorfallsanzeige',
            'empty' => 'Die Vorfallsanzeige hat noch keine Einträge.',
            'provider' => 'Anbieter',
            'ongoing' => 'andauernd',
            'open' => 'offen',
            'duration' => 'Dauer',
            'from' => 'Beginn',
            'until' => 'Ende',
            'services' => 'Betroffene Dienste',
            'regions' => 'Regionen',
            'environment' => 'Betrieb',
            'reference' => 'Kennung des Anbieters',
            'impact' => 'Auswirkung',
            'causeVendor' => 'Ursache laut Hersteller',
            'causeAuthority' => 'Bewertung laut Behörde',
            'authority' => 'Behörde',
            'workaround' => 'Workaround / Maßnahmen',
            'cves' => 'CVE',
            'cvss' => 'CVSS',
            'fixedIn' => 'Behoben in',
            'links' => 'Weitere Informationen',
            'updates' => 'Verlauf',
            'exploited' => 'Aktiv ausgenutzt',
            'newTab' => '(öffnet in neuem Tab)',
            'days' => 'Tg.', 'hours' => 'Std.', 'minutes' => 'Min.',
            'status' => [
                'investigating' => 'Wird untersucht', 'identified' => 'Ursache erkannt', 'monitoring' => 'Behoben, wird beobachtet',
                'resolved' => 'Behoben', 'scheduled' => 'Geplant',
            ],
            'type' => [
                'outage' => 'Ausfall', 'degradation' => 'Beeinträchtigung', 'security' => 'Sicherheitsvorfall',
                'vulnerability' => 'Sicherheitslücke', 'dataBreach' => 'Datenschutzvorfall', 'maintenance' => 'Wartung',
                'update' => 'Update / Patch', 'change' => 'Änderung / Ankündigung', 'other' => 'Sonstiges',
            ],
            'severity' => ['critical' => 'Kritisch', 'high' => 'Hoch', 'medium' => 'Mittel', 'low' => 'Niedrig', 'info' => 'Information'],
            'env' => ['cloud' => 'Cloud', 'onprem' => 'On-Premises', 'hybrid' => 'Hybrid (Cloud und On-Premises)'],
            'cvssRating' => ['none' => 'keine', 'low' => 'niedrig', 'medium' => 'mittel', 'high' => 'hoch', 'critical' => 'kritisch'],
        ],
        'en' => [
            'region' => 'Incident timeline',
            'empty' => 'The incident timeline has no entries yet.',
            'provider' => 'Provider',
            'ongoing' => 'ongoing',
            'open' => 'open',
            'duration' => 'Duration',
            'from' => 'Start',
            'until' => 'End',
            'services' => 'Affected services',
            'regions' => 'Regions',
            'environment' => 'Deployment',
            'reference' => 'Provider reference',
            'impact' => 'Impact',
            'causeVendor' => 'Cause according to vendor',
            'causeAuthority' => 'Assessment by authority',
            'authority' => 'Authority',
            'workaround' => 'Workaround / actions',
            'cves' => 'CVE',
            'cvss' => 'CVSS',
            'fixedIn' => 'Fixed in',
            'links' => 'More information',
            'updates' => 'History',
            'exploited' => 'Actively exploited',
            'newTab' => '(opens in a new tab)',
            'days' => 'd', 'hours' => 'h', 'minutes' => 'min',
            'status' => [
                'investigating' => 'Investigating', 'identified' => 'Identified', 'monitoring' => 'Fixed, monitoring',
                'resolved' => 'Resolved', 'scheduled' => 'Scheduled',
            ],
            'type' => [
                'outage' => 'Outage', 'degradation' => 'Degradation', 'security' => 'Security incident',
                'vulnerability' => 'Vulnerability', 'dataBreach' => 'Data breach', 'maintenance' => 'Maintenance',
                'update' => 'Update / patch', 'change' => 'Change / announcement', 'other' => 'Other',
            ],
            'severity' => ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low', 'info' => 'Information'],
            'env' => ['cloud' => 'Cloud', 'onprem' => 'On-premises', 'hybrid' => 'Hybrid (cloud and on-premises)'],
            'cvssRating' => ['none' => 'none', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'critical' => 'critical'],
        ],
    ];

    private static int $instances = 0;
    private static bool $assetsNeeded = false;

    /**
     * @param array<string, mixed> $data
     * @return array{title: string, provider: string, layout: string, order: string, timezone: string, showFilter: bool, items: list<array<string, mixed>>}
     */
    public static function sanitize(array $data): array
    {
        $items = [];
        foreach (is_array($data['items'] ?? null) ? array_values($data['items']) : [] as $item) {
            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
            if (!is_array($item)) {
                continue;
            }
            $clean = self::sanitizeItem($item);
            if ($clean !== null) {
                $items[] = $clean;
            }
        }

        return [
            'title' => self::plain($data['title'] ?? '', self::MAX_TITLE),
            'provider' => self::plain($data['provider'] ?? '', self::MAX_SHORT),
            'layout' => self::choice($data['layout'] ?? null, self::LAYOUTS, 'timeline'),
            'order' => self::choice($data['order'] ?? null, self::ORDERS, 'desc'),
            'timezone' => self::choice($data['timezone'] ?? null, self::TIMEZONES, 'Europe/Berlin'),
            'showFilter' => array_key_exists('showFilter', $data) ? self::flag($data['showFilter']) : true,
            'items' => $items,
        ];
    }

    /**
     * Angaben für den Vergleich zweier Fassungen (4.5.0): Auswahlwerte so, wie sie auf der Website stehen, Beginn und „Aktiv ausgenutzt“ als Text.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function readable(array $data): array
    {
        $text = self::STRINGS['de'];
        $data['items'] = array_map(static function (mixed $item) use ($text): mixed {
            if (!is_array($item)) {
                return $item;
            }
            foreach (['type' => 'type', 'status' => 'status', 'severity' => 'severity', 'environment' => 'env'] as $field => $labels) {
                $value = $item[$field] ?? '';
                $item[$field] = is_string($value) ? $text[$labels][$value] ?? $value : '';
            }
            // „start“ und „type“ gelten in anderen Blöcken als Einstellung.
            $shown = ['kind' => $item['type'], 'begin' => $item['start'] ?? '', 'exploited' => self::flag($item['exploited'] ?? false) ? $text['exploited'] : ''];

            return $shown + array_diff_key($item, ['type' => 1, 'start' => 1]);
        }, is_array($data['items'] ?? null) ? $data['items'] : []);

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $tunes
     * @param array{mode?: string} $context
     */
    public static function render(array $data, array $tunes = [], array $context = []): string
    {
        $data = self::sanitize($data);
        $preview = ($context['mode'] ?? 'frontend') === 'preview';
        $lang = self::language();
        $t = self::STRINGS[$lang];

        if ($data['items'] === []) {
            return $preview ? '<div class="cms-incidents-notice" role="note">' . self::esc($t['empty']) . '</div>' : '';
        }

        self::$assetsNeeded = true;
        $uid = 'cms-incidents-' . (++self::$instances);
        $items = self::ordered($data['items'], $data['order'], $data['timezone']);
        $classes = ['cms-incidents', 'cms-incidents--' . $data['layout']];
        if ($preview) {
            $classes[] = 'cms-incidents--preview';
        }

        $labelAttr = $data['title'] !== ''
            ? ' aria-labelledby="' . $uid . '-title"'
            : ' aria-label="' . self::esc($t['region'] . ($data['provider'] !== '' ? ': ' . $data['provider'] : '')) . '"';

        $html = '<section class="editorjs-block ' . implode(' ', $classes) . '" id="' . $uid . '"'
            . ' data-cms-incidents="' . $data['layout'] . '"'
            . ($data['showFilter'] && count($items) > 1 ? ' data-cms-incidents-filter="1"' : '')
            . $labelAttr . '>';

        if ($data['title'] !== '' || $data['provider'] !== '') {
            $html .= '<header class="cms-incidents__header">';
            if ($data['title'] !== '') {
                $html .= '<h3 class="cms-incidents__title" id="' . $uid . '-title">' . self::esc($data['title']) . '</h3>';
            }
            if ($data['provider'] !== '') {
                $html .= '<p class="cms-incidents__provider"><span class="cms-incidents__provider-label">' . self::esc($t['provider']) . ':</span> '
                    . self::esc($data['provider']) . '</p>';
            }
            $html .= '</header>';
        }

        $html .= '<ol class="cms-incidents__list">';
        foreach ($items as $index => $item) {
            $html .= self::renderItem($item, $uid . '-' . ($index + 1), $data['timezone'], $lang);
        }

        return $html . '</ol></section>';
    }

    /** Ob auf dieser Seite eine Vorfallsanzeige gerendert wurde (Frontend-Assets nur dann laden). */
    public static function assetsNeeded(): bool
    {
        return self::$assetsNeeded;
    }

    /**
     * Normalisiert eine Zeitangabe auf „YYYY-MM-DDTHH:MM“ bzw. „YYYY-MM-DD“ (ohne Uhrzeit); leer bei ungültigem Datum.
     */
    public static function normalizeDateTime(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?)?$/', $value, $m) !== 1) {
            return '';
        }
        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($year < 1970 || $year > 2200 || !checkdate($month, $day, $year)) {
            return '';
        }
        $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
        if (!isset($m[4]) || $m[4] === '') {
            return $date;
        }
        $hour = (int) $m[4];
        $minute = (int) $m[5];
        if ($hour > 23 || $minute > 59) {
            return $date;
        }

        return sprintf('%sT%02d:%02d', $date, $hour, $minute);
    }

    /** Dauer zwischen zwei normalisierten Zeitpunkten („3 Std. 15 Min.“); leer, wenn nicht bestimmbar oder negativ. */
    public static function duration(string $start, string $end, string $timezone = 'Europe/Berlin', string $lang = 'de'): string
    {
        $from = self::dateTime($start, $timezone);
        $to = self::dateTime($end, $timezone);
        if ($from === null || $to === null || !str_contains($start, 'T') || !str_contains($end, 'T')) {
            return '';
        }
        $seconds = $to->getTimestamp() - $from->getTimestamp();
        if ($seconds < 0) {
            return '';
        }
        $t = self::STRINGS[$lang === 'en' ? 'en' : 'de'];
        $minutes = intdiv($seconds, 60);
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);
        $rest = $minutes % 60;
        $parts = [];
        if ($days > 0) {
            $parts[] = $days . ' ' . $t['days'];
        }
        if ($hours > 0) {
            $parts[] = $hours . ' ' . $t['hours'];
        }
        if ($rest > 0 || $parts === []) {
            $parts[] = $rest . ' ' . $t['minutes'];
        }

        return implode(' ', $parts);
    }

    /** Einstufung eines CVSS-Basiswerts (CVSS v3/v4): none, low, medium, high, critical; leer ohne Wert. */
    public static function cvssRating(string $score): string
    {
        if ($score === '' || !is_numeric($score)) {
            return '';
        }
        $value = (float) $score;

        return match (true) {
            $value <= 0.0 => 'none',
            $value < 4.0 => 'low',
            $value < 7.0 => 'medium',
            $value < 9.0 => 'high',
            default => 'critical',
        };
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>|null
     */
    private static function sanitizeItem(array $item): ?array
    {
        $start = self::normalizeDateTime($item['start'] ?? null);
        $end = self::normalizeDateTime($item['end'] ?? null);

        $clean = [
            'title' => self::plain($item['title'] ?? '', self::MAX_TITLE),
            'start' => $start,
            'end' => $end,
            'status' => self::choice($item['status'] ?? null, self::STATUSES, 'investigating'),
            'type' => self::choice($item['type'] ?? null, self::TYPES, 'outage'),
            'severity' => self::choice($item['severity'] ?? null, self::SEVERITIES, 'medium'),
            'environment' => self::choice($item['environment'] ?? null, self::ENVIRONMENTS, ''),
            'services' => self::sanitizeList($item['services'] ?? [], self::MAX_SERVICES, self::MAX_SERVICE),
            'regions' => self::plain($item['regions'] ?? '', self::MAX_TITLE),
            'reference' => self::plain($item['reference'] ?? '', self::MAX_SHORT),
            'impact' => '',
            'causeVendor' => '',
            'authority' => self::plain($item['authority'] ?? '', self::MAX_SHORT),
            'causeAuthority' => '',
            'workaround' => '',
            'cves' => self::sanitizeCves($item['cves'] ?? []),
            'cvss' => self::sanitizeCvss($item['cvss'] ?? ''),
            'cvssVector' => self::sanitizeCvssVector($item['cvssVector'] ?? ''),
            'exploited' => self::flag($item['exploited'] ?? false),
            'fixedIn' => self::plain($item['fixedIn'] ?? '', self::MAX_SHORT),
            'links' => self::sanitizeLinks($item['links'] ?? []),
            'updates' => self::sanitizeUpdates($item['updates'] ?? []),
        ];
        foreach (self::RICH_FIELDS as $field) {
            $clean[$field] = self::rich($item[$field] ?? '', self::MAX_TEXT);
        }

        $hasContent = $clean['title'] !== '' || $clean['start'] !== '' || $clean['impact'] !== '' || $clean['causeVendor'] !== ''
            || $clean['services'] !== [] || $clean['cves'] !== [] || $clean['updates'] !== [];

        return $hasContent ? $clean : null;
    }

    /**
     * Dienste als Liste oder als durch Komma, Semikolon oder Zeilenumbruch getrennter Text.
     *
     * @return list<string>
     */
    private static function sanitizeList(mixed $value, int $maxItems, int $maxLength): array
    {
        if (is_string($value)) {
            $value = preg_split('/[,;\n]+/u', $value) ?: [];
        }
        $list = [];
        foreach (is_array($value) ? $value : [] as $entry) {
            $entry = self::plain($entry, $maxLength);
            if ($entry !== '' && !in_array($entry, $list, true)) {
                $list[] = $entry;
            }
            if (count($list) >= $maxItems) {
                break;
            }
        }

        return $list;
    }

    /** @return list<string> */
    private static function sanitizeCves(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\s,;]+/u', $value) ?: [];
        }
        $list = [];
        foreach (is_array($value) ? $value : [] as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $entry = strtoupper(trim($entry));
            if (preg_match('/^CVE-(\d{4})-(\d{4,7})$/', $entry) === 1 && !in_array($entry, $list, true)) {
                $list[] = $entry;
            }
            if (count($list) >= self::MAX_CVES) {
                break;
            }
        }

        return $list;
    }

    private static function sanitizeCvss(mixed $value): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $value = str_replace(',', '.', trim((string) $value));
        if ($value === '' || preg_match('/^\d{1,2}(?:\.\d)?$/', $value) !== 1) {
            return '';
        }
        $score = (float) $value;

        return $score >= 0.0 && $score <= 10.0 ? number_format($score, 1, '.', '') : '';
    }

    private static function sanitizeCvssVector(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = strtoupper(trim($value));

        return preg_match('#^(?:CVSS:[234]\.\d/)?(?:[A-Z]{1,3}:[A-Z]{1,2}/){2,}[A-Z]{1,3}:[A-Z]{1,2}$#', $value) === 1 && strlen($value) <= 200
            ? $value
            : '';
    }

    /** @return list<array{label: string, url: string}> */
    private static function sanitizeLinks(mixed $value): array
    {
        $links = [];
        foreach (is_array($value) ? $value : [] as $link) {
            if (!is_array($link)) {
                continue;
            }
            $url = self::sanitizeLink(is_string($link['url'] ?? null) ? $link['url'] : '');
            if ($url === '') {
                continue;
            }
            $links[] = ['label' => self::plain($link['label'] ?? '', self::MAX_SHORT), 'url' => $url];
            if (count($links) >= self::MAX_LINKS) {
                break;
            }
        }

        return $links;
    }

    /** @return list<array{time: string, status: string, text: string}> */
    private static function sanitizeUpdates(mixed $value): array
    {
        $updates = [];
        foreach (is_array($value) ? $value : [] as $update) {
            if (!is_array($update)) {
                continue;
            }
            $statusValue = $update['status'] ?? null;
            $clean = [
                'time' => self::normalizeDateTime($update['time'] ?? null),
                'status' => is_string($statusValue) && in_array($statusValue, self::STATUSES, true) ? $statusValue : '',
                'text' => self::rich($update['text'] ?? '', self::MAX_UPDATE_TEXT),
            ];
            if ($clean['text'] === '' && $clean['time'] === '') {
                continue;
            }
            $updates[] = $clean;
            if (count($updates) >= self::MAX_UPDATES) {
                break;
            }
        }

        return $updates;
    }

    /**
     * Sortierung nach Beginn (stabil); Einträge ohne Beginn bleiben am Ende in Editor-Reihenfolge.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function ordered(array $items, string $order, string $timezone): array
    {
        if ($order === 'manual') {
            return $items;
        }
        $indexed = [];
        foreach ($items as $index => $item) {
            $moment = self::dateTime((string) $item['start'], $timezone);
            $indexed[] = ['item' => $item, 'index' => $index, 'ts' => $moment?->getTimestamp()];
        }
        usort($indexed, static function (array $a, array $b) use ($order): int {
            if ($a['ts'] === null || $b['ts'] === null) {
                return $a['ts'] === $b['ts'] ? $a['index'] <=> $b['index'] : ($a['ts'] === null ? 1 : -1);
            }
            if ($a['ts'] === $b['ts']) {
                return $a['index'] <=> $b['index'];
            }

            return $order === 'asc' ? $a['ts'] <=> $b['ts'] : $b['ts'] <=> $a['ts'];
        });

        return array_map(static fn (array $entry): array => $entry['item'], $indexed);
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function renderItem(array $item, string $id, string $timezone, string $lang): string
    {
        $t = self::STRINGS[$lang];
        $active = !in_array($item['status'], ['resolved', 'scheduled'], true);
        $classes = [
            'cms-incidents__item',
            'cms-incidents__item--severity-' . $item['severity'],
            'cms-incidents__item--status-' . $item['status'],
            'cms-incidents__item--type-' . strtolower($item['type']),
        ];
        if ($active) {
            $classes[] = 'cms-incidents__item--active';
        }
        if ($item['exploited']) {
            $classes[] = 'cms-incidents__item--exploited';
        }

        $html = '<li class="' . implode(' ', $classes) . '" id="' . $id . '"'
            . ' data-severity="' . $item['severity'] . '" data-type="' . $item['type'] . '" data-status="' . $item['status'] . '"'
            . ' data-environment="' . $item['environment'] . '" data-active="' . ($active ? '1' : '0') . '">';
        $html .= '<span class="cms-incidents__marker" aria-hidden="true"><span class="cms-incidents__dot"></span></span>';
        $html .= '<article class="cms-incidents__card"' . ($item['title'] !== '' ? ' aria-labelledby="' . $id . '-heading"' : '') . '>';

        // Kennzeichnungen: Schweregrad, Art, Betrieb, Status, aktive Ausnutzung.
        $html .= '<p class="cms-incidents__badges">'
            . '<span class="cms-incidents__badge cms-incidents__badge--severity cms-incidents__badge--severity-' . $item['severity'] . '">'
            . self::esc($t['severity'][$item['severity']]) . '</span>'
            . '<span class="cms-incidents__badge cms-incidents__badge--type">' . self::esc($t['type'][$item['type']]) . '</span>';
        if ($item['environment'] !== '') {
            $html .= '<span class="cms-incidents__badge cms-incidents__badge--env cms-incidents__badge--env-' . $item['environment'] . '">'
                . self::esc($t['env'][$item['environment']]) . '</span>';
        }
        $html .= '<span class="cms-incidents__badge cms-incidents__badge--status cms-incidents__badge--status-' . $item['status'] . '">'
            . self::esc($t['status'][$item['status']]) . '</span>';
        if ($item['exploited']) {
            $html .= '<span class="cms-incidents__badge cms-incidents__badge--exploited">' . self::esc($t['exploited']) . '</span>';
        }
        $html .= '</p>';

        if ($item['title'] !== '') {
            $html .= '<h4 class="cms-incidents__heading" id="' . $id . '-heading">' . self::esc($item['title']) . '</h4>';
        }
        $html .= self::renderPeriod($item, $timezone, $lang, $active);
        $html .= self::renderFacts($item, $t);

        if ($item['updates'] !== []) {
            $html .= '<details class="cms-incidents__updates"><summary class="cms-incidents__updates-summary">'
                . self::esc($t['updates']) . ' <span class="cms-incidents__updates-count">(' . count($item['updates']) . ')</span></summary>'
                . '<ol class="cms-incidents__updates-list">';
            foreach ($item['updates'] as $update) {
                $html .= '<li class="cms-incidents__update' . ($update['status'] !== '' ? ' cms-incidents__update--' . $update['status'] : '') . '">';
                if ($update['time'] !== '') {
                    $html .= self::timeElement($update['time'], $timezone, $lang, 'cms-incidents__update-time');
                }
                if ($update['status'] !== '') {
                    $html .= ' <span class="cms-incidents__update-status">' . self::esc($t['status'][$update['status']]) . '</span>';
                }
                if ($update['text'] !== '') {
                    $html .= '<div class="cms-incidents__update-text">' . $update['text'] . '</div>';
                }
                $html .= '</li>';
            }
            $html .= '</ol></details>';
        }

        if ($item['links'] !== []) {
            $html .= '<ul class="cms-incidents__links" aria-label="' . self::esc($t['links']) . '">';
            foreach ($item['links'] as $link) {
                $html .= '<li>' . self::link($link['url'], $link['label'] !== '' ? $link['label'] : self::linkHost($link['url']), $t, 'cms-incidents__link') . '</li>';
            }
            $html .= '</ul>';
        }

        return $html . '</article></li>';
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function renderPeriod(array $item, string $timezone, string $lang, bool $active): string
    {
        $t = self::STRINGS[$lang];
        if ($item['start'] === '' && $item['end'] === '') {
            return '';
        }

        $html = '<p class="cms-incidents__period">';
        if ($item['start'] !== '') {
            $html .= '<span class="cms-incidents__sr">' . self::esc($t['from']) . ': </span>'
                . self::timeElement($item['start'], $timezone, $lang, 'cms-incidents__start');
        }
        if ($item['end'] !== '') {
            $html .= ' <span class="cms-incidents__range" aria-hidden="true">–</span> <span class="cms-incidents__sr">' . self::esc($t['until']) . ': </span>'
                . self::timeElement($item['end'], $timezone, $lang, 'cms-incidents__end');
        } elseif ($item['start'] !== '') {
            $html .= ' <span class="cms-incidents__range" aria-hidden="true">–</span> <span class="cms-incidents__open">'
                . self::esc($active ? $t['ongoing'] : $t['open']) . '</span>';
        }
        $zone = self::zoneLabel($item['start'] !== '' ? $item['start'] : $item['end'], $timezone, $lang);
        if ($zone !== '' && (str_contains($item['start'], 'T') || str_contains($item['end'], 'T'))) {
            $html .= ' <span class="cms-incidents__zone">' . self::esc($zone) . '</span>';
        }
        $duration = self::duration($item['start'], $item['end'], $timezone, $lang);
        if ($duration !== '') {
            $html .= ' <span class="cms-incidents__duration">' . self::esc($t['duration']) . ': ' . self::esc($duration) . '</span>';
        }

        return $html . '</p>';
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $t
     */
    private static function renderFacts(array $item, array $t): string
    {
        $rows = [];
        if ($item['services'] !== []) {
            $services = '<ul class="cms-incidents__services">';
            foreach ($item['services'] as $service) {
                $services .= '<li>' . self::esc($service) . '</li>';
            }
            $rows[] = [$t['services'], $services . '</ul>', 'services'];
        }
        if ($item['regions'] !== '') {
            $rows[] = [$t['regions'], self::esc($item['regions']), 'regions'];
        }
        if ($item['reference'] !== '') {
            $rows[] = [$t['reference'], '<span class="cms-incidents__reference">' . self::esc($item['reference']) . '</span>', 'reference'];
        }
        if ($item['impact'] !== '') {
            $rows[] = [$t['impact'], $item['impact'], 'impact'];
        }
        if ($item['causeVendor'] !== '') {
            $rows[] = [$t['causeVendor'], $item['causeVendor'], 'cause-vendor'];
        }
        if ($item['causeAuthority'] !== '') {
            $label = $t['causeAuthority'] . ($item['authority'] !== '' ? ' (' . $item['authority'] . ')' : '');
            $rows[] = [$label, $item['causeAuthority'], 'cause-authority'];
        } elseif ($item['authority'] !== '') {
            $rows[] = [$t['authority'], self::esc($item['authority']), 'authority'];
        }
        if ($item['workaround'] !== '') {
            $rows[] = [$t['workaround'], $item['workaround'], 'workaround'];
        }
        if ($item['cves'] !== []) {
            $cves = '<ul class="cms-incidents__cves">';
            foreach ($item['cves'] as $cve) {
                $cves .= '<li>' . self::link('https://www.cve.org/CVERecord?id=' . rawurlencode($cve), $cve, $t, 'cms-incidents__cve') . '</li>';
            }
            $rows[] = [$t['cves'], $cves . '</ul>', 'cves'];
        }
        if ($item['cvss'] !== '') {
            $rating = self::cvssRating($item['cvss']);
            $cvss = '<span class="cms-incidents__cvss cms-incidents__cvss--' . $rating . '">' . self::esc($item['cvss'])
                . ' <span class="cms-incidents__cvss-rating">(' . self::esc($t['cvssRating'][$rating]) . ')</span></span>';
            if ($item['cvssVector'] !== '') {
                $cvss .= ' <code class="cms-incidents__cvss-vector">' . self::esc($item['cvssVector']) . '</code>';
            }
            $rows[] = [$t['cvss'], $cvss, 'cvss'];
        } elseif ($item['cvssVector'] !== '') {
            $rows[] = [$t['cvss'], '<code class="cms-incidents__cvss-vector">' . self::esc($item['cvssVector']) . '</code>', 'cvss'];
        }
        if ($item['fixedIn'] !== '') {
            $rows[] = [$t['fixedIn'], self::esc($item['fixedIn']), 'fixed-in'];
        }

        if ($rows === []) {
            return '';
        }
        $html = '<dl class="cms-incidents__facts">';
        foreach ($rows as [$label, $value, $key]) {
            $html .= '<div class="cms-incidents__fact cms-incidents__fact--' . $key . '"><dt>' . self::esc($label) . '</dt><dd>' . $value . '</dd></div>';
        }

        return $html . '</dl>';
    }

    private static function timeElement(string $value, string $timezone, string $lang, string $class): string
    {
        $moment = self::dateTime($value, $timezone);
        if ($moment === null) {
            return '';
        }
        $hasTime = str_contains($value, 'T');
        $attr = $hasTime ? $moment->format('Y-m-d\TH:iP') : $moment->format('Y-m-d');
        $label = $lang === 'en'
            ? $moment->format($hasTime ? 'M j, Y, H:i' : 'M j, Y')
            : $moment->format($hasTime ? 'd.m.Y, H:i' : 'd.m.Y');
        if ($hasTime && $lang !== 'en') {
            $label .= ' Uhr';
        }

        return '<time class="' . $class . '" datetime="' . $attr . '">' . self::esc($label) . '</time>';
    }

    /** „MEZ“/„MESZ“ (englisch „CET“/„CEST“) für Europe/Berlin je nach Datum, sonst „UTC“. */
    private static function zoneLabel(string $value, string $timezone, string $lang): string
    {
        if ($timezone === 'UTC') {
            return 'UTC';
        }
        $moment = self::dateTime($value, $timezone);
        if ($moment === null) {
            return '';
        }
        $summer = $moment->format('I') === '1';
        if ($lang === 'en') {
            return $summer ? 'CEST' : 'CET';
        }

        return $summer ? 'MESZ' : 'MEZ';
    }

    private static function dateTime(string $value, string $timezone): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        try {
            $zone = new \DateTimeZone(in_array($timezone, self::TIMEZONES, true) ? $timezone : 'Europe/Berlin');
            $format = str_contains($value, 'T') ? '!Y-m-d\TH:i' : '!Y-m-d';
            $moment = \DateTimeImmutable::createFromFormat($format, $value, $zone);
        } catch (\Throwable) {
            return null;
        }

        return $moment instanceof \DateTimeImmutable ? $moment : null;
    }

    /**
     * @param array<string, mixed> $t
     */
    private static function link(string $url, string $label, array $t, string $class): string
    {
        $external = preg_match('#^https?://#i', $url) === 1 && !self::isOwnUrl($url);

        return '<a class="' . $class . '" href="' . self::esc($url) . '"'
            . ($external ? ' target="_blank" rel="noopener noreferrer"' : '') . '>'
            . self::esc($label)
            . ($external ? '<span class="cms-incidents__sr"> ' . self::esc($t['newTab']) . '</span>' : '')
            . '</a>';
    }

    private static function linkHost(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return $host !== '' ? $host : $url;
    }

    private static function sanitizeLink(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000 || str_starts_with($url, '//')) {
            return '';
        }

        return EditorJsHtmlSanitizer::sanitizeUrl($url, ['http', 'https'], true);
    }

    private static function isOwnUrl(string $url): bool
    {
        $site = defined('SITE_URL') ? (string) parse_url((string) SITE_URL, PHP_URL_HOST) : '';

        return $site !== '' && strcasecmp($site, (string) parse_url($url, PHP_URL_HOST)) === 0;
    }

    private static function rich(mixed $value, int $max): string
    {
        $text = EditorJsHtmlSanitizer::sanitizeInline(is_string($value) ? $value : '');
        if (self::length($text) > $max) {
            // Gekürztes HTML wäre ungültig: zu lange Texte als reinen Text kürzen.
            $text = self::esc(self::cut(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $max));
        }
        $visible = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(str_replace("\u{00A0}", ' ', $visible)) === '' ? '' : $text;
    }

    /**
     * @param list<string> $options
     */
    private static function choice(mixed $value, array $options, string $fallback): string
    {
        return is_string($value) && in_array($value, $options, true) ? $value : $fallback;
    }

    private static function plain(mixed $value, int $max): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text));

        return self::cut($text, $max);
    }

    private static function cut(string $text, int $max): string
    {
        return function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
    }

    private static function length(string $text): int
    {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    private static function flag(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on'], true);
    }

    private static function language(): string
    {
        return function_exists('cms_plugin_public_language') && cms_plugin_public_language() === 'en' ? 'en' : 'de';
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
