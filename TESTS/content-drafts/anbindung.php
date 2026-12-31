<?php
/**
 * Teil von content-drafts, läuft im Prozess von dienst.php: ein weiterer Inhaltstyp ohne Bearbeitungssperre, nur über `AbstractDraftProvider`
 * und `cms_register_draft_providers` angebunden, einmal als Zeile und einmal als Sprachfassung mit eigenem Schlüssel.
 */

declare(strict_types=1);

use CMS\Services\Content\Drafts\AbstractDraftProvider;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftChange;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\StaleContentException;

final class KartenProvider extends AbstractDraftProvider
{
    /** @var list<string> */
    public static array $phasen = [];
    private string $locale = '';

    public function forKey(DraftKey $key): self
    {
        $provider = clone $this;
        $provider->locale = $key->locale;

        return $provider;
    }

    public function type(): string
    {
        return 'download';
    }

    public function workflowType(array $row): string
    {
        return '';
    }

    /** Eine Sprachfassung hat nur ihre eigenen Texte. */
    public function fields(): array
    {
        return ['de' => [], 'en' => [], 'shared' => $this->locale === '' ? ['title', 'content', 'lizenz'] : ['title', 'content']];
    }

    public function units(): array
    {
        return [];
    }

    public function documents(): array
    {
        return ['content'];
    }

    public function dates(): array
    {
        return [];
    }

    public function formFields(array $post): array
    {
        return array_map(strval(...), array_intersect_key($post, array_flip($this->fields()['shared'])));
    }

    public function controls(array $row): array
    {
        return ['status' => (string) $row['status']];
    }

    public function controlUnits(): array
    {
        return ['status' => ['fields' => ['status'], 'clearable' => false]];
    }

    public function controlActions(): array
    {
        return [];
    }

    public function row(DraftKey $key): ?array
    {
        $row = Fassung::db()->get_row('SELECT * FROM cms_test_karten WHERE id = ? AND locale = ?', [$key->id, $key->locale]);

        return $row !== null ? (array) $row : null;
    }

    public function supports(DraftKey $key, array $row): bool
    {
        return $row['status'] === 'published';
    }

    public function currentFields(DraftKey $key): ?array
    {
        $row = $this->row($key);

        return $row !== null ? array_map(strval(...), array_intersect_key($row, array_flip($this->fields()['shared']))) : null;
    }

    public function rowVersion(DraftKey $key): string
    {
        return EditVersionGuard::fingerprint($this->row($key) ?? []);
    }

    public function clean(DraftKey $key, array $fields, int $userId, array $accepted = [], bool $autosave = false, array $controls = []): DraftChange|array
    {
        return trim((string) $fields['title']) === '' ? ['success' => false, 'error' => 'Titel fehlt.'] : new DraftChange($key, $fields, (object) ['status' => $controls['status'] ?? null]);
    }

    public function previewRow(DraftKey $key, array $fields, string $locale = 'de'): ?array
    {
        return $fields + ($this->row($key) ?? []);
    }

    public function canEdit(array $row, int $userId, ?\Closure $can = null): bool
    {
        return $userId > 0;
    }

    public function canPublish(array $row, int $userId, ?\Closure $can = null): bool
    {
        return $userId > 0;
    }

    public function check(DraftChange $change): ?array
    {
        self::$phasen[] = 'check';

        return null;
    }

    public function prepare(DraftChange $change, \Closure $moved): ?array
    {
        self::$phasen[] = 'prepare';

        return null;
    }

    public function apply(DraftChange $change): void
    {
        self::$phasen[] = 'apply';
        if ($change->rowVersion !== '' && $this->rowVersion($change->key) !== $change->rowVersion) {
            throw new StaleContentException('geändert');
        }
        self::schreibe($change->key, $change->fields + array_filter(['status' => $change->save->status]));
    }

    public static function schreibe(DraftKey $key, array $werte): void
    {
        Fassung::db()->execute('UPDATE cms_test_karten SET ' . implode(' = ?, ', array_keys($werte)) . ' = ? WHERE id = ? AND locale = ?', [...array_values($werte), $key->id, $key->locale]);
    }

    public function announce(DraftChange $change): array
    {
        self::$phasen[] = 'announce';

        return ['success' => true, 'id' => $change->key->id, 'message' => 'Karte gespeichert.'];
    }

    public function resume(DraftKey $key, array $fields, array $base, int $userId): ?DraftChange
    {
        return new DraftChange($key, $fields, (object) ['status' => null]);
    }

    public function editUrl(DraftKey $key): string
    {
        return '/admin/karten?id=' . $key->id;
    }
}

\CMS\Hooks::addAction(ContentDraftService::REGISTER_ACTION, static fn (ContentDraftService $dienst) => $dienst->registerProvider(new KartenProvider(Fassung::db())));
$db->getPdo()->exec("CREATE TABLE cms_test_karten (id INT NOT NULL, locale VARCHAR(10) NOT NULL DEFAULT '', title VARCHAR(200) NOT NULL, content TEXT NOT NULL, lizenz VARCHAR(50) NOT NULL DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'published', PRIMARY KEY (id, locale))");

foreach (['Zeile' => '', 'Sprachfassung' => 'fr'] as $art => $sprache) {
    Fassung::teil('Weiterer Inhaltstyp ohne Bearbeitungssperre: ' . $art, static function () use ($db, $admin, $sprache): void {
        $dienst = new ContentDraftService();
        $editor = new DraftEditor($dienst);
        $karte = static function () use ($db, $sprache): DraftKey {
            static $nummer = 0;
            $key = new DraftKey('download', ++$nummer, $sprache);
            $db->execute('INSERT INTO cms_test_karten (id, locale, title, content, lizenz) VALUES (?, ?, ?, ?, ?)', [$key->id, $sprache, 'Alt', Fassung::text('Alter Text'), 'MIT']);

            return $key;
        };
        // Ein Fenster: sichtbare Werte und die Angaben, die content-draft.php und edit-guard.php in das Formular schreiben.
        $oeffne = static function (DraftKey $key) use ($dienst, $editor, $admin): array {
            $stand = $editor->state($key, $admin);

            return ($stand['fields'] ?: $dienst->providerFor($key)->currentFields($key)) + json_decode($stand['controls'], true) + ['edit_base_version' => $dienst->providerFor($key)->rowVersion($key), 'edit_session' => bin2hex(random_bytes(8)),
                'draft_version' => $stand['version'], 'draft_read' => $stand['read'], 'draft_controls' => $stand['controls']];
        };
        $direkt = static fn (DraftKey $key): Closure => static function (array $form) use ($key): array {
            KartenProvider::schreibe($key, array_intersect_key($form, ['title' => 1, 'content' => 1, 'status' => 1]));

            return ['success' => true, 'message' => 'direkt'];
        };
        $zeile = static fn (DraftKey $key): array => (array) $db->get_row('SELECT title, content, status FROM cms_test_karten WHERE id = ? AND locale = ?', [$key->id, $key->locale]);
        $speichere = static fn (DraftKey $key, array $post): array => $editor->save($key, $post, $admin, $direkt($key));

        $key = $karte();
        $fenster = $oeffne($key);
        $antwort = $speichere($key, ['save_target' => 'publish', 'title' => 'Direkt'] + $fenster);
        Fassung::pruefe($antwort['message'] === 'direkt' && $zeile($key)['title'] === 'Direkt', 'ohne Fassung direkt gespeichert', $antwort);
        $antwort = $speichere($key, ['save_target' => 'draft', 'title' => 'Fassung'] + $oeffne($key));
        Fassung::pruefe($antwort['success'] && $zeile($key)['title'] === 'Direkt' && Fassung::fassung($key) !== null, 'Fassung angelegt', $antwort);
        Fassung::gleich('Fassung', $editor->state($key, $admin)['fields']['title'], 'Editor zeigt sie');
        KartenProvider::$phasen = [];
        $antwort = $speichere($key, ['save_target' => 'publish'] + $oeffne($key));
        Fassung::pruefe($antwort['success'] && $antwort['message'] === 'Karte gespeichert.' && KartenProvider::$phasen === ['check', 'prepare', 'apply', 'announce'], 'Veröffentlichen führt die Phasen aus', [$antwort, KartenProvider::$phasen]);
        Fassung::gleich('Fassung', $zeile($key)['title'], 'und schreibt');

        // Zwei Fenster am selben Feld
        $key = $karte();
        [$a, $b] = [$oeffne($key), $oeffne($key)];
        $speichere($key, ['save_target' => 'draft', 'title' => 'Von B'] + $b);
        $antwort = $speichere($key, ['save_target' => 'draft', 'title' => 'Von A'] + $a);
        Fassung::pruefe(!$antwort['success'] && array_keys($antwort['draft_conflicts'] ?? []) === ['title'], 'fremder Titel: Rückfrage', $antwort);

        // Direktes Speichern über eine inzwischen geänderte Zeile und Status auf beiden Seiten
        $key = $karte();
        $a = $oeffne($key);
        $speichere($key, ['save_target' => 'draft', 'title' => 'Entwurf'] + $a);
        $a = $oeffne($key);
        KartenProvider::schreibe($key, ['status' => 'archiv']);
        $antwort = $speichere($key, ['save_target' => 'publish', 'status' => 'private'] + $a);
        Fassung::pruefe(!$antwort['success'] && ($antwort['edit_conflict']['controls'] ?? false) === true && $zeile($key)['status'] === 'archiv', 'Status auf beiden Seiten geändert: Rückfrage ohne Sperre', $antwort);
        $antwort = $speichere($key, ['save_target' => 'publish', 'status' => 'private', 'edit_conflict_confirm' => $antwort['edit_conflict']['confirm'] ?? ''] + $a);
        Fassung::pruefe($antwort['success'] && [$zeile($key)['title'], $zeile($key)['status']] === ['Entwurf', 'private'], 'eine Bestätigung genügt', [$antwort, $zeile($key)]);

        // Wiederherstellen ohne Fassung
        $key = $karte();
        $a = $oeffne($key);
        KartenProvider::schreibe($key, ['title' => 'Fremd']);
        $antwort = $editor->replace($key, array_diff_key($a, ['draft_version' => 1]), ['title' => 'Alt aus Version'], $admin, static fn (): array => $direkt($key)(['title' => 'Alt aus Version']));
        Fassung::pruefe(!$antwort['success'] && $antwort['code'] === 'draft_changed' && $zeile($key)['title'] === 'Fremd', 'überholtes Fenster ersetzt nichts', $antwort);
        $antwort = $editor->replace($key, array_diff_key($oeffne($key), ['draft_version' => 1]), ['title' => 'Alt aus Version'], $admin, static fn (): array => $direkt($key)(['title' => 'Alt aus Version']));
        Fassung::pruefe($antwort['success'] && $zeile($key)['title'] === 'Alt aus Version', 'aktuelles schon', $antwort);
        $antwort = $editor->loadRevision($key, $oeffne($key), ['title' => 'Aus Version'], $admin, '2025-01-02 03:04:05', ['Hinweis']);
        Fassung::pruefe($antwort['success'] && str_contains($antwort['message'], '02.01.2025') && $antwort['details'] === ['Hinweis'] && Fassung::fassung($key) !== null, 'Version in die Fassung laden', $antwort);
        [$form, $beide] = $editor->formInput($key, ['draft_version' => 'x', 'title' => 'Getippt'], $admin);
        Fassung::gleich(['Getippt', true], [$form['title'], $beide], 'Eingaben stehen nach einer Ablehnung wieder da');
        Fassung::gleich('0', (string) $db->get_var("SELECT COUNT(*) FROM cms_content_edit_locks WHERE content_type = 'download'"), 'keine Bearbeitungssperre angelegt');
    });
}
$db->getPdo()->exec('DROP TABLE cms_test_karten');
