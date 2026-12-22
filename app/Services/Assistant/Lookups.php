<?php

namespace App\Services\Assistant;

use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\Social\SocialAd;
use App\Models\Social\SocialDemographic;
use App\Models\Social\SocialPost;
use App\Models\User;
use App\Services\Analytics\AccountScope;
use App\Services\Analytics\AdAnalytics;
use App\Services\Analytics\MessageAnalytics;
use App\Services\Analytics\OverviewAnalytics;
use App\Services\Analytics\PostAnalytics;
use App\Support\ResponseTimes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * What the assistant can look up about one company. The user and company are
 * fixed here by the app: the model only picks a lookup and its filters, so it
 * can't reach another company. Results hold figures, post captions and ad
 * names; never customers' messages, comments, leads or phone numbers.
 */
class Lookups
{
    /** Shown while a lookup runs and under the answer. */
    public const LABELS = [
        'account_overview' => 'Overview',
        'compare_periods' => 'Period comparison',
        'top_posts' => 'Posts',
        'ad_performance' => 'Ads',
        'audience' => 'Audience',
        'response_times' => 'Response times',
    ];

    protected const AD_BREAKDOWNS = [
        'meta' => ['age_gender', 'country', 'region', 'placement', 'device', 'hour'],
        // Not search terms: those are other people's own words.
        'google' => ['age', 'gender', 'country', 'device', 'network', 'hour', 'day_of_week', 'keyword', 'conversion_action'],
    ];

    /** Longest period compare_periods reads, in days. */
    protected const MAX_PERIOD = 366;

    public function __construct(protected User $viewer, protected Company $company)
    {
    }

    /** The accounts the model can ask about. */
    public function accounts(): Collection
    {
        return AccountScope::for($this->viewer, $this->company->id)->all;
    }

    /** Tool definitions for the model. Keep them stable: they are part of the cached prompt. */
    public function definitions(): array
    {
        $account = ['account_id' => ['type' => 'integer', 'description' => 'Only this account (ID from the account list). Leave out for all accounts.']];
        $days = ['days' => ['type' => 'integer', 'enum' => [7, 30, 90], 'description' => 'The last 7, 30 or 90 days, today included.']];
        $date = fn (string $what) => ['type' => 'string', 'description' => $what . ', as YYYY-MM-DD.'];
        $breakdowns = array_values(array_unique(array_merge(...array_values(self::AD_BREAKDOWNS))));

        return [
            $this->tool('account_overview', 'Facebook and Instagram results over the last days: followers, reach, engagement, posts, stories and profile activity, each with its change in percent against the period just before, plus one row per account. A change of null means there is not enough earlier data to compare.', $days + $account, ['days']),
            $this->tool('compare_periods', 'Totals of two date ranges of your choice: reach, engagement, posts and stories on Facebook and Instagram, and ad spend and results per ad platform and currency. Use it for calendar months or any dates account_overview does not cover. "complete": false means the stored data does not cover the whole range, so its totals are too low.', [
                'first_from' => $date('First day of the first range'), 'first_to' => $date('Last day of the first range'),
                'second_from' => $date('First day of the second range'), 'second_to' => $date('Last day of the second range'),
            ] + $account, ['first_from', 'first_to', 'second_from', 'second_to']),
            $this->tool('top_posts', 'Facebook and Instagram posts published in the last days, with their caption and results, and the averages per kind of post (use those to compare reels with photos, for example).', $days + [
                'sort' => ['type' => 'string', 'enum' => ['engagement', 'comments', 'newest', 'oldest'], 'description' => 'Default: engagement.'],
                'type' => ['type' => 'string', 'enum' => ['all', 'reels', 'trial', 'stories'], 'description' => 'all = posts and reels without stories (default); trial = Instagram trial reels.'],
                'platform' => ['type' => 'string', 'enum' => SocialAccount::SOCIAL],
                'limit' => ['type' => 'integer', 'description' => '1 to 20, default 10.'],
            ] + $account, ['days']),
            $this->tool('ad_performance', 'Meta or Google ad results: totals, cost per result, campaigns and the ads with the most spend. These figures always cover the period of the last fetch (see "period"), not a period of choice. Optionally split by one breakdown.', [
                'platform' => ['type' => 'string', 'enum' => array_keys(self::AD_BREAKDOWNS)],
                'sort' => ['type' => 'string', 'enum' => ['spend', 'clicks', 'newest'], 'description' => 'Order of the ads. Default: spend.'],
                'breakdown' => ['type' => 'string', 'enum' => $breakdowns, 'description' => 'meta: ' . implode(', ', self::AD_BREAKDOWNS['meta']) . '. google: ' . implode(', ', self::AD_BREAKDOWNS['google']) . '.'],
            ] + $account, ['platform']),
            $this->tool('audience', 'Who follows the Facebook and Instagram accounts, as of the last fetch: age, gender, countries and cities, and the average number of followers online per hour (Instagram).', $account),
            $this->tool('response_times', 'How fast customers get an answer in Messenger, Instagram and WhatsApp over the last days: conversations, reply rate, median response time and how many are still waiting, in total and per account. Times are in minutes.', $days + $account, ['days']),
        ];
    }

    protected function tool(string $name, string $description, array $properties, array $required = []): array
    {
        return ['name' => $name, 'description' => $description, 'inputSchema' => [
            'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false,
        ]];
    }

    /**
     * Run one lookup.
     *
     * @return array{data: array, source: array{label: string, period: ?string}, fetchedAt: ?Carbon}
     *
     * @throws LookupException when the model asked for something that isn't possible; the message is for the model
     */
    public function run(string $name, array $input): array
    {
        if (!isset(self::LABELS[$name])) {
            throw new LookupException("There is no lookup called \"$name\".");
        }

        $scope = AccountScope::for($this->viewer, $this->company->id, $input['account_id'] ?? null);
        if (isset($input['account_id']) && $scope->selected->isEmpty()) {
            throw new LookupException('No account with this ID. Use an ID from the account list.');
        }

        [$data, $period, $accounts] = $this->{Str::camel($name)}($scope, $input);

        return [
            'data' => ['period' => $period, 'last_fetched' => $accounts->min('last_synced_at')?->toDateTimeString()] + $data,
            'source' => ['label' => self::LABELS[$name], 'period' => $period],
            'fetchedAt' => $accounts->min('last_synced_at'),
        ];
    }

    // --------------------------------------------------------------- Lookups

    protected function accountOverview(AccountScope $scope, array $input): array
    {
        ['days' => $days] = $this->check($input, ['days' => 'required|integer|in:7,30,90']);
        $accounts = $this->need($scope->social(), 'Facebook or Instagram');
        $o = app(OverviewAnalytics::class)->summary($scope, $days);

        return [[
            'totals' => $o['kpis'],
            'profile_activity' => $o['activity'],
            'stories' => $o['storyStats'],
            'reach_by_followers' => $o['reachSplit'],
            'per_account' => $o['compare']->map(fn ($row) => ['account' => $row['account']->display_name, 'platform' => $row['account']->platform]
                + collect($row)->except('account')->all())->values(),
            'note' => 'Reach adds up the daily reach, so a person reached on two days counts twice.',
        ], $this->lastDays($days), $accounts];
    }

    protected function comparePeriods(AccountScope $scope, array $input): array
    {
        $dates = $this->check($input, collect(['first', 'second'])->mapWithKeys(fn ($n) => [
            "{$n}_from" => 'required|date_format:Y-m-d',
            "{$n}_to" => "required|date_format:Y-m-d|after_or_equal:{$n}_from",
        ])->all());
        $accounts = $this->need($scope->social()->concat($scope->metaAds())->concat($scope->googleAds()), 'Facebook, Instagram or ad');

        $data = [];
        foreach (['first', 'second'] as $n) {
            $from = Carbon::parse($dates["{$n}_from"]);
            $to = Carbon::parse($dates["{$n}_to"]);
            if ($from->diffInDays($to) >= self::MAX_PERIOD) {
                throw new LookupException('A range can be at most ' . self::MAX_PERIOD . ' days long.');
            }
            $periods[] = $this->range($from, $to);
            $data[$n] = [
                'range' => $this->range($from, $to),
                'complete' => $accounts->every(fn ($a) => $this->covers($a, $from, $to)),
                'social' => $scope->social()->isEmpty() ? null : app(OverviewAnalytics::class)->period($scope, $from, $to),
                'ads' => app(AdAnalytics::class)->period($scope, $from, $to),
            ];
        }

        return [$data, implode(' vs ', $periods), $accounts];
    }

    protected function topPosts(AccountScope $scope, array $input): array
    {
        $in = $this->check($input, [
            'days' => 'required|integer|in:7,30,90',
            'sort' => 'in:engagement,comments,newest,oldest',
            'type' => 'in:all,reels,trial,stories',
            'platform' => 'in:' . implode(',', SocialAccount::SOCIAL),
            'limit' => 'integer|between:1,20',
        ]);
        $accounts = $this->need($scope->social()->when($in['platform'] ?? null, fn ($c, $p) => $c->where('platform', $p)->values()), 'matching Facebook or Instagram');
        $type = ($in['type'] ?? 'all') === 'all' ? '' : $in['type'];
        $since = now()->startOfDay()->subDays($in['days'] - 1);
        $posts = app(PostAnalytics::class)->sorted($accounts, $in['sort'] ?? 'engagement', $type)->where('posted_at', '>=', $since)->get();
        if (($in['sort'] ?? 'engagement') === 'engagement') {
            $posts = $posts->sortByDesc(fn ($p) => $p->engagement)->values(); // Instagram shares are only in the insights
        }

        return [self::postFigures($posts, $in['limit'] ?? 10), $this->lastDays($in['days']), $accounts];
    }

    protected function adPerformance(AccountScope $scope, array $input): array
    {
        $in = $this->check($input, ['platform' => 'required|in:meta,google', 'sort' => 'in:spend,clicks,newest', 'breakdown' => 'string']);
        $google = $in['platform'] === 'google';
        $breakdown = $in['breakdown'] ?? null;
        if ($breakdown !== null && !in_array($breakdown, self::AD_BREAKDOWNS[$in['platform']], true)) {
            throw new LookupException("This breakdown isn't available for {$in['platform']}. Use one of: " . implode(', ', self::AD_BREAKDOWNS[$in['platform']]) . '.');
        }
        $accounts = $this->need($google ? $scope->googleAds() : $scope->metaAds(), $google ? 'Google Ads' : 'Meta ad');

        $ads = app(AdAnalytics::class);
        $figures = $google ? $ads->google($scope, breakdown: $breakdown ?? 'age') : $ads->meta($scope, breakdown: $breakdown ?? 'age_gender');
        $list = ($google ? $ads->googleCampaigns($scope, $in['sort'] ?? 'spend') : $ads->metaAds($scope, $in['sort'] ?? 'spend'))->limit(20)->get();
        $since = $figures['adsSince'];

        $data = [
            'currency' => $figures['currency'],
            'totals' => ($google ? $figures['gTotals'] : $figures['adTotals'])->toArray(),
            $google ? 'campaigns' : 'ads' => $list->map(fn ($ad) => $this->adRow($ad, $google)),
        ];
        if (!$google) {
            $data['results'] = $figures['adResults']->filter();
            $data['cost_per_result'] = $figures['adCosts']->filter();
            $data['campaigns'] = $figures['adCampaigns']->take(15)->map(fn ($c) => collect($c)->only(['name', 'objective', 'active', 'ads', 'spend', 'result_key', 'results', 'budget', 'budget_period'])->all());
        }
        if ($breakdown !== null) {
            $data['breakdown'] = ['by' => $breakdown, 'rows' => $figures['breakdownRows']->take(30)->map(fn ($row) => array_filter($row->toArray(), fn ($v) => $v !== null))];
        }
        if ($figures['mixedCurrency']) {
            $data['note'] = 'The accounts use different currencies, so the totals mix them and mean nothing. Look at one account at a time: ' .
                $accounts->map(fn ($a) => $a->id . ' = ' . ($a->meta['currency'] ?? '?'))->join(', ') . '.';
        }

        return [$data, $since ? $this->range(Carbon::parse($since), $accounts->max('last_synced_at') ?? now()) : null, $accounts];
    }

    protected function adRow(SocialAd $ad, bool $google): array
    {
        $result = $google ? null : $ad->mainResult();
        $results = $google ? (float) $ad->conversions : ($result['value'] ?? 0);

        return array_filter([
            'name' => $ad->name,
            'campaign' => $google ? null : $ad->campaign_name,
            'status' => $ad->effective_status ?: $ad->status,
            'objective' => $ad->objective,
            'started' => $ad->started_at?->toDateString(),
            'budget' => $ad->budgetLabel(),
            'spend' => (float) $ad->spend,
            'impressions' => (int) $ad->impressions,
            'clicks' => (int) $ad->clicks,
            'conversions' => $google ? (float) $ad->conversions : null,
            'conversion_value' => $google ? (float) $ad->conversion_value : null,
            'main_result' => $result ? $result['label'] . ': ' . $result['value'] : null,
            'cost_per_result' => $results > 0 ? round($ad->spend / $results, 2) : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    protected function audience(AccountScope $scope, array $input): array
    {
        $accounts = $this->need($scope->social(), 'Facebook or Instagram');
        $rows = SocialDemographic::whereIn('social_account_id', $accounts->pluck('id'))
            ->whereIn('metric', array_merge(['follower_demographics', 'online_followers'], array_keys(config('meta.demographics.facebook_page'))))
            ->orderByDesc('value')->get()->groupBy('social_account_id');

        return [['accounts' => $accounts->map(function ($acc) use ($rows) {
            [$online, $people] = ($rows[$acc->id] ?? collect())->partition(fn ($r) => $r->metric === 'online_followers');

            return [
                'account' => $acc->display_name,
                'platform' => $acc->platform,
                'followers' => $acc->meta['followers'] ?? null,
                'followers_by' => $people->groupBy('dimension')->map(fn ($list) => $list->take(10)->mapWithKeys(fn ($r) => [$r->segment => (int) $r->value])),
                'online_by_hour' => $online->sortBy(fn ($r) => (int) $r->segment)->mapWithKeys(fn ($r) => [sprintf('%02d:00', $r->segment) => (int) $r->value]),
            ];
        })->values()], null, $accounts];
    }

    protected function responseTimes(AccountScope $scope, array $input): array
    {
        ['days' => $days] = $this->check($input, ['days' => 'required|integer|in:7,30,90']);
        $accounts = $this->need($scope->messaging(), 'messaging');
        ['conversations' => $all, 'accountOf' => $accountOf] = app(MessageAnalytics::class)->responses($accounts->pluck('id'), $days);

        return [[
            'total' => self::responseFigures($all),
            'per_account' => $accounts->map(fn ($acc) => ['account' => $acc->display_name, 'platform' => $acc->platform]
                + self::responseFigures(array_filter($all, fn ($id) => (int) ($accountOf[$id] ?? 0) === $acc->id, ARRAY_FILTER_USE_KEY)))->values(),
        ], $this->lastDays($days), $accounts];
    }

    // --------------------------------------------- Shared with the weekly report

    /** A list of posts, best first, with the averages per kind of post. */
    public static function postFigures(Collection $posts, int $limit): array
    {
        return [
            'posts_in_period' => $posts->count(),
            'averages_by_kind' => $posts->groupBy(fn ($p) => $p->type_label ?? 'Post')->map(fn ($list) => [
                'posts' => $list->count(),
                'average_engagement' => round($list->avg(fn ($p) => $p->engagement), 1),
                'average_reach' => ($reach = $list->map(fn ($p) => $p->reach)->filter(fn ($v) => $v !== null))->isEmpty() ? null : round($reach->avg(), 1),
            ]),
            'posts' => $posts->take($limit)->map(fn (SocialPost $p) => [
                'account' => $p->account->display_name,
                'platform' => $p->account->platform,
                'kind' => $p->type_label,
                'posted_at' => $p->posted_at?->format('D Y-m-d H:i'),
                'caption' => Str::limit(Str::squish((string) $p->message), 200),
                'likes' => (int) $p->like_count,
                'comments' => (int) $p->comment_count,
                'shares' => $p->shares_total,
                'engagement' => $p->engagement,
                'reach' => $p->reach,
            ])->values(),
        ];
    }

    /** @param array $conversations from MessageAnalytics::responses() */
    public static function responseFigures(array $conversations): array
    {
        $minutes = fn (?int $seconds) => $seconds === null ? null : round($seconds / 60, 1);
        $s = ResponseTimes::summary($conversations);

        return [
            'conversations' => $s['conversations'], 'replied' => $s['replied'], 'reply_rate_percent' => $s['replyRate'],
            'median_first_response' => $minutes($s['medianFirst']), 'median_response' => $minutes($s['median']),
            'answered_within_1_hour_percent' => $s['within1h'], 'still_waiting' => $s['awaiting'],
        ];
    }

    // --------------------------------------------------------------- Helpers

    protected function check(array $input, array $rules): array
    {
        $validator = Validator::make($input, $rules);
        if ($validator->fails()) {
            throw new LookupException($validator->errors()->first());
        }

        return $validator->validated();
    }

    protected function need(Collection $accounts, string $kind): Collection
    {
        return $accounts->isNotEmpty() ? $accounts : throw new LookupException("There is no $kind account linked here.");
    }

    /** Whether an account's stored data reaches from $from to $to (or today, if that's sooner). */
    protected function covers(SocialAccount $account, Carbon $from, Carbon $to): bool
    {
        $start = $account->meta['fetched_from'] ?? $account->meta['last_fetch_since'] ?? null;

        return $start && $account->last_synced_at && Carbon::parse($start)->lte($from)
            && $account->last_synced_at->copy()->endOfDay()->gte($to->copy()->startOfDay()->min(now()));
    }

    protected function lastDays(int $days): string
    {
        return $this->range(now()->subDays($days - 1), now());
    }

    protected function range(Carbon $from, Carbon $to): string
    {
        return $from->format($from->year === $to->year ? 'j M' : 'j M Y') . ' – ' . $to->format('j M Y');
    }
}
