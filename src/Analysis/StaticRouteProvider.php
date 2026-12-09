<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis;

use Illuminate\Support\Str;
use MohamedFayez\AiAssistant\Analysis\Contracts\RouteProvider;
use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\Parser\FileParser;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayItem;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;

/**
 * Parses route files with php-parser when booting the app is undesirable.
 *
 * Bounded by design — it understands the common forms: verb calls
 * (get/post/put/patch/delete/options/any/match), resource/apiResource, and
 * nested groups with prefix / middleware / controller. Dynamic or unusual route
 * registration is not resolved (documented limitation); prefer the runtime
 * provider for completeness.
 */
final class StaticRouteProvider implements RouteProvider
{
    private const VERBS = ['get', 'post', 'put', 'patch', 'delete', 'options'];

    /** Action => [verbs, needs the resource wildcard, suffix after it]. */
    private const RESOURCE_ACTIONS = [
        'index' => [['GET'], false, ''],
        'create' => [['GET'], false, '/create'],
        'store' => [['POST'], false, ''],
        'show' => [['GET'], true, ''],
        'edit' => [['GET'], true, '/edit'],
        'update' => [['PUT', 'PATCH'], true, ''],
        'destroy' => [['DELETE'], true, ''],
    ];

    /** @var list<RouteDefinition> */
    private array $routes = [];

    /** @var list<array{route: string, reason: string}> */
    private array $skipped = [];

    private FileParser $parser;

    /**
     * @param  list<string>  $routeFiles  Relative to base path.
     */
    public function __construct(
        private string $basePath,
        private array $routeFiles,
        ?FileParser $parser = null,
    ) {
        $this->parser = $parser ?? new FileParser;
    }

    /**
     * @return list<RouteDefinition>
     */
    public function routes(): array
    {
        $this->routes = [];
        $this->skipped = [];

        foreach ($this->routeFiles as $relative) {
            $absolute = rtrim($this->basePath, '/').'/'.ltrim($relative, '/');

            if (! is_file($absolute)) {
                continue;
            }

            $stmts = $this->parser->parseRaw($absolute);
            $this->walk($stmts, prefix: '', middleware: [], controller: null);
        }

        return $this->routes;
    }

    /**
     * Route registrations that could not be resolved statically (dynamic URI,
     * verb list or resource arguments). Valid after routes() has run.
     *
     * @return list<array{route: string, reason: string}>
     */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /**
     * Process only each statement's outermost route chain. Routes nested inside
     * a group closure are reached by recursing through that group with its own
     * accumulated context — never by descending blindly into every node.
     *
     * @param  array<int, Node>  $nodes
     * @param  list<string>  $middleware
     */
    private function walk(array $nodes, string $prefix, array $middleware, ?string $controller): void
    {
        foreach ($nodes as $node) {
            $expr = $this->statementExpr($node);
            $root = $expr !== null ? $this->rootStaticCall($expr) : null;

            if ($root !== null && $this->isRouteFacade($root)) {
                $this->handleChain($root, $prefix, $middleware, $controller);

                continue;
            }

            // Recurse into non-route control structures (if/elseif/else/foreach/...).
            foreach ($node->getSubNodeNames() as $sub) {
                $child = $node->{$sub};

                if (is_array($child)) {
                    $stmts = array_values(array_filter($child, static fn ($n): bool => $n instanceof Node\Stmt));
                    if ($stmts !== []) {
                        $this->walk($stmts, $prefix, $middleware, $controller);
                    }
                } elseif ($child instanceof Node\Stmt) {
                    // Single statement children: else, finally, ...
                    $this->walk([$child], $prefix, $middleware, $controller);
                }
            }
        }
    }

    private function statementExpr(Node $node): ?Node
    {
        if ($node instanceof Node\Stmt\Expression) {
            return $node->expr;
        }

        return null;
    }

    private function rootStaticCall(Node $expr): ?StaticCall
    {
        $current = $expr;

        while ($current instanceof MethodCall) {
            $current = $current->var;
        }

        return $current instanceof StaticCall ? $current : null;
    }

    private function handleChain(StaticCall $root, string $prefix, array $middleware, ?string $controller): void
    {
        // The parse tree finds the outermost StaticCall; the chain of ->method()
        // modifiers wraps it. Collect modifiers and the terminal verb/group.
        $segments = $this->flatten($root);

        $localPrefix = $prefix;
        $localMiddleware = $middleware;
        $localController = $controller;
        $name = null;
        $only = null;
        $except = null;
        $parameters = [];
        $names = null;
        $shallow = false;

        // First pass: gather modifiers (accumulating across the whole chain).
        foreach ($segments as $seg) {
            switch ($seg['name']) {
                case 'prefix':
                    $localPrefix = $this->joinPrefix($localPrefix, $this->stringArg($seg['args'], 0));
                    break;
                case 'middleware':
                    $localMiddleware = array_merge($localMiddleware, $this->stringList($seg['args']));
                    break;
                case 'withoutMiddleware':
                    $remove = $this->stringList($seg['args']);
                    $localMiddleware = array_values(array_diff($localMiddleware, $remove));
                    break;
                case 'controller':
                    $localController = $this->classArg($seg['args'], 0) ?? $controller;
                    break;
                case 'name':
                    $name = $this->stringArg($seg['args'], 0);
                    break;
                case 'only':
                    $only = $this->stringList($seg['args']);
                    break;
                case 'except':
                    $except = $this->stringList($seg['args']);
                    break;
                case 'parameters':
                    $parameters = array_merge($parameters, $this->stringMap($seg['args'][0]->value ?? null));
                    break;
                case 'parameter':
                    $key = $this->stringArg($seg['args'], 0);
                    $value = $this->stringArg($seg['args'], 1);
                    if ($key !== null && $value !== null) {
                        $parameters[$key] = $value;
                    }
                    break;
                case 'shallow':
                    $shallow = true;
                    break;
                case 'names':
                    $value = $seg['args'][0]->value ?? null;
                    $names = $value instanceof String_ ? $value->value : $this->stringMap($value);
                    break;
            }
        }

        // Second pass: act on the terminal call(s).
        foreach ($segments as $seg) {
            if (in_array($seg['name'], self::VERBS, true)) {
                $this->addVerb([strtoupper($seg['name'])], $seg['args'], $localPrefix, $localMiddleware, $localController, $name);
            } elseif ($seg['name'] === 'any') {
                $this->addVerb(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $seg['args'], $localPrefix, $localMiddleware, $localController, $name);
            } elseif ($seg['name'] === 'match') {
                $this->addMatch($seg['args'], $localPrefix, $localMiddleware, $localController, $name);
            } elseif ($seg['name'] === 'resource' || $seg['name'] === 'apiResource') {
                $this->addResource($seg['args'], $localPrefix, $localMiddleware, $seg['name'] === 'apiResource', $only, $except, $parameters, $names, $shallow);
            } elseif ($seg['name'] === 'group') {
                $this->handleGroup($seg['args'], $localPrefix, $localMiddleware, $localController);
            }
        }
    }

    /**
     * @return list<array{name: string, args: array<int, Node\Arg>}>
     */
    private function flatten(StaticCall $root): array
    {
        $segments = [['name' => $root->name instanceof Node\Identifier ? $root->name->toString() : '', 'args' => Ast::args($root)]];

        // Walk up the parent chain of ->method() calls applied to this StaticCall.
        $current = $root->getAttribute('parent');
        while ($current instanceof MethodCall) {
            $segments[] = [
                'name' => $current->name instanceof Node\Identifier ? $current->name->toString() : '',
                'args' => Ast::args($current),
            ];
            $current = $current->getAttribute('parent');
        }

        return $segments;
    }

    /**
     * @param  list<string>  $methods
     * @param  array<int, Node\Arg>  $args
     * @param  list<string>  $middleware
     */
    private function addVerb(array $methods, array $args, string $prefix, array $middleware, ?string $controller, ?string $name): void
    {
        $uri = $this->stringArg($args, 0);

        if ($uri === null) {
            $this->skip(implode('|', $methods).' <dynamic>', 'Route URI is not a string literal; cannot be resolved statically.');

            return;
        }

        [$class, $method, $isClosure] = $this->resolveAction($args[1]->value ?? null, $controller);

        $this->routes[] = new RouteDefinition(
            httpMethods: $methods,
            uri: $this->joinPrefix($prefix, $uri),
            name: $name,
            controllerClass: $class,
            controllerMethod: $method,
            isClosure: $isClosure,
            middleware: array_values(array_unique($middleware)),
        );
    }

    /**
     * @param  array<int, Node\Arg>  $args
     * @param  list<string>  $middleware
     */
    private function addMatch(array $args, string $prefix, array $middleware, ?string $controller, ?string $name): void
    {
        $methods = array_map('strtoupper', $this->stringList([$args[0] ?? null]));
        if ($methods === []) {
            $this->skip('<dynamic verbs> '.($this->stringArg($args, 1) ?? '<dynamic>'), 'Route::match() verbs are not string literals; cannot be resolved statically.');

            return;
        }
        $rest = array_slice($args, 1);
        $this->addVerb($methods, $rest, $prefix, $middleware, $controller, $name);
    }

    /**
     * @param  array<int, Node\Arg>  $args
     * @param  list<string>  $middleware
     * @param  list<string>|null  $only
     * @param  list<string>|null  $except
     * @param  array<string, string>  $parameters  Resource segment => wildcard name.
     * @param  string|array<string, string>|null  $names  Name prefix, or action => name map.
     */
    private function addResource(array $args, string $prefix, array $middleware, bool $api, ?array $only = null, ?array $except = null, array $parameters = [], string|array|null $names = null, bool $shallow = false): void
    {
        $name = $this->stringArg($args, 0);
        $controller = $this->classArg($args, 1);

        if ($name === null || $controller === null) {
            $this->skip('resource '.($name ?? '<dynamic>'), 'Resource name or controller is not a literal; cannot be resolved statically.');

            return;
        }

        // Nested resources: 'photos.comments' => photos/{photo}/comments.
        $segments = explode('.', $name);
        $last = array_pop($segments);
        $base = '';
        foreach ($segments as $segment) {
            $base .= $segment.'/{'.$this->wildcard($segment, $parameters).'}/';
        }
        $base .= $last;
        $wildcard = '{'.$this->wildcard($last, $parameters).'}';

        foreach (self::RESOURCE_ACTIONS as $method => [$verbs, $hasWildcard, $suffix]) {
            if ($api && in_array($method, ['create', 'edit'], true)) {
                continue;
            }
            if ($only !== null && ! in_array($method, $only, true)) {
                continue;
            }
            if ($except !== null && in_array($method, $except, true)) {
                continue;
            }

            // Shallow nesting: member routes drop the parent prefix (comments/{comment}).
            $isShallow = $shallow && $hasWildcard && $segments !== [];
            $baseName = $isShallow ? $last : $name;
            $routeName = $baseName.'.'.$method;
            if (is_string($names)) {
                $routeName = $names.'.'.$method;
            } elseif (is_array($names) && isset($names[$method])) {
                $routeName = $names[$method];
            }

            $this->routes[] = new RouteDefinition(
                httpMethods: $verbs,
                uri: $this->joinPrefix($prefix, ($isShallow ? $last : $base).($hasWildcard ? '/'.$wildcard : '').$suffix),
                name: $routeName,
                controllerClass: $controller,
                controllerMethod: $method,
                isClosure: false,
                middleware: array_values(array_unique($middleware)),
            );
        }
    }

    /**
     * Laravel's default resource wildcard: singular, hyphens to underscores,
     * unless overridden through ->parameters().
     *
     * @param  array<string, string>  $parameters
     */
    private function wildcard(string $segment, array $parameters): string
    {
        $value = $parameters[$segment] ?? Str::singular($segment);

        return str_replace('-', '_', $value);
    }

    /**
     * @return array<string, string>
     */
    private function stringMap(?Node $value): array
    {
        $map = [];

        if ($value instanceof Array_) {
            foreach ($value->items as $item) {
                if ($item instanceof ArrayItem && $item->key instanceof String_ && $item->value instanceof String_) {
                    $map[$item->key->value] = $item->value->value;
                }
            }
        }

        return $map;
    }

    private function skip(string $route, string $reason): void
    {
        $this->skipped[] = ['route' => $route, 'reason' => $reason];
    }

    /**
     * @param  array<int, Node\Arg>  $args
     * @param  list<string>  $middleware
     */
    private function handleGroup(array $args, string $prefix, array $middleware, ?string $controller): void
    {
        foreach ($args as $arg) {
            if ($arg->value instanceof Array_) {
                [$prefix, $middleware] = $this->applyGroupAttributes($arg->value, $prefix, $middleware);
            }

            if ($arg->value instanceof Closure) {
                $this->walk($arg->value->stmts, $prefix, $middleware, $controller);
            }
        }
    }

    /**
     * @param  list<string>  $middleware
     * @return array{0: string, 1: list<string>}
     */
    private function applyGroupAttributes(Array_ $attributes, string $prefix, array $middleware): array
    {
        foreach ($attributes->items as $item) {
            if (! $item instanceof ArrayItem || ! $item->key instanceof String_) {
                continue;
            }

            if ($item->key->value === 'prefix' && $item->value instanceof String_) {
                $prefix = $this->joinPrefix($prefix, $item->value->value);
            }

            if ($item->key->value === 'middleware') {
                $middleware = array_merge($middleware, $this->valueToStringList($item->value));
            }
        }

        return [$prefix, $middleware];
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: bool}
     */
    private function resolveAction(?Node $action, ?string $controller): array
    {
        if ($action instanceof Array_ && count($action->items) === 2) {
            $class = $action->items[0]?->value;
            $method = $action->items[1]?->value;

            $classFqcn = $class instanceof ClassConstFetch && $class->class instanceof Node\Name
                ? ltrim($class->class->toString(), '\\')
                : null;
            $methodName = $method instanceof String_ ? $method->value : null;

            return [$classFqcn, $methodName, $classFqcn === null];
        }

        if ($action instanceof String_) {
            if (str_contains($action->value, '@')) {
                [$class, $method] = explode('@', $action->value, 2);

                return [ltrim($class, '\\'), $method, false];
            }

            // Bare method name with a group-level controller.
            if ($controller !== null) {
                return [$controller, $action->value, false];
            }
        }

        if ($action instanceof ClassConstFetch && $action->class instanceof Node\Name) {
            // Invokable controller: Route::get('/x', InvokableController::class)
            return [ltrim($action->class->toString(), '\\'), '__invoke', false];
        }

        return [null, null, true];
    }

    private function isRouteFacade(StaticCall $call): bool
    {
        $class = Ast::staticClass($call);

        return $class === 'Route'
            || $class === 'Illuminate\\Support\\Facades\\Route';
    }

    private function joinPrefix(string $prefix, ?string $segment): string
    {
        $segment ??= '';
        $joined = trim($prefix, '/').'/'.trim($segment, '/');

        return trim($joined, '/');
    }

    /**
     * @param  array<int, Node\Arg>  $args
     */
    private function stringArg(array $args, int $index): ?string
    {
        $value = $args[$index]->value ?? null;

        return $value instanceof String_ ? $value->value : null;
    }

    /**
     * @param  array<int, Node\Arg>  $args
     */
    private function classArg(array $args, int $index): ?string
    {
        $value = $args[$index]->value ?? null;

        if ($value instanceof ClassConstFetch && $value->class instanceof Node\Name) {
            return ltrim($value->class->toString(), '\\');
        }

        return null;
    }

    /**
     * @param  array<int, Node\Arg|null>  $args
     * @return list<string>
     */
    private function stringList(array $args): array
    {
        $values = [];

        foreach ($args as $arg) {
            if ($arg === null) {
                continue;
            }
            $values = array_merge($values, $this->valueToStringList($arg->value));
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private function valueToStringList(Node $value): array
    {
        if ($value instanceof String_) {
            return [$value->value];
        }

        if ($value instanceof Array_) {
            $out = [];
            foreach ($value->items as $item) {
                if ($item instanceof ArrayItem && $item->value instanceof String_) {
                    $out[] = $item->value->value;
                }
            }

            return $out;
        }

        return [];
    }
}
