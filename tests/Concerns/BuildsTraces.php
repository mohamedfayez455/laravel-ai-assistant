<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Concerns;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\StaticRouteProvider;
use MohamedFayez\AiAssistant\Discovery\AdapterConfig;
use MohamedFayez\AiAssistant\Discovery\DiscoveryEngine;
use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Dynamic\Observation;
use MohamedFayez\AiAssistant\Dynamic\TraceSet;

/**
 * Hand-written runtime observations of the GatewayShop fixture (with the real file hashes),
 * fed to a static discovery run. Lets each rule of the corroboration analyzer be tested alone.
 */
trait BuildsTraces
{
    protected function shopPath(): string
    {
        return dirname(__DIR__).'/Fixtures/GatewayShop';
    }

    protected function shopHash(string $relative): string
    {
        return (string) hash_file('sha256', $this->shopPath().'/'.$relative);
    }

    /**
     * An authenticated owner reading their own order through OrderPolicy::view (all keys replaceable).
     *
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    protected function record(array $override = []): array
    {
        return $override + [
            'type' => 'request',
            'test' => ['class' => 'Tests\\Feature\\OrderTest', 'method' => 'test_owner_can_view', 'file' => 'tests/Feature/OrderTest.php', 'line' => 41],
            'route' => [
                'methods' => ['GET'], 'uri' => 'orders/{order}', 'name' => 'orders.show',
                'action' => 'Fixtures\\GatewayShop\\Http\\Controllers\\OrderController@show',
                'middleware' => ['web', 'auth'],
                'action_file_sha256' => $this->shopHash('app/Http/Controllers/OrderController.php'),
            ],
            'status' => 200, 'via_gateway' => false, 'middleware_altered' => false, 'fakes' => [],
            'actor' => ['authenticated' => true, 'guard' => 'web'],
            'bound' => [['param' => 'order', 'model' => 'Fixtures\\GatewayShop\\Models\\Order', 'owner_column' => 'user_id', 'owned_by_actor' => true]],
            'gates' => [$this->gate(true)],
            'queries' => $this->queries(),
            'side_effects' => ['events' => [], 'jobs' => [], 'mail' => [], 'notifications' => []],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function gate(bool $allowed, ?string $onBound = 'order'): array
    {
        return [
            'ability' => 'view', 'policy' => 'Fixtures\\GatewayShop\\Policies\\OrderPolicy',
            'policy_file_sha256' => $this->shopHash('app/Policies/OrderPolicy.php'),
            'args' => ['Fixtures\\GatewayShop\\Models\\Order'], 'on_bound' => $onBound, 'allowed' => $allowed,
        ];
    }

    /**
     * @param  list<array{table: string, verb: string, in_action: bool|null}>  $writes
     * @param  list<string>  $actorBound
     * @return array<string, mixed>
     */
    protected function queries(array $writes = [], array $actorBound = []): array
    {
        $count = static fn (string $verb): int => count(array_filter($writes, static fn (array $w): bool => $w['verb'] === $verb));

        return [
            'select' => 2, 'insert' => $count('insert'), 'update' => $count('update'), 'delete' => $count('delete'), 'other' => 0,
            'tables' => ['orders'], 'actor_bound_tables' => $actorBound, 'connections' => ['testing'], 'writes' => $writes,
        ];
    }

    /**
     * A record for another route of the fixture; the action hash is taken from the real file.
     *
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    protected function recordFor(string $method, string $uri, string $controller, string $action, array $override = []): array
    {
        return $override + $this->record([
            'route' => [
                'methods' => [$method], 'uri' => $uri, 'name' => null, 'action' => 'Fixtures\\GatewayShop\\Http\\Controllers\\'.$controller.'@'.$action,
                'middleware' => ['web', 'auth'], 'action_file_sha256' => $this->shopHash('app/Http/Controllers/'.$controller.'.php'),
            ],
            'bound' => [], 'gates' => [],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    protected function traceSet(array $records): TraceSet
    {
        return new TraceSet(array_map(static fn (array $r): Observation => Observation::fromRecord($r, 'trace-20261213-100000-1-00000001.jsonl'), $records));
    }

    /**
     * Static discovery of GatewayShop (static route source) with the given observations.
     *
     * @param  list<array<string, mixed>>|null  $records  null = no traces at all.
     */
    protected function discoverShop(?array $records, bool $ownerCheck = false, ?array $ignoreWriteTables = null): DiscoveryResult
    {
        $base = $this->shopPath();
        $adapters = $ownerCheck
            ? AdapterConfig::fromArray(['ownership_checks' => ['Fixtures\\GatewayShop\\Support\\OwnerCheck::owns' => ['model' => 0, 'user' => 1]]])
            : null;

        return (new DiscoveryEngine(
            new StaticRouteProvider($base, ['routes/web.php']),
            CodebaseIndex::build($base, [$base.'/app']),
            $base,
            adapters: $adapters,
            traces: $records === null ? null : $this->traceSet($records),
            ignoreWriteTables: $ignoreWriteTables,
        ))->discover();
    }

    protected function shopOp(DiscoveryResult $result, string $slug): BusinessOperation
    {
        foreach ($result->operations as $op) {
            if ($op->slug === $slug) {
                return $op;
            }
        }

        self::fail('No operation '.$slug);
    }

    /**
     * Dynamic evidence of an operation, as "CATEGORY STRENGTH statement" lines.
     *
     * @return list<string>
     */
    protected function dynamicEvidence(BusinessOperation $op): array
    {
        $lines = [];
        foreach ($op->evidence as $e) {
            if ($e->isDynamic()) {
                $lines[] = $e->category.' '.$e->strength.' '.$e->statement;
            }
        }

        return $lines;
    }

    /**
     * @param  list<string>  $lines
     */
    protected function assertHasLine(array $lines, string $needle): void
    {
        foreach ($lines as $line) {
            if (str_contains($line, $needle)) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        self::fail('No line contains "'.$needle.'" in: '.implode(' | ', $lines));
    }
}
