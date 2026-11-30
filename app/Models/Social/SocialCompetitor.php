<?php

namespace App\Models\Social;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A public Instagram business or creator account whose numbers an Instagram
 * account follows (Meta's Business Discovery).
 */
class SocialCompetitor extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['stats' => 'array', 'history' => 'array', 'fetched_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    /** Change in followers over the last $days days of history, or null without enough history. */
    public function followerChange(int $days = 30): ?int
    {
        $history = collect($this->history ?? [])->sortKeys();
        if ($history->count() < 2 || $this->followers === null) {
            return null;
        }
        $from = now()->subDays($days)->toDateString();
        $base = $history->filter(fn ($v, $d) => $d >= $from)->first() ?? $history->first();

        return (int) $this->followers - (int) $base;
    }
}
