<?php

declare(strict_types=1);

namespace App\Mcp\Schema;

use DateTimeImmutable;

/**
 * A small JSON Schema validator covering the draft 2020-12 keywords this server's
 * tool schemas actually use.
 *
 * Why not a library: the tool schemas are hand-written and deliberately narrow,
 * the error messages need to read well enough for a language model to correct
 * itself from them, and vendoring a full validator to check eight flat argument
 * objects would be more code than this. Unsupported keywords are ignored rather
 * than silently passing, and `assertSupported()` guards against typos in schemas.
 */
final class SchemaValidator
{
    private const SUPPORTED_KEYWORDS = [
        'type', 'properties', 'required', 'additionalProperties', 'items', 'enum', 'const',
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
        'minLength', 'maxLength', 'pattern', 'format',
        'minItems', 'maxItems', 'uniqueItems',
        'default', 'description', 'title', 'examples', '$schema',
    ];

    /**
     * Validate a value against a schema.
     *
     * @param  array<string, mixed>  $schema
     * @return list<string> human-readable errors, empty when the value is valid
     */
    public function validate(array $schema, mixed $value, string $path = ''): array
    {
        $errors = [];
        $label = $path === '' ? 'value' : $path;

        if (isset($schema['type']) && ! $this->matchesType($schema['type'], $value)) {
            $expected = implode('|', (array) $schema['type']);

            return [sprintf('%s: expected %s, got %s.', $label, $expected, $this->describe($value))];
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $errors[] = sprintf(
                '%s: must be one of %s.',
                $label,
                implode(', ', array_map(static fn ($v): string => json_encode($v) ?: '?', $schema['enum'])),
            );
        }

        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = sprintf('%s: must be %s.', $label, json_encode($schema['const']) ?: '?');
        }

        if (is_string($value)) {
            $errors = [...$errors, ...$this->validateString($schema, $value, $label)];
        }

        if (is_int($value) || is_float($value)) {
            $errors = [...$errors, ...$this->validateNumber($schema, $value, $label)];
        }

        if (is_array($value) && array_is_list($value)) {
            $errors = [...$errors, ...$this->validateArray($schema, $value, $path, $label)];
        }

        if (is_array($value) && ! array_is_list($value)) {
            $errors = [...$errors, ...$this->validateObject($schema, $value, $path, $label)];
        }

        // An object schema applied to an empty PHP array: `[]` is ambiguous in PHP,
        // so treat it as an empty object when the schema expects one.
        if ($value === [] && ($schema['type'] ?? null) === 'object') {
            $errors = [...$errors, ...$this->validateObject($schema, [], $path, $label)];
        }

        return array_values(array_unique($errors));
    }

    /**
     * Fill in `default` values for absent properties, one level deep, which is all
     * the tool schemas need.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    public function applyDefaults(array $schema, array $value): array
    {
        foreach (($schema['properties'] ?? []) as $name => $property) {
            if (is_array($property) && array_key_exists('default', $property) && ! array_key_exists($name, $value)) {
                $value[$name] = $property['default'];
            }
        }

        return $value;
    }

    /**
     * Guard against typos in hand-written schemas: a keyword this validator does
     * not implement would otherwise be silently ignored, which is how a schema
     * ends up not enforcing what its author thought it did.
     *
     * @param  array<string, mixed>  $schema
     * @return list<string> unsupported keywords found anywhere in the schema
     */
    public function unsupportedKeywords(array $schema): array
    {
        $found = [];

        foreach ($schema as $keyword => $value) {
            if (! in_array($keyword, self::SUPPORTED_KEYWORDS, true)) {
                $found[] = $keyword;
            }
        }

        foreach (($schema['properties'] ?? []) as $property) {
            if (is_array($property)) {
                $found = [...$found, ...$this->unsupportedKeywords($property)];
            }
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            $found = [...$found, ...$this->unsupportedKeywords($schema['items'])];
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function validateString(array $schema, string $value, string $label): array
    {
        $errors = [];

        if (isset($schema['minLength']) && mb_strlen($value) < (int) $schema['minLength']) {
            $errors[] = sprintf('%s: must be at least %d characters.', $label, (int) $schema['minLength']);
        }

        if (isset($schema['maxLength']) && mb_strlen($value) > (int) $schema['maxLength']) {
            $errors[] = sprintf('%s: must be at most %d characters.', $label, (int) $schema['maxLength']);
        }

        if (isset($schema['pattern']) && @preg_match('/'.str_replace('/', '\/', (string) $schema['pattern']).'/u', $value) !== 1) {
            $errors[] = sprintf('%s: must match the pattern %s.', $label, (string) $schema['pattern']);
        }

        if (isset($schema['format'])) {
            $error = $this->validateFormat((string) $schema['format'], $value, $label);

            if ($error !== null) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    private function validateFormat(string $format, string $value, string $label): ?string
    {
        return match ($format) {
            'date' => $this->isDate($value, 'Y-m-d')
                ? null
                : sprintf('%s: must be a date in YYYY-MM-DD format.', $label),
            'date-time' => strtotime($value) !== false
                ? null
                : sprintf('%s: must be an ISO-8601 date-time.', $label),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false
                ? null
                : sprintf('%s: must be a valid email address.', $label),
            default => null,
        };
    }

    private function isDate(string $value, string $format): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!'.$format, $value);

        return $parsed !== false && $parsed->format($format) === $value;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function validateNumber(array $schema, int|float $value, string $label): array
    {
        $errors = [];

        if (isset($schema['minimum']) && $value < $schema['minimum']) {
            $errors[] = sprintf('%s: must be greater than or equal to %s.', $label, $schema['minimum']);
        }

        if (isset($schema['maximum']) && $value > $schema['maximum']) {
            $errors[] = sprintf('%s: must be less than or equal to %s.', $label, $schema['maximum']);
        }

        if (isset($schema['exclusiveMinimum']) && $value <= $schema['exclusiveMinimum']) {
            $errors[] = sprintf('%s: must be greater than %s.', $label, $schema['exclusiveMinimum']);
        }

        if (isset($schema['exclusiveMaximum']) && $value >= $schema['exclusiveMaximum']) {
            $errors[] = sprintf('%s: must be less than %s.', $label, $schema['exclusiveMaximum']);
        }

        if (isset($schema['multipleOf']) && $schema['multipleOf'] > 0) {
            $remainder = fmod((float) $value, (float) $schema['multipleOf']);

            if (abs($remainder) > 1e-9) {
                $errors[] = sprintf('%s: must be a multiple of %s.', $label, $schema['multipleOf']);
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<mixed>  $value
     * @return list<string>
     */
    private function validateArray(array $schema, array $value, string $path, string $label): array
    {
        $errors = [];

        if (isset($schema['minItems']) && count($value) < (int) $schema['minItems']) {
            $errors[] = sprintf('%s: must contain at least %d item(s).', $label, (int) $schema['minItems']);
        }

        if (isset($schema['maxItems']) && count($value) > (int) $schema['maxItems']) {
            $errors[] = sprintf('%s: must contain at most %d item(s).', $label, (int) $schema['maxItems']);
        }

        if (($schema['uniqueItems'] ?? false) === true) {
            $seen = [];

            foreach ($value as $item) {
                $key = json_encode($item);

                if (isset($seen[$key])) {
                    $errors[] = sprintf('%s: items must be unique.', $label);
                    break;
                }

                $seen[$key] = true;
            }
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            foreach ($value as $index => $item) {
                $errors = [...$errors, ...$this->validate($schema['items'], $item, $path.'['.$index.']')];
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $value
     * @return list<string>
     */
    private function validateObject(array $schema, array $value, string $path, string $label): array
    {
        $errors = [];
        $properties = $schema['properties'] ?? [];

        foreach (($schema['required'] ?? []) as $required) {
            if (! array_key_exists($required, $value)) {
                $errors[] = sprintf('%s: missing required property "%s".', $label, $required);
            }
        }

        if (($schema['additionalProperties'] ?? true) === false) {
            $unknown = array_diff(array_keys($value), array_keys($properties));

            foreach ($unknown as $name) {
                $errors[] = sprintf(
                    '%s: unknown property "%s". Allowed: %s.',
                    $label,
                    $name,
                    implode(', ', array_keys($properties)) ?: '(none)',
                );
            }
        }

        foreach ($properties as $name => $property) {
            if (! array_key_exists($name, $value) || ! is_array($property)) {
                continue;
            }

            $errors = [...$errors, ...$this->validate(
                $property,
                $value[$name],
                $path === '' ? $name : $path.'.'.$name,
            )];
        }

        return $errors;
    }

    /**
     * @param  string|list<string>  $type
     */
    private function matchesType(string|array $type, mixed $value): bool
    {
        foreach ((array) $type as $candidate) {
            $matches = match ($candidate) {
                'string' => is_string($value),
                // JSON has one number type; a whole float such as 3.0 is a valid integer.
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value) && (! array_is_list($value) || $value === []),
                'null' => $value === null,
                default => false,
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    private function describe(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => array_is_list($value) ? 'array' : 'object',
            default => get_debug_type($value),
        };
    }
}
