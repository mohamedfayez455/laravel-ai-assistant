<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic\Recording;

use MohamedFayez\AiAssistant\Dynamic\TraceFormat;

/**
 * Reduces an executed query to its verb, table names and whether a binding equals
 * the actor's identifier. Never returns SQL text or binding values.
 */
final class QueryClassifier
{
    public const SELECT = 'select';

    public const INSERT = 'insert';

    public const UPDATE = 'update';

    public const DELETE = 'delete';

    public const OTHER = 'other';

    /**
     * @param  array<int|string, mixed>  $bindings
     * @param  list<string>  $ownerColumns  Columns that hold an owner's id (see dynamic.owner_columns).
     * @return array{verb: string, tables: list<string>, actor_bound: bool}
     */
    public function classify(string $sql, array $bindings, mixed $actorKey, array $ownerColumns = ['user_id']): array
    {
        $clean = $this->normalize($sql);

        return [
            'verb' => $this->verb($sql),
            'tables' => $this->tables($sql),
            'actor_bound' => $clean !== null && $this->actorBound($clean, $bindings, $actorKey, $ownerColumns),
        ];
    }

    public function verb(string $sql): string
    {
        $sql = $this->normalize($sql);

        if ($sql === null || preg_match('/^\(*\s*(select|insert|replace|update|delete|with|values|merge)\b/i', $sql, $m) !== 1) {
            return self::OTHER;
        }

        $first = strtolower($m[1]);
        if ($first === 'with') {
            $first = $this->mainVerbAfterCte($sql);
        }

        switch ($first) {
            case 'select': return self::SELECT;
            case 'insert':
            case 'replace': return self::INSERT;
            case 'update': return self::UPDATE;
            case 'delete': return self::DELETE;
            default: return self::OTHER;
        }
    }

    /**
     * @return list<string> Sorted, unique, quote-free table names (schema prefix dropped). Empty
     *                      when the statement cannot be normalized.
     */
    public function tables(string $sql): array
    {
        $sql = $this->normalize($sql);
        if ($sql === null) {
            return [];
        }

        $ctes = [];
        if (preg_match('/^\(*\s*with\b/i', $sql) === 1) {
            preg_match_all('/(?:\bwith(?: recursive)?|,)\s*[`"\[]?([A-Za-z0-9_]+)[`"\]]?(?:\s*\([^)]*\))?\s+as\s*(?:not materialized\s+|materialized\s+)?\(/i', $sql, $c);
            $ctes = array_map('strtolower', $c[1]);
        }

        // One left-to-right scan: a quoted literal is consumed whole (so "from x" inside it is
        // never a table), while a quoted identifier right after FROM/JOIN/INTO/UPDATE is a table.
        $ident = '[`"\[]?[A-Za-z0-9_$]+[`"\]]?';
        $pattern = '/\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|(?<!\bkey )(?<!\bdo )(?<!\bfor )\b(?:from|join|into|update)\s+((?:'.$ident.'\.)*'.$ident.')/i';
        if (preg_match_all($pattern, $sql, $m, PREG_SET_ORDER) === false) {
            return [];
        }

        $tables = [];
        foreach ($m as $match) {
            $raw = $match[1] ?? '';
            if ($raw === '') {
                continue;
            }
            $parts = explode('.', $raw);
            $name = trim((string) end($parts), '`"[]');
            if ($name === '' || in_array(strtolower($name), array_merge($ctes, ['select', 'set', 'only', 'lateral', 'values']), true)) {
                continue;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_$]*$/D', $name) === 1 && TraceFormat::isTable($name)) {
                $tables[$name] = true;
            }
        }

        $names = array_keys($tables);
        sort($names);

        return $names;
    }

    /**
     * True when a binding that the WHERE clause compares to an owner column equals the actor's
     * identifier (`user_id = ?`, `user_id in (?, ?)`). Other bindings (limits, ids, SET values)
     * never count. Only the boolean leaves this method.
     *
     * @param  string  $sql  Normalized statement.
     * @param  array<int|string, mixed>  $bindings
     * @param  list<string>  $ownerColumns
     */
    private function actorBound(string $sql, array $bindings, mixed $actorKey, array $ownerColumns): bool
    {
        if ((! is_int($actorKey) && ! (is_string($actorKey) && $actorKey !== '')) || $ownerColumns === []) {
            return false;
        }

        if (preg_match('/\bwhere\b/i', $sql, $w, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }
        $whereAt = $w[0][1];

        $columns = array_map('strtolower', array_map('strval', $ownerColumns));
        $key = (string) $actorKey;
        $bindings = array_values($bindings);

        if (preg_match_all('/\?/', $sql, $marks, PREG_OFFSET_CAPTURE) === false) {
            return false;
        }

        foreach ($marks[0] as $index => [, $offset]) {
            if ($offset < $whereAt || ! array_key_exists($index, $bindings)) {
                continue;
            }
            $binding = $bindings[$index];
            if (! (is_int($binding) || is_string($binding)) || (string) $binding !== $key) {
                continue;
            }

            $before = substr($sql, max(0, $offset - 120), min($offset, 120));
            if (preg_match('/[`"\[]?([A-Za-z0-9_$]+)[`"\]]?\s*(?:=|in\s*\((?:\s*\?\s*,)*)\s*$/i', $before, $c) === 1
                && in_array(strtolower($c[1]), $columns, true)) {
                return true;
            }
        }

        return false;
    }

    /** Strip comments and string literals, collapse whitespace. Null if the regex engine gives up. */
    private function normalize(string $sql): ?string
    {
        foreach ([
            ['/\/\*.*?\*\//s', ' '],
            ['/--[^\n]*/', ' '],
            ["/'(?:[^'\\\\]|\\\\.|'')*'/s", "''"],
            ['/\s+/', ' '],
        ] as [$pattern, $replacement]) {
            $sql = preg_replace($pattern, $replacement, $sql);
            if ($sql === null) {
                return null;
            }
        }

        return trim($sql);
    }

    /** The first top-level (parenthesis depth 0) data verb after the WITH clause. */
    private function mainVerbAfterCte(string $sql): string
    {
        $depth = 0;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && ($i === 0 || $sql[$i - 1] === ' ')
                && preg_match('/\G(select|insert|replace|update|delete)\b/i', $sql, $m, 0, $i) === 1) {
                return strtolower($m[1]);
            }
        }

        return self::OTHER;
    }
}
