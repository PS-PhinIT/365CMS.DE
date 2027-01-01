<?php
declare(strict_types=1);

/**
 * Landingpage – Daten und Speichern der Verwaltungsseite
 *
 * Die Formulare zeigen nur, was gespeichert ist (LandingPageService::getStoredData()). Ein leeres Feld bleibt leer und heißt: Es gilt
 * der Standard. Die Werte für die Ausgabe ergänzt der Dienst.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Http\BulkAction;
use CMS\Http\RejectedInput;
use CMS\Logger;
use CMS\Services\Landing\LandingDefaultsProvider;
use CMS\Services\Landing\LandingSanitizer;
use CMS\Services\LandingPageService;
use CMS\Services\ThemeCustomizer;
use CMS\ThemeManager;

class LandingPageModule
{
    public const ROUTE = '/admin/landing-page';
    public const MAX_BUTTONS = 4;
    private const MAX_SORT_ORDER = 999;

    private LandingPageService $service;
    private LandingSanitizer $sanitizer;
    private Logger $logger;

    public function __construct()
    {
        $this->service = LandingPageService::getInstance();
        $this->sanitizer = new LandingSanitizer();
        $this->logger = Logger::instance()->withChannel('admin.landing-page');
    }

    /**
     * Daten für den aktuellen Reiter; alle Formularwerte sind gespeicherte Werte ohne Vorgaben.
     */
    public function getData(string $tab): array
    {
        if (!$this->canAccess()) {
            return [];
        }

        return ['homepage' => $this->homepage()] + match ($tab) {
            'content' => [
                'content' => $this->contentForm(),
                'cards' => array_map(static fn (array $card): array => ['title' => self::plain($card['title']), 'icon' => self::plain($card['icon']),
                    'description' => self::plain($card['description'])] + $card, $this->service->getFeatures()),
                'bulk' => self::bulkAction(),
            ],
            'footer' => ['footer' => $this->footerForm()],
            'design' => ['design' => $this->designForm()],
            'plugins' => ['pluginCards' => $this->pluginCards()],
            'reset' => [
                'preview' => $this->service->contentReset()->preview(),
                'backup' => $this->service->contentReset()->backup(),
            ],
            default => ['header' => $this->headerForm()],
        };
    }

    /** Der Reiter „Plugins“ erscheint nur, wenn ein Plugin Bereiche anbietet. */
    public function hasPlugins(): bool
    {
        return $this->canAccess() && $this->service->getRegisteredPlugins() !== [];
    }

    public function saveHeader(array $post): array
    {
        return $this->guarded('Der Kopf konnte nicht gespeichert werden.', 'save_header', function () use ($post): array {
            $rejected = new RejectedInput();
            $stored = $this->service->getStoredData('header');
            $rows = $post['buttons'] ?? null;
            $post = self::texts($post);
            $payload = [];
            foreach (['title' => 150, 'subtitle' => 200, 'badge_text' => 60] as $field => $length) {
                if (isset($post[$field])) {
                    $payload[$field] = $this->sanitizer->sanitizePlainText((string) $post[$field], $length);
                }
            }
            if (isset($post['description'])) {
                $payload['description'] = (string) $post['description'];
            }
            if (isset($post['bg_image'])) {
                $payload['bg_image'] = $rejected->keep('Hintergrundbild', $post['bg_image'], $this->sanitizeUrlOrAssetPath((string) $post['bg_image']), (string) ($stored['bg_image'] ?? ''));
            }
            if (is_array($rows)) {
                $payload += $this->buttonsPayload($rows, $stored, $rejected);
            }
            if (!$this->service->updateHeader($payload)) {
                return ['success' => false, 'error' => 'Der Kopf konnte nicht gespeichert werden.'];
            }

            return $rejected->result('Kopf gespeichert.');
        });
    }

    public function saveContent(array $post): array
    {
        return $this->guarded('Der Inhalt konnte nicht gespeichert werden.', 'save_content', function () use ($post): array {
            $rejected = new RejectedInput();
            $post = self::texts($post);
            $payload = array_intersect_key($post, ['content_type' => true, 'content_text' => true]);
            if (($payload['content_type'] ?? null) === 'features') {
                $payload['content_type'] = '';
            }
            $payload['posts_count'] = $this->optionalNumber($rejected, 'Anzahl der Beiträge', $post['posts_count'] ?? null, 1, 50, $this->service->getStoredData('content')['posts_count'] ?? '');
            if (!$this->service->updateContentSettings($payload)) {
                return ['success' => false, 'error' => 'Der Inhalt konnte nicht gespeichert werden.'];
            }

            return $rejected->result('Inhalt gespeichert.');
        });
    }

    public function saveFooter(array $post): array
    {
        return $this->guarded('Der Fuß konnte nicht gespeichert werden.', 'save_footer', function () use ($post): array {
            $rejected = new RejectedInput();
            $post = self::texts($post);
            $payload = array_intersect_key($post, ['show_footer' => true, 'footer_content' => true, 'footer_button_text' => true, 'footer_button_url' => true, 'footer_copyright' => true]);
            $url = (string) ($post['footer_button_url'] ?? '');
            $payload['footer_button_url'] = $rejected->keep('Adresse der Schaltfläche', $url, $this->sanitizer->sanitizeUrl($url), (string) ($this->service->getStoredData('footer')['button_url'] ?? ''));
            if (!$this->service->updateFooter($payload)) {
                return ['success' => false, 'error' => 'Der Fuß konnte nicht gespeichert werden.'];
            }
            // Ältere Fassungen hatten einen zweiten Schalter für denselben Bereich; er darf den Fuß nicht weiter verdecken.
            $settings = $this->service->getSettings();
            if (!empty($post['show_footer']) && empty($settings['show_footer_section'])) {
                $this->service->updateSettings(array_filter(['show_footer_section' => true] + $settings));
            }

            return $rejected->result('Fuß gespeichert.');
        });
    }

    public function saveDesign(array $post): array
    {
        return $this->guarded('Die Gestaltung konnte nicht gespeichert werden.', 'save_design', function () use ($post): array {
            $rejected = new RejectedInput();
            $colors = (array) ($this->service->getStoredData('header')['colors'] ?? []);
            $design = $this->service->getStoredData('design');
            $payload = [];
            foreach (self::designFields() as $name => $field) {
                if (!isset($post[$name])) {
                    continue;
                }
                $raw = is_scalar($post[$name]) ? trim((string) $post[$name]) : '';
                $previous = $colors[$name] ?? $design[$name] ?? '';
                $payload[$name] = match (true) {
                    isset($field['max']) => $this->optionalNumber($rejected, $field['label'], $raw, 0, $field['max'], $previous),
                    isset($field['options']) => isset($field['options'][$raw]) ? $raw : '',
                    default => $rejected->keep($field['label'], $raw, $this->sanitizer->sanitizeColor($raw, ''), (string) $previous),
                };
            }
            if (!$this->service->updateColors($payload) || !$this->service->updateDesign($payload)) {
                return ['success' => false, 'error' => 'Die Gestaltung konnte nicht vollständig gespeichert werden.'];
            }

            return $rejected->result('Gestaltung gespeichert.');
        });
    }

    public function saveFeature(array $post): array
    {
        return $this->guarded('Die Karte konnte nicht gespeichert werden.', 'save_feature', function () use ($post): array {
            $post = self::texts($post);
            $id = !empty($post['feature_id']) ? (int) $post['feature_id'] : null;
            $rejected = new RejectedInput();
            $payload = [
                'title' => $this->sanitizer->sanitizePlainText((string) ($post['title'] ?? ''), 80),
                'icon' => $this->sanitizer->sanitizePlainText((string) ($post['icon'] ?? ''), 16),
                'description' => $this->sanitizer->sanitizePlainText((string) ($post['description'] ?? ''), 500),
            ];
            if ($payload['title'] === '') {
                return ['success' => false, 'error' => 'Bitte gib der Karte einen Titel.'];
            }
            $current = array_find($this->service->getFeatures(), static fn (array $feature): bool => $id !== null && (int) ($feature['id'] ?? 0) === $id);
            $order = trim(is_scalar($post['sort_order'] ?? null) ? (string) $post['sort_order'] : '');
            // Leer heißt ans Ende; eine vorhandene Karte bleibt, wo sie ist.
            $payload['sort_order'] = $order === '' ? (string) ($current['sort_order'] ?? '') : $this->optionalNumber($rejected, 'Reihenfolge', $order, 1, self::MAX_SORT_ORDER, $current['sort_order'] ?? '');

            if ($this->service->saveFeature($id, $payload) <= 0) {
                return ['success' => false, 'error' => 'Die Karte konnte nicht gespeichert werden.'];
            }

            return $rejected->result($id === null ? 'Karte angelegt.' : 'Karte gespeichert.');
        });
    }

    public function deleteFeature(int $id): array
    {
        return $this->guarded('Die Karte konnte nicht gelöscht werden.', 'delete_feature', fn (): array => $id > 0 && $this->service->deleteFeature($id)
            ? ['success' => true, 'message' => 'Karte gelöscht.']
            : ['success' => false, 'error' => 'Die Karte gibt es nicht mehr.']);
    }

    /** Mehrfachauswahl der Karten. */
    public static function bulkAction(): BulkAction
    {
        return new BulkAction('landingCardsBulk', [
            'delete' => [
                'label' => 'Löschen', 'done' => ['Eine Karte gelöscht.', '%d Karten gelöscht.'], 'danger' => true,
                'question' => ['Eine Karte löschen?', '%d Karten löschen?'],
                'warning' => 'Das lässt sich nicht rückgängig machen.',
            ],
        ]);
    }

    public function bulk(array $post): array
    {
        if (!$this->canAccess()) {
            return $this->accessDeniedResult();
        }
        $names = array_column($this->service->getFeatures(), 'title', 'id');

        return self::bulkAction()->handle($post, fn (string $id): array => $this->deleteFeature((int) $id), [
            'name' => static fn (string $id): string => (string) ($names[(int) $id] ?? ''),
            'back' => self::ROUTE . '?tab=content',
        ]);
    }

    /** „Landingpage leeren“: alle Inhalte sichern und entfernen, auf Wunsch auch die Gestaltung. */
    public function clear(array $post): array
    {
        return $this->guarded('Die Landingpage konnte nicht geleert werden.', 'clear', function () use ($post): array {
            $count = $this->service->contentReset()->clear(!empty($post['with_design']));
            if ($count === 0) {
                return ['success' => true, 'type' => 'info', 'message' => 'Die Landingpage war schon leer.'];
            }
            $this->audit('landing.cleared', 'Landingpage geleert.', $count);

            return ['success' => true, 'message' => 'Landingpage geleert. Zurückholen kannst du den Inhalt unter „Leeren“.'];
        });
    }

    public function restore(): array
    {
        return $this->guarded('Der Inhalt konnte nicht zurückgeholt werden.', 'restore', function (): array {
            $result = $this->service->contentReset()->restore();
            if ($result === null) {
                return ['success' => false, 'error' => 'Es gibt keine Sicherung mehr.'];
            }
            $this->audit('landing.restored', 'Inhalt der Landingpage zurückgeholt.', $result['restored']);
            if ($result['skipped'] > 0) {
                return ['success' => true, 'type' => 'warning', 'message' => 'Inhalt zurückgeholt. ' . ($result['skipped'] === 1 ? 'Ein Feld war' : $result['skipped'] . ' Felder waren') . ' inzwischen neu ausgefüllt und ' . ($result['skipped'] === 1 ? 'bleibt' : 'bleiben') . ', wie ' . ($result['skipped'] === 1 ? 'es ist' : 'sie sind') . '.'];
            }

            return ['success' => true, 'message' => 'Inhalt zurückgeholt.'];
        });
    }

    public function discardBackup(): array
    {
        return $this->guarded('Die Sicherung konnte nicht gelöscht werden.', 'discard_backup', function (): array {
            $this->service->contentReset()->discardBackup();

            return ['success' => true, 'message' => 'Sicherung gelöscht.'];
        });
    }

    public function savePlugin(array $post): array
    {
        return $this->guarded('Die Zuordnung konnte nicht gespeichert werden.', 'save_plugin', function () use ($post): array {
            $pluginId = $this->sanitizer->sanitizePluginId((string) ($post['plugin_id'] ?? ''));
            $plugin = $this->service->getRegisteredPlugins()[$pluginId] ?? null;
            if (!is_array($plugin)) {
                return ['success' => false, 'error' => 'Das Plugin wurde nicht gefunden.'];
            }
            if (!is_callable($plugin['render_callback'] ?? null)) {
                return ['success' => false, 'error' => 'Das Plugin liefert keinen Inhalt für die Landingpage.'];
            }

            $targets = array_intersect(['header', 'content', 'footer'], array_map('strval', (array) ($plugin['targets'] ?? [])));
            $selected = array_intersect($targets, array_filter((array) ($post['areas'] ?? []), is_string(...)));
            $overrides = $this->service->getPluginOverrides();
            foreach ($targets as $area) {
                $assigned = ($overrides[$area] ?? '') === $pluginId;
                $wanted = in_array($area, $selected, true);
                if ($assigned !== $wanted && !$this->service->updatePluginOverride(['area' => $area, 'plugin_id' => $wanted ? $pluginId : ''])) {
                    return ['success' => false, 'error' => 'Die Zuordnung konnte nicht gespeichert werden.'];
                }
            }

            $settings = array_diff_key($post, array_flip(['csrf_token', 'action', 'active_tab', 'plugin_id', 'areas', 'enabled', 'sort_order']));
            if ($settings !== [] && !$this->service->savePluginSettings($pluginId, $settings)) {
                return ['success' => false, 'error' => 'Die Einstellungen des Plugins konnten nicht gespeichert werden.'];
            }

            return ['success' => true, 'message' => $selected === []
                ? 'Gespeichert. Das Plugin ersetzt keinen Bereich.'
                : 'Gespeichert. Das Plugin ersetzt: ' . implode(', ', array_map(self::areaLabel(...), $selected)) . '.'];
        });
    }

    /**
     * Felder des Reiters „Gestaltung“: nur, was die Ausgabe nutzt. `default` beschreibt, was bei leerem Feld gilt.
     *
     * @return array<string, array{group: string, label: string, default: string, options?: array<string, string>, max?: int}>
     */
    public static function designFields(): array
    {
        $defaults = new LandingDefaultsProvider();
        $values = $defaults->getDefaultColors() + $defaults->getDefaultDesign();
        $fields = [
            'hero_gradient_start' => ['group' => 'Kopf', 'label' => 'Verlauf oben links'],
            'hero_gradient_end' => ['group' => 'Kopf', 'label' => 'Verlauf unten rechts'],
            'hero_text' => ['group' => 'Kopf', 'label' => 'Schrift'],
            'hero_border' => ['group' => 'Kopf', 'label' => 'Linie am unteren Rand'],
            'primary_button' => ['group' => 'Kopf', 'label' => 'Schaltflächen und Abzeichen'],
            'feature_columns' => ['group' => 'Karten', 'label' => 'Spalten', 'default' => 'so viele, wie passen', 'options' => ['2' => '2 Spalten', '3' => '3 Spalten', '4' => '4 Spalten']],
            'card_icon_layout' => ['group' => 'Karten', 'label' => 'Platz des Symbols', 'default' => 'über dem Titel', 'options' => ['left' => 'Links vom Text']],
            'card_shadow' => ['group' => 'Karten', 'label' => 'Schatten', 'default' => 'mittel', 'options' => ['none' => 'Keiner', 'sm' => 'Klein', 'lg' => 'Groß']],
            'card_border_width' => ['group' => 'Karten', 'label' => 'Rand', 'default' => '1 Pixel', 'options' => ['0' => 'Keiner', '2px' => '2 Pixel', '3px' => '3 Pixel']],
            'card_border_radius' => ['group' => 'Karten', 'label' => 'Runde Ecken in Pixel', 'max' => 48],
            'features_bg' => ['group' => 'Karten', 'label' => 'Hintergrund des Bereichs'],
            'feature_card_bg' => ['group' => 'Karten', 'label' => 'Hintergrund der Karte'],
            'card_border_color' => ['group' => 'Karten', 'label' => 'Farbe des Rands'],
            'feature_card_hover' => ['group' => 'Karten', 'label' => 'Rand unter dem Mauszeiger'],
            'footer_bg' => ['group' => 'Fuß', 'label' => 'Hintergrund'],
            'footer_text_color' => ['group' => 'Fuß', 'label' => 'Schrift'],
            'button_border_radius' => ['group' => 'Fuß', 'label' => 'Runde Ecken der Schaltfläche in Pixel', 'max' => 50],
        ];

        foreach ($fields as $name => $field) {
            $fields[$name] += ['default' => (string) $values[$name]];
        }

        return $fields;
    }

    // ── Formularwerte ───────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function headerForm(): array
    {
        $stored = $this->service->getStoredData('header');

        return [
            'title' => self::plain($stored['title'] ?? ''),
            'subtitle' => self::plain($stored['subtitle'] ?? ''),
            'badge_text' => self::plain($stored['badge_text'] ?? $stored['version'] ?? ''),
            'description' => (string) ($stored['description'] ?? ''),
            'bg_image' => (string) ($stored['bg_image'] ?? ''),
            'buttons' => array_pad($this->buttonRows($stored), self::MAX_BUTTONS, ['text' => '', 'url' => '']),
        ];
    }

    /** @return array<string, mixed> */
    private function contentForm(): array
    {
        $stored = $this->service->getStoredData('content');
        $type = (string) ($stored['content_type'] ?? '');

        return [
            // „Karten“ ist der Standard und hat deshalb keinen eigenen Eintrag in der Auswahl.
            'content_type' => $type === 'features' ? '' : $type,
            'content_text' => (string) ($stored['content_text'] ?? ''),
            'posts_count' => (string) ($stored['posts_count'] ?? ''),
        ];
    }

    /** @return array<string, mixed> */
    private function footerForm(): array
    {
        $stored = $this->service->getStoredData('footer');

        return [
            'content' => (string) ($stored['content'] ?? ''),
            'button_text' => self::plain($stored['button_text'] ?? ''),
            'button_url' => (string) ($stored['button_url'] ?? ''),
            'copyright' => self::plain($stored['copyright'] ?? ''),
            'show_footer' => !empty($this->service->getFooter()['show_footer']) && !empty($this->service->getSettings()['show_footer_section']),
        ];
    }

    /** @return array<string, string> */
    private function designForm(): array
    {
        $stored = (array) ($this->service->getStoredData('header')['colors'] ?? []) + $this->service->getStoredData('design');
        $values = [];
        foreach (self::designFields() as $name => $field) {
            $value = (string) ($stored[$name] ?? '');
            // Ein gespeicherter Wert, der dem Standard entspricht, hat in der Auswahl keinen eigenen Eintrag.
            $values[$name] = isset($field['options']) && !isset($field['options'][$value]) ? '' : $value;
        }

        return $values;
    }

    /**
     * Gespeicherte Schaltflächen. Die früheren Felder für GitHub und GitLab erscheinen als weitere Zeilen, bis der Kopf einmal
     * gespeichert ist; erst dann gehören sie zu den Schaltflächen und stehen auf der Website.
     *
     * @param array<string, mixed> $stored
     * @return list<array<string, mixed>>
     */
    private function buttonRows(array $stored): array
    {
        $rows = array_values(array_filter((array) ($stored['header_buttons'] ?? []), is_array(...)));
        if (empty($stored['links_moved'])) {
            foreach (['github' => 'GitHub', 'gitlab' => 'GitLab'] as $service => $label) {
                $url = trim((string) ($stored[$service . '_url'] ?? ''));
                if ($url !== '' && count($rows) < self::MAX_BUTTONS && !in_array($url, array_column($rows, 'url'), true)) {
                    $rows[] = ['text' => (string) ($stored[$service . '_text'] ?? '') ?: $label, 'url' => $url, 'moved' => true];
                }
            }
        }

        return array_slice($rows, 0, self::MAX_BUTTONS);
    }

    /**
     * @param array<array-key, mixed> $posted
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private function buttonsPayload(array $posted, array $stored, RejectedInput $rejected): array
    {
        $before = $this->buttonRows($stored);
        $buttons = [];
        for ($i = 0; $i < self::MAX_BUTTONS; $i++) {
            $row = is_array($posted[$i] ?? null) ? self::texts($posted[$i]) : [];
            $url = trim((string) ($row['url'] ?? ''));
            $button = [
                'text' => (string) ($row['text'] ?? ''),
                'url' => $rejected->keep('Adresse der Schaltfläche ' . ($i + 1), $url, $this->sanitizer->sanitizeUrl($url), (string) ($before[$i]['url'] ?? '')),
            ];
            // Symbol, Ziel und Umriss aus früheren Fassungen behalten.
            $buttons[] = $button + array_intersect_key($before[$i] ?? [], ['icon' => true, 'target' => true, 'outline' => true]);
        }
        $payload = ['header_buttons' => $buttons, 'links_moved' => true];
        // Eine gelöschte Zeile verschwindet auch aus den früheren Feldern, die fremde Themes noch lesen.
        foreach (['github', 'gitlab'] as $service) {
            $url = trim((string) ($stored[$service . '_url'] ?? ''));
            if ($url !== '' && in_array($url, array_column($before, 'url'), true) && !in_array($url, array_column($buttons, 'url'), true)) {
                $payload += [$service . '_url' => '', $service . '_text' => ''];
            }
        }

        return $payload;
    }

    /**
     * Ist die Landingpage die Startseite, und welches Theme gibt sie aus?
     *
     * @return array{theme: string, state: string, settings_url: string} state: `shown`, `off` (Theme kann sie zeigen, zeigt aber Beiträge),
     *         `theme` (das Theme entscheidet selbst), `none` (das Theme nutzt sie nicht)
     */
    private function homepage(): array
    {
        $manager = ThemeManager::instance();
        $result = ['theme' => (string) ($manager->getCurrentTheme()['name'] ?? $manager->getActiveThemeSlug()), 'state' => 'none', 'settings_url' => '/admin/theme-editor?tab=homepage'];
        $path = rtrim($manager->getThemePath(), '/\\');
        foreach ([...glob($path . '/*.php') ?: [], ...glob($path . '/partials/*.php') ?: []] as $file) {
            if (str_contains((string) file_get_contents($file), 'LandingPageService')) {
                $result['state'] = 'theme';
                break;
            }
        }
        $customizer = ThemeCustomizer::instance();
        if ($result['state'] === 'theme' && isset($customizer->getCustomizationOptions()['homepage']['settings']['homepage_mode'])) {
            $result['state'] = $customizer->get('homepage', 'homepage_mode', 'posts') === 'landing' ? 'shown' : 'off';
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function pluginCards(): array
    {
        $overrides = $this->service->getPluginOverrides();

        return array_values(array_map(static fn (array $plugin): array => [
            'id' => (string) $plugin['id'],
            'title' => (string) $plugin['name'],
            'description' => (string) $plugin['description'],
            'ready' => is_callable($plugin['render_callback'] ?? null),
            'targets' => array_map(static fn (string $area): array => [
                'slug' => $area,
                'label' => self::areaLabel($area),
                'assigned' => ($overrides[$area] ?? '') === $plugin['id'],
            ], $plugin['targets']),
        ], $this->service->getRegisteredPlugins()));
    }

    // ── Hilfen ──────────────────────────────────────────────────────────────

    /** Zahl aus einem Feld, das leer bleiben darf; unbrauchbare Eingaben behalten den gespeicherten Wert. */
    private function optionalNumber(RejectedInput $rejected, string $label, mixed $raw, int $min, int $max, mixed $previous): string
    {
        if ($raw === null) {
            return (string) $previous;
        }
        $text = is_scalar($raw) ? trim((string) $raw) : '';
        if ($text !== '' && preg_match('/^[+-]?\d+$/D', $text) !== 1) {
            $rejected->reject($label);

            return (string) $previous;
        }

        return $text === '' ? '' : (string) max($min, min($max, (int) $text));
    }

    /**
     * Nur einfache Werte; verschachtelte Angaben stammen nicht aus dem Formular und zählen als nicht gesendet.
     *
     * @param array<array-key, mixed> $post
     * @return array<array-key, mixed>
     */
    private static function texts(array $post): array
    {
        return array_filter($post, is_scalar(...));
    }

    /** Reiner Text fürs Formular; ältere Werte enthalten Entitäten wie „&copy;“. */
    private static function plain(mixed $value): string
    {
        return html_entity_decode(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function areaLabel(string $area): string
    {
        return ['header' => 'Kopf', 'content' => 'Inhalt', 'footer' => 'Fuß'][$area] ?? $area;
    }

    private function sanitizeUrlOrAssetPath(string $value): string
    {
        return $this->sanitizer->sanitizeUrl($value) ?: $this->sanitizer->sanitizeRelativeAssetPath($value);
    }

    private function canAccess(): bool
    {
        return Auth::instance()->isAdmin() && Auth::instance()->hasCapability('manage_settings');
    }

    private function audit(string $action, string $message, int $count): void
    {
        AuditLogger::instance()->log(AuditLogger::CAT_SETTING, $action, $message, 'landing_page', null, ['count' => $count], 'info');
    }

    /** @return array{success: false, error: string} */
    private function accessDeniedResult(): array
    {
        return ['success' => false, 'error' => 'Dafür fehlt dir die Berechtigung.'];
    }

    /**
     * @param \Closure(): array<string, mixed> $work
     * @return array<string, mixed>
     */
    private function guarded(string $message, string $context, \Closure $work): array
    {
        if (!$this->canAccess()) {
            return $this->accessDeniedResult();
        }
        try {
            return $work();
        } catch (\Throwable $e) {
            $this->logger->error($message, ['context' => $context, 'exception' => $e->getMessage(), 'type' => $e::class]);

            return ['success' => false, 'error' => $message];
        }
    }
}
