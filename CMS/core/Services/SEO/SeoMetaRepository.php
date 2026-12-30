<?php
declare(strict_types=1);

namespace CMS\Services\SEO;

use CMS\Contracts\DatabaseInterface;

if (!defined('ABSPATH')) {
    exit;
}

final class SeoMetaRepository
{
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly string $prefix
    ) {
        if ($this->db instanceof \CMS\Database) {
            $this->db->runSchemaOnce('seo_meta', __FILE__, function (): void {
                $this->ensureSeoMetaTable();
            });
        } else {
            $this->ensureSeoMetaTable();
        }
    }

    /** Adressfelder mit fester Spaltenbreite */
    private const URL_FIELDS = ['canonical_url' => 'Die Canonical-URL', 'og_image' => 'Die Adresse des Social-Media-Bilds (OG)', 'twitter_image' => 'Die Adresse des Bilds für Twitter/X'];
    public const MAX_URL_LENGTH = 500;

    /** @var array<string, array<string, mixed>> Pro Request gemerkte Metadaten (Head-Tags und Dokumenttitel lesen dieselbe Zeile). */
    private array $contentMetaCache = [];

    public function getContentMeta(string $contentType, int $contentId): array
    {
        if ($contentId <= 0) {
            return $this->getDefaultMeta();
        }

        return $this->contentMetaCache[$contentType . ':' . $contentId] ??= $this->loadContentMeta($contentType, $contentId);
    }

    private function loadContentMeta(string $contentType, int $contentId): array
    {

        $row = $this->db->get_row(
            "SELECT * FROM {$this->prefix}seo_meta WHERE content_type = ? AND content_id = ? LIMIT 1",
            [$contentType, $contentId]
        );

        if (!$row) {
            return $this->getDefaultMeta();
        }

        return [
            'canonical_url' => (string) ($row->canonical_url ?? ''),
            'robots_index' => (int) ($row->robots_index ?? 1) === 1,
            'robots_follow' => (int) ($row->robots_follow ?? 1) === 1,
            'og_title' => (string) ($row->og_title ?? ''),
            'og_description' => (string) ($row->og_description ?? ''),
            'og_image' => (string) ($row->og_image ?? ''),
            'og_type' => (string) ($row->og_type ?? ''),
            'twitter_card' => (string) ($row->twitter_card ?? ''),
            'twitter_title' => (string) ($row->twitter_title ?? ''),
            'twitter_description' => (string) ($row->twitter_description ?? ''),
            'twitter_image' => (string) ($row->twitter_image ?? ''),
            'focus_keyphrase' => (string) ($row->focus_keyphrase ?? ''),
            'keywords' => (string) ($row->keywords ?? ''),
            'schema_type' => (string) ($row->schema_type ?? ''),
            'sitemap_priority' => $row->sitemap_priority !== null ? (string) $row->sitemap_priority : '',
            'sitemap_changefreq' => (string) ($row->sitemap_changefreq ?? ''),
            'hreflang_group' => (string) ($row->hreflang_group ?? ''),
        ];
    }

    /**
     * Fehlermeldung zu Adressen, die nicht in ihre Spalte passen, sonst null (4.4.6). Kürzen wäre keine Lösung: Das ergäbe eine
     * andere Adresse.
     *
     * @param array<string, mixed> $data
     */
    public static function lengthError(array $data): ?string
    {
        foreach (self::URL_FIELDS as $field => $label) {
            $value = is_scalar($data[$field] ?? null) ? trim((string) $data[$field]) : '';
            if (mb_strlen($value) > self::MAX_URL_LENGTH) {
                return sprintf('%s ist zu lang (%d von höchstens %d Zeichen).', $label, mb_strlen($value), self::MAX_URL_LENGTH);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @throws \InvalidArgumentException zu lange Adresse
     * @throws \RuntimeException wenn die Datenbank das Schreiben ablehnt: Ohne Angaben gilt eine Seite wieder als „index“
     */
    public function saveContentMeta(string $contentType, int $contentId, array $data): void
    {
        unset($this->contentMetaCache[$contentType . ':' . $contentId]);
        if ($contentId <= 0) {
            return;
        }

        $tooLong = self::lengthError($data);
        if ($tooLong !== null) {
            throw new \InvalidArgumentException($tooLong);
        }

        $payload = ['content_type' => $contentType, 'content_id' => $contentId] + $this->cleanValues($contentType, $data);

        $existing = $this->db->get_row(
            "SELECT id, og_image, twitter_image FROM {$this->prefix}seo_meta WHERE content_type = ? AND content_id = ? LIMIT 1",
            [$contentType, $contentId]
        );

        $this->write($payload, (int) ($existing->id ?? 0));

        if ((string) ($existing->og_image ?? '') !== $payload['og_image'] || (string) ($existing->twitter_image ?? '') !== $payload['twitter_image']) {
            $this->refreshMediaUsage($contentType, $contentId);
        }
    }

    /**
     * Werte, wie sie gespeichert würden, ohne zu schreiben (4.5.0): Eine Arbeitsfassung enthält nur geprüfte Angaben.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed> Spalte => Wert
     */
    public function cleanValues(string $contentType, array $data): array
    {
        return [
            'canonical_url' => $this->sanitizeOptionalUrl((string) ($data['canonical_url'] ?? '')),
            'robots_index' => array_key_exists('robots_index', $data) ? (!empty($data['robots_index']) ? 1 : 0) : 1,
            'robots_follow' => array_key_exists('robots_follow', $data) ? (!empty($data['robots_follow']) ? 1 : 0) : 1,
            'og_title' => $this->sanitizeText((string) ($data['og_title'] ?? ''), 255),
            'og_description' => $this->sanitizeLongText((string) ($data['og_description'] ?? '')),
            'og_image' => $this->sanitizeOptionalUrl((string) ($data['og_image'] ?? '')),
            'og_type' => $this->sanitizeText((string) ($data['og_type'] ?? 'article'), 50),
            'twitter_card' => $this->sanitizeText((string) ($data['twitter_card'] ?? 'summary_large_image'), 50),
            'twitter_title' => $this->sanitizeText((string) ($data['twitter_title'] ?? ''), 255),
            'twitter_description' => $this->sanitizeLongText((string) ($data['twitter_description'] ?? '')),
            'twitter_image' => $this->sanitizeOptionalUrl((string) ($data['twitter_image'] ?? '')),
            'focus_keyphrase' => $this->sanitizeText((string) ($data['focus_keyphrase'] ?? ''), 255),
            'keywords' => $this->sanitizeKeywords((string) ($data['keywords'] ?? $data['seo_tags'] ?? $data['meta_keywords'] ?? '')),
            'schema_type' => SeoSchemaRenderer::selectableTypeFor((string) ($data['schema_type'] ?? ''), $contentType),
            // DECIMAL-Spalte: leer muss NULL sein – '' lässt den INSERT/UPDATE im SQL-Strict-Mode scheitern.
            'sitemap_priority' => $this->sanitizePriority((string) ($data['sitemap_priority'] ?? '')) ?: null,
            'sitemap_changefreq' => $this->sanitizeChangefreq((string) ($data['sitemap_changefreq'] ?? '')),
            'hreflang_group' => $this->sanitizeText((string) ($data['hreflang_group'] ?? ''), 120),
        ];
    }

    /** Angaben beim nächsten Lesen neu laden: Ein anderer Prozess kann sie inzwischen geändert haben (4.5.0). */
    public function forgetContentMeta(string $contentType, int $contentId): void
    {
        unset($this->contentMetaCache[$contentType . ':' . $contentId]);
    }

    /**
     * execute() statt insert()/update(): Die geben bei einem Fehler nur false zurück, und ein Deadlock bliebe für die umgebende
     * Transaktion unsichtbar.
     *
     * @param array<string, mixed> $payload
     */
    private function write(array $payload, int $id): void
    {
        $columns = array_keys($payload);
        $this->db->execute(
            $id > 0
                ? "UPDATE {$this->prefix}seo_meta SET " . implode(' = ?, ', $columns) . ' = ? WHERE id = ?'
                : "INSERT INTO {$this->prefix}seo_meta (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')',
            $id > 0 ? [...array_values($payload), $id] : array_values($payload)
        );
    }

    /** SEO-Übersicht und CSV-Import speichern ohne den Speicher-Hook des Inhalts; der Verwendungsindex braucht die Bilder trotzdem. */
    private function refreshMediaUsage(string $contentType, int $contentId): void
    {
        if (!in_array($contentType, ['post', 'page'], true) || !$this->db instanceof \CMS\Database) {
            return;
        }
        $inTransaction = $this->db->getPdo()->inTransaction();
        try {
            \CMS\Services\Media\MediaUsageIndex::getInstance()->reindexContent($contentType, $contentId);
        } catch (\Throwable $e) {
            // Ein Deadlock hat die umgebende Transaktion schon verworfen; weiterzuschreiben speicherte nur noch die Hälfte.
            if ($inTransaction && \CMS\Services\Community\Support\Transaction::isRetryable($e)) {
                throw $e;
            }
            \CMS\Logger::instance()->withChannel('media')->warning('Verwendungsindex der Medien konnte nicht aktualisiert werden.', ['exception' => $e->getMessage()]);
        }
    }

    private function ensureSeoMetaTable(): void
    {
        $this->db->execute(
            "CREATE TABLE IF NOT EXISTS {$this->prefix}seo_meta (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                content_type VARCHAR(20) NOT NULL,
                content_id BIGINT UNSIGNED NOT NULL,
                canonical_url VARCHAR(500) DEFAULT NULL,
                robots_index TINYINT(1) NOT NULL DEFAULT 1,
                robots_follow TINYINT(1) NOT NULL DEFAULT 1,
                og_title VARCHAR(255) DEFAULT NULL,
                og_description TEXT DEFAULT NULL,
                og_image VARCHAR(500) DEFAULT NULL,
                og_type VARCHAR(50) DEFAULT NULL,
                twitter_card VARCHAR(50) DEFAULT NULL,
                twitter_title VARCHAR(255) DEFAULT NULL,
                twitter_description TEXT DEFAULT NULL,
                twitter_image VARCHAR(500) DEFAULT NULL,
                focus_keyphrase VARCHAR(255) DEFAULT NULL,
                keywords VARCHAR(500) DEFAULT NULL,
                schema_type VARCHAR(100) DEFAULT NULL,
                sitemap_priority DECIMAL(2,1) DEFAULT NULL,
                sitemap_changefreq VARCHAR(20) DEFAULT NULL,
                hreflang_group VARCHAR(120) DEFAULT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uk_content (content_type, content_id),
                INDEX idx_content_type (content_type),
                INDEX idx_focus_keyphrase (focus_keyphrase)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->ensureSeoMetaColumns();
    }

    private function ensureSeoMetaColumns(): void
    {
        $columns = [
            'keywords' => "ALTER TABLE {$this->prefix}seo_meta ADD COLUMN keywords VARCHAR(500) DEFAULT NULL AFTER focus_keyphrase",
        ];

        foreach ($columns as $column => $sql) {
            // $column stammt aus der festen Liste oben (nur [a-z_]); DatabaseInterface kennt kein getPdo().
            $stmt = $this->db->execute("SHOW COLUMNS FROM {$this->prefix}seo_meta LIKE '{$column}'");
            $exists = $stmt->fetch(\PDO::FETCH_ASSOC) !== false;
            $stmt->closeCursor();

            if (!$exists) {
                $this->db->execute($sql);
            }
        }
    }

    private function getDefaultMeta(): array
    {
        return [
            'canonical_url' => '',
            'robots_index' => true,
            'robots_follow' => true,
            'og_title' => '',
            'og_description' => '',
            'og_image' => '',
            'og_type' => 'article',
            'twitter_card' => 'summary_large_image',
            'twitter_title' => '',
            'twitter_description' => '',
            'twitter_image' => '',
            'focus_keyphrase' => '',
            'keywords' => '',
            // Leer: der Standard hängt vom Inhaltstyp ab (SeoSchemaRenderer::defaultTypeFor()).
            'schema_type' => '',
            'sitemap_priority' => '',
            'sitemap_changefreq' => '',
            'hreflang_group' => '',
        ];
    }

    private function sanitizeOptionalUrl(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (str_starts_with($value, '/')) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_URL) ? $value : '';
    }

    private function sanitizeText(string $value, int $maxLength): string
    {
        $value = trim(\CMS\PlainText::stripTags($value));
        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
    }

    private function sanitizeLongText(string $value): string
    {
        return trim(\CMS\PlainText::stripTags($value));
    }

    private function sanitizeKeywords(string $value): string
    {
        $rawTags = preg_split('/[,;\n]+/u', $value) ?: [];
        $keywords = [];

        foreach ($rawTags as $tag) {
            $keyword = trim(preg_replace('/\s+/u', ' ', \CMS\PlainText::stripTags((string) $tag)) ?? '');
            if ($keyword === '') {
                continue;
            }

            $keyword = function_exists('mb_substr') ? mb_substr($keyword, 0, 60) : substr($keyword, 0, 60);
            $lookupKey = function_exists('mb_strtolower') ? mb_strtolower($keyword) : strtolower($keyword);
            if (isset($keywords[$lookupKey])) {
                continue;
            }

            $keywords[$lookupKey] = $keyword;
            if (count($keywords) >= 20) {
                break;
            }
        }

        $serialized = implode(', ', array_values($keywords));

        return function_exists('mb_substr') ? mb_substr($serialized, 0, 500) : substr($serialized, 0, 500);
    }

    private function sanitizePriority(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $float = (float) $value;
        if ($float < 0.0 || $float > 1.0) {
            return '';
        }

        return number_format($float, 1, '.', '');
    }

    private function sanitizeChangefreq(string $value): string
    {
        $allowed = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];
        return in_array($value, $allowed, true) ? $value : '';
    }
}
