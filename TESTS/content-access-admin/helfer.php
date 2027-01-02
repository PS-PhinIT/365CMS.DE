<?php
/** Hilfen der Gruppe: Konten, Regeln und Inhalte von außen, Formulare wie ein Browser ohne Skript absenden. */

declare(strict_types=1);

require_once dirname(__DIR__) . '/content-rights-admin/helfer.php';

final class Regelpflege
{
    public const SEITE = '/admin/access-rules';

    public function __construct(public readonly Redaktion $r)
    {
    }

    /** Alle Regeln, Zuordnungen und Inhalte weg. */
    public function leeren(): void
    {
        foreach (['access_rule_conditions', 'access_rules', 'role_content_rule_categories', 'role_content_rules', 'content_drafts', 'posts', 'pages', 'content_entries', 'post_categories', 'post_category_rel', 'content_edit_locks'] as $tabelle) {
            $this->r->pdo->exec("DELETE FROM cms_{$tabelle}" . ($tabelle === 'pages' ? " WHERE slug LIKE 'z-%'" : ''));
        }
        $this->r->pdo->exec("UPDATE cms_settings SET option_value = '' WHERE option_name LIKE 'content_access_default_%'");
        $this->r->pdo->exec("UPDATE cms_content_types SET settings_json = REPLACE(settings_json, 'access_rule_id', 'frueher')");
        $this->merker();
    }

    public function merker(): void
    {
        $this->r->php('CMS\\Services\\Content\\Access\\RuleFlags::recount(CMS\\Database::instance());');
    }

    /** Regel über das Formular anlegen. @param array<string, mixed> $werte */
    public function anlegen(string $name, array $werte = ['logged_in' => '1']): int
    {
        $antwort = $this->senden('admin', self::SEITE . '?new=empty', 'accessRuleForm', ['name' => $name] + $werte);
        T::same(303, $antwort['status'], "Regel „{$name}“ angelegt");

        return (int) $this->r->wert('SELECT id FROM cms_access_rules WHERE name = ?', [$name]);
    }

    /** @param array<string, mixed> $werte @return array<string, mixed> */
    public function senden(string $konto, string $seite, string $formular, array $werte = [], ?string $ziel = null): array
    {
        $html = $this->r->holen($konto, $seite)['body'];

        return $this->r->holen($konto, $ziel ?? (string) strtok($seite, '?'), Rollenpflege::eingaben($html, $formular, $werte));
    }

    /** Rückfrage bestätigen, wie sie in der Antwort steht. @param array<string, mixed> $antwort @return array<string, mixed> */
    public function bestaetigen(array $antwort, string $ziel = self::SEITE, string $konto = 'admin'): array
    {
        return $this->r->holen($konto, $ziel, Rollenpflege::eingaben($antwort['body'], 'accessConfirm'));
    }

    /** @param array<string, mixed> $werte */
    public function inhalt(string $art, string $autor, ?int $kategorie = null, ?int $regel = null, array $werte = []): int
    {
        $tabelle = ['post' => 'posts', 'page' => 'pages'][$art] ?? 'content_entries';
        $werte += ['title' => 'Inhalt ' . $art, 'slug' => 'z-' . bin2hex(random_bytes(5)), 'content' => $this->r->dokument('Geheimwort'), 'status' => 'published', 'author_id' => $this->r->id[$autor], 'access_rule_id' => $regel, 'published_at' => '2026-01-01 10:00:00'];
        $id = $this->r->einfuegen($tabelle, $werte + ($tabelle === 'content_entries' ? ['content_type_id' => (int) $this->r->wert("SELECT id FROM cms_content_types WHERE slug = 'projekt'")] : ['category_id' => $kategorie]));
        $this->merker();

        return $id;
    }

    public function regelVon(string $art, int $id): mixed
    {
        $wert = $this->r->wert('SELECT access_rule_id FROM cms_' . (['post' => 'posts', 'page' => 'pages', 'category' => 'post_categories'][$art] ?? 'content_entries') . ' WHERE id = ?', [$id]);

        return $wert === null ? null : (int) $wert;
    }

    public static function text(array $antwort): string
    {
        return Rollenpflege::text($antwort['body']);
    }

    /** Meldung nach einer Umleitung. */
    public function folge(string $konto, array $antwort): string
    {
        return Rollenpflege::text($antwort['status'] >= 300 && $antwort['status'] < 400 ? $this->r->holen($konto, $antwort['location'])['body'] : $antwort['body']);
    }

    public function audit(string $aktion): array
    {
        $zeile = (array) $this->r->pdo->query("SELECT * FROM cms_audit_log WHERE action LIKE '%{$aktion}' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

        return ['user_id' => (int) ($zeile['user_id'] ?? 0)] + (array) json_decode((string) ($zeile['metadata'] ?? ''), true);
    }

    /** Freigabe: '' ohne Pflicht, 'zweite' Person, 'stufen' für Beiträge, Seiten und Einträge. */
    public function freigabe(string $art): void
    {
        $zweite = $art === 'zweite' ? '1' : '0';
        $stufen = $art === 'stufen' ? "[['name' => 'Prüfung', 'roles' => ['admin'], 'min_approvals' => 1]]" : '[]';
        $aus = $this->r->php("CMS\\Services\\FeatureHooks\\Registry::register();
            foreach ([CMS\\Services\\Content\\ContentWorkflow::SETTING_SECOND_PERSON => '{$zweite}'] as \$n => \$w) { update_option(\$n, \$w); }
            foreach (['post', 'page', 'projekt'] as \$t) { \$e = CMS\\Services\\Content\\Approval\\ApprovalStages::save(\$t, {$stufen}, 1); if (!empty(\$e['error'])) { echo \$t, ' ', \$e['error']; } }");
        T::same('', trim($aus), 'Freigabe „' . $art . '“ eingerichtet');
    }
}
