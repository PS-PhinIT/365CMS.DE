<?php
declare(strict_types=1);

namespace CMS\Services\Payments\EInvoice;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Ländercodes nach ISO 3166-1 alpha-2 für die E-Rechnung (4.6.0, BT-40 und BT-55).
 *
 * Streng: Nur ein vergebener Code oder ein bekannter Name (deutsch, englisch, übliche Schreibweisen) ergibt einen Code. Leere und
 * unbekannte Angaben ergeben null; geraten wird nicht, auch nicht Deutschland. Das einfache PDF nutzt diese Klasse nicht für Text: Dort
 * steht das Land, wie es eingegeben wurde, und InvoiceService::countryCode() behält seine bisherigen Antworten.
 */
final class CountryCodes
{
    /** Das Land fehlt. */
    public const MISSING = 'missing';
    /** Das Land ist kein vergebener Code und kein bekannter Name. */
    public const UNKNOWN = 'unknown';

    /** EU-Mitgliedstaaten. */
    public const EU = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU',
        'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    /** @var array<string, array{0: string, 1: string}> Code => [deutscher, englischer Name] */
    public const NAMES = [
        'AD' => ['Andorra', 'Andorra'], 'AE' => ['Vereinigte Arabische Emirate', 'United Arab Emirates'],
        'AF' => ['Afghanistan', 'Afghanistan'], 'AG' => ['Antigua und Barbuda', 'Antigua and Barbuda'], 'AI' => ['Anguilla', 'Anguilla'],
        'AL' => ['Albanien', 'Albania'], 'AM' => ['Armenien', 'Armenia'], 'AO' => ['Angola', 'Angola'],
        'AQ' => ['Antarktis', 'Antarctica'], 'AR' => ['Argentinien', 'Argentina'], 'AS' => ['Amerikanisch-Samoa', 'American Samoa'],
        'AT' => ['Österreich', 'Austria'], 'AU' => ['Australien', 'Australia'], 'AW' => ['Aruba', 'Aruba'],
        'AX' => ['Ålandinseln', 'Åland Islands'], 'AZ' => ['Aserbaidschan', 'Azerbaijan'],
        'BA' => ['Bosnien und Herzegowina', 'Bosnia and Herzegovina'], 'BB' => ['Barbados', 'Barbados'],
        'BD' => ['Bangladesch', 'Bangladesh'], 'BE' => ['Belgien', 'Belgium'], 'BF' => ['Burkina Faso', 'Burkina Faso'],
        'BG' => ['Bulgarien', 'Bulgaria'], 'BH' => ['Bahrain', 'Bahrain'], 'BI' => ['Burundi', 'Burundi'], 'BJ' => ['Benin', 'Benin'],
        'BL' => ['St. Barthélemy', 'St. Barthélemy'], 'BM' => ['Bermuda', 'Bermuda'], 'BN' => ['Brunei', 'Brunei'],
        'BO' => ['Bolivien', 'Bolivia'], 'BQ' => ['Karibische Niederlande', 'Caribbean Netherlands'], 'BR' => ['Brasilien', 'Brazil'],
        'BS' => ['Bahamas', 'Bahamas'], 'BT' => ['Bhutan', 'Bhutan'], 'BV' => ['Bouvetinsel', 'Bouvet Island'],
        'BW' => ['Botsuana', 'Botswana'], 'BY' => ['Belarus', 'Belarus'], 'BZ' => ['Belize', 'Belize'], 'CA' => ['Kanada', 'Canada'],
        'CC' => ['Kokosinseln', 'Cocos (Keeling) Islands'], 'CD' => ['Demokratische Republik Kongo', 'Democratic Republic of the Congo'],
        'CF' => ['Zentralafrikanische Republik', 'Central African Republic'], 'CG' => ['Republik Kongo', 'Republic of the Congo'],
        'CH' => ['Schweiz', 'Switzerland'], 'CI' => ['Côte d’Ivoire', 'Côte d’Ivoire'], 'CK' => ['Cookinseln', 'Cook Islands'],
        'CL' => ['Chile', 'Chile'], 'CM' => ['Kamerun', 'Cameroon'], 'CN' => ['China', 'China'], 'CO' => ['Kolumbien', 'Colombia'],
        'CR' => ['Costa Rica', 'Costa Rica'], 'CU' => ['Kuba', 'Cuba'], 'CV' => ['Cabo Verde', 'Cape Verde'],
        'CW' => ['Curaçao', 'Curaçao'], 'CX' => ['Weihnachtsinsel', 'Christmas Island'], 'CY' => ['Zypern', 'Cyprus'],
        'CZ' => ['Tschechien', 'Czechia'], 'DE' => ['Deutschland', 'Germany'], 'DJ' => ['Dschibuti', 'Djibouti'],
        'DK' => ['Dänemark', 'Denmark'], 'DM' => ['Dominica', 'Dominica'], 'DO' => ['Dominikanische Republik', 'Dominican Republic'],
        'DZ' => ['Algerien', 'Algeria'], 'EC' => ['Ecuador', 'Ecuador'], 'EE' => ['Estland', 'Estonia'], 'EG' => ['Ägypten', 'Egypt'],
        'EH' => ['Westsahara', 'Western Sahara'], 'ER' => ['Eritrea', 'Eritrea'], 'ES' => ['Spanien', 'Spain'],
        'ET' => ['Äthiopien', 'Ethiopia'], 'FI' => ['Finnland', 'Finland'], 'FJ' => ['Fidschi', 'Fiji'],
        'FK' => ['Falklandinseln', 'Falkland Islands'], 'FM' => ['Mikronesien', 'Micronesia'], 'FO' => ['Färöer', 'Faroe Islands'],
        'FR' => ['Frankreich', 'France'], 'GA' => ['Gabun', 'Gabon'], 'GB' => ['Vereinigtes Königreich', 'United Kingdom'],
        'GD' => ['Grenada', 'Grenada'], 'GE' => ['Georgien', 'Georgia'], 'GF' => ['Französisch-Guayana', 'French Guiana'],
        'GG' => ['Guernsey', 'Guernsey'], 'GH' => ['Ghana', 'Ghana'], 'GI' => ['Gibraltar', 'Gibraltar'],
        'GL' => ['Grönland', 'Greenland'], 'GM' => ['Gambia', 'Gambia'], 'GN' => ['Guinea', 'Guinea'],
        'GP' => ['Guadeloupe', 'Guadeloupe'], 'GQ' => ['Äquatorialguinea', 'Equatorial Guinea'], 'GR' => ['Griechenland', 'Greece'],
        'GS' => ['Südgeorgien und die Südlichen Sandwichinseln', 'South Georgia and South Sandwich Islands'],
        'GT' => ['Guatemala', 'Guatemala'], 'GU' => ['Guam', 'Guam'], 'GW' => ['Guinea-Bissau', 'Guinea-Bissau'],
        'GY' => ['Guyana', 'Guyana'], 'HK' => ['Hongkong', 'Hong Kong'],
        'HM' => ['Heard und McDonaldinseln', 'Heard and McDonald Islands'], 'HN' => ['Honduras', 'Honduras'],
        'HR' => ['Kroatien', 'Croatia'], 'HT' => ['Haiti', 'Haiti'], 'HU' => ['Ungarn', 'Hungary'], 'ID' => ['Indonesien', 'Indonesia'],
        'IE' => ['Irland', 'Ireland'], 'IL' => ['Israel', 'Israel'], 'IM' => ['Isle of Man', 'Isle of Man'], 'IN' => ['Indien', 'India'],
        'IO' => ['Britisches Territorium im Indischen Ozean', 'British Indian Ocean Territory'], 'IQ' => ['Irak', 'Iraq'],
        'IR' => ['Iran', 'Iran'], 'IS' => ['Island', 'Iceland'], 'IT' => ['Italien', 'Italy'], 'JE' => ['Jersey', 'Jersey'],
        'JM' => ['Jamaika', 'Jamaica'], 'JO' => ['Jordanien', 'Jordan'], 'JP' => ['Japan', 'Japan'], 'KE' => ['Kenia', 'Kenya'],
        'KG' => ['Kirgisistan', 'Kyrgyzstan'], 'KH' => ['Kambodscha', 'Cambodia'], 'KI' => ['Kiribati', 'Kiribati'],
        'KM' => ['Komoren', 'Comoros'], 'KN' => ['St. Kitts und Nevis', 'St. Kitts and Nevis'], 'KP' => ['Nordkorea', 'North Korea'],
        'KR' => ['Südkorea', 'South Korea'], 'KW' => ['Kuwait', 'Kuwait'], 'KY' => ['Kaimaninseln', 'Cayman Islands'],
        'KZ' => ['Kasachstan', 'Kazakhstan'], 'LA' => ['Laos', 'Laos'], 'LB' => ['Libanon', 'Lebanon'],
        'LC' => ['St. Lucia', 'St. Lucia'], 'LI' => ['Liechtenstein', 'Liechtenstein'], 'LK' => ['Sri Lanka', 'Sri Lanka'],
        'LR' => ['Liberia', 'Liberia'], 'LS' => ['Lesotho', 'Lesotho'], 'LT' => ['Litauen', 'Lithuania'],
        'LU' => ['Luxemburg', 'Luxembourg'], 'LV' => ['Lettland', 'Latvia'], 'LY' => ['Libyen', 'Libya'], 'MA' => ['Marokko', 'Morocco'],
        'MC' => ['Monaco', 'Monaco'], 'MD' => ['Republik Moldau', 'Moldova'], 'ME' => ['Montenegro', 'Montenegro'],
        'MF' => ['St. Martin', 'St. Martin'], 'MG' => ['Madagaskar', 'Madagascar'], 'MH' => ['Marshallinseln', 'Marshall Islands'],
        'MK' => ['Nordmazedonien', 'North Macedonia'], 'ML' => ['Mali', 'Mali'], 'MM' => ['Myanmar', 'Myanmar'],
        'MN' => ['Mongolei', 'Mongolia'], 'MO' => ['Macau', 'Macao'], 'MP' => ['Nördliche Marianen', 'Northern Mariana Islands'],
        'MQ' => ['Martinique', 'Martinique'], 'MR' => ['Mauretanien', 'Mauritania'], 'MS' => ['Montserrat', 'Montserrat'],
        'MT' => ['Malta', 'Malta'], 'MU' => ['Mauritius', 'Mauritius'], 'MV' => ['Malediven', 'Maldives'], 'MW' => ['Malawi', 'Malawi'],
        'MX' => ['Mexiko', 'Mexico'], 'MY' => ['Malaysia', 'Malaysia'], 'MZ' => ['Mosambik', 'Mozambique'],
        'NA' => ['Namibia', 'Namibia'], 'NC' => ['Neukaledonien', 'New Caledonia'], 'NE' => ['Niger', 'Niger'],
        'NF' => ['Norfolkinsel', 'Norfolk Island'], 'NG' => ['Nigeria', 'Nigeria'], 'NI' => ['Nicaragua', 'Nicaragua'],
        'NL' => ['Niederlande', 'Netherlands'], 'NO' => ['Norwegen', 'Norway'], 'NP' => ['Nepal', 'Nepal'], 'NR' => ['Nauru', 'Nauru'],
        'NU' => ['Niue', 'Niue'], 'NZ' => ['Neuseeland', 'New Zealand'], 'OM' => ['Oman', 'Oman'], 'PA' => ['Panama', 'Panama'],
        'PE' => ['Peru', 'Peru'], 'PF' => ['Französisch-Polynesien', 'French Polynesia'], 'PG' => ['Papua-Neuguinea', 'Papua New Guinea'],
        'PH' => ['Philippinen', 'Philippines'], 'PK' => ['Pakistan', 'Pakistan'], 'PL' => ['Polen', 'Poland'],
        'PM' => ['St. Pierre und Miquelon', 'St. Pierre and Miquelon'], 'PN' => ['Pitcairninseln', 'Pitcairn Islands'],
        'PR' => ['Puerto Rico', 'Puerto Rico'], 'PS' => ['Palästina', 'Palestine'], 'PT' => ['Portugal', 'Portugal'],
        'PW' => ['Palau', 'Palau'], 'PY' => ['Paraguay', 'Paraguay'], 'QA' => ['Katar', 'Qatar'], 'RE' => ['Réunion', 'Réunion'],
        'RO' => ['Rumänien', 'Romania'], 'RS' => ['Serbien', 'Serbia'], 'RU' => ['Russland', 'Russia'], 'RW' => ['Ruanda', 'Rwanda'],
        'SA' => ['Saudi-Arabien', 'Saudi Arabia'], 'SB' => ['Salomonen', 'Solomon Islands'], 'SC' => ['Seychellen', 'Seychelles'],
        'SD' => ['Sudan', 'Sudan'], 'SE' => ['Schweden', 'Sweden'], 'SG' => ['Singapur', 'Singapore'],
        'SH' => ['St. Helena', 'St. Helena'], 'SI' => ['Slowenien', 'Slovenia'],
        'SJ' => ['Spitzbergen und Jan Mayen', 'Svalbard and Jan Mayen'], 'SK' => ['Slowakei', 'Slovakia'],
        'SL' => ['Sierra Leone', 'Sierra Leone'], 'SM' => ['San Marino', 'San Marino'], 'SN' => ['Senegal', 'Senegal'],
        'SO' => ['Somalia', 'Somalia'], 'SR' => ['Suriname', 'Suriname'], 'SS' => ['Südsudan', 'South Sudan'],
        'ST' => ['São Tomé und Príncipe', 'São Tomé and Príncipe'], 'SV' => ['El Salvador', 'El Salvador'],
        'SX' => ['Sint Maarten', 'Sint Maarten'], 'SY' => ['Syrien', 'Syria'], 'SZ' => ['Eswatini', 'Eswatini'],
        'TC' => ['Turks- und Caicosinseln', 'Turks and Caicos Islands'], 'TD' => ['Tschad', 'Chad'],
        'TF' => ['Französische Süd- und Antarktisgebiete', 'French Southern Territories'], 'TG' => ['Togo', 'Togo'],
        'TH' => ['Thailand', 'Thailand'], 'TJ' => ['Tadschikistan', 'Tajikistan'], 'TK' => ['Tokelau', 'Tokelau'],
        'TL' => ['Timor-Leste', 'Timor-Leste'], 'TM' => ['Turkmenistan', 'Turkmenistan'], 'TN' => ['Tunesien', 'Tunisia'],
        'TO' => ['Tonga', 'Tonga'], 'TR' => ['Türkei', 'Turkey'], 'TT' => ['Trinidad und Tobago', 'Trinidad and Tobago'],
        'TV' => ['Tuvalu', 'Tuvalu'], 'TW' => ['Taiwan', 'Taiwan'], 'TZ' => ['Tansania', 'Tanzania'], 'UA' => ['Ukraine', 'Ukraine'],
        'UG' => ['Uganda', 'Uganda'], 'UM' => ['Amerikanische Überseeinseln', 'U.S. Outlying Islands'],
        'US' => ['Vereinigte Staaten', 'United States'], 'UY' => ['Uruguay', 'Uruguay'], 'UZ' => ['Usbekistan', 'Uzbekistan'],
        'VA' => ['Vatikanstadt', 'Vatican City'], 'VC' => ['St. Vincent und die Grenadinen', 'St. Vincent and Grenadines'],
        'VE' => ['Venezuela', 'Venezuela'], 'VG' => ['Britische Jungferninseln', 'British Virgin Islands'],
        'VI' => ['Amerikanische Jungferninseln', 'U.S. Virgin Islands'], 'VN' => ['Vietnam', 'Vietnam'], 'VU' => ['Vanuatu', 'Vanuatu'],
        'WF' => ['Wallis und Futuna', 'Wallis and Futuna'], 'WS' => ['Samoa', 'Samoa'], 'YE' => ['Jemen', 'Yemen'],
        'YT' => ['Mayotte', 'Mayotte'], 'ZA' => ['Südafrika', 'South Africa'], 'ZM' => ['Sambia', 'Zambia'],
        'ZW' => ['Simbabwe', 'Zimbabwe'],
    ];

    /** Übliche Schreibweisen neben NAMES, schon vereinheitlicht wie in normalize(). */
    private const ALIASES = [
        'BRD' => 'DE', 'BUNDESREPUBLIK DEUTSCHLAND' => 'DE', 'FEDERAL REPUBLIC OF GERMANY' => 'DE', 'REPUBLIK OESTERREICH' => 'AT',
        'SCHWEIZERISCHE EIDGENOSSENSCHAFT' => 'CH', 'SUISSE' => 'CH', 'SVIZZERA' => 'CH', 'FUERSTENTUM LIECHTENSTEIN' => 'LI',
        'DIE NIEDERLANDE' => 'NL', 'THE NETHERLANDS' => 'NL', 'HOLLAND' => 'NL', 'NEDERLAND' => 'NL', 'BELGIQUE' => 'BE', 'BELGIË' => 'BE',
        'ITALIA' => 'IT', 'ESPAÑA' => 'ES', 'POLSKA' => 'PL', 'DANMARK' => 'DK', 'SVERIGE' => 'SE', 'NORGE' => 'NO', 'SUOMI' => 'FI',
        'TSCHECHISCHE REPUBLIK' => 'CZ', 'CZECH REPUBLIC' => 'CZ', 'SLOWAKISCHE REPUBLIK' => 'SK', 'SLOVAK REPUBLIC' => 'SK',
        'REPUBLIK IRLAND' => 'IE', 'REPUBLIC OF IRELAND' => 'IE', 'EL' => 'GR', 'MOLDAU' => 'MD', 'MOLDAWIEN' => 'MD',
        'UK' => 'GB', 'GROSSBRITANNIEN' => 'GB', 'GREAT BRITAIN' => 'GB', 'ENGLAND' => 'GB', 'SCHOTTLAND' => 'GB', 'SCOTLAND' => 'GB', 'WALES' => 'GB',
        'USA' => 'US', 'VEREINIGTE STAATEN VON AMERIKA' => 'US', 'UNITED STATES OF AMERICA' => 'US', 'TUERKIYE' => 'TR',
        'WEISSRUSSLAND' => 'BY', 'RUSSISCHE FOEDERATION' => 'RU', 'RUSSIAN FEDERATION' => 'RU', 'ELFENBEINKUESTE' => 'CI', 'IVORY COAST' => 'CI',
        'KAP VERDE' => 'CV', 'VATIKAN' => 'VA', 'VAE' => 'AE', 'UAE' => 'AE', 'REPUBLIK KOREA' => 'KR', 'REPUBLIC OF KOREA' => 'KR',
    ];

    /** @var array<string, string>|null vereinheitlichter Name => Code */
    private static ?array $index = null;

    private function __construct()
    {
    }

    /** Ländercode zu Code oder Name; null bei leerer oder unbekannter Angabe (Unterschied: problem()). */
    public static function code(string $country): ?string
    {
        $value = self::normalize($country);
        if (isset(self::NAMES[$value])) {
            return $value;
        }
        if (self::$index === null) {
            self::$index = self::ALIASES;
            foreach (self::NAMES as $code => $names) {
                foreach ($names as $name) {
                    self::$index[self::normalize($name)] = $code;
                }
            }
        }

        return self::$index[$value] ?? null;
    }

    /** Warum code() null liefert: MISSING, UNKNOWN oder '' bei einer brauchbaren Angabe. */
    public static function problem(string $country): string
    {
        return self::code($country) !== null ? '' : (trim($country) === '' ? self::MISSING : self::UNKNOWN);
    }

    /** Ist der Wert genau ein vergebener Code in Großbuchstaben (Auswahlfeld, XML)? */
    public static function isCode(string $code): bool
    {
        return isset(self::NAMES[$code]);
    }

    public static function isEu(string $code): bool
    {
        return in_array($code, self::EU, true);
    }

    /** Name zum Code; Deutsch, sonst Englisch. Unbekannter Code: leer. */
    public static function name(string $code, string $locale = 'de'): string
    {
        return self::NAMES[$code][$locale === 'de' ? 0 : 1] ?? '';
    }

    /**
     * Länder für ein Auswahlfeld, nach Namen sortiert.
     *
     * @return array<string, string> Code => Name
     */
    public static function options(string $locale = 'de'): array
    {
        $options = [];
        foreach (array_keys(self::NAMES) as $code) {
            $options[$code] = self::name($code, $locale);
        }
        uasort($options, static fn (string $a, string $b): int => strcmp(self::sortKey($a), self::sortKey($b)));

        return $options;
    }

    private static function sortKey(string $name): string
    {
        return strtr(mb_strtoupper($name, 'UTF-8'), ['Ä' => 'A', 'Å' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'É' => 'E', 'Ô' => 'O']);
    }

    /** Großbuchstaben, einfache Leerzeichen, Umlaute ausgeschrieben, „und“ und „and“ wie „&“. Ungültiges UTF-8 ergibt eine leere Zeichenkette. */
    private static function normalize(string $country): string
    {
        $value = trim((string) preg_replace('/[\p{Z}\p{C}]+/u', ' ', $country));
        $value = strtr(mb_strtoupper($value, 'UTF-8'), ['Ä' => 'AE', 'Ö' => 'OE', 'Ü' => 'UE', 'ẞ' => 'SS', '’' => "'"]);

        return (string) preg_replace('/ (?:UND|AND) /', ' & ', $value);
    }
}
