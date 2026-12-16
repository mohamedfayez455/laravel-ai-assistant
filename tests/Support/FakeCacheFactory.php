<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Support;

use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Store;

/**
 * A cache factory over one store that counts how often a store is resolved.
 */
final class FakeCacheFactory implements Factory
{
    public int $resolved = 0;

    private Repository $repository;

    public function __construct(Store $store)
    {
        $this->repository = new Repository($store);
    }

    public function store($name = null)
    {
        $this->resolved++;

        return $this->repository;
    }
}
