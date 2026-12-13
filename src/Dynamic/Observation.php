<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic;

/**
 * One validated `request` record: what a test observed of one request. Built only
 * through fromRecord(), which rejects anything outside the strict trace patterns.
 */
final class Observation
{
    private ?string $fingerprint = null;

    /**
     * @param  array{class: string, method: string, file: string, line: int}  $test
     * @param  list<string>  $methods
     * @param  list<string>  $middleware
     * @param  list<string>  $fakes
     * @param  array{authenticated: bool, guard: string|null}  $actor
     * @param  list<array{param: string, model: string, owner_column: string|null, owned_by_actor: bool|null}>  $bound
     * @param  list<array{ability: string, policy: string|null, policy_file_sha256: string|null, args: list<string>, on_bound: string|null, allowed: bool}>  $gates
     * @param  array{select: int, insert: int, update: int, delete: int, other: int, tables: list<string>, actor_bound_tables: list<string>, connections: list<string>, writes: list<array{table: string, verb: string, in_action: bool|null}>}  $queries
     * @param  array{events: list<string>, jobs: list<string>, mail: list<string>, notifications: list<string>}  $sideEffects
     * @param  list<array{class: string, sha256: string}>  $formRequests  FormRequest classes of the action and their file hashes (staleness).
     */
    public function __construct(
        public array $test,
        public array $methods,
        public string $uri,
        public ?string $routeName,
        public string $action,
        public array $middleware,
        public ?string $actionFileSha256,
        public ?int $status,
        public bool $viaGateway,
        public bool $middlewareAltered,
        public array $fakes,
        public array $actor,
        public array $bound,
        public array $gates,
        public array $queries,
        public array $sideEffects,
        public string $file = '',
        public array $formRequests = [],
    ) {}

    /**
     * @param  array<string, mixed>  $r
     *
     * @throws \InvalidArgumentException With the reason the record is rejected.
     */
    public static function fromRecord(array $r, string $file = ''): self
    {
        $test = self::arr($r, 'test');
        if (! TraceFormat::isClass($test['class'] ?? null)
            || ! is_string($test['method'] ?? null) || preg_match('/^[A-Za-z0-9_]{1,200}$/D', $test['method']) !== 1
            || ! TraceFormat::isRelativePath($test['file'] ?? null)
            || ! is_int($test['line'] ?? null) || $test['line'] < 0 || $test['line'] > 10000000) {
            throw new \InvalidArgumentException('invalid test location');
        }

        $route = self::arr($r, 'route');
        $methods = self::strings($route, 'methods', [TraceFormat::class, 'isMethod'], 'route.methods');
        if (! TraceFormat::isUri($route['uri'] ?? null)) {
            throw new \InvalidArgumentException('invalid route.uri');
        }
        if (! TraceFormat::isAction($route['action'] ?? null)) {
            throw new \InvalidArgumentException('invalid route.action');
        }
        $name = $route['name'] ?? null;
        if ($name !== null && ! TraceFormat::isAbility($name)) {
            throw new \InvalidArgumentException('invalid route.name');
        }
        $middleware = self::strings($route, 'middleware', [TraceFormat::class, 'isMiddleware'], 'route.middleware');
        $actionSha = $route['action_file_sha256'] ?? null;
        if ($actionSha !== null && ! TraceFormat::isSha256($actionSha)) {
            throw new \InvalidArgumentException('invalid route.action_file_sha256');
        }

        $formRequests = [];
        if (array_key_exists('form_requests', $route)) {
            foreach (self::list($route, 'form_requests') as $item) {
                if (! is_array($item) || ! TraceFormat::isClass($item['class'] ?? null) || ! TraceFormat::isSha256($item['sha256'] ?? null)) {
                    throw new \InvalidArgumentException('invalid route.form_requests');
                }
                $formRequests[] = ['class' => $item['class'], 'sha256' => $item['sha256']];
            }
        }

        $status = $r['status'] ?? null;
        if ($status !== null && (! is_int($status) || $status < 100 || $status > 599)) {
            throw new \InvalidArgumentException('invalid status');
        }

        $viaGateway = self::bool($r, 'via_gateway');
        $altered = self::bool($r, 'middleware_altered');
        $fakes = self::strings($r, 'fakes', static fn ($v): bool => is_string($v) && preg_match('/^[A-Za-z]{1,32}$/D', $v) === 1, 'fakes');

        $actor = self::arr($r, 'actor');
        $guard = $actor['guard'] ?? null;
        if (! is_bool($actor['authenticated'] ?? null) || ($guard !== null && ! TraceFormat::isAbility($guard))) {
            throw new \InvalidArgumentException('invalid actor');
        }

        $bound = [];
        foreach (self::list($r, 'bound') as $item) {
            $owned = is_array($item) ? ($item['owned_by_actor'] ?? null) : null;
            $column = is_array($item) ? ($item['owner_column'] ?? null) : null;
            if (! is_array($item) || ! TraceFormat::isParam($item['param'] ?? null) || ! TraceFormat::isClass($item['model'] ?? null)
                || ($column !== null && ! TraceFormat::isColumn($column)) || ($owned !== null && ! is_bool($owned))) {
                throw new \InvalidArgumentException('invalid bound entry');
            }
            $bound[] = ['param' => $item['param'], 'model' => $item['model'], 'owner_column' => $column, 'owned_by_actor' => $owned];
        }

        $gates = [];
        foreach (self::list($r, 'gates') as $item) {
            if (! is_array($item) || ! TraceFormat::isAbility($item['ability'] ?? null) || ! is_bool($item['allowed'] ?? null)) {
                throw new \InvalidArgumentException('invalid gate entry');
            }
            $policy = $item['policy'] ?? null;
            $policySha = $item['policy_file_sha256'] ?? null;
            $onBound = $item['on_bound'] ?? null;
            if (($policy !== null && ! TraceFormat::isClass($policy)) || ($policySha !== null && ! TraceFormat::isSha256($policySha))
                || ($onBound !== null && ! TraceFormat::isParam($onBound))) {
                throw new \InvalidArgumentException('invalid gate entry');
            }
            $gates[] = [
                'ability' => $item['ability'],
                'policy' => $policy,
                'policy_file_sha256' => $policySha,
                'args' => self::strings($item, 'args', [TraceFormat::class, 'isClass'], 'gate.args'),
                'on_bound' => $onBound,
                'allowed' => $item['allowed'],
            ];
        }

        $q = self::arr($r, 'queries');
        $counts = [];
        foreach (['select', 'insert', 'update', 'delete', 'other'] as $verb) {
            if (! is_int($q[$verb] ?? null) || $q[$verb] < 0) {
                throw new \InvalidArgumentException("invalid queries.{$verb}");
            }
            $counts[$verb] = $q[$verb];
        }
        $writes = [];
        foreach (self::list($q, 'writes') as $item) {
            $inAction = is_array($item) ? ($item['in_action'] ?? null) : null;
            if (! is_array($item) || ! TraceFormat::isTable($item['table'] ?? null)
                || ! in_array($item['verb'] ?? null, ['insert', 'update', 'delete'], true) || ($inAction !== null && ! is_bool($inAction))) {
                throw new \InvalidArgumentException('invalid write entry');
            }
            $writes[] = ['table' => $item['table'], 'verb' => $item['verb'], 'in_action' => $inAction];
        }
        $queries = $counts + [
            'tables' => self::strings($q, 'tables', [TraceFormat::class, 'isTable'], 'queries.tables'),
            'actor_bound_tables' => self::strings($q, 'actor_bound_tables', [TraceFormat::class, 'isTable'], 'queries.actor_bound_tables'),
            'connections' => self::strings($q, 'connections', [TraceFormat::class, 'isAbility'], 'queries.connections'),
            'writes' => $writes,
        ];

        $s = self::arr($r, 'side_effects');
        $sideEffects = [
            'events' => self::strings($s, 'events', [TraceFormat::class, 'isClass'], 'side_effects.events'),
            'jobs' => self::strings($s, 'jobs', [TraceFormat::class, 'isClass'], 'side_effects.jobs'),
            'mail' => self::strings($s, 'mail', [TraceFormat::class, 'isClass'], 'side_effects.mail'),
            'notifications' => self::strings($s, 'notifications', [TraceFormat::class, 'isNotification'], 'side_effects.notifications'),
        ];

        return new self(
            ['class' => $test['class'], 'method' => $test['method'], 'file' => $test['file'], 'line' => $test['line']],
            $methods,
            $route['uri'],
            $name,
            $route['action'],
            $middleware,
            $actionSha,
            $status,
            $viaGateway,
            $altered,
            $fakes,
            ['authenticated' => $actor['authenticated'], 'guard' => $guard],
            $bound,
            $gates,
            $queries,
            $sideEffects,
            $file,
            $formRequests,
        );
    }

    /** Stable identity of the observed content (the file it came from is not part of it). */
    public function fingerprint(): string
    {
        return $this->fingerprint ??= hash('sha1', (string) json_encode($this->toArray()));
    }

    /** Matching key: action and URI pattern (methods are compared separately). */
    public function routeKey(): string
    {
        return $this->action.'|'.$this->uri;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $route = [
            'methods' => $this->methods, 'uri' => $this->uri, 'name' => $this->routeName, 'action' => $this->action,
            'middleware' => $this->middleware, 'action_file_sha256' => $this->actionFileSha256,
        ];
        if ($this->formRequests !== []) {
            $route['form_requests'] = $this->formRequests;
        }

        return [
            'test' => $this->test,
            'route' => $route,
            'status' => $this->status,
            'via_gateway' => $this->viaGateway,
            'middleware_altered' => $this->middlewareAltered,
            'fakes' => $this->fakes,
            'actor' => $this->actor,
            'bound' => $this->bound,
            'gates' => $this->gates,
            'queries' => $this->queries,
            'side_effects' => $this->sideEffects,
        ];
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private static function arr(array $source, string $key): array
    {
        if (! is_array($source[$key] ?? null)) {
            throw new \InvalidArgumentException("missing {$key}");
        }

        return $source[$key];
    }

    /**
     * @param  array<string, mixed>  $source
     * @return list<mixed>
     */
    private static function list(array $source, string $key): array
    {
        $value = $source[$key] ?? null;
        if (! is_array($value) || ($value !== [] && array_keys($value) !== range(0, count($value) - 1))) {
            throw new \InvalidArgumentException("{$key} must be a list");
        }
        if (count($value) > TraceFormat::MAX_LIST) {
            throw new \InvalidArgumentException("{$key} exceeds ".TraceFormat::MAX_LIST.' entries');
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $source
     * @return list<string>
     */
    private static function strings(array $source, string $key, callable $valid, string $label): array
    {
        $items = self::list($source, $key);
        foreach ($items as $item) {
            if (! $valid($item)) {
                throw new \InvalidArgumentException("invalid entry in {$label}");
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private static function bool(array $source, string $key): bool
    {
        if (! is_bool($source[$key] ?? null)) {
            throw new \InvalidArgumentException("{$key} must be a boolean");
        }

        return $source[$key];
    }
}
