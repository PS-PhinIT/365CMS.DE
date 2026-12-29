<?php
/**
 * Übersetzen mit einem Übersetzungsdienst (4.4.0, V44-11.4/.5, D44-16): DeepL, Google Translate oder ein Anbieter aus einem Plugin.
 *
 * Getrennt von den KI-Diensten. Ab Werk aus: Ohne ausdrückliche Zustimmung verlässt kein Text die Website. Das Monatslimit zählt die
 * gesendeten Zeichen und gilt für die ganze Website. Der Dienst speichert nichts; seine Ergebnisse sind Entwürfe oder Vorschläge.
 */
declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Database;
use CMS\Hooks;
use CMS\Json;
use CMS\Logger;
use CMS\Services\Content\Translation\Provider\DeepLProvider;
use CMS\Services\Content\Translation\Provider\GoogleTranslateProvider;
use CMS\Services\Content\Translation\Provider\TranslationProviderException;
use CMS\Services\Content\Translation\Provider\TranslationProviderInterface;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJsService;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

final class MachineTranslationService
{
    public const string GROUP = 'translation.service';
    public const string METHOD = 'machine';
    public const int DEFAULT_LIMIT = 100_000;
    public const int MAX_LIMIT = 100_000_000;
    private const int BATCH_TEXTS = 40;
    private const int BATCH_CHARACTERS = 20_000;
    private const string SCOPE = 'translation_monthly';

    private static ?self $instance = null;

    private readonly SettingsService $settings;
    private readonly Database $db;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->settings = SettingsService::getInstance();
        $this->db = Database::instance();
    }

    // ── Einstellungen ───────────────────────────────────────────────────────

    /** @return array<string, TranslationProviderInterface> Kennung => Anbieter */
    public static function providers(): array
    {
        $providers = [];
        $all = Hooks::applyFilters('cms_translation_providers', [new DeepLProvider(), new GoogleTranslateProvider()]);
        foreach (is_array($all) ? $all : [] as $provider) {
            if ($provider instanceof TranslationProviderInterface && preg_match('/^[a-z0-9-]{1,40}$/', $provider->slug()) === 1) {
                $providers[$provider->slug()] = $provider;
            }
        }

        return $providers;
    }

    /** @return array{provider: string, label: string, enabled: bool, has_key: array<string, bool>, limit: int, used: int, ready: bool} */
    public function status(): array
    {
        $providers = self::providers();
        $slug = $this->settings->getString(self::GROUP, 'provider');
        $slug = isset($providers[$slug]) ? $slug : '';
        $hasKey = [];
        foreach (array_keys($providers) as $key) {
            $hasKey[$key] = $this->key((string) $key) !== '';
        }
        $enabled = $this->settings->getBool(self::GROUP, 'allow_external');

        return [
            'provider' => $slug,
            'label' => $slug !== '' ? $providers[$slug]->label() : '',
            'enabled' => $enabled,
            'has_key' => $hasKey,
            'limit' => $this->limit(),
            'used' => $slug !== '' ? $this->used($slug) : 0,
            'ready' => $enabled && $slug !== '' && $hasKey[$slug],
        ];
    }

    /**
     * @param array<string, mixed> $input provider, keys (Kennung => Schlüssel, leer = unverändert), clear (Liste), allow_external, limit
     * @return array{success: bool, error?: string, message?: string}
     */
    public function saveSettings(array $input): array
    {
        $providers = self::providers();
        $provider = is_string($input['provider'] ?? null) ? $input['provider'] : '';
        if ($provider !== '' && !isset($providers[$provider])) {
            return ['success' => false, 'error' => 'Diesen Übersetzungsdienst gibt es nicht.'];
        }
        $limit = filter_var($input['limit'] ?? null, FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > self::MAX_LIMIT) {
            return ['success' => false, 'error' => sprintf('Das Monatslimit muss zwischen 1 und %s Zeichen liegen.', number_format(self::MAX_LIMIT, 0, ',', '.'))];
        }
        $clear = is_array($input['clear'] ?? null) ? $input['clear'] : [];
        $keys = [];
        foreach (array_keys($providers) as $slug) {
            $key = is_array($input['keys'] ?? null) && is_string($input['keys'][$slug] ?? null) ? trim($input['keys'][$slug]) : '';
            if ($key !== '' && preg_match('/^[\x21-\x7E]{8,300}$/', $key) !== 1) {
                return ['success' => false, 'error' => sprintf('Der API-Schlüssel für %s enthält ungültige Zeichen.', $providers[$slug]->label())];
            }
            if ($key !== '' || in_array($slug, $clear, true)) {
                $keys['key_' . $slug] = $key;
            }
        }
        $saved = $this->settings->setMany(self::GROUP, ['provider' => $provider, 'allow_external' => !empty($input['allow_external']) ? '1' : '0', 'monthly_limit' => (string) $limit])
            && ($keys === [] || $this->settings->setMany(self::GROUP, $keys, array_keys($keys)));
        if (!$saved) {
            return ['success' => false, 'error' => 'Speichern fehlgeschlagen. Bitte erneut versuchen.'];
        }
        $status = $this->status();
        $missing = $status['enabled'] && !$status['ready'] ? ' Zum Übersetzen fehlt noch ' . ($status['provider'] === '' ? 'die Auswahl des Dienstes.' : 'der API-Schlüssel.') : '';

        return ['success' => true, 'message' => 'Übersetzungsdienst gespeichert.' . $missing];
    }

    private function key(string $provider): string
    {
        return $this->settings->getString(self::GROUP, 'key_' . $provider);
    }

    private function limit(): int
    {
        return max(1, min(self::MAX_LIMIT, $this->settings->getInt(self::GROUP, 'monthly_limit', self::DEFAULT_LIMIT)));
    }

    // ── Übersetzen ──────────────────────────────────────────────────────────

    /**
     * Titel, Kurztext und Inhalt eines Beitrags, einer Seite oder eines Eintrags.
     *
     * @param array<string, mixed> $source title, excerpt, content (Editor.js-JSON oder HTML)
     * @return array{title: string, excerpt: string, content: string}
     * @throws TranslationProviderException
     */
    public function translateContent(array $source, string $target): array
    {
        $content = trim((string) ($source['content'] ?? ''));
        $document = $content !== '' ? Json::decodeArray($content, []) : [];
        if ($content !== '' && !is_array($document['blocks'] ?? null)) {
            $document = EditorJsContentNormalizer::normalize($content);
        }
        $texts = ['title' => [(string) ($source['title'] ?? ''), false], 'excerpt' => [(string) ($source['excerpt'] ?? ''), false]];
        EditorJsTextMap::map($document, static function (string $text, bool $html) use (&$texts): string {
            $texts[] = [$text, $html];

            return $text;
        });
        // Zusätzliche Angaben (Downloads, Wissensdatenbank), nur soweit sie im Deutschen ausgefüllt sind.
        $sourceMeta = array_filter(is_array($source['source_meta'] ?? null) ? $source['source_meta'] : [], static fn (mixed $value): bool => is_string($value) && trim($value) !== '');
        foreach ($sourceMeta as $field => $value) {
            $texts['meta.' . $field] = [$value, false];
        }
        $translated = $this->translate($texts, $target);
        $next = 0;
        $document = EditorJsTextMap::map($document, static function (string $text) use (&$next, $translated): string {
            return $translated[$next++] ?? $text;
        });

        $json = !empty($document['blocks']) ? (string) json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
        if ($json !== '') {
            $json = TranslationEditorService::withoutBlockIds(isset($document['sections']) ? FeatureTranslation::clean($json) : EditorJsService::getInstance()->sanitize($json));
        }
        $meta = [];
        foreach (array_keys($sourceMeta) as $field) {
            $meta[$field] = $translated['meta.' . $field];
        }

        return [
            'title' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $translated['title'])), 0, 255),
            'excerpt' => $translated['excerpt'],
            'content' => $json,
        ] + ($meta !== [] ? ['meta' => $meta] : []);
    }

    /**
     * @param array<array-key, array{0: string, 1: bool}> $texts Schlüssel => [Text, enthält HTML]
     * @return array<array-key, string> dieselben Schlüssel; Texte ohne Wörter bleiben, wie sie sind
     * @throws TranslationProviderException
     */
    public function translate(array $texts, string $target): array
    {
        $status = $this->status();
        if (!$status['ready']) {
            throw new TranslationProviderException('Der Übersetzungsdienst ist nicht eingerichtet.');
        }
        if ($target === LocaleRegistry::SOURCE || !in_array($target, ['en', ...LocaleRegistry::additional()], true)) {
            throw new TranslationProviderException('Diese Sprache ist nicht eingeschaltet.');
        }
        $provider = self::providers()[$status['provider']];

        // Gleiche Texte gehen nur einmal an den Anbieter.
        $pending = [];
        $codes = [];
        foreach ($texts as [$text, $html]) {
            if (preg_match('/\p{L}{2}/u', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === 1) {
                $id = ($html ? 'h' : 't') . $text;
                $pending[$id] ??= self::protect($html ? $text : nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), false), $codes[$id]);
            }
        }
        $result = [];
        foreach (self::batches($pending) as $batch) {
            $characters = array_sum(array_map(mb_strlen(...), $batch));
            $this->reserve($provider->slug(), $characters);
            try {
                $answer = $provider->translate(array_values($batch), LocaleRegistry::SOURCE, $target, $this->key($provider->slug()));
                if (count($answer) !== count($batch)) {
                    throw new TranslationProviderException($provider->label() . ' hat unvollständig geantwortet.', true);
                }
            } catch (\Throwable $e) {
                $error = $e instanceof TranslationProviderException ? $e : new TranslationProviderException($provider->label() . ' konnte nicht übersetzen.', true);
                if (!$error->billed) {
                    $this->release($provider->slug(), $characters);
                }
                Logger::instance()->withChannel('translations')->warning('Übersetzungsdienst: Anfrage fehlgeschlagen.', ['provider' => $provider->slug(), 'locale' => $target, 'characters' => $characters, 'message' => $e->getMessage()]);

                throw $error;
            }
            foreach (array_keys($batch) as $position => $id) {
                $result[$id] = self::restore($answer[$position], $codes[$id]);
            }
        }

        $translated = [];
        foreach ($texts as $key => [$text, $html]) {
            $value = $result[($html ? 'h' : 't') . $text] ?? null;
            $translated[$key] = match (true) {
                $value === null, trim($value) === '' => $text,
                $html => $value,
                default => self::plain($value),
            };
        }

        return $translated;
    }

    /**
     * @param array<string, string> $texts
     * @return list<array<string, string>>
     */
    private static function batches(array $texts): array
    {
        $batches = [];
        $batch = [];
        $size = 0;
        foreach ($texts as $id => $text) {
            $length = mb_strlen($text);
            if ($batch !== [] && (count($batch) >= self::BATCH_TEXTS || $size + $length > self::BATCH_CHARACTERS)) {
                $batches[] = $batch;
                $batch = [];
                $size = 0;
            }
            $batch[$id] = $text;
            $size += $length;
        }

        return $batch !== [] ? [...$batches, $batch] : $batches;
    }

    /** Programmcode im Text: für den Anbieter gesperrt und nach der Antwort durch das Original ersetzt. */
    private static function protect(string $html, ?array &$codes): string
    {
        $codes = [];

        return (string) preg_replace_callback('#<(code|kbd|pre)\b[^>]*>.*?</\1>#is', static function (array $match) use (&$codes): string {
            $codes[] = $match[0];

            return sprintf('<span translate="no" class="notranslate" data-cms-code="%d">%s</span>', count($codes) - 1, htmlspecialchars(html_entity_decode(strip_tags($match[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }, $html);
    }

    /** @param list<string>|null $codes */
    private static function restore(string $html, ?array $codes): string
    {
        return ($codes ?? []) === [] ? $html : (string) preg_replace_callback(
            '#<span\b[^>]*\bdata-cms-code="(\d+)"[^>]*>.*?</span>#is',
            static fn (array $match): string => $codes[(int) $match[1]] ?? $match[0],
            $html
        );
    }

    private static function plain(string $html): string
    {
        $html = (string) preg_replace('#\s*<br\s*/?>\s*#i', "\n", $html);

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    // ── Monatslimit ─────────────────────────────────────────────────────────

    public function used(string $provider): int
    {
        return (int) $this->db->get_var(
            "SELECT character_count FROM {$this->db->getPrefix()}ai_quota_usage WHERE scope_name = ? AND period_key = ? AND user_id = 0 AND provider_id = ?",
            [self::SCOPE, gmdate('Y-m'), $provider]
        );
    }

    /** Vor der Anfrage buchen: Gleichzeitige Übersetzungen können das Limit so nicht gemeinsam überschreiten. */
    private function reserve(string $provider, int $characters): void
    {
        $table = $this->db->getPrefix() . 'ai_quota_usage';
        $this->db->execute(
            "INSERT INTO {$table} (scope_name, period_key, user_id, provider_id, request_count, character_count, updated_at) VALUES (?, ?, 0, ?, 0, 0, NOW()) ON DUPLICATE KEY UPDATE id = id",
            [self::SCOPE, gmdate('Y-m'), $provider]
        );
        $limit = $this->limit();
        $booked = $this->db->execute(
            "UPDATE {$table} SET request_count = request_count + 1, character_count = character_count + ?, updated_at = NOW()
             WHERE scope_name = ? AND period_key = ? AND user_id = 0 AND provider_id = ? AND character_count + ? <= ?",
            [$characters, self::SCOPE, gmdate('Y-m'), $provider, $characters, $limit]
        )->rowCount();
        if ($booked !== 1) {
            throw new TranslationProviderException(sprintf(
                'Das Monatslimit von %s Zeichen reicht für diesen Text nicht mehr: %s sind verbraucht, %s kämen dazu.',
                ...array_map(static fn (int $value): string => number_format($value, 0, ',', '.'), [$limit, $this->used($provider), $characters])
            ));
        }
    }

    private function release(string $provider, int $characters): void
    {
        $this->db->execute(
            "UPDATE {$this->db->getPrefix()}ai_quota_usage SET character_count = GREATEST(CAST(character_count AS SIGNED) - ?, 0), updated_at = NOW()
             WHERE scope_name = ? AND period_key = ? AND user_id = 0 AND provider_id = ?",
            [$characters, self::SCOPE, gmdate('Y-m'), $provider]
        );
    }
}
