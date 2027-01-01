<?php
/**
 * Einladungen zur Upload-Seite (4.5.2). Der Link enthält 256 Bit Zufall, in der Datenbank steht nur sein SHA-256. Er ist deshalb nur direkt nach
 * create() und renew() bekannt; „Erneut senden“ erzeugt immer einen neuen und macht den alten ungültig.
 *
 * Rechte (`uploads.invite`) prüft der Aufrufer. Gezählt wird eine Einladung nur in UploadIntake, unter Zeilensperre beim Abschluss.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\Database;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadInvitationService
{
    public const TABLE = 'upload_invitations';
    /** Name im Link `/upload?invitation=…`. Die Seite übernimmt ihn in die Sitzung und leitet auf die Adresse ohne Angaben um. */
    public const PARAM = 'invitation';
    public const DEFAULT_DAYS = 14;
    public const MAX_DAYS = 365;
    public const MAX_SUBMISSIONS = 1000;
    private const LIMIT_KEYS = ['max_file_mb', 'max_files', 'max_submission_mb', 'max_per_hour'];

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self(Database::instance());
    }

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $input `label` (Pflicht), `email`, `days` (1 bis 365, sonst 14), `max_submissions` (1 bis 1000, sonst 1) und eigene
     *                                    Grenzen `max_file_mb`, `max_files`, `max_submission_mb`, `max_per_hour` (leer = wie eingestellt)
     * @return array{id: int, token: string}|WP_Error `upload_label` oder `upload_email`
     */
    public function create(array $input, int $userId): array|WP_Error
    {
        $label = UploadText::clean(self::scalar($input['label'] ?? ''), 120);
        if ($label === '') {
            return self::error('label');
        }
        $email = UploadText::clean(self::scalar($input['email'] ?? ''), 191);
        if ($email !== '' && (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            return self::error('email');
        }
        $limits = self::normalizeLimits($input);
        $token = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');
        $this->db->execute(
            "INSERT INTO {$this->table()} (label, token_hash, email, max_submissions, limits_json, expires_at, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$label, self::hash($token), $email !== '' ? $email : null, self::number($input['max_submissions'] ?? null, 1, self::MAX_SUBMISSIONS, 1),
                $limits !== [] ? (string) json_encode($limits) : null, self::expiry($input['days'] ?? null), $userId > 0 ? $userId : null, $now, $now]
        );

        return ['id' => (int) $this->db->getPdo()->lastInsertId(), 'token' => $token];
    }

    /**
     * Neuer Link für dieselbe Einladung („Erneut senden“). Der alte gilt sofort nicht mehr, die gezählten Einsendungen bleiben.
     *
     * @param int|null $days neue Laufzeit ab jetzt; null = eine noch gültige Frist bleibt, eine abgelaufene beginnt mit DEFAULT_DAYS neu
     * @return string|null neuer Token; null, wenn die Einladung fehlt oder widerrufen ist
     */
    public function renew(int $id, ?int $days = null): ?string
    {
        $token = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');
        $changed = $this->db->execute(
            "UPDATE {$this->table()} SET token_hash = ?, expires_at = CASE WHEN ? = 1 OR expires_at <= ? THEN ? ELSE expires_at END, updated_at = ? WHERE id = ? AND revoked_at IS NULL",
            [self::hash($token), $days !== null ? 1 : 0, $now, self::expiry($days), $now, $id]
        )->rowCount();

        return $changed > 0 ? $token : null;
    }

    /** Widerrufen; laufende Uploads enden mit dem nächsten Teilstück. */
    public function revoke(int $id): bool
    {
        $now = date('Y-m-d H:i:s');

        return $this->db->execute("UPDATE {$this->table()} SET revoked_at = ?, updated_at = ? WHERE id = ? AND revoked_at IS NULL", [$now, $now, $id])->rowCount() > 0;
    }

    /** @return array<string, mixed>|null ohne `token_hash`, dazu `state` und `limits` */
    public function find(int $id): ?array
    {
        return $this->decorate($this->db->get_row("SELECT * FROM {$this->table()} WHERE id = ?", [$id]));
    }

    /** @return list<array<string, mixed>> wie find(), neueste zuerst, dazu `created_by_name` */
    public function list(int $limit = 50, int $offset = 0): array
    {
        $rows = $this->db->get_results(
            "SELECT i.*, u.display_name AS created_by_name FROM {$this->table()} i LEFT JOIN {$this->db->getPrefix()}users u ON u.id = i.created_by ORDER BY i.id DESC LIMIT " . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset)
        ) ?: [];

        return array_values(array_filter(array_map($this->decorate(...), $rows)));
    }

    public function count(): int
    {
        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table()}");
    }

    /** @return array<string, mixed>|null nur gültige Einladungen */
    public function findByToken(string $token): ?array
    {
        return preg_match('/^[0-9a-f]{64}$/D', $token) === 1 ? $this->findByHash(self::hash($token)) : null;
    }

    /** @return array<string, mixed>|null nur gültige Einladungen */
    public function findByHash(string $hash): ?array
    {
        try {
            $invitation = $this->decorate($this->db->get_row("SELECT * FROM {$this->table()} WHERE token_hash = ?", [$hash]));
        } catch (\Throwable $e) {
            // Vor dem Datenbank-Update fehlt die Tabelle; die öffentliche Seite bleibt erreichbar.
            error_log('Upload-Seite: Einladung nicht lesbar (' . $e::class . ')');

            return null;
        }

        return $invitation !== null && $invitation['state'] === 'active' ? $invitation : null;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Link für E-Mail und Anzeige. Nicht protokollieren. */
    public static function url(string $token, string $locale = 'de'): string
    {
        return rtrim((string) SITE_URL, '/') . (str_starts_with(strtolower($locale), 'en') ? '/en' : '') . '/upload?' . self::PARAM . '=' . $token;
    }

    /**
     * Eigene Grenzen in denselben Spannen wie die Einstellungen; leere Felder fehlen im Ergebnis.
     *
     * @param array<string, mixed> $input
     * @return array<string, int>
     */
    public static function normalizeLimits(array $input): array
    {
        $limits = [];
        foreach (self::LIMIT_KEYS as $key) {
            if (is_numeric($input[$key] ?? null) && (int) $input[$key] > 0) {
                [$min, $max] = PublicUploadSettings::LIMITS[$key];
                $limits[$key] = max($min, min($max, (int) $input[$key]));
            }
        }

        return $limits;
    }

    /**
     * `active`, `revoked`, `used` oder `expired`
     *
     * @param array<string, mixed> $row
     */
    public static function state(array $row): string
    {
        return match (true) {
            (string) ($row['revoked_at'] ?? '') !== '' => 'revoked',
            (int) $row['used_submissions'] >= (int) $row['max_submissions'] => 'used',
            (string) $row['expires_at'] <= date('Y-m-d H:i:s') => 'expired',
            default => 'active',
        };
    }

    /** @return array<string, mixed>|null */
    private function decorate(mixed $row): ?array
    {
        if (!is_object($row)) {
            return null;
        }
        $row = (array) $row;
        unset($row['token_hash']);
        $limits = json_decode((string) ($row['limits_json'] ?? ''), true);

        return $row + ['state' => self::state($row), 'limits' => self::normalizeLimits(is_array($limits) ? $limits : [])];
    }

    private function table(): string
    {
        return $this->db->getPrefix() . self::TABLE;
    }

    private static function expiry(mixed $days): string
    {
        return date('Y-m-d H:i:s', time() + self::number($days, 1, self::MAX_DAYS, self::DEFAULT_DAYS) * 86400);
    }

    private static function number(mixed $value, int $min, int $max, int $default): int
    {
        return is_numeric($value) ? max($min, min($max, (int) $value)) : $default;
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function error(string $code): WP_Error
    {
        return new WP_Error('upload_' . $code, UploadText::t('public_upload.error.' . $code));
    }
}
