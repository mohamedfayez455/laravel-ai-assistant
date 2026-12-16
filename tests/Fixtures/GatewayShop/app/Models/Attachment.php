<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// SoftDeletes, but a deleting hook hard-deletes the children.
class Attachment extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::deleting(function (Attachment $attachment): void {
            $attachment->children()->forceDelete();
        });
    }

    public function children(): HasMany
    {
        return $this->hasMany(Attachment::class, 'parent_id');
    }
}
