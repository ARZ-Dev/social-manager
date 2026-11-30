<?php

namespace App\Models\Social;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A post where another account tagged an Instagram account (kind "tag"), or
 * @mentioned it in a caption or comment (from Meta's mentions webhook).
 */
class SocialMention extends Model
{
    public const KINDS = ['tag' => 'Tagged', 'caption' => 'Mentioned in caption', 'comment' => 'Mentioned in comment'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['posted_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }
}
