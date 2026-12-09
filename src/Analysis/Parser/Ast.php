<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis\Parser;

use MohamedFayez\AiAssistant\Analysis\AuthHelpers;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;

/**
 * Small deterministic helpers over the AST used by analyzers.
 */
final class Ast
{
    /** @var \WeakMap<Node, array<string, array<int, Node>>>|null */
    private static ?\WeakMap $memo = null;

    /**
     * @template T of Node
     *
     * @param  Node|array<int, Node>|null  $root
     * @param  class-string<T>  $type
     * @return array<int, T>
     */
    public static function nodesOf(Node|array|null $root, string $type): array
    {
        if ($root === null) {
            return [];
        }

        // Analyzers re-query the same method bodies many times; AST nodes are
        // immutable once parsed, so memoize per root node (weakly, keyed by the
        // first root node; array roots add their node identities to the key).
        $nodes = is_array($root) ? array_values($root) : [$root];
        if ($nodes === []) {
            return [];
        }

        self::$memo ??= new \WeakMap;
        $key = $type;
        if (is_array($root)) {
            foreach ($nodes as $node) {
                $key .= '|'.spl_object_id($node);
            }
        }

        $entry = self::$memo[$nodes[0]] ?? [];

        if (! isset($entry[$key])) {
            $found = (new NodeFinder)->findInstanceOf($root, $type);

            // A cached value that references its own WeakMap key would keep it alive forever: do not cache those.
            if (in_array($nodes[0], $found, true)) {
                return $found;
            }

            $entry[$key] = $found;
            self::$memo[$nodes[0]] = $entry;
        }

        /** @var array<int, T> */
        return $entry[$key];
    }

    /**
     * The arguments of a call node; empty for first-class callable syntax (`f(...)`, `$o->m(...)`,
     * `C::m(...)`), where php-parser's getArgs() would throw or yield a placeholder.
     *
     * @return array<int, Node\Arg>
     */
    public static function args(Node $call): array
    {
        if (! ($call instanceof FuncCall || $call instanceof MethodCall || $call instanceof NullsafeMethodCall
            || $call instanceof StaticCall || $call instanceof Node\Expr\New_)) {
            return [];
        }

        if (method_exists($call, 'isFirstClassCallable') && $call->isFirstClassCallable()) {
            return [];
        }

        return array_values(array_filter($call->args, static fn ($a): bool => $a instanceof Node\Arg));
    }

    /**
     * The invoked identifier name of a call node, when it is a plain name.
     */
    public static function callName(Node $call): ?string
    {
        if ($call instanceof MethodCall || $call instanceof NullsafeMethodCall || $call instanceof StaticCall) {
            return $call->name instanceof Node\Identifier ? $call->name->toString() : null;
        }

        if ($call instanceof FuncCall) {
            return $call->name instanceof Node\Name ? $call->name->toString() : null;
        }

        return null;
    }

    /**
     * For a static call, the (resolved) class name.
     */
    public static function staticClass(StaticCall $call): ?string
    {
        return $call->class instanceof Node\Name ? ltrim($call->class->toString(), '\\') : null;
    }

    /**
     * If the given expression is `$this->prop`, return "prop".
     */
    public static function thisPropertyName(Node $expr): ?string
    {
        if ($expr instanceof PropertyFetch
            && $expr->var instanceof Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier) {
            return $expr->name->toString();
        }

        return null;
    }

    /**
     * The literal string value of a call argument at $index, if it is a string.
     */
    public static function stringArg(MethodCall|StaticCall|NullsafeMethodCall|FuncCall $call, int $index = 0): ?string
    {
        $args = self::args($call);

        if (! isset($args[$index])) {
            return null;
        }

        $value = $args[$index]->value;

        return $value instanceof String_ ? $value->value : null;
    }

    /**
     * Does any part of these nodes reference the authenticated user's identity,
     * i.e. auth()->id()/user(), Auth::id()/user(), or $request->user()? This is
     * intentionally narrow: Auth::attempt()/login(), auth()->check() etc. do NOT
     * count — they are not "the current user's data".
     *
     * @param  Node|array<int, Node>|null  $root
     */
    public static function referencesAuthUser(Node|array|null $root): bool
    {
        foreach (self::nodesOf($root, MethodCall::class) as $call) {
            if (self::isAuthUserAccess($call)) {
                return true;
            }
        }

        foreach (self::nodesOf($root, StaticCall::class) as $call) {
            if (in_array(self::callName($call), ['user', 'id'], true) && self::isAuthFacade(self::staticClass($call))) {
                return true;
            }
        }

        // user() — a configured / auto-detected auth helper (discovery.auth_helpers).
        foreach (self::nodesOf($root, FuncCall::class) as $call) {
            if (AuthHelpers::isCall($call)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the node IS the authenticated-user object expression itself:
     * auth()->user(), Auth::user(), or $request->user(). A bare `$user` variable
     * is deliberately NOT accepted — it may be any user loaded by id (a potential
     * IDOR), so crediting it as the caller would be a dangerous false positive.
     */
    public static function isAuthUserObject(?Node $node): bool
    {
        if ($node instanceof MethodCall && self::callName($node) === 'user') {
            if ($node->var instanceof FuncCall && self::callName($node->var) === 'auth') {
                return true;
            }
            if ($node->var instanceof Variable && $node->var->name === 'request') {
                return true;
            }
        }

        if ($node instanceof StaticCall && self::callName($node) === 'user' && self::isAuthFacade(self::staticClass($node))) {
            return true;
        }

        return $node !== null && AuthHelpers::isCall($node);
    }

    private static function isAuthUserAccess(MethodCall $call): bool
    {
        $name = self::callName($call);

        if (! in_array($name, ['user', 'id'], true)) {
            return false;
        }

        // auth()->user() / auth()->id()
        if ($call->var instanceof FuncCall && self::callName($call->var) === 'auth') {
            return true;
        }

        // $request->user() / $request->id()  (request-like variable)
        if ($call->var instanceof Variable && $call->var->name === 'request') {
            return true;
        }

        return false;
    }

    private static function isAuthFacade(?string $class): bool
    {
        return $class === 'Auth' || $class === 'Illuminate\\Support\\Facades\\Auth';
    }
}
