<?php

declare(strict_types=1);

namespace Fixtures\ScopeShop\Services;

class ChainService
{
    private SecondService $second;

    public function countOnly()
    {
        return $this->second->countOnly();
    }

    public function rows()
    {
        return $this->second->rows();
    }
}
