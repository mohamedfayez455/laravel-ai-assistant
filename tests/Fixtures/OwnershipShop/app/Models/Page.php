<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Illuminate\Database\Eloquent\Model;

class Page extends Model
{
    protected $fillable = ['user_id'];

    // A LOCAL scope: only applies when someone calls Page::mine()
    public function scopeMine($query)
    {
        return $query->where('user_id', auth()->id());
    }
}
