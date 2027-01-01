<?php
declare(strict_types=1);

namespace CMS\Services\Landing;

use CMS\Contracts\DatabaseInterface;
use CMS\Database;
use CMS\Services\Media\Usage\SiteReferenceExtractor;

if (!defined('ABSPATH')) {
    exit;
}

final class LandingRepository
{
    private readonly DatabaseInterface $db;

    public function __construct(?DatabaseInterface $db = null)
    {
        $this->db = $db ?? Database::instance();
    }

    public function getSection(string $type): ?array
    {
        $row = $this->db->get_row(
            "SELECT * FROM {$this->db->getPrefix()}landing_sections WHERE type = ? LIMIT 1",
            [$type]
        );

        return $row instanceof \stdClass ? get_object_vars($row) : null;
    }

    /**
     * Gespeicherte Werte eines Abschnitts ohne jede Vorgabe (4.5.1). Fehlende und leere Angaben heißen: Es gilt der Standard.
     *
     * @return array<string, mixed>
     */
    public function getStoredData(string $type): array
    {
        $data = json_decode((string) ($this->getSection($type)['data'] ?? ''), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getSectionsByType(string $type, string $orderBy = 'sort_order ASC, id ASC'): array
    {
        $rows = $this->db->get_results(
            "SELECT * FROM {$this->db->getPrefix()}landing_sections WHERE type = ? ORDER BY {$orderBy}",
            [$type]
        );

        return array_map(
            static fn(object $row): array => get_object_vars($row),
            array_filter($rows, static fn(mixed $row): bool => $row instanceof \stdClass)
        );
    }

    public function upsertSection(string $type, array $payload, int $sortOrder = 0): bool
    {
        $json = json_encode($payload);
        if ($json === false) {
            return false;
        }

        $existing = $this->getSection($type);
        if ($existing !== null) {
            try {
                $this->db->execute(
                    "UPDATE {$this->db->getPrefix()}landing_sections SET data = ?, updated_at = NOW() WHERE id = ?",
                    [$json, (int)($existing['id'] ?? 0)]
                );
                $this->changed();

                return true;
            } catch (\Throwable) {
                return false;
            }
        }

        try {
            $this->db->execute(
                "INSERT INTO {$this->db->getPrefix()}landing_sections (type, data, sort_order, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())",
                [$type, $json, $sortOrder]
            );
            $this->changed();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function countSectionsByType(string $type): int
    {
        return (int)($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->db->getPrefix()}landing_sections WHERE type = ?",
            [$type]
        ) ?? 0);
    }

    public function hasSectionRecord(string $type): bool
    {
        return $this->countSectionsByType($type) > 0;
    }

    public function ensureSingleSectionRecord(string $type, array $payload, int $sortOrder): void
    {
        if ($this->hasSectionRecord($type)) {
            return;
        }

        $data = $payload;
        unset($data['id']);
        $this->upsertSection($type, $data, $sortOrder);
    }

    public function saveFeature(?int $id, array $payload, int $sortOrder): int
    {
        $json = json_encode($payload);
        if ($json === false) {
            return 0;
        }

        if ($id !== null && $id > 0) {
            if (!$this->hasFeature($id)) {
                return 0;
            }

            try {
                $this->db->execute(
                    "UPDATE {$this->db->getPrefix()}landing_sections SET data = ?, sort_order = ?, updated_at = NOW() WHERE id = ? AND type = 'feature'",
                    [$json, $sortOrder, $id]
                );
                $this->changed();

                return $id;
            } catch (\Throwable) {
                return 0;
            }
        }

        try {
            $this->db->execute(
                "INSERT INTO {$this->db->getPrefix()}landing_sections (type, data, sort_order, created_at, updated_at) VALUES ('feature', ?, ?, NOW(), NOW())",
                [$json, $sortOrder]
            );
            $this->changed();

            return $this->db->insert_id();
        } catch (\Throwable) {
            return 0;
        }
    }

    public function deleteFeature(int $id): bool
    {
        try {
            // 4.3.6 (CORE-06): Zeilenzahl der DELETE-Anweisung selbst; affected_rows() lieferte bis 4.3.5 nach execute() den Wert
            // des letzten insert()/update(), der Admin sah „konnte nicht gelöscht werden“, obwohl die Zeile weg war.
            $statement = $this->db->execute(
                "DELETE FROM {$this->db->getPrefix()}landing_sections WHERE id = ? AND type = 'feature'",
                [$id]
            );
            $this->changed();

            return $statement->rowCount() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 4.5.1: Mehrere Änderungen zusammen ausführen; ein Fehler macht alle rückgängig. {@see self::changed()} meldet der Aufrufer danach.
     */
    public function transaction(callable $work): mixed
    {
        if (!$this->db instanceof Database) {
            return $work();
        }
        $pdo = $this->db->getPdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $result = $work();
            if ($own) {
                $pdo->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Nächste freie Stelle hinter den vorhandenen Karten. */
    public function nextCardOrder(): int
    {
        return 1 + (int) $this->db->get_var("SELECT MAX(sort_order) FROM {$this->db->getPrefix()}landing_sections WHERE type = 'feature'");
    }

    /** Abschnitt schreiben, ohne die Änderung zu melden; Fehler gehen an den Aufrufer. */
    public function writeSection(string $type, array $data, int $sortOrder): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $id = (int) ($this->getSection($type)['id'] ?? 0);
        $table = $this->db->getPrefix() . 'landing_sections';
        $id > 0
            ? $this->db->execute("UPDATE {$table} SET data = ?, updated_at = NOW() WHERE id = ?", [$json, $id])
            : $this->db->execute("INSERT INTO {$table} (type, data, sort_order, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())", [$type, $json, $sortOrder]);
    }

    public function insertCard(array $data, int $sortOrder): void
    {
        $this->db->execute(
            "INSERT INTO {$this->db->getPrefix()}landing_sections (type, data, sort_order, created_at, updated_at) VALUES ('feature', ?, ?, NOW(), NOW())",
            [json_encode($data, JSON_THROW_ON_ERROR), $sortOrder]
        );
    }

    /** @param list<int> $ids */
    public function deleteCards(array $ids): void
    {
        foreach ($ids as $id) {
            $this->db->execute("DELETE FROM {$this->db->getPrefix()}landing_sections WHERE id = ? AND type = 'feature'", [$id]);
        }
    }

    /** Einstellung direkt aus der Datenbank; null = nicht vorhanden. `$lock` sperrt die Zeile bis zum Ende der Transaktion. */
    public function getOption(string $name, bool $lock = false): ?string
    {
        $value = $this->db->execute("SELECT option_value FROM {$this->db->getPrefix()}settings WHERE option_name = ? LIMIT 1" . ($lock ? ' FOR UPDATE' : ''), [$name])->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /** Einstellung ohne Autoload schreiben. */
    public function setOption(string $name, string $value): void
    {
        $this->db->execute(
            "INSERT INTO {$this->db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 0)
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 0",
            [$name, $value]
        );
    }

    public function deleteOption(string $name): void
    {
        $this->db->execute("DELETE FROM {$this->db->getPrefix()}settings WHERE option_name = ?", [$name]);
    }

    /** Medienverwendung und Folgeaktionen nach einer Änderung anstoßen. */
    public function changed(): void
    {
        SiteReferenceExtractor::refreshLater(SiteReferenceExtractor::LANDING);
        \CMS\Services\FeatureHooks\SaveHooks::fire('cms_landing_changed');
    }

    private function hasFeature(int $id): bool
    {
        return (int)($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->db->getPrefix()}landing_sections WHERE id = ? AND type = 'feature'",
            [$id]
        ) ?? 0) > 0;
    }
}
