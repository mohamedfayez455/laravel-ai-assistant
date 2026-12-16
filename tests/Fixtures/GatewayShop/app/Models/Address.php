<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Models;

use Fixtures\GatewayShop\Models\Concerns\Archivable;
use Illuminate\Database\Eloquent\Model;

class Address extends Model
{
    use Archivable;

    protected $guarded = [];
}
