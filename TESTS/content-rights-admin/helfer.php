<?php
/** Hilfen der Gruppe: Formulare wie ein Browser ohne Skript ausfüllen und absenden, Regeln über die Oberfläche anlegen. */

declare(strict_types=1);

require_once dirname(__DIR__) . '/content-editors/helfer.php';

final class Rollenpflege
{
    public function __construct(public readonly Redaktion $r)
    {
    }

    public static function dokument(string $html): Dom\HTMLDocument
    {
        return Dom\HTMLDocument::createFromString($html !== '' ? $html : '<p></p>', LIBXML_NOERROR, 'UTF-8');
    }

    /** Was der Browser ohne Skript absendet: erfolgreiche Felder eines Formulars, ohne Knöpfe. @return list<array{string, string}> */
    public static function felder(string $html, string $id): array
    {
        $paare = [];
        foreach (self::dokument($html)->querySelectorAll('#' . $id . ' input, #' . $id . ' select, #' . $id . ' textarea') as $feld) {
            $name = (string) $feld->getAttribute('name');
            $art = strtolower((string) $feld->getAttribute('type'));
            if ($name === '' || $feld->hasAttribute('disabled') || $feld->closest('fieldset[disabled]') !== null || in_array($art, ['submit', 'button', 'file'], true)) {
                continue;
            }
            if (strtolower($feld->tagName) === 'select') {
                $gewaehlt = iterator_to_array($feld->querySelectorAll('option[selected]'));
                if ($gewaehlt === [] && !$feld->hasAttribute('multiple') && $feld->querySelector('option') !== null) {
                    $gewaehlt = [$feld->querySelector('option')];
                }
                foreach ($gewaehlt as $option) {
                    $paare[] = [$name, (string) $option->getAttribute('value')];
                }
            } elseif (strtolower($feld->tagName) === 'textarea') {
                $paare[] = [$name, $feld->textContent];
            } elseif (!in_array($art, ['checkbox', 'radio'], true) || $feld->hasAttribute('checked')) {
                $paare[] = [$name, (string) $feld->getAttribute('value')];
            }
        }

        return $paare;
    }

    /** @param array<string, mixed> $werte ersetzt ganze Felder, auch Listen; null nimmt ein Feld heraus */
    public static function eingaben(string $html, string $id, array $werte = []): array
    {
        parse_str(implode('&', array_map(static fn (array $paar): string => rawurlencode($paar[0]) . '=' . rawurlencode($paar[1]), self::felder($html, $id))), $post);

        return array_filter(array_replace($post, $werte), static fn (mixed $wert): bool => $wert !== null);
    }

    public static function enthaelt(string $text, string $teil, string $label): void
    {
        T::check(str_contains($text, $teil), $label, 'sucht „' . $teil . '“ in: ' . substr($text, 0, 1500));
    }

    public static function text(string $html): string
    {
        foreach (($dokument = self::dokument($html))->querySelectorAll('script, style') as $teil) {
            $teil->remove();
        }

        return trim((string) preg_replace('/\s+/u', ' ', $dokument->body->textContent));
    }

    /** Regel über das Formular anlegen oder ändern. @return array{status: int, headers: array<string, list<string>>, body: string, location: string} */
    public function speichern(string $weg, array $werte, string $konto = 'admin'): array
    {
        $seite = $this->r->holen($konto, $weg);

        return $this->r->holen($konto, '/admin/roles?tab=areas', self::eingaben($seite['body'], 'areaRuleForm', $werte));
    }

    public function anlegen(string $rolle, string $typ, array $werte): int
    {
        $antwort = $this->speichern('/admin/roles?tab=areas&role=' . $rolle . '&new=' . $typ, $werte);
        T::same(303, $antwort['status'], 'Regel „' . $werte['name'] . '“ für ' . $rolle . ' angelegt');

        return (int) $this->r->wert('SELECT id FROM cms_role_content_rules WHERE role = ? AND content_type = ? AND name = ?', [$rolle, $typ, $werte['name']]);
    }

    /** @return array<string, mixed> */
    public function regel(int $id): array
    {
        $regel = (array) $this->r->pdo->query('SELECT * FROM cms_role_content_rules WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);

        return $regel + ['kategorien' => array_map(intval(...), $this->r->pdo->query('SELECT category_id FROM cms_role_content_rule_categories WHERE rule_id = ' . $id . ' ORDER BY category_id')->fetchAll(PDO::FETCH_COLUMN))];
    }

    /** @return array<string, mixed> */
    public function protokoll(string $aktion): array
    {
        $zeile = (array) $this->r->pdo->query('SELECT * FROM cms_audit_log WHERE action = ' . $this->r->pdo->quote($aktion) . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);

        return ['user_id' => (int) ($zeile['user_id'] ?? 0)] + (array) json_decode((string) ($zeile['metadata'] ?? $zeile['context'] ?? ''), true);
    }

    /** Antworten der Prüfseite. @return array<string, array{string, string}> Aktion oder Gruppe => Stand und Grund */
    public function pruefen(array $frage): array
    {
        $seite = $this->r->holen('admin', '/admin/roles?' . http_build_query(['tab' => 'check'] + $frage));
        $antworten = [];
        foreach (self::dokument($seite['body'])->querySelectorAll('tr[data-check]') as $zeile) {
            $antworten[$zeile->closest('table')->getAttribute('id') . ':' . $zeile->getAttribute('data-check')] = [(string) $zeile->getAttribute('data-state'), (string) $zeile->getAttribute('data-reason')];
        }

        return $antworten;
    }
}
