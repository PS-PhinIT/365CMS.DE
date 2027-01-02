<?php
/**
 * PSR-3 kompatibles Logging-System
 *
 * Ersetzt alle direkten `error_log()`-Aufrufe durch strukturiertes,
 * level-basiertes Logging mit optionaler AuditLogger-Integration.
 *
 * Log-Levels (PSR-3):
 *   emergency | alert | critical | error | warning | notice | info | debug
 *
 * Konfiguration (Konstanten aus config/app.php):
 *   LOG_PATH   – Verzeichnis für Log-Dateien (Standard: ABSPATH . 'logs/')
 *   LOG_LEVEL  – Minimaler Level der geloggt wird (Standard: 'warning')
 *   CMS_DEBUG  – true → debug-Level aktiv, Ausgabe auch auf STDERR
 *   LOG_REPEAT_SECONDS – gleiche Warnung höchstens einmal in dieser Zeit (Standard: 3600, 0 = jede schreiben)
 *
 * @package CMSv2\Core
 * @see     https://www.php-fig.org/psr/psr-3/
 */

declare(strict_types=1);

namespace CMS;

use CMS\Contracts\LoggerInterface;

if (!defined('ABSPATH')) {
    exit;
}

class Logger implements LoggerInterface
{
    /**
     * Muster für Kontext-/Metadatenschlüssel mit Zugangsdaten (Eingabe: normalisierter snake_case-Schlüssel, siehe isSensitiveKey()).
     * Eindeutige Wörter wirken als Teilstring, mehrdeutige (auth, session, pass, pwd, mfa, otp, jwt, …) nur als ganzer Namensteil.
     * Jeder Schlüssel auf `_key` gilt als Zugangsdatum, außer bekannte Bezeichner-Felder (cache_key, setting_key, form_key, …).
     */
    public const SENSITIVE_KEY_PATTERN = '/' . self::SENSITIVE_KEY_WORDS . '|(?:^|_)(?:pass|pwd|mfa|otp|hmac|jwt|bearer|signature|sig)(?:_|$)|(?:^|_)(?!(?:cache|setting|form|template|meta|count|font|feature|status|source|scope|usage|assignment|option|field|config|lang|translation|route|sort|group|section|item|state|type|name|id)_key$)[a-z0-9]+_key$|(?:^|_)(?:session_id|sessionid)$|^(?:key|auth|session)$/';

    /**
     * Eindeutige Wörter, die in Schlüsseln als Teilstring gelten. In Freitext zählen sie nur am Namensende
     * (`access_token=` ja, `token_count=` oder `tokenizer=` nein), siehe isSensitiveTextName().
     */
    private const SENSITIVE_KEY_WORDS = 'password|passwd|passphrase|secret|token|nonce|csrf|credential|cookie|credit_card|authorization|apikey|privatekey|accesskey';

    // ── PSR-3 Log-Level-Konstanten (aufsteigend nach Gewicht) ──────────────

    public const EMERGENCY = 'emergency'; // System ist unbrauchbar
    public const ALERT     = 'alert';     // Sofortige Maßnahme erforderlich
    public const CRITICAL  = 'critical';  // Kritische Bedingung
    public const ERROR     = 'error';     // Laufzeitfehler
    public const WARNING   = 'warning';   // Warnung (kein Fehler, aber ungewöhnlich)
    public const NOTICE    = 'notice';    // Normale, aber beachtenswerte Ereignisse
    public const INFO      = 'info';      // Informationsmeldungen
    public const DEBUG     = 'debug';     // Detaillierte Debugging-Informationen

    /** Gewichtung der Log-Level für Schwellenwert-Vergleiche */
    private const LEVEL_WEIGHT = [
        self::DEBUG     => 0,
        self::INFO      => 1,
        self::NOTICE    => 2,
        self::WARNING   => 3,
        self::ERROR     => 4,
        self::CRITICAL  => 5,
        self::ALERT     => 6,
        self::EMERGENCY => 7,
    ];

    /** Level ab dem in den AuditLogger gespiegelt wird (CRITICAL+) */
    private const AUDIT_MIN_LEVEL = self::CRITICAL;

    /** Zusammenfassen gleicher Warnungen, siehe registerRepeat() */
    private const REPEAT_SECONDS = 3600;
    private const REPEAT_FILE = '.repeats.json';
    private const REPEAT_MAX_ENTRIES = 500;

    // ── Singleton ────────────────────────────────────────────────────────────

    private static ?self $instance = null;

    /** Absoluter Pfad zum Log-Verzeichnis */
    private string $logPath;

    /** Minimaler Log-Level (alles darunter wird ignoriert) */
    private string $minLevel;

    /** Channel-Name für Kontext-Identifikation */
    private string $channel;

    public static function instance(string $channel = 'cms'): self
    {
        if (self::$instance === null) {
            self::$instance = new self($channel);
        }
        return self::$instance;
    }

    private function __construct(string $channel = 'cms')
    {
        $this->channel  = $this->sanitizeChannel($channel);
        $this->logPath  = defined('LOG_PATH')  ? LOG_PATH  : (ABSPATH . 'logs/');
        $this->minLevel = self::resolveMinLevel(
            defined('LOG_LEVEL') ? LOG_LEVEL : null,
            defined('CMS_DEBUG') && CMS_DEBUG
        );

        // Sicherstellen dass das Log-Verzeichnis existiert
        if (!is_dir($this->logPath)) {
            // Race-Condition-sicher: mkdir kann scheitern wenn Verzeichnis parallel angelegt wurde
            if (!mkdir($this->logPath, 0750, true) && !is_dir($this->logPath)) {
                error_log('Logger: Log-Verzeichnis konnte nicht erstellt werden: ' . $this->logPath);
            }
        }
    }

    // ── PSR-3 convenience methods ─────────────────────────────────────────

    public function emergency(string $message, array $context = []): void
    {
        $this->log(self::EMERGENCY, $message, $context);
    }

    public function alert(string $message, array $context = []): void
    {
        $this->log(self::ALERT, $message, $context);
    }

    public function critical(string $message, array $context = []): void
    {
        $this->log(self::CRITICAL, $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log(self::ERROR, $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->log(self::WARNING, $message, $context);
    }

    public function notice(string $message, array $context = []): void
    {
        $this->log(self::NOTICE, $message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        $this->log(self::INFO, $message, $context);
    }

    public function debug(string $message, array $context = []): void
    {
        $this->log(self::DEBUG, $message, $context);
    }

    // ── Kern-Log-Methode ──────────────────────────────────────────────────

    /**
     * Schreibt einen Log-Eintrag.
     *
     * @param string               $level   PSR-3-Level (siehe Konstanten)
     * @param string               $message Nachrichtentext; {key} wird durch $context[$key] ersetzt
     * @param array<string, mixed> $context Kontextdaten; 'exception' wird als Throwable ausgewertet
     */
    public function log(string $level, string $message, array $context = []): void
    {
        // Level-Filter
        if (!$this->isLevelEnabled($level)) {
            return;
        }
        // „Als Benutzer ansehen“ (4.5.4): Nur Fehler stehen noch in der Datei, sonst bliebe ein Fehler in der Ansicht unbemerkt.
        if (Http\ReadOnlyMode::active() && !$this->isAboveOrEqual($level, self::ERROR)) {
            return;
        }

        // Message interpolation (PSR-3 §1.2)
        $message = $this->interpolate($message, $context);
        $message = $this->sanitizeLogLine($this->maskInlineSecrets($message));

        // Exception anhängen – ebenfalls bereinigt (keine Zeilenumbrüche/Log-Injection, keine Geheimnisse)
        if (isset($context['exception']) && $context['exception'] instanceof \Throwable) {
            $e       = $context['exception'];
            $message .= ' | Exception: ' . get_class($e) . ': ' . $this->sanitizeLogLine($this->maskInlineSecrets($e->getMessage()))
                . ' in ' . $this->sanitizeLogLine($e->getFile()) . ':' . $e->getLine();
        }

        // Datei-Log (tagesweise, z. B. logs/cms-2026-02-22.log)
        $file = $this->logPath . $this->channel . '-' . date('Y-m-d') . '.log';
        $contextText = !empty($context) ? ' ' . $this->formatContext($context) : '';
        if ($level === self::WARNING) {
            $repeats = $this->registerRepeat($message . $contextText, $file);
            if ($repeats === null) {
                return;
            }
            if ($repeats > 0) {
                $contextText .= sprintf(' (seit dem letzten Eintrag %d-mal wiederholt)', $repeats);
            }
        }

        // Formatierte Log-Zeile
        $line = sprintf(
            '[%s] [%s] [%s] %s%s',
            date('Y-m-d H:i:s'),
            strtoupper($level),
            $this->channel,
            $message,
            $contextText
        );

        // M-03: Kein @ – explizites Fehler-Handling statt stiller Unterdrückung
        $written = file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
        if ($written === false) {
            // Fallback auf error_log damit der Log-Eintrag nicht verloren geht
            error_log('[Logger-Fallback] ' . $line);
        }

        // Im Debug-Modus zusätzlich auf STDERR ausgeben
        if (defined('CMS_DEBUG') && CMS_DEBUG) {
            file_put_contents('php://stderr', $line . PHP_EOL);
        }

        // Kritische+ Level auch in AuditLogger spiegeln (wenn verfügbar)
        if ($this->isAboveOrEqual($level, self::AUDIT_MIN_LEVEL) && class_exists(AuditLogger::class)) {
            try {
                AuditLogger::instance()->log(
                    AuditLogger::CAT_SYSTEM,
                    'log_' . $level,
                    $message,
                    '',
                    null,
                    $this->sanitizeContext($context),
                    $level
                );
            } catch (\Throwable) {
                // AuditLogger-Fehler darf den Hauptablauf nicht unterbrechen
            }
        }
    }

    // ── Hilfsmethoden ─────────────────────────────────────────────────────

    /**
     * Prüft ob ein Level aktuell aktiv ist (über dem Schwellenwert).
     */
    public function isLevelEnabled(string $level): bool
    {
        return $this->isAboveOrEqual($level, $this->minLevel);
    }

    /**
     * Erzeugt einen neuen Logger mit eigenem Channel.
     * Teilt denselben Singleton-Pfad, aber eigenen Channel-Namen.
     */
    public function withChannel(string $channel): self
    {
        $clone          = clone $this;
        $clone->channel = $this->sanitizeChannel($channel);
        return $clone;
    }

    /**
     * Mindest-Level aus der Konstante `LOG_LEVEL`. Audit 4.2.0 (AP-15, 15.3): Groß-/Kleinschreibung und Leerraum
     * werden ignoriert; ein unbekannter Wert fällt auf den Standard zurück (sonst Gewicht 0 = alles bis `debug`).
     */
    public static function resolveMinLevel(mixed $configured, bool $debug): string
    {
        $default = $debug ? self::DEBUG : self::WARNING;
        if (!is_string($configured)) {
            return $default;
        }

        $level = strtolower(trim($configured));

        return isset(self::LEVEL_WEIGHT[$level]) ? $level : $default;
    }

    // ── Private Helfer ────────────────────────────────────────────────────

    /**
     * 4.3.11: Gleiche Warnungen zusammenfassen. Ein veraltetes Plugin schrieb sonst bei jedem Seitenaufruf dieselben Zeilen
     * und verdeckte alles andere. Fehler (error und höher) werden immer geschrieben. Lässt sich der Stand nicht lesen oder
     * sperren, wird die Zeile geschrieben.
     *
     * @return int|null unterdrückte Wiederholungen seit dem letzten Eintrag; null = diese Zeile nicht schreiben
     */
    private function registerRepeat(string $line, string $file): ?int
    {
        $window = defined('LOG_REPEAT_SECONDS') ? (int) LOG_REPEAT_SECONDS : self::REPEAT_SECONDS;
        if ($window <= 0 || (defined('CMS_DEBUG') && CMS_DEBUG)) {
            return 0;
        }
        $handle = is_dir($this->logPath) ? @fopen($this->logPath . self::REPEAT_FILE, 'c+') : false;
        if ($handle === false) {
            return 0;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return 0;
            }
            $entries = json_decode((string) stream_get_contents($handle), true);
            $entries = is_array($entries) ? $entries : [];
            $now = time();
            $key = hash('xxh128', $this->channel . '|' . $line);
            [$written, $count] = is_array($entries[$key] ?? null) ? array_map('intval', array_pad(array_values($entries[$key]), 2, 0)) : [0, 0];
            // Jede Tagesdatei enthält die Warnung mindestens einmal, auch nach dem Leeren der Protokolle.
            clearstatcache(true, $file);
            $suppress = $written > 0 && $written <= $now && $now - $written < $window
                && date('Y-m-d', $written) === date('Y-m-d', $now) && is_file($file) && (int) filesize($file) > 0;
            unset($entries[$key]);
            $entries[$key] = $suppress ? [$written, $count + 1] : [$now, 0];
            if (count($entries) > self::REPEAT_MAX_ENTRIES) {
                $entries = array_slice($entries, -self::REPEAT_MAX_ENTRIES, null, true);
            }
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, (string) json_encode($entries));
            fflush($handle);

            return $suppress ? null : $count;
        } finally {
            fclose($handle);
        }
    }

    private function isAboveOrEqual(string $level, string $minLevel): bool
    {
        $weight    = self::LEVEL_WEIGHT[$level]    ?? 0;
        $minWeight = self::LEVEL_WEIGHT[$minLevel] ?? 0;
        return $weight >= $minWeight;
    }

    /**
     * PSR-3-konforme Message-Interpolation: {key} → context[key].
     */
    private function interpolate(string $message, array $context): string
    {
        $replace = [];
        foreach ($context as $key => $val) {
            if (is_string($val) || is_numeric($val)) {
                $replace['{' . $key . '}'] = (string)$val;
            }
        }
        return strtr($message, $replace);
    }

    /**
     * Kontext-Array in lesbares Format umwandeln (ohne sensible Daten).
     */
    private function formatContext(array $context): string
    {
        $safe = $this->sanitizeContext($context);
        return json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';
    }

    /**
     * Sensible Schlüssel aus dem Kontext entfernen vor Ausgabe/Speicher.
     */
    private function sanitizeContext(array $context): array
    {
        foreach ($context as $k => $v) {
            if (self::isSensitiveKey($k)) {
                $context[$k] = '***';
            } elseif ($v instanceof \Throwable) {
                // Exceptions in serialisierbares Format umwandeln
                $context[$k] = get_class($v) . ': ' . $this->sanitizeLogLine($this->maskInlineSecrets($v->getMessage()));
            } elseif (is_string($v)) {
                $context[$k] = $this->sanitizeLogLine($this->maskInlineSecrets($v));
            } elseif (is_array($v)) {
                $context[$k] = $this->sanitizeContext($v);
            }
        }
        return $context;
    }

    /**
     * Schlüssel mit Zugangsdaten (auch für AuditLogger-Metadaten). Geprüft werden ganze Namensteile
     * (snake_case, camelCase, Bindestriche), damit z. B. `cache_key`, `author_id`, `keyword` oder
     * `session_timeout` lesbar bleiben; `password`, `api_key`, `csrfToken`, `session_id`, `key` bleiben maskiert.
     */
    public static function isSensitiveKey(int|string $key): bool
    {
        return preg_match(self::SENSITIVE_KEY_PATTERN, self::normalizeKey($key)) === 1;
    }

    /**
     * Audit 4.3.6 UPD-05: Name vor einem Wert in Freitext. Es gilt dieselbe Regel wie für Kontextschlüssel
     * ({@see SENSITIVE_KEY_PATTERN}); die Teilstring-Wörter (token, secret, cookie …) zählen nur am Namensende, damit
     * `token_count=5`, `tokenizer=x` oder `cookie_banner: an` lesbar bleiben. `otp_code`, `hmac_key`, `session_id` zählen.
     */
    private static function isSensitiveTextName(string $name): bool
    {
        $normalized = self::normalizeKey($name);
        if (preg_match(self::SENSITIVE_KEY_PATTERN, $normalized) !== 1) {
            return false;
        }
        if (preg_match('/(?:' . self::SENSITIVE_KEY_WORDS . ')$/', $normalized) === 1) {
            return true;
        }
        $withoutWords = trim(preg_replace('/(?:' . self::SENSITIVE_KEY_WORDS . ')/', '_', $normalized) ?? '', '_');

        return preg_match(self::SENSITIVE_KEY_PATTERN, $withoutWords) === 1;
    }

    /** snake_case-Form eines Schlüssels: camelCase getrennt, alles außer a-z0-9 wird `_`. */
    private static function normalizeKey(int|string $key): string
    {
        $normalized = strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', (string) $key) ?? (string) $key);
        $normalized = preg_replace('/[^a-z0-9]+/', '_', $normalized) ?? $normalized;

        return trim($normalized, '_');
    }

    private function sanitizeChannel(string $channel): string
    {
        $channel = strtolower(trim($channel));
        $channel = preg_replace('/[^a-z0-9_.-]/', '-', $channel) ?? '';
        $channel = trim($channel, '.-');

        return $channel !== '' ? substr($channel, 0, 80) : 'cms';
    }

    private function sanitizeLogLine(string $value): string
    {
        // Ungültiges UTF-8 (z. B. Latin-1-Dateinamen) ersetzen statt die ganze Meldung zu verlieren.
        if (function_exists('mb_scrub')) {
            $value = mb_scrub($value, 'UTF-8');
        }
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? (preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? $value);

        return trim($value);
    }

    private function maskInlineSecrets(string $value): string
    {
        return self::maskCredentialsInText($value);
    }

    /**
     * Gemeinsame Muster für Zugangsdaten in Freitext (Logger, AuditLogger, Ops\Redactor). Idempotent: bereits ersetzte
     * Werte bleiben gleich.
     *
     * Audit 4.3 OPS-02: Erfasst `Authorization: Basic …` (auch `Proxy-Authorization`, das Verfahren bleibt lesbar),
     * Bearer-Token, Zugangsdaten in URLs auch ohne Benutzer (`redis://:pw@host`), kurze Namen in Query und DSN
     * (`?sig=`, `;password=`) sowie zusammengesetzte Namen (`db_password=`, `client_secret=`, `access_token:`) auch in
     * JSON (`"client_secret":"…"`, escaped `\"…\"`) und mit Werten in Anführungszeichen samt Leerzeichen. Nicht erfasst:
     * Digest-Kopfzeilen (nur das erste Wort).
     *
     * Audit 4.3.6 UPD-05: Ob ein Name vor `=`, `:`, `=>` oder `] =>` ein Zugangsdatum ist, entscheidet dieselbe Regel wie
     * für Kontextschlüssel ({@see isSensitiveKey()}), also auch `smtp_pass`, `hmac_key`, `otp_code`, `jwt`, `nonce`,
     * `session_id` und PHP-Array-Ausgaben (`'db_pass' => '…'`, `[db_pass] => …`). Alle Muster laufen in linearer Zeit
     * (Namen beginnen nur am Wortanfang, Wiederholungen ohne Rücksprung). Scheitert ein Muster trotzdem (PCRE-Limit),
     * wird der ganze Text ersetzt statt ihn unmaskiert weiterzugeben.
     */
    public static function maskCredentialsInText(string $value, string $mask = '***'): string
    {
        $steps = [
            [
                '/\b((?:proxy[_-]?)?authorization\\\\?["\']?\s*[=:]\s*\\\\?["\']?)(?:(basic|bearer|negotiate|ntlm|token|apikey)\s+)?[^\s"\'\\\\,;]++/i',
                static fn (array $m): string => $m[1] . (($m[2] ?? '') !== '' ? $m[2] . ' ' : '') . $mask,
            ],
            ['/\b(Bearer\s+)[A-Za-z0-9._~+\/-]++=*/i', '${1}' . $mask],
            ['#(?<![a-z0-9+.-])([a-z][a-z0-9+.-]*+://)[^/\s:@]*+:[^/\s@]*+@#i', '${1}' . $mask . '@'],
            ['/([?&;](?:token|csrf_token|nonce|key|secret|password|passwd|pass|pwd|signature|sig)=)[^&;#\s]++/i', '${1}' . $mask],
            // UPD-05: Kopfzeilen, deren ganzer Wert geheim ist (`Cookie:`, `Set-Cookie:`, `X-Webhook-Signature:`,
            // `X-Hub-Signature-256:`), bis zum Zeilenende; der Wert kann Kommas und Semikolons enthalten.
            [
                '/(?<![A-Za-z0-9-])((?:set-)?cookie|(?:[A-Za-z0-9]+-){1,8}(?:signature|hmac|token|cookie)(?:-\d+)?)(\s*+:[ \t]*+)(?!\s)[^\r\n"\\\\]++/i',
                '${1}${2}' . $mask,
            ],
            // UPD-05: `define('DB_PASS', '…')` aus Konfigurationsdateien; der Name wird wie ein Kontextschlüssel geprüft.
            [
                '/\b(define\(\s*+([\'"])([A-Za-z0-9_]++)\2\s*+,\s*+)(?|(\')((?:[^\'\\\\]++|\\\\.)*+)\'|(")((?:[^"\\\\]++|\\\\.)*+)")/i',
                static fn (array $m): string => self::isSensitiveKey($m[3]) ? $m[1] . $m[4] . $mask . $m[4] : $m[0],
            ],
            // UPD-05: bekannte Token-Formate unabhängig vom Namen davor (Stripe, AWS, Slack, GitHub, GitLab) und Webhook-URLs.
            [
                '/\b(?:(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{8,}+|whsec_[A-Za-z0-9+\/=]{8,}+|(?:AKIA|ASIA)[A-Z0-9]{16}|xox[abposr]-[A-Za-z0-9-]{8,}+|gh[pousr]_[A-Za-z0-9]{20,}+|github_pat_[A-Za-z0-9_]{20,}+|glpat-[A-Za-z0-9_-]{16,}+)\b/',
                $mask,
            ],
            ['#\b((?:hooks\.slack\.com/(?:services|workflows|triggers)|(?:discord|discordapp)\.com/api/webhooks)/)[^\s"\'<>]++#i', '${1}' . $mask],
        ];
        foreach ($steps as [$pattern, $replacement]) {
            $next = is_string($replacement)
                ? preg_replace($pattern, $replacement, $value)
                : preg_replace_callback($pattern, $replacement, $value);
            if ($next === null) {
                return $mask;
            }
            $value = $next;
        }

        // UPD-05: Name vor `=`, `:`, `=>`, `] =>` (auch JSON, escaped JSON, PHP-Array-Ausgaben). Entschieden wird mit
        // isSensitiveTextName(); `bypass=`, `compass:`, `cache_key=`, `token_count=` bleiben lesbar. `Authorization` behandelt das Muster oben.
        $value = self::maskNamedValues(
            $value,
            '/(?<![A-Za-z0-9_-])([_-]*+[A-Za-z0-9]++(?:[_-]++[A-Za-z0-9]++)*+)\\\\?["\']?\]?\s*+(?:=>|=|:(?![:\/]))\s*+/i',
            '/\\\\?"(?:[^"\\\\]++|\\\\(?!"))*+\\\\?"|\'[^\']*+\'|[^\s&;,"\'}]++/A',
            static fn (string $name): bool => self::isSensitiveTextName($name) && preg_match('/authorization$/i', $name) !== 1,
            [],
            $mask
        );
        if ($value === null) {
            return $mask;
        }
        // UPD-05: zusammengesetzte snake_case-Bezeichner mit Leerzeichen als Trenner (`api_key Hunter2`, `client_secret abc`),
        // nur wenn der Name wie ein Kontextschlüssel als Zugangsdatum gilt (cache_key, setting_key … bleiben). Namen mit
        // Bindestrich sind meist Fließtext („Microsoft-Graph-Token Fehler“) und bleiben unverändert.
        $value = self::maskNamedValues(
            $value,
            '/(?<![A-Za-z0-9_])([A-Za-z0-9]++(?:_[A-Za-z0-9]++)++)(?<=_password|_passwd|_passphrase|_secret|_token|_credential|_key|_pass|_pwd)[ \t]++(?![=:\s])/i',
            '/[^\s&;,"\'}]++/A',
            self::isSensitiveTextName(...),
            [$mask, '***', '[entfernt]'],
            $mask
        );

        return $value ?? $mask;
    }

    /**
     * Ersetzt Werte hinter Namen. `$namePattern` findet Name (Gruppe 1) samt Trenner; nur bei einem geheimen Namen wird der
     * Wert ab dort mit `$valuePattern` (verankert) gelesen. Nach einem harmlosen Namen geht die Suche direkt hinter dem
     * Trenner weiter, damit `Fehler: password=…` erkannt wird; jeder Teil des Textes wird so nur einmal gelesen.
     * Liefert null, wenn PCRE scheitert.
     *
     * @param callable(string): bool $isSecretName
     * @param list<string>           $keep         Werte, die unverändert bleiben (bereits ersetzt)
     */
    private static function maskNamedValues(string $value, string $namePattern, string $valuePattern, callable $isSecretName, array $keep, string $mask): ?string
    {
        $result = '';
        $copied = 0;
        $offset = 0;
        while (($hit = preg_match($namePattern, $value, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            $offset = $match[0][1] + strlen($match[0][0]);
            if (!$isSecretName($match[1][0]) || preg_match($valuePattern, $value, $found, 0, $offset) !== 1 || in_array($found[0], $keep, true)) {
                continue;
            }
            $quote = match (true) {
                str_starts_with($found[0], '\\"') => '\\"',
                str_starts_with($found[0], '"') => '"',
                str_starts_with($found[0], "'") => "'",
                default => '',
            };
            $result .= substr($value, $copied, $offset - $copied) . $quote . $mask . $quote;
            $copied = $offset = $offset + strlen($found[0]);
        }
        if ($hit === false || preg_last_error() !== PREG_NO_ERROR) {
            return null;
        }

        return $result . substr($value, $copied);
    }
}
