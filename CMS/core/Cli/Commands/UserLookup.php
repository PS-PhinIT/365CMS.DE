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

/**
 * Gemeinsames der Befehle `user:*` (4.3.0, W2.3): Konto über `--user=<id|name|mail>` finden. Eine reine Zahl sucht seit
 * 4.3.2 ID und Benutzernamen; trifft sie zwei Konten, Exit 2 (`ambiguous_user`).
 */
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

    /**
     * @return object{id: int, username: string, email: string, status: string, role: string}|null
     * @throws UsageException `ambiguous_user`, wenn eine reine Zahl als ID und als Benutzername zwei Konten trifft
     */
    public static function find(string $value): ?object
    {
        $db = Database::instance();
        $select = "SELECT id, username, email, status, role FROM {$db->getPrefix()}users";
        if (preg_match('/^[1-9][0-9]{0,18}\z/', $value) === 1) {
            // Audit 4.3 CLI-03: Benutzernamen dürfen nur aus Ziffern bestehen; eine Zahl sucht deshalb ID und Namen. Treffen
            // beide verschiedene Konten, bricht der Befehl ab, statt still das Konto mit dieser ID zu ändern.
            $rows = $db->get_results($select . ' WHERE id = ? OR username = ? LIMIT 2', [(int) $value, $value]);
            if (count($rows) > 1) {
                $other = (int) $rows[0]->id === (int) $value ? (int) $rows[1]->id : (int) $rows[0]->id;
                throw new UsageException('ambiguous_user', '--user=' . $value . ' passt auf zwei Konten: ID ' . $value . ' und Benutzername des Kontos mit ID ' . $other . '. Das Konto eindeutig angeben, z. B. mit der E-Mail-Adresse.');
            }
            $row = $rows[0] ?? null;
        } else {
            $column = str_contains($value, '@') ? 'email' : 'username';
            $row = $db->get_row($select . " WHERE {$column} = ? LIMIT 1", [$value]);
        }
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
