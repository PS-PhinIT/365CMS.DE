<?php
/**
 * Vorschau als Gast oder als Person mit Zugang (4.6.1, K461-39), ohne zweites Konto.
 *
 * Gilt für die Live-Vorschau im Editor, die gespeicherte Vorschau und den Vorschau-Link. Die Auswahl zeigt nie mehr als die Ansicht der
 * Redaktion; das Recht an der Vorschau prüft der Aufrufer. Ohne Zugriffsregel gibt es keine Auswahl.
 *
 * - Redaktion: ganzer Text mit allen Blöcken, darüber ein Hinweis
 * - Gast: gesperrter Text samt Hinweis und Knöpfen wie auf der Website, als wäre der Inhalt veröffentlicht
 * - Person mit Zugang: erfüllt jede gültige Regel; Blöcke „nur für“ erscheinen, Blöcke „nicht für“ fehlen
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\LivePreviewService;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessPreview
{
    /** Parameter in der Adresse und Feld der Live-Vorschau */
    public const FIELD = 'access_view';

    public const EDITOR = 'editor';
    public const GUEST = 'guest';
    public const MEMBER = 'member';
    private const VIEWS = [self::EDITOR, self::GUEST, self::MEMBER];

    private function __construct()
    {
    }

    /** Gewählte Ansicht dieser Anfrage; ohne Zugriffsregel und bei unbekanntem Wert die der Redaktion. */
    public static function requested(): string
    {
        $view = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST[self::FIELD] ?? '' : $_GET[self::FIELD] ?? '';

        return in_array($view, self::VIEWS, true) && RuleFlags::hasAccessRules() ? $view : self::EDITOR;
    }

    /** @return array<string, string> Ansicht => Beschriftung in der Sprache der Verwaltung oder der Seite; leer ohne Zugriffsregel */
    public static function options(?string $locale = null): array
    {
        return RuleFlags::hasAccessRules()
            ? array_combine(self::VIEWS, array_map(static fn (string $view): string => AccessText::get('preview.' . $view, locale: $locale), self::VIEWS))
            : [];
    }

    /**
     * Text der Vorschau als HTML, davor der Hinweis mit der Auswahl.
     *
     * @param array<string, mixed> $row gespeicherter Inhalt oder Stand des Editors
     * @param \Closure(string): string $render bereitet den Text auf und prüft selbst nichts
     */
    public static function render(string $content, string $type, array $row, string $locale, \Closure $render): string
    {
        $view = self::requested();
        $row = self::effective($row, $type);
        $bar = self::bar($row, $type, $content, $locale, $view);
        if ($view === self::EDITOR) {
            return $bar . ContentAccess::asPreview($type, (int) ($row['id'] ?? 0), static fn (): string => $render($content));
        }
        if ($view === self::MEMBER) {
            return $bar . ContentAccess::asMember(static fn (): string => $render(ContentAccess::filterBlocks($content)));
        }

        return $bar . ContentAccess::asGuest(static function () use ($content, $row, $type, $locale, $render): string {
            $notice = AccessNotice::html(self::redacted($row, $type), $locale);

            return $notice !== '' ? $notice : $render(ContentAccess::filterBlocks($content));
        });
    }

    /**
     * Die übrigen Angaben des Inhalts, wie ein Gast sie bekommt: ohne Feldwerte und abgeleitete Texte. In den anderen Ansichten dieselbe Zeile.
     *
     * @template T of array<string, mixed>
     * @param T $row Zeile nach dem Einsetzen der Sprache
     * @return array<string, mixed>
     */
    public static function row(array $row, string $type): array
    {
        return self::requested() === self::GUEST ? ContentAccess::asGuest(static fn (): array => self::redacted(self::effective($row, $type), $type)) : $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function redacted(array $row, string $type): array
    {
        $shown = ContentAccess::redact(['status' => ContentStatus::PUBLISHED] + $row, $type);

        return ['status' => $row['status'] ?? ''] + $shown;
    }

    /**
     * In der Live-Vorschau zählen Regel und Zeitangabe der Karte „Zugriff“, auch ungespeichert.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function effective(array $row, string $type): array
    {
        $id = (int) ($row['id'] ?? 0);
        $live = LivePreviewService::isActive() && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $chosen = $live ? $_POST[AccessEditor::FIELD] ?? null : null;
        $schedule = $live && isset($_POST[AccessEditor::FIELD_AFTER], $_POST[AccessEditor::FIELD_FOR]) ? AccessSchedule::parse($_POST[AccessEditor::FIELD_AFTER], $_POST[AccessEditor::FIELD_FOR]) : null;
        $row = ($schedule?->columns() ?? []) + $row;
        $repository = AccessRuleRepository::getInstance();
        if (is_string($chosen) && ($chosen === '' || ctype_digit($chosen)) && !($type === ContentWorkflow::TYPE_PAGE && $repository->isExemptPage($id, (string) ($row['slug'] ?? '')))) {
            return ['access_rule_id' => $chosen === '' ? null : (int) $chosen] + $row;
        }

        // Ein neuer Inhalt hat noch keine Zeile zum Nachlesen; er erbt.
        return $id > 0 ? $row : $row + ['access_rule_id' => null];
    }

    /**
     * Gespeicherte Zeitangabe, wenn die Zeile sie nicht mitbringt.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function withSchedule(array $row, string $type): array
    {
        return array_key_exists(AccessSchedule::AFTER, $row) || (int) ($row['id'] ?? 0) <= 0 ? $row : (AccessChange::row($type, (int) $row['id']) ?? []) + $row;
    }

    /** @param array<string, mixed> $row */
    private static function bar(array $row, string $type, string $content, string $locale, string $view): string
    {
        $ruled = RuleFlags::hasAccessRules() && !ContentAccess::asGuest(static fn (): bool => ContentAccess::decide($row, $type)->isFull());
        $schedule = $ruled ? AccessSchedule::ofRow(self::withSchedule($row, $type)) : new AccessSchedule();
        $text = match (true) {
            $view !== self::EDITOR => 'preview.as_' . $view,
            $ruled => 'notice.preview',
            ContentAccess::blockRules($content) !== [] => 'notice.preview_blocks',
            default => '',
        };
        if ($text === '') {
            return '';
        }
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $links = [];
        // Die Live-Vorschau hat ihre Auswahl im Editor. `_self`, weil das iframe der Freigaben keine neuen Fenster öffnet.
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            [$path, $query] = array_pad(explode('?', (string) ($_SERVER['REQUEST_URI'] ?? ''), 2), 2, '');
            parse_str($query, $values);
            foreach (self::options($locale) as $name => $label) {
                $links[] = $name === $view
                    ? '<strong aria-current="true">' . $escape($label) . '</strong>'
                    : '<a target="_self" href="' . $escape('/' . ltrim($path, '/') . '?' . http_build_query([self::FIELD => $name] + $values)) . '">' . $escape($label) . '</a>';
            }
        }

        return '<p class="' . AccessNotice::CSS_CLASS . ' ' . AccessNotice::CSS_CLASS . '--preview" role="note">' . $escape(AccessText::get($text, locale: $locale))
            . ($schedule->isSet() ? ' ' . $escape(AccessText::get('preview.schedule', ['time' => $schedule->label($locale)], $locale)) : '')
            . ($links !== [] ? '<br>' . $escape(AccessText::get('preview.label', locale: $locale)) . ': ' . implode(' · ', $links) : '') . '</p>';
    }
}
