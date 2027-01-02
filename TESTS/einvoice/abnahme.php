<?php
/**
 * Abnahme der E-Rechnung: prüft alle Muster unter fixtures/ mit dem KoSIT-Prüfer und den amtlichen Regeln (4.6.0). Nicht Teil von
 * run-all.php, weil Java und die Prüfwerkzeuge nötig sind. Nichts geht ins Internet.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/einvoice/abnahme.php <Werkzeugordner> [--mustang]
 * --mustang prüft zusätzlich jedes Muster mit Mustang (einige Minuten).
 * Werkzeuge, Versionen und Bezug: README.md und werkzeuge.json in diesem Ordner.
 *
 * Exit-Code 0 = jedes Muster besteht und jede Gegenprobe scheitert an der erwarteten Regel, 1 = Abweichung, 2 = Werkzeug fehlt.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/lib/TestRunner.php';

use CMS\Services\Payments\EInvoice\CiiBuilder;
use CMS\Services\Payments\EInvoice\EInvoiceProfile;

/** CEN-Regeln: 1.3.16 gehört zur Prüfkonfiguration der XRechnung vom 31.08.2026, 1.3.17 ist der neueste Stand. */
const ABN_CEN = ['1.3.16', '1.3.17'];

/**
 * Einzige hingenommene Warnung: ZUGFeRD 2.6 bemängelt das leere ApplicableHeaderTradeDelivery. Das CII-Schema verlangt dieses Element, ein
 * Lieferdatum gibt es bei einem Leistungszeitraum nicht. Die Regeln der XRechnung nehmen es ausdrücklich aus.
 */
const ABN_ALLOWED = ['PEPPOL-EN16931-R008', 'ApplicableHeaderTradeDelivery'];

function abnStop(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(2);
}

/** @return array{0: int, 1: string} Exit-Code und Ausgabe */
function abnRun(string ...$command): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

/** @return list<array{id: string, flag: string, location: string}> verletzte Regeln eines Berichts, Schemafehler als `schema` */
function abnFindings(string $report): array
{
    $dom = new DOMDocument();
    if (!is_file($report) || !$dom->load($report, LIBXML_NONET | LIBXML_PARSEHUGE)) {
        return [['id' => 'kein Bericht', 'flag' => 'fatal', 'location' => '']];
    }
    $xpath = new DOMXPath($dom);
    $findings = [];
    if ($xpath->query('//*[local-name() = "validationResultsSchematron"]')->length !== 2) {
        $findings[] = ['id' => 'schema', 'flag' => 'fatal', 'location' => ''];
    }
    foreach ($xpath->query('//*[local-name() = "xmlSyntaxError"]') as $ignored) {
        $findings[] = ['id' => 'schema', 'flag' => 'fatal', 'location' => ''];
    }
    foreach ($xpath->query('//*[local-name() = "failed-assert"]') as $node) {
        $findings[] = ['id' => $node->getAttribute('id'), 'flag' => $node->getAttribute('flag') ?: 'fatal', 'location' => $node->getAttribute('location')];
    }

    return $findings;
}

/** @param list<array{id: string, flag: string, location: string}> $findings */
function abnText(array $findings): string
{
    return implode(', ', array_unique(array_map(static fn (array $f): string => $f['id'] . ' (' . $f['flag'] . ')', $findings)));
}

/** @return list<float> Bruttobeträge mit den größten Rundungsabweichungen, dazu Stichproben über den ganzen Bereich */
function abnAmounts(float $rate): array
{
    $worst = [];
    for ($cents = 100; $cents <= 100000; $cents++) {
        $gross = $cents / 100;
        $net = round($gross / (1 + $rate / 100), 2);
        $worst[$cents] = abs(round($gross - $net, 2) - $net * $rate / 100);
    }
    arsort($worst);
    $picked = array_slice(array_keys($worst), 0, 60);
    for ($cents = 100; $cents <= 100000; $cents += 2497) {
        $picked[] = $cents;
    }
    $picked[] = 100000;

    return array_map(static fn (int $cents): float => $cents / 100, array_values(array_unique($picked)));
}

// ── Werkzeuge ──
$folder = (string) ($argv[1] ?? '');
if ($folder === '' || !is_dir($folder)) {
    abnStop('Aufruf: php TESTS/einvoice/abnahme.php <Werkzeugordner>');
}
$found = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
    $found[$file->getFilename()] ??= $file->getPathname();
}
$tools = [];
foreach ((array) json_decode((string) file_get_contents(__DIR__ . '/werkzeuge.json'), true, 8, JSON_THROW_ON_ERROR) as $name => $tool) {
    if (!isset($found[$name])) {
        if (empty($tool['freiwillig'])) {
            abnStop('Werkzeug fehlt: ' . $name . ' – Bezug: ' . $tool['quelle']);
        }
        continue;
    }
    if (hash_file('sha256', $found[$name]) !== $tool['sha256']) {
        abnStop('Prüfsumme falsch: ' . $name);
    }
    $tools[$name] = $found[$name];
}
[$code, $java] = abnRun('java', '-version');
if ($code !== 0) {
    abnStop('Java fehlt.');
}

$work = sys_get_temp_dir() . '/365cms-einvoice-' . bin2hex(random_bytes(6));
register_shutdown_function(static function () use ($work): void {
    if (!is_dir($work)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($work);
});

$extract = static function (string $jar, string $entry) use ($tools): string {
    $zip = new ZipArchive();
    $content = $zip->open($tools[$jar], ZipArchive::RDONLY) === true ? $zip->getFromName($entry) : false;
    if ($content === false) {
        abnStop('In ' . $jar . ' fehlt ' . $entry);
    }

    return $content;
};

// Das Schema im Projekt ist die unveränderte Fassung aus dem Paket.
T::run('Schema', static function () use ($extract): void {
    $different = [];
    $count = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/schema/d16b', FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(__DIR__ . '/schema/')));
        if ($extract('ph-cii-d16b-10.1.0.jar', 'external/schemas/' . $relative) !== file_get_contents($file->getPathname())) {
            $different[] = $relative;
        }
        $count++;
    }
    T::same([], $different, 'CII-Schema D16B unverändert (' . $count . ' Dateien)');
});

// ── Eingaben: Muster, Gegenproben, Rundungsreihe ──
mkdir($work . '/in', 0700, true);
$valid = [];
$schema = [];
foreach (EInvoiceProfile::FORMATS as $format) {
    foreach (glob(__DIR__ . '/fixtures/' . $format . '/*.xml') ?: [] as $file) {
        $valid[$format . '--' . basename($file, '.xml')] = (string) file_get_contents($file);
    }
    foreach ([7.0, 19.0] as $rate) {
        foreach (abnAmounts($rate) as $gross) {
            $net = round($gross / (1 + $rate / 100), 2);
            $valid[sprintf('%s--rundung-%d-%s', $format, $rate, str_replace('.', '_', number_format($gross, 2, '.', '')))]
                = CiiBuilder::build(einvSnapshot($net, round($gross - $net, 2), $rate), $format);
        }
    }
}
$invalid = [];
foreach (array_keys(einvCounterSamples()) as $name) {
    $invalid['ungueltig--' . $name] = (string) file_get_contents(__DIR__ . '/fixtures/ungueltig/' . $name . '.xml');
}
foreach ($valid + $invalid as $name => $xml) {
    file_put_contents($work . '/in/' . $name . '.xml', $xml);
}

// ── KoSIT-Prüfer ──
foreach (ABN_CEN as $cen) {
    T::run('KoSIT-Prüfer 1.6.3, CEN-Regeln ' . $cen . ', XRechnung-Regeln 2.6.0, ZUGFeRD-Regeln 2.6', static function () use ($cen, $work, $tools, $extract, $valid, $invalid): void {
        $repository = $work . '/regeln-' . $cen;
        $out = $work . '/berichte-' . $cen;
        mkdir($repository);
        mkdir($out);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/schema/d16b', FilesystemIterator::SKIP_DOTS)) as $file) {
            $target = $repository . '/' . substr($file->getPathname(), strlen(__DIR__ . '/schema/'));
            is_dir(dirname($target)) || mkdir(dirname($target), 0700, true);
            copy($file->getPathname(), $target);
        }
        copy(__DIR__ . '/kosit/report.xsl', $repository . '/report.xsl');
        file_put_contents($repository . '/en16931.xslt', $extract('phive-rules-en16931-5.1.4.jar', 'external/schematron/' . $cen . '/cii/EN16931-CII-validation.xslt'));
        file_put_contents($repository . '/xrechnung.xslt', $extract('phive-rules-xrechnung-5.1.4.jar', 'external/schematron/3.0.2/XRechnung-CII-validation.xslt'));
        file_put_contents($repository . '/zugferd.xslt', $extract('phive-rules-zugferd-5.1.4.jar', 'external/schematron/2.6/FACTUR-X_EN16931.xslt'));
        file_put_contents($repository . '/FACTUR-X_EN16931_codedb.xml', $extract('phive-rules-zugferd-5.1.4.jar', 'external/schematron/2.6/FACTUR-X_EN16931_codedb.xml'));

        [, $output] = abnRun('java', '-jar', $tools['validator-1.6.3-standalone.jar'], '-s', __DIR__ . '/kosit/scenarios.xml', '-r', $repository, '-o', $out, $work . '/in');
        // Eigenes Urteil des Prüfers: abgelehnt sind genau die Gegenproben, an denen eine Regel der Stufe „Fehler“ hängt.
        preg_match('/Acceptable:\s*(\d+)\s*Rejected:\s*(\d+)/', $output, $m);
        $warningOnly = 0;
        foreach ($invalid as $name => $ignored) {
            $fatal = array_filter(abnFindings($out . '/' . $name . '-report.xml'), static fn (array $f): bool => !in_array($f['flag'], ['warning', 'information'], true));
            $warningOnly += $fatal === [] ? 1 : 0;
        }
        T::same([count($valid) + $warningOnly, count($invalid) - $warningOnly], [(int) ($m[1] ?? -1), (int) ($m[2] ?? -1)], 'Urteil des Prüfers: Muster angenommen, Gegenproben abgelehnt (' . $warningOnly . ' davon nur mit Warnung)');

        $rounding = ['zugferd' => 0, 'xrechnung' => 0];
        $allowed = 0;
        foreach ($valid as $name => $ignored) {
            $findings = [];
            foreach (abnFindings($out . '/' . $name . '-report.xml') as $finding) {
                if ($finding['id'] === ABN_ALLOWED[0] && $finding['flag'] === 'warning' && str_contains($finding['location'], ABN_ALLOWED[1]) && str_starts_with($name, 'zugferd--')) {
                    $allowed++;
                    continue;
                }
                $findings[] = $finding;
            }
            if (str_contains($name, '--rundung-') && $findings === []) {
                $rounding[strstr($name, '--', true)]++;
                continue;
            }
            T::same('', abnText($findings), $name);
        }
        T::check(min($rounding) > 0, 'Rundungsreihe ohne Befund: ' . $rounding['zugferd'] . ' Beträge ZUGFeRD, ' . $rounding['xrechnung'] . ' XRechnung');
        echo '  Hingenommene Warnung ' . implode(' an ', ABN_ALLOWED) . ': ' . $allowed . ' Dateien' . PHP_EOL;

        foreach (einvCounterSamples() as $name => $sample) {
            $findings = abnFindings($out . '/ungueltig--' . $name . '-report.xml');
            T::check(in_array($sample[4], array_column($findings, 'id'), true), 'Gegenprobe ' . $name . ' scheitert an ' . $sample[4], abnText($findings));
        }
    });
}

// ── Schema des Profils EN 16931 aus ZUGFeRD 2.6 (enger als D16B) ──
T::run('Profilschema ZUGFeRD 2.6', static function () use ($work, $extract, $valid): void {
    $folder = 'external/schemas/2.6/en16931/';
    mkdir($work . '/profil');
    $part = 'FACTUR-X_EN16931_urn_un_unece_uncefact_data_standard_';
    foreach (['FACTUR-X_EN16931.xsd', $part . 'QualifiedDataType_100.xsd', $part . 'ReusableAggregateBusinessInformationEntity_100.xsd', $part . 'UnqualifiedDataType_100.xsd'] as $file) {
        file_put_contents($work . '/profil/' . $file, $extract('phive-rules-zugferd-5.1.4.jar', $folder . $file));
    }
    foreach ($valid as $name => $xml) {
        if (!str_contains($name, '--rundung-')) {
            T::same([], einvSchemaErrors($xml, $work . '/profil/FACTUR-X_EN16931.xsd'), $name);
        }
    }
});

// ── Gegenprobe mit Mustang: eigene Rechenprüfung zu den Regeln von ZUGFeRD 2.6 ──
if (in_array('--mustang', $argv, true)) {
    isset($tools['Mustang-CLI-2.27.0.jar']) || abnStop('Werkzeug fehlt: Mustang-CLI-2.27.0.jar');
    T::run('Mustang 2.27.0', static function () use ($work, $tools, $valid): void {
        $warnings = [];
        foreach ($valid as $name => $ignored) {
            if (str_contains($name, '--rundung-')) {
                continue;
            }
            [, $output] = abnRun('java', '-jar', $tools['Mustang-CLI-2.27.0.jar'], '--action', 'validate', '--source', $work . '/in/' . $name . '.xml', '--no-notices');
            preg_match_all('/<(error|warning) type="[^>]*>([^<]*)/', $output, $messages, PREG_SET_ORDER);
            $errors = [];
            foreach ($messages as [, $kind, $text]) {
                if ($kind === 'error') {
                    $errors[] = $text;
                } else {
                    $warnings[strtok(trim($text), ':]')][] = $name;
                }
            }
            T::check($errors === [] && preg_match('/<summary status="valid"\/>\s*<\/validation>/', $output) === 1, $name, $errors !== [] ? implode(' | ', array_slice($errors, 0, 3)) : substr($output, -300));
        }
        foreach ($warnings as $text => $names) {
            echo '  Warnung ' . $text . ': ' . count($names) . ' Muster' . (count($names) < 8 ? ' (' . implode(', ', $names) . ')' : '') . PHP_EOL;
        }
    });
} else {
    echo PHP_EOL . '== Mustang: nicht ausgeführt (--mustang)' . PHP_EOL;
}

T::finish();
