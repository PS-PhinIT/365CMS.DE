<?php
/**
 * Teil 1b der Suite `custom-fields`: `Services\FieldConditions` und `js/field-conditions.js` entscheiden gleich (V44-09, V44-10).
 */

declare(strict_types=1);

use CMS\Services\Content\CustomFields\CustomFieldSettings;
use CMS\Services\FieldConditions;

$rule = static fn (string $field, string $op, string $value = ''): array => ['field' => $field, 'op' => $op, 'value' => $value];
$when = static fn (array $rules, string $match = 'all'): array => ['match' => $match, 'rules' => $rules];
// Name => [Regeln je Feld, Werte, erwartete Sichtbarkeit]
$cases = [
    'ohne Regel' => [['a' => null], [], ['a' => true]],
    'gleich, Groß- und Kleinschreibung egal' => [['a' => $when([$rule('x', 'equals', 'ÄPFEL')])], ['x' => ' äpfel '], ['a' => true]],
    'Zahl mit Komma' => [['a' => $when([$rule('x', 'equals', '1.50')])], ['x' => '1,5'], ['a' => true]],
    'Ja/Nein' => [['a' => $when([$rule('x', 'equals', '1')]), 'b' => $when([$rule('x', 'equals', '')])], ['x' => true], ['a' => true, 'b' => false]],
    'Nein ist leer' => [['a' => $when([$rule('x', 'empty')])], ['x' => false], ['a' => true]],
    '0 ist ausgefüllt' => [['a' => $when([$rule('x', 'not_empty')])], ['x' => 0], ['a' => true]],
    'Liste' => [['a' => $when([$rule('x', 'equals', 'b')]), 'b' => $when([$rule('x', 'contains', 'b')]), 'c' => $when([$rule('x', 'contains', 'bb')]), 'd' => $when([$rule('x', 'not_equals', 'b')])], ['x' => ['a', 'b']], ['a' => true, 'b' => true, 'c' => false, 'd' => false]],
    'enthält im Text' => [['a' => $when([$rule('x', 'contains', 'mitte')]), 'b' => $when([$rule('x', 'contains', '')]), 'c' => $when([$rule('x', 'not_contains', 'fehlt')])], ['x' => 'die Mitte'], ['a' => true, 'b' => false, 'c' => true]],
    'größer und kleiner' => [['a' => $when([$rule('x', 'greater', '9')]), 'b' => $when([$rule('x', 'less', '9')]), 'c' => $when([$rule('y', 'greater', '0')])], ['x' => '10'], ['a' => true, 'b' => false, 'c' => false]],
    'Datum' => [['a' => $when([$rule('x', 'greater', '2026-02-01')])], ['x' => '2026-10-01'], ['a' => true]],
    'alle und eine' => [['a' => $when([$rule('x', 'equals', '1'), $rule('y', 'equals', '1')]), 'b' => $when([$rule('x', 'equals', '1'), $rule('y', 'equals', '1')], 'any')], ['x' => '1', 'y' => '2'], ['a' => false, 'b' => true]],
    'ausgeblendetes Feld zählt als leer' => [['b' => $when([$rule('a', 'equals', 'ja')]), 'c' => $when([$rule('b', 'not_empty')])], ['a' => 'nein', 'b' => 'steht noch da'], ['b' => false, 'c' => false]],
    'Kreis endet' => [['a' => $when([$rule('b', 'not_empty')]), 'b' => $when([$rule('a', 'not_empty')])], ['a' => 'x', 'b' => 'y'], ['a' => true, 'b' => true]],
    'unbekanntes Feld' => [['a' => $when([$rule('gibtsnicht', 'not_empty')])], [], ['a' => false]],
];

T::run('Bedingte Anzeige: Regeln in PHP', static function () use ($cases): void {
    foreach ($cases as $name => [$conditions, $values, $expected]) {
        $actual = FieldConditions::visible($conditions, $values);
        ksort($actual);
        T::same($expected, $actual, $name);
    }
});

T::run('Bedingte Anzeige: dieselben Fälle im Browser-Skript', static function () use ($cases): void {
    $node = trim((string) shell_exec('command -v node 2>/dev/null'));
    if ($node === '') {
        T::info('Node.js fehlt, Browser-Skript nicht geprüft');

        return;
    }
    $script = <<<'JS'
        const fs = require('fs');
        const window = {};
        new Function('window', fs.readFileSync(process.argv[1], 'utf8'))(window);
        const cases = JSON.parse(fs.readFileSync(0, 'utf8'));
        const result = {};
        for (const [name, [conditions, values]] of Object.entries(cases)) {
            result[name] = window.CMSFieldConditions.visible(conditions, (key) => (key in values ? values[key] : null));
        }
        process.stdout.write(JSON.stringify(result));
        JS;
    $process = proc_open([$node, '-e', $script, dirname(__DIR__, 2) . '/CMS/assets/js/field-conditions.js'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    // Leere Wertelisten müssen in JavaScript Objekte sein.
    fwrite($pipes[0], (string) json_encode(array_map(static fn (array $case): array => [(object) $case[0], (object) $case[1]], $cases)));
    fclose($pipes[0]);
    $output = json_decode((string) stream_get_contents($pipes[1]), true);
    $errors = (string) stream_get_contents($pipes[2]);
    T::same(0, proc_close($process), 'Skript läuft', substr($errors, 0, 500));
    foreach ($cases as $name => [, , $expected]) {
        $actual = $output[$name] ?? [];
        ksort($actual);
        T::same($expected, $actual, $name);
    }
});

T::run('Bedingte Anzeige: Eingaben prüfen', static function () use ($rule): void {
    T::same(null, FieldConditions::normalize(['rules' => [['field' => '', 'op' => 'equals'], ['field' => 'a', 'op' => 'eval'], 'x', ['field' => ['a'], 'op' => 'empty']]]), 'unvollständige und fremde Regeln entfallen');
    T::same(['match' => 'all', 'rules' => [$rule('a', 'empty')]], FieldConditions::normalize('{"match":"x","rules":[{"field":"a","op":"empty","value":"egal"}]}'), 'JSON, unbekannte Verknüpfung, Wert ohne Bedeutung');
    T::same(FieldConditions::MAX_RULES, count(FieldConditions::normalize(['rules' => array_fill(0, 50, $rule('a', 'empty'))])['rules']), 'Höchstzahl');
    T::same([], CustomFieldSettings::normalize('text', 'a', ['conditions' => ['rules' => [$rule('a', 'not_empty')]]])['settings'], 'Feld kann sich nicht auf sich selbst beziehen');
    T::same([], CustomFieldSettings::read('{"width":37,"step":-1,"placeholder":["x"],"sources":"post","conditions":{"rules":1}}'), 'beschädigte Angaben entfallen beim Lesen');
});
