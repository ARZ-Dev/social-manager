<?php

namespace App\Services\Analytics;

use App\Models\Social\SocialInsight;
use App\Models\Social\SocialPost;
use App\Support\Num;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Results of the Facebook and Instagram accounts in scope over the last days. */
class OverviewAnalytics
{
    /**
     * KPIs with change vs the previous period, a daily trend chart, top posts
     * and a per-account comparison.
     *
     * @param string $trendMetric key of the metric to chart ('' = the first with data)
     */
    public function summary(AccountScope $scope, int $days, string $trendMetric = ''): array
    {
        $socialAccounts = $scope->social();
        $ids = $socialAccounts->pluck('id');
        $catalog = config('meta.daily_metrics');
        $today = now()->startOfDay();
        $since = $today->copy()->subDays($days - 1);
        $prevSince = $since->copy()->subDays($days);
        // Compare with the previous period only if every account's data reaches back that far.
        $comparable = $socialAccounts->isNotEmpty() && $socialAccounts->every(function ($a) use ($prevSince) {
            $from = $a->meta['fetched_from']
                ?? $a->last_synced_at?->copy()->subDays(config('meta.history_days'))->toDateString();
            return $from && Carbon::parse($from)->lte($prevSince);
        });

        $insights = SocialInsight::whereIn('social_account_id', $ids)
            ->where('date', '>=', $prevSince->toDateString())
            ->get(['social_account_id', 'metric', 'date', 'value']);
        [$current, $previous] = $insights->partition(fn ($i) => $i->date->gte($since));

        $all = SocialPost::with('account')
            ->whereIn('social_account_id', $ids)
            ->where('posted_at', '>=', $prevSince)
            ->get();
        // Stories are counted on their own, not as posts.
        [$stories, $posts] = $all->partition(fn ($p) => $p->media_type === SocialPost::STORY);
        [$curPosts, $prevPosts] = $posts->partition(fn ($p) => $p->posted_at->gte($since));

        $metricsWith = fn (string $kpi) => collect($catalog)->filter(fn ($m) => ($m['kpi'] ?? null) === $kpi)->keys();
        // A metric's settings, also through wildcards ('profile_links_taps.*').
        $settings = function (string $metric) use ($catalog): ?array {
            if (isset($catalog[$metric])) {
                return $catalog[$metric];
            }
            foreach ($catalog as $key => $cfg) {
                if (str_ends_with($key, '.*') && str_starts_with($metric, substr($key, 0, -1))) {
                    return $cfg;
                }
            }
            return null;
        };

        // A KPI over a period: per account, its first metric with data; then summed.
        $sumKpi = function (Collection $rows, string $kpi) use ($ids, $metricsWith, $catalog): ?float {
            $total = null;
            foreach ($ids as $id) {
                foreach ($metricsWith($kpi) as $metric) {
                    $r = $rows->where('social_account_id', $id)->where('metric', $metric);
                    if ($r->isNotEmpty()) {
                        $total = ($total ?? 0) + $r->sum('value') / ($catalog[$metric]['divide'] ?? 1);
                        break;
                    }
                }
            }
            return $total;
        };

        $reachFor = fn (Collection $rows, int $accountId) => $this->reachOf($rows, $accountId);
        $sumReach = function (Collection $rows) use ($ids, $reachFor): ?int {
            $values = $ids->map(fn ($id) => $reachFor($rows, $id))->filter(fn ($v) => $v !== null);
            return $values->isEmpty() ? null : (int) $values->sum();
        };

        // Follower growth: daily new followers (Instagram) or the change in the running total (Pages).
        $gain = null;
        foreach ($ids as $id) {
            $value = null;
            foreach ($metricsWith('new_followers') as $metric) {
                $rows = $current->where('social_account_id', $id)->where('metric', $metric);
                if ($rows->isNotEmpty()) {
                    $value = (int) $rows->sum('value');
                    break;
                }
            }
            if ($value === null) {
                foreach ($metricsWith('followers_total') as $metric) {
                    $rows = $current->where('social_account_id', $id)->where('metric', $metric)->sortBy('date');
                    $before = $previous->where('social_account_id', $id)->where('metric', $metric)->sortBy('date')->last();
                    $base = $before ?? $rows->first();
                    if ($rows->isNotEmpty() && $base && ($before || $rows->count() > 1)) {
                        $value = (int) $rows->last()->value - (int) $base->value;
                        break;
                    }
                }
            }
            if ($value !== null) {
                $gain = ($gain ?? 0) + $value;
            }
        }

        $engagement = fn (Collection $list) => (int) $list->sum(fn ($p) => $p->engagement);
        $reach = $sumReach($current);

        $kpis = [
            'followers' => [
                'value' => $socialAccounts->sum(fn ($a) => (int) ($a->meta['followers'] ?? 0)),
                'gain' => $gain,
            ],
            'reach' => [
                'value' => $reach,
                'change' => $comparable ? Num::change($reach, $sumReach($previous)) : null,
            ],
            'engagement' => [
                'value' => $engagement($curPosts),
                'change' => $comparable ? Num::change($engagement($curPosts), $engagement($prevPosts)) : null,
                'perPost' => $curPosts->count() ? (int) round($engagement($curPosts) / $curPosts->count()) : null,
            ],
            'posts' => [
                'value' => $curPosts->count(),
                'change' => $comparable ? Num::change($curPosts->count(), $prevPosts->count()) : null,
            ],
        ];

        // Trend chart: metrics grouped by label, so Facebook and Instagram
        // "Reach" share one chart with a line per account.
        $groups = [];
        $present = $current->pluck('metric')->unique();
        $ordered = collect(array_keys($catalog))->filter(fn ($m) => $present->contains($m))
            ->merge($present->diff(array_keys($catalog)));
        foreach ($ordered as $metric) {
            $cfg = $settings($metric) ?? [];
            if (($cfg['chart'] ?? true) === false) {
                continue; // shown in a card of its own
            }
            $label = $cfg['label'] ?? Str::headline($metric);
            $key = Str::slug($label);
            $groups[$key]['label'] = $label;
            $groups[$key]['agg'] ??= $cfg['agg'] ?? 'sum';
            $groups[$key]['metrics'][] = $metric;
        }
        $trendKey = isset($groups[$trendMetric]) ? $trendMetric : array_key_first($groups);

        $dates = collect(CarbonPeriod::create($since, $today))->map(fn ($d) => $d->toDateString());
        $series = [];
        if ($trendKey) {
            foreach ($socialAccounts as $acc) {
                foreach ($groups[$trendKey]['metrics'] as $metric) {
                    $rows = $current->where('social_account_id', $acc->id)->where('metric', $metric)
                        ->keyBy(fn ($r) => $r->date->toDateString());
                    if ($rows->isEmpty()) {
                        continue;
                    }
                    $divide = $catalog[$metric]['divide'] ?? 1;
                    $values = $dates->map(fn ($d) => isset($rows[$d]) ? ($divide > 1 ? round($rows[$d]->value / $divide, 1) : (int) $rows[$d]->value) : null);
                    $series[] = [
                        'name' => $acc->display_name,
                        'platform' => $acc->platform,
                        'data' => $values->all(),
                        'summary' => $groups[$trendKey]['agg'] === 'last'
                            ? $values->filter(fn ($v) => $v !== null)->last()
                            : $values->sum(),
                    ];
                    break;
                }
            }
        }

        // Profile activity over the period, with the change vs the previous one.
        $activity = [];
        foreach (['profile_views', 'website_clicks', 'contact_taps', 'follows', 'unfollows', 'video_views', 'video_time'] as $kpi) {
            $value = $sumKpi($current, $kpi);
            if ($value !== null) {
                $activity[$kpi] = ['value' => $value, 'change' => $comparable ? Num::change($value, $sumKpi($previous, $kpi)) : null];
            }
        }
        $curStories = $stories->filter(fn ($p) => $p->posted_at->gte($since));

        return [
            'kpis' => $kpis,
            'activity' => $activity,
            // Contact button taps by button (call, email, directions...), and reach by followers vs not.
            'contactTaps' => $current->filter(fn ($r) => str_starts_with($r->metric, 'profile_links_taps.'))
                ->groupBy(fn ($r) => Str::after($r->metric, 'profile_links_taps.'))->map->sum('value')
                ->filter()->sortDesc(),
            'reachSplit' => [
                'followers' => (int) $current->where('metric', 'reach.follower')->sum('value'),
                'others' => (int) $current->where('metric', 'reach.non_follower')->sum('value'),
            ],
            'storyStats' => $curStories->isEmpty() ? null : [
                'count' => $curStories->count(),
                'reach' => (int) $curStories->sum(fn ($p) => $p->insights['reach'] ?? $p->insights['post_total_media_view_unique'] ?? 0),
                'replies' => (int) $curStories->sum(fn ($p) => $p->insights['replies'] ?? 0),
                'exits' => (int) $curStories->sum(fn ($p) => $p->insights['exits'] ?? 0),
            ],
            'trendGroups' => collect($groups)->map(fn ($g) => $g['label']),
            'trendKey' => $trendKey,
            'trend' => [
                'label' => $trendKey ? $groups[$trendKey]['label'] : null,
                'agg' => $trendKey ? $groups[$trendKey]['agg'] : 'sum',
                'dates' => $dates->all(),
                'series' => $series,
            ],
            'topPosts' => $curPosts->sortByDesc(fn ($p) => $p->engagement)->take(5)->values(),
            'compare' => $socialAccounts->map(function ($acc) use ($curPosts, $current, $reachFor, $engagement) {
                $own = $curPosts->where('social_account_id', $acc->id);
                return [
                    'account' => $acc,
                    'followers' => $acc->meta['followers'] ?? null,
                    'posts' => $own->count(),
                    'engagement' => $engagement($own),
                    'perPost' => $own->count() ? (int) round($engagement($own) / $own->count()) : null,
                    'reach' => $reachFor($current, $acc->id),
                ];
            }),
            'comparable' => $comparable,
        ];
    }

    /**
     * Reach, engagement, posts and stories between two dates (both included),
     * counted the same way as in summary().
     *
     * @return array{reach: ?int, engagement: int, posts: int, stories: int}
     */
    public function period(AccountScope $scope, Carbon $from, Carbon $to): array
    {
        $ids = $scope->social()->pluck('id');
        $insights = SocialInsight::whereIn('social_account_id', $ids)
            ->whereIn('metric', $this->reachMetrics())
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get(['social_account_id', 'metric', 'date', 'value']);
        $reach = $ids->map(fn ($id) => $this->reachOf($insights, $id))->filter(fn ($v) => $v !== null);
        [$stories, $posts] = SocialPost::whereIn('social_account_id', $ids)
            ->whereBetween('posted_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->get()
            ->partition(fn ($p) => $p->media_type === SocialPost::STORY);

        return [
            'reach' => $reach->isEmpty() ? null : (int) $reach->sum(),
            'engagement' => (int) $posts->sum(fn ($p) => $p->engagement),
            'posts' => $posts->count(),
            'stories' => $stories->count(),
        ];
    }

    /** An account's reach: its first reach-type metric that has data. */
    protected function reachOf(Collection $insights, int $accountId): ?int
    {
        foreach ($this->reachMetrics() as $metric) {
            $rows = $insights->where('social_account_id', $accountId)->where('metric', $metric);
            if ($rows->isNotEmpty()) {
                return (int) $rows->sum('value');
            }
        }

        return null;
    }

    protected function reachMetrics(): Collection
    {
        return collect(config('meta.daily_metrics'))->filter(fn ($m) => ($m['kpi'] ?? null) === 'reach')->keys();
    }
}
