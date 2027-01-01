<?php
declare(strict_types=1);

namespace CMS\Services\Landing;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Was die Website ausgibt, solange nichts gespeichert ist. Seit 4.5.1 ohne eigene Texte: Der Titel ist der Name der Website, alles
 * andere ist leer. Farben und Aufbau haben feste Werte. In die Datenbank kommen diese Vorgaben nicht; die Verwaltung zeigt nur, was
 * gespeichert ist ({@see LandingRepository::getStoredData()}).
 */
final class LandingDefaultsProvider
{
    /** Gespeicherte Farben und Aufbauwerte über die Vorgaben legen; leere Angaben zählen nicht. */
    public static function merge(array $defaults, array $stored): array
    {
        return array_merge($defaults, array_filter($stored, static fn (mixed $value): bool => $value !== null && $value !== ''));
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaultHeader(): array
    {
        return [
            'id' => null,
            'title' => $this->siteName(),
            'subtitle' => '',
            'badge_text' => '',
            'logo_position' => 'top',
            'header_layout' => 'standard',
            'description' => '',
            'header_buttons' => [],
            'cta_text' => '',
            'cta_url' => '',
            'bg_image' => '',
            'github_url' => '',
            'github_text' => '',
            'gitlab_url' => '',
            'gitlab_text' => '',
            'version' => '',
            'logo' => '',
            'colors' => $this->getDefaultColors(),
        ];
    }

    public function siteName(): string
    {
        return function_exists('cms_get_site_name') ? \cms_get_site_name() : (defined('SITE_NAME') ? (string) SITE_NAME : '');
    }

    /**
     * Neue Websites beginnen ohne Karten.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getDefaultFeatures(): array
    {
        return [];
    }

    /**
     * @return array<string, string>
     */
    public function getDefaultColors(): array
    {
        return [
            'hero_gradient_start' => '#1e293b',
            'hero_gradient_end' => '#0f172a',
            'hero_border' => '#3b82f6',
            'hero_text' => '#ffffff',
            'features_bg' => '#f8fafc',
            'feature_card_bg' => '#ffffff',
            'feature_card_hover' => '#3b82f6',
            'primary_button' => '#3b82f6',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaultFooter(): array
    {
        return [
            'id' => null,
            'content' => '',
            'button_text' => '',
            'button_url' => '',
            'copyright' => '',
            'show_footer' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaultContentSettings(): array
    {
        return [
            'id' => null,
            'content_type' => 'features',
            'content_text' => '',
            'posts_count' => 5,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaultSettings(): array
    {
        return [
            'id' => null,
            'show_header' => true,
            'show_content' => true,
            'show_footer_section' => true,
            'landing_slug' => '',
            'maintenance_mode' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaultDesign(): array
    {
        return [
            'id' => null,
            'card_border_radius' => 18,
            'button_border_radius' => 12,
            'card_icon_layout' => 'top',
            'card_border_color' => '#e2e8f0',
            'card_border_width' => '1px',
            'card_shadow' => 'md',
            'feature_columns' => 'auto',
            'hero_padding' => 'md',
            'feature_padding' => 'md',
            'footer_bg' => '#0f172a',
            'footer_text_color' => '#cbd5e1',
            'content_section_bg' => '#ffffff',
        ];
    }
}
