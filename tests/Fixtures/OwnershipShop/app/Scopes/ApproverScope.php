<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class ApproverScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->whereBelongsTo(auth()->user(), 'approver');
    }
}
