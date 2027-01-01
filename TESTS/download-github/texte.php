<?php
/** Teil von download-github: Jeder Text der Verwaltung ist in beiden Sprachen da, mit gleichen Platzhaltern. */

declare(strict_types=1);

T::run('Texte der Verwaltung in beiden Sprachen', static function (): void {
    $texte = [];
    foreach (['de', 'en'] as $sprache) {
        preg_match_all('/^  "downloads\.((?:connections|source|github)\.[a-z_.]+)": "(.+)"$/m', (string) file_get_contents(ABSPATH . 'lang/' . $sprache . '.yaml'), $treffer);
        $texte[$sprache] = array_map(static function (string $text): array {
            preg_match_all('/%[sd]|\{[a-z]+\}/', $text, $platz);

            return $platz[0];
        }, array_combine($treffer[1], $treffer[2]));
    }
    T::same($texte['de'], $texte['en'], 'gleiche Namen und Platzhalter');
    $quellen = '';
    foreach ([...(glob(ABSPATH . 'admin/views/downloads/*.php') ?: []), ...(glob(ABSPATH . 'admin/views/downloads/connections/*.php') ?: []), ABSPATH . 'admin/modules/downloads/DownloadsModule.php', ABSPATH . 'admin/modules/downloads/DownloadSourcesModule.php'] as $datei) {
        $quellen .= file_get_contents($datei);
    }
    preg_match_all("/'downloads\.(connections\.[a-z_]*[a-z])'/", $quellen, $fest);
    // Grundform mit `_one` und `_many` aus count()
    $fehlt = array_filter(array_unique($fest[1]), static fn (string $name): bool => !isset($texte['de'][$name]) && !isset($texte['de'][$name . '_one'], $texte['de'][$name . '_many']));
    T::same([], array_values($fehlt), 'jeder benutzte Text ist da');
    preg_match_all("/'downloads\.(connections\.[a-z_]*_)'/", $quellen, $offen);
    $unbenutzt = array_filter(array_keys($texte['de']), static function (string $name) use ($fest, $offen, $quellen): bool {
        if (!str_starts_with($name, 'connections.') || in_array((string) preg_replace('/_(?:one|many)$/', '', $name), $fest[1], true) || in_array($name, $fest[1], true)) {
            return false;
        }

        return array_filter($offen[1], static fn (string $anfang): bool => str_starts_with($name, $anfang)) === [];
    });
    T::same([], array_values($unbenutzt), 'kein Text ohne Verwendung');
});
