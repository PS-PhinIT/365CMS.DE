<?php
/**
 * Verwaltung und Anmeldung der API-Clients (4.4.0, V44-04). Geheimnisse liegen nur als Hash vor und erscheinen einmal beim Erzeugen.
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Security;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentLocalizationService;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiClientService
{
    public const OPTION_ENABLED = 'api_public_enabled';

    /** Beginn eines direkten Schlüssels: `cms_key_<client_id>_<geheimnis>`. */
    public const KEY_PREFIX = 'cms_key_';
    public const SECRET_PREFIX = 'cms_secret_';

    public const RATE_DEFAULT = 60;
    public const RATE_MIN = 10;
    public const RATE_MAX = 600;
    private const RATE_WINDOW = 60;

    /** Fehlgeschlagene Anmeldungen je IP, danach antwortet die API mit 429, ohne das Geheimnis zu prüfen. */
    public const FAILURE_ACTION = 'api_client_auth';
    public const FAILURE_LIMIT = 20;
    public const FAILURE_WINDOW = 900;
    /** Tokens je IP und Minute. */
    public const TOKEN_ACTION = 'api_client_token';
    public const TOKEN_LIMIT = 30;

    /** Ablehnungen eines Clients am selben Tag, ab denen auch falsche Geheimnisse einen Alarm auslösen. */
    public const ALERT_REJECTIONS = 10;

    /** Tage, die die Nutzungszahlen bleiben. */
    public const USAGE_DAYS = 365;

    /** Hash eines zufälligen, verworfenen Geheimnisses: Unbekannte Clients kosten dieselbe Zeit wie bekannte. */
    private const DUMMY_HASH = '$2y$10$4oFmxk7QXgBdYMWx4GNjlO/UXkrm5fDs.tLmGSQFk9lWUOKG5LgVu';
    private const HASH_OPTIONS = ['cost' => 10];

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly string $table;
    private readonly string $usage;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->table = $this->db->getPrefix() . 'api_clients';
        $this->usage = $this->db->getPrefix() . 'api_client_usage';
    }

    public static function isEnabled(): bool
    {
        return (string) \get_option(self::OPTION_ENABLED, '0') === '1';
    }

    // ── Verwaltung ───────────────────────────────────────────────────────

    /** @return list<ApiClient> */
    public function all(): array
    {
        return array_map(static fn (object $row): ApiClient => ApiClient::fromRow((array) $row), $this->db->get_results("SELECT * FROM {$this->table} ORDER BY status = 'revoked', name, id") ?: []);
    }

    public function find(int $id): ?ApiClient
    {
        $row = $this->db->get_row("SELECT * FROM {$this->table} WHERE id = ? LIMIT 1", [$id]);

        return $row !== null ? ApiClient::fromRow((array) $row) : null;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{success: true, id: int, client_id: string, secret: string}|array{success: false, error: string}
     */
    public function create(array $input, int $userId): array
    {
        $kind = ($input['kind'] ?? '') === ApiClient::KIND_KEY ? ApiClient::KIND_KEY : ApiClient::KIND_CLIENT;
        $values = $this->validated($input, $kind);
        if (is_string($values)) {
            return ['success' => false, 'error' => $values];
        }
        $clientId = bin2hex(random_bytes(10));
        [$secret, $hash] = $this->newSecret($kind, $clientId);
        $now = time();
        $values += ['client_id' => $clientId, 'kind' => $kind, 'secret_hash' => $hash, 'status' => ApiClient::ACTIVE, 'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now];
        $this->db->execute(
            "INSERT INTO {$this->table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')',
            array_values($values)
        );
        $id = (int) $this->db->lastInsertId();
        $this->changed('created', $id, (string) $values['name'], ['kind' => $kind, 'scopes' => json_decode($values['scopes_json'], true)]);

        return ['success' => true, 'id' => $id, 'client_id' => $clientId, 'secret' => $secret];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{success: bool, error?: string}
     */
    public function update(int $id, array $input): array
    {
        $client = $this->editable($id);
        if (is_string($client)) {
            return ['success' => false, 'error' => $client];
        }
        $values = $this->validated($input, $client->kind, $client);
        if (is_string($values)) {
            return ['success' => false, 'error' => $values];
        }
        $values += ['status' => empty($input['is_active']) ? ApiClient::PAUSED : ApiClient::ACTIVE, 'updated_at' => time()];
        $this->db->execute("UPDATE {$this->table} SET " . implode(' = ?, ', array_keys($values)) . ' = ? WHERE id = ?', [...array_values($values), $id]);
        $this->changed('updated', $id, (string) $values['name'], ['status' => $values['status'], 'scopes' => json_decode($values['scopes_json'], true)]);

        return ['success' => true];
    }

    /**
     * Neues Geheimnis; das alte und alle damit geholten Tokens gelten sofort nicht mehr.
     *
     * @return array{success: true, client_id: string, secret: string}|array{success: false, error: string}
     */
    public function rotate(int $id): array
    {
        $client = $this->editable($id);
        if (is_string($client)) {
            return ['success' => false, 'error' => $client];
        }
        [$secret, $hash] = $this->newSecret($client->kind, $client->clientId);
        $now = time();
        $this->db->execute("UPDATE {$this->table} SET secret_hash = ?, secret_version = secret_version + 1, rotated_at = ?, updated_at = ? WHERE id = ?", [$hash, $now, $now, $id]);
        $this->changed('rotated', $id, $client->name);

        return ['success' => true, 'client_id' => $client->clientId, 'secret' => $secret];
    }

    /** Endgültig sperren. Die Zeile bleibt stehen, damit eine spätere Verwendung auffällt. */
    public function revoke(int $id): bool
    {
        $now = time();
        $revoked = $this->db->execute(
            "UPDATE {$this->table} SET status = ?, secret_version = secret_version + 1, revoked_at = ?, updated_at = ? WHERE id = ? AND status <> ?",
            [ApiClient::REVOKED, $now, $now, $id, ApiClient::REVOKED]
        )->rowCount() > 0;
        if ($revoked) {
            $this->changed('revoked', $id, $this->find($id)->name ?? '');
        }

        return $revoked;
    }

    /** Nur widerrufene Clients; das Audit-Protokoll behält die Einträge. */
    public function delete(int $id): bool
    {
        $client = $this->find($id);
        if ($client === null || $client->status !== ApiClient::REVOKED) {
            return false;
        }
        $this->db->execute("DELETE FROM {$this->usage} WHERE api_client_id = ?", [$id]);
        $this->db->execute("DELETE FROM {$this->table} WHERE id = ?", [$id]);
        $this->changed('deleted', $id, $client->name);

        return true;
    }

    /** @return array<int, array{requests: int, rejected: int}> Summen der letzten Tage je Client */
    public function usage(int $days = 30): array
    {
        $usage = [];
        foreach ($this->db->get_results("SELECT api_client_id, SUM(request_count) AS requests, SUM(rejected_count) AS rejected FROM {$this->usage} WHERE day > ? GROUP BY api_client_id", [date('Y-m-d', time() - $days * 86400)]) ?: [] as $row) {
            $usage[(int) $row->api_client_id] = ['requests' => (int) $row->requests, 'rejected' => (int) $row->rejected];
        }

        return $usage;
    }

    public function countPurgeableUsage(): int
    {
        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->usage} WHERE day < ?", [date('Y-m-d', time() - self::USAGE_DAYS * 86400)]);
    }

    public function purgeUsage(): int
    {
        return $this->db->execute("DELETE FROM {$this->usage} WHERE day < ?", [date('Y-m-d', time() - self::USAGE_DAYS * 86400)])->rowCount();
    }

    /** Gelöschtes Konto: Die Integration bleibt, der Bezug zur Person entfällt. */
    public function forgetUser(int $userId): void
    {
        if ($userId > 0) {
            $this->db->execute("UPDATE {$this->table} SET created_by = 0 WHERE created_by = ?", [$userId]);
        }
    }

    // ── Anmeldung ────────────────────────────────────────────────────────

    /** Prüft Kennung und Geheimnis. Jede Ablehnung sieht für den Aufrufer gleich aus, der Grund steht nur in der Verwaltung. */
    public function authenticate(string $clientId, string $secret, string $kind, string $ip): ApiClient
    {
        // Nur zählen, nicht reservieren: Gültige Anfragen dürfen sich nicht gegenseitig sperren. Gleichzeitige Fehlversuche können
        // das Limit um die Zahl der laufenden Anfragen überschreiten; bei 256 Bit Zufall ist das ohne Bedeutung.
        if (Security::countDbIpAttempts($ip, self::FAILURE_ACTION, self::FAILURE_WINDOW) >= self::FAILURE_LIMIT) {
            Hooks::doAction('cms_api_client_rejected', 0, 'too_many_failures');
            throw ApiException::tooManyRequests(self::FAILURE_WINDOW);
        }
        $row = preg_match('/^[a-f0-9]{20}$/D', $clientId) === 1 ? $this->db->get_row("SELECT * FROM {$this->table} WHERE client_id = ? LIMIT 1", [$clientId]) : null;
        $plain = preg_match('/^(?:' . self::SECRET_PREFIX . ')?([a-f0-9]{64})$/D', $secret, $match) === 1 ? $match[1] : '';
        $valid = password_verify($plain, $row !== null ? (string) $row->secret_hash : self::DUMMY_HASH);
        if ($row === null) {
            $this->failed(null, 'unknown_client', $ip);
            throw ApiException::invalidClient();
        }
        $client = ApiClient::fromRow((array) $row);
        $reason = match (true) {
            !$valid || $plain === '' => 'wrong_secret',
            $client->kind !== $kind => 'wrong_kind',
            default => $client->blockedReason() ?? ($this->ipAllowed($client, $ip) ? null : 'ip'),
        };
        if ($reason !== null) {
            $this->failed($client, $reason, $ip);
            throw ApiException::invalidClient();
        }

        return $client;
    }

    /** Client eines gültig signierten Tokens; Sperre, Ablauf und neues Geheimnis wirken sofort. */
    public function forToken(string $clientId, int $secretVersion, string $ip): ApiClient
    {
        $row = $this->db->get_row("SELECT * FROM {$this->table} WHERE client_id = ? LIMIT 1", [$clientId]);
        $client = $row !== null ? ApiClient::fromRow((array) $row) : null;
        $reason = match (true) {
            $client === null => 'unknown_client',
            $client->blockedReason() !== null => $client->blockedReason(),
            $client->secretVersion !== $secretVersion => 'token_outdated',
            !$this->ipAllowed($client, $ip) => 'ip',
            default => null,
        };
        if ($client === null || $reason !== null) {
            // Nach einem Wechsel des Geheimnisses sind Tokens bis zu 15 Minuten lang normal veraltet, das zählt nicht als Angriff.
            if ($client !== null && $reason !== 'token_outdated') {
                $this->failed($client, (string) $reason, $ip, false);
            }
            throw ApiException::invalidToken();
        }

        return $client;
    }

    /**
     * Zählt die Anfrage. Eine einzelne Anweisung, damit gleichzeitige Anfragen das Limit nicht unterlaufen.
     *
     * @return array{limit: int, remaining: int, reset: int, exceeded: bool}
     */
    public function consume(ApiClient $client): array
    {
        $now = time();
        $window = $now - $now % self::RATE_WINDOW;
        $this->db->execute(
            "UPDATE {$this->table} SET window_count = LAST_INSERT_ID(IF(window_start = ?, window_count + 1, 1)), window_start = ?, last_used_at = ? WHERE id = ?",
            [$window, $window, $now, $client->id]
        );
        $count = (int) $this->db->get_var('SELECT LAST_INSERT_ID()');
        $exceeded = $count > $client->rateLimit;
        $this->countUsage($client->id, $exceeded ? 'rejected_count' : 'request_count');

        return ['limit' => $client->rateLimit, 'remaining' => max(0, $client->rateLimit - $count), 'reset' => $window + self::RATE_WINDOW - $now, 'exceeded' => $exceeded];
    }

    public static function ipMatches(string $ip, string $rule): bool
    {
        [$network, $bits] = explode('/', $rule, 2) + [1 => null];
        $address = @inet_pton($ip);
        $range = @inet_pton($network);
        if ($address === false || $range === false || strlen($address) !== strlen($range)) {
            return false;
        }
        $bits = $bits === null ? strlen($range) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($address, 0, $bytes) !== substr($range, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;

        return $rest === 0 || (ord($address[$bytes]) >> (8 - $rest)) === (ord($range[$bytes]) >> (8 - $rest));
    }

    private function ipAllowed(ApiClient $client, string $ip): bool
    {
        return $client->allowedIps === [] || array_any($client->allowedIps, static fn (string $rule): bool => self::ipMatches($ip, $rule));
    }

    private function failed(?ApiClient $client, string $reason, string $ip, bool $countForIp = true): void
    {
        if ($countForIp) {
            Security::recordDbRateLimitAttempt($ip, self::FAILURE_ACTION);
        }
        if ($client === null) {
            return;
        }
        // Ein abgelehntes Token lässt sich beliebig oft wiederholen: höchstens alle zehn Sekunden festhalten.
        if (!$countForIp && $client->lastFailure === $reason && $client->lastFailedAt > time() - 10) {
            return;
        }
        $this->db->execute("UPDATE {$this->table} SET last_failed_at = ?, last_failure = ? WHERE id = ?", [time(), $reason, $client->id]);
        $this->countUsage($client->id, 'rejected_count');
        // Ein falsches Geheimnis kann jeder senden, der die Kennung kennt: Alarm erst bei Häufung. Bei allen anderen Gründen
        // stimmte das Geheimnis oder das Token.
        $rejected = $reason === 'wrong_secret'
            ? (int) $this->db->get_var("SELECT rejected_count FROM {$this->usage} WHERE api_client_id = ? AND day = ?", [$client->id, date('Y-m-d')])
            : self::ALERT_REJECTIONS;
        if ($rejected >= self::ALERT_REJECTIONS) {
            Hooks::doAction('cms_api_client_rejected', $client->id, $reason);
        }
    }

    private function countUsage(int $id, string $column): void
    {
        $this->db->execute("INSERT INTO {$this->usage} (api_client_id, day, {$column}) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE {$column} = {$column} + 1", [$id, date('Y-m-d')]);
    }

    /** @return array{0: string, 1: string} Geheimnis zum Anzeigen und sein Hash */
    private function newSecret(string $kind, string $clientId): array
    {
        $plain = bin2hex(random_bytes(32));

        // Gehasht wird nur der zufällige Teil: bcrypt berücksichtigt höchstens 72 Zeichen.
        return [$kind === ApiClient::KIND_KEY ? self::KEY_PREFIX . $clientId . '_' . $plain : self::SECRET_PREFIX . $plain, password_hash($plain, PASSWORD_BCRYPT, self::HASH_OPTIONS)];
    }

    private function editable(int $id): ApiClient|string
    {
        $client = $this->find($id);

        return match (true) {
            $client === null => 'Diese Integration gibt es nicht mehr.',
            $client->status === ApiClient::REVOKED => 'Die Integration ist widerrufen und lässt sich nicht mehr ändern. Lege bei Bedarf eine neue an.',
            default => $client,
        };
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, int|string>|string geprüfte Spalten oder die Fehlermeldung
     */
    private function validated(array $input, string $kind, ?ApiClient $current = null): array|string
    {
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $list = static fn (string $key): array => is_array($input[$key] ?? null) ? array_filter($input[$key], 'is_string') : [];
        $name = (string) preg_replace('/\s+/u', ' ', $text('name'));
        if ($name === '' || mb_strlen($name) > 100) {
            return 'Bitte einen Namen mit höchstens 100 Zeichen angeben.';
        }
        $scopes = ApiScopes::clean($list('scopes'), $kind);
        if ($scopes === []) {
            return 'Bitte mindestens einen Scope wählen.';
        }
        // Gespeicherte Werte bleiben erlaubt, auch wenn der Typ oder die Sprache gerade abgeschaltet ist: Sonst fiele die
        // Eingrenzung beim nächsten Speichern weg und der Client sähe alles.
        $types = array_values(array_intersect(array_unique([...self::contentTypes(), ...($current->types ?? [])]), $list('types')));
        $locales = array_values(array_intersect(array_unique([...self::locales(), ...($current->locales ?? [])]), $list('locales')));
        // Eine Auswahl, die nur Unbekanntes enthält, darf nicht als „alle“ gelten.
        if (($types === [] && $list('types') !== []) || ($locales === [] && $list('locales') !== [])) {
            return 'Ein gewählter Inhaltstyp oder eine gewählte Sprache steht nicht mehr zur Verfügung. Bitte die Seite neu laden.';
        }
        $ips = preg_split('/[\s,;]+/', $text('allowed_ips'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($ips) > 50) {
            return 'Bitte höchstens 50 IP-Adressen oder Netze angeben.';
        }
        foreach ($ips as $rule) {
            if (!self::validIpRule($rule)) {
                return sprintf('„%s“ ist keine gültige IP-Adresse und kein gültiges Netz (z. B. 203.0.113.0/24).', mb_substr($rule, 0, 60));
            }
        }
        $rate = $text('rate_limit') === '' ? self::RATE_DEFAULT : (ctype_digit($text('rate_limit')) ? (int) $text('rate_limit') : 0);
        if ($rate < self::RATE_MIN || $rate > self::RATE_MAX) {
            return sprintf('Das Limit muss zwischen %d und %d Anfragen je Minute liegen.', self::RATE_MIN, self::RATE_MAX);
        }
        $expires = 0;
        if ($text('expires_on') !== '') {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $text('expires_on'));
            if ($day === false || $day->format('Y-m-d') !== $text('expires_on') || (int) $day->format('Y') > 2100) {
                return 'Das Ablaufdatum ist ungültig.';
            }
            // Der gewählte Tag gilt noch ganz.
            $expires = $day->modify('+1 day')->getTimestamp();
            if ($expires <= time() && $expires !== ($current->expiresAt ?? 0)) {
                return 'Das Ablaufdatum liegt in der Vergangenheit.';
            }
        }
        $json = static fn (array $value): string => (string) json_encode(array_values($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'name' => $name,
            'description' => mb_substr($text('description'), 0, 500),
            'scopes_json' => $json($scopes),
            'types_json' => $json($types),
            'locales_json' => $json($locales),
            'allowed_ips_json' => $json(array_unique($ips)),
            'rate_limit' => $rate,
            'expires_at' => $expires,
        ];
    }

    private static function validIpRule(string $rule): bool
    {
        [$network, $bits] = explode('/', $rule, 2) + [1 => null];
        if (filter_var($network, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return $bits === null || (ctype_digit($bits) && strlen($bits) <= 3 && (int) $bits <= (str_contains($network, ':') ? 128 : 32));
    }

    /** @return list<string> Inhaltstypen der API: `posts`, `pages` und die Schlüssel der eigenen Typen */
    public static function contentTypes(): array
    {
        return ['posts', 'pages', ...array_values(array_map(static fn ($type): string => $type->key, ContentTypeRepository::getInstance()->active()))];
    }

    /** @return list<string> */
    public static function locales(): array
    {
        return ['de', ...ContentLocalizationService::getInstance()->getContentLocales()];
    }

    /** @param array<string, mixed> $details nie Geheimnisse */
    private function changed(string $action, int $id, string $name, array $details = []): void
    {
        $texts = [
            'created' => 'API-Integration angelegt', 'updated' => 'API-Integration geändert', 'rotated' => 'Geheimnis einer API-Integration erneuert',
            'revoked' => 'API-Integration widerrufen', 'deleted' => 'API-Integration gelöscht',
        ];
        try {
            AuditLogger::instance()->log('security', 'api.client.' . $action, $texts[$action] . ': ' . $name, 'api_client', $id, $details, $action === 'updated' ? 'info' : 'warning');
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('api')->warning('Änderung an einer API-Integration nicht protokolliert.', ['exception' => $e::class]);
        }
        Hooks::doAction('cms_api_client_changed', $id, $action);
    }
}
