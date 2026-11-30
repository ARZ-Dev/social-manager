<?php

namespace App\Models\Social;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A hashtag an Instagram account tracks. Instagram allows 30 different
 * hashtags per account in any 7 days.
 */
class SocialHashtag extends Model
{
    public const WEEKLY_LIMIT = 30;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['fetched_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(SocialHashtagPost::class);
    }

    /** "#Summer Sale" → "summersale": Instagram hashtags have no spaces or #. */
    public static function normalize(string $name): string
    {
        return mb_strtolower(preg_replace('/[\s#]+/u', '', trim($name)));
    }
}
