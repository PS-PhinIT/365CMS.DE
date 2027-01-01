<?php
/**
 * Einstellungen der öffentlichen Upload-Seite (4.5.2, Gruppe `public_uploads`). Ab Werk ist alles aus.
 *
 * `all()` liefert geprüfte Werte mit Vorgaben, nie das Passwort oder seinen Hash. `save()` prüft Zusammenhänge: kein Einschalten ohne Zugang
 * oder ohne Dateiart, kein Passwortzugang ohne Passwort, „Offen für alle“ nur mit ausdrücklicher Bestätigung.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Security;
use CMS\Services\Forms\FormSpamGuard;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

final class PublicUploadSettings
{
    public const GROUP = 'public_uploads';
    public const PASSWORD_KEY = 'password_hash';
    public const PASSWORD_MIN_LENGTH = 8;

    /** Zugänge in der Reihenfolge der Oberfläche. */
    public const ACCESS_MODES = ['login', 'password', 'invitation', 'open'];
    public const FIELD_STATES = ['off', 'optional', 'required'];
    public const FIELDS = ['name', 'email', 'message'];

    public const DEFAULTS = [
        'enabled' => false,
        'access_login' => false,
        // Leer = jedes aktive Konto.
        'login_roles' => [],
        'access_password' => false,
        'access_invitation' => false,
        'access_open' => false,
        'groups' => ['image', 'document'],
        'disabled_extensions' => [],
        'extra_extensions' => [],
        'max_file_mb' => 50,
        'max_files' => 10,
        'max_submission_mb' => 200,
        'max_per_hour' => 10,
        'open_max_file_mb' => 10,
        'open_max_files' => 5,
        'open_max_submission_mb' => 25,
        'open_max_per_hour' => 3,
        'inbox_max_mb' => 5120,
        'retention_days' => 90,
        'field_name' => 'optional',
        'field_email' => 'optional',
        'field_message' => 'optional',
        'consent_required' => true,
        'heading_de' => '',
        'heading_en' => '',
        'intro_de' => '',
        'intro_en' => '',
        'thanks_de' => '',
        'thanks_en' => '',
        'privacy_de' => '',
        'privacy_en' => '',
        'consent_de' => '',
        'consent_en' => '',
        // Konten, die bei neuen Einsendungen eine Meldung bekommen.
        'notify_users' => [],
    ];

    /** [kleinster, größter Wert] */
    public const LIMITS = [
        'max_file_mb' => [1, 10240],
        'max_files' => [1, 100],
        'max_submission_mb' => [1, 51200],
        'max_per_hour' => [1, 1000],
        'open_max_file_mb' => [1, 1024],
        'open_max_files' => [1, 50],
        'open_max_submission_mb' => [1, 2048],
        'open_max_per_hour' => [1, 100],
        'inbox_max_mb' => [10, 1048576],
        // 0 = nie löschen.
        'retention_days' => [0, 3650],
    ];

    private const BOOL_KEYS = ['enabled', 'access_login', 'access_password', 'access_invitation', 'access_open', 'consent_required'];

    private const TEXT_LIMITS = ['heading' => 190, 'intro' => 5000, 'thanks' => 2000, 'privacy' => 5000, 'consent' => 1000];

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return self::normalize($this->stored());
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    public function int(string $key): int
    {
        return (int) $this->get($key);
    }

    public function bool(string $key): bool
    {
        return (bool) $this->get($key);
    }

    /** Eigener Text des Betreibers in der Sprache der Anfrage; ohne englischen der deutsche, sonst ''. `$name` aus TEXT_LIMITS. */
    public function text(string $name, string $locale): string
    {
        $all = $this->all();
        $english = str_starts_with(strtolower($locale), 'en') ? (string) ($all[$name . '_en'] ?? '') : '';

        return $english !== '' ? $english : (string) ($all[$name . '_de'] ?? '');
    }

    /** Ist die Seite an und die Datenbank auf dem Stand dafür? */
    public function isEnabled(): bool
    {
        if (!$this->bool('enabled')) {
            return false;
        }
        try {
            $db = Database::instance();

            return $db->tableExists($db->getPrefix() . UploadRepository::FILES);
        } catch (\Throwable) {
            return false;
        }
    }

    public function hasPassword(): bool
    {
        return $this->passwordHash() !== '';
    }

    public function passwordHash(): string
    {
        $hash = $this->stored()[self::PASSWORD_KEY] ?? '';

        return is_string($hash) ? $hash : '';
    }

    /**
     * Zugänge, die eingeschaltet und vollständig eingerichtet sind.
     *
     * @return list<string>
     */
    public function accessModes(): array
    {
        $all = $this->all();

        return array_values(array_filter(
            self::ACCESS_MODES,
            fn (string $mode): bool => $all['access_' . $mode] && ($mode !== 'password' || $this->hasPassword())
        ));
    }

    /** @return list<string> erlaubte Endungen in der Reihenfolge der Gruppen, eigene zuletzt */
    public function allowedExtensions(): array
    {
        return self::extensionsOf($this->all());
    }

    /**
     * Grenzen eines Zugangs. Eine Einladung kann eigene haben (UploadInvitationService::normalizeLimits()), auch größere.
     *
     * @param array<string, int> $own
     */
    public function limits(string $mode, array $own = []): UploadLimits
    {
        $all = $this->all();
        $value = static function (string $key) use ($all, $mode, $own): int {
            if (isset($own[$key])) {
                return (int) $own[$key];
            }

            return $mode === 'open' ? min((int) $all[$key], (int) $all['open_' . $key]) : (int) $all[$key];
        };

        return new UploadLimits($value('max_file_mb') * 1048576, $value('max_files'), $value('max_submission_mb') * 1048576, $value('max_per_hour'));
    }

    /**
     * Nicht übergebene Schlüssel bleiben. Bei einem Fehler wird nichts gespeichert.
     *
     * Zusätzliche Schlüssel: `password` (neues Passwort, leer = unverändert), `remove_password` und `confirm_open` (Bestätigung für „Offen für
     * alle“, nötig beim Einschalten).
     *
     * @param array<string, mixed> $values
     * @param string $addressConflict Text, wenn die Adresse schon vergeben ist; verhindert nur das Einschalten der Seite
     * @return array{success: bool, errors: array<string, string>, message: string} Fehler je Schlüssel
     */
    public function save(array $values, string $addressConflict = ''): array
    {
        $before = $this->all();
        $after = self::normalize(array_intersect_key($values, self::DEFAULTS) + $before);
        $errors = [];

        $extensions = array_key_exists('extra_extensions', $values) ? self::rejectedExtensions($values['extra_extensions']) : [];
        foreach ($extensions as $extension => $reason) {
            $errors['extra_extensions'] ??= UploadText::t($reason === '' ? 'public_upload.error.extension_format' : 'public_upload.blocked.' . $reason, null, ['{extension}' => $extension]);
        }

        $password = is_string($values['password'] ?? null) ? $values['password'] : '';
        $removePassword = !empty($values['remove_password']);
        $hash = $removePassword ? '' : $this->passwordHash();
        if ($password !== '') {
            // bcrypt wertet höchstens 72 Byte aus; ein längeres Passwort wäre sonst nur scheinbar stärker.
            if (mb_strlen($password) < self::PASSWORD_MIN_LENGTH || strlen($password) > 72) {
                $errors['password'] = UploadText::t('public_upload.error.password_length');
            } else {
                $hash = Security::hashPassword($password);
            }
        }
        if ($after['access_password'] && $hash === '') {
            $errors['password'] ??= UploadText::t('public_upload.error.password_missing');
        }
        if ($after['access_open'] && !$before['access_open'] && empty($values['confirm_open'])) {
            $errors['access_open'] = UploadText::t('public_upload.error.open_unconfirmed');
        }
        if ($after['access_open'] && (!$before['access_open'] || ($after['enabled'] && !$before['enabled'])) && !FormSpamGuard::captchaAvailable()) {
            $errors['access_open'] = UploadText::t('public_upload.error.captcha_missing');
        }
        if ($after['enabled']) {
            if (array_filter(self::ACCESS_MODES, static fn (string $mode): bool => $after['access_' . $mode]) === []) {
                $errors['enabled'] = UploadText::t('public_upload.error.no_access_mode');
            } elseif (self::extensionsOf($after) === []) {
                $errors['groups'] = UploadText::t('public_upload.error.no_types');
            }
            if (!$before['enabled'] && $addressConflict !== '') {
                $errors['enabled'] = $addressConflict;
            }
        }
        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors, 'message' => (string) reset($errors)];
        }

        $store = [];
        foreach (array_intersect_key($after, $values) as $key => $value) {
            $store[$key] = is_bool($value) ? ($value ? '1' : '0') : $value;
        }
        if ($hash !== $this->passwordHash()) {
            $store[self::PASSWORD_KEY] = $hash;
        }
        if (!SettingsService::getInstance()->setMany(self::GROUP, $store)) {
            return ['success' => false, 'errors' => ['' => UploadText::t('public_upload.error.save')], 'message' => UploadText::t('public_upload.error.save')];
        }
        $this->audit($before, $after, isset($store[self::PASSWORD_KEY]));

        return ['success' => true, 'errors' => [], 'message' => UploadText::t('public_upload.saved')];
    }

    /**
     * Eingaben im Feld „Weitere Endungen“, die nicht wählbar sind: Endung => Grund aus UploadTypePolicy::BLOCKED, '' bei falscher Schreibweise.
     *
     * @return array<string, string>
     */
    public static function rejectedExtensions(mixed $value): array
    {
        $rejected = [];
        foreach (self::toList($value) as $raw) {
            $shown = mb_substr(ltrim(strtolower(trim($raw)), '.*'), 0, 20);
            $extension = UploadTypePolicy::normalizeExtension($raw);
            $reason = UploadTypePolicy::blockReason($shown);
            if ($reason !== '' || $extension === '') {
                $rejected[$shown] = $reason;
            }
        }

        return $rejected;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed> genau die Schlüssel aus DEFAULTS
     */
    public static function normalize(array $raw): array
    {
        $result = self::DEFAULTS;
        foreach (self::BOOL_KEYS as $key) {
            if (array_key_exists($key, $raw)) {
                $result[$key] = is_bool($raw[$key]) ? $raw[$key] : in_array(strtolower(trim(is_scalar($raw[$key]) ? (string) $raw[$key] : '')), ['1', 'true', 'yes', 'on'], true);
            }
        }
        foreach (self::LIMITS as $key => [$min, $max]) {
            if (is_numeric($raw[$key] ?? null)) {
                $result[$key] = max($min, min($max, (int) $raw[$key]));
            }
        }
        foreach (self::FIELDS as $field) {
            if (in_array($raw['field_' . $field] ?? null, self::FIELD_STATES, true)) {
                $result['field_' . $field] = $raw['field_' . $field];
            }
        }
        foreach (self::TEXT_LIMITS as $name => $length) {
            foreach (['_de', '_en'] as $suffix) {
                if (is_scalar($raw[$name . $suffix] ?? null)) {
                    $result[$name . $suffix] = UploadText::clean((string) $raw[$name . $suffix], $length, $name !== 'heading');
                }
            }
        }
        if (array_key_exists('groups', $raw)) {
            $groups = self::toList($raw['groups']);
            $result['groups'] = array_values(array_filter(array_keys(UploadTypePolicy::UPLOAD_GROUPS), static fn (string $group): bool => in_array($group, $groups, true)));
        }
        if (array_key_exists('disabled_extensions', $raw)) {
            $result['disabled_extensions'] = array_values(array_intersect(array_merge(...array_values(UploadTypePolicy::UPLOAD_GROUPS)), array_map(UploadTypePolicy::normalizeExtension(...), self::toList($raw['disabled_extensions']))));
        }
        if (array_key_exists('extra_extensions', $raw)) {
            $extra = array_map(UploadTypePolicy::normalizeExtension(...), self::toList($raw['extra_extensions']));
            // Die Sperrliste gilt auch für gespeicherte Werte, falls sie mit einem Update wächst.
            $result['extra_extensions'] = array_slice(array_values(array_unique(array_filter($extra, static fn (string $extension): bool => $extension !== '' && UploadTypePolicy::blockReason($extension) === ''))), 0, 100);
        }
        if (array_key_exists('login_roles', $raw)) {
            $result['login_roles'] = array_values(array_unique(array_filter(self::toList($raw['login_roles']), static fn (string $role): bool => preg_match('/^[a-z0-9_-]{1,64}$/D', $role) === 1)));
        }
        if (array_key_exists('notify_users', $raw)) {
            $result['notify_users'] = array_values(array_unique(array_filter(array_map(intval(...), self::toList($raw['notify_users'])), static fn (int $id): bool => $id > 0)));
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $settings normalisierte Werte
     * @return list<string>
     */
    private static function extensionsOf(array $settings): array
    {
        $extensions = [];
        foreach ($settings['groups'] as $group) {
            array_push($extensions, ...array_diff(UploadTypePolicy::UPLOAD_GROUPS[$group], $settings['disabled_extensions']));
        }

        return array_values(array_unique([...$extensions, ...$settings['extra_extensions']]));
    }

    /** @return list<string> */
    private static function toList(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = str_starts_with(trim($value), '[') ? json_decode($value, true) : null;
            $value = is_array($decoded) ? $decoded : (preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        }

        return array_values(array_filter(array_map(static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '', is_array($value) ? $value : []), static fn (string $item): bool => $item !== ''));
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        try {
            return SettingsService::getInstance()->getGroup(self::GROUP);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function audit(array $before, array $after, bool $passwordChanged): void
    {
        $changed = array_keys(array_filter($after, static fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));
        if ($changed === [] && !$passwordChanged) {
            return;
        }
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_SETTING, 'public_uploads.settings', 'Einstellungen der Upload-Seite geändert', 'setting', null, [
                'changed' => [...$changed, ...($passwordChanged ? ['password'] : [])],
                'enabled' => $after['enabled'],
                'access' => array_values(array_filter(self::ACCESS_MODES, static fn (string $mode): bool => $after['access_' . $mode])),
            ], 'info');
        } catch (\Throwable) {
            // Die Einstellungen sind gespeichert; das Protokoll hält sie nicht auf.
        }
    }
}
