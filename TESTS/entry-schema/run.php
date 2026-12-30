<?php
/**
 * Strukturierte Daten aus eigenen Feldern (4.4.2, V50-40). Abnahme: „Gültigkeit der strukturierten Daten im Test geprüft“.
 *
 * Geprüft wird gegen das Vokabular von schema.org (`vocabulary.json`: Typen, Eigenschaften, Wertarten) und gegen die Pflichtangaben,
 * die Google für Standorte, Termine, Stellen und Produkte dokumentiert. Der Prüfer muss selbst Fehler finden, siehe erster Abschnitt.
 *
 * Teil 1 (immer): Umrechnung und Aufbau ohne Datenbank.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Zuordnung im Admin, Ausgabe auf der öffentlichen Seite, Austauschpaket.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/entry-schema/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$site = LiveSite::configured() ? LiveSite::start('eschema') : null;
define('ABSPATH', $site !== null ? $site->dir . '/' : dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://example.test');
define('SITE_NAME', 'Beispiel GmbH');
define('SITE_URL_PATH', '/');
date_default_timezone_set('Europe/Berlin');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\SEO\EntrySchema;

T::$verbose = in_array('-v', $argv ?? [], true);

/** Prüfer für JSON-LD: Vokabular und Pflichtangaben. */
final class SchemaValidator
{
    /** Pflichtangaben nach der Dokumentation von Google (Search Central, strukturierte Daten). */
    private const REQUIRED = [
        'LocalBusiness' => ['name', 'address'], 'Event' => ['name', 'startDate', 'location'], 'Product' => ['name', 'offers'],
        'JobPosting' => ['title', 'description', 'datePosted', 'hiringOrganization'], 'Offer' => ['price', 'priceCurrency'],
        'Place' => ['address'], 'VirtualLocation' => ['url'], 'Organization' => ['name'], 'Country' => ['name'], 'Brand' => ['name'],
        'MonetaryAmount' => ['currency', 'value'], 'QuantitativeValue' => ['unitText'], 'GeoCoordinates' => ['latitude', 'longitude'],
        'OpeningHoursSpecification' => ['dayOfWeek', 'opens', 'closes'],
    ];

    /** @var array<string, mixed>|null */
    private static ?array $vocabulary = null;

    /** @param array<string, mixed> $node @return list<string> Fehler */
    public static function errors(array $node, string $path = ''): array
    {
        self::$vocabulary ??= json_decode((string) file_get_contents(__DIR__ . '/vocabulary.json'), true, 32, JSON_THROW_ON_ERROR);
        $type = $node['@type'] ?? '';
        $path .= '/' . (is_string($type) ? $type : '?');
        $known = is_string($type) ? (self::$vocabulary['types'][$type] ?? null) : null;
        if ($known === null) {
            return [$path . ': unbekannter Typ'];
        }
        $errors = [];
        foreach (self::REQUIRED[$type] ?? [] as $required) {
            if (!isset($node[$required]) || $node[$required] === '' || $node[$required] === []) {
                $errors[] = $path . ': Pflichtangabe ' . $required . ' fehlt';
            }
        }
        if ($type === 'JobPosting' && !isset($node['jobLocation']['address']['addressCountry']) && !(($node['jobLocationType'] ?? '') === 'TELECOMMUTE' && isset($node['applicantLocationRequirements']))) {
            $errors[] = $path . ': weder Arbeitsort mit Land noch Homeoffice mit Land';
        }
        if ($type === 'Event' && isset($node['endDate']) && strtotime($node['endDate'] . (strlen($node['endDate']) === 10 ? ' 23:59' : '')) < strtotime((string) $node['startDate'])) {
            $errors[] = $path . ': Ende vor Beginn';
        }
        foreach ($node as $property => $value) {
            if ($property[0] === '@') {
                continue;
            }
            if (!isset($known['props'][$property])) {
                $errors[] = "{$path}: {$property} gibt es für diesen Typ nicht";
                continue;
            }
            $items = is_array($value) && array_is_list($value) ? $value : [$value];
            if ($items === []) {
                $errors[] = "{$path}/{$property}: leer";
            }
            foreach ($items as $item) {
                if (is_array($item)) {
                    $errors = [...$errors, ...self::errors($item, $path . '/' . $property)];
                    $is = self::$vocabulary['types'][$item['@type'] ?? '']['is'] ?? [];
                    if (array_intersect($is, $known['props'][$property]) === []) {
                        $errors[] = "{$path}/{$property}: " . ($item['@type'] ?? '?') . ' passt nicht zu ' . implode('|', $known['props'][$property]);
                    }
                } elseif (!array_any($known['props'][$property], static fn (string $range): bool => self::fits($item, $range))) {
                    $errors[] = "{$path}/{$property}: " . json_encode($item) . ' passt nicht zu ' . implode('|', $known['props'][$property]);
                }
            }
        }

        return $errors;
    }

    private static function fits(mixed $value, string $range): bool
    {
        if (isset(self::$vocabulary['enums'][$range])) {
            return is_string($value) && in_array(str_replace('https://schema.org/', '', $value), self::$vocabulary['enums'][$range], true);
        }

        return match ($range) {
            'Text' => is_string($value) && trim($value) !== '',
            'URL', 'ImageObject', 'MediaObject' => is_string($value) && preg_match('#^https?://[^\s]+$#', $value) === 1,
            'Number', 'Integer' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)),
            'Boolean' => is_bool($value),
            'Date' => is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)),
            'DateTime' => is_string($value) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:[+-]\d\d:\d\d|Z)$/', $value) === 1,
            'Time' => is_string($value) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value) === 1,
            default => false,
        };
    }
}

$entry = static fn (array $change = []): array => $change + ['name' => 'Titel & <b>', 'description' => 'Kurz', 'body' => '', 'image' => '/uploads/a.jpg', 'url' => 'https://example.test/x/titel', 'published_at' => '2027-01-05 09:30:00'];
/** Werte in Rohform durch dieselbe Umrechnung wie Felder schicken. */
$values = static function (string $type, array $raw): array {
    $values = [];
    foreach ($raw as $property => $value) {
        $kind = EntrySchema::TYPES[$type][1][$property][1];
        $values[$property] = is_bool($value) ? $value : EntrySchema::value($kind, (string) $value);
    }

    return array_filter($values, static fn (mixed $value): bool => $value !== null);
};

T::run('Der Prüfer erkennt Fehler', static function (): void {
    $offer = ['@type' => 'Offer', 'price' => '10.00', 'priceCurrency' => 'EUR'];
    T::same([], SchemaValidator::errors(['@type' => 'Product', 'name' => 'A', 'offers' => $offer]), 'gültiges Produkt');
    foreach ([
        'unbekannter Typ' => ['@type' => 'Produkt', 'name' => 'A'],
        'fehlender Preis' => ['@type' => 'Product', 'name' => 'A', 'offers' => ['@type' => 'Offer', 'priceCurrency' => 'EUR']],
        'fremde Eigenschaft' => ['@type' => 'Product', 'name' => 'A', 'offers' => $offer, 'startDate' => '2027-01-01'],
        'falsche Verfügbarkeit' => ['@type' => 'Product', 'name' => 'A', 'offers' => $offer + ['availability' => 'auf Lager']],
        'falscher Untertyp' => ['@type' => 'Product', 'name' => 'A', 'offers' => $offer, 'brand' => ['@type' => 'Country', 'name' => 'B']],
        'deutsches Datum' => ['@type' => 'Event', 'name' => 'A', 'startDate' => '01.02.2027', 'location' => ['@type' => 'VirtualLocation', 'url' => 'https://a.test/']],
        'Stelle ohne Ort' => ['@type' => 'JobPosting', 'title' => 'A', 'description' => 'B', 'datePosted' => '2027-01-01', 'hiringOrganization' => ['@type' => 'Organization', 'name' => 'C']],
        'leerer Text' => ['@type' => 'Product', 'name' => '', 'offers' => $offer],
    ] as $label => $node) {
        T::check(SchemaValidator::errors($node) !== [], 'findet: ' . $label);
    }
});

T::run('Umrechnung der Werte', static function (): void {
    foreach ([
        ['country', 'Deutschland', 'DE'], ['country', 'at', 'AT'], ['country', 'Irgendwo', null], ['currency', '€', 'EUR'], ['currency', 'chf', 'CHF'], ['currency', 'Taler', null],
        ['availability', 'Nicht auf Lager', 'OutOfStock'], ['availability', '1', 'InStock'], ['availability', 'vielleicht', null], ['employmentType', 'Vollzeit', 'FULL_TIME'], ['employmentType', 'PART_TIME', 'PART_TIME'],
        ['eventStatus', 'abgesagt', 'EventCancelled'], ['salaryUnit', 'Monat', 'MONTH'], ['gtin', '4006381333931', '4006381333931'], ['gtin', '4006381333932', null], ['gtin', '123', null],
        ['date', '2027-07-01', '2027-07-01'], ['date', '2027-07-01T18:30', '2027-07-01T18:30:00+02:00'], ['date', '2027-01-01 18:30:00', '2027-01-01T18:30:00+01:00'], ['date', '1.7.2027', null],
        ['url', '/karten', 'https://example.test/karten'], ['url', 'javascript:alert(1)', null], ['url', '//evil.test/', null], ['number', 'zehn', null], ['number', '19.9', 19.9], ['email', 'kein', null], ['text', "  a\n b ", 'a b'],
    ] as [$kind, $value, $expected]) {
        T::same($expected, EntrySchema::value($kind, $value), "{$kind}: {$value}");
    }
});

T::run('Öffnungszeiten', static function (): void {
    $hours = static fn (string $text): array => array_map(static fn (array $row): string => implode(',', array_map(static fn (string $day): string => substr($day, 0, 2), $row['dayOfWeek'])) . ' ' . $row['opens'] . '-' . $row['closes'], EntrySchema::openingHours($text) ?? []);
    T::same(['Mo,Tu,We,Th,Fr 08:00-12:00', 'Mo,Tu,We,Th,Fr 13:00-17:30', 'Sa 09:00-13:00'], $hours("Mo–Fr 8:00–12:00, 13:00–17.30\nSa 9 bis 13 Uhr\nSo geschlossen"), 'Bereiche, Pause, ganze Stunden, Ruhetag');
    T::same(['Mo,We,Fr 10:00-18:00'], $hours('Montag, Mittwoch und Freitag: 10:00 - 18:00 Uhr'), 'ausgeschriebene Tage');
    T::same(['Fr,Sa,Su 18:00-02:00', 'Mo 00:00-23:59'], $hours('Fr-So 18:00-2:00; Mo 0-24'), 'über Mitternacht und ganztägig');
    foreach (['nach Vereinbarung', 'Mo-Fr 8-25', "Mo-Fr 8-17\nSa nach Absprache", 'Feiertag 9-12', 'Mo-Mi-Fr 9-12', ''] as $text) {
        T::same(null, EntrySchema::openingHours($text), 'verworfen: ' . json_encode($text));
    }
});

T::run('Abnahme: vollständige Angaben sind gültig', static function () use ($entry, $values): void {
    $address = ['street' => 'Hauptstr. 1', 'postalCode' => '78713', 'locality' => 'Schramberg', 'region' => 'BW', 'country' => 'Deutschland'];
    $cases = [
        'Standort' => ['LocalBusiness', $address + ['telephone' => '+49 7422 123456', 'email' => 'a@example.test', 'url' => 'https://ort.example.test/', 'openingHours' => 'Mo-Fr 8-17', 'priceRange' => '€€', 'latitude' => '48.22', 'longitude' => '8.38']],
        'Standort, nur Pflicht' => ['LocalBusiness', ['street' => 'Hauptstr. 1', 'locality' => 'Schramberg']],
        'Termin vor Ort' => ['Event', $address + ['startDate' => '2027-06-01T18:00', 'endDate' => '2027-06-01T22:00', 'locationName' => 'Halle', 'organizer' => 'Verein', 'performer' => 'Chor', 'price' => '12.5', 'currency' => 'EUR', 'availability' => 'ausgebucht', 'offerUrl' => '/karten', 'eventStatus' => 'verschoben']],
        'Termin online' => ['Event', ['startDate' => '2027-06-01', 'endDate' => '2027-06-02', 'onlineUrl' => 'https://meet.example.test/x']],
        'Termin gemischt' => ['Event', $address + ['startDate' => '2027-06-01', 'onlineUrl' => 'https://meet.example.test/x']],
        'Stelle vor Ort' => ['JobPosting', $address + ['employmentType' => 'Vollzeit', 'validThrough' => '2027-03-31', 'salaryMin' => '3500', 'salaryMax' => '4500', 'currency' => 'EUR', 'salaryUnit' => 'Monat', 'company' => 'Firma', 'companyUrl' => 'https://firma.example.test/']],
        'Stelle im Homeoffice' => ['JobPosting', ['remote' => true, 'country' => 'DE', 'salaryMin' => '20', 'currency' => 'EUR', 'salaryUnit' => 'Stunde']],
        'Produkt' => ['Product', ['price' => '19.9', 'currency' => '€', 'availability' => 'auf Lager', 'priceValidUntil' => '2027-12-31T12:00', 'brand' => 'Marke', 'sku' => 'A-1', 'gtin' => '4006381333931', 'offerUrl' => 'https://shop.example.test/a']],
        'Produkt, kostenlos' => ['Product', ['price' => '0', 'currency' => 'EUR']],
    ];
    foreach ($cases as $label => [$type, $raw]) {
        $result = EntrySchema::build($type, $values($type, $raw), $entry());
        T::same([], $result['missing'], $label . ': nichts fehlt');
        T::same([], SchemaValidator::errors($result['data'] ?? []), $label . ': gültig nach schema.org und Google');
    }
    $event = EntrySchema::build('Event', $values('Event', $cases['Termin gemischt'][1]), $entry())['data'];
    T::same(['https://schema.org/MixedEventAttendanceMode', 2], [$event['eventAttendanceMode'], count($event['location'])], 'gemischter Termin mit beiden Orten');
    $product = EntrySchema::build('Product', $values('Product', $cases['Produkt'][1]), $entry())['data'];
    T::same(['19.90', 'EUR', '2027-12-31'], [$product['offers']['price'], $product['offers']['priceCurrency'], $product['offers']['priceValidUntil']], 'Preis mit Punkt und zwei Stellen');
    $job = EntrySchema::build('JobPosting', $values('JobPosting', $cases['Stelle vor Ort'][1]), $entry(['body' => '<h2 class="x">Aufgaben</h2><script>alert(1)</script><ul><li onclick="x">Planen</li></ul><img src="a.jpg">']))['data'];
    T::same('<h2>Aufgaben</h2> <ul><li>Planen</li></ul>', $job['description'], 'Beschreibung: ganzer Text, nur einfache Auszeichnung');
    T::same(['@type' => 'Organization', 'name' => 'Firma', 'sameAs' => 'https://firma.example.test/'], $job['hiringOrganization'], 'Unternehmen aus dem Feld');
});

T::run('Unvollständige oder unstimmige Angaben', static function () use ($entry, $values): void {
    foreach ([
        'Standort ohne Ort' => ['LocalBusiness', ['street' => 'Weg 1'], ['Ort']],
        'Termin ohne Beginn und Ort' => ['Event', [], ['Beginn', 'Ort oder Adresse der Online-Teilnahme']],
        'Stelle ohne Land' => ['JobPosting', ['locality' => 'Ulm'], ['Land (z. B. DE)']],
        'Homeoffice ohne Land' => ['JobPosting', ['remote' => true], ['Land (z. B. DE)']],
        'Produkt ohne Währung' => ['Product', ['price' => '5'], ['Währung (z. B. EUR)']],
        'Produkt mit negativem Preis' => ['Product', ['price' => '-5', 'currency' => 'EUR'], ['Preis ab 0']],
    ] as $label => [$type, $raw, $missing]) {
        T::same(['data' => null, 'missing' => $missing], EntrySchema::build($type, $values($type, $raw), $entry()), $label);
    }
    T::same(['Beschreibung (Inhalt oder Kurztext)', 'Datum der Veröffentlichung'], EntrySchema::build('JobPosting', $values('JobPosting', ['locality' => 'Ulm', 'country' => 'DE']), $entry(['description' => '', 'published_at' => '']))['missing'], 'Stelle ohne Text und Datum');
    $event = EntrySchema::build('Event', $values('Event', ['startDate' => '2027-06-02', 'endDate' => '2027-06-01', 'locality' => 'Ulm', 'price' => '5']), $entry())['data'];
    T::same([false, false, []], [isset($event['endDate']), isset($event['offers']), SchemaValidator::errors($event)], 'Ende vor Beginn und Preis ohne Währung entfallen');
    $job = EntrySchema::build('JobPosting', $values('JobPosting', ['locality' => 'Ulm', 'country' => 'DE', 'salaryMin' => '5', 'salaryMax' => '4', 'currency' => 'EUR', 'salaryUnit' => 'Jahr']), $entry())['data'];
    T::same([false, 'https://example.test/', []], [isset($job['baseSalary']), $job['hiringOrganization']['sameAs'], SchemaValidator::errors($job)], 'unstimmiges Gehalt entfällt, Unternehmen ist die Website');
    $place = EntrySchema::build('LocalBusiness', $values('LocalBusiness', ['street' => 'a', 'locality' => 'b', 'latitude' => '99', 'longitude' => '8']), $entry(['image' => 'javascript:x']))['data'];
    T::same([false, false], [isset($place['geo']), isset($place['image'])], 'unmögliche Koordinaten und Bildadressen entfallen');
});

T::run('Einstellung am Typ', static function (): void {
    T::same([[], [], []], [EntrySchema::normalize(null), EntrySchema::normalize(['type' => 'Recipe']), EntrySchema::normalize(['type' => ['Event']])], 'ohne gültige Art leer');
    T::same(
        ['type' => 'Product', 'map' => ['price' => 'preis'], 'fixed' => ['currency' => 'EUR']],
        EntrySchema::normalize(['type' => 'Product', 'map' => ['price' => 'preis', 'brand' => '../x', 'startDate' => 'beginn', 'sku' => ['a']], 'fixed' => ['currency' => " EUR\n", 'price' => '5', 'fremd' => 'x']]),
        'nur bekannte Angaben, gültige Schlüssel und erlaubte feste Werte'
    );
});

// ───────────────────────────── Teil 2 ─────────────────────────────

if ($site === null) {
    echo 'Live-Teil ' . LiveSite::skipNotice() . "\n";
    T::finish();
}

$pdo = $site->pdo();
$one = static function (string $sql, array $params = []) use ($pdo): mixed {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchColumn();
};
$jar = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
T::check($jar !== null, 'Anmeldung als Administrator');
$post = static function (string $page, string $marker, array $data) use ($site, $jar): array {
    $form = $site->request($page, $jar);

    return $site->request((string) strtok($page, '?'), $jar, ['csrf_token' => LiveSite::csrfToken($form['body'], $marker)] + $data);
};
$graph = static function (string $html): array {
    $nodes = [];
    preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $blocks);
    foreach ($blocks[1] as $json) {
        $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        foreach ($data['@graph'] ?? [$data] as $node) {
            $nodes[$node['@type']] = $node;
        }
    }

    return $nodes;
};
$flags = ['content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'is_active' => '1'];

T::run('Von der Zuordnung bis zur öffentlichen Seite', static function () use ($site, $jar, $pdo, $one, $post, $graph, $flags): void {
    $post('/admin/content-types?action=type', 'admin-content-types-page', ['action' => 'save', 'id' => '0', 'label' => 'Kurse', 'key' => 'kurs', 'route_prefix' => 'kurse'] + $flags);
    $typeId = (string) $one("SELECT id FROM cms_content_types WHERE slug = 'kurs'");
    $post('/admin/custom-fields?action=group', 'admin-custom-fields-page', ['action' => 'save_group', 'id' => '0', 'name' => 'Kursdaten', 'targets' => ['kurs'], 'display' => 'after_content', 'is_active' => '1']);
    $group = (string) $one('SELECT id FROM cms_custom_field_groups');
    foreach ([['Beginn', 'beginn', 'datetime', '1'], ['Ort', 'ort', 'text', '1'], ['Preis', 'preis', 'number', '1'], ['Dozent', 'dozent', 'text', ''], ['Stand', 'stand', 'select', '1']] as [$name, $key, $type, $public]) {
        $result = $post('/admin/custom-fields?action=group', 'admin-custom-fields-page', ['action' => 'save_field', 'id' => '0', 'group_id' => $group, 'name' => $name, 'key' => $key, 'type' => $type, 'is_public' => $public, 'is_exportable' => '1', 'is_active' => '1', 'options' => $type === 'select' ? "ok|Geplant\nweg|Abgesagt" : '']);
        T::check((int) $one('SELECT COUNT(*) FROM cms_custom_fields WHERE field_key = ?', [$key]) === 1, 'Feld ' . $key, substr(strip_tags($result['body']), 0, 300));
    }

    $form = $site->request('/admin/content-types?action=type&id=' . $typeId, $jar)['body'];
    preg_match('#name="schema\[map\]\[Event\]\[startDate\]".*?</select>#s', $form, $select);
    T::check(str_contains($select[0] ?? '', 'value="beginn"') && !str_contains($select[0] ?? '', 'value="ort"'), 'Beginn: nur Datumsfelder wählbar');
    T::check(!str_contains($form, 'value="dozent"'), 'nicht öffentliche Felder stehen nicht zur Auswahl');

    $save = static fn (array $map, array $fixed): array => $post('/admin/content-types?action=type', 'admin-content-types-page', [
        'action' => 'save', 'id' => $typeId, 'label' => 'Kurse', 'route_prefix' => 'kurse',
        'schema' => ['type' => 'Event', 'map' => ['Event' => $map, 'Product' => ['price' => 'preis']], 'fixed' => ['Event' => $fixed]],
    ] + $flags);
    // Das nicht öffentliche Feld wird trotzdem übermittelt: Die Ausgabe muss es weglassen.
    $save(['startDate' => 'beginn', 'locality' => 'ort', 'price' => 'preis', 'performer' => 'dozent', 'eventStatus' => 'stand'], ['currency' => 'EUR', 'country' => 'DE']);
    $stored = json_decode((string) $one('SELECT settings_json FROM cms_content_types WHERE id = ?', [$typeId]), true)['schema'] ?? null;
    T::same(['Event', 'beginn', 'EUR'], [$stored['type'] ?? null, $stored['map']['startDate'] ?? null, $stored['fixed']['currency'] ?? null], 'Zuordnung gespeichert');

    $entry = static fn (string $title, array $fields, array $more = []): array => $post('/admin/content-entries?type=kurs&action=edit', 'admin-content-entries-page', $more + [
        'type' => 'kurs', 'action' => 'save', 'id' => '0', 'title' => $title, 'title_en' => $title . ' EN', 'excerpt' => 'Kurz </script><script>alert(1)</script>', 'status' => 'published', 'custom_fields_present' => '1', 'custom_fields' => $fields,
    ]);
    $entry('Töpfern', ['beginn' => '2027-07-01T18:30', 'ort' => 'Ulm & Neu-Ulm </script>', 'preis' => '25,5', 'dozent' => 'Geheimname', 'stand' => 'weg']);
    $slug = (string) $one("SELECT slug FROM cms_content_entries WHERE title = 'Töpfern'");
    $page = $site->request('/kurse/' . $slug);
    $nodes = $graph($page['body']);
    $event = $nodes['Event'] ?? [];
    T::check($event !== [] && !isset($nodes['WebPage']), 'Seite gibt einen Termin aus', implode(', ', array_keys($nodes)));
    T::same([], $event !== [] ? SchemaValidator::errors($event) : ['fehlt'], 'öffentliche Ausgabe ist gültig');
    T::same(['Töpfern', '25.50', 'https://schema.org/EventCancelled', 'DE'], [$event['name'] ?? '', $event['offers']['price'] ?? '', $event['eventStatus'] ?? '', $event['location']['address']['addressCountry'] ?? ''], 'Werte aus Feldern und festen Vorgaben');
    T::check(preg_match('/^2027-07-01T18:30:00[+-]\d\d:\d\d$/', (string) ($event['startDate'] ?? '')) === 1, 'Beginn mit Zeitversatz', (string) ($event['startDate'] ?? ''));
    T::check(!str_contains($page['body'], 'Geheimname'), 'nicht öffentliches Feld bleibt verborgen');
    T::check(isset($nodes['BreadcrumbList'], $nodes['Organization']), 'Brotkrumen und Organisation bleiben');
    $english = $graph($site->request('/en/kurse/' . $slug)['body'])['Event'] ?? [];
    T::check(($english['name'] ?? '') === 'Töpfern EN' && str_contains((string) ($english['url'] ?? ''), '/en/kurse/'), 'englische Fassung mit eigenem Titel und eigener Adresse');

    $entry('Ohne Beginn', ['ort' => 'Ulm']);
    $nodes = $graph($site->request('/kurse/ohne-beginn')['body']);
    T::check(isset($nodes['WebPage']) && !isset($nodes['Event']), 'fehlende Pflichtangabe: allgemeine Seite statt ungültiger Termin');
    $id = (string) $one("SELECT id FROM cms_content_entries WHERE title = 'Ohne Beginn'");
    $editor = $site->request('/admin/content-entries?type=kurs&action=edit&id=' . $id, $jar)['body'];
    T::check(str_contains($editor, 'unvollständig') && str_contains($editor, 'Es fehlt: Beginn'), 'Editor nennt die fehlende Angabe');
    $entry('Entwurf', ['beginn' => '2027-07-01T18:30', 'ort' => 'Ulm'], ['status' => 'draft']);
    T::check(!str_contains($site->request('/kurse/entwurf', $jar)['body'], '"Event"'), 'Vorschau ohne strukturierte Daten');

    $pdo->exec("UPDATE cms_custom_fields SET is_public = 0 WHERE field_key = 'beginn'");
    $nodes = $graph($site->request('/kurse/' . $slug)['body']);
    T::check(!isset($nodes['Event']), 'Feld nachträglich nicht öffentlich: Angabe entfällt');

    // Speichern ohne den Abschnitt (älteres Paket) behält die Zuordnung, „Allgemeine Seite“ entfernt sie.
    $post('/admin/content-types?action=type', 'admin-content-types-page', ['action' => 'save', 'id' => $typeId, 'label' => 'Kurse', 'route_prefix' => 'kurse'] + $flags);
    T::same('Event', json_decode((string) $one('SELECT settings_json FROM cms_content_types WHERE id = ?', [$typeId]), true)['schema']['type'] ?? null, 'ohne Angabe bleibt die Zuordnung');
    $export = $site->runPhp('echo json_encode((new \CMS\Services\Exchange\ContentTypeExchangeProvider())->exportBatch(\CMS\Services\ContentTypes\ExchangeFilter::fromArray([]), 0, 10)->records);');
    T::check(str_contains($export, '"schema":{"type":"Event"'), 'Zuordnung reist im Austauschpaket mit', substr($export, 0, 300));
    $post('/admin/content-types?action=type', 'admin-content-types-page', ['action' => 'save', 'id' => $typeId, 'label' => 'Kurse', 'route_prefix' => 'kurse', 'schema' => ['type' => '']] + $flags);
    T::same([], json_decode((string) $one('SELECT settings_json FROM cms_content_types WHERE id = ?', [$typeId]), true)['schema'] ?? null, 'Zuordnung entfernt');
    preg_match_all('/PHP (?:Fatal|Parse|Warning|Notice|Deprecated).*/', $site->logs(), $messages);
    T::same([], $messages[0], 'keine PHP-Meldungen');
});

T::finish();
