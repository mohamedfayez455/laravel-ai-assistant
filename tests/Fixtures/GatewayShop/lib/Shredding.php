<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Lib;

// Outside app/ on purpose: the static walk cannot read this trait (an "unverified" trait next to SoftDeletes), but the
// runtime probe sees the delete() it adds.
trait Shredding
{
    public function delete()
    {
        return $this->forceDelete();
    }
}
