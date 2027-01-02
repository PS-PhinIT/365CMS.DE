<?php
/** Gemeinsamer Anfang für run.php, muster.php und abnahme.php: Autoloader des Cores und die Lagen. */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
date_default_timezone_set('Europe/Berlin');

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'CMS\\') && is_file($file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php')) {
        require $file;
    }
});

require_once __DIR__ . '/cases.php';

/**
 * Prüft ein XML gegen ein Schema, ohne Zugriff aufs Netz.
 *
 * @return list<string> Fehler, leer bei gültigem XML
 */
function einvSchemaErrors(string $xml, string $schema): array
{
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $dom = new DOMDocument();
    $errors = [];
    if (!$dom->loadXML($xml, LIBXML_NONET) || !$dom->schemaValidate($schema)) {
        foreach (libxml_get_errors() as $error) {
            $errors[] = trim($error->message);
        }
        $errors = $errors !== [] ? $errors : ['nicht lesbar'];
    }
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return $errors;
}

const EINV_SCHEMA = __DIR__ . '/schema/d16b/data/standard/CrossIndustryInvoice_100pD16B.xsd';
