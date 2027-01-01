<?php
/**
 * Mehrfachauswahl in Admin-Listen (4.5.1): Auswahl prüfen, je Eintrag dieselbe Methode wie der einzelne Knopf aufrufen und die
 * Teilergebnisse zu einer Meldung zusammenfassen. Die Ausgabe übernehmen `admin/views/partials/bulk-bar.php` (Leiste),
 * {@see self::headCheckbox()} und {@see self::checkbox()} (Kästchen), `admin/views/partials/bulk-confirm.php` (Rückfrage) und
 * `assets/js/admin-bulk.js`. Verwendung: DOC/admin/BULK-ACTIONS.md.
 *
 * Ein Fehler bei einem Eintrag hält die übrigen nicht auf. Auf Wunsch gilt das auch für einen Abbruch, den PHP nicht abfangen lässt
 * (etwa eine doppelt vergebene Funktion in einem Plugin): Der Stand steht in der Sitzung, und der Browser sendet dasselbe Formular
 * mit 307 noch einmal. Der abgestürzte Eintrag zählt dann als Fehler, erledigte laufen nicht erneut.
 *
 * @package CMSv2\Core\Http
 */

declare(strict_types=1);

namespace CMS\Http;

use CMS\Logger;
use CMS\PluginGuard;
use CMS\Security;

if (!defined('ABSPATH')) {
    exit;
}

final class BulkAction
{
    /** Höchstzahl je Aufruf; eine Aktion kann mit `max` weniger erlauben. */
    public const MAX = 100;
    /** Kennungen: Nummern aus der Datenbank. */
    public const IDS = '/^[1-9][0-9]{0,9}$/D';
    /** Kennungen: Ordnernamen von Plugins und Themes. */
    public const SLUGS = '/^[A-Za-z0-9_][A-Za-z0-9_-]{0,99}$/D';

    private const SESSION_KEY = 'admin_bulk_run';
    /** Nach so vielen Abstürzen bleibt der Rest liegen; Browser folgen höchstens etwa 20 Weiterleitungen. */
    private const MAX_CRASHES = 10;

    /** @var array{token: string, csrf_action: string}|null Lauf dieser Anfrage, der einen Abbruch überstehen soll */
    private static ?array $running = null;

    /**
     * @param string $form HTML-Kennung des Formulars, je Seite eindeutig
     * @param array<string, array{label: string, done: array{0: string, 1: string}, max?: int, seconds?: float, question?: array{0: string, 1: string}, warning?: string, submit?: string, danger?: bool, report?: bool}> $actions
     *        je Aktion: `label` in der Auswahl, `done` Meldung für einen und für mehrere (`%d`), `max` Obergrenze je Aufruf, `seconds`
     *        Zeit je Aufruf (danach bleibt der Rest liegen), `question` Überschrift der Rückfrage (ohne sie läuft die Aktion sofort),
     *        `warning` Satz darunter, `submit` Knopf der Rückfrage, `danger` roter Knopf, `report` Erfolgsmeldung je Eintrag mitzeigen
     * @param string $pattern regulärer Ausdruck, dem jede Kennung entsprechen muss
     */
    public function __construct(
        public readonly string $form,
        private readonly array $actions,
        private readonly string $pattern = self::IDS
    ) {
    }

    /**
     * Aktionen für die Auswahl der Leiste.
     *
     * @param list<string>|null $only nur diese, in der festgelegten Reihenfolge
     * @return array<string, array{label: string, max: int}>
     */
    public function options(?array $only = null): array
    {
        $options = [];
        foreach ($this->actions as $key => $action) {
            if ($only === null || in_array($key, $only, true)) {
                $options[$key] = ['label' => $action['label'], 'max' => $this->max($key)];
            }
        }

        return $options;
    }

    /**
     * Gesendete Auswahl prüfen, bei Bedarf zurückfragen, sonst ausführen. Rechte und CSRF prüft vorher die aufrufende Seite.
     *
     * @param array<array-key, mixed> $post Felder `bulk_action`, `ids[]`, nach der Rückfrage `bulk_confirmed`
     * @param \Closure(string, string): array<string, mixed> $run Methode des einzelnen Knopfs: (Kennung, Aktion) → `success`, `message`, `error`
     * @param array{name?: \Closure(string): string, order?: \Closure(list<string>, string): list<string>, preview?: \Closure(list<string>, string): array{columns: list<string>, rows: list<array{id: string, cells: list<string>, notes?: list<string>, skip?: string, fields?: array<string, string>}>}, resume?: string, back?: string} $options
     *        `name` Anzeigename zur Kennung; `order` Reihenfolge der Ausführung; `preview` Tabelle der Rückfrage statt der Namensliste,
     *        Zeilen mit `skip` (Grund) gehen nicht mit; `resume` CSRF-Aktion der Seite, wenn der Lauf einen Abbruch durch PHP überstehen soll;
     *        `back` Adresse der Liste, wenn sie nicht die Adresse der Seite ist (Abbrechen und Rücksprung, als `__redirect`)
     * @return array<string, mixed> Ergebnis für `partials/section-page-shell.php`
     */
    public function handle(array $post, \Closure $run, array $options = []): array
    {
        $result = $this->process($post, $run, $options);

        return isset($options['back']) ? $result + ['__redirect' => $options['back']] : $result;
    }

    /**
     * @param array<array-key, mixed> $post
     * @param \Closure(string, string): array<string, mixed> $run
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function process(array $post, \Closure $run, array $options): array
    {
        $key = is_string($post['bulk_action'] ?? null) ? $post['bulk_action'] : '';
        if ($key === '') {
            return ['success' => false, 'error' => 'Bitte wähle eine Aktion aus.'];
        }
        if (!isset($this->actions[$key])) {
            return ['success' => false, 'error' => 'Unbekannte oder nicht erlaubte Aktion.'];
        }
        $ids = $this->ids($post['ids'] ?? []);
        if ($ids === null) {
            return ['success' => false, 'error' => 'Die Auswahl ist ungültig. Bitte lade die Liste neu.'];
        }
        if ($ids === []) {
            return ['success' => false, 'error' => 'Bitte wähle mindestens einen Eintrag aus.'];
        }
        if (count($ids) > $this->max($key)) {
            return ['success' => false, 'error' => sprintf('Bei „%s“ gehen höchstens %d Einträge auf einmal. Ausgewählt sind %d.', $this->actions[$key]['label'], $this->max($key), count($ids))];
        }

        $name = static function (string $id) use ($options): string {
            $label = isset($options['name']) ? trim($options['name']($id)) : '';

            return $label !== '' ? $label : $id;
        };
        if (isset($this->actions[$key]['question']) && ($post['bulk_confirmed'] ?? '') !== '1') {
            $table = isset($options['preview'])
                ? $options['preview']($ids, $key)
                : ['columns' => [], 'rows' => array_map(static fn (string $id): array => ['id' => $id, 'cells' => [$name($id)]], $ids)];

            return $this->confirmation($key, $table, $post, ['back' => (string) ($options['back'] ?? '')]);
        }

        return $this->run($key, $ids, $name, $run, $options, is_string($post['csrf_token'] ?? null) ? trim($post['csrf_token']) : '');
    }

    /**
     * Nur die Rückfrage, für Listen mit eigener Ausführung (Benutzer, Kommentare, Feeds). Ihre Skripte fragen selbst nach und senden
     * danach `bulk_confirmed=1`; ohne JavaScript erscheint die Zwischenseite. Rechte und CSRF prüft vorher die aufrufende Seite.
     *
     * @param array<array-key, mixed> $post
     * @param \Closure(): array{columns: list<string>, rows: list<array{id: string, cells: list<string>, notes?: list<string>, skip?: string, fields?: array<string, string>}>} $preview
     *        Tabelle der Rückfrage, nur bei Bedarf aufgerufen; Zeilen mit `skip` (Grund) gehen nicht mit
     * @param array{back?: string, fields?: array<string, string>, total?: int} $options
     *        `back` wie bei {@see self::handle()}; `fields` weitere versteckte Felder, die beim Bestätigen mitgehen;
     *        `total` Anzahl für die Überschrift, wenn `$preview` nur einen Teil zeigt
     * @return array<string, mixed>|null null = Aktion ohne Rückfrage oder schon bestätigt
     */
    public function ask(string $key, array $post, \Closure $preview, array $options = []): ?array
    {
        if (!isset($this->actions[$key]['question']) || ($post['bulk_confirmed'] ?? '') === '1') {
            return null;
        }
        $asked = $this->confirmation($key, $preview(), $post, $options);
        $asked['runtime_context']['page_assets'] = ['js' => [cms_asset_url('js/admin-bulk.js')]];

        return $asked;
    }

    /** Kästchen im Tabellenkopf; erst das Skript zeigt es, ohne JavaScript könnte es nichts auswählen. */
    public function headCheckbox(): string
    {
        return '<input class="form-check-input m-0 align-middle" type="checkbox" data-bulk-all="' . self::e($this->form) . '" aria-label="Alle auf dieser Seite auswählen" hidden>';
    }

    /**
     * Kästchen einer Zeile. Es steht außerhalb des Formulars der Leiste und gehört über `form` dazu.
     *
     * @param string $locked Grund, warum sich der Eintrag nicht auswählen lässt
     */
    public function checkbox(string $id, string $name, string $locked = ''): string
    {
        $label = $name . ($locked === '' ? ' auswählen' : ' ist nicht auswählbar: ' . $locked);

        return '<input class="form-check-input m-0 align-middle" type="checkbox" name="ids[]" value="' . self::e($id) . '" form="' . self::e($this->form) . '" autocomplete="off" aria-label="' . self::e($label) . '"'
            . ($locked === '' ? '' : ' title="' . self::e($locked) . '" disabled') . '>';
    }

    /**
     * Abbruch durch PHP mitten im Lauf: Antwort in eine Wiederholung derselben Anfrage umwandeln. Ruft der Shutdown-Handler in
     * `index.php` auf, bevor er eine Fehlerseite ausgibt.
     *
     * @param array{type: int, message: string, file: string, line: int}|null $error
     * @return bool true = Antwort steht
     */
    public static function continueAfterCrash(?array $error): bool
    {
        $running = self::$running;
        self::$running = null;
        $state = $_SESSION[self::SESSION_KEY] ?? null;
        if ($running === null || !is_array($state) || ($state['current'] ?? '') === '' || session_status() !== PHP_SESSION_ACTIVE || headers_sent()) {
            return false;
        }
        $fatal = $error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR)) !== 0;
        $state['crashes'] = (int) ($state['crashes'] ?? 0) + 1;
        $state['failed'][$state['current']] = ($fatal ? 'Abgestürzt: ' . rtrim(PluginGuard::cleanMessage($error['message']), '.') : 'Der Code hat die Anfrage vorzeitig beendet')
            . '. Bitte sieh in der Liste nach, ob der Vorgang trotzdem wirkt.';
        $state['current'] = '';
        $_SESSION[self::SESSION_KEY] = $state;
        // Das Token ist für diese Anfrage schon eingelöst; die Wiederholung derselben Anfrage bekommt es einmal zurück.
        if (!Security::instance()->reopenToken($running['token'], $running['csrf_action'])) {
            return false;
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header_remove('Content-Length');
        header_remove('Content-Encoding');
        header('Cache-Control: private, no-store');
        // 307 statt 303: Der Browser wiederholt POST samt Feldern, auch ohne JavaScript.
        header('Location: ' . self::requestUri(), true, 307);

        return true;
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /** @return list<string>|null null = ungültig */
    private function ids(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $ids = [];
        foreach ($raw as $id) {
            if (!is_string($id) || preg_match($this->pattern, $id) !== 1) {
                return null;
            }
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function max(string $key): int
    {
        return max(1, min(self::MAX, (int) ($this->actions[$key]['max'] ?? self::MAX)));
    }

    /**
     * @param array{columns: list<string>, rows: list<array<string, mixed>>} $table
     * @param array<array-key, mixed> $post
     * @param array{back?: string, fields?: array<string, string>, total?: int} $options
     * @return array<string, mixed>
     */
    private function confirmation(string $key, array $table, array $post, array $options): array
    {
        $action = $this->actions[$key];
        $ready = count(array_filter($table['rows'], static fn (array $row): bool => ($row['skip'] ?? '') === ''));

        return [
            'success' => true,
            'message' => '',
            'render_inline' => true,
            'runtime_context' => [
                'view_file' => ABSPATH . 'admin/views/partials/bulk-confirm.php',
                'data' => [],
                'template_vars' => ['bulkConfirm' => [
                    'title' => self::count($action['question'], max(1, $options['total'] ?? $ready)),
                    'warning' => (string) ($action['warning'] ?? ''),
                    'submit' => (string) ($action['submit'] ?? $action['label']),
                    'danger' => !empty($action['danger']),
                    'action' => is_string($post['action'] ?? null) ? $post['action'] : '',
                    'bulk_action' => $key,
                    'list_query' => is_string($post['list_query'] ?? null) ? $post['list_query'] : '',
                    'back' => $options['back'] ?? '',
                    'fields' => $options['fields'] ?? [],
                    'ready' => $ready,
                ] + $table],
            ],
        ];
    }

    /**
     * @param list<string> $ids
     * @param \Closure(string): string $name
     * @param \Closure(string, string): array<string, mixed> $run
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function run(string $key, array $ids, \Closure $name, \Closure $run, array $options, string $token): array
    {
        $resume = (string) ($options['resume'] ?? '');
        $signature = hash('sha256', implode("\n", [$token, $this->form, $key, ...$ids]));
        $stored = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);
        $state = $resume !== '' && is_array($stored) && ($stored['signature'] ?? '') === $signature
            ? $stored
            : ['signature' => $signature, 'names' => array_combine($ids, array_map($name, $ids)), 'done' => [], 'failed' => [], 'current' => '', 'crashes' => 0];

        $ordered = isset($options['order']) ? $options['order']($ids, $key) : $ids;
        // Eine unvollständige Reihenfolge verliert keinen Eintrag und führt keinen fremden aus.
        $ordered = array_values(array_unique([...array_intersect($ordered, $ids), ...$ids]));
        $deadline = microtime(true) + (float) ($this->actions[$key]['seconds'] ?? 20.0);
        $late = [];
        $worked = false;
        foreach ($ordered as $id) {
            if (isset($state['done'][$id]) || isset($state['failed'][$id])) {
                continue;
            }
            if (($worked && microtime(true) >= $deadline) || $state['crashes'] >= self::MAX_CRASHES) {
                $late[] = $state['names'][$id] ?? $id;
                continue;
            }
            $worked = true;
            if ($resume !== '') {
                $_SESSION[self::SESSION_KEY] = ['current' => $id] + $state;
                self::$running = ['token' => $token, 'csrf_action' => $resume];
            }
            $level = ob_get_level();
            ob_start();
            try {
                $result = $run($id, $key);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('admin.bulk')->error('Sammelaktion: Eintrag fehlgeschlagen.', ['form' => $this->form, 'action' => $key, 'entry' => $id, 'exception' => $e]);
                $result = ['success' => false, 'error' => 'Unerwarteter Fehler. Die Ursache steht im Protokoll.'];
            } finally {
                // Ausgaben eines Plugins gehören nicht vor die Weiterleitung.
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
                self::$running = null;
                unset($_SESSION[self::SESSION_KEY]);
            }
            if (!empty($result['success'])) {
                $state['done'][$id] = !empty($this->actions[$key]['report']) ? trim((string) ($result['message'] ?? '')) : '';
            } else {
                $state['failed'][$id] = trim((string) ($result['error'] ?? $result['message'] ?? '')) ?: 'Das hat nicht geklappt.';
            }
        }

        return $this->summary($key, $state, $late);
    }

    /**
     * @param array<string, mixed> $state
     * @param list<string> $late
     * @return array<string, mixed>
     */
    private function summary(string $key, array $state, array $late): array
    {
        $done = count($state['done']);
        $open = count($state['failed']) + count($late);
        $line = static fn (string|int $id, string $text): string => ($state['names'][$id] ?? $id) . ': ' . $text;
        $details = [];
        foreach ($state['failed'] as $id => $reason) {
            $details[] = $line($id, $reason);
        }
        if ($late !== []) {
            $details[] = ($state['crashes'] >= self::MAX_CRASHES ? 'Nach zu vielen Abstürzen nicht mehr bearbeitet: ' : 'Aus Zeitgründen nicht mehr bearbeitet, bitte noch einmal auswählen: ') . implode(', ', $late);
        }
        foreach (array_filter($state['done']) as $id => $message) {
            $details[] = $line($id, $message);
        }
        if ($done === 0) {
            return ['success' => false, 'error' => $open === 1 ? 'Der Eintrag wurde nicht bearbeitet.' : sprintf('Keiner der %d Einträge wurde bearbeitet.', $open), 'details' => $details];
        }
        $message = self::count($this->actions[$key]['done'], $done);

        return $open === 0
            ? ['success' => true, 'message' => $message, 'details' => $details]
            : ['success' => true, 'type' => 'warning', 'message' => $message . ' ' . self::count(['Ein Eintrag wurde nicht bearbeitet.', '%d Einträge wurden nicht bearbeitet.'], $open), 'details' => $details];
    }

    /** @param array{0: string, 1: string} $texts */
    private static function count(array $texts, int $count): string
    {
        return $count === 1 ? $texts[0] : sprintf($texts[1], $count);
    }

    /** Pfad dieser Anfrage; `//fremd` und `/\fremd` führten sonst zu einem anderen Server. */
    private static function requestUri(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/admin');

        return '/' . ltrim(preg_replace('/[\x00-\x20\\\\]/', '', $uri) ?? '', '/');
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
