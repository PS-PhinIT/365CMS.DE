<?php
/**
 * Wertet Rewrite-Regeln einer `.htaccess` oder `web.config` für einzelne Pfade aus (4.3.8).
 *
 * Damit prüft das CMS, ob ein Pfad gesperrt ist oder bei `index.php` landet, unabhängig davon, wie die Regel geschrieben ist.
 * Regeln mit Bedingungen, die sich ohne echte Anfrage nicht beurteilen lassen, zählen nicht.
 *
 * @package CMSv2\Core\Services\WebServer
 */

declare(strict_types=1);

namespace CMS\Services\WebServer;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type Rule array{pattern:string,negate:bool,nocase:bool,conditions:list<array{test:string,value:string}>,action:string,target:string,last:bool,source:string}
 */
final class RewriteRuleSet
{
    /** @param list<Rule> $rules */
    private function __construct(private readonly array $rules)
    {
    }

    public static function fromHtaccess(string $content, HtaccessInspector $inspector): self
    {
        $rules = [];
        $conditions = [];
        $source = [];
        $engine = false;
        foreach ($inspector->parse($content)[0] as $line) {
            if ($line['kind'] !== 'directive' || !self::isActive($line['stack'])) {
                continue;
            }
            if ($line['name'] === 'rewriteengine') {
                $engine = strtolower($line['args'][0] ?? '') === 'on';
            } elseif ($line['name'] === 'rewritecond') {
                $conditions[] = ['test' => $line['args'][0] ?? '', 'value' => $line['args'][1] ?? ''];
                $source[] = $line['text'];
            } elseif ($line['name'] === 'rewriterule' && count($line['args']) >= 2) {
                $flags = array_map(static fn (string $flag): string => strtolower(trim(explode('=', $flag, 2)[0])), explode(',', trim($line['args'][2] ?? '', '[]')));
                $target = $line['args'][1];
                $status = preg_match('/\bR=(\d{3})/i', $line['args'][2] ?? '', $m) === 1 ? (int) $m[1] : 0;
                $rules[] = [
                    'pattern' => ltrim($line['args'][0], '!'),
                    'negate' => str_starts_with($line['args'][0], '!'),
                    'nocase' => array_intersect(['nc', 'nocase'], $flags) !== [],
                    'conditions' => $conditions,
                    'action' => match (true) {
                        array_intersect(['f', 'forbidden', 'g', 'gone'], $flags) !== [] || $status === 404 => 'deny',
                        $target === '-' => 'pass',
                        array_intersect(['r', 'redirect'], $flags) !== [] => 'redirect',
                        default => 'rewrite',
                    },
                    'target' => $target,
                    'last' => array_intersect(['l', 'last', 'end'], $flags) !== [],
                    'source' => implode("\n", array_merge($source, [$line['text']])),
                ];
                $conditions = [];
                $source = [];
            }
        }

        return new self($engine ? $rules : []);
    }

    /** Regeln einer `web.config` (IIS URL Rewrite); null bei ungültigem XML. */
    public static function fromWebConfig(\DOMDocument $document): self
    {
        $rules = [];
        $xpath = new \DOMXPath($document);
        foreach ($xpath->query('/configuration/system.webServer/rewrite/rules/rule') ?: [] as $rule) {
            if (!$rule instanceof \DOMElement || strtolower($rule->getAttribute('enabled')) === 'false') {
                continue;
            }
            $match = $xpath->query('match', $rule)?->item(0);
            $action = $xpath->query('action', $rule)?->item(0);
            if (!$match instanceof \DOMElement || !$action instanceof \DOMElement) {
                continue;
            }
            $conditions = [];
            foreach ($xpath->query('conditions/add', $rule) ?: [] as $condition) {
                if ($condition instanceof \DOMElement) {
                    $type = ['isfile' => '-f', 'isdirectory' => '-d'][strtolower($condition->getAttribute('matchType'))] ?? '?';
                    $conditions[] = ['test' => $condition->getAttribute('input') === '{REQUEST_FILENAME}' ? '%{REQUEST_FILENAME}' : '?', 'value' => (strtolower($condition->getAttribute('negate')) === 'true' ? '!' : '') . $type];
                }
            }
            $type = strtolower($action->getAttribute('type'));
            $rules[] = [
                'pattern' => $match->getAttribute('url'),
                'negate' => strtolower($match->getAttribute('negate')) === 'true',
                'nocase' => strtolower($match->getAttribute('ignoreCase')) !== 'false',
                'conditions' => $conditions,
                'action' => ['customresponse' => 'deny', 'abortrequest' => 'deny', 'none' => 'pass', 'redirect' => 'redirect'][$type] ?? 'rewrite',
                'target' => $action->getAttribute('url'),
                'last' => strtolower($rule->getAttribute('stopProcessing')) === 'true',
                'source' => $rule->getAttribute('name'),
            ];
        }

        return new self($rules);
    }

    /** @return list<Rule> */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * Ergebnis für einen Pfad ohne führenden Schrägstrich.
     *
     * @param bool $exists Gilt der Pfad als vorhandene Datei?
     * @return array{action:string,target:string,rule:int|null} action: deny, rewrite, redirect oder pass
     */
    public function evaluate(string $path, bool $exists = true): array
    {
        foreach ($this->rules as $index => $rule) {
            $matched = @preg_match(HtaccessInspector::delimit($rule['pattern']) . ($rule['nocase'] ? 'i' : ''), $path) === 1;
            if ($matched === $rule['negate'] || !$this->conditionsHold($rule['conditions'], $exists)) {
                continue;
            }
            if ($rule['action'] !== 'pass') {
                return ['action' => $rule['action'], 'target' => $rule['target'], 'rule' => $index];
            }
            if ($rule['last']) {
                return ['action' => 'pass', 'target' => '-', 'rule' => $index];
            }
        }

        return ['action' => 'pass', 'target' => '', 'rule' => null];
    }

    public function denies(string $path): bool
    {
        return $this->evaluate($path)['action'] === 'deny';
    }

    public function routesToIndex(string $path, bool $exists = false): bool
    {
        $result = $this->evaluate($path, $exists);

        return $result['action'] === 'rewrite' && preg_match('#(?:^|/)index\.php(?:$|[?/])#', $result['target']) === 1;
    }

    /** @param list<array{test:string,value:string}> $conditions */
    private function conditionsHold(array $conditions, bool $exists): bool
    {
        foreach ($conditions as $condition) {
            $holds = match (true) {
                $condition['test'] !== '%{REQUEST_FILENAME}' => false,
                $condition['value'] === '-f' => $exists,
                $condition['value'] === '!-f' => !$exists,
                $condition['value'] === '-d' => false,
                $condition['value'] === '!-d' => true,
                default => false,
            };
            if (!$holds) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $stack */
    private static function isActive(array $stack): bool
    {
        foreach ($stack as $open) {
            if (preg_match('/^ifmodule\s+(?:mod_rewrite\.c|rewrite_module|litespeed)/i', $open) !== 1) {
                return false;
            }
        }

        return true;
    }
}
