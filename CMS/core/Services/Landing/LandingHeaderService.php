<?php
declare(strict_types=1);

namespace CMS\Services\Landing;

use CMS\Json;
use CMS\Logger;

if (!defined('ABSPATH')) {
    exit;
}

final class LandingHeaderService
{
    private const ALLOWED_LOGO_POSITIONS = ['top', 'left'];
    private const ALLOWED_HEADER_LAYOUTS = ['standard', 'compact'];

    public function __construct(
        private readonly LandingRepository $repository,
        private readonly LandingSanitizer $sanitizer,
        private readonly LandingDefaultsProvider $defaults,
    ) {
    }

    /**
     * Werte für die Ausgabe: gespeicherte Angaben, sonst die Vorgaben.
     *
     * @return array<string, mixed>
     */
    public function getHeader(): array
    {
        try {
            $result = $this->repository->getSection('header');
            if ($result === null) {
                return $this->defaults->getDefaultHeader();
            }

            $data = Json::decodeArray($result['data'] ?? null, []);
            $data = is_array($data) ? $data : [];
            $buttons = is_array($data['header_buttons'] ?? null) ? $data['header_buttons'] : [];
            $firstButton = is_array($buttons[0] ?? null) ? $buttons[0] : [];

            return [
                'id' => (int)($result['id'] ?? 0),
                'title' => trim((string)($data['title'] ?? '')) ?: $this->defaults->siteName(),
                'subtitle' => $data['subtitle'] ?? '',
                // Bis 2.7 hieß das Feld `version`.
                'badge_text' => (string)($data['badge_text'] ?? $data['version'] ?? ''),
                'logo_position' => ($data['logo_position'] ?? '') ?: 'top',
                'header_layout' => ($data['header_layout'] ?? '') ?: 'standard',
                'description' => $data['description'] ?? '',
                'header_buttons' => $buttons,
                // Text und Adresse der ersten Schaltfläche, für fremde Themes.
                'cta_text' => (string)($firstButton['text'] ?? ''),
                'cta_url' => (string)($firstButton['url'] ?? ''),
                'bg_image' => (string)($data['bg_image'] ?? ''),
                // Frühere Felder für zwei Projektlinks. Die Verwaltung bietet sie als Schaltflächen an, fremde Themes lesen sie weiter.
                'github_url' => $data['github_url'] ?? '',
                'github_text' => $this->linkText($data, 'github', 'GitHub'),
                'gitlab_url' => $data['gitlab_url'] ?? '',
                'gitlab_text' => $this->linkText($data, 'gitlab', 'GitLab'),
                'version' => $data['version'] ?? '',
                'logo' => $data['logo'] ?? '',
                'colors' => LandingDefaultsProvider::merge($this->defaults->getDefaultColors(), is_array($data['colors'] ?? null) ? $data['colors'] : []),
            ];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing header could not be loaded.', [
                'exception' => $e,
            ]);
            return $this->defaults->getDefaultHeader();
        }
    }

    /** Übergebene Angaben speichern. Was fehlt, bleibt; was leer ist, wird leer gespeichert und heißt: Es gilt der Standard. */
    public function updateHeader(array $data): bool
    {
        $stored = $this->repository->getStoredData('header');
        $text = fn (string $field, int $length): string => $this->sanitizer->sanitizePlainText((string)($data[$field] ?? $stored[$field] ?? ''), $length);

        $buttons = $data['header_buttons'] ?? $stored['header_buttons'] ?? [];
        $buttons = is_array($buttons) ? array_values($buttons) : [];
        if (!isset($data['header_buttons']) && (isset($data['cta_text']) || isset($data['cta_url']))) {
            $first = is_array($buttons[0] ?? null) ? $buttons[0] : [];
            $first['text'] = (string)($data['cta_text'] ?? $first['text'] ?? '');
            $first['url'] = (string)($data['cta_url'] ?? $first['url'] ?? '');
            // Beide Felder leer: Button entfernen, die übrigen rücken nach.
            array_splice($buttons, 0, 1, trim($first['text'] . $first['url']) === '' ? [] : [$first]);
        }

        // Der Name der Website wird nicht festgeschrieben: getHeader() setzt ihn ein, und er soll einer Umbenennung folgen.
        $title = $text('title', 150);

        $payload = array_merge($stored, [
            'title' => $title === $this->defaults->siteName() ? '' : $title,
            'subtitle' => $text('subtitle', 200),
            'badge_text' => $this->sanitizer->sanitizePlainText((string)($data['badge_text'] ?? $stored['badge_text'] ?? $stored['version'] ?? ''), 60),
            'logo_position' => $this->sanitizer->sanitizeEnum((string)($data['logo_position'] ?? $stored['logo_position'] ?? ''), self::ALLOWED_LOGO_POSITIONS, ''),
            'header_layout' => $this->sanitizer->sanitizeEnum((string)($data['header_layout'] ?? $stored['header_layout'] ?? ''), self::ALLOWED_HEADER_LAYOUTS, ''),
            'description' => $this->sanitizer->normalizeHtml($data['description'] ?? $stored['description'] ?? ''),
            'header_buttons' => $this->sanitizer->sanitizeHeaderButtons($buttons),
            'bg_image' => isset($data['bg_image'])
                ? $this->normalizeAssetPath((string)$data['bg_image'])
                : (string)($stored['bg_image'] ?? ''),
            'github_url' => $this->sanitizer->sanitizeUrl((string)($data['github_url'] ?? $stored['github_url'] ?? '')),
            'github_text' => $text('github_text', 40),
            'gitlab_url' => $this->sanitizer->sanitizeUrl((string)($data['gitlab_url'] ?? $stored['gitlab_url'] ?? '')),
            'gitlab_text' => $text('gitlab_text', 40),
            'links_moved' => !empty($data['links_moved'] ?? $stored['links_moved'] ?? false),
            'version' => $text('version', 40),
            'logo' => isset($data['logo'])
                ? $this->sanitizer->sanitizeRelativeAssetPath((string)$data['logo'])
                : (string)($stored['logo'] ?? ''),
            'colors' => $this->mergeColors($stored, $data),
        ]);

        try {
            return $this->repository->upsertSection('header', $payload, 0);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing header could not be updated.', [
                'exception' => $e,
            ]);
            return false;
        }
    }

    /**
     * @return array<string, string>
     */
    public function getColors(): array
    {
        return $this->getHeader()['colors'];
    }

    public function updateColors(array $data): bool
    {
        return $this->updateHeader(array_intersect_key($data, $this->defaults->getDefaultColors()));
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $data
     * @return array<string, string> Farben; leer = Vorgabe
     */
    private function mergeColors(array $stored, array $data): array
    {
        $colors = is_array($stored['colors'] ?? null) ? $stored['colors'] : [];
        foreach (array_keys($this->defaults->getDefaultColors()) as $key) {
            if (array_key_exists($key, $data)) {
                $colors[$key] = $this->sanitizer->sanitizeColor((string)$data[$key], '');
            }
        }

        return $colors;
    }

    /** @param array<string, mixed> $data */
    private function linkText(array $data, string $service, string $label): string
    {
        return (string)($data[$service . '_text'] ?? '') ?: (trim((string)($data[$service . '_url'] ?? '')) !== '' ? $label : '');
    }

    private function normalizeAssetPath(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $url = $this->sanitizer->sanitizeUrl($value);
        if ($url !== '') {
            return $url;
        }

        return $this->sanitizer->sanitizeRelativeAssetPath($value);
    }
}
