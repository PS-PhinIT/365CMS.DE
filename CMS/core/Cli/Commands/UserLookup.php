<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\Input;
use CMS\Cli\UsageException;
use CMS\Database;
use CMS\Ops\RunResult;

if (!defined('ABSPATH')) {
    exit;
}

/** Gemeinsames der Befehle `user:*` (4.3.0, W2.3): Konto über `--user=<id|name|mail>` finden. */
final class UserLookup
{
    public const OPTION = ['user' => ['value' => true, 'required' => true, 'description' => 'Konto: ID, Benutzername oder E-Mail-Adresse']];

    /**
     * @return object{id: int, username: string, email: string, status: string, role: string}|null
     * @throws UsageException
     */
    public static function fromInput(Input $input): ?object
    {
        $value = trim((string) $input->option('user', ''));
        if ($value === '') {
            throw new UsageException('missing_value', 'Die Option --user fehlt (ID, Benutzername oder E-Mail-Adresse).');
        }

        return self::find($value);
    }

    /** @return object{id: int, username: string, email: string, status: string, role: string}|null */
    public static function find(string $value): ?object
    {
        $db = Database::instance();
        [$column, $parameter] = match (true) {
            preg_match('/^[1-9][0-9]{0,18}\z/', $value) === 1 => ['id', (int) $value],
            str_contains($value, '@') => ['email', $value],
            default => ['username', $value],
        };
        $row = $db->get_row("SELECT id, username, email, status, role FROM {$db->getPrefix()}users WHERE {$column} = ? LIMIT 1", [$parameter]);
        if ($row === null) {
            return null;
        }
        $row->id = (int) $row->id;

        return $row;
    }

    /** @return array{id: int, username: string, role: string} */
    public static function describe(object $user): array
    {
        return ['id' => (int) $user->id, 'username' => (string) $user->username, 'role' => (string) $user->role];
    }

    /**
     * Audit-Metadaten der Befehle `user:*`: das betroffene Konto als ID (Benutzername und Adresse stehen nicht im
     * Audit; `--user` mit einer Adresse wird dort redigiert).
     *
     * @return array{target_user_id?: int}
     */
    public static function auditMetadata(RunResult $result): array
    {
        $id = $result->data['id'] ?? null;

        return is_int($id) && $id > 0 ? ['target_user_id' => $id] : [];
    }
}
