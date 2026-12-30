<?php
/**
 * Stückliste der mitgelieferten Bibliotheken (4.4.3, V50-61): Aufbau nach CycloneDX 1.6, vollständig gegenüber dem Inventar, Ausgabe über
 * CLI und Adminbereich.
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require ABSPATH . 'core/Version.php';
require ABSPATH . 'core/AssetInventory.php';
require ABSPATH . 'core/Services/Security/SbomService.php';

use CMS\AssetInventory;
use CMS\Services\Security\SbomService;

T::$verbose = in_array('-v', $argv ?? [], true);

$bom = SbomService::document();
$byRef = array_column($bom['components'], null, 'bom-ref');

T::run('Kopf', static function () use ($bom): void {
    T::same(['CycloneDX', '1.6', 1], [$bom['bomFormat'], $bom['specVersion'], $bom['version']], 'Format');
    T::check(preg_match('/^urn:uuid:[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $bom['serialNumber']) === 1, 'Seriennummer', $bom['serialNumber']);
    T::same(CMS\Version::CURRENT, $bom['metadata']['component']['version'], 'Version');
    T::check(in_array(['type' => 'security-contact', 'url' => 'mailto:security@365cms.de'], $bom['metadata']['component']['externalReferences'], true), 'Meldeadresse');
    T::check(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/.github/SECURITY.md'), SbomService::SECURITY_CONTACT), 'dieselbe Adresse wie in der Sicherheitsrichtlinie');
    T::same(SbomService::json(), SbomService::json(), 'gleiche Version, gleiche Datei');
});

T::run('Jedes Fremdpaket steht in der Stückliste', static function () use ($bom, $byRef): void {
    $names = array_map(static fn (array $component): string => (isset($component['group']) ? $component['group'] . '/' : '') . $component['name'], $bom['components']);
    foreach (AssetInventory::libraries() as $library) {
        $found = in_array($library['name'], $names, true) || (str_starts_with($library['name'], 'symfony/contracts') && in_array('symfony/service-contracts', $names, true));
        T::check($found, $library['name']);
    }
    T::same(count($bom['components']), count($byRef), 'eindeutige Kennungen');
    foreach ($bom['components'] as $component) {
        T::check(preg_match('/^\d+(\.\d+)+$/', $component['version']) === 1 && preg_match('#^pkg:(npm|composer|github)/[^\s@]+@[\w.]+$#', $component['purl']) === 1, $component['purl']);
        $license = $component['licenses'][0]['license']['id'] ?? $component['licenses'][0]['expression'] ?? '';
        T::check(preg_match('/^[A-Za-z0-9.\-]+( OR [A-Za-z0-9.\-]+)*$/', $license) === 1, $component['name'] . ': Lizenz ' . $license);
    }
    T::check(isset($byRef['pkg:npm/%40tabler/core@1.8.6']) || str_contains(implode(' ', array_keys($byRef)), 'pkg:npm/%40tabler/core@'), 'npm-Kennung mit Bereich');
    T::same('pkg:composer/firebase/php-jwt', strstr(implode(' ', preg_grep('/php-jwt/', array_keys($byRef))), '@', true), 'Packagist-Kennung');
    T::check(str_contains($byRef[array_values(preg_grep('#editorjs/link@#', array_keys($byRef)))[0]]['pedigree']['notes'] ?? '', 'new Function'), 'lokale Anpassung genannt');
});

T::run('In Paketen enthaltene Pakete stimmen mit den Dateien überein', static function () use ($bom): void {
    $versions = array_column($bom['components'], 'version', 'name');
    $tabler = (string) file_get_contents(ABSPATH . 'assets/tabler/js/tabler.min.js');
    T::check(str_contains($tabler, '"' . $versions['bootstrap'] . '"'), 'Bootstrap in Tabler');
    $font = (string) file_get_contents(ABSPATH . 'assets/dompdf/lib/fonts/DejaVuSans.ttf');
    T::check(str_contains($font, 'Version ' . $versions['dejavu-fonts']), 'DejaVu in dompdf');
});

T::run('Abhängigkeiten zeigen auf vorhandene Einträge', static function () use ($bom, $byRef): void {
    $refs = array_column($bom['dependencies'], 'ref');
    T::same(count($byRef) + 1, count(array_unique($refs)), 'ein Eintrag je Paket und für 365CMS');
    $used = array_merge(...array_map(static fn (array $entry): array => $entry['dependsOn'] ?? [], $bom['dependencies']));
    T::same([[], []], [array_diff($used, array_keys($byRef)), array_diff(array_keys($byRef), $used)], 'nichts fehlt, nichts hängt lose');
});

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}

T::run('Ausgabe über CLI und Adminbereich', static function (): void {
    $site = LiveSite::start('sbom');
    $site->request('/');
    $cli = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($site->dir . '/cli.php') . ' sbom:export --allow-root';
    T::same(json_decode(SbomService::json(), true), json_decode((string) shell_exec($cli . ' 2>/dev/null'), true), 'STDOUT ist die Datei, ohne weitere Zeilen');
    T::same('CycloneDX', json_decode((string) shell_exec($cli . ' --json 2>/dev/null'), true)['data']['sbom']['bomFormat'] ?? null, '--json');
    $admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $page = $site->request('/admin/monitor-assets', $admin)['body'];
    T::check(str_contains($page, 'export_sbom'), 'Schaltfläche');
    $file = $site->request('/admin/monitor-assets', $admin, ['csrf_token' => LiveSite::csrfToken($page, 'name="csrf_token"'), 'action' => 'export_sbom']);
    T::same([200, SbomService::json()], [$file['status'], $file['body']], 'Download');
});

T::finish();
