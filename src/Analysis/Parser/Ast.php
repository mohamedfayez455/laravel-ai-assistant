<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis\Parser;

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

        /** @var array<int, T> */
        return (new NodeFinder)->findInstanceOf($root, $type);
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
        $args = $call->getArgs();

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
            if ($node->var instanceof Variable && is_string($node->var->name) && str_contains(strtolower($node->var->name), 'req')) {
                return true;
            }
        }

        if ($node instanceof StaticCall && self::callName($node) === 'user' && self::isAuthFacade(self::staticClass($node))) {
            return true;
        }

        return false;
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
        if ($call->var instanceof Variable && is_string($call->var->name) && str_contains(strtolower($call->var->name), 'req')) {
            return true;
        }

        return false;
    }

    private static function isAuthFacade(?string $class): bool
    {
        return $class === 'Auth' || $class === 'Illuminate\\Support\\Facades\\Auth';
    }
}
