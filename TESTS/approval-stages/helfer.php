<?php
/** Teil von approval-stages: Stufen einrichten und Schritte im Prozess der Testinstallation. */

declare(strict_types=1);

use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;

require_once dirname(__DIR__) . '/content-drafts/helfer.php';

final class Stufen
{
    public const DREI = [
        ['name' => 'Fachprüfung', 'roles' => ['fachpruefung'], 'min_approvals' => 2],
        ['name' => 'Recht', 'roles' => ['rechtspruefung'], 'min_approvals' => 1],
        ['name' => 'Freigabe', 'roles' => ['freigabe'], 'min_approvals' => 1],
    ];
    public const EINE = [['name' => 'Freigabe', 'roles' => ['freigabe'], 'min_approvals' => 1]];

    /** @param list<array<string, mixed>> $stufen @return array<string, mixed> */
    public static function richteEin(array $stufen, string ...$typen): array
    {
        $antwort = [];
        foreach ($typen ?: ['post', 'page', 'notiz'] as $typ) {
            $antwort = ApprovalStages::save($typ, $stufen, 1);
            if (!$antwort['success']) {
                throw new RuntimeException($antwort['error']);
            }
        }

        return $antwort;
    }

    public static function typ(DraftKey $key): string
    {
        return $key->type === 'content_entry' ? 'notiz' : $key->type;
    }

    /** @return array<string, mixed>|null */
    public static function zustand(DraftKey $key, string $konto): ?array
    {
        return ApprovalRunService::getInstance()->state(self::typ($key), $key->id, Fassung::als($konto), $key->locale);
    }

    /** Freigeben, wie es die Ansicht tut: mit dem Stand, den das Konto gerade sieht. @return array<string, mixed> */
    public static function gibFrei(DraftKey $key, string $konto, ?string $gesehen = null): array
    {
        $gesehen ??= ApprovalRunService::getInstance()->version(self::typ($key), $key->id, $key->locale);

        return ApprovalRunService::getInstance()->approve(self::typ($key), $key->id, Fassung::als($konto), $gesehen, '', $key->locale);
    }

    /** Eingereichter Entwurf eines Kontos. @param array<string, mixed> $anders */
    public static function eingereicht(string $art, string $konto = 'autor', array $anders = []): DraftKey
    {
        $nutzer = Fassung::als($konto);
        $key = Fassung::inhalt($art, $anders + ['status' => 'draft', 'author_id' => $nutzer]);
        $antwort = ContentWorkflow::instance()->submit(self::typ($key), $key->id, $nutzer);
        if (!$antwort['success']) {
            throw new RuntimeException($antwort['error']);
        }

        return $key;
    }

    /** Eingereichte Arbeitsfassung eines veröffentlichten Inhalts. @param array<string, mixed> $felder */
    public static function fassung(DraftKey $key, array $felder, string $konto = 'autor'): DraftKey
    {
        $nutzer = Fassung::als($konto);
        $dienst = ContentDraftService::getInstance();
        $antwort = $dienst->save($key, $felder, $nutzer);
        $antwort = $antwort['success'] ? $dienst->submit($key, $nutzer, $antwort['version']) : $antwort;
        if (!$antwort['success']) {
            throw new RuntimeException((string) $antwort['error']);
        }

        return $key;
    }

    /** @return array<string, mixed>|null jüngster Durchlauf */
    public static function durchlauf(DraftKey $key): ?array
    {
        $zeile = Fassung::db()->get_row('SELECT * FROM cms_content_approval_runs WHERE content_type = ? AND content_id = ? AND locale = ? ORDER BY id DESC LIMIT 1', [self::typ($key), $key->id, $key->locale]);

        return $zeile !== null ? (array) $zeile : null;
    }

    public static function durchlaeufe(DraftKey $key): int
    {
        return (int) Fassung::db()->get_var('SELECT COUNT(*) FROM cms_content_approval_runs WHERE content_type = ? AND content_id = ? AND locale = ?', [self::typ($key), $key->id, $key->locale]);
    }

    /** @return list<string> Schritte im Verlauf, der älteste zuerst */
    public static function verlauf(DraftKey $key): array
    {
        return array_reverse(array_column(ContentWorkflow::instance()->history(self::typ($key), $key->id, 50, $key->locale), 'action'));
    }

    public static function ausgabe(): void
    {
        echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
    }
}
Fassung::typ();
