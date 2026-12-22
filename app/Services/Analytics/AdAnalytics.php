<?php

namespace App\Services\Analytics;

use App\Models\Social\SocialAccount;
use App\Models\Social\SocialAd;
use App\Models\Social\SocialAdBreakdown;
use App\Models\Social\SocialAdDailyStat;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Results of the Meta and Google ad accounts in scope. Totals per ad or campaign
 * cover the period of the last fetch ('adsSince'), not a period of choice.
 */
class AdAnalytics
{
    /** Google Ads daily chart: metric => label. */
    public const GOOGLE_TREND_METRICS = ['spend' => 'Cost', 'clicks' => 'Clicks', 'impressions' => 'Impressions', 'conversions' => 'Conversions'];

    /** Meta ads daily chart: metric => label (stats.* are results kept per day). */
    public const META_TREND_METRICS = [
        'spend' => 'Spend', 'impressions' => 'Impressions', 'reach' => 'Reach', 'clicks' => 'Clicks',
        'stats.link_clicks' => 'Link clicks', 'stats.messages' => 'Conversations', 'stats.leads' => 'Leads', 'stats.purchases' => 'Purchases',
    ];

    /** Meta ads, sorted by 'spend', 'newest', 'clicks' or 'reach'. */
    public function metaAds(AccountScope $scope, string $sort = 'spend'): Builder
    {
        $ads = SocialAd::with('account')->whereIn('social_account_id', $scope->metaAds()->pluck('id'));
        match ($sort) {
            'newest' => $ads->latest('started_at'),
            'clicks' => $ads->orderByDesc('clicks'),
            'reach' => $ads->orderByDesc('reach'),
            default => $ads->orderByDesc('spend'),
        };

        return $ads;
    }

    /** Google campaigns, sorted by 'spend', 'newest', 'clicks' or 'conversions'. */
    public function googleCampaigns(AccountScope $scope, string $sort = 'spend'): Builder
    {
        $campaigns = SocialAd::with('account')->whereIn('social_account_id', $scope->googleAds()->pluck('id'));
        match ($sort) {
            'newest' => $campaigns->latest('started_at'),
            'clicks' => $campaigns->orderByDesc('clicks'),
            'conversions' => $campaigns->orderByDesc('conversions'),
            default => $campaigns->orderByDesc('spend'),
        };

        return $campaigns;
    }

    /**
     * Google Ads: totals over the period of the last fetch, the account's results
     * per day, and results by audience segment, optionally of one campaign.
     */
    public function google(AccountScope $scope, string $trendMetric = 'spend', string $breakdown = 'age', ?int $adId = null): array
    {
        $adAccounts = $scope->googleAds();
        $ids = $adAccounts->pluck('id');
        $currencies = $adAccounts->pluck('meta.currency')->filter()->unique();
        $since = $adAccounts->pluck('meta.last_fetch_since')->filter()->min();

        $breakdownAd = $adId ? SocialAd::whereIn('social_account_id', $ids)->find($adId) : null;
        $rows = SocialAdBreakdown::whereIn('social_account_id', $ids)->where('breakdown', $breakdown);
        if ($breakdownAd) {
            $rows->where('social_account_id', $breakdownAd->social_account_id)->where('ad_external_id', $breakdownAd->external_id);
        }
        $extra = fn (string $key) => "MAX(JSON_UNQUOTE(JSON_EXTRACT(extra, '$.$key'))) as $key";
        $rows->selectRaw('segment, SUM(spend) as spend, SUM(impressions) as impressions, SUM(clicks) as clicks, SUM(conversions) as conversions, '
                . 'SUM(conversion_value) as conversion_value, ' . implode(', ', array_map($extra, ['quality_score', 'match_type', 'category', 'ad_group', 'type'])))
            ->groupBy('segment');
        match ($breakdown) {
            'age' => $rows->orderBy('segment'),
            'hour' => $rows->orderByRaw('CAST(segment AS UNSIGNED)'),
            'day_of_week' => $rows->orderByRaw("FIELD(segment, 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday')"),
            'conversion_action' => $rows->orderByDesc('conversions'),
            default => $rows->orderByDesc('spend')->orderByDesc('impressions'),
        };

        // Daily chart over the fetch period: one line per account, days without results count as 0.
        // With a campaign picked, that campaign's own line.
        $from = $since ? Carbon::parse($since) : now()->subDays(29);
        $dates = collect(CarbonPeriod::create($from->startOfDay(), now()->startOfDay()))->map(fn ($d) => $d->toDateString());
        $metric = $trendMetric;
        if ($breakdownAd) {
            $byDate = SocialAdBreakdown::where('social_account_id', $breakdownAd->social_account_id)->where('ad_external_id', $breakdownAd->external_id)
                ->where('breakdown', 'date')->get()->keyBy('segment');
            $values = $dates->map(fn ($d) => isset($byDate[$d]) ? round((float) $byDate[$d]->$metric, 2) : 0);
            $series = collect($byDate->isEmpty() ? [] : [['name' => $breakdownAd->name, 'platform' => SocialAccount::GOOGLE_ADS, 'data' => $values->all(), 'summary' => round($values->sum(), 2)]]);
        } else {
            $daily = SocialAdDailyStat::whereIn('social_account_id', $ids)->where('date', '>=', $from->toDateString())->get();
            $series = $adAccounts->map(function ($acc) use ($daily, $dates, $metric) {
                $byDate = $daily->where('social_account_id', $acc->id)->keyBy(fn ($r) => $r->date->toDateString());
                $values = $dates->map(fn ($d) => isset($byDate[$d]) ? round((float) $byDate[$d]->$metric, 2) : 0);
                return ['name' => $acc->display_name, 'platform' => $acc->platform, 'data' => $values->all(), 'summary' => round($values->sum(), 2)];
            })->filter(fn ($s) => $daily->isNotEmpty())->values();
        }
        $allCampaigns = SocialAd::whereIn('social_account_id', $ids)->get(['id', 'social_account_id', 'name', 'objective', 'stats', 'spend']);

        return [
            'gTotals' => SocialAd::whereIn('social_account_id', $ids)
                ->selectRaw('SUM(spend) as spend, SUM(impressions) as impressions, SUM(clicks) as clicks, SUM(conversions) as conversions,'
                    . " SUM(conversion_value) as conversion_value, SUM(interactions) as interactions, SUM(engagements) as engagements,"
                    . " SUM(video_views) as video_views, COUNT(*) as total, SUM(status = 'ENABLED') as active")
                ->first(),
            'currency' => $currencies->count() === 1 ? $currencies->first() : null,
            'mixedCurrency' => $currencies->count() > 1,
            'adsSince' => $since,
            'breakdownAdModel' => $breakdownAd,
            'breakdownRows' => $rows->limit(in_array($breakdown, ['search_term', 'keyword'], true) ? 100 : 50)->get(),
            // Search campaigns' impression share, video campaigns' quartiles, calls from ads.
            'gCompetition' => $allCampaigns->filter(fn ($c) => isset($c->stats['impression_share']))->sortByDesc('spend')->values(),
            'gVideo' => $allCampaigns->filter(fn ($c) => isset($c->stats['video_p25']))->sortByDesc('spend')->values(),
            'gCalls' => $allCampaigns->filter(fn ($c) => !empty($c->stats['calls']) || !empty($c->stats['calls_answered']) || !empty($c->stats['calls_missed']))->sortByDesc(fn ($c) => $c->stats['calls'] ?? 0)->values(),
            'gTrend' => [
                'label' => self::GOOGLE_TREND_METRICS[$metric],
                'agg' => 'sum',
                'dates' => $dates->all(),
                'series' => $series->all(),
            ],
        ];
    }

    /**
     * Meta ads: totals, results and campaigns over the period of the last fetch,
     * results per day, and results by audience segment, optionally of one ad.
     */
    public function meta(AccountScope $scope, string $trendMetric = 'spend', string $breakdown = 'age_gender', ?int $adId = null): array
    {
        $adAccounts = $scope->metaAds();
        $adIds = $adAccounts->pluck('id');
        $currencies = $adAccounts->pluck('meta.currency')->filter()->unique();
        $since = $adAccounts->pluck('meta.last_fetch_since')->filter()->min();
        $adList = SocialAd::whereIn('social_account_id', $adIds)->get();

        // Results added up over every ad (stats are per ad). Average watch time is weighted by plays.
        $sumStat = fn (string $key) => (float) $adList->sum(fn ($a) => (float) ($a->stats[$key] ?? 0));
        $results = collect(['link_clicks', 'landing_page_views', 'leads', 'purchases', 'add_to_cart', 'messages', 'purchase_value',
            'video_plays', 'thruplays', 'video_p25', 'video_p50', 'video_p75', 'video_p100'])->mapWithKeys(fn ($k) => [$k => $sumStat($k)]);
        $plays = $adList->sum(fn ($a) => (float) ($a->stats['video_plays'] ?? 0));
        $results['video_avg_time'] = $plays > 0 ? round($adList->sum(fn ($a) => (float) ($a->stats['video_avg_time'] ?? 0) * (float) ($a->stats['video_plays'] ?? 0)) / $plays, 1) : null;

        // Campaigns: their ads grouped, with budget, bidding, end date and results.
        $campaigns = $adList->groupBy(fn ($a) => $a->setup['campaign_id'] ?? $a->campaign_name ?? 'none')->map(function ($ads) {
            $first = $ads->first();
            $byCampaign = ($first->setup['budget_level'] ?? null) === 'campaign';
            $budgets = $byCampaign ? collect([$first]) : $ads->filter(fn ($a) => $a->budget !== null)->unique(fn ($a) => $a->setup['adset_id'] ?? $a->id);
            $main = $ads->map->mainResult()->filter();
            $mainKey = $main->countBy('key')->sortDesc()->keys()->first();
            return [
                'name' => $first->campaign_name ?? '(no campaign)',
                'objective' => $first->objective,
                'account' => $first->social_account_id,
                'budget' => $budgets->sum(fn ($a) => (float) $a->budget) ?: null,
                'budget_period' => $budgets->pluck('budget_period')->filter()->unique()->count() === 1 ? $budgets->first()?->budget_period : null,
                'budget_level' => $byCampaign ? 'campaign' : 'ad set',
                'bid_strategies' => $ads->pluck('bid_strategy')->filter()->unique()->values(),
                'ends' => $ads->pluck('ended_at')->filter()->max(),
                'active' => $ads->contains(fn ($a) => strtoupper((string) $a->effective_status) === 'ACTIVE'),
                'ads' => $ads->count(),
                'spend' => (float) $ads->sum('spend'),
                'result_key' => $mainKey,
                'results' => $mainKey ? (int) $ads->sum(fn ($a) => $a->stats[$mainKey] ?? 0) : null,
            ];
        })->sortByDesc('spend')->values();

        // Daily chart over the fetch period, one line per ad account.
        $from = $since ? Carbon::parse($since) : now()->subDays(29);
        $dates = collect(CarbonPeriod::create($from->copy()->startOfDay(), now()->startOfDay()))->map(fn ($d) => $d->toDateString());
        $daily = SocialAdDailyStat::whereIn('social_account_id', $adIds)->where('date', '>=', $from->toDateString())->get();
        $metric = $trendMetric;
        $valueOf = fn ($row) => str_starts_with($metric, 'stats.') ? (float) ($row->stats[substr($metric, 6)] ?? 0) : (float) $row->$metric;
        $series = $adAccounts->map(function ($acc) use ($daily, $dates, $valueOf) {
            $byDate = $daily->where('social_account_id', $acc->id)->keyBy(fn ($r) => $r->date->toDateString());
            $values = $dates->map(fn ($d) => isset($byDate[$d]) ? round($valueOf($byDate[$d]), 2) : 0);
            return ['name' => $acc->display_name, 'platform' => $acc->platform, 'data' => $values->all(), 'summary' => round($values->sum(), 2)];
        })->filter(fn ($s) => $daily->isNotEmpty())->values();

        $breakdownAd = $adId ? SocialAd::whereIn('social_account_id', $adIds)->find($adId) : null;
        $rows = SocialAdBreakdown::whereIn('social_account_id', $adIds)->where('breakdown', $breakdown);
        if ($breakdownAd) {
            $rows->where('social_account_id', $breakdownAd->social_account_id)->where('ad_external_id', $breakdownAd->external_id);
        }
        $rows->selectRaw('segment, SUM(spend) as spend, SUM(impressions) as impressions, SUM(reach) as reach, SUM(clicks) as clicks')
            ->groupBy('segment');
        // Age & gender and hours read best in their own order; the others by spend.
        match ($breakdown) {
            'age_gender' => $rows->orderBy('segment'),
            'hour' => $rows->orderBy('segment'),
            default => $rows->orderByDesc('spend')->orderByDesc('impressions'),
        };

        return [
            'adTotals' => SocialAd::whereIn('social_account_id', $adIds)
                ->selectRaw("SUM(spend) as spend, SUM(impressions) as impressions, SUM(reach) as reach, SUM(clicks) as clicks, COUNT(*) as total, SUM(effective_status = 'ACTIVE') as active")
                ->first(),
            'adResults' => $results,
            // Cost per result: the spend of the ads that got that result, divided by it.
            'adCosts' => collect(array_keys(SocialAd::META_RESULTS))->mapWithKeys(function ($k) use ($adList, $results) {
                $spent = (float) $adList->filter(fn ($a) => ($a->stats[$k] ?? 0) > 0)->sum('spend');
                return [$k => $results[$k] > 0 && $spent > 0 ? round($spent / $results[$k], 2) : null];
            }),
            'purchaseSpend' => (float) $adList->filter(fn ($a) => ($a->stats['purchase_value'] ?? 0) > 0)->sum('spend'),
            'adCampaigns' => $campaigns,
            'adAccountsInfo' => $adAccounts,
            'mTrend' => ['label' => self::META_TREND_METRICS[$metric], 'agg' => 'sum', 'dates' => $dates->all(), 'series' => $series->all()],
            'currency' => $currencies->count() === 1 ? $currencies->first() : null,
            // Ad figures cover the period of the last fetch.
            'adsSince' => $since,
            'mixedCurrency' => $currencies->count() > 1,
            'breakdownAdModel' => $breakdownAd,
            'breakdownRows' => $rows->limit(50)->get(),
        ];
    }

    /**
     * Totals between two dates (both included) from the accounts' daily results:
     * one row per platform and currency, as amounts in different currencies can't be added up.
     */
    public function period(AccountScope $scope, Carbon $from, Carbon $to): Collection
    {
        $accounts = $scope->metaAds()->concat($scope->googleAds());
        $daily = SocialAdDailyStat::whereIn('social_account_id', $accounts->pluck('id'))
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get();

        return $accounts->groupBy(fn ($a) => $a->platform . '|' . ($a->meta['currency'] ?? ''))->map(function ($group) use ($daily) {
            $rows = $daily->whereIn('social_account_id', $group->pluck('id'));

            return [
                'platform' => $group->first()->platform,
                'currency' => $group->first()->meta['currency'] ?? null,
                'spend' => round((float) $rows->sum('spend'), 2),
                'impressions' => (int) $rows->sum('impressions'),
                'clicks' => (int) $rows->sum('clicks'),
            ] + ($group->first()->platform === SocialAccount::GOOGLE_ADS
                ? ['conversions' => round((float) $rows->sum('conversions'), 2)]
                : collect(['leads', 'purchases', 'messages'])->mapWithKeys(fn ($k) => [$k => (int) $rows->sum(fn ($r) => $r->stats[$k] ?? 0)])->all());
        })->values();
    }
}
