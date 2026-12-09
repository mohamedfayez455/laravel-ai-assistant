<?php

declare(strict_types=1);

namespace Fixtures\ScopeShop\Services;

class SecondService
{
    private ThirdService $third;

    public function countOnly()
    {
        return $this->third->countOnly();
    }

    public function rows()
    {
        return $this->third->rows();
    }
}
