<?php
/**
 * Strukturierte Daten für Standorte, Termine, Stellen und Produkte aus eigenen Feldern (4.4.2, V50-40).
 *
 * Ein eigener Inhaltstyp bekommt eine Art und je Angabe ein Feld oder einen festen Wert; beides steht unter `schema` in den
 * Einstellungen des Typs. Ausgegeben werden nur öffentliche, auf der Seite sichtbare Felder. Fehlt eine Pflichtangabe, entfällt die
 * Art ganz und die Seite behält ihre allgemeinen Angaben: Unvollständige Daten melden Suchmaschinen als Fehler.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\SEO;

use CMS\Services\Access\AccessDecision;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\CustomFields\CustomFieldDefinition;
use CMS\Services\Content\CustomFields\CustomFieldRenderer;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\Content\CustomFields\CustomFieldValidator;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;
use CMS\Services\Content\Types\ContentTypeDefinition;

if (!defined('ABSPATH')) {
    exit;
}

final class EntrySchema
{
    public const string FILTER = 'cms_entry_schema';

    private const array ADDRESS = [
        'street' => ['Straße und Hausnummer', 'text'],
        'postalCode' => ['Postleitzahl', 'text'],
        'locality' => ['Ort', 'text'],
        'region' => ['Bundesland oder Kanton', 'text'],
        'country' => ['Land (z. B. DE)', 'country'],
    ];

    /** Art => [Bezeichnung, Angabe => [Bezeichnung, Wertart]]. Pflichtangaben prüft build(). */
    public const array TYPES = [
        'LocalBusiness' => ['Standort', self::ADDRESS + [
            'telephone' => ['Telefon', 'phone'],
            'email' => ['E-Mail', 'email'],
            'url' => ['Webadresse des Standorts', 'url'],
            'openingHours' => ['Öffnungszeiten', 'hours'],
            'priceRange' => ['Preisniveau (z. B. €€)', 'text'],
            'latitude' => ['Breitengrad', 'number'],
            'longitude' => ['Längengrad', 'number'],
            'images' => ['Weitere Bilder', 'image'],
        ]],
        'Event' => ['Termin', [
            'startDate' => ['Beginn', 'date'],
            'endDate' => ['Ende', 'date'],
            'eventStatus' => ['Stand (geplant, abgesagt, verschoben)', 'eventStatus'],
            'locationName' => ['Name des Ortes', 'text'],
        ] + self::ADDRESS + [
            'onlineUrl' => ['Adresse der Online-Teilnahme', 'url'],
            'organizer' => ['Veranstalter', 'text'],
            'performer' => ['Mitwirkende', 'text'],
            'price' => ['Preis', 'number'],
            'currency' => ['Währung (z. B. EUR)', 'currency'],
            'availability' => ['Verfügbarkeit', 'availability'],
            'offerUrl' => ['Adresse für Karten oder Anmeldung', 'url'],
            'images' => ['Weitere Bilder', 'image'],
        ]],
        'JobPosting' => ['Stelle', [
            'employmentType' => ['Beschäftigungsart', 'employmentType'],
            'validThrough' => ['Bewerbungsschluss', 'date'],
            'company' => ['Unternehmen (leer: Name der Website)', 'text'],
            'companyUrl' => ['Webadresse des Unternehmens', 'url'],
        ] + self::ADDRESS + [
            'remote' => ['Vollständig im Homeoffice', 'boolean'],
            'salaryMin' => ['Gehalt von', 'number'],
            'salaryMax' => ['Gehalt bis', 'number'],
            'currency' => ['Währung (z. B. EUR)', 'currency'],
            'salaryUnit' => ['Gehalt je (Stunde, Monat, Jahr)', 'salaryUnit'],
        ]],
        'Product' => ['Produkt', [
            'price' => ['Preis', 'number'],
            'currency' => ['Währung (z. B. EUR)', 'currency'],
            'availability' => ['Verfügbarkeit', 'availability'],
            'priceValidUntil' => ['Preis gültig bis', 'date'],
            'offerUrl' => ['Adresse zum Kaufen', 'url'],
            'brand' => ['Marke', 'text'],
            'sku' => ['Artikelnummer', 'text'],
            'gtin' => ['GTIN (EAN)', 'gtin'],
            'images' => ['Weitere Bilder', 'image'],
        ]],
    ];

    /** Pflichtangaben der Art, im Admin gekennzeichnet. */
    public const array REQUIRED = [
        'LocalBusiness' => ['street', 'locality'],
        'Event' => ['startDate', 'locality'],
        'JobPosting' => ['locality', 'country'],
        'Product' => ['price', 'currency'],
    ];

    private const array TEXT_TYPES = [
        CustomFieldTypes::TEXT, CustomFieldTypes::TEXTAREA, CustomFieldTypes::SELECT, CustomFieldTypes::RADIO, CustomFieldTypes::BUTTON_GROUP,
        CustomFieldTypes::NUMBER, CustomFieldTypes::RANGE,
    ];

    /** Wertart => passende Feldtypen; Wertarten ohne Eintrag nehmen Textfelder. */
    private const array FIELD_TYPES = [
        'date' => [CustomFieldTypes::DATE, CustomFieldTypes::DATETIME],
        'number' => [CustomFieldTypes::NUMBER, CustomFieldTypes::RANGE],
        'url' => [CustomFieldTypes::URL, CustomFieldTypes::PAGE_LINK],
        'email' => [CustomFieldTypes::EMAIL],
        'phone' => [CustomFieldTypes::PHONE, CustomFieldTypes::TEXT],
        'image' => [CustomFieldTypes::IMAGE, CustomFieldTypes::GALLERY],
        'boolean' => [CustomFieldTypes::BOOLEAN],
        'hours' => [CustomFieldTypes::TEXT, CustomFieldTypes::TEXTAREA],
        'availability' => [...self::TEXT_TYPES, CustomFieldTypes::BOOLEAN],
    ];

    /** Wertarten, für die statt eines Feldes ein fester Wert gelten kann. */
    private const array FIXED = ['text', 'country', 'currency', 'url', 'email', 'phone', 'hours', 'employmentType', 'salaryUnit', 'availability', 'eventStatus'];

    /** Wertart => Wert nach schema.org => Schreibweisen (klein, ohne Leer- und Trennzeichen). */
    private const array CHOICES = [
        'employmentType' => [
            'FULL_TIME' => ['fulltime', 'vollzeit'],
            'PART_TIME' => ['parttime', 'teilzeit'],
            'CONTRACTOR' => ['contractor', 'freelancer', 'freiemitarbeit', 'selbstständig'],
            'TEMPORARY' => ['temporary', 'befristet', 'aushilfe'],
            'INTERN' => ['intern', 'internship', 'praktikum', 'werkstudent', 'ausbildung'],
            'VOLUNTEER' => ['volunteer', 'ehrenamt', 'ehrenamtlich'],
            'PER_DIEM' => ['perdiem', 'tageweise'],
            'OTHER' => ['other', 'sonstige', 'sonstiges', 'minijob'],
        ],
        'salaryUnit' => [
            'HOUR' => ['hour', 'stunde', 'stündlich'],
            'DAY' => ['day', 'tag', 'täglich'],
            'WEEK' => ['week', 'woche', 'wöchentlich'],
            'MONTH' => ['month', 'monat', 'monatlich'],
            'YEAR' => ['year', 'jahr', 'jährlich'],
        ],
        'availability' => [
            'InStock' => ['instock', 'auflager', 'verfügbar', 'lieferbar', 'vorrätig', 'ja', '1'],
            'OutOfStock' => ['outofstock', 'nichtauflager', 'nichtverfügbar', 'nichtlieferbar', 'vergriffen', 'nein', '0'],
            'SoldOut' => ['soldout', 'ausverkauft', 'ausgebucht'],
            'PreOrder' => ['preorder', 'vorbestellbar', 'vorbestellung'],
            'BackOrder' => ['backorder', 'nachbestellt'],
            'LimitedAvailability' => ['limitedavailability', 'begrenzt', 'wenigeverfügbar', 'restplätze'],
            'Discontinued' => ['discontinued', 'eingestellt', 'auslaufmodell'],
        ],
        'eventStatus' => [
            'EventScheduled' => ['eventscheduled', 'scheduled', 'geplant', 'findetstatt'],
            'EventCancelled' => ['eventcancelled', 'cancelled', 'canceled', 'abgesagt', 'entfällt'],
            'EventPostponed' => ['eventpostponed', 'postponed', 'verschoben'],
            'EventRescheduled' => ['eventrescheduled', 'rescheduled', 'neuertermin', 'verlegt'],
            'EventMovedOnline' => ['eventmovedonline', 'movedonline', 'jetztonline'],
        ],
    ];

    private const array COUNTRIES = [
        'deutschland' => 'DE', 'germany' => 'DE', 'österreich' => 'AT', 'austria' => 'AT', 'schweiz' => 'CH', 'switzerland' => 'CH',
        'liechtenstein' => 'LI', 'luxemburg' => 'LU', 'luxembourg' => 'LU', 'frankreich' => 'FR', 'france' => 'FR', 'italien' => 'IT', 'italy' => 'IT',
        'niederlande' => 'NL', 'netherlands' => 'NL', 'belgien' => 'BE', 'belgium' => 'BE', 'polen' => 'PL', 'poland' => 'PL',
        'tschechien' => 'CZ', 'czechia' => 'CZ', 'dänemark' => 'DK', 'denmark' => 'DK', 'spanien' => 'ES', 'spain' => 'ES',
    ];

    private const array DAYS = [
        'mo' => 'Monday', 'di' => 'Tuesday', 'mi' => 'Wednesday', 'do' => 'Thursday', 'fr' => 'Friday', 'sa' => 'Saturday', 'so' => 'Sunday',
        'tu' => 'Tuesday', 'we' => 'Wednesday', 'th' => 'Thursday', 'su' => 'Sunday',
    ];

    // ── Einstellung am Inhaltstyp ───────────────────────────────────────────

    /** Nimmt die Wertart dieses Feld auf? */
    public static function accepts(string $kind, CustomFieldDefinition $field): bool
    {
        return in_array($field->type, self::FIELD_TYPES[$kind] ?? self::TEXT_TYPES, true);
    }

    public static function allowsFixed(string $kind): bool
    {
        return in_array($kind, self::FIXED, true);
    }

    /**
     * Geprüfte Einstellung aus Formular, Austauschpaket oder Datenbank; leer ohne gültige Art.
     *
     * @return array{type: string, map: array<string, string>, fixed: array<string, string>}|array{}
     */
    public static function normalize(mixed $input): array
    {
        $type = is_array($input) && is_string($input['type'] ?? null) ? $input['type'] : '';
        if (!isset(self::TYPES[$type])) {
            return [];
        }
        $schema = ['type' => $type, 'map' => [], 'fixed' => []];
        foreach (self::TYPES[$type][1] as $property => [, $kind]) {
            $key = is_array($input['map'] ?? null) ? ($input['map'][$property] ?? '') : '';
            if (is_string($key) && preg_match(CustomFieldValueBag::KEY_PATTERN, $key) === 1) {
                $schema['map'][$property] = $key;
            }
            $fixed = self::allowsFixed($kind) && is_array($input['fixed'] ?? null) ? ($input['fixed'][$property] ?? '') : '';
            $fixed = is_string($fixed) ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $fixed)), 0, 255) : '';
            if ($fixed !== '') {
                $schema['fixed'][$property] = $fixed;
            }
        }

        return $schema;
    }

    // ── Ausgabe ─────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $entry Eintrag in der Sprache der Ausgabe: title, excerpt, featured_image, published_at, custom_fields_json
     * @param string $body fertiges HTML des Inhalts (Beschreibung einer Stelle)
     * @return array{type: string, data: array<string, mixed>|null, missing: list<string>}|null null ohne Einstellung am Typ
     */
    public static function forEntry(ContentTypeDefinition $type, array $entry, string $url, string $locale = 'de', string $body = ''): ?array
    {
        $schema = $type->schema;
        if ($schema === []) {
            return null;
        }
        // Eine Stellenanzeige braucht den vollen Text für alle; gesperrt gäbe es keine gültige Angabe (4.6.1).
        if ($schema['type'] === 'JobPosting' && ($entry[ContentAccess::KEY_STATE] ?? AccessDecision::FULL) !== AccessDecision::FULL) {
            return ['type' => $schema['type'], 'data' => null, 'missing' => []];
        }
        $public = CustomFieldService::getInstance()->publicValues((string) ($entry['custom_fields_json'] ?? ''), $type->key, $entry, $locale);
        $values = [];
        foreach (self::TYPES[$schema['type']][1] as $property => [, $kind]) {
            $value = null;
            $source = $public[$schema['map'][$property] ?? ''] ?? null;
            if ($source !== null && self::accepts($kind, $source['field'])) {
                $value = self::fieldValue($kind, $source['field'], $source['value'], $locale);
            }
            $value ??= isset($schema['fixed'][$property]) ? self::value($kind, $schema['fixed'][$property]) : null;
            if ($value !== null) {
                $values[$property] = $value;
            }
        }
        $result = self::build($schema['type'], $values, [
            'name' => trim((string) ($entry['title'] ?? '')),
            'description' => trim((string) ($entry['excerpt'] ?? '')),
            'body' => $body,
            'image' => trim((string) ($entry['featured_image'] ?? '')),
            'url' => $url,
            'published_at' => (string) ($entry['published_at'] ?? ''),
        ]);
        if ($result['data'] !== null) {
            $data = \CMS\Hooks::applyFilters(self::FILTER, $result['data'], $type->key, $entry, $locale);
            $result['data'] = is_array($data) && is_string($data['@type'] ?? null) ? $data : null;
        }

        return ['type' => $schema['type']] + $result;
    }

    /**
     * @param string|int|float|bool|list<string> $value
     * @return string|float|bool|list<mixed>|null
     */
    private static function fieldValue(string $kind, CustomFieldDefinition $field, string|int|float|bool|array $value, string $locale): string|float|bool|array|null
    {
        if ($kind === 'image') {
            return array_values(array_filter(array_map(self::absolute(...), array_map('strval', (array) $value)))) ?: null;
        }
        if (is_bool($value)) {
            return $kind === 'boolean' ? $value : self::value($kind, $value ? '1' : '0');
        }
        if ($field->type === CustomFieldTypes::PAGE_LINK) {
            $value = CustomFieldService::getInstance()->themeValue($field, $value, $locale);
        }
        if (is_array($value) || $value === null) {
            return null;
        }
        if (CustomFieldTypes::isNumeric($field->type)) {
            return self::value($kind, CustomFieldValidator::decimal($value));
        }
        if (CustomFieldTypes::isSingleChoice($field->type)) {
            // Der gespeicherte Wert oder seine Bezeichnung kann der Vorgabe entsprechen; im Fließtext gilt die Bezeichnung.
            return (isset(self::CHOICES[$kind]) ? self::value($kind, (string) $value) : null)
                ?? self::value($kind, CustomFieldRenderer::text($field, $value, $locale));
        }

        return self::value($kind, (string) $value);
    }

    /** Wert in der Schreibweise von schema.org; null, wenn er nicht passt. @return string|float|bool|list<mixed>|null */
    public static function value(string $kind, string $value): string|float|bool|array|null
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (isset(self::CHOICES[$kind])) {
            $needle = (string) preg_replace('/[\s_\-]+/u', '', mb_strtolower($value));
            foreach (self::CHOICES[$kind] as $choice => $spellings) {
                if (in_array($needle, $spellings, true) || $needle === (string) preg_replace('/_/', '', strtolower($choice))) {
                    return $choice;
                }
            }

            return null;
        }

        return match ($kind) {
            'number' => is_numeric($value) ? (float) $value : null,
            'date' => self::date($value),
            'url' => self::absolute($value),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : null,
            'phone' => preg_match('/\d.*\d.*\d/', $value) === 1 ? $value : null,
            'country' => self::COUNTRIES[mb_strtolower($value)] ?? (preg_match('/^[a-z]{2}$/i', $value) === 1 ? strtoupper($value) : null),
            'currency' => match (true) {
                in_array(mb_strtolower($value), ['€', 'euro'], true) => 'EUR',
                preg_match('/^[a-z]{3}$/i', $value) === 1 => strtoupper($value),
                default => null,
            },
            'gtin' => self::gtin($value),
            'hours' => self::openingHours($value),
            default => trim((string) preg_replace('/\s+/u', ' ', $value)),
        };
    }

    /**
     * @param array<string, mixed> $values geprüfte Angaben
     * @param array{name: string, description: string, body: string, image: string, url: string, published_at: string} $entry
     * @return array{data: array<string, mixed>|null, missing: list<string>}
     */
    public static function build(string $type, array $values, array $entry): array
    {
        $missing = $entry['name'] === '' ? ['Titel'] : [];
        $need = static function (string ...$properties) use (&$missing, $values, $type): void {
            foreach ($properties as $property) {
                if (!isset($values[$property])) {
                    $missing[] = self::TYPES[$type][1][$property][0];
                }
            }
        };
        $images = array_values(array_unique(array_filter([self::absolute($entry['image']), ...($values['images'] ?? [])])));
        $data = ['@type' => $type, 'name' => $entry['name'], 'description' => $entry['description'], 'url' => $entry['url'], 'image' => $images];

        switch ($type) {
            case 'LocalBusiness':
                $need('street', 'locality');
                $data['url'] = $values['url'] ?? $entry['url'];
                $data += [
                    'address' => self::address($values),
                    'telephone' => $values['telephone'] ?? null,
                    'email' => $values['email'] ?? null,
                    'priceRange' => $values['priceRange'] ?? null,
                    'openingHoursSpecification' => $values['openingHours'] ?? null,
                    'geo' => isset($values['latitude'], $values['longitude']) && abs($values['latitude']) <= 90 && abs($values['longitude']) <= 180
                        ? ['@type' => 'GeoCoordinates', 'latitude' => $values['latitude'], 'longitude' => $values['longitude']] : null,
                ];
                break;

            case 'Event':
                $need('startDate');
                $online = isset($values['onlineUrl']);
                if (!$online && !isset($values['locality'])) {
                    $missing[] = 'Ort oder Adresse der Online-Teilnahme';
                }
                $places = array_values(array_filter([
                    isset($values['locality']) ? ['@type' => 'Place', 'name' => $values['locationName'] ?? $values['locality'], 'address' => self::address($values)] : null,
                    $online ? ['@type' => 'VirtualLocation', 'url' => $values['onlineUrl']] : null,
                ]));
                $data += [
                    'startDate' => $values['startDate'] ?? null,
                    // Ein Ende vor dem Beginn wäre ungültig.
                    'endDate' => isset($values['endDate'], $values['startDate']) && self::notBefore($values['endDate'], $values['startDate']) ? $values['endDate'] : null,
                    'eventStatus' => 'https://schema.org/' . ($values['eventStatus'] ?? 'EventScheduled'),
                    'eventAttendanceMode' => 'https://schema.org/' . (count($places) > 1 ? 'MixedEventAttendanceMode' : ($online ? 'OnlineEventAttendanceMode' : 'OfflineEventAttendanceMode')),
                    'location' => count($places) > 1 ? $places : ($places[0] ?? null),
                    'organizer' => isset($values['organizer']) ? ['@type' => 'Organization', 'name' => $values['organizer']] : null,
                    'performer' => isset($values['performer']) ? ['@type' => 'PerformingGroup', 'name' => $values['performer']] : null,
                    'offers' => self::offer($values, $entry['url']),
                ];
                break;

            case 'JobPosting':
                $remote = ($values['remote'] ?? false) === true;
                $description = self::jobDescription($entry['body']) ?: $entry['description'];
                if ($description === '') {
                    $missing[] = 'Beschreibung (Inhalt oder Kurztext)';
                }
                $posted = self::date($entry['published_at']);
                if ($posted === null) {
                    $missing[] = 'Datum der Veröffentlichung';
                }
                $need('country', ...($remote ? [] : ['locality']));
                $data = [
                    '@type' => $type, 'title' => $entry['name'], 'description' => $description, 'url' => $entry['url'], 'datePosted' => $posted,
                    'validThrough' => $values['validThrough'] ?? null,
                    'employmentType' => $values['employmentType'] ?? null,
                    'hiringOrganization' => [
                        '@type' => 'Organization',
                        'name' => $values['company'] ?? self::siteName(),
                        'sameAs' => $values['companyUrl'] ?? (isset($values['company']) ? null : self::absolute('/')),
                    ],
                    'jobLocation' => isset($values['locality']) ? ['@type' => 'Place', 'address' => self::address($values)] : null,
                    'jobLocationType' => $remote ? 'TELECOMMUTE' : null,
                    'applicantLocationRequirements' => $remote && isset($values['country']) ? ['@type' => 'Country', 'name' => $values['country']] : null,
                    'baseSalary' => self::salary($values),
                ];
                break;

            case 'Product':
                $need('price', 'currency');
                $data += [
                    'brand' => isset($values['brand']) ? ['@type' => 'Brand', 'name' => $values['brand']] : null,
                    'sku' => $values['sku'] ?? null,
                    'gtin' => $values['gtin'] ?? null,
                    'offers' => self::offer($values, $entry['url']),
                ];
                if (isset($values['price']) && $data['offers'] === null && isset($values['currency'])) {
                    $missing[] = 'Preis ab 0';
                }
                break;
        }

        return ['data' => $missing === [] ? self::withoutEmpty($data) : null, 'missing' => $missing];
    }

    // ── Bausteine ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private static function address(array $values): array
    {
        return [
            '@type' => 'PostalAddress',
            'streetAddress' => $values['street'] ?? null,
            'postalCode' => $values['postalCode'] ?? null,
            'addressLocality' => $values['locality'] ?? null,
            'addressRegion' => $values['region'] ?? null,
            'addressCountry' => $values['country'] ?? null,
        ];
    }

    /** @param array<string, mixed> $values @return array<string, mixed>|null */
    private static function offer(array $values, string $url): ?array
    {
        if (!isset($values['price'], $values['currency']) || $values['price'] < 0) {
            return null;
        }

        return [
            '@type' => 'Offer',
            'price' => number_format($values['price'], 2, '.', ''),
            'priceCurrency' => $values['currency'],
            'availability' => isset($values['availability']) ? 'https://schema.org/' . $values['availability'] : null,
            'priceValidUntil' => isset($values['priceValidUntil']) ? substr($values['priceValidUntil'], 0, 10) : null,
            'url' => $values['offerUrl'] ?? $url,
        ];
    }

    /** @param array<string, mixed> $values @return array<string, mixed>|null */
    private static function salary(array $values): ?array
    {
        $min = $values['salaryMin'] ?? null;
        $max = $values['salaryMax'] ?? null;
        if (($min === null && $max === null) || !isset($values['currency'], $values['salaryUnit']) || ($min !== null && $max !== null && $max < $min)) {
            return null;
        }

        return [
            '@type' => 'MonetaryAmount',
            'currency' => $values['currency'],
            'value' => ['@type' => 'QuantitativeValue', 'unitText' => $values['salaryUnit']]
                + ($min !== null && $max !== null && $min !== $max ? ['minValue' => $min, 'maxValue' => $max] : ['value' => $min ?? $max]),
        ];
    }

    /** Ganzer Text der Stelle mit einfachen Absätzen und Listen; Suchmaschinen erwarten hier HTML. */
    private static function jobDescription(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|template|svg|iframe|form)\b[^>]*>.*?</\1>#is', ' ', $html);
        $html = strip_tags($html, ['p', 'br', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'strong', 'em']);
        $html = trim((string) preg_replace(['/<(\w+)\b[^>]*>/', '/\s+/u'], ['<$1>', ' '], $html));

        return trim(strip_tags($html)) !== '' ? $html : '';
    }

    /**
     * Zeilen wie „Mo–Fr 8:00–12:00, 13:00–17:00“ oder „Sa 9–13 Uhr“. Ein unlesbarer Teil verwirft alles: Halbe Öffnungszeiten wären falsch.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function openingHours(string $text): ?array
    {
        $week = array_slice(array_values(self::DAYS), 0, 7);
        $day = '(' . implode('|', array_keys(self::DAYS)) . ')[a-zä]*\.?';
        $hours = [];
        foreach (preg_split('/[\r\n;|]+/', mb_strtolower(strtr($text, ['–' => '-', '—' => '-', 'bis' => '-', 'Uhr' => '', 'uhr' => '']))) ?: [] as $line) {
            $line = trim($line, " \t,");
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(' . $day . '(?:\s*(?:-|,|\+|und|u\.|&)\s*' . $day . ')*)\s*:?\s*(.+)$/u', $line, $match) !== 1) {
                return null;
            }
            $rest = trim((string) end($match));
            if (preg_match('/^(?:geschlossen|ruhetag|closed)$/', $rest) === 1) {
                continue;
            }
            $days = [];
            foreach (preg_split('/\s*(?:,|\+|und|u\.|&)\s*/', $match[1]) ?: [] as $part) {
                $ends = array_map(static fn (string $name): int|false => array_search(self::DAYS[substr(trim($name), 0, 2)] ?? '', $week, true), explode('-', $part));
                if (in_array(false, $ends, true) || count($ends) > 2) {
                    return null;
                }
                for ($index = $ends[0]; ; $index = ($index + 1) % 7) {
                    $days[] = $week[$index];
                    if ($index === ($ends[1] ?? $ends[0])) {
                        break;
                    }
                }
            }
            foreach (preg_split('/\s*(?:,|und|&)\s*/', $rest) ?: [] as $span) {
                if (preg_match('/^(\d{1,2})(?:[:.](\d{2}))?\s*-\s*(\d{1,2})(?:[:.](\d{2}))?$/', trim($span), $time) !== 1) {
                    return null;
                }
                [$from, $fromMinutes, $to, $toMinutes] = [(int) $time[1], (int) ($time[2] ?? 0), (int) $time[3], (int) ($time[4] ?? 0)];
                if ($to === 24 && $toMinutes === 0) {
                    [$to, $toMinutes] = [23, 59];
                }
                if ($from > 23 || $to > 23 || $fromMinutes > 59 || $toMinutes > 59) {
                    return null;
                }
                $hours[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => array_values(array_unique($days)), 'opens' => sprintf('%02d:%02d', $from, $fromMinutes), 'closes' => sprintf('%02d:%02d', $to, $toMinutes)];
            }
        }

        return $hours !== [] ? $hours : null;
    }

    /** `2027-03-01` bleibt ein Tag, mit Uhrzeit kommt der Zeitversatz der Website dazu. */
    private static function date(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) {
            return $value;
        }
        $date = preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value) === 1 ? date_create_immutable($value) : false;

        return $date !== false ? $date->format('Y-m-d\TH:i:sP') : null;
    }

    private static function notBefore(string $end, string $start): bool
    {
        // Ein Tag ohne Uhrzeit reicht bis zu seinem Ende.
        return strlen($end) === 10 || strlen($start) === 10 ? strcmp(substr($end, 0, 10), substr($start, 0, 10)) >= 0 : strtotime($end) >= strtotime($start);
    }

    private static function gtin(string $value): ?string
    {
        $digits = (string) preg_replace('/[\s\-]+/', '', $value);
        if (preg_match('/^(?:\d{8}|\d{12,14})$/D', $digits) !== 1) {
            return null;
        }
        $sum = 0;
        foreach (array_reverse(str_split(substr($digits, 0, -1))) as $position => $digit) {
            $sum += (int) $digit * ($position % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) substr($digits, -1) ? $digits : null;
    }

    private static function absolute(string $url): ?string
    {
        if ($url !== '' && $url[0] === '/' && !str_starts_with($url, '//')) {
            // SITE_URL kann ein Unterverzeichnis enthalten; Pfade aus Feldern stehen schon mit ihm.
            $site = (array) parse_url((string) SITE_URL);
            $base = rtrim((string) ($site['path'] ?? ''), '/');
            $url = rtrim((string) SITE_URL, '/') . ($base !== '' && str_starts_with($url, $base . '/') ? substr($url, strlen($base)) : $url);
        }

        return preg_match('#^https?://[^\s"<>]+$#i', $url) === 1 ? $url : null;
    }

    private static function siteName(): string
    {
        $name = function_exists('get_option') ? trim((string) \get_option('seo_schema_org_name', '')) : '';

        return $name !== '' ? $name : (string) SITE_NAME;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private static function withoutEmpty(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value) && !array_is_list($value)) {
                $data[$key] = self::withoutEmpty($value);
            } elseif (is_array($value)) {
                $data[$key] = array_map(static fn (mixed $item): mixed => is_array($item) ? self::withoutEmpty($item) : $item, $value);
            }
            if ($data[$key] === null || $data[$key] === '' || $data[$key] === []) {
                unset($data[$key]);
            }
        }

        return $data;
    }
}
