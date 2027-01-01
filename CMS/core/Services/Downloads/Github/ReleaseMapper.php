<?php
/**
 * Releases eines Projekts auf Versionen abbilden (4.5.3, D45-73, D45-74): Versionsnummern, Namensmuster, Vorabversionen, gelöschte Releases
 * und die Frage, welche Version aktuell ist. Ohne Datenbank und ohne Abruf; geschrieben wird in EntryWriter.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 *
 * @phpstan-import-type Release from GithubClient
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Services\Downloads\DownloadSecurity;
use CMS\Services\Downloads\DownloadService;

if (!defined('ABSPATH')) {
    exit;
}

final class ReleaseMapper
{
    public const LINKED = 'linked';
    public const WAITING = 'waiting';
    public const SKIPPED = 'skipped';
    public const WITHDRAWN = 'withdrawn';

    private const MAX_NUMBER = 50;
    private const CUT_NUMBER = 41;
    /** `changelog` fasst 65.535 Byte. */
    private const MAX_NOTES_BYTES = 60000;

    private function __construct()
    {
    }

    // ── Versionsnummern ────────────────────────────────────────────────────

    /** Versionsnummer zu einem Tag, noch ohne Blick auf andere Versionen */
    public static function number(string $tag): string
    {
        $number = DownloadSecurity::normalizeVersion($tag, 1000);

        return match (true) {
            $number === '' => 'release-' . self::mark($tag),
            strlen($number) > self::MAX_NUMBER => self::distinct($number, $tag),
            default => $number,
        };
    }

    /** Dieselbe Nummer mit Prüfsumme des Tags, wenn ein anderes Release sie schon trägt */
    public static function distinct(string $number, string $tag): string
    {
        return substr($number, 0, self::CUT_NUMBER) . '-' . self::mark($tag);
    }

    /**
     * Freie Nummer für ein Release
     *
     * @param array<string, int> $taken Nummer klein => Kennung des Release, 0 = von Hand angelegt
     * @return string|null null = gehört einer von Hand angelegten Version
     */
    public static function freeNumber(string $tag, int $releaseId, array $taken): ?string
    {
        $number = self::number($tag);
        foreach ([$number, self::distinct($number, $tag)] as $candidate) {
            $owner = $taken[strtolower($candidate)] ?? $releaseId;
            if ($owner === $releaseId) {
                return $candidate;
            }
            if ($owner === 0) {
                return null;
            }
        }

        return null;
    }

    /**
     * Nummer eines Ordners, einer Datei oder eines Repositorys: das Datum des Stands, bei einer gleichen eigenen Version mit `-2`.
     *
     * @param list<string> $others Nummern der übrigen Versionen dieses Downloads
     */
    public static function standNumber(string $date, array $others): string
    {
        $others = array_map('strtolower', $others);
        $number = $date;
        for ($suffix = 2; in_array($number, $others, true); $suffix++) {
            $number = $date . '-' . $suffix;
        }

        return $number;
    }

    private static function mark(string $tag): string
    {
        return substr(hash('sha256', $tag), 0, 8);
    }

    // ── Links ──────────────────────────────────────────────────────────────

    /**
     * Dateien eines Release, auf die das Namensmuster passt. `*` steht für beliebig viele Zeichen, `?` für eines; Groß und klein ist gleich.
     *
     * @param Release $release
     * @return list<array{id: int, name: string, size: int, url: string}>
     */
    public static function assets(array $release, string $pattern): array
    {
        $expression = '~^' . strtr(preg_quote($pattern, '~'), ['\*' => '.*', '\?' => '.']) . '\z~iu';

        return array_values(array_filter($release['assets'], static fn (array $asset): bool => preg_match($expression, $asset['name']) === 1));
    }

    /**
     * Link eines Release nach den Einstellungen; null = keine oder mehr als eine Datei passt
     *
     * @param Release $release
     * @param array<string, mixed> $settings
     */
    public static function link(array $release, array $settings): ?string
    {
        if ($settings['project_link'] === SourceSettings::LINK_ASSET) {
            $assets = self::assets($release, (string) $settings['pattern']);

            return count($assets) === 1 ? $assets[0]['url'] : null;
        }

        return $settings['project_link'] === SourceSettings::LINK_ZIP ? $release['zip_url'] : $release['url'];
    }

    /**
     * Werte der Version, bereinigt wie beim Speichern
     *
     * @param Release $release
     * @return array{release_date: string, changelog: string}
     */
    public static function fields(array $release): array
    {
        return ['release_date' => date('Y-m-d', $release['published_at']), 'changelog' => DownloadService::plainText(mb_strcut($release['notes'], 0, self::MAX_NOTES_BYTES, 'UTF-8'), GithubText::NOTES, true)];
    }

    // ── Abgleich ───────────────────────────────────────────────────────────

    /**
     * Was ist mit den Releases zu tun?
     *
     * Neu ist ein Release nur, wenn seine Kennung unbekannt ist und es nach dem zuerst übernommenen erschien. Gelöscht heißt es nur, wenn es in
     * den Zeitraum der gelesenen Seite fällt und dort fehlt.
     *
     * @param string $name `besitzer/repository`
     * @param array<string, mixed> $settings
     * @param array<int, array{id: int, release_id: int, tag: string, version_id: int|null, state: string, fields: array<string, string>, published_at: string}> $known
     * @param list<array<string, mixed>> $versions Zeilen aus `downloads_versions`
     * @param array{releases: list<Release>, size: int, complete: bool, oldest: int} $list
     * @param Release|null $latest Release, das GitHub als neuestes nennt
     * @return array{adopt: list<array{release: Release, number: string, url: string}>, update: list<array{release_id: int, version_id: int, tag: string, state: string, fields: array<string, string>}>, waiting: list<array{release: Release, matches: int, fresh: bool}>, skipped: list<array{release: Release, fresh: bool}>, withdrawn: list<int>, forget: list<int>, current: int|null}
     */
    public static function plan(string $name, array $settings, array $known, array $versions, array $list, ?array $latest): array
    {
        $plan = ['adopt' => [], 'update' => [], 'waiting' => [], 'skipped' => [], 'withdrawn' => [], 'forget' => [], 'current' => null];
        $pool = array_column($list['releases'], null, 'id');
        if ($latest !== null) {
            $pool += [$latest['id'] => $latest];
        }
        uasort($pool, static fn (array $a, array $b): int => $a['published_at'] <=> $b['published_at'] ?: $a['id'] <=> $b['id']);
        $allowed = array_filter($pool, static fn (array $release): bool => !$release['prerelease'] || $settings['prereleases'] === true);

        $byVersion = [];
        $taken = [];
        $links = [];
        $current = 0;
        foreach ($known as $row) {
            if ($row['version_id'] !== null) {
                $byVersion[$row['version_id']] = $row['release_id'];
            }
        }
        foreach ($versions as $version) {
            $id = (int) $version['id'];
            $taken[strtolower((string) $version['version'])] = $byVersion[$id] ?? 0;
            $links[$id] = (string) $version['external_url'];
            $current = (int) ($version['current_flag'] ?? 0) === 1 ? $id : $current;
        }

        $newest = $settings['prereleases'] === true ? (array_key_last($allowed) ?? 0) : ($latest['id'] ?? 0);
        $since = $known === [] ? null : min(array_map(static fn (array $row): int => (int) strtotime($row['published_at']), $known));

        foreach ($allowed as $id => $release) {
            $row = $known[$id] ?? null;
            $fresh = $row === null;
            if ($fresh ? ($since === null ? $id !== $newest : $release['published_at'] <= $since) : !in_array($row['state'], [self::WAITING, self::SKIPPED], true)) {
                continue;
            }
            $url = self::link($release, $settings);
            if ($url === null) {
                $plan['waiting'][] = ['release' => $release, 'matches' => count(self::assets($release, (string) $settings['pattern'])), 'fresh' => $fresh];
                continue;
            }
            $number = self::freeNumber($release['tag'], $id, $taken);
            if ($number === null) {
                $plan['skipped'][] = ['release' => $release, 'fresh' => $fresh];
                continue;
            }
            $taken[strtolower($number)] = $id;
            $plan['adopt'][] = ['release' => $release, 'number' => $number, 'url' => $url];
        }

        $usable = [];
        foreach ($plan['adopt'] as $adopt) {
            $usable[$adopt['release']['id']] = $adopt['release']['published_at'];
        }
        $gone = [];
        foreach ($known as $id => $row) {
            $published = (int) strtotime($row['published_at']);
            $missing = !isset($pool[$id]) && $list['size'] > 0 && ($list['complete'] || $published > $list['oldest']);
            if ($row['version_id'] === null) {
                if ($missing && in_array($row['state'], [self::WAITING, self::SKIPPED], true)) {
                    $plan['forget'][] = $id;
                }
                continue;
            }
            if ($missing || (!isset($pool[$id]) && $row['state'] === self::WITHDRAWN)) {
                $gone[$row['version_id']] = true;
                if ($row['state'] !== self::WITHDRAWN) {
                    $plan['withdrawn'][] = $id;
                }
                $plan['update'][] = ['release_id' => $id, 'version_id' => $row['version_id'], 'tag' => $row['tag'], 'state' => self::WITHDRAWN, 'fields' => ['external_url' => GithubAddress::releasesUrl($name)]];
                continue;
            }
            $usable[$id] = $published;
            $fields = [];
            $tag = $row['tag'];
            if (isset($pool[$id])) {
                $fields = self::fields($pool[$id]);
                $url = self::link($pool[$id], $settings);
                if ($url !== null) {
                    $fields['external_url'] = $url;
                }
                if ($pool[$id]['tag'] !== $tag) {
                    $tag = $pool[$id]['tag'];
                    $number = self::freeNumber($tag, $id, $taken);
                    if ($number !== null) {
                        $fields['version'] = $number;
                        $taken[strtolower($number)] = $id;
                    }
                }
            } elseif ($tag !== '' && !SourceRepository::leadsTo($links[$row['version_id']] ?? '', $name) && $settings['project_link'] !== SourceSettings::LINK_ASSET) {
                // Älter als die gelesene Seite: Nur der Umzug des Repositorys ändert den Link.
                $fields['external_url'] = $settings['project_link'] === SourceSettings::LINK_ZIP ? GithubAddress::tagZipUrl($name, $tag) : GithubAddress::releasesUrl($name) . '/tag/' . GithubAddress::encodePath($tag);
            }
            $plan['update'][] = ['release_id' => $id, 'version_id' => $row['version_id'], 'tag' => $tag, 'state' => self::LINKED, 'fields' => $fields];
        }

        // Ohne Liste ist nur das neueste reguläre Release bekannt; eine spätere Vorabversion bleibt dann aktuell.
        if ($list['size'] === 0 && $settings['prereleases'] === true && $usable !== [] && ($usable[$newest] ?? 0) < max($usable)) {
            $newest = 0;
        }
        if (isset($usable[$newest])) {
            $plan['current'] = $newest;
        } elseif (isset($gone[$current]) && $usable !== []) {
            arsort($usable);
            $plan['current'] = (int) array_key_first($usable);
        }

        return $plan;
    }
}
