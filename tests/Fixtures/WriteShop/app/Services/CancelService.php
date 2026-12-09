<?php

declare(strict_types=1);

namespace Fixtures\WriteShop\Services;

class CancelService
{
    public function __construct(private OrderStore $repo) {}

    // The repo call is two hops from the controller: depth exhausted, not followed.
    public function cancel(int $id): void
    {
        $this->repo->delete($id);
    }
}
