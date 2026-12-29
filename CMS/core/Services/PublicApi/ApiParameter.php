<?php
/**
 * Eingabeparameter eines Endpunkts: Prüfung der Anfrage und Beschreibung in OpenAPI aus derselben Angabe (4.4.0, V44-04).
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiParameter
{
    /** @param list<string> $enum */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly string $description,
        public readonly string|int|bool|null $default = null,
        public readonly int $min = 1,
        public readonly int $max = 255,
        public readonly array $enum = [],
        public readonly string $pattern = '',
        public readonly bool $inPath = false,
        public readonly bool $required = false,
    ) {
    }

    /** Geprüfter Wert; fehlt er, gilt der Vorgabewert. */
    public function parse(mixed $value): string|int|bool|null
    {
        if ($value === null || $value === '') {
            if ($this->required) {
                throw ApiException::invalidRequest(sprintf('Der Parameter „%s“ fehlt.', $this->name));
            }

            return $this->default;
        }
        $invalid = ApiException::invalidRequest(sprintf('Der Parameter „%s“ ist ungültig.', $this->name));
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw $invalid;
        }
        if ($this->type === 'integer') {
            $number = preg_match('/^\d{1,10}$/D', $value) === 1 ? (int) $value : -1;

            return $number >= $this->min && $number <= $this->max ? $number : throw $invalid;
        }
        if ($this->type === 'boolean') {
            return match ($value) {
                '1', 'true' => true,
                '0', 'false' => false,
                default => throw $invalid,
            };
        }
        if ($this->type === 'datetime') {
            $pattern = '/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})?)?$/D';
            // Ein nicht kodiertes „+“ der Zeitzone kommt in der Abfrage als Leerzeichen an.
            $time = preg_match($pattern, $value = str_replace(' ', '+', $value)) === 1 ? strtotime($value) : false;

            return $time !== false && $time >= 0 ? $time : throw $invalid;
        }
        $length = mb_strlen($value);
        if ($length < $this->min || $length > $this->max || ($this->enum !== [] && !in_array($value, $this->enum, true))
            || ($this->pattern !== '' && preg_match('/' . $this->pattern . '/D', $value) !== 1)) {
            throw $invalid;
        }

        return $value;
    }

    /** @return array<string, mixed> Parameter-Objekt für OpenAPI */
    public function describe(): array
    {
        $schema = match ($this->type) {
            'integer' => ['type' => 'integer', 'minimum' => $this->min, 'maximum' => $this->max],
            'boolean' => ['type' => 'boolean'],
            'datetime' => ['type' => 'string', 'format' => 'date-time'],
            default => ['type' => 'string'] + ($this->enum !== [] ? ['enum' => $this->enum] : ['minLength' => $this->min, 'maxLength' => $this->max])
                + ($this->pattern !== '' ? ['pattern' => $this->pattern] : []),
        };
        if ($this->default !== null) {
            $schema['default'] = $this->default;
        }

        return ['name' => $this->name, 'in' => $this->inPath ? 'path' : 'query', 'required' => $this->inPath || $this->required, 'description' => $this->description, 'schema' => $schema];
    }
}
