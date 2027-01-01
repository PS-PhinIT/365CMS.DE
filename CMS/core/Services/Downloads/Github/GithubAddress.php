<?php
/**
 * Adressen bei GitHub (4.5.3): eingegebene Adressen zerlegen und Links bauen.
 *
 * Die Eingabe wird nie abgerufen (S454-01). Wo der Branch aufhört und der Ordner anfängt, weiß erst GitHub: Bis dahin steht beides
 * zusammen in `refPath`, splitRef() trennt es (GithubClient::resolve()).
 *
 * @package CMSv2\Core\Services\Downloads\Github
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Services\Downloads\DownloadSecurity;

if (!defined('ABSPATH')) {
    exit;
}

final class GithubAddress
{
    public const REPOSITORY = 'repository';
    public const FOLDER = 'folder';
    public const FILE = 'file';

    /** Spalte `external_url` und isAllowedExternalUrl() */
    public const MAX_URL = 500;
    private const MAX_INPUT = 2000;
    private const WEB = 'https://github.com/';
    private const NAME = '~^[A-Za-z0-9][A-Za-z0-9_-]{0,99}/[A-Za-z0-9._-]{1,100}\z~';

    /** @param string $refPath Branch und Pfad, entschlüsselt, ohne Schrägstrich am Rand; leer beim Repository */
    private function __construct(
        public readonly string $owner,
        public readonly string $repo,
        public readonly string $type,
        public readonly string $refPath
    ) {
    }

    /** @throws GithubException Grund `address_*`; die Meldung nennt, wo es geht, die passende Adresse */
    public static function parse(string $input): self
    {
        $input = trim($input);
        if ($input === '') {
            throw new GithubException('address_empty');
        }
        if (strlen($input) > self::MAX_INPUT || preg_match('/[\x00-\x1F\x7F\\\\]/', $input) === 1 || !mb_check_encoding($input, 'UTF-8')
            || preg_match('~^(?:([a-z][a-z0-9+.-]*)://)?([^/?#]*)([^?#]*)~i', $input, $match) !== 1
        ) {
            throw new GithubException('address_invalid');
        }
        [, $scheme, $authority, $path] = $match;
        if (str_contains($authority, '@')) {
            throw new GithubException('address_credentials');
        }
        if (!in_array(strtolower($scheme), ['', 'http', 'https'], true)) {
            throw new GithubException('address_invalid');
        }
        $host = strtolower((string) preg_replace('/:(?:80|443)\z/', '', $authority));
        if ($host === 'gist.github.com') {
            throw new GithubException('address_gist');
        }
        if ($host !== 'github.com' && $host !== 'www.github.com') {
            throw new GithubException('address_host');
        }

        $parts = array_values(array_filter(array_map('rawurldecode', explode('/', $path)), static fn (string $part): bool => $part !== ''));
        $owner = $parts[0] ?? '';
        $repo = (string) preg_replace('/\.git\z/i', '', $parts[1] ?? '');
        if ($repo === '') {
            throw new GithubException('address_owner');
        }
        $name = $owner . '/' . $repo;
        if (!self::isName($name)) {
            throw new GithubException('address_invalid');
        }

        $page = strtolower($parts[2] ?? '');
        $rest = implode('/', array_slice($parts, 3));
        if (str_starts_with($rest, 'refs/heads/')) {
            $rest = substr($rest, 11);
        }
        $known = ['{url}' => self::repositoryUrl($name)];
        if ($page === '') {
            return new self($owner, $repo, self::REPOSITORY, '');
        }
        if (in_array($page, ['releases', 'tags'], true) || str_starts_with($rest, 'refs/tags/')) {
            throw new GithubException('address_tag', $known);
        }
        if (in_array($page, ['commit', 'commits'], true) || (in_array($page, ['tree', 'blob', 'raw', 'blame'], true) && preg_match('~^[0-9a-f]{40}(?:/|\z)~i', $rest) === 1)) {
            throw new GithubException('address_commit', $known);
        }
        if (!in_array($page, ['tree', 'blob', 'raw', 'blame'], true)) {
            throw new GithubException('address_page', $known);
        }
        if ($rest !== '' && !self::isPath($rest)) {
            throw new GithubException('address_invalid');
        }

        return new self($owner, $repo, $rest === '' ? self::REPOSITORY : ($page === 'tree' ? self::FOLDER : self::FILE), $rest);
    }

    public function name(): string
    {
        return $this->owner . '/' . $this->repo;
    }

    /**
     * Längster Branch, der an einem Schrägstrich von `$refPath` endet.
     *
     * @param list<string> $branches
     * @return array{branch: string, path: string}|null
     */
    public static function splitRef(string $refPath, array $branches): ?array
    {
        $found = null;
        foreach ($branches as $branch) {
            if ($branch !== '' && ($refPath === $branch || str_starts_with($refPath, $branch . '/')) && strlen($branch) > strlen((string) $found)) {
                $found = $branch;
            }
        }

        return $found === null ? null : ['branch' => $found, 'path' => (string) substr($refPath, strlen($found) + 1)];
    }

    /** `besitzer/repository` in gültiger Schreibweise? */
    public static function isName(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1 && trim(explode('/', $name)[1], '.') !== '';
    }

    /** Relativer Pfad ohne leere Teile, `.`, `..`, Steuerzeichen und Rückstrich; alles andere ist bei GitHub erlaubt. */
    public static function isPath(string $path): bool
    {
        return $path !== '' && mb_check_encoding($path, 'UTF-8') && preg_match('~[\x00-\x1F\x7F\\\\]|(?:^|/)\.{0,2}(?:/|\z)~', $path) !== 1;
    }

    /** Jeder Teil einzeln kodiert (S454-08). */
    public static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    // ── Links ──────────────────────────────────────────────────────────────

    public static function repositoryUrl(string $name): string
    {
        return self::WEB . self::encodePath($name);
    }

    /** Seite eines Ordners; ohne Pfad die des Branches */
    public static function folderUrl(string $name, string $branch, string $path = ''): string
    {
        return self::repositoryUrl($name) . '/tree/' . self::encodePath($branch . ($path !== '' ? '/' . $path : ''));
    }

    /** Ansicht einer Datei */
    public static function fileUrl(string $name, string $branch, string $path): string
    {
        return self::repositoryUrl($name) . '/blob/' . self::encodePath($branch . '/' . $path);
    }

    /** Direkter Download einer Datei; `refs/heads` schließt einen gleichnamigen Tag aus */
    public static function downloadUrl(string $name, string $branch, string $path): string
    {
        return self::repositoryUrl($name) . '/raw/refs/heads/' . self::encodePath($branch . '/' . $path);
    }

    public static function branchZipUrl(string $name, string $branch): string
    {
        return self::repositoryUrl($name) . '/archive/refs/heads/' . self::encodePath($branch) . '.zip';
    }

    public static function tagZipUrl(string $name, string $tag): string
    {
        return self::repositoryUrl($name) . '/archive/refs/tags/' . self::encodePath($tag) . '.zip';
    }

    public static function releasesUrl(string $name): string
    {
        return self::repositoryUrl($name) . '/releases';
    }

    /**
     * Warum ein Link nicht als Ziel eines Downloads taugt: `too_long`, `domain` (nicht in den erlaubten Zieldomains) oder null.
     *
     * @param string $allowlist Einstellung `external_allowed_domains`
     */
    public static function linkProblem(string $url, string $allowlist): ?string
    {
        if (strlen($url) > self::MAX_URL) {
            return 'too_long';
        }

        return DownloadSecurity::isAllowedExternalUrl($url, $allowlist) ? null : 'domain';
    }
}
