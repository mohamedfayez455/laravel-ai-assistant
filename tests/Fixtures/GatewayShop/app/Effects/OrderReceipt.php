<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Effects;

use Illuminate\Mail\Mailable;

class OrderReceipt extends Mailable
{
    public function build(): self
    {
        return $this->subject('Receipt')->html('<p>Thanks</p>');
    }
}
