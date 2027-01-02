<?php
/** Gemeinsamer Anfang der Teile in der Installation. */

declare(strict_types=1);

use CMS\Database;

require_once __DIR__ . '/../content-access/helfer.php';

$db = Database::instance();
$results = [];
$soll = static function (mixed $expected, mixed $actual, string $label) use (&$results): void {
    $results[] = [$expected, $actual, $label];
};
$konto = static function (string $name, array $werte = [], bool $bestaetigt = true): int {
    $id = Zugriff::einfuegen('users', $werte + ['username' => $name, 'email' => $name . '@example.test', 'password' => 'x', 'display_name' => $name, 'role' => 'member', 'status' => 'active', 'created_at' => '2026-01-01 10:00:00']);
    if ($bestaetigt) {
        Zugriff::einfuegen('user_meta', ['user_id' => $id, 'meta_key' => 'email_verified_at', 'meta_value' => '2026-01-01 10:00:00']);
    }

    return $id;
};
