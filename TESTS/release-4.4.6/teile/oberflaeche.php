<?php
declare(strict_types=1);

// Teil von release-4.4.6: Farben im Adminbereich, Begrüßung.

$repo = dirname(__DIR__, 3);

T::run('Farbtöne: Schrift mindestens 4,5:1 auf jeder Fläche, jeder Ton definiert', static function () use ($repo): void {
    $luminance = static function (string $hex): float {
        [$r, $g, $b] = array_map(static function (string $part): float {
            $value = hexdec($part) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    };
    $css = (string) file_get_contents($repo . '/CMS/assets/css/admin-tabler.css');
    preg_match_all('/--cms-(sidebar-bg|sidebar-hover|page-bg):\s+(#[0-9a-f]{6})/', $css, $surfaces);
    preg_match_all('/\.(cms-tone-\w+)\s*\{ --cms-tone: (#[0-9a-f]{6}); --cms-tone-soft: (#[0-9a-f]{6})/', $css, $tones, PREG_SET_ORDER);
    T::same([3, 7], [count($surfaces[2]), count($tones)], 'Flächen und Töne gefunden');
    foreach ($tones as [, $name, $color, $soft]) {
        foreach ([...$surfaces[2], $soft] as $surface) {
            $pair = [$luminance($color), $luminance($surface)];
            T::check((max($pair) + 0.05) / (min($pair) + 0.05) >= 4.5, "{$name} auf {$surface}");
        }
    }
    preg_match_all("/^        '(\w+)' => \[/m", (string) file_get_contents($repo . '/CMS/core/Services/AdminMenu/IconTone.php'), $used);
    T::same([], array_diff(array_map(static fn (string $tone): string => 'cms-tone-' . $tone, $used[1]), array_column($tones, 1)), 'jeder verwendete Ton steht im CSS');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446oberflaeche');
$pdo = $site->pdo();
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);

T::run('Adminbereich: Begrüßung mit Namen, Farbton je Bereich', static function () use ($site, $jar, $pdo): void {
    $pdo->exec("UPDATE cms_users SET display_name = 'Mara <Lindner>' WHERE username = 'admin'");
    $body = $site->request('/admin', $jar)['body'];
    T::check(preg_match('/Guten (Morgen|Tag|Abend),\s+Mara &lt;Lindner&gt;/', $body) === 1, 'Name statt „im Admin“');
    T::check(str_contains($body, 'dashboard-primary-metric cms-tone-'), 'Kennzahlen mit Farbton');
    T::check(str_contains($site->request('/admin/media', $jar)['body'], 'class="cms-main cms-tone-teal"'), 'Seitenkopf im Ton des Bereichs');
});

$assertCleanLogs($site);
