<?php
declare(strict_types=1);

namespace CMS\Services\Landing;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Inhalte der Landingpage entfernen und einmal zurückholen (4.5.1).
 *
 * Zwei Wege entfernen etwas: das Datenbank-Update (nur unveränderte frühere Vorgaben, einmal je Website) und „Landingpage leeren“.
 * Beide legen das Entfernte in derselben Transaktion in der Einstellung {@see self::BACKUP_OPTION} ab. Es gibt eine Sicherung, die
 * jeweils letzte. Zurückholen füllt nur, was inzwischen leer geblieben ist, und verbraucht sie.
 */
final class LandingContentReset
{
    public const BACKUP_OPTION = 'landing_content_backup';
    /** Gesetzt nach dem ersten Lauf und bei Neuinstallationen: Zurückgeholte Vorgaben bleiben danach stehen. */
    public const DONE_OPTION = 'landing_legacy_removed';

    /**
     * Was „Landingpage leeren“ je Abschnitt entfernt. `colors` sind die Farben im Datensatz des Kopfs. Schalter und die Zuordnung von
     * Plugins bleiben.
     */
    private const CONTENT = [
        'header' => ['title', 'subtitle', 'badge_text', 'version', 'description', 'header_buttons', 'bg_image', 'logo', 'github_url', 'github_text', 'gitlab_url', 'gitlab_text'],
        'content' => ['content_type', 'content_text', 'posts_count'],
        'footer' => ['content', 'button_text', 'button_url', 'copyright'],
    ];
    private const DESIGN = [
        'header' => ['header_layout', 'logo_position'],
        'colors' => ['hero_gradient_start', 'hero_gradient_end', 'hero_border', 'hero_text', 'features_bg', 'feature_card_bg', 'feature_card_hover', 'primary_button'],
        'design' => ['card_border_radius', 'button_border_radius', 'card_icon_layout', 'card_border_color', 'card_border_width', 'card_shadow', 'feature_columns',
            'hero_padding', 'feature_padding', 'footer_bg', 'footer_text_color', 'content_section_bg'],
    ];
    private const SORT = ['header' => 0, 'colors' => 0, 'content' => 50, 'design' => 90, 'footer' => 99];

    public function __construct(private readonly LandingRepository $repository)
    {
    }

    /**
     * Unveränderte frühere Vorgaben entfernen. Läuft je Website einmal.
     *
     * @return int|null Zahl der entfernten Angaben und Karten; null = war schon gelaufen
     */
    public function removeLegacyDefaults(): ?int
    {
        $count = $this->repository->transaction(function (): ?int {
            if ($this->repository->getOption(self::DONE_OPTION) !== null) {
                return null;
            }
            $removed = ['sections' => [], 'cards' => []];
            foreach (array_keys(self::SORT) as $type) {
                $data = $this->read($type) ?? [];
                $fields = LandingLegacyDefaults::fields($type, $data);
                if ($fields !== []) {
                    $removed['sections'][$type] = array_intersect_key($data, array_flip($fields));
                }
            }
            $cards = $this->cards();
            $edited = array_keys(array_filter($cards, static fn (array $card): bool => $card['edited']));
            foreach (LandingLegacyDefaults::cards(array_column($cards, 'data', 'id'), $edited) as $id) {
                $removed['cards'][] = array_diff_key($cards[$id], ['edited' => true]);
            }
            $count = $this->remove($removed, 'update');
            $this->repository->setOption(self::DONE_OPTION, date('Y-m-d H:i:s'));

            return $count;
        });
        if ((int) $count > 0) {
            $this->repository->changed();
        }

        return $count;
    }

    /**
     * Alle Inhalte entfernen, auch eigene. Ohne Inhalte bleibt eine vorhandene Sicherung stehen.
     *
     * @param bool $design auch Farben und Aufbau entfernen
     * @return int Zahl der entfernten Angaben und Karten
     */
    public function clear(bool $design = false): int
    {
        $count = (int) $this->repository->transaction(fn (): int => $this->remove($this->collect($design), 'clear'));
        if ($count > 0) {
            $this->repository->changed();
        }

        return $count;
    }

    /**
     * Was „Landingpage leeren“ entfernen würde.
     *
     * @return array{header: int, cards: int, content: int, footer: int, design: int}
     */
    public function preview(): array
    {
        $all = $this->collect(true);
        $fields = static fn (string $type, array $names): int => count(array_intersect_key($all['sections'][$type] ?? [], array_flip($names)));

        return [
            'header' => $fields('header', self::CONTENT['header']),
            'cards' => count($all['cards']),
            'content' => $fields('content', self::CONTENT['content']),
            'footer' => $fields('footer', self::CONTENT['footer']),
            'design' => array_sum(array_map($fields, array_keys(self::DESIGN), self::DESIGN)),
        ];
    }

    /** @return array{created_at: string, reason: string, count: int}|null */
    public function backup(): ?array
    {
        $backup = $this->loadBackup();

        return $backup === null ? null : ['created_at' => $backup['created_at'], 'reason' => $backup['reason'], 'count' => self::count($backup)];
    }

    /**
     * Sicherung zurückholen und löschen. Felder, in denen inzwischen etwas anderes steht, bleiben, wie sie sind.
     *
     * @return array{restored: int, skipped: int}|null null = keine Sicherung
     */
    public function restore(): ?array
    {
        $result = $this->repository->transaction(function (): ?array {
            // Gesperrt lesen: Zweimal gleichzeitig abgeschickt, kämen die Karten sonst doppelt zurück.
            $backup = $this->loadBackup(true);
            if ($backup === null) {
                return null;
            }
            $restored = 0;
            $skipped = 0;
            foreach ($backup['sections'] as $type => $fields) {
                $data = $this->read($type);
                if ($data === null && $this->repository->hasSectionRecord($type === 'colors' ? 'header' : $type)) {
                    $skipped += count($fields);
                    continue;
                }
                $data ??= [];
                foreach ($fields as $field => $value) {
                    if (self::isEmpty($data[$field] ?? null)) {
                        $data[$field] = $value;
                        if (in_array($field, ['github_url', 'gitlab_url'], true)) {
                            // Sonst fehlte der frühere Link im Formular, wenn der Kopf inzwischen gespeichert wurde.
                            $data['links_moved'] = false;
                        }
                        $restored++;
                    } else {
                        $skipped++;
                    }
                }
                $this->write($type, $data);
            }
            foreach ($backup['cards'] as $card) {
                $this->repository->insertCard($card['data'], (int) $card['sort_order']);
                $restored++;
            }
            $this->repository->deleteOption(self::BACKUP_OPTION);

            return ['restored' => $restored, 'skipped' => $skipped];
        });
        if ($result !== null) {
            $this->repository->changed();
        }

        return $result;
    }

    public function discardBackup(): void
    {
        $this->repository->deleteOption(self::BACKUP_OPTION);
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /** @return array{sections: array<string, array<string, mixed>>, cards: list<array{id: int, data: array<string, mixed>, sort_order: int}>} */
    private function collect(bool $design): array
    {
        $found = ['sections' => [], 'cards' => array_map(static fn (array $card): array => array_diff_key($card, ['edited' => true]), array_values($this->cards()))];
        foreach (array_keys(self::SORT) as $type) {
            $names = [...self::CONTENT[$type] ?? [], ...$design ? self::DESIGN[$type] ?? [] : []];
            $data = array_filter(array_intersect_key($this->read($type) ?? [], array_flip($names)), static fn (mixed $value): bool => !self::isEmpty($value));
            if ($data !== []) {
                $found['sections'][$type] = $data;
            }
        }

        return $found;
    }

    /**
     * Sichern, dann entfernen. Läuft in der Transaktion des Aufrufers; ein Fehler macht beides rückgängig.
     *
     * @param array{sections: array<string, array<string, mixed>>, cards: list<array{id: int, data: array<string, mixed>, sort_order: int}>} $removed
     */
    private function remove(array $removed, string $reason): int
    {
        $count = self::count($removed);
        if ($count === 0) {
            return 0;
        }
        $backup = ['created_at' => date('Y-m-d H:i:s'), 'reason' => $reason] + $removed;
        $existing = $reason === 'update' ? $this->loadBackup() : null;
        if ($existing !== null) {
            // Eigene Inhalte aus „Leeren“ gehen den alten Vorgaben vor.
            foreach ($removed['sections'] as $type => $fields) {
                $existing['sections'][$type] = ($existing['sections'][$type] ?? []) + $fields;
            }
            $existing['cards'] = [...$existing['cards'], ...$removed['cards']];
            $backup = $existing;
        }
        $this->repository->setOption(self::BACKUP_OPTION, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        foreach ($removed['sections'] as $type => $fields) {
            $data = $this->read($type) ?? [];
            foreach (array_keys($fields) as $field) {
                // Leer statt gelöscht: Bei fehlender Marke gälte sonst das alte Feld `version`.
                $data[$field] = is_array($data[$field] ?? null) ? [] : '';
            }
            $this->write($type, $data);
        }
        $this->repository->deleteCards(array_column($removed['cards'], 'id'));

        return $count;
    }

    private static function isEmpty(mixed $value): bool
    {
        return in_array($value, [null, '', []], true);
    }

    /** @return array<string, mixed>|null null = Abschnitt fehlt oder ist nicht lesbar; dann bleibt er unangetastet */
    private function read(string $type): ?array
    {
        if ($type === 'colors') {
            $header = $this->read('header');

            return $header === null ? null : (array) ($header['colors'] ?? []);
        }
        $row = $this->repository->getSection($type);
        $data = $row !== null ? json_decode((string) ($row['data'] ?? ''), true) : null;

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $data */
    private function write(string $type, array $data): void
    {
        if ($type === 'colors') {
            $data = ['colors' => $data] + ($this->read('header') ?? []);
            $type = 'header';
        }
        $this->repository->writeSection($type, $data, self::SORT[$type]);
    }

    /**
     * @return array<int, array{id: int, data: array<string, mixed>, sort_order: int, edited: bool}> Nummer => Karte; unlesbare fehlen.
     *         `edited`: seit dem Anlegen gespeichert
     */
    private function cards(): array
    {
        $cards = [];
        foreach ($this->repository->getSectionsByType('feature', 'sort_order ASC, id ASC') as $row) {
            $data = json_decode((string) ($row['data'] ?? ''), true);
            if (is_array($data)) {
                $cards[(int) $row['id']] = ['id' => (int) $row['id'], 'data' => $data, 'sort_order' => (int) $row['sort_order'],
                    'edited' => ($row['updated_at'] ?? null) !== null && $row['updated_at'] !== ($row['created_at'] ?? null)];
            }
        }

        return $cards;
    }

    /** @return array{created_at: string, reason: string, sections: array<string, array<string, mixed>>, cards: list<array{data: array<string, mixed>, sort_order: int}>}|null */
    private function loadBackup(bool $lock = false): ?array
    {
        $backup = json_decode((string) $this->repository->getOption(self::BACKUP_OPTION, $lock), true);
        if (!is_array($backup)) {
            return null;
        }
        $backup = [
            'created_at' => (string) ($backup['created_at'] ?? ''),
            'reason' => (string) ($backup['reason'] ?? ''),
            'sections' => array_intersect_key(array_filter((array) ($backup['sections'] ?? []), is_array(...)), self::SORT),
            'cards' => array_values(array_filter((array) ($backup['cards'] ?? []), static fn (mixed $card): bool => is_array($card) && is_array($card['data'] ?? null))),
        ];

        return self::count($backup) > 0 ? $backup : null;
    }

    /** @param array{sections: array<string, array<string, mixed>>, cards: array<array-key, mixed>} $record */
    private static function count(array $record): int
    {
        return array_sum(array_map(count(...), $record['sections'])) + count($record['cards']);
    }
}
