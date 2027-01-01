<?php
/**
 * Einstellungen einer GitHub-Verbindung (4.5.3) mit ihren Vorgaben. Unbekannte Werte fallen auf die Vorgabe zurück.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Services\Downloads\DownloadRepository;
use CMS\Services\Downloads\DownloadSettings;

if (!defined('ABSPATH')) {
    exit;
}

final class SourceSettings
{
    public const COLLECTION = 'collection';
    public const PROJECT = 'project';
    public const INTERVALS = ['off', 'daily', 'weekly'];

    /** Neue Ordner und Dateien */
    public const NEW_REPORT = 'report';
    public const NEW_DRAFT = 'draft';
    public const NEW_PUBLISH = 'publish';
    /** Änderungen an veröffentlichten Einträgen */
    public const UPDATES_APPLY = 'apply';
    public const UPDATES_REPORT = 'report';
    /** Link einer Datei: Ansicht oder direkter Download */
    public const FILE_VIEW = 'view';
    public const FILE_RAW = 'raw';
    /** Ein Projekt: Repository oder neuestes Release */
    public const TARGET_REPOSITORY = 'repository';
    public const TARGET_RELEASE = 'release';
    /** Link eines Projekts: Seite, ZIP des Quelltexts oder Datei nach Namensmuster */
    public const LINK_PAGE = 'page';
    public const LINK_ZIP = 'zip';
    public const LINK_ASSET = 'asset';

    private const CHOICES = [
        'new_entries' => [self::NEW_REPORT, self::NEW_DRAFT, self::NEW_PUBLISH],
        'updates' => [self::UPDATES_APPLY, self::UPDATES_REPORT],
        'file_link' => [self::FILE_VIEW, self::FILE_RAW],
        'target' => [self::TARGET_REPOSITORY, self::TARGET_RELEASE],
        'project_link' => [self::LINK_PAGE, self::LINK_ZIP, self::LINK_ASSET],
    ];
    private const MAX_EXTENSIONS = 30;

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $values
     * @return array{new_entries: string, updates: string, file_link: string, target: string, project_link: string, extensions: list<string>, pattern: string, prereleases: bool, access_level: string, access_roles: list<string>, access_plans: list<int>}
     */
    public static function normalize(array $values): array
    {
        $settings = [];
        foreach (self::CHOICES as $key => $choices) {
            $settings[$key] = in_array($values[$key] ?? null, $choices, true) ? $values[$key] : $choices[0];
        }
        if ($settings['target'] === self::TARGET_REPOSITORY && $settings['project_link'] === self::LINK_ASSET) {
            $settings['project_link'] = self::LINK_PAGE;
        }
        $extensions = $values['extensions'] ?? [];
        $extensions = is_string($extensions) ? (preg_split('/[\s,;]+/', $extensions) ?: []) : (is_array($extensions) ? $extensions : []);
        $extensions = array_map(static fn (mixed $extension): string => is_scalar($extension) ? ltrim(strtolower(trim((string) $extension)), '*.') : '', $extensions);
        $extensions = array_values(array_unique(array_filter($extensions, static fn (string $extension): bool => preg_match('/^[a-z0-9][a-z0-9_-]{0,19}\z/', $extension) === 1)));
        sort($extensions);
        $pattern = is_scalar($values['pattern'] ?? null) ? trim((string) $values['pattern']) : '';
        $level = $values['access_level'] ?? '';

        return $settings + [
            'extensions' => array_slice($extensions, 0, self::MAX_EXTENSIONS),
            'pattern' => preg_match('~^[^/\\\\\x00-\x1F\x7F]{1,120}\z~u', $pattern) === 1 ? $pattern : '*.zip',
            'prereleases' => DownloadSettings::toBool($values['prereleases'] ?? false),
            // Leer heißt: Vorgabe aus den Download-Einstellungen
            'access_level' => in_array($level, DownloadSettings::ACCESS_LEVELS, true) ? $level : '',
            'access_roles' => array_values(array_filter(is_array($values['access_roles'] ?? null) ? $values['access_roles'] : [], static fn (mixed $role): bool => is_string($role) && $role !== '')),
            'access_plans' => DownloadRepository::intList(is_array($values['access_plans'] ?? null) ? $values['access_plans'] : []),
        ];
    }

    /** Endung eines Dateinamens, klein und ohne Punkt */
    public static function extension(string $name): string
    {
        return strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    }
}
