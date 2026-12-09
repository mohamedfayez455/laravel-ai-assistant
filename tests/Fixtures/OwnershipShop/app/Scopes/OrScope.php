<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class OrScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where('user_id', auth()->id())->orWhere('is_public', true);
    }
}
