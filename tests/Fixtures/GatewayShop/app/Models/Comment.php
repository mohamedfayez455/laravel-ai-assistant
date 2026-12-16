<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// SoftDeletes, and a deleting hook that deletes the replies (a cascade note, not a refusal).
class Comment extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::deleting(function (Comment $comment): void {
            $comment->replies()->delete();
        });
    }

    public function replies(): HasMany
    {
        return $this->hasMany(Comment::class, 'parent_id');
    }
}
