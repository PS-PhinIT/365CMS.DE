<?php
/**
 * Liest zu einem Ziel (Ordner, Datei oder Projekt) die Werte, die von GitHub in den Download kommen (4.5.3).
 *
 * Ein Baum gehört immer zu genau einem gelesenen Commit ({@see GithubClient::branch()}). READMEs und der Blick auf Git LFS kosten je einen Abruf
 * bei raw.githubusercontent.com; alles andere kommt aus dem Baum und der Antwort zum Repository.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 *
 * @phpstan-import-type Source from SourceRepository
 * @phpstan-import-type Repository from GithubClient
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Services\Downloads\DownloadSecurity;
use CMS\Services\Downloads\DownloadSettings;

if (!defined('ABSPATH')) {
    exit;
}

final class TargetReader
{
    public const REPOSITORY = 'repository';

    /**
     * @param GithubClient|null $client null = nur Angaben aus dem Baum, ohne Kurztext und Blick auf Git LFS
     * @param Source $source
     * @param Repository $repository
     * @param array{commit_sha: string, tree_sha: string, committed_at: int} $commit
     */
    public function __construct(
        private readonly ?GithubClient $client,
        private readonly array $source,
        private readonly array $repository,
        private readonly array $commit,
        private readonly ?GithubTree $tree
    ) {
    }

    /** Folgt das Projekt den Releases statt dem Branch? */
    public static function followsReleases(array $source): bool
    {
        return $source['kind'] === SourceSettings::PROJECT && $source['settings']['target'] === SourceSettings::TARGET_RELEASE;
    }

    /** Prüfsumme des Ziels im gelesenen Stand, leer = gibt es dort nicht (mehr) als diese Art */
    public function sha(string $kind, string $path): string
    {
        if ($kind === self::REPOSITORY) {
            return $this->commit['tree_sha'];
        }
        $entry = $this->tree?->entry($path);

        return $entry !== null && $entry['kind'] === $kind ? $entry['sha'] : '';
    }

    /** Datum des gelesenen Commits in der Zeitzone der Website */
    public function stand(): string
    {
        return date('Y-m-d', $this->commit['committed_at']);
    }

    /** Prüfsumme über alles, wovon der Eintrag abhängt. Ist sie gleich, gibt es nichts zu tun. */
    public function basis(string $kind, string $path): string
    {
        $settings = $this->source['settings'];

        return hash('sha256', (string) json_encode([
            $this->repository['name'], $this->source['branch'], $kind, $path, $this->sha($kind, $path), $this->readme($kind, $path)['sha'] ?? '',
            $this->repository['license'], $this->repository['topics'], $kind === self::REPOSITORY ? $this->repository['description'] : '',
            $settings['file_link'], $settings['project_link'], $settings['target'], $settings['pattern'], $settings['prereleases'],
        ]));
    }

    public function link(string $kind, string $path, bool $lfs = false): string
    {
        $name = $this->repository['name'];
        $branch = $this->source['branch'];

        return match ($kind) {
            self::REPOSITORY => $this->source['settings']['project_link'] === SourceSettings::LINK_ZIP ? GithubAddress::branchZipUrl($name, $branch)
                : ($this->source['follow_default'] ? GithubAddress::repositoryUrl($name) : GithubAddress::folderUrl($name, $branch)),
            GithubTree::FILE => $this->source['settings']['file_link'] === SourceSettings::FILE_RAW && !$lfs ? GithubAddress::downloadUrl($name, $branch, $path) : GithubAddress::fileUrl($name, $branch, $path),
            default => GithubAddress::folderUrl($name, $branch, $path),
        };
    }

    /**
     * Link eines Ziels; Dateien aus Git LFS bekommen die Ansicht, denn der direkte Download wäre nur ein Verweis.
     *
     * @return array{url: string, lfs: bool}
     */
    public function checkedLink(string $kind, string $path): array
    {
        $entry = $kind === GithubTree::FILE && $this->source['settings']['file_link'] === SourceSettings::FILE_RAW ? $this->tree?->entry($path) : null;
        $lfs = $entry !== null && $this->client !== null && $this->client->isLfs($this->repository['name'], $this->commit['commit_sha'], $entry);

        return ['url' => $this->link($kind, $path, $lfs), 'lfs' => $lfs];
    }

    /** Taugt der Link als Ziel? */
    public static function assertLink(string $url): void
    {
        $problem = self::linkProblem($url);
        if ($problem !== null) {
            throw new SourceException('link_' . $problem);
        }
    }

    /** @return string|null `too_long`, `domain` oder null */
    public static function linkProblem(string $url): ?string
    {
        return GithubAddress::linkProblem($url, DownloadSettings::getInstance()->string('external_allowed_domains'));
    }

    /** Hat das Ziel einen Kurztext von GitHub? Dateien nicht. */
    public static function hasSummary(string $kind): bool
    {
        return $kind !== GithubTree::FILE;
    }

    /** @return string Kurztext; bei Ordnern der Anfang der README, leer ohne erkannte Lizenz */
    public function summary(string $kind, string $path): string
    {
        if ($kind === self::REPOSITORY) {
            return $this->repository['description'];
        }
        $readme = $this->readme($kind, $path);

        return $readme === null || $this->client === null || $this->repository['license'] === ''
            ? ''
            : GithubText::excerpt($this->client->readme($this->repository['name'], $this->commit['commit_sha'], $readme), $this->repository['license']);
    }

    /** @return array{path: string, name: string, kind: string, size: int, sha: string}|null */
    public function readme(string $kind, string $path): ?array
    {
        return $kind === GithubTree::FOLDER ? $this->tree?->readme($path) : null;
    }

    public function license(): string
    {
        return $this->repository['license'];
    }

    /** @return list<string> Themen als Namen der Schlagwörter */
    public function topics(): array
    {
        return $this->repository['topics'];
    }

    /** @return list<string> Slugs der Themen, wie DownloadService::resolveTagIds() sie bildet */
    public function topicSlugs(): array
    {
        return array_values(array_unique(array_filter(array_map(DownloadSecurity::slugify(...), $this->repository['topics']))));
    }

    /** Titel, wenn niemand einen anderen eingibt */
    public function title(string $kind, string $path): string
    {
        return $kind === self::REPOSITORY ? $this->repository['repo'] : basename($path);
    }

    /**
     * Alles für EntryWriter::create(); Titel, Adresse, Zugriff und bei Releases die Version ergänzt der Aufrufer.
     *
     * @return array{kind: string, path: string, sha: string, readme_sha: string, basis: string, title: string, slug: string, summary: string, license: string, tags: list<string>, version: string, release_date: string, changelog: string, url: string}
     * @throws SourceException|GithubException
     */
    public function describe(string $kind, string $path): array
    {
        $sha = $this->sha($kind, $path);
        if ($sha === '') {
            throw new SourceException('target_missing');
        }

        return [
            'kind' => $kind, 'path' => $path, 'sha' => $sha, 'readme_sha' => $this->readme($kind, $path)['sha'] ?? '', 'basis' => $this->basis($kind, $path),
            'title' => $this->title($kind, $path), 'slug' => '', 'summary' => self::hasSummary($kind) ? $this->summary($kind, $path) : '',
            'license' => $this->license(), 'tags' => $this->topics(), 'version' => '', 'release_date' => $this->stand(), 'changelog' => '', 'url' => $this->checkedLink($kind, $path)['url'],
        ];
    }
}
