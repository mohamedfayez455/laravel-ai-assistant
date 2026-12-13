<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Effects;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class NotifyWarehouse implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void {}
}
