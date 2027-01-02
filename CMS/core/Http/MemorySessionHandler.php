<?php
declare(strict_types=1);

namespace CMS\Http;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sitzung, die nur im Speicher dieser Anfrage lebt („Als Benutzer ansehen“, 4.5.4).
 *
 * Die echte Sitzung ist dann schon geschlossen. Was Kern, Theme und Plugins danach in `$_SESSION` schreiben, sehen sie innerhalb der
 * Anfrage wieder; gespeichert wird nichts. Die Sitzungsnummer bleibt die des Browsers, auch nach session_regenerate_id().
 */
final class MemorySessionHandler implements \SessionHandlerInterface, \SessionIdInterface, \SessionUpdateTimestampHandlerInterface
{
    private string $data = '';

    private function __construct(private readonly string $id)
    {
    }

    /**
     * Echte Sitzung schließen und mit `$values` im Speicher weiterarbeiten. false, wenn das nicht geht (Kopfzeilen schon gesendet).
     *
     * @param array<string, mixed> $values
     */
    public static function replaceSession(array $values): bool
    {
        $id = (string) session_id();
        if (headers_sent() || (session_status() === PHP_SESSION_ACTIVE && !session_write_close())) {
            return false;
        }
        // Kein zweites Sitzungs-Cookie: Die Antwort ändert die Anmeldung im Browser nicht.
        ini_set('session.use_cookies', '0');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_probability', '0');
        if (!session_set_save_handler(new self($id), false)) {
            return false;
        }
        $_SESSION = [];
        if (!session_start()) {
            return false;
        }
        $_SESSION = $values;

        return true;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        return $this->data;
    }

    public function write(string $id, string $data): bool
    {
        $this->data = $data;

        return true;
    }

    public function destroy(string $id): bool
    {
        $this->data = '';

        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return 0;
    }

    public function create_sid(): string
    {
        return $this->id !== '' ? $this->id : bin2hex(random_bytes(16));
    }

    public function validateId(string $id): bool
    {
        return true;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->write($id, $data);
    }
}
