<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Models;

use Fixtures\GatewayShop\Lib\Shredding;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

require_once dirname(__DIR__, 2).'/lib/Shredding.php';

// Looks soft to the static walk (SoftDeletes plus a trait it cannot read), but the trait hard-deletes at runtime.
class Shredder extends Model
{
    use Shredding;
    use SoftDeletes;

    protected $guarded = [];
}
