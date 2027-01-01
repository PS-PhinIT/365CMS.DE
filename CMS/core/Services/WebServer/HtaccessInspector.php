<?php
/**
 * Prüft den Inhalt einer `.htaccess` und berechnet Korrekturen (4.3.8).
 *
 * Reine Textprüfung ohne Datei- und Datenbankzugriff. Gemeldet wird vor allem, was Apache mit „500 Internal Server Error“
 * beantwortet (Container, Server-Direktiven, Rewrite-Syntax, `php_value` ohne mod_php) oder was still nichts bewirkt.
 *
 * @package CMSv2\Core\Services\WebServer
 */

declare(strict_types=1);

namespace CMS\Services\WebServer;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type Line array{from:int,to:int,text:string,indent:string,kind:string,name:string,args:list<string>,raw:string,stack:list<string>}
 * @phpstan-type Issue array{code:string,severity:string,line:int,message:string,fix:string,edit:array{from:int,to:int,lines:list<string>}|null}
 */
final class HtaccessInspector
{
    public const COMMENT_PREFIX = '# 365CMS deaktiviert: ';

    private const MAX_ROUNDS = 40;

    /** Container, die in einer `.htaccess` nicht erlaubt sind (Apache antwortet mit 500). */
    private const SERVER_CONTAINERS = ['directory', 'directorymatch', 'location', 'locationmatch', 'virtualhost', 'proxy', 'proxymatch', 'macro', 'authnprovideralias', 'authzprovideralias'];

    private const CONTAINERS = ['ifmodule', 'ifdefine', 'ifversion', 'ifdirective', 'iffile', 'ifsection', 'if', 'elseif', 'else', 'files', 'filesmatch', 'limit', 'limitexcept', 'requireall', 'requireany', 'requirenone'];

    private const OPTIONS = ['none', 'all', 'execcgi', 'followsymlinks', 'includes', 'includesnoexec', 'indexes', 'multiviews', 'symlinksifownermatch'];

    private const RULE_FLAGS = [
        'b', 'bnp', 'bctls', 'bne', 'c', 'chain', 'co', 'cookie', 'dpi', 'discardpath', 'e', 'env', 'end', 'f', 'forbidden', 'g', 'gone',
        'h', 'handler', 'l', 'last', 'n', 'next', 'nc', 'nocase', 'ne', 'noescape', 'ns', 'nosubreq', 'p', 'proxy', 'pt', 'passthrough',
        'qsa', 'qsappend', 'qsd', 'qsdiscard', 'qsl', 'qslast', 'r', 'redirect', 's', 'skip', 't', 'type', 'unsafeallow3f', 'unsafeprefixstat', 'unc',
    ];
    private const COND_FLAGS = ['nc', 'nocase', 'or', 'ornext', 'nv', 'novary'];

    /** @var array{htaccess:array<string,string>,server:array<string,string>}|null Kleinschreibung => Schreibweise */
    private static ?array $directives = null;

    /**
     * @param array{area?:string,sapi?:string,server?:string,base?:string} $context
     *        area: root, deny, uploads oder other; sapi: PHP_SAPI; base: erwartete RewriteBase
     * @return list<Issue> nach Zeile sortiert
     */
    public function inspect(string $content, array $context = []): array
    {
        $issues = $this->inspectEncoding($content);
        if ($issues !== [] && $issues[0]['code'] === 'encoding') {
            return $issues;
        }

        [$lines, $structure] = $this->parse($content);
        $known = self::directives();
        $issues = array_merge($issues, $structure);
        $isLiteSpeed = in_array((string) ($context['server'] ?? ''), [WebServerDetector::LITESPEED, WebServerDetector::OPENLITESPEED], true);
        $area = (string) ($context['area'] ?? 'other');
        $engineOn = false;
        $firstRewrite = null;
        $legacy = [];

        foreach ($lines as $index => $line) {
            if ($line['kind'] === 'open') {
                $issues = array_merge($issues, $this->inspectContainer($line));
                continue;
            }
            if ($line['kind'] !== 'directive') {
                continue;
            }
            $name = $line['name'];
            $args = $line['args'];

            if (isset($known['server'][$name])) {
                $issues[] = $this->issue('server_directive', 'error', $line, 'Die Direktive „' . $this->word($line) . '“ gehört in die Server-Konfiguration. In einer .htaccess antwortet Apache mit Fehler 500.', 'Zeile auskommentieren', $this->commentOut($line));
                continue;
            }
            if (!isset($known['htaccess'][$name])) {
                $issues[] = $this->inspectUnknown($line);
                continue;
            }

            switch ($name) {
                case 'rewriteengine':
                    $value = strtolower($args[0] ?? '');
                    $engineOn = $engineOn || $value === 'on';
                    if (!in_array($value, ['on', 'off'], true)) {
                        $issues[] = $this->issue('rewrite_engine_value', 'error', $line, '„RewriteEngine“ erwartet On oder Off.', 'Auf „RewriteEngine On“ setzen', $this->replace($line, [$line['indent'] . 'RewriteEngine On']));
                    }
                    break;
                case 'rewritebase':
                    $base = (string) ($context['base'] ?? '');
                    if ($area === 'root' && $base !== '' && ($args[0] ?? '') !== $base) {
                        $issues[] = $this->issue('rewrite_base', 'error', $line, '„RewriteBase ' . ($args[0] ?? '') . '“ passt nicht zur Adresse der Website, erwartet wird „' . $base . '“. Unterseiten antworten sonst mit 404.', 'RewriteBase auf „' . $base . '“ setzen', $this->replace($line, [$line['indent'] . 'RewriteBase ' . $base]));
                    }
                    break;
                case 'rewriterule':
                case 'rewritecond':
                    $firstRewrite ??= $line;
                    $issues = array_merge($issues, $this->inspectRewrite($line));
                    break;
                case 'options':
                    $issues = array_merge($issues, $this->inspectOptions($line));
                    break;
                case 'php_value':
                case 'php_flag':
                    $issues = array_merge($issues, $this->inspectPhpValue($line, (string) ($context['sapi'] ?? ''), $isLiteSpeed, $area));
                    break;
                case 'header':
                    // LiteSpeed Enterprise; OpenLiteSpeed wertet `Header` in .htaccess gar nicht aus.
                    if (($context['server'] ?? '') === WebServerDetector::LITESPEED && $this->isUnscopedSetIfEmpty($line)) {
                        $issues[] = $this->issue('header_setifempty', 'warning', $line, 'LiteSpeed kennt „setifempty“ nicht und sendet stattdessen eine Kopfzeile mit dem Namen „setifempty“. Den Sicherheits-Header selbst bekommen statische Dateien so nicht; „Zurücksetzen“ bringt die Vorgaben für LiteSpeed mit.', 'Nur für Apache gelten lassen (<IfModule !LiteSpeed>)', $this->replace($line, [
                            $line['indent'] . '<IfModule !LiteSpeed>', $line['indent'] . '    ' . $line['text'], $line['indent'] . '</IfModule>',
                        ]));
                    }
                    break;
                case 'order':
                case 'allow':
                case 'deny':
                case 'satisfy':
                    if (!$this->isLegacyGuarded($line['stack'])) {
                        $legacy[] = $index;
                    }
                    break;
                case 'setenvif':
                case 'setenvifnocase':
                case 'redirectmatch':
                case 'browsermatch':
                case 'browsermatchnocase':
                    $issues = array_merge($issues, $this->inspectPatternDirective($line));
                    break;
                case 'addhandler':
                case 'addtype':
                case 'sethandler':
                case 'forcetype':
                    $issues = array_merge($issues, $this->inspectHandler($line, $area));
                    break;
            }
        }

        if ($firstRewrite !== null && !$engineOn) {
            $issues[] = $this->issue('rewrite_engine_missing', 'error', $firstRewrite, 'Rewrite-Regeln ohne „RewriteEngine On“ bewirken nichts.', '„RewriteEngine On“ davor einfügen', [
                'from' => $firstRewrite['from'], 'to' => $firstRewrite['from'] - 1, 'lines' => [$firstRewrite['indent'] . 'RewriteEngine On'],
            ]);
        }
        $issues = array_merge($issues, $this->inspectLegacyAccess($lines, $legacy));
        usort($issues, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);

        return array_values($issues);
    }

    /**
     * Wendet alle automatisch behebbaren Meldungen an, bis keine mehr übrig ist.
     *
     * @param array{area?:string,sapi?:string,server?:string,base?:string} $context
     * @return array{content:string,applied:list<string>}
     */
    public function repair(string $content, array $context = []): array
    {
        $applied = [];
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $issues = array_values(array_filter($this->inspect($content, $context), static fn (array $issue): bool => $issue['edit'] !== null));
            if ($issues === []) {
                break;
            }
            $before = $content;
            if ($issues[0]['code'] === 'bom') {
                $content = substr($content, 3);
                $applied[] = $issues[0]['fix'];
                continue;
            }
            // Von unten nach oben, damit die Zeilennummern der übrigen Änderungen stimmen; Überschneidungen kommen in der nächsten Runde.
            $lines = $this->physicalLines($content);
            usort($issues, static fn (array $a, array $b): int => $b['edit']['from'] <=> $a['edit']['from']);
            $limit = PHP_INT_MAX;
            $batch = [];
            foreach ($issues as $issue) {
                $edit = $issue['edit'];
                if (max($edit['to'], $edit['from']) >= $limit) {
                    continue;
                }
                array_splice($lines, $edit['from'] - 1, $edit['to'] - $edit['from'] + 1, $edit['lines']);
                $limit = $edit['from'];
                array_unshift($batch, 'Zeile ' . $issue['line'] . ': ' . $issue['fix']);
            }
            $content = implode("\n", $lines);
            $applied = array_merge($applied, $batch);
            if ($content === $before) {
                break;
            }
        }

        return ['content' => $content, 'applied' => array_values(array_unique($applied))];
    }

    /**
     * Logische Zeilen (Fortsetzungen zusammengefasst) mit Container-Stapel und Strukturfehlern.
     *
     * @return array{0:list<Line>,1:list<Issue>}
     */
    public function parse(string $content): array
    {
        $physical = $this->physicalLines(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content);
        $lines = [];
        $issues = [];
        /** @var list<Line> $stack */
        $stack = [];
        $count = count($physical);
        $skipUntil = 0;

        for ($i = 0; $i < $count; $i++) {
            $from = $i + 1;
            $text = $physical[$i];
            while (preg_match('/(?<!\\\\)\\\\$/', $text) === 1 && $i + 1 < $count) {
                $text = substr($text, 0, -1) . ' ' . ltrim($physical[++$i]);
            }
            $trimmed = trim($text);
            if ($trimmed === '' || $trimmed[0] === '#' || $from <= $skipUntil) {
                continue;
            }
            preg_match('/^[ \t]*/', $physical[$from - 1], $indent);
            $line = [
                'from' => $from, 'to' => $i + 1, 'text' => $trimmed, 'indent' => $indent[0] ?? '', 'kind' => 'directive', 'name' => '', 'args' => [], 'raw' => '',
                'stack' => array_map(static fn (array $open): string => $open['name'] . ' ' . $open['raw'], $stack),
            ];

            if (preg_match('/^(?:<{7}|={7}|>{7})(?:\s|$)/', $trimmed) === 1) {
                $issues[] = $this->issue('merge_marker', 'error', $line, 'Rest eines Versionskonflikts („' . substr($trimmed, 0, 7) . '“). Apache antwortet mit Fehler 500.', 'Zeile auskommentieren', $this->commentOut($line));
                continue;
            }

            if (preg_match('/^<\/\s*([a-z]+)\s*(>?)/i', $trimmed, $m) === 1) {
                $line['kind'] = 'close';
                $line['name'] = strtolower($m[1]);
                if ($m[2] === '') {
                    $issues[] = $this->issue('container_bracket', 'error', $line, 'Bei „' . $trimmed . '“ fehlt die schließende Klammer „>“.', '„>“ ergänzen', $this->replace($line, [$line['indent'] . rtrim($trimmed) . '>']));
                }
                $top = $stack === [] ? null : $stack[array_key_last($stack)];
                if ($top !== null && $top['name'] === $line['name']) {
                    array_pop($stack);
                    $lines[] = $line;
                    continue;
                }
                $deeper = array_filter($stack, static fn (array $open): bool => $open['name'] === $line['name']);
                if ($top !== null && $deeper !== []) {
                    // Der innerste Container wurde nicht geschlossen; der nächste Durchlauf prüft den Rest.
                    $issues[] = $this->unclosed($top, $line['from'], $physical);
                    while ($stack !== [] && array_pop($stack)['name'] !== $line['name']) {
                        continue;
                    }
                    continue;
                }
                $issues[] = $this->issue('container_stray', 'error', $line, '„' . $trimmed . '“ schließt einen Bereich, der nie geöffnet wurde. Apache antwortet mit Fehler 500.', 'Zeile auskommentieren', $this->commentOut($line));
                continue;
            }

            if (preg_match('/^<\s*([a-z]+)\b(.*)$/i', $trimmed, $m) === 1) {
                $line['kind'] = 'open';
                $line['name'] = strtolower($m[1]);
                $rest = rtrim($m[2]);
                $closed = str_ends_with($rest, '>');
                $line['raw'] = trim($closed ? substr($rest, 0, -1) : $rest);
                $line['args'] = $this->arguments($line['raw']);
                if (in_array($line['name'], self::SERVER_CONTAINERS, true)) {
                    $end = $this->findContainerEnd($physical, $from, $line['name']);
                    $issues[] = $this->issue('server_container', 'error', $line, '„<' . $m[1] . '>“ ist in einer .htaccess nicht erlaubt. Apache antwortet mit Fehler 500.', 'Abschnitt auskommentieren (Zeilen ' . $from . ' bis ' . $end . ')', [
                        'from' => $from, 'to' => $end,
                        'lines' => array_map(static fn (string $value): string => self::COMMENT_PREFIX . $value, array_slice($physical, $from - 1, $end - $from + 1)),
                    ]);
                    $skipUntil = $end;
                    continue;
                }
                if (!in_array($line['name'], self::CONTAINERS, true)) {
                    $issues[] = $this->issue('container_unknown', 'error', $line, 'Der Bereich „<' . $m[1] . '>“ ist unbekannt (Schreibfehler?).', '', null);
                }
                if (!$closed) {
                    $issues[] = $this->issue('container_bracket', 'error', $line, 'Bei „' . $trimmed . '“ fehlt die schließende Klammer „>“.', '„>“ ergänzen', $this->replace($line, [$line['indent'] . rtrim($trimmed) . '>']));
                }
                $lines[] = $line;
                $stack[] = $line;
                continue;
            }

            preg_match('/^(\S+)\s*(.*)$/s', $trimmed, $m);
            $line['name'] = strtolower($m[1]);
            $line['raw'] = $m[2] ?? '';
            $line['args'] = $this->arguments($line['raw']);
            $lines[] = $line;
        }

        if ($stack !== []) {
            // Innerster zuerst; bei mehreren offenen Bereichen folgen die übrigen im nächsten Durchlauf.
            $issues[] = $this->unclosed($stack[array_key_last($stack)], $count + 1, $physical);
        }

        return [$lines, $issues];
    }

    /**
     * Zeilen mit `Header … setifempty`, die auch LiteSpeed liest (nicht in `<IfModule !LiteSpeed>`, 4.5.1).
     *
     * @return list<int>
     */
    public function unscopedSetIfEmpty(string $content): array
    {
        $lines = [];
        foreach ($this->parse($content)[0] as $line) {
            if ($line['kind'] === 'directive' && $line['name'] === 'header' && $this->isUnscopedSetIfEmpty($line)) {
                $lines[] = $line['from'];
            }
        }

        return $lines;
    }

    /** @param Line $line */
    private function isUnscopedSetIfEmpty(array $line): bool
    {
        $args = array_map('strtolower', array_slice($line['args'], 0, 2));
        $action = in_array($args[0] ?? '', ['always', 'onsuccess'], true) ? ($args[1] ?? '') : ($args[0] ?? '');

        return $action === 'setifempty' && !in_array('ifmodule !litespeed', array_map('strtolower', $line['stack']), true);
    }

    /** Sind Zugriffe auf den ganzen Ordner gesperrt (`Require all denied` außerhalb von `<Files>`)? */
    public function deniesDirectory(string $content): bool
    {
        foreach ($this->parse($content)[0] as $line) {
            if ($line['kind'] !== 'directive' || strtolower(implode(' ', $line['args'])) !== 'all denied' || $line['name'] !== 'require') {
                continue;
            }
            if ($this->isActiveOnModernApache($line['stack'])) {
                return true;
            }
        }

        return false;
    }

    /** Sperrt eine `<FilesMatch>`-Regel alle genannten Dateinamen? */
    public function deniesFiles(string $content, array $names): bool
    {
        $patterns = [];
        foreach ($this->parse($content)[0] as $line) {
            if ($line['kind'] !== 'directive' || $line['name'] !== 'require' || strtolower(implode(' ', $line['args'])) !== 'all denied') {
                continue;
            }
            foreach ($line['stack'] as $open) {
                if (preg_match('/^filesmatch\s+(.*)$/s', $open, $m) === 1) {
                    $patterns[] = $this->arguments($m[1])[0] ?? '';
                }
            }
        }
        foreach ($names as $name) {
            foreach ($patterns as $pattern) {
                if ($pattern !== '' && @preg_match(self::delimit($pattern), $name) === 1) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    public static function delimit(string $pattern): string
    {
        return "\x01" . $pattern . "\x01";
    }

    /** Argumente wie Apache: durch Leerraum getrennt, einfache oder doppelte Anführungszeichen. @return list<string> */
    public function arguments(string $raw): array
    {
        $args = [];
        $length = strlen($raw);
        $i = 0;
        while ($i < $length) {
            while ($i < $length && ctype_space($raw[$i])) {
                $i++;
            }
            if ($i >= $length) {
                break;
            }
            $quote = $raw[$i] === '"' || $raw[$i] === "'" ? $raw[$i++] : '';
            $value = '';
            while ($i < $length) {
                $char = $raw[$i];
                if ($char === '\\' && $i + 1 < $length && ($raw[$i + 1] === $quote && $quote !== '')) {
                    $value .= $quote;
                    $i += 2;
                    continue;
                }
                if ($char === '\\' && $i + 1 < $length && $quote === '' && $raw[$i + 1] === ' ') {
                    $value .= '\\ ';
                    $i += 2;
                    continue;
                }
                if ($quote !== '' ? $char === $quote : ctype_space($char)) {
                    $i++;
                    break;
                }
                $value .= $char;
                $i++;
            }
            $args[] = $value;
        }

        return $args;
    }

    /** @return array{htaccess:array<string,string>,server:array<string,string>} */
    private static function directives(): array
    {
        if (self::$directives === null) {
            $lists = require __DIR__ . '/directives.php';
            self::$directives = array_map(static fn (array $names): array => array_combine(array_map('strtolower', $names), $names), $lists);
        }

        return self::$directives;
    }

    /** @return list<Issue> */
    private function inspectEncoding(string $content): array
    {
        $first = ['from' => 1, 'to' => 1, 'indent' => '', 'text' => ''];
        if (str_contains($content, "\0")) {
            return [$this->issue('encoding', 'error', $first, 'Die Datei ist nicht als UTF-8 oder ASCII gespeichert (vermutlich UTF-16). Der Webserver kann sie nicht lesen.', '', null)];
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            return [$this->issue('bom', 'error', $first, 'Die Datei beginnt mit einer BOM (unsichtbare Bytes mancher Editoren). Apache antwortet mit Fehler 500.', 'BOM entfernen', ['from' => 1, 'to' => 1, 'lines' => []])];
        }

        return [];
    }

    /** @return list<Issue> */
    private function inspectContainer(array $line): array
    {
        $pattern = null;
        if ($line['name'] === 'filesmatch') {
            $pattern = $line['args'][0] ?? '';
        } elseif ($line['name'] === 'files' && ($line['args'][0] ?? '') === '~') {
            $pattern = $line['args'][1] ?? '';
        }
        if ($pattern !== null && ($pattern === '' || !$this->isValidPattern($pattern))) {
            return [$this->issue('regex', 'error', $line, 'Ungültiger regulärer Ausdruck in „' . $line['text'] . '“. Apache antwortet mit Fehler 500.', '', null)];
        }

        return [];
    }

    private function inspectUnknown(array $line): array
    {
        $best = '';
        $distance = 3;
        foreach (self::directives()['htaccess'] as $known => $written) {
            $current = strlen($line['name']) < 60 ? levenshtein($line['name'], $known) : 99;
            if ($current < $distance && strlen($known) > 5) {
                $distance = $current;
                $best = $written;
            }
        }
        $word = $this->word($line);
        if ($best !== '') {
            $rest = substr($line['text'], strlen($word));
            $edit = $line['from'] === $line['to'] ? $this->replace($line, [$line['indent'] . $best . $rest]) : null;

            return $this->issue('directive_typo', 'error', $line, 'Unbekannte Direktive „' . $word . '“, gemeint ist vermutlich „' . $best . '“. Apache antwortet mit Fehler 500.', $edit !== null ? 'In „' . $best . '“ ändern' : '', $edit);
        }
        $guarded = array_filter($line['stack'], static fn (string $open): bool => str_starts_with($open, 'ifmodule '));

        return $guarded !== []
            ? $this->issue('directive_unknown', 'info', $line, 'Die Direktive „' . $word . '“ ist nicht bekannt. Sie steht in einem <IfModule>-Bereich und wirkt nur mit dem passenden Modul.', '', null)
            : $this->issue('directive_unknown', 'warning', $line, 'Die Direktive „' . $word . '“ ist nicht bekannt. Fehlt dem Server das passende Modul, antwortet er mit Fehler 500.', '', null);
    }

    /** @return list<Issue> */
    private function inspectRewrite(array $line): array
    {
        $isRule = $line['name'] === 'rewriterule';
        $label = $isRule ? 'RewriteRule' : 'RewriteCond';
        $args = $line['args'];
        if (count($args) < 2) {
            return [$this->issue('rewrite_args', 'error', $line, '„' . $label . '“ braucht mindestens zwei Angaben. Apache antwortet mit Fehler 500.', '', null)];
        }
        $issues = [];
        if (count($args) > 3) {
            $tail = implode('', array_slice($args, 2));
            if (preg_match('/^\[[^\[\]]*\]$/', $tail) === 1 && preg_match('/^(.*?)(\[[^\[\]]*\])$/s', $line['text'], $m) === 1 && $line['from'] === $line['to']) {
                $issues[] = $this->issue('rewrite_flag_space', 'error', $line, 'Leerzeichen in den Flags von „' . $label . '“. Apache antwortet mit Fehler 500.', 'Leerzeichen in den Flags entfernen', $this->replace($line, [$line['indent'] . $m[1] . preg_replace('/\s+/', '', $m[2])]));
            } else {
                $issues[] = $this->issue('rewrite_args', 'error', $line, '„' . $label . '“ hat zu viele Angaben (Leerzeichen ohne Anführungszeichen?). Apache antwortet mit Fehler 500.', '', null);
            }

            return $issues;
        }
        $flags = $args[2] ?? '';
        if ($flags !== '') {
            if (preg_match('/^\[(.*)\]$/s', $flags, $m) !== 1) {
                $plain = trim($flags, '[]');
                $known = $plain !== '' && $this->unknownFlags($plain, $isRule) === [];
                $edit = $known && $line['from'] === $line['to'] ? $this->replace($line, [$line['indent'] . substr($line['text'], 0, strlen($line['text']) - strlen($flags)) . '[' . $plain . ']']) : null;
                $issues[] = $this->issue('rewrite_flags', 'error', $line, 'Die Flags von „' . $label . '“ müssen in eckigen Klammern stehen. Apache antwortet mit Fehler 500.', $edit !== null ? 'Klammern ergänzen' : '', $edit);
            } elseif (($unknown = $this->unknownFlags($m[1], $isRule)) !== []) {
                $issues[] = $this->issue('rewrite_flags', 'error', $line, 'Unbekanntes Flag „' . implode('“, „', $unknown) . '“ bei „' . $label . '“. Apache antwortet mit Fehler 500.', '', null);
            }
        }
        $pattern = $isRule ? $args[0] : $args[1];
        $isTest = !$isRule && (preg_match('/^!?(?:-[a-zA-Z]{1,2}\b|[<>=])/', $pattern) === 1 || strtolower($args[0]) === 'expr');
        if (!$isTest && !$this->isValidPattern(ltrim($pattern, '!'))) {
            $issues[] = $this->issue('regex', 'error', $line, 'Ungültiger regulärer Ausdruck „' . $pattern . '“. Apache antwortet mit Fehler 500.', '', null);
        }

        return $issues;
    }

    /** @return list<string> */
    private function unknownFlags(string $flags, bool $isRule): array
    {
        $unknown = [];
        foreach (preg_split('/,(?![^\[]*\])/', $flags) ?: [] as $flag) {
            $name = strtolower(trim(preg_split('/[=|]/', $flag, 2)[0] ?? ''));
            if ($name !== '' && !in_array($name, $isRule ? self::RULE_FLAGS : self::COND_FLAGS, true)) {
                $unknown[] = trim($flag);
            }
        }

        return $unknown;
    }

    /** @return list<Issue> */
    private function inspectOptions(array $line): array
    {
        $signed = 0;
        foreach ($line['args'] as $arg) {
            $signed += in_array($arg[0] ?? '', ['+', '-'], true) ? 1 : 0;
            $name = strtolower(ltrim($arg, '+-'));
            if (!in_array($name, self::OPTIONS, true)) {
                return [$this->issue('options_unknown', 'error', $line, 'Unbekannte Option „' . $arg . '“. Apache antwortet mit Fehler 500.', '', null)];
            }
        }
        if ($signed > 0 && $signed < count($line['args'])) {
            $fixed = array_map(static fn (string $arg): string => in_array($arg[0], ['+', '-'], true) ? $arg : '+' . $arg, $line['args']);

            return [$this->issue('options_mixed', 'error', $line, 'Bei „Options“ stehen Angaben mit und ohne „+“ bzw. „-“ gemischt. Apache antwortet mit Fehler 500.', 'Vorzeichen ergänzen', $this->replace($line, [$line['indent'] . 'Options ' . implode(' ', $fixed)]))];
        }

        return [];
    }

    /** @return list<Issue> */
    private function inspectPhpValue(array $line, string $sapi, bool $isLiteSpeed, string $area): array
    {
        $issues = [];
        if (in_array(strtolower($line['args'][0] ?? ''), ['auto_prepend_file', 'auto_append_file'], true) && strtolower($line['args'][1] ?? 'none') !== 'none') {
            $issues[] = $this->issue('php_prepend', $area === 'uploads' ? 'error' : 'warning', $line, '„' . $line['args'][0] . '“ führt bei jedem Aufruf eine zusätzliche PHP-Datei aus. Sicherheits-Plugins nutzen das, Schadcode aber auch. Bitte prüfen: ' . ($line['args'][1] ?? ''), '', null);
        }
        foreach ($line['stack'] as $open) {
            if (preg_match('/^ifmodule\s+!?(?:mod_php\d*\.c|php\d*_module|lsapi_module|mod_lsapi\.c|litespeed)/i', $open) === 1) {
                return $issues;
            }
        }
        if ($isLiteSpeed || in_array($sapi, ['apache2handler', 'litespeed'], true)) {
            return $issues;
        }
        $certain = in_array($sapi, ['fpm-fcgi', 'cgi-fcgi'], true);
        $issues[] = $this->issue('php_value', $certain ? 'error' : 'warning', $line, '„' . $this->word($line) . '“ ist nur mit mod_php erlaubt.' . ($certain ? ' Hier läuft PHP als ' . $sapi . ', Apache antwortet mit Fehler 500.' : ' Mit PHP-FPM oder CGI antwortet Apache mit Fehler 500.') . ' Werte gehören dann in die .user.ini oder ins Kundencenter.', 'In <IfModule mod_php.c> einschließen', $this->replace($line, [
            $line['indent'] . '<IfModule mod_php.c>', $line['indent'] . '    ' . $line['text'], $line['indent'] . '</IfModule>',
        ]));

        return $issues;
    }

    /** @return list<Issue> */
    private function inspectPatternDirective(array $line): array
    {
        $index = str_starts_with($line['name'], 'setenvif') ? 1 : 0;
        if ($line['name'] === 'redirectmatch' && preg_match('/^(?:\d{3}|permanent|temp|seeother|gone)$/i', $line['args'][0] ?? '') === 1) {
            $index = 1;
        }
        $pattern = $line['args'][$index] ?? '';
        if ($pattern !== '' && $this->isValidPattern($pattern)) {
            return [];
        }

        return [$this->issue('regex', 'error', $line, 'Ungültiger oder fehlender regulärer Ausdruck bei „' . $this->word($line) . '“. Apache antwortet mit Fehler 500.', '', null)];
    }

    /** @return list<Issue> */
    private function inspectHandler(array $line, string $area): array
    {
        $raw = strtolower($line['raw']);
        if (preg_match('/php|cgi-script|lsphp|server-parsed/', $raw) !== 1) {
            return [];
        }
        if ($area === 'uploads') {
            return [$this->issue('upload_handler', 'error', $line, 'Diese Zeile lässt Code im Upload-Ordner ausführen. Das ist ein typisches Zeichen für Schadcode.', 'Zeile auskommentieren', $this->commentOut($line))];
        }
        $target = $line['name'] === 'addhandler' || $line['name'] === 'addtype' ? implode(' ', array_slice($line['args'], 1)) : implode(' ', $line['stack']);
        if (preg_match('/\b(?:jpe?g|png|gif|webp|avif|ico|svg|css|js|txt|html?)\b/i', $target) === 1) {
            return [$this->issue('image_handler', 'warning', $line, 'Diese Zeile führt Bilder oder Textdateien als Programmcode aus. Das ist unüblich und oft ein Zeichen für Schadcode. Bitte prüfen.', '', null)];
        }

        return [];
    }

    /**
     * Zugriffsregeln im Stil von Apache 2.2 ohne Ausweichregel.
     *
     * @param list<Line> $lines
     * @param list<int> $indexes
     * @return list<Issue>
     */
    private function inspectLegacyAccess(array $lines, array $indexes): array
    {
        $groups = [];
        foreach ($indexes as $index) {
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last][array_key_last($groups[$last])] === $index - 1 && $lines[$index]['stack'] === $lines[$index - 1]['stack']) {
                $groups[$last][] = $index;
            } else {
                $groups[] = [$index];
            }
        }
        $issues = [];
        foreach ($groups as $group) {
            $first = $lines[$group[0]];
            $last = $lines[$group[array_key_last($group)]];
            $rules = array_values(array_filter(array_map(static fn (int $i): string => strtolower($lines[$i]['name'] . ' ' . preg_replace('/\s+/', ' ', $lines[$i]['raw'])), $group), static fn (string $rule): bool => !str_starts_with($rule, 'order ')));
            $require = match ($rules) {
                ['deny from all'] => 'Require all denied',
                ['allow from all'] => 'Require all granted',
                default => '',
            };
            $message = 'Zugriffsregel im Stil von Apache 2.2 („' . $first['text'] . '“). Ohne das Modul mod_access_compat antwortet Apache 2.4 mit Fehler 500.';
            if ($require === '') {
                $issues[] = $this->issue('legacy_access', 'warning', $first, $message . ' Die Regel enthält Ausnahmen und muss von Hand auf „Require“ umgestellt werden.', '', null);
                continue;
            }
            $in = $first['indent'];
            $old = array_map(static fn (int $i): string => $in . '    ' . $lines[$i]['text'], $group);
            $issues[] = $this->issue('legacy_access', 'warning', $first, $message, 'Auf „' . $require . '“ mit Ausweichregel umstellen', [
                'from' => $first['from'], 'to' => $last['to'],
                'lines' => array_merge([$in . '<IfModule mod_authz_core.c>', $in . '    ' . $require, $in . '</IfModule>', $in . '<IfModule !mod_authz_core.c>'], $old, [$in . '</IfModule>']),
            ]);
        }

        return $issues;
    }

    /** @param list<string> $stack */
    private function isLegacyGuarded(array $stack): bool
    {
        foreach ($stack as $open) {
            if (preg_match('/^ifmodule\s+(?:!mod_authz_core\.c|!authz_core_module|mod_access_compat\.c|access_compat_module|!mod_authz_host\.c|mod_authz_host\.c)/i', $open) === 1
                || preg_match('/^ifversion\s+<\s*2\.4/i', $open) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Gilt eine Zeile auf Apache 2.4 für den ganzen Ordner? @param list<string> $stack */
    private function isActiveOnModernApache(array $stack): bool
    {
        foreach ($stack as $open) {
            if (preg_match('/^ifmodule\s+(?:mod_authz_core\.c|authz_core_module)/i', $open) === 1 || str_starts_with($open, 'requireall')) {
                continue;
            }

            return false;
        }

        return true;
    }

    private function isValidPattern(string $pattern): bool
    {
        return @preg_match(self::delimit($pattern), '') !== false;
    }

    /** @param list<string> $physical */
    private function unclosed(array $open, int $limit, array $physical): array
    {
        // Vor der ersten Zeile schließen, die wieder auf der Höhe der öffnenden Zeile steht, sonst vor $limit.
        $at = $limit;
        $depth = strlen(str_replace("\t", '    ', $open['indent']));
        $next = trim($physical[$open['to']] ?? '');
        $nested = $next !== '' && strlen(str_replace("\t", '    ', (string) strstr($physical[$open['to']] . "\n", $next, true))) > $depth;
        if ($nested) {
            for ($i = $open['to']; $i < $limit - 1; $i++) {
                $text = trim($physical[$i] ?? '');
                if ($text === '' || strlen(str_replace("\t", '    ', (string) strstr($physical[$i], $text, true))) > $depth) {
                    continue;
                }
                $at = $i + 1;
                break;
            }
        }
        $tag = preg_match('/^<\s*([a-z]+)/i', $open['text'], $m) === 1 ? $m[1] : ucfirst($open['name']);

        return $this->issue('container_unclosed', 'error', $open, '„' . $open['text'] . '“ wird nicht geschlossen.' . (str_starts_with($open['name'], 'if') && $open['name'] !== 'if' ? ' Fehlt das Modul, antwortet Apache mit Fehler 500; sonst gilt alles Folgende nur mit dem Modul.' : ' Apache antwortet mit Fehler 500.'), '„</' . $tag . '>“ vor Zeile ' . $at . ' einfügen', [
            'from' => $at, 'to' => $at - 1, 'lines' => [$open['indent'] . '</' . $tag . '>'],
        ]);
    }

    /** @param list<string> $physical */
    private function findContainerEnd(array $physical, int $from, string $name): int
    {
        $depth = 0;
        for ($i = $from - 1, $count = count($physical); $i < $count; $i++) {
            $text = trim($physical[$i]);
            if (preg_match('/^<\s*' . $name . '\b/i', $text) === 1) {
                $depth++;
            } elseif (preg_match('/^<\/\s*' . $name . '\b/i', $text) === 1 && --$depth === 0) {
                return $i + 1;
            }
        }

        return $from;
    }

    /** @return list<string> */
    private function physicalLines(string $content): array
    {
        return explode("\n", str_replace(["\r\n", "\r"], "\n", $content));
    }

    private function word(array $line): string
    {
        return preg_split('/\s/', $line['text'], 2)[0] ?? '';
    }

    /** @return array{from:int,to:int,lines:list<string>} */
    private function replace(array $line, array $lines): array
    {
        return ['from' => $line['from'], 'to' => $line['to'], 'lines' => $lines];
    }

    /** @return array{from:int,to:int,lines:list<string>} */
    private function commentOut(array $line): array
    {
        return $this->replace($line, [$line['indent'] . self::COMMENT_PREFIX . $line['text']]);
    }

    /** @return Issue */
    private function issue(string $code, string $severity, array $line, string $message, string $fix, ?array $edit): array
    {
        return ['code' => $code, 'severity' => $severity, 'line' => (int) $line['from'], 'message' => $message, 'fix' => $fix, 'edit' => $edit];
    }
}
