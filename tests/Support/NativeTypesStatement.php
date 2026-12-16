<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Support;

/**
 * pdo_sqlite returns every column as a string before PHP 8.1 and as native int/float from 8.1 on.
 * On PHP 8.0 this statement class restores the 8.1 behaviour so the fixtures (whose policies compare
 * `$user->id === $order->user_id`) behave the same on every supported PHP. Not used on 8.1+.
 */
final class NativeTypesStatement extends \PDOStatement
{
    /** @return array<string, mixed> */
    public static function options(): array
    {
        return PHP_VERSION_ID < 80100 ? [\PDO::ATTR_STATEMENT_CLASS => [self::class]] : [];
    }

    #[\ReturnTypeWillChange]
    public function fetch($mode = \PDO::FETCH_DEFAULT, $cursorOrientation = \PDO::FETCH_ORI_NEXT, $cursorOffset = 0)
    {
        $types = $this->types();

        return $this->native(parent::fetch($mode, $cursorOrientation, $cursorOffset), $types);
    }

    #[\ReturnTypeWillChange]
    public function fetchAll($mode = \PDO::FETCH_DEFAULT, ...$args)
    {
        $types = $this->types(); // column metadata is gone once the rows are consumed
        $rows = parent::fetchAll($mode, ...$args);

        return is_array($rows) ? array_map(fn ($row) => $this->native($row, $types), $rows) : $rows;
    }

    /** @return array<string, string|null> */
    private function types(): array
    {
        $types = [];
        for ($i = 0, $n = $this->columnCount(); $i < $n; $i++) {
            $meta = $this->getColumnMeta($i);
            if (is_array($meta)) {
                $types[$meta['name']] = $meta['native_type'] ?? null;
            }
        }

        return $types;
    }

    /** @param  array<string, string|null>  $types */
    private function native(mixed $row, array $types): mixed
    {
        if (! is_array($row) && ! is_object($row)) {
            return $row;
        }

        foreach ($types as $name => $type) {
            $value = is_array($row) ? ($row[$name] ?? null) : ($row->{$name} ?? null);
            if (! is_string($value)) {
                continue;
            }
            $cast = $type === 'integer' ? (int) $value : ($type === 'double' ? (float) $value : $value);
            if (is_array($row)) {
                $row[$name] = $cast;
            } else {
                $row->{$name} = $cast;
            }
        }

        return $row;
    }
}
