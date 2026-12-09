<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

use MohamedFayez\AiAssistant\Execution\Exceptions\InvalidArguments;

/**
 * Validates model-supplied arguments against a tool's input schema before
 * anything touches the router. Deliberately supports only the schema subset
 * SchemaBuilder emits: an object with `properties`, `required` and
 * additionalProperties:false; scalar types integer / number / boolean / string;
 * `maxLength` and `pattern`.
 */
final class ArgumentValidator
{
    public const DEFAULT_MAX_LENGTH = 1000;

    private const CONTROL_CHARS = '/[\x00-\x1F\x7F]/';

    /**
     * @param  array<string, mixed>  $schema
     * @param  mixed  $args
     * @param  list<string>  $pathParams  Route parameters: exempt from the credential-name rule (a route may legitimately have `{token}`).
     * @return array<string, int|float|bool|string> The arguments with integers/numbers normalized to PHP numbers.
     *
     * @throws InvalidArguments
     */
    public function validate(array $schema, $args, array $pathParams = []): array
    {
        if (! is_array($args) || ($args !== [] && array_keys($args) === range(0, count($args) - 1))) {
            throw new InvalidArguments('Arguments must be a JSON object.');
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

        foreach (array_keys($args) as $key) {
            if (! is_string($key) || ! array_key_exists($key, $properties)) {
                throw new InvalidArguments('Unknown argument "'.$this->label($key).'".');
            }
        }

        // Defence in depth: credential-like names are never accepted as query arguments.
        foreach (array_keys($args) as $key) {
            if (! in_array($key, $pathParams, true) && (str_starts_with((string) $key, '_') || Redactor::isCredentialName((string) $key))) {
                throw new InvalidArguments('Unknown argument "'.$this->label($key).'".');
            }
        }

        foreach ((array) ($schema['required'] ?? []) as $name) {
            if (! array_key_exists($name, $args)) {
                throw new InvalidArguments('Missing required argument "'.$this->label($name).'".');
            }
        }

        $clean = [];
        foreach ($args as $name => $value) {
            $clean[$name] = $this->value((string) $name, $value, (array) $properties[$name]);
        }

        return $clean;
    }

    /**
     * @param  mixed  $value
     * @param  array<string, mixed>  $spec
     * @return int|float|bool|string
     */
    private function value(string $name, $value, array $spec)
    {
        if (! is_scalar($value)) {
            throw $this->invalid($name, 'must be a scalar value');
        }

        $type = (string) ($spec['type'] ?? 'string');

        switch ($type) {
            case 'integer':
                $normalized = $this->integer($name, $value);
                break;
            case 'number':
                $normalized = $this->number($name, $value);
                break;
            case 'boolean':
                if (! is_bool($value)) {
                    throw $this->invalid($name, 'must be a boolean');
                }
                $normalized = $value;
                break;
            case 'string':
                $normalized = $this->string($name, $value, $spec);
                break;
            default:
                throw $this->invalid($name, 'has an unsupported type');
        }

        if (isset($spec['pattern']) && is_string($spec['pattern'])) {
            $this->pattern($name, $this->stringForm($normalized), $spec['pattern']);
        }

        return $normalized;
    }

    /**
     * @param  mixed  $value
     */
    private function integer(string $name, $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?[0-9]+\z/D', $value) === 1) {
            $int = (int) $value;

            // Reject overflow and non-canonical forms such as "007" or "-0".
            if ((string) $int === $value) {
                return $int;
            }
        }

        throw $this->invalid($name, 'must be an integer');
    }

    /**
     * @param  mixed  $value
     * @return int|float
     */
    private function number(string $name, $value)
    {
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?[0-9]+(\.[0-9]+)?\z/D', $value) === 1 && is_finite((float) $value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        throw $this->invalid($name, 'must be a number');
    }

    /**
     * @param  mixed  $value
     * @param  array<string, mixed>  $spec
     */
    private function string(string $name, $value, array $spec): string
    {
        if (! is_string($value)) {
            throw $this->invalid($name, 'must be a string');
        }

        if (preg_match(self::CONTROL_CHARS, $value) === 1) {
            throw $this->invalid($name, 'must not contain control characters');
        }

        if (preg_match('//u', $value) !== 1) {
            throw $this->invalid($name, 'must be valid UTF-8');
        }

        $max = isset($spec['maxLength']) && is_int($spec['maxLength']) ? $spec['maxLength'] : self::DEFAULT_MAX_LENGTH;
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);

        if ($length > $max) {
            throw $this->invalid($name, 'is longer than '.$max.' characters');
        }

        if (($spec['format'] ?? null) === 'date' && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $value) !== 1) {
            throw $this->invalid($name, 'must be a date (YYYY-MM-DD)');
        }

        return $value;
    }

    private function pattern(string $name, string $value, string $pattern): void
    {
        // \x01 as delimiter cannot occur in a pattern that went through JSON; D = `$` never matches before a trailing newline.
        $matched = @preg_match("\x01".$pattern."\x01D", $value);

        if ($matched !== 1) {
            throw $this->invalid($name, 'has an invalid format');
        }
    }

    /**
     * @param  int|float|bool|string  $value
     */
    private function stringForm($value): string
    {
        return is_bool($value) ? ($value ? '1' : '0') : (string) $value;
    }

    private function invalid(string $name, string $why): InvalidArguments
    {
        return new InvalidArguments('Argument "'.$this->label($name).'" '.$why.'.');
    }

    /**
     * @param  mixed  $key
     */
    private function label($key): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_.-]/', '?', (string) $key), 0, 60);
    }
}
