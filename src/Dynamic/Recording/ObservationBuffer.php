<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic\Recording;

use MohamedFayez\AiAssistant\Dynamic\TraceFormat;

/**
 * Mutable per-request accumulator, from the matched route to the end of the request.
 * Everything that enters is validated against the trace patterns (anything else is
 * dropped), every list is capped, and no value (SQL, binding, id, header) is ever
 * accepted: only names, booleans and counts.
 */
final class ObservationBuffer
{
    /** @var array{class: string, method: string, file: string, line: int}|null */
    private ?array $test;

    /** @var array<string, mixed> */
    private array $route;

    private bool $viaGateway;

    /** @var list<string> */
    private array $guards;

    private ?string $controllerClass;

    private ?string $controllerMethod;

    private ?int $status = null;

    private bool $middlewareAltered = false;

    /** @var list<string> */
    private array $fakes = [];

    /** @var array{authenticated: bool, guard: string|null} */
    private array $actor = ['authenticated' => false, 'guard' => null];

    /** @var list<array<string, mixed>> */
    private array $bound = [];

    /** @var list<array<string, mixed>> */
    private array $gates = [];

    /** @var array<string, int> */
    private array $counts = ['select' => 0, 'insert' => 0, 'update' => 0, 'delete' => 0, 'other' => 0];

    /** @var array<string, true> */
    private array $tables = [];

    /** @var array<string, true> */
    private array $actorBoundTables = [];

    /** @var array<string, true> */
    private array $connections = [];

    /** @var array<string, array{table: string, verb: string, in_action: bool|null}> */
    private array $writes = [];

    /** @var array<string, array<string, true>> */
    private array $sideEffects = ['events' => [], 'jobs' => [], 'mail' => [], 'notifications' => []];

    /**
     * @param  array{class: string, method: string, file: string, line: int}|null  $test
     * @param  array<string, mixed>  $route  methods, uri, name, action, middleware, action_file_sha256, form_requests
     * @param  list<string>  $guards  Guards of the route's auth middleware (empty = default guard).
     */
    public function __construct(?array $test, array $route, bool $viaGateway, array $guards, ?string $controllerClass, ?string $controllerMethod)
    {
        $this->test = $test;
        $this->route = $route;
        $this->viaGateway = $viaGateway;
        $this->guards = $guards;
        $this->controllerClass = $controllerClass;
        $this->controllerMethod = $controllerMethod;
    }

    /** @return list<string> */
    public function guards(): array
    {
        return $this->guards;
    }

    public function controllerClass(): ?string
    {
        return $this->controllerClass;
    }

    public function controllerMethod(): ?string
    {
        return $this->controllerMethod;
    }

    /**
     * @param  list<string>  $argClasses
     * @param  list<object>  $argModels  Kept only until finalize(), to resolve on_bound.
     */
    public function addGate(string $ability, ?string $policy, ?string $policyFileSha256, array $argClasses, array $argModels, bool $allowed): void
    {
        if (! TraceFormat::isAbility($ability)) {
            return;
        }

        $this->gates[] = [
            'ability' => $ability,
            'policy' => TraceFormat::isClass($policy) ? $policy : null,
            'policy_file_sha256' => TraceFormat::isSha256($policyFileSha256) ? $policyFileSha256 : null,
            'args' => array_values(array_filter($argClasses, [TraceFormat::class, 'isClass'])),
            'on_bound' => null,
            'allowed' => $allowed,
            '_models' => $argModels,
        ];
    }

    /**
     * @param  list<string>  $tables
     */
    public function addQuery(string $verb, array $tables, string $connection, bool $actorBound, ?bool $inAction): void
    {
        $this->counts[array_key_exists($verb, $this->counts) ? $verb : 'other']++;

        if (TraceFormat::isAbility($connection)) {
            $this->connections[$connection] = true;
        }

        foreach ($tables as $table) {
            if (! TraceFormat::isTable($table)) {
                continue;
            }
            $this->tables[$table] = true;
            if ($actorBound) {
                $this->actorBoundTables[$table] = true;
            }
            if (in_array($verb, ['insert', 'update', 'delete'], true)) {
                $this->writes[$verb.'|'.$table.'|'.var_export($inAction, true)] = ['table' => $table, 'verb' => $verb, 'in_action' => $inAction];
            }
        }
    }

    public function addEvent(string $class): void
    {
        $this->addSideEffect('events', $class, TraceFormat::isClass($class));
    }

    public function addJob(string $class): void
    {
        $this->addSideEffect('jobs', $class, TraceFormat::isClass($class));
    }

    public function addMail(string $class): void
    {
        $this->addSideEffect('mail', $class, TraceFormat::isClass($class));
    }

    /** "Class" or "Class:channel". */
    public function addNotification(string $notification): void
    {
        $this->addSideEffect('notifications', $notification, TraceFormat::isNotification($notification));
    }

    /**
     * @param  array{authenticated: bool, guard: string|null}  $actor
     * @param  list<array{param: string, model: string, owner_column: string|null, owned_by_actor: bool|null}>  $bound
     * @param  array<string, object>  $boundModels  Route parameter name => model instance.
     * @param  list<string>  $fakes
     */
    public function finalize(?int $status, array $actor, array $bound, array $boundModels, bool $middlewareAltered, array $fakes): void
    {
        $this->status = $status !== null && $status >= 100 && $status <= 599 ? $status : null;
        $this->actor = [
            'authenticated' => $actor['authenticated'],
            'guard' => TraceFormat::isAbility($actor['guard']) ? $actor['guard'] : null,
        ];
        $this->middlewareAltered = $middlewareAltered;
        $this->fakes = array_values(array_unique(array_filter($fakes, static fn ($f): bool => is_string($f) && preg_match('/^[A-Za-z]{1,32}$/D', $f) === 1)));
        sort($this->fakes);

        $this->bound = [];
        foreach ($bound as $item) {
            if (TraceFormat::isParam($item['param']) && TraceFormat::isClass($item['model'])) {
                $this->bound[] = [
                    'param' => $item['param'],
                    'model' => $item['model'],
                    'owner_column' => TraceFormat::isColumn($item['owner_column']) ? $item['owner_column'] : null,
                    'owned_by_actor' => $item['owned_by_actor'],
                ];
            }
        }

        foreach ($this->gates as $i => $gate) {
            foreach ($boundModels as $param => $model) {
                foreach ($gate['_models'] as $argument) {
                    if (method_exists($model, 'is') && $model->is($argument) && TraceFormat::isParam($param)) {
                        $this->gates[$i]['on_bound'] = (string) $param;
                        break 2;
                    }
                }
            }
        }
    }

    /**
     * @return array<string, mixed>|null Null when the observation cannot be expressed in the trace format.
     */
    public function toRecord(): ?array
    {
        if ($this->test === null) {
            return null;
        }

        $route = $this->route;
        if (! TraceFormat::isUri($route['uri'] ?? null) || ! TraceFormat::isAction($route['action'] ?? null)) {
            return null;
        }

        [$methods, $methodsCut] = $this->cap(array_values(array_filter((array) ($route['methods'] ?? []), [TraceFormat::class, 'isMethod'])));
        [$middleware, $middlewareCut] = $this->cap(array_values(array_filter((array) ($route['middleware'] ?? []), [TraceFormat::class, 'isMiddleware'])));
        [$bound, $boundCut] = $this->cap($this->bound);
        [$gates, $gatesCut] = $this->cap(array_map(static function (array $gate): array {
            unset($gate['_models']);

            return $gate;
        }, $this->gates));

        $tables = array_keys($this->tables);
        $actorTables = array_keys($this->actorBoundTables);
        $connections = array_keys($this->connections);
        sort($tables);
        sort($actorTables);
        sort($connections);
        $writes = array_values($this->writes);
        usort($writes, static fn (array $a, array $b): int => strcmp($a['verb'].$a['table'], $b['verb'].$b['table']));

        [$tables, $tablesCut] = $this->cap($tables);
        [$actorTables] = $this->cap($actorTables);
        [$connections] = $this->cap($connections);
        [$writes, $writesCut] = $this->cap($writes);

        $queries = $this->counts + [
            'tables' => $tables,
            'actor_bound_tables' => $actorTables,
            'connections' => $connections,
            'writes' => $writes,
        ];
        if ($tablesCut) {
            $queries['tables_truncated'] = true;
        }
        if ($writesCut) {
            $queries['writes_truncated'] = true;
        }

        $sideEffects = [];
        foreach ($this->sideEffects as $kind => $items) {
            $names = array_keys($items);
            sort($names);
            [$names, $cut] = $this->cap($names);
            $sideEffects[$kind] = $names;
            if ($cut) {
                $sideEffects[$kind.'_truncated'] = true;
            }
        }

        $record = [
            'type' => 'request',
            'test' => $this->test,
            'route' => [
                'methods' => $methods,
                'uri' => $route['uri'],
                'name' => TraceFormat::isAbility($route['name'] ?? null) ? $route['name'] : null,
                'action' => $route['action'],
                'middleware' => $middleware,
                'action_file_sha256' => TraceFormat::isSha256($route['action_file_sha256'] ?? null) ? $route['action_file_sha256'] : null,
            ],
            'status' => $this->status,
            'via_gateway' => $this->viaGateway,
            'middleware_altered' => $this->middlewareAltered,
            'fakes' => $this->fakes,
            'actor' => $this->actor,
            'bound' => $bound,
            'gates' => $gates,
            'queries' => $queries,
            'side_effects' => $sideEffects,
        ];

        $formRequests = [];
        foreach ((array) ($route['form_requests'] ?? []) as $item) {
            if (is_array($item) && TraceFormat::isClass($item['class'] ?? null) && TraceFormat::isSha256($item['sha256'] ?? null)) {
                $formRequests[] = ['class' => $item['class'], 'sha256' => $item['sha256']];
            }
        }
        if ($formRequests !== []) {
            $record['route']['form_requests'] = array_slice($formRequests, 0, TraceFormat::MAX_LIST);
        }

        if ($methodsCut || $middlewareCut) {
            $record['route']['truncated'] = true;
        }
        if ($boundCut) {
            $record['bound_truncated'] = true;
        }
        if ($gatesCut) {
            $record['gates_truncated'] = true;
        }

        return $record;
    }

    private function addSideEffect(string $kind, string $name, bool $valid): void
    {
        if ($valid) {
            $this->sideEffects[$kind][$name] = true;
        }
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array{0: list<mixed>, 1: bool}
     */
    private function cap(array $items): array
    {
        $items = array_values($items);

        return count($items) > TraceFormat::MAX_LIST
            ? [array_slice($items, 0, TraceFormat::MAX_LIST), true]
            : [$items, false];
    }
}
