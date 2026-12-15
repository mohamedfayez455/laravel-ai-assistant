<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

/**
 * What an override was reviewed against: the route actually published for an
 * operation plus its input schema WITHOUT descriptions and maxLength. The full
 * components are kept (not a hash) so a stale override can show a field diff.
 */
final class OperationFingerprint
{
    /**
     * @param  array{route: mixed, built: array<string, mixed>, binding: array<string, mixed>, authz_middleware?: list<string>}  $bound  OperationBinder::bind() result.
     * @return array<string, mixed>
     */
    public function of(array $bound): array
    {
        $binding = $bound['binding'];
        $schema = $bound['built']['schema'];
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        $path = [];
        foreach ($binding['path_params'] as $name) {
            $path[] = [
                'name' => $name,
                'optional' => ! in_array($name, $required, true),
                'type' => (string) ($properties[$name]['type'] ?? 'string'),
                'pattern' => isset($properties[$name]['pattern']) ? (string) $properties[$name]['pattern'] : null,
            ];
        }

        $query = [];
        foreach ($binding['query_params'] as $name) {
            $query[] = [
                'name' => $name,
                'type' => (string) ($properties[$name]['type'] ?? 'string'),
                'required' => in_array($name, $required, true),
            ];
        }

        $out = [
            'method' => $binding['method'],
            'uri' => $binding['uri'],
            'route_name' => $binding['route_name'],
            'action' => $binding['action'],
            'auth_guards' => $binding['auth_guards'],
            'path_params' => $path,
            'query_params' => $query,
            'middleware' => $bound['authz_middleware'] ?? [],
            'schema_hash' => self::schemaHash($schema),
        ];

        // Only a WRITE binding has body parameters: read fingerprints (and every override pinned to one) are unchanged.
        if (array_key_exists('body_params', $binding)) {
            $body = [];
            foreach ($binding['body_params'] as $name) {
                $body[] = [
                    'name' => $name,
                    'type' => (string) ($properties[$name]['type'] ?? 'string'),
                    'required' => in_array($name, $required, true),
                ];
            }

            $out['body_params'] = $body;
        }

        return Canonical::sort($out);
    }

    /**
     * Hash of an input schema with descriptions removed, so every rule that
     * constrains input (enum, min/max, format, nested rules) is covered while
     * wording changes are not.
     *
     * @param  array<string, mixed>  $schema
     */
    public static function schemaHash(array $schema): string
    {
        return hash('sha256', Canonical::json(self::stripDescriptions($schema)));
    }

    /**
     * @param  mixed  $value
     * @return mixed
     */
    private static function stripDescriptions($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        $out = [];
        foreach ($value as $key => $item) {
            // A string "description" is wording; an array under that key is a property named description.
            if ($key === 'description' && is_string($item)) {
                continue;
            }

            $out[$key] = self::stripDescriptions($item);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public function equals(array $a, array $b): bool
    {
        return Canonical::json($a) === Canonical::json($b);
    }

    /**
     * Field-level differences, `$old` (pinned) to `$new` (current). Empty = equal.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<string>
     */
    public function diff(array $old, array $new): array
    {
        $old = Canonical::sort($old);
        $new = Canonical::sort($new);
        $out = [];

        foreach (['method', 'uri', 'route_name', 'action'] as $field) {
            if (($old[$field] ?? null) !== ($new[$field] ?? null)) {
                $out[] = $field.' changed: '.$this->show($old[$field] ?? null).' → '.$this->show($new[$field] ?? null);
            }
        }

        if (Canonical::json($old['auth_guards'] ?? []) !== Canonical::json($new['auth_guards'] ?? [])) {
            $out[] = 'auth_guards changed: '.$this->show($old['auth_guards'] ?? []).' → '.$this->show($new['auth_guards'] ?? []);
        }

        if (Canonical::json($old['middleware'] ?? null) !== Canonical::json($new['middleware'] ?? null)) {
            $out[] = 'authorization middleware changed: '.$this->show($old['middleware'] ?? null).' → '.$this->show($new['middleware'] ?? []);
        }

        foreach (['path_params' => 'path param', 'query_params' => 'query param', 'body_params' => 'body param'] as $key => $label) {
            $out = array_merge($out, $this->paramDiff($label, (array) ($old[$key] ?? []), (array) ($new[$key] ?? [])));
        }

        if (($old['schema_hash'] ?? null) !== ($new['schema_hash'] ?? null)) {
            $out[] = 'input schema changed';
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $old
     * @param  list<array<string, mixed>>  $new
     * @return list<string>
     */
    private function paramDiff(string $label, array $old, array $new): array
    {
        $o = $n = [];
        foreach ($old as $p) {
            $o[(string) ($p['name'] ?? '')] = $p;
        }
        foreach ($new as $p) {
            $n[(string) ($p['name'] ?? '')] = $p;
        }

        $out = [];
        $removed = array_keys(array_diff_key($o, $n));
        $added = array_keys(array_diff_key($n, $o));

        if ($removed !== [] || $added !== []) {
            $parts = [];
            if ($removed !== []) {
                $parts[] = $label.' removed: '.implode(', ', $removed);
            }
            if ($added !== []) {
                $parts[] = ($removed === [] ? $label.' ' : '').'added: '.implode(', ', $added);
            }
            $out[] = implode('; ', $parts);
        }

        foreach (array_intersect_key($o, $n) as $name => $before) {
            $changes = [];
            foreach (array_unique(array_merge(array_keys($before), array_keys($n[$name]))) as $field) {
                if ($field !== 'name' && ($before[$field] ?? null) !== ($n[$name][$field] ?? null)) {
                    $changes[] = $field.' '.$this->show($before[$field] ?? null).' → '.$this->show($n[$name][$field] ?? null);
                }
            }
            if ($changes !== []) {
                $out[] = $label.' '.$name.' changed: '.implode('; ', $changes);
            }
        }

        return $out;
    }

    /**
     * @param  mixed  $value
     */
    private function show($value): string
    {
        if (is_array($value)) {
            return '['.implode(', ', array_map(fn ($v): string => $this->show($v), $value)).']';
        }

        return $value === null ? 'null' : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
    }
}
