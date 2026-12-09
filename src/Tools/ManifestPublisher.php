<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Turns a discovery report into a ToolManifest. Runs in the booted host app so
 * every bound entry point can be verified against the LIVE router.
 *
 * Qualification is fixed here and is NOT configurable: only `read` operations
 * with eligibility.read_ok = true and no conflict, reachable by a named/plain
 * GET controller route that still exists, are ever published. Config can only
 * narrow the set (tools.exclude, tools.include with auto_enable_reads = false).
 */
final class ManifestPublisher
{
    private const STALE = 'stale report: re-run ai:discover';

    private const PACKAGE_NAMESPACE = 'MohamedFayez\\AiAssistant\\';

    /**
     * @param  array<string, mixed>  $config  The `ai-assistant.tools` config.
     */
    public function __construct(
        private Router $router,
        private array $config,
        private string $packageVersion,
        private ?string $hashKey = null,
    ) {}

    /**
     * @param  array<string, mixed>  $report  Decoded discovery.json.
     *
     * @throws \InvalidArgumentException when the report is not a discovery report
     */
    public function publish(array $report, string $reportPath, string $reportSha256, string $generatedAt): ToolManifest
    {
        $operations = $report['operations'] ?? null;

        if (! is_array($operations)) {
            throw new \InvalidArgumentException('Not a discovery report: "operations" is missing.');
        }

        $schemaVersion = (string) ($report['meta']['schema_version'] ?? '');
        if (! str_starts_with($schemaVersion, '1.')) {
            throw new \InvalidArgumentException('Unsupported discovery report schema_version "'.$schemaVersion.'".');
        }

        $exclude = $this->patterns('exclude');
        $include = $this->patterns('include');
        $auto = (bool) ($this->config['auto_enable_reads'] ?? true);
        $descriptions = is_array($this->config['descriptions'] ?? null) ? $this->config['descriptions'] : [];

        $candidates = [];
        $skipped = [];

        foreach ($operations as $op) {
            if (! is_array($op) || ! is_string($op['slug'] ?? null) || $op['slug'] === '') {
                continue;
            }

            $slug = $op['slug'];
            $reason = $this->rejection($op, $slug, $auto, $include, $exclude);

            if ($reason === null) {
                [$bound, $reason] = $this->bind($op);

                if ($bound !== null) {
                    $candidates[] = [$op, $bound[0], $bound[1], $bound[2]];

                    continue;
                }
            }

            $skipped[] = ['slug' => $slug, 'reason' => (string) $reason];
        }

        $names = (new ToolNamer)->assign(array_map(static fn (array $c): string => $c[0]['slug'], $candidates));
        $tools = [];

        foreach ($candidates as [$op, $entry, $route, $built]) {
            $slug = $op['slug'];
            $uri = $route->uri();
            $text = isset($descriptions[$slug]) && is_string($descriptions[$slug])
                ? $descriptions[$slug]
                : trim(trim((string) ($op['description'] ?? '')).' Read-only. Returns JSON from GET '.$uri.'.');

            $tools[] = new ToolDefinition($names[$slug], $slug, $text, $built['schema'], [
                'method' => 'GET',
                'uri' => $uri,
                'route_name' => $route->getName(),
                'action' => $this->actionOf($route),
                'path_params' => $built['path_params'],
                'query_params' => $built['query_params'],
                'auth_guards' => $this->authGuards($route),
            ]);
        }

        return ToolManifest::create($generatedAt, $this->packageVersion, [
            'path' => $reportPath,
            'sha256' => $reportSha256,
            'generated_at' => (string) ($report['meta']['generated_at'] ?? ''),
        ], $tools, $skipped, $this->hashKey);
    }

    /**
     * Case-sensitive slug match; `*` is a wildcard.
     */
    public static function matches(string $slug, string $pattern): bool
    {
        $regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/s';

        return preg_match($regex, $slug) === 1;
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  list<string>  $include
     * @param  list<string>  $exclude
     */
    private function rejection(array $op, string $slug, bool $auto, array $include, array $exclude): ?string
    {
        $kind = $op['kind'] ?? null;

        if ($kind !== 'read') {
            return 'kind='.(is_string($kind) ? $kind : 'unknown');
        }

        if (($op['eligibility']['read_ok'] ?? false) !== true) {
            return 'not read_ok';
        }

        if (($op['has_conflict'] ?? true) !== false) {
            return 'conflicted';
        }

        foreach ($exclude as $pattern) {
            if (self::matches($slug, $pattern)) {
                return 'excluded by tools.exclude';
            }
        }

        if (! $auto) {
            foreach ($include as $pattern) {
                if (self::matches($slug, $pattern)) {
                    return null;
                }
            }

            return 'not in tools.include (auto_enable_reads=false)';
        }

        return null;
    }

    /**
     * Pick and verify the single entry point a tool is bound to.
     *
     * @param  array<string, mixed>  $op
     * @return array{0: ?array{0: array<string, mixed>, 1: Route, 2: array<string, mixed>}, 1: ?string}
     */
    private function bind(array $op): array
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

            return [[$op, $route, $built], null];
        }

        return [null, $reason];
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
            || $this->actionOf($route) !== $expected) {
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
     * The route's action as `Class@method` (an invokable controller is reported
     * by Laravel as just `Class`).
     */
    private function actionOf(Route $route): string
    {
        return self::routeAction($route);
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
     * @return list<string>
     */
    private function patterns(string $key): array
    {
        $value = $this->config[$key] ?? [];

        return is_array($value) ? array_values(array_filter(array_map('strval', $value), static fn (string $p): bool => $p !== '')) : [];
    }
}
