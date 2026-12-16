<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An abstract base model that brings SoftDeletes (parent class).
 */
abstract class ArchivedModel extends Model
{
    use SoftDeletes;
}
