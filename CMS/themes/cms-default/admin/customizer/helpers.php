<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Security;
use CMS\Services\MediaService;
use CMS\Services\ThemeCustomizer;

function cms_default_theme_customizer_resolve_active_tab(array $config, string $requestedTab): string
{
    return isset($config[$requestedTab]) ? $requestedTab : 'header';
}

function cms_default_theme_customizer_normalize_default_value(mixed $default): string
{
    if (is_bool($default)) {
        return $default ? '1' : '0';
    }

    return (string) $default;
}

function cms_default_theme_customizer_sanitize_asset_url(mixed $value): string
{
    $url = trim((string) $value);
    if ($url === '') {
        return '';
    }

    if (preg_match('/^[A-Za-z]:[\\\\\/]/', $url) === 1 || preg_match('#^(?:javascript|data|vbscript):#i', $url) === 1) {
        return '';
    }

    if (str_starts_with($url, '//')) {
        return '';
    }

    if (str_starts_with($url, '/')) {
        return $url;
    }

    if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
        $relativePath = preg_replace('#^(?:\./)+#', '', str_replace('\\', '/', $url)) ?? '';
        $relativePath = ltrim($relativePath, '/');
        if ($relativePath === '' || str_contains($relativePath, '..')) {
            return '';
        }

        return '/' . $relativePath;
    }

    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return '';
    }

    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));

    return in_array($scheme, ['http', 'https'], true) ? $url : '';
}

/**
 * Prüft einen Customizer-Wert je Feldtyp (THEME-17, seit 1.2.0). Bis 1.1.1 ging `$_POST` ungeprüft in die Datenbank und von
 * dort in den `<style>`-Block bzw. in `href`. Ungültige Werte werden nicht gespeichert; der bisherige Wert bleibt.
 *
 * @param array<string, mixed> $fieldConfig Feld aus admin/customizer/config.php
 * @return array{ok: bool, value: string, reason: string}
 */
function cms_default_theme_customizer_sanitize_field(array $fieldConfig, mixed $raw): array
{
    $type = (string) ($fieldConfig['type'] ?? 'text');
    $reject = static fn (string $reason): array => ['ok' => false, 'value' => '', 'reason' => $reason];
    $accept = static fn (string $value): array => ['ok' => true, 'value' => $value, 'reason' => ''];

    if ($type === 'checkbox') {
        return $accept($raw !== null && $raw !== '' && $raw !== '0' && $raw !== false ? '1' : '0');
    }
    if (is_array($raw) || is_object($raw)) {
        return $reject('kein einzelner Wert');
    }

    $value = str_replace("\0", '', (string) $raw);

    switch ($type) {
        case 'color':
            $value = trim($value);
            if ($value === '') {
                return $accept('');
            }

            return preg_match('/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value) === 1
                ? $accept(strtolower($value))
                : $reject('keine Hex-Farbe (#rgb oder #rrggbb)');

        case 'number':
            $value = trim(str_replace(',', '.', $value));
            if ($value === '' || !is_numeric($value)) {
                return $reject('keine Zahl');
            }
            $number = (float) $value;
            $min = isset($fieldConfig['min']) ? (float) $fieldConfig['min'] : null;
            $max = isset($fieldConfig['max']) ? (float) $fieldConfig['max'] : null;
            if (($min !== null && $number < $min) || ($max !== null && $number > $max)) {
                return $reject('außerhalb von ' . ($min !== null ? (string) $fieldConfig['min'] : '…') . ' bis ' . ($max !== null ? (string) $fieldConfig['max'] : '…'));
            }

            return $accept((string) (int) round($number));

        case 'select':
            $options = array_map('strval', array_keys((array) ($fieldConfig['options'] ?? [])));

            return in_array($value, $options, true) ? $accept($value) : $reject('keine der angebotenen Optionen');

        case 'image_upload':
            $url = cms_default_theme_customizer_sanitize_asset_url($value);

            return trim($value) === '' || $url !== '' ? $accept($url) : $reject('keine gültige Bildadresse');

        case 'textarea':
            // Eigenes CSS und Head-/Footer-Code sind ausdrücklich Code von Administratoren; nur Länge begrenzen.
            return strlen($value) <= 65535 ? $accept($value) : $reject('zu lang (höchstens 64 KB)');
    }

    // text
    $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '');
    if (mb_strlen($value) > 500) {
        return $reject('zu lang (höchstens 500 Zeichen)');
    }

    switch ((string) ($fieldConfig['format'] ?? '')) {
        case 'url':
            if ($value === '') {
                return $accept('');
            }
            if (preg_match('/\s/', $value) === 1) {
                return $reject('keine gültige Adresse');
            }
            if (preg_match('#^https?://#i', $value) === 1) {
                return filter_var($value, FILTER_VALIDATE_URL) !== false ? $accept($value) : $reject('keine gültige Adresse');
            }
            if (preg_match('/^mailto:[^@\s]+@[^@\s]+$/i', $value) === 1 || preg_match('/^tel:\+?[0-9()\/.-]{3,32}$/i', $value) === 1) {
                return $accept($value);
            }
            if ((str_starts_with($value, '/') && !str_starts_with($value, '//')) || str_starts_with($value, '#')) {
                return $accept($value);
            }

            return $reject('nur https://…, mailto:, tel: oder ein Pfad wie /blog');

        case 'css_length':
            if ($value === '') {
                return $accept('0');
            }

            return $value === 'normal' || preg_match('/^-?(?:\d{1,4}(?:\.\d{1,4})?|\.\d{1,4})(?:px|em|rem|%|ch|ex|vw|vh|pt)?$/', $value) === 1
                ? $accept($value)
                : $reject('keine CSS-Länge (z. B. 0.05em)');

        case 'line_height':
            $number = str_replace(',', '.', $value);
            if (!is_numeric($number) || (float) $number < 1 || (float) $number > 3) {
                return $reject('keine Zahl von 1 bis 3');
            }

            return $accept((string) (float) $number);
    }

    return $accept($value);
}

/**
 * URL des hochgeladenen Logos. `$storedLogo` ist der Ablagepfad relativ zu uploads/ (MediaService::uploadFileDetailed(),
 * ggf. mit Datumsordner); ein bloßer Dateiname gilt wie bisher als Datei in theme-logos/ (Audit 4.3.6 FILES-01).
 */
function cms_default_theme_customizer_build_uploaded_logo_path(string $storedLogo): string
{
    $storedLogo = trim(str_replace('\\', '/', $storedLogo), '/');
    $relativePath = str_contains($storedLogo, '/') ? $storedLogo : 'theme-logos/' . $storedLogo;

    return cms_default_theme_customizer_sanitize_asset_url('/uploads/' . $relativePath);
}

function cms_default_theme_customizer_verify_csrf(): bool
{
    if (function_exists('cms_admin_section_shell_was_csrf_verified')
        && (cms_admin_section_shell_was_csrf_verified('theme_customizer')
            || cms_admin_section_shell_was_csrf_verified('admin_theme_editor'))
    ) {
        return true;
    }

    return Security::instance()->verifyToken((string) ($_POST['csrf_token'] ?? ''), 'theme_customizer');
}

/**
 * @return array{success:?string,error:?string,activeTab:string}
 */
function cms_default_theme_customizer_handle_post(ThemeCustomizer $customizer, array $config, string $activeTab): array
{
    $success = null;
    $error = null;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return [
            'success' => $success,
            'error' => $error,
            'activeTab' => $activeTab,
        ];
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'reset_theme_tab') {
        return cms_default_theme_customizer_handle_reset($customizer, $config, $activeTab);
    }

    if ($action === 'save_theme_options') {
        return cms_default_theme_customizer_handle_save($customizer, $config, $activeTab);
    }

    return [
        'success' => $success,
        'error' => 'Unbekannte oder nicht erlaubte Customizer-Aktion.',
        'activeTab' => $activeTab,
    ];
}

/**
 * @return array{success:?string,error:?string,activeTab:string}
 */
function cms_default_theme_customizer_handle_reset(ThemeCustomizer $customizer, array $config, string $activeTab): array
{
    if (!cms_default_theme_customizer_verify_csrf()) {
        return [
            'success' => null,
            'error' => 'Sicherheitscheck fehlgeschlagen. Bitte erneut versuchen.',
            'activeTab' => $activeTab,
        ];
    }

    $resetTab = cms_default_theme_customizer_resolve_active_tab($config, (string) ($_POST['active_section'] ?? $activeTab));

    foreach ($config[$resetTab]['sections'] as $fieldKey => $fieldConfig) {
        $default = cms_default_theme_customizer_normalize_default_value($fieldConfig['default'] ?? '');
        $customizer->set($resetTab, $fieldKey, $default);
    }

    if (class_exists('\\CMS\\Hooks')) {
        \CMS\Hooks::doAction('theme_customizer_save', 'cms-default', $resetTab, $config[$resetTab]['sections'] ?? [], ['mode' => 'reset']);
    }

    return [
        'success' => 'Einstellungen für „' . $config[$resetTab]['title'] . '“ auf Standardwerte zurückgesetzt.',
        'error' => null,
        'activeTab' => $resetTab,
    ];
}

/**
 * @return array{success:?string,error:?string,activeTab:string}
 */
function cms_default_theme_customizer_handle_save(ThemeCustomizer $customizer, array $config, string $activeTab): array
{
    if (!cms_default_theme_customizer_verify_csrf()) {
        return [
            'success' => null,
            'error' => 'Sicherheitscheck fehlgeschlagen. Bitte erneut versuchen.',
            'activeTab' => $activeTab,
        ];
    }

    $error = cms_default_theme_customizer_handle_logo_upload($customizer);

    if ($error !== null) {
        return [
            'success' => null,
            'error' => $error,
            'activeTab' => $activeTab,
        ];
    }

    $saveTab = cms_default_theme_customizer_resolve_active_tab($config, (string) ($_POST['active_section'] ?? $activeTab));
    $rejected = [];
    $failed = [];

    foreach ($config[$saveTab]['sections'] as $fieldKey => $fieldConfig) {
        $sectionKey = $saveTab;
        $inputName = $sectionKey . '_' . $fieldKey;
        $label = (string) ($fieldConfig['label'] ?? $fieldKey);

        if (($fieldConfig['type'] ?? '') === 'checkbox') {
            $raw = isset($_POST[$inputName]) ? '1' : '0';
        } elseif (($fieldConfig['type'] ?? '') === 'image_upload') {
            // Ein soeben hochgeladenes Logo nicht mit dem alten Wert aus dem Textfeld überschreiben.
            if (!array_key_exists($inputName, $_POST) || ($inputName === 'header_logo_url' && !empty($_FILES['logo_upload_file']['tmp_name']))) {
                continue;
            }
            $raw = $_POST[$inputName];
        } else {
            $raw = $_POST[$inputName] ?? '';
        }

        // THEME-17: je Feldtyp prüfen; ungültige Werte behalten den bisherigen Stand und werden gemeldet.
        $checked = cms_default_theme_customizer_sanitize_field((array) $fieldConfig, $raw);
        if (!$checked['ok']) {
            $rejected[] = $label . ' (' . $checked['reason'] . ')';
            continue;
        }

        if (!$customizer->set($sectionKey, $fieldKey, $checked['value'])) {
            $failed[] = $label;
        }
    }

    if (class_exists('\\CMS\\Hooks')) {
        \CMS\Hooks::doAction('theme_customizer_save', 'cms-default', $saveTab, $config[$saveTab]['sections'] ?? [], ['mode' => 'save']);
    }

    if ($rejected !== [] || $failed !== []) {
        $parts = [];
        if ($rejected !== []) {
            $parts[] = 'Nicht übernommen, bisheriger Wert bleibt: ' . implode('; ', $rejected) . '.';
        }
        if ($failed !== []) {
            $parts[] = 'Nicht gespeichert (Datenbankfehler, siehe Protokoll): ' . implode(', ', $failed) . '.';
        }

        return [
            'success' => null,
            'error' => 'Einstellungen für „' . $config[$saveTab]['title'] . '“ nur teilweise gespeichert. ' . implode(' ', $parts),
            'activeTab' => $saveTab,
        ];
    }

    return [
        'success' => 'Einstellungen für „' . $config[$saveTab]['title'] . '“ gespeichert.',
        'error' => null,
        'activeTab' => $saveTab,
    ];
}

function cms_default_theme_customizer_handle_logo_upload(ThemeCustomizer $customizer): ?string
{
    $file = $_FILES['logo_upload_file'] ?? null;

    if (!is_array($file) || empty($file['tmp_name'])) {
        return null;
    }

    $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico'];
    $fileExt = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));

    if (!in_array($fileExt, $allowedExts, true)) {
        return 'Ungültiges Dateiformat. Erlaubt: JPG, PNG, GIF, WebP, BMP, ICO';
    }

    $storedLogo = MediaService::getInstance()->uploadFileDetailed($file, 'theme-logos');
    if ($storedLogo instanceof \CMS\WP_Error) {
        return 'Logo-Upload fehlgeschlagen: ' . $storedLogo->get_error_message();
    }

    $customizer->set('header', 'logo_url', cms_default_theme_customizer_build_uploaded_logo_path((string) ($storedLogo['path'] ?? $storedLogo['name'] ?? '')));

    return null;
}
