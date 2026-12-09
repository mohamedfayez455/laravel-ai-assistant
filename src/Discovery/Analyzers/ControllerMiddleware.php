<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Return_;

/**
 * Statically resolves the middleware a controller attaches to one of its own
 * actions, without running anything:
 *
 *  - `$this->middleware(...)` calls at the top level of the constructor
 *    (with ->only()/->except()), also on indexed base controllers;
 *  - `$this->authorizeResource(Model::class, 'param')`;
 *  - Laravel 11+ `HasMiddleware::middleware()` returning strings and
 *    `new Middleware(..., only: [...], except: [...])`.
 *
 * Conservative on purpose: anything conditional, dynamic or not a plain literal
 * is ignored (under-claims), and only/except lists that cannot be read
 * statically make the declaration NOT apply.
 */
final class ControllerMiddleware
{
    /** Laravel's authorizeResource() ability map. */
    private const RESOURCE_ABILITIES = [
        'index' => 'viewAny',
        'show' => 'view',
        'create' => 'create',
        'store' => 'create',
        'edit' => 'update',
        'update' => 'update',
        'destroy' => 'delete',
    ];

    private const AUTHENTICATE_CLASSES = ['Illuminate\\Auth\\Middleware\\Authenticate'];

    /**
     * @return list<array{name: string, kind: string, file: string, class: string, line: int}>
     *                                                                                         kind is 'middleware' or 'resource' (name is then "can:ability,param").
     */
    public function forAction(CodebaseIndex $index, string $controllerClass, string $action): array
    {
        $found = [];
        $chain = $this->chain($index, $controllerClass);

        // Constructor declarations, walking up only while parent::__construct() is called
        // (or the class declares no constructor at all).
        foreach ($chain as $class) {
            $ctor = $class->method('__construct');

            if ($ctor === null) {
                continue;
            }

            foreach ($this->constructorDeclarations($class, $ctor) as $decl) {
                // A controller that customizes the resource ability map / model-less methods changes which
                // abilities and arguments authorizeResource() uses: do not claim anything from it.
                if ($decl['resource'] !== null && ($index->findMethod($controllerClass, 'resourceAbilityMap') !== null
                    || $index->findMethod($controllerClass, 'resourceMethodsWithoutModels') !== null)) {
                    continue;
                }

                if ($this->applies($decl['only'], $decl['except'], $action)) {
                    $found[] = $this->item($decl, $class, $action);
                }
            }

            if (! $this->callsParentMethod($ctor, '__construct', true)) {
                break;
            }
        }

        // HasMiddleware (Laravel 11+).
        if ($this->implementsHasMiddleware($chain)) {
            foreach ($this->hasMiddlewareDeclarations($chain) as [$class, $decl]) {
                if ($this->applies($decl['only'], $decl['except'], $action)) {
                    $found[] = $this->item($decl, $class, $action);
                }
            }
        }

        return array_values(array_filter($found, static fn (?array $i): bool => $i !== null));
    }

    /**
     * @param  array{names: list<string>, only: ?list<string>, except: ?list<string>, line: int, resource: ?array{model: string, param: string}}  $decl
     * @return array{name: string, kind: string, file: string, class: string, line: int}|null
     */
    private function item(array $decl, ParsedClass $class, string $action): ?array
    {
        if ($decl['resource'] !== null) {
            $ability = self::RESOURCE_ABILITIES[strtolower($action)] ?? null;

            if ($ability === null) {
                return null; // actions outside the resource map get nothing
            }

            return ['name' => 'can:'.$ability.','.$decl['resource']['param'], 'kind' => 'resource', 'file' => $class->file, 'class' => $class->fqcn, 'line' => $decl['line']];
        }

        return ['name' => $decl['names'][0], 'kind' => 'middleware', 'file' => $class->file, 'class' => $class->fqcn, 'line' => $decl['line']];
    }

    /**
     * Expand multi-name declarations into one declaration per name.
     *
     * @return list<array{names: list<string>, only: ?list<string>, except: ?list<string>, line: int, resource: ?array{model: string, param: string}}>
     */
    private function constructorDeclarations(ParsedClass $class, ClassMethod $ctor): array
    {
        $decls = [];

        foreach (($ctor->stmts ?? []) as $stmt) {
            if (! $stmt instanceof Expression || ! $stmt->expr instanceof MethodCall) {
                continue; // top-level statements only: conditional middleware is not claimed
            }

            $only = null;
            $except = null;
            $unreadable = false;
            $call = $stmt->expr;

            while ($call instanceof MethodCall && in_array($this->name($call), ['only', 'except'], true)) {
                $list = $this->stringList(Ast::args($call));
                if ($list === null) {
                    $unreadable = true;
                } elseif ($this->name($call) === 'only') {
                    $only = array_merge($only ?? [], $list);
                } else {
                    $except = array_merge($except ?? [], $list);
                }
                $call = $call->var;
            }

            if (! $call instanceof MethodCall || ! $this->isThis($call->var) || $unreadable) {
                continue;
            }

            $name = $this->name($call);

            if ($name === 'middleware') {
                // Legacy second argument: middleware('auth', ['only' => [...], 'except' => [...]]).
                $args = Ast::args($call);
                if (isset($args[1])) {
                    $options = $this->resourceOptions($args[1]->value);
                    if ($options === null) {
                        continue; // present but unreadable: do not claim
                    }
                    $only = $options['only'] === null ? $only : array_merge($only ?? [], $options['only']);
                    $except = $options['except'] === null ? $except : array_merge($except ?? [], $options['except']);
                }

                foreach ($this->middlewareNames(Ast::args($call)[0]->value ?? null) as $mw) {
                    $decls[] = ['names' => [$mw], 'only' => $only, 'except' => $except, 'line' => $stmt->getStartLine(), 'resource' => null];
                }
            } elseif ($name === 'authorizeResource') {
                $args = Ast::args($call);
                $param = ($args[1]->value ?? null) instanceof String_ ? $args[1]->value->value : null;
                $model = isset($args[0]) && $args[0]->value instanceof ClassConstFetch ? 'model' : null;

                if ($param === null || $model === null) { // need a literal ability param and a Model::class
                    continue;
                }

                $options = $this->resourceOptions($args[2]->value ?? null);
                if ($options === null) {
                    continue;
                }

                $decls[] = ['names' => [], 'only' => $options['only'], 'except' => $options['except'], 'line' => $stmt->getStartLine(), 'resource' => ['model' => $model, 'param' => $param]];
            }
        }

        return $decls;
    }

    /**
     * @param  list<ParsedClass>  $chain
     * @return list<array{0: ParsedClass, 1: array{names: list<string>, only: ?list<string>, except: ?list<string>, line: int, resource: ?array{model: string, param: string}}}>
     */
    private function hasMiddlewareDeclarations(array $chain): array
    {
        $out = [];

        foreach ($chain as $class) {
            $method = $class->method('middleware');

            if ($method === null || ! $method->isStatic()) {
                continue;
            }

            foreach (($method->stmts ?? []) as $stmt) {
                if (! $stmt instanceof Return_ || ! $stmt->expr instanceof Array_) {
                    continue;
                }

                foreach ($stmt->expr->items as $item) {
                    if ($item === null || $item->unpack) {
                        continue;
                    }

                    foreach ($this->hasMiddlewareItem($item->value) as $decl) {
                        $decl['line'] = $item->getStartLine();
                        $out[] = [$class, $decl];
                    }
                }
            }

            if (! $this->callsParentMethod($method, 'middleware')) {
                break;
            }
        }

        return $out;
    }

    /**
     * @return list<array{names: list<string>, only: ?list<string>, except: ?list<string>, line: int, resource: ?array{model: string, param: string}}>
     */
    private function hasMiddlewareItem(Node $value): array
    {
        $decls = [];

        if ($value instanceof New_ && $value->class instanceof Node\Name && $this->lastSegment($value->class->toString()) === 'Middleware') {
            $args = Ast::args($value);
            $nameArg = $this->argAt($args, 'middleware', 0);
            $onlyArg = $this->argAt($args, 'only', 1);
            $exceptArg = $this->argAt($args, 'except', 2);

            $only = $onlyArg === null ? null : $this->literalList($onlyArg->value);
            $except = $exceptArg === null ? null : $this->literalList($exceptArg->value);

            // Present-but-unreadable filter: do not claim.
            if (($onlyArg !== null && $only === null && ! $this->isNullLiteral($onlyArg->value))
                || ($exceptArg !== null && $except === null && ! $this->isNullLiteral($exceptArg->value))) {
                return [];
            }

            foreach ($this->middlewareNames($nameArg?->value) as $mw) {
                $decls[] = ['names' => [$mw], 'only' => $only, 'except' => $except, 'line' => 0, 'resource' => null];
            }

            return $decls;
        }

        foreach ($this->middlewareNames($value) as $mw) {
            $decls[] = ['names' => [$mw], 'only' => null, 'except' => null, 'line' => 0, 'resource' => null];
        }

        return $decls;
    }

    /**
     * Literal middleware names from a string, a `Foo::class` constant or an array of those.
     *
     * @return list<string>
     */
    private function middlewareNames(?Node $value): array
    {
        if ($value instanceof String_) {
            return [$value->value];
        }

        if ($value instanceof ClassConstFetch && $value->class instanceof Node\Name
            && $value->name instanceof Node\Identifier && strtolower($value->name->toString()) === 'class') {
            $fqcn = ltrim($value->class->toString(), '\\');

            return [in_array($fqcn, self::AUTHENTICATE_CLASSES, true) ? 'auth' : $fqcn];
        }

        if ($value instanceof Array_) {
            $names = [];
            foreach ($value->items as $item) {
                if ($item !== null && ! $item->unpack) {
                    array_push($names, ...$this->middlewareNames($item->value));
                }
            }

            return $names;
        }

        return [];
    }

    /**
     * @param  array{0?: Arg}|list<Arg>  $args
     * @return list<string>|null null when any value is not a plain string literal
     */
    private function stringList(array $args): ?array
    {
        $out = [];

        foreach ($args as $arg) {
            $list = $this->literalList($arg->value);
            if ($list === null) {
                return null;
            }
            array_push($out, ...$list);
        }

        return $out;
    }

    /**
     * @return list<string>|null
     */
    private function literalList(Node $value): ?array
    {
        if ($value instanceof String_) {
            return [strtolower($value->value)];
        }

        if ($value instanceof Array_) {
            $out = [];
            foreach ($value->items as $item) {
                if ($item === null || $item->unpack || ! $item->value instanceof String_) {
                    return null;
                }
                $out[] = strtolower($item->value->value);
            }

            return $out;
        }

        return null;
    }

    /**
     * @return array{only: ?list<string>, except: ?list<string>}|null
     */
    private function resourceOptions(?Node $value): ?array
    {
        if ($value === null) {
            return ['only' => null, 'except' => null];
        }

        if (! $value instanceof Array_) {
            return null;
        }

        $result = ['only' => null, 'except' => null];

        foreach ($value->items as $item) {
            if ($item === null || ! $item->key instanceof String_) {
                return null;
            }

            $key = $item->key->value;
            if ($key === 'only' || $key === 'except') {
                $list = $this->literalList($item->value);
                if ($list === null) {
                    return null;
                }
                $result[$key] = $list;
            }
        }

        return $result;
    }

    /**
     * @param  ?list<string>  $only
     * @param  ?list<string>  $except
     */
    private function applies(?array $only, ?array $except, string $action): bool
    {
        $action = strtolower($action);

        if ($only !== null && ! in_array($action, $only, true)) {
            return false;
        }

        return ! ($except !== null && in_array($action, $except, true));
    }

    /**
     * The controller followed by its indexed ancestors.
     *
     * @return list<ParsedClass>
     */
    private function chain(CodebaseIndex $index, string $fqcn): array
    {
        $chain = [];
        $seen = [];
        $current = $index->find($fqcn);

        while ($current !== null && ! isset($seen[$current->fqcn])) {
            $seen[$current->fqcn] = true;
            $chain[] = $current;
            $current = $current->extends !== null ? $index->find($current->extends) : null;
        }

        return $chain;
    }

    /**
     * @param  list<ParsedClass>  $chain
     */
    private function implementsHasMiddleware(array $chain): bool
    {
        foreach ($chain as $class) {
            foreach ($class->implements as $impl) {
                if (ltrim($impl, '\\') === 'Illuminate\\Routing\\Controllers\\HasMiddleware') {
                    return true;
                }
            }
        }

        return false;
    }

    private function callsParentMethod(ClassMethod $method, string $name, bool $topLevelOnly = false): bool
    {
        $calls = [];
        if ($topLevelOnly) {
            foreach ($method->stmts ?? [] as $stmt) {
                if ($stmt instanceof Expression && $stmt->expr instanceof StaticCall) {
                    $calls[] = $stmt->expr;
                }
            }
        } else {
            $calls = Ast::nodesOf($method->stmts ?? [], StaticCall::class);
        }

        foreach ($calls as $call) {
            if ($call->class instanceof Node\Name && strtolower($call->class->toString()) === 'parent'
                && $call->name instanceof Node\Identifier && strtolower($call->name->toString()) === strtolower($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find a call argument by name, falling back to its position (only when unnamed).
     *
     * @param  list<Arg>  $args
     */
    private function argAt(array $args, string $name, int $position): ?Arg
    {
        foreach ($args as $arg) {
            if ($arg->name !== null && $arg->name->toString() === $name) {
                return $arg;
            }
        }

        $arg = $args[$position] ?? null;

        return $arg !== null && $arg->name === null ? $arg : null;
    }

    private function isNullLiteral(Node $node): bool
    {
        return $node instanceof Node\Expr\ConstFetch && strtolower($node->name->toString()) === 'null';
    }

    private function name(MethodCall $call): ?string
    {
        return $call->name instanceof Node\Identifier ? $call->name->toString() : null;
    }

    private function isThis(Node $node): bool
    {
        return $node instanceof Variable && $node->name === 'this';
    }

    private function lastSegment(string $name): string
    {
        $parts = explode('\\', $name);

        return end($parts) ?: $name;
    }
}
