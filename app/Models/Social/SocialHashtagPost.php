<?php

namespace App\Models\Social;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A public post found for a tracked hashtag (among its top posts, or recent). */
class SocialHashtagPost extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['posted_at' => 'datetime', 'is_top' => 'boolean'];
    }

    public function hashtag(): BelongsTo
    {
        return $this->belongsTo(SocialHashtag::class, 'social_hashtag_id');
    }
}
