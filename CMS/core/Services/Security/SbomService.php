<?php
/**
 * Stückliste der mitgelieferten Bibliotheken (SBOM) als CycloneDX 1.6 JSON (4.4.3, V50-61).
 *
 * Quelle ist das geprüfte Inventar {@see \CMS\AssetInventory}. Die Ausgabe hängt nur von der Version ab: gleiche Version, gleiche Datei.
 * Enthalten ist der Core; Plugins, Themes, PHP, Datenbank und Webserver der Installation nicht.
 */

declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\AssetInventory;
use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

final class SbomService
{
    public const FILE_NAME = '365CMS-%s-sbom.cdx.json';
    public const SECURITY_CONTACT = 'security@365cms.de';
    private const REPOSITORY = 'https://github.com/PS-PhinIT/365CMS.DE';

    /** Sammeleintrag des Inventars => einzelne Pakete */
    private const SPLIT = [
        'symfony/contracts (service, translation, event-dispatcher, http-client, deprecation)' => [
            'symfony/service-contracts', 'symfony/translation-contracts', 'symfony/event-dispatcher-contracts', 'symfony/http-client-contracts', 'symfony/deprecation-contracts',
        ],
    ];

    /** In einem Paket enthaltene Pakete (DOC/assets/README.md): Paket => [Name, Version, Lizenz, Adresse, purl ohne npm/Packagist] */
    private const NESTED = [
        '@tabler/core' => [
            ['bootstrap', '5.3.8', 'MIT', 'https://github.com/twbs/bootstrap'],
            ['@popperjs/core', '2.11.8', 'MIT', 'https://github.com/floating-ui/floating-ui'],
        ],
        'dompdf/dompdf' => [
            ['dejavu-fonts', '2.37', 'Bitstream-Vera', 'https://github.com/dejavu-fonts/dejavu-fonts', 'pkg:github/dejavu-fonts/dejavu-fonts@version_2_37'],
        ],
    ];

    public static function fileName(): string
    {
        return sprintf(self::FILE_NAME, Version::CURRENT);
    }

    public static function json(): string
    {
        return json_encode(self::document(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array<string, mixed> */
    public static function document(): array
    {
        $components = [];
        $dependencies = [];
        foreach (AssetInventory::libraries() as $library) {
            foreach (self::SPLIT[$library['name']] ?? [$library['name']] as $name) {
                $component = self::component($name, $library['version'], $library['license'], $library['url'], $library['purpose'], $library['change']);
                $components[$component['bom-ref']] = $component;
                $dependencies[$component['bom-ref']] = [];
                foreach (self::NESTED[$name] ?? [] as $nestedPackage) {
                    [$nestedName, $version, $license, $url] = $nestedPackage;
                    $nested = self::component($nestedName, $version, $license, $url, 'Enthalten in ' . $name, '', $nestedPackage[4] ?? '');
                    $components[$nested['bom-ref']] = $nested;
                    $dependencies[$nested['bom-ref']] = [];
                    $dependencies[$component['bom-ref']][] = $nested['bom-ref'];
                }
            }
        }
        ksort($components);
        ksort($dependencies);
        $root = 'pkg:github/ps-phinit/365cms.de@' . Version::CURRENT;
        $nestedRefs = array_merge(...array_values($dependencies));

        return [
            '$schema' => 'http://cyclonedx.org/schema/bom-1.6.schema.json',
            'bomFormat' => 'CycloneDX',
            'specVersion' => '1.6',
            'serialNumber' => 'urn:uuid:' . self::uuid($root),
            'version' => 1,
            'metadata' => [
                'timestamp' => Version::RELEASE_DATE . 'T00:00:00Z',
                'lifecycles' => [['phase' => 'build']],
                'component' => [
                    'type' => 'application',
                    'bom-ref' => $root,
                    'name' => '365CMS',
                    'version' => Version::CURRENT,
                    'licenses' => [['license' => ['id' => 'AGPL-3.0-or-later']]],
                    'purl' => $root,
                    'externalReferences' => [
                        ['type' => 'vcs', 'url' => self::REPOSITORY],
                        ['type' => 'website', 'url' => 'https://365cms.de'],
                        ['type' => 'security-contact', 'url' => 'mailto:' . self::SECURITY_CONTACT],
                        ['type' => 'advisories', 'url' => self::REPOSITORY . '/security'],
                    ],
                ],
            ],
            'components' => array_values($components),
            'dependencies' => [
                ['ref' => $root, 'dependsOn' => array_values(array_diff(array_keys($components), $nestedRefs))],
                ...array_map(static fn (string $ref, array $refs): array => ['ref' => $ref] + ($refs === [] ? [] : ['dependsOn' => $refs]), array_keys($dependencies), $dependencies),
            ],
            'compositions' => [['aggregate' => 'incomplete_first_party_only', 'assemblies' => [$root]]],
        ];
    }

    /** @return array<string, mixed> */
    private static function component(string $name, string $version, string $license, string $url, string $purpose, string $change, string $purl = ''): array
    {
        // „≈ 2.6.2 (lokal gebaut)“ → 2.6.2; die Anpassung steht unter `pedigree`.
        $version = preg_match('/\d+(?:\.\d+)+/', $version, $match) === 1 ? $match[0] : $version;
        // npm: `@bereich/name` oder ohne Schrägstrich; Packagist: `hersteller/name`
        $npm = $name[0] === '@' || !str_contains($name, '/');
        $purl = $purl !== '' ? $purl : 'pkg:' . ($npm ? 'npm' : 'composer') . '/' . str_replace('@', '%40', $name) . '@' . $version;
        $slash = strpos($name, '/');

        return ['type' => 'library', 'bom-ref' => $purl]
            + ($slash !== false ? ['group' => substr($name, 0, $slash)] : [])
            + [
                'name' => $slash !== false ? substr($name, $slash + 1) : $name,
                'version' => $version,
                'description' => $purpose,
                'scope' => 'required',
                'licenses' => [self::license($license)],
                'purl' => $purl,
            ]
            + ($change !== '' ? ['pedigree' => ['notes' => 'In 365CMS angepasst: ' . $change]] : [])
            + ['externalReferences' => [['type' => 'vcs', 'url' => $url]]];
    }

    /** @return array<string, mixed> */
    private static function license(string $license): array
    {
        $license = trim((string) preg_replace('/\s*\(.*\)$/', '', $license));
        $license = $license === 'LGPL-2.1' ? 'LGPL-2.1-only' : $license;

        return str_contains($license, ' / ') ? ['expression' => str_replace(' / ', ' OR ', $license)] : ['license' => ['id' => $license]];
    }

    /** UUID v5 (Namensraum URL), damit dieselbe Version dieselbe Seriennummer behält. */
    private static function uuid(string $name): string
    {
        $hash = sha1(hex2bin('6ba7b8119dad11d180b400c04fd430c8') . $name);

        return sprintf('%s-%s-5%s-%x%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 13, 3), (hexdec($hash[16]) & 3) | 8, substr($hash, 17, 3), substr($hash, 20, 12));
    }
}
