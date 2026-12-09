<?php

declare(strict_types=1);

namespace Fixtures\OwnershipStringPolicy\Policies;

class RelaxedPolicy
{
    public function view($user, $order): bool
    {
        return true;
    }
}
