<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Picks and verifies the single entry point a tool is bound to, against the
 * LIVE router (extracted unchanged from ManifestPublisher in 1.2).
 */
final class OperationBinder
{
    public const STALE = 'stale report: re-run ai:discover';

    /** The only verbs a write tool can be bound to. */
    public const WRITE_VERBS = ['POST', 'PUT', 'PATCH'];

    public const DELETE_ONLY = 'destructive route must be DELETE only';

    private const PACKAGE_NAMESPACE = 'MohamedFayez\\AiAssistant\\';

    public function __construct(private Router $router) {}

    /**
     * @param  array<string, mixed>  $op
     * @return array{0: ?array{route: Route, built: array<string, mixed>, binding: array<string, mixed>, authz_middleware: list<string>}, 1: ?string} [bound, reason]
     */
    public function bind(array $op): array
    {
        $entries = is_array($op['entry_points'] ?? null) ? $op['entry_points'] : [];
        $named = [];
        $plain = [];
        $reason = 'no GET entry point';

        foreach ($entries as $entry) {
            if (! is_array($entry) || ($entry['type'] ?? null) !== 'route') {
                continue;
            }

            if (! in_array('GET', (array) ($entry['http_methods'] ?? []), true)) {
                continue;
            }

            if (($entry['is_closure'] ?? false) === true || ! is_string($entry['controller_class'] ?? null) || ! is_string($entry['controller_method'] ?? null)) {
                $reason = 'closure entry point';

                continue;
            }

            if (str_starts_with(ltrim($entry['controller_class'], '\\'), self::PACKAGE_NAMESPACE)) {
                $reason = 'package-internal route';

                continue;
            }

            if (is_string($entry['name'] ?? null) && $entry['name'] !== '') {
                $named[] = $entry;
            } else {
                $plain[] = $entry;
            }
        }

        foreach (array_merge($named, $plain) as $entry) {
            [$route, $why] = $this->liveRoute($entry);

            if ($route === null) {
                $reason = (string) $why;

                continue;
            }

            try {
                $built = (new SchemaBuilder)->build($route, is_array($op['parameters'] ?? null) ? $op['parameters'] : []);
            } catch (\InvalidArgumentException $e) {
                $reason = $e->getMessage();

                continue;
            }

            return [[
                'route' => $route,
                'built' => $built,
                'binding' => [
                    'method' => 'GET',
                    'uri' => $route->uri(),
                    'route_name' => $route->getName(),
                    'action' => self::routeAction($route),
                    'path_params' => $built['path_params'],
                    'query_params' => $built['query_params'],
                    'auth_guards' => $this->authGuards($route),
                ],
                'authz_middleware' => $this->authzMiddleware($route),
            ], null];
        }

        return [null, $reason];
    }

    /**
     * Like bind(), for a WRITE: the live route must be POST / PUT / PATCH only (never mixed with
     * GET or DELETE), carry authentication middleware, and have an input schema the model can
     * fully express (SchemaBuilder::buildWrite). The bound method is PATCH for a PUT|PATCH route.
     *
     * @param  array<string, mixed>  $op
     * @return array{0: ?array{route: Route, built: array<string, mixed>, binding: array<string, mixed>, authz_middleware: list<string>}, 1: ?string} [bound, reason]
     */
    public function bindWrite(array $op): array
    {
        $entries = is_array($op['entry_points'] ?? null) ? $op['entry_points'] : [];
        $named = [];
        $plain = [];
        $reason = 'no write entry point';

        foreach ($entries as $entry) {
            if (! is_array($entry) || ($entry['type'] ?? null) !== 'route') {
                continue;
            }

            if (array_intersect(self::WRITE_VERBS, array_map('strval', (array) ($entry['http_methods'] ?? []))) === []) {
                continue;
            }

            if (($entry['is_closure'] ?? false) === true || ! is_string($entry['controller_class'] ?? null) || ! is_string($entry['controller_method'] ?? null)) {
                $reason = 'closure entry point';

                continue;
            }

            if (str_starts_with(ltrim($entry['controller_class'], '\\'), self::PACKAGE_NAMESPACE)) {
                $reason = 'package-internal route';

                continue;
            }

            if (is_string($entry['name'] ?? null) && $entry['name'] !== '') {
                $named[] = $entry;
            } else {
                $plain[] = $entry;
            }
        }

        foreach (array_merge($named, $plain) as $entry) {
            [$route, $why] = $this->liveWriteRoute($entry);

            if ($route === null) {
                $reason = (string) $why;

                continue;
            }

            $methods = array_values(array_diff($route->methods(), ['HEAD']));
            $method = in_array('PATCH', $methods, true) ? 'PATCH' : $methods[0];

            try {
                $built = (new SchemaBuilder)->buildWrite($route, is_array($op['parameters'] ?? null) ? $op['parameters'] : []);
            } catch (\InvalidArgumentException $e) {
                $reason = $e->getMessage();

                continue;
            }

            return [[
                'route' => $route,
                'built' => $built,
                'binding' => [
                    'method' => $method,
                    'uri' => $route->uri(),
                    'route_name' => $route->getName(),
                    'action' => self::routeAction($route),
                    'path_params' => $built['path_params'],
                    'query_params' => [],
                    'body_params' => $built['body_params'],
                    'auth_guards' => $this->authGuards($route),
                ],
                'authz_middleware' => $this->authzMiddleware($route),
            ], null];
        }

        return [null, $reason];
    }

    /**
     * Like bind(), for a DESTRUCTIVE operation (ADR 0015 §2): a live route that is DELETE only, with auth
     * middleware, whose action parameter is typed with the soft-deleted model and bound from a path placeholder,
     * and whose input is path parameters only (SchemaBuilder::buildDestructive).
     *
     * @param  array<string, mixed>  $op
     * @return array{0: ?array{route: Route, built: array<string, mixed>, binding: array<string, mixed>, authz_middleware: list<string>}, 1: ?string} [bound, reason]
     */
    public function bindDestructive(array $op): array
    {
        $soft = is_array($op['soft_delete'] ?? null) ? $op['soft_delete'] : [];
        $model = $soft['model'] ?? null;
        $param = $soft['param'] ?? null;
        $placeholder = $soft['placeholder'] ?? null;

        if (! is_string($model) || $model === '' || ! is_string($param) || $param === '' || ! is_string($placeholder) || $placeholder === '') {
            return [null, 'the discovery report has no soft-delete binding; re-run ai:discover'];
        }

        $entries = is_array($op['entry_points'] ?? null) ? $op['entry_points'] : [];
        $named = [];
        $plain = [];
        $reason = self::DELETE_ONLY;

        foreach ($entries as $entry) {
            if (! is_array($entry) || ($entry['type'] ?? null) !== 'route') {
                continue;
            }

            if (! in_array('DELETE', array_map('strval', (array) ($entry['http_methods'] ?? [])), true)) {
                continue;
            }

            if (($entry['is_closure'] ?? false) === true || ! is_string($entry['controller_class'] ?? null) || ! is_string($entry['controller_method'] ?? null)) {
                $reason = 'closure entry point';

                continue;
            }

            if (str_starts_with(ltrim($entry['controller_class'], '\\'), self::PACKAGE_NAMESPACE)) {
                $reason = 'package-internal route';

                continue;
            }

            if (is_string($entry['name'] ?? null) && $entry['name'] !== '') {
                $named[] = $entry;
            } else {
                $plain[] = $entry;
            }
        }

        foreach (array_merge($named, $plain) as $entry) {
            [$route, $why] = $this->liveDestructiveRoute($entry);

            if ($route === null) {
                $reason = (string) $why;

                continue;
            }

            try {
                $built = (new SchemaBuilder)->buildDestructive($route, is_array($op['parameters'] ?? null) ? $op['parameters'] : []);
            } catch (\InvalidArgumentException $e) {
                $reason = $e->getMessage();

                continue;
            }

            if (! in_array($placeholder, $built['path_params'], true)) {
                $reason = 'the bound parameter '.$placeholder.' is not a route parameter';

                continue;
            }

            if (! $this->signatureTyped($route, $param, $model)) {
                $reason = 'the action parameter $'.$param.' is not typed '.$this->shortName($model).' on the live route';

                continue;
            }

            return [[
                'route' => $route,
                'built' => $built,
                'binding' => [
                    'method' => 'DELETE',
                    'uri' => $route->uri(),
                    'route_name' => $route->getName(),
                    'action' => self::routeAction($route),
                    'path_params' => $built['path_params'],
                    'query_params' => [],
                    'body_params' => [],
                    'auth_guards' => $this->authGuards($route),
                    'soft_delete' => ['model' => ltrim($model, '\\'), 'param' => $param, 'placeholder' => $placeholder],
                ],
                'authz_middleware' => $this->authzMiddleware($route),
            ], null];
        }

        return [null, $reason];
    }

    /**
     * The route's action as `Class@method` (an invokable controller is reported
     * by Laravel as just `Class`).
     */
    public static function routeAction(Route $route): string
    {
        $action = ltrim($route->getActionName(), '\\');

        if ($action === 'Closure') {
            return $action;
        }

        return str_contains($action, '@') ? $action : $action.'@__invoke';
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{0: ?Route, 1: ?string}
     */
    private function liveRoute(array $entry): array
    {
        $routes = $this->router->getRoutes();
        $uri = ltrim((string) ($entry['uri'] ?? ''), '/');
        $route = null;

        if (is_string($entry['name'] ?? null) && $entry['name'] !== '') {
            $route = $routes->getByName($entry['name']);
        }

        if ($route === null) {
            foreach ($routes->get('GET') ?? [] as $candidate) {
                if (ltrim($candidate->uri(), '/') === $uri) {
                    $route = $candidate;
                    break;
                }
            }
        }

        if ($route === null) {
            return [null, self::STALE.' (route not found)'];
        }

        $expected = ltrim((string) $entry['controller_class'], '\\').'@'.$entry['controller_method'];

        if (! in_array('GET', $route->methods(), true)
            || ltrim($route->uri(), '/') !== $uri
            || self::routeAction($route) !== $expected) {
            return [null, self::STALE];
        }

        if ($route->getAction('uses') instanceof \Closure) {
            return [null, 'closure entry point'];
        }

        if ($route->getDomain() !== null && str_contains((string) $route->getDomain(), '{')) {
            return [null, 'domain route parameters are not supported'];
        }

        return [$route, null];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{0: ?Route, 1: ?string}
     */
    private function liveWriteRoute(array $entry): array
    {
        $routes = $this->router->getRoutes();
        $uri = ltrim((string) ($entry['uri'] ?? ''), '/');
        $route = null;

        if (is_string($entry['name'] ?? null) && $entry['name'] !== '') {
            $route = $routes->getByName($entry['name']);
        }

        if ($route === null) {
            foreach ($routes->getRoutes() as $candidate) {
                if (ltrim($candidate->uri(), '/') === $uri && array_intersect(self::WRITE_VERBS, $candidate->methods()) !== []) {
                    $route = $candidate;
                    break;
                }
            }
        }

        if ($route === null) {
            return [null, self::STALE.' (route not found)'];
        }

        $expected = ltrim((string) $entry['controller_class'], '\\').'@'.$entry['controller_method'];

        if (ltrim($route->uri(), '/') !== $uri || self::routeAction($route) !== $expected) {
            return [null, self::STALE];
        }

        $methods = array_values(array_diff($route->methods(), ['HEAD']));

        if ($methods === [] || array_diff($methods, self::WRITE_VERBS) !== []) {
            return [null, 'mixed-verb write route'];
        }

        if ($route->getAction('uses') instanceof \Closure) {
            return [null, 'closure entry point'];
        }

        if ($route->getDomain() !== null && str_contains((string) $route->getDomain(), '{')) {
            return [null, 'domain route parameters are not supported'];
        }

        if (! $this->hasAuthMiddleware($route)) {
            return [null, 'write route has no auth middleware'];
        }

        return [$route, null];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{0: ?Route, 1: ?string}
     */
    private function liveDestructiveRoute(array $entry): array
    {
        $routes = $this->router->getRoutes();
        $uri = ltrim((string) ($entry['uri'] ?? ''), '/');
        $route = null;

        if (is_string($entry['name'] ?? null) && $entry['name'] !== '') {
            $route = $routes->getByName($entry['name']);
        }

        if ($route === null) {
            foreach ($routes->getRoutes() as $candidate) {
                if (ltrim($candidate->uri(), '/') === $uri && in_array('DELETE', $candidate->methods(), true)) {
                    $route = $candidate;
                    break;
                }
            }
        }

        if ($route === null) {
            return [null, self::STALE.' (route not found)'];
        }

        $expected = ltrim((string) $entry['controller_class'], '\\').'@'.$entry['controller_method'];

        if (ltrim($route->uri(), '/') !== $uri || self::routeAction($route) !== $expected) {
            return [null, self::STALE];
        }

        if (array_values(array_diff($route->methods(), ['HEAD'])) !== ['DELETE']) {
            return [null, self::DELETE_ONLY];
        }

        if ($route->getAction('uses') instanceof \Closure) {
            return [null, 'closure entry point'];
        }

        if ($route->getDomain() !== null && str_contains((string) $route->getDomain(), '{')) {
            return [null, 'domain route parameters are not supported'];
        }

        if (! $this->hasAuthMiddleware($route)) {
            return [null, 'destructive route has no auth middleware'];
        }

        return [$route, null];
    }

    /**
     * Is the live action parameter `$param` typed exactly `$model`? `signatureParameters()` is called without
     * arguments: its signature differs between Laravel 8-10 and 11+.
     */
    private function signatureTyped(Route $route, string $param, string $model): bool
    {
        try {
            foreach ($route->signatureParameters() as $parameter) {
                $type = $parameter->getType();

                if ($parameter->getName() === $param && $type instanceof \ReflectionNamedType && ! $type->isBuiltin()
                    && ltrim($type->getName(), '\\') === ltrim($model, '\\')) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    private function shortName(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }

    private function hasAuthMiddleware(Route $route): bool
    {
        try {
            $middleware = $route->gatherMiddleware();
        } catch (\Throwable) {
            $middleware = $route->middleware();
        }

        foreach ($middleware as $m) {
            if (is_string($m) && in_array(ltrim(explode(':', $m, 2)[0], '\\'), ['auth', 'Illuminate\\Auth\\Middleware\\Authenticate'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Guards named by the route's auth / auth:a,b middleware ([] = default guard).
     *
     * @return list<string>
     */
    private function authGuards(Route $route): array
    {
        try {
            $middleware = $route->gatherMiddleware();
        } catch (\Throwable) {
            $middleware = $route->middleware();
        }

        $guards = [];

        foreach ($middleware as $m) {
            if (! is_string($m)) {
                continue;
            }

            [$name, $params] = array_pad(explode(':', $m, 2), 2, '');

            if ($name !== 'auth' && ltrim($name, '\\') !== 'Illuminate\\Auth\\Middleware\\Authenticate') {
                continue;
            }

            foreach (explode(',', $params) as $guard) {
                $guard = trim($guard);
                if ($guard !== '' && ! in_array($guard, $guards, true)) {
                    $guards[] = $guard;
                }
            }
        }

        return $guards;
    }

    /**
     * Authorization-relevant middleware (`can:*`, role / permission / ability
     * style, verified, signed...), sorted. Part of the override fingerprint only:
     * it is not published.
     *
     * @return list<string>
     */
    private function authzMiddleware(Route $route): array
    {
        try {
            $middleware = $route->gatherMiddleware();
        } catch (\Throwable) {
            $middleware = $route->middleware();
        }

        $out = [];

        foreach ($middleware as $m) {
            if (is_string($m) && preg_match('/^(?:can|cannot|role|roles|permission|permissions|ability|abilities|role_or_permission|verified|signed|password\.confirm)(?::|$)|^\\\\?Illuminate\\\\Auth\\\\Middleware\\\\Authorize\b/i', $m) === 1) {
                $out[$m] = $m;
            }
        }

        $out = array_values($out);
        sort($out);

        return $out;
    }
}
