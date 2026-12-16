<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use PhpParser\Node;

/**
 * What a raw SQL call (`DB::statement()`, `->unprepared()`, `->affectingStatement()`) can do, read from its first
 * argument (ADR 0015 §1): a literal that deletes or truncates, a literal that does neither, or SQL built at run time
 * (which can be anything).
 */
final class RawSql
{
    /** Method names that run an arbitrary SQL string. Lower-case. */
    public const METHODS = ['statement', 'unprepared', 'affectingstatement'];

    /** Relation methods that delete pivot rows (detach) or may (sync, toggle). Lower-case. */
    public const PIVOT_DELETE = ['detach'];

    public const PIVOT_MAYBE = ['sync', 'syncwithpivotvalues', 'toggle'];

    public const DELETE = 'delete';

    public const TRUNCATE = 'truncate';

    public const OTHER = 'other';

    public const DYNAMIC = 'dynamic';

    /**
     * @param  array<int, Node\Arg|Node\VariadicPlaceholder>  $args
     */
    public static function classify(array $args): string
    {
        $first = $args[0] ?? null;

        if (! $first instanceof Node\Arg) {
            return self::OTHER;
        }

        $sql = self::literal($first->value);

        if ($sql === null) {
            return self::DYNAMIC;
        }

        if (preg_match('/\btruncate\b/i', $sql) === 1) {
            return self::TRUNCATE;
        }

        return preg_match('/\bdelete\b/i', $sql) === 1 ? self::DELETE : self::OTHER;
    }

    private static function literal(Node $node): ?string
    {
        if ($node instanceof Node\Scalar\String_) {
            return $node->value;
        }

        if ($node instanceof Node\Expr\BinaryOp\Concat) {
            $left = self::literal($node->left);
            $right = self::literal($node->right);

            return $left === null || $right === null ? null : $left.$right;
        }

        return null;
    }
}
