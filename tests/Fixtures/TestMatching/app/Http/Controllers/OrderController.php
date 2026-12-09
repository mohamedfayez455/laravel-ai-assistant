<?php

declare(strict_types=1);

namespace Fixtures\TestMatching\Http\Controllers;

class OrderController
{
    public function store()
    {
        return ['ok' => true];
    }

    public function cancel(int $order)
    {
        return ['ok' => true];
    }
}
