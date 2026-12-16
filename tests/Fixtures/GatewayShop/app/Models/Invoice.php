<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

// Uses SoftDeletes but overrides delete(): not provable.
class Invoice extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    public function delete()
    {
        return parent::delete();
    }
}
