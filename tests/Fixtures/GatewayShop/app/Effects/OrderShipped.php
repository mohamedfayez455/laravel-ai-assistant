<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Effects;

use Illuminate\Notifications\Notification;

class OrderShipped extends Notification
{
    /** @return list<class-string> */
    public function via($notifiable): array
    {
        return [NullChannel::class];
    }
}
