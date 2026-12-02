<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Concerns;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\StaticRouteProvider;
use MohamedFayez\AiAssistant\Discovery\DiscoveryEngine;
use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;

trait DiscoversFixtures
{
    protected function fixtureBase(string $name): string
    {
        return dirname(__DIR__).'/Fixtures/'.$name;
    }

    /**
     * Run the full discovery pipeline on a fixture using the static route
     * provider (no application boot required).
     *
     * @param  list<string>  $routeFiles
     */
    protected function discoverFixture(string $name, array $routeFiles): DiscoveryResult
    {
        $base = $this->fixtureBase($name);
        $index = CodebaseIndex::build($base, [$base.'/app']);
        $provider = new StaticRouteProvider($base, $routeFiles);

        return (new DiscoveryEngine($provider, $index, $base))->discover();
    }

    protected function operation(DiscoveryResult $result, string $slug): ?BusinessOperation
    {
        foreach ($result->operations as $operation) {
            if ($operation->slug === $slug) {
                return $operation;
            }
        }

        return null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function groundTruth(string $name): array
    {
        /** @var array{operations: array<string, array<string, mixed>>} $data */
        $data = require $this->fixtureBase($name).'/ground-truth.php';

        return $data['operations'];
    }
}
