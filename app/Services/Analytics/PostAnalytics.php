<?php

namespace App\Services\Analytics;

use App\Models\Social\SocialPost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Posts, reels and stories of a set of accounts from an AccountScope. */
class PostAnalytics
{
    /** What to show. '' = posts and reels (no stories). */
    public const TYPES = ['' => 'Posts & reels', 'reels' => 'Reels', 'trial' => 'Trial reels', 'stories' => 'Stories'];

    /** Posts of one type, optionally with $search in their text. */
    public function query(Collection $accounts, string $type = '', string $search = ''): Builder
    {
        $query = SocialPost::whereIn('social_account_id', $accounts->pluck('id'))
            ->when($search !== '', fn ($q) => $q->where('message', 'like', '%' . $search . '%'));

        return match ($type) {
            'stories' => $query->stories(),
            'reels' => $query->where('media_type', 'REELS'),
            'trial' => $query->trialReels(),
            default => $query->notStories(),
        };
    }

    /** The same posts with their account, by 'newest', 'oldest', 'engagement' or 'comments'. */
    public function sorted(Collection $accounts, string $sort = 'newest', string $type = '', string $search = ''): Builder
    {
        $query = $this->query($accounts, $type, $search)->with('account');

        return match ($sort) {
            'engagement' => $query->orderByRaw('(like_count + comment_count + share_count) DESC'),
            'comments' => $query->orderByDesc('comment_count'),
            'oldest' => $query->oldest('posted_at'),
            default => $query->latest('posted_at'),
        };
    }

    /** How many posts of each type there are. */
    public function countsByType(Collection $accounts, string $search = ''): Collection
    {
        return collect(array_keys(self::TYPES))->mapWithKeys(fn ($t) => [$t => $this->query($accounts, $t, $search)->count()]);
    }

    /** How many posts each platform has. */
    public function countsByPlatform(Collection $accounts, string $type = '', string $search = ''): Collection
    {
        $perAccount = $this->query($accounts, $type, $search)
            ->selectRaw('social_account_id, COUNT(*) as n')
            ->groupBy('social_account_id')
            ->pluck('n', 'social_account_id');

        return $accounts->groupBy('platform')
            ->map(fn ($list) => (int) $list->sum(fn ($a) => $perAccount[$a->id] ?? 0));
    }
}
