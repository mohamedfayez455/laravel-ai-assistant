<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis;

use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use PhpParser\Node;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;

/**
 * Run-scoped registry of "auth helper" functions: global functions that return the authenticated user
 * (`user()`, `current_user()`), treated exactly like `auth()->user()`.
 *
 * A function qualifies when it is listed in `discovery.auth_helpers`, or when its definition (under the scan
 * paths or in a Composer `autoload.files` helper file) is nothing but `return auth(...)->user();`,
 * `return Auth::user();` or `return Auth::guard(...)->user();`. Anything else (a lookup by request input, a
 * chained helper, extra statements) is NOT recognised.
 *
 * The state is set by the discovery engine for the duration of one run (see Discovery\Adapters) because the
 * AST predicates that consult it are static.
 */
final class AuthHelpers
{
    /** @var array<string, true> lower-cased configured names */
    private static array $configured = [];

    /** @var list<string> */
    private static array $idMethods = ['getKey', 'getAuthIdentifier'];

    private static ?CodebaseIndex $index = null;

    /** @var array<string, bool> */
    private static array $detected = [];

    /**
     * @param  list<string>  $names
     * @param  list<string>  $idMethods
     */
    public static function activate(array $names, array $idMethods, ?CodebaseIndex $index): void
    {
        self::$configured = [];
        foreach ($names as $name) {
            self::$configured[strtolower(ltrim($name, '\\'))] = true;
        }

        self::$idMethods = $idMethods;
        self::$index = $index;
        self::$detected = [];
    }

    public static function deactivate(): void
    {
        self::activate([], ['getKey', 'getAuthIdentifier'], null);
    }

    /**
     * Is this call `helper()` / `helper('guard')`, i.e. the authenticated user object?
     */
    public static function isCall(Node $node): bool
    {
        return $node instanceof FuncCall && self::source($node) !== null;
    }

    /**
     * How the call was recognised: 'configured', 'auto-detected', or null when it is not an auth helper.
     */
    public static function source(FuncCall $call): ?string
    {
        if (! $call->name instanceof Node\Name || (self::$configured === [] && self::$index === null)) {
            return null;
        }

        $args = Ast::args($call);
        if (count($args) > 1 || ($args !== [] && ($args[0]->unpack || $args[0]->name !== null || ! self::isGuardLiteral($args[0]->value)))) {
            return null;
        }

        $name = strtolower(ltrim($call->name->toString(), '\\'));

        if (isset(self::$configured[$name])) {
            return 'configured';
        }

        return self::detected($name) ? 'auto-detected' : null;
    }

    /** "auth helper user() (config: discovery.auth_helpers)" / "(auto-detected)". */
    public static function describe(FuncCall $call): string
    {
        $name = $call->name instanceof Node\Name ? ltrim($call->name->toString(), '\\') : 'helper';

        return 'auth helper '.$name.'() '.(self::source($call) === 'configured' ? '(config: discovery.auth_helpers)' : '(auto-detected: its body is a plain auth user lookup)');
    }

    /**
     * Auth-helper calls anywhere inside the node, described for evidence statements.
     *
     * @param  Node|array<int, Node>  $root
     * @return list<string>
     */
    public static function describeIn(Node|array $root): array
    {
        $out = [];

        foreach (Ast::nodesOf($root, FuncCall::class) as $call) {
            if (self::source($call) !== null) {
                $out[self::describe($call)] = true;
            }
        }

        return array_keys($out);
    }

    /** Accessors (besides `id`) that return the caller's id when called on the authenticated user object. */
    public static function idMethods(): array
    {
        return self::$idMethods;
    }

    public static function isIdMethod(string $name): bool
    {
        return in_array(strtolower($name), array_map('strtolower', self::$idMethods), true);
    }

    private static function isGuardLiteral(Node $value): bool
    {
        return $value instanceof String_ || $value instanceof ConstFetch || $value instanceof Node\Expr\ClassConstFetch;
    }

    private static function detected(string $name): bool
    {
        if (isset(self::$detected[$name])) {
            return self::$detected[$name];
        }

        self::$detected[$name] = false;

        $found = self::$index?->findFunction($name);

        if ($found === null) {
            return false;
        }

        $function = $found['node'];
        $stmts = $function->stmts ?? [];

        return self::$detected[$name] = count($function->params) <= 1
            && count($stmts) === 1
            && $stmts[0] instanceof Return_
            && self::isPlainAuthUser($stmts[0]->expr);
    }

    /** Exactly `auth(...)->user()`, `Auth::user()` or `Auth::guard(...)->user()`. */
    private static function isPlainAuthUser(?Node $expr): bool
    {
        if ($expr instanceof MethodCall && Ast::callName($expr) === 'user' && Ast::args($expr) === []) {
            $receiver = $expr->var;

            return ($receiver instanceof FuncCall && ltrim((string) Ast::callName($receiver), '\\') === 'auth')
                || ($receiver instanceof StaticCall && Ast::callName($receiver) === 'guard' && self::isAuthFacade($receiver));
        }

        return $expr instanceof StaticCall && Ast::callName($expr) === 'user' && Ast::args($expr) === [] && self::isAuthFacade($expr);
    }

    private static function isAuthFacade(StaticCall $call): bool
    {
        $class = Ast::staticClass($call);

        return $class === 'Auth' || $class === 'Illuminate\\Support\\Facades\\Auth';
    }
}
