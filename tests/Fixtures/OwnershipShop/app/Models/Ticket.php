<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $fillable = ['user_id'];
}
