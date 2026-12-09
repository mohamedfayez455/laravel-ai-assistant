<?php

declare(strict_types=1);

namespace Fixtures\WriteShop\Contracts;

interface OrderRepository
{
    public function find(int $id);

    public function delete(int $id): void;
}
