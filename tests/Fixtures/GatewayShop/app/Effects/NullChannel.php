<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Effects;

class NullChannel
{
    public function send($notifiable, $notification): void {}
}
