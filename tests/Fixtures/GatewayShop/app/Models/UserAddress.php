<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Models;

use Fixtures\GatewayShop\Models\Concerns\Archivable;
use Illuminate\Database\Eloquent\Model;

// The `addresses` table under a two-word model: the action parameter is `$userAddress`, the route placeholder `{user_address}`.
class UserAddress extends Model
{
    use Archivable;

    protected $table = 'addresses';

    protected $guarded = [];
}
