<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Models\Concerns;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A custom trait that brings SoftDeletes (trait through trait).
 */
trait Archivable
{
    use SoftDeletes;
}
