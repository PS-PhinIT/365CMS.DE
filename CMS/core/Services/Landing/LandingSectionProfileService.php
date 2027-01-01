<?php
declare(strict_types=1);

namespace CMS\Services\Landing;

use CMS\Json;
use CMS\Logger;

if (!defined('ABSPATH')) {
    exit;
}

final class LandingSectionProfileService
{
    private const ALLOWED_CONTENT_TYPES = ['features', 'text', 'posts'];
    private const ALLOWED_ICON_LAYOUTS = ['top', 'left'];
    private const ALLOWED_SHADOWS = ['none', 'sm', 'md', 'lg'];
    private const ALLOWED_COLUMNS = ['auto', '2', '3', '4'];
    private const ALLOWED_PADDINGS = ['sm', 'md', 'lg', 'xl'];
    private const ALLOWED_BORDER_WIDTHS = ['0', '1px', '2px', '3px'];

    public function __construct(
        private readonly LandingRepository $repository,
        private readonly LandingSanitizer $sanitizer,
        private readonly LandingDefaultsProvider $defaults,
    ) {
    }

    /** Fehlende Abschnitte anlegen: leer bis auf die Schalter (4.5.1). */
    public function ensureDefaultSections(): void
    {
        $this->repository->ensureSingleSectionRecord('content', [], 50);
        $this->repository->ensureSingleSectionRecord('footer', ['show_footer' => true], 99);
        $this->repository->ensureSingleSectionRecord('design', [], 90);
        $this->repository->ensureSingleSectionRecord('settings', $this->defaults->getDefaultSettings(), 100);
    }

    /**
     * @return array<string, mixed>
     */
    public function getFooter(): array
    {
        try {
            $result = $this->repository->getSection('footer');
            if ($result === null) {
                return $this->defaults->getDefaultFooter();
            }

            $data = Json::decodeArray($result['data'] ?? null, []);
            $data = is_array($data) ? $data : [];

            return [
                'id' => (int)($result['id'] ?? 0),
                'content' => $data['content'] ?? '',
                'button_text' => $data['button_text'] ?? '',
                'button_url' => $data['button_url'] ?? '',
                'copyright' => $data['copyright'] ?? '',
                'show_footer' => $data['show_footer'] ?? true,
            ];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing footer profile could not be loaded.', [
                'exception' => $e,
            ]);
            return $this->defaults->getDefaultFooter();
        }
    }

    public function updateFooter(array $data): bool
    {
        $payload = [
            'content' => $this->sanitizer->normalizeHtml($data['footer_content'] ?? ''),
            'button_text' => $this->sanitizer->sanitizePlainText((string)($data['footer_button_text'] ?? ''), 60),
            'button_url' => $this->sanitizer->sanitizeUrl((string)($data['footer_button_url'] ?? '')),
            'copyright' => $this->sanitizer->sanitizeCopyright((string)($data['footer_copyright'] ?? '')),
            'show_footer' => !empty($data['show_footer']),
        ];

        try {
            return $this->repository->upsertSection('footer', $payload, 99);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing footer profile could not be updated.', [
                'exception' => $e,
            ]);
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getContentSettings(): array
    {
        try {
            $result = $this->repository->getSection('content');
            if ($result === null) {
                return $this->defaults->getDefaultContentSettings();
            }

            $data = Json::decodeArray($result['data'] ?? null, []);
            $data = is_array($data) ? $data : [];

            return [
                'id' => (int)($result['id'] ?? 0),
                'content_type' => ($data['content_type'] ?? '') ?: 'features',
                'content_text' => $data['content_text'] ?? '',
                'posts_count' => max(1, (int)(($data['posts_count'] ?? '') ?: 5)),
            ];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing content settings could not be loaded.', [
                'exception' => $e,
            ]);
            return $this->defaults->getDefaultContentSettings();
        }
    }

    /** Was fehlt, bleibt; leer heißt Standard (Karten, fünf Beiträge). */
    public function updateContentSettings(array $data): bool
    {
        $stored = $this->repository->getStoredData('content');
        $count = trim((string)($data['posts_count'] ?? $stored['posts_count'] ?? ''));
        $payload = [
            'content_type' => $this->sanitizer->sanitizeEnum((string)($data['content_type'] ?? $stored['content_type'] ?? ''), self::ALLOWED_CONTENT_TYPES, ''),
            'content_text' => $this->sanitizer->normalizeHtml($data['content_text'] ?? $stored['content_text'] ?? ''),
            'posts_count' => $count === '' ? '' : max(1, min(50, (int)$count)),
        ];

        try {
            return $this->repository->upsertSection('content', $payload, 50);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing content settings could not be updated.', [
                'exception' => $e,
            ]);
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        try {
            $result = $this->repository->getSection('settings');
            if ($result === null) {
                return $this->defaults->getDefaultSettings();
            }

            $data = Json::decodeArray($result['data'] ?? null, []);
            $data = is_array($data) ? $data : [];

            return array_merge($this->defaults->getDefaultSettings(), $data, ['id' => (int)($result['id'] ?? 0)]);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing settings could not be loaded.', [
                'exception' => $e,
            ]);
            return $this->defaults->getDefaultSettings();
        }
    }

    public function updateSettings(array $data): bool
    {
        $payload = [
            'show_header' => isset($data['show_header']),
            'show_content' => isset($data['show_content']),
            'show_footer_section' => isset($data['show_footer_section']),
            'landing_slug' => $this->sanitizer->sanitizeLandingSlug((string)($data['landing_slug'] ?? '')),
            'maintenance_mode' => isset($data['maintenance_mode']),
        ];

        try {
            return $this->repository->upsertSection('settings', $payload, 100);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing settings could not be updated.', [
                'exception' => $e,
            ]);
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getDesign(): array
    {
        try {
            $result = $this->repository->getSection('design');
            if ($result === null) {
                return $this->defaults->getDefaultDesign();
            }

            $data = Json::decodeArray($result['data'] ?? null, []);
            $data = is_array($data) ? $data : [];
            $merged = LandingDefaultsProvider::merge($this->defaults->getDefaultDesign(), $data);
            $merged['id'] = (int)($result['id'] ?? 0);
            return $merged;
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing design settings could not be loaded.', [
                'exception' => $e,
            ]);
            return $this->defaults->getDefaultDesign();
        }
    }

    /** Was fehlt, bleibt; leere und unbrauchbare Angaben werden leer gespeichert und heißen: Es gilt der Standard. */
    public function updateDesign(array $data): bool
    {
        $enum = fn (array $allowed): \Closure => fn (string $value): string => $this->sanitizer->sanitizeEnum($value, $allowed, '');
        $color = fn (string $value): string => $this->sanitizer->sanitizeColor($value, '');
        $number = static fn (int $max): \Closure => static fn (string $value): int|string => preg_match('/^[+-]?\d+$/D', $value) === 1 ? max(0, min($max, (int)$value)) : '';
        $rules = [
            'card_border_radius' => $number(48),
            'button_border_radius' => $number(50),
            'card_icon_layout' => $enum(self::ALLOWED_ICON_LAYOUTS),
            'card_border_color' => $color,
            'card_border_width' => $enum(self::ALLOWED_BORDER_WIDTHS),
            'card_shadow' => $enum(self::ALLOWED_SHADOWS),
            'feature_columns' => $enum(self::ALLOWED_COLUMNS),
            'hero_padding' => $enum(self::ALLOWED_PADDINGS),
            'feature_padding' => $enum(self::ALLOWED_PADDINGS),
            'footer_bg' => $color,
            'footer_text_color' => $color,
            'content_section_bg' => $color,
        ];

        $designData = $this->repository->getStoredData('design');
        foreach ($rules as $key => $clean) {
            if (array_key_exists($key, $data)) {
                $designData[$key] = $clean(trim((string)$data[$key]));
            }
        }

        try {
            return $this->repository->upsertSection('design', $designData, 90);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('landing')->warning('Landing design settings could not be updated.', [
                'exception' => $e,
            ]);
            return false;
        }
    }
}
