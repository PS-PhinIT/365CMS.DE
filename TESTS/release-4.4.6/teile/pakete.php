<?php
declare(strict_types=1);

// Teil von release-4.4.6: Lizenz in allen öffentlichen Plugin- und Theme-Paketen.

$repo = dirname(__DIR__, 3);

T::run('Pakete: Lizenztext und einheitliche Kennung', static function () use ($repo): void {
    $license = (string) file_get_contents($repo . '/LICENSE');
    foreach (['plugins' => 'plugin.json', 'themes' => 'theme.json'] as $kind => $manifest) {
        $feed = json_decode((string) file_get_contents($repo . '/RELEASE/PUBLIC/' . $kind . '/index.json'), true);
        T::check(count($feed[$kind] ?? []) > 0, $kind . ': Feed enthält Pakete');
        foreach ($feed[$kind] ?? [] as $entry) {
            $slug = (string) $entry['slug'];
            $file = sprintf('%s/RELEASE/PUBLIC/%s/%s/%s-%s.zip', $repo, $kind, $slug, $slug, $entry['version']);
            T::same((string) $entry['sha256'], (string) hash_file('sha256', $file), $slug . ': Prüfsumme passt zum Feed');
            $zip = new ZipArchive();
            T::check($zip->open($file, ZipArchive::RDONLY) === true, $slug . ': Paket lesbar');
            $read = static fn (string $name): string => (string) $zip->getFromName($slug . '/' . $name);
            T::check($read('LICENSE') === $license, $slug . ': Lizenztext wie im CMS');
            foreach (['update.json', $manifest] as $json) {
                $data = json_decode($read($json), true) ?: [];
                T::same('AGPL-3.0-or-later', $data['license'] ?? '', $slug . '/' . $json . ': Kennung');
                T::same((string) $entry['version'], $data['version'] ?? '', $slug . '/' . $json . ': Version');
            }
            $header = substr($read($kind === 'themes' ? 'style.css' : $slug . '.php'), 0, 2000);
            T::check(preg_match('/^[ *]*License: AGPL-3\.0-or-later\r?$/m', $header) === 1, $slug . ': Kennung im Dateikopf');
            T::check(preg_match('/^[ *]*Version:\s+' . preg_quote((string) $entry['version'], '/') . '\r?$/m', $header) === 1, $slug . ': Version im Dateikopf');
            $zip->close();
        }
    }
    foreach (['plugins/cms-importer', 'themes/cms-default'] as $dir) {
        $data = json_decode((string) file_get_contents($repo . '/CMS/' . $dir . '/update.json'), true) ?: [];
        T::same('AGPL-3.0-or-later', $data['license'] ?? '', $dir . ': Kennung');
    }
});
