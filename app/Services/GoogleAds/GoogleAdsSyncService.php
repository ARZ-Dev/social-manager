<?php

namespace App\Services\GoogleAds;

use App\Models\Social\SocialAccount;
use App\Models\Social\SocialAd;
use App\Models\Social\SocialAdBreakdown;
use App\Models\Social\SocialAdDailyStat;
use App\Services\Sync\BaseSyncService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Pulls a Google Ads account's results for the fetch period:
 * - campaigns with their budget, bidding, performance, engagement and conversions (social_ads),
 *   plus search impression share, video quartiles and calls (social_ads.stats),
 * - the account's results day by day (social_ad_daily_stats),
 * - each campaign's results by age, gender, country, region, city, device, network,
 *   hour, day of week, ad group, ad, keyword, search term, conversion action,
 *   landing page and day (social_ad_breakdowns).
 * Each section is independent: a refused query is a warning and the rest continues.
 */
class GoogleAdsSyncService extends BaseSyncService
{
    /** Steps with their rough share of the time. */
    protected const STEPS = ['profile' => 4, 'campaigns' => 18, 'details' => 8, 'daily' => 12, 'audience' => 58];

    /** Metrics every report supports. */
    protected const CORE_METRICS = ['metrics.cost_micros', 'metrics.impressions', 'metrics.clicks', 'metrics.conversions', 'metrics.conversions_value'];

    /** Engagement metrics: dropped (with a warning) if Google refuses them for a report. */
    protected const ENGAGEMENT_METRICS = ['metrics.interactions', 'metrics.engagements', 'metrics.video_trueview_views'];

    /** Metrics of the audience splits. */
    protected const BREAKDOWN_METRICS = 'metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.conversions, metrics.conversions_value';

    /** Campaign fields for budget and bidding: dropped (with a warning) if Google refuses them. */
    protected const BUDGET_FIELDS = 'campaign.end_date_time, campaign.bidding_strategy_type, campaign_budget.amount_micros, campaign_budget.period, campaign_budget.total_amount_micros';

    /** Splits read per campaign but not offered in the split menu: results per day. */
    protected const HIDDEN_BREAKDOWNS = ['date'];

    /** Search terms kept per fetch, most impressions first. */
    protected const SEARCH_TERM_LIMIT = 2000;

    protected GoogleAdsClient $google;

    protected SocialAccount $account;

    /** Country code per geo target constant ID, shared by every account of a run. */
    protected static array $countryCodes = [];

    /** Region / city name per geo target constant ID, shared by every account of a run. */
    protected static array $geoNames = [];

    protected function apiException(): string
    {
        return GoogleAdsException::class;
    }

    public function syncAccount(SocialAccount $account, ?CarbonInterface $since = null, ?callable $shouldStop = null, ?callable $onProgress = null): array
    {
        $this->begin(self::STEPS, $since, $shouldStop, $onProgress, (int) config('meta.history_days'));
        $this->account = $account;
        $counts = ['campaigns' => 0, 'days' => 0, 'ad breakdown rows' => 0];

        try {
            $this->google = GoogleAdsClient::forCompany($account->company);
            // Refresh the token once up front: with access revoked nothing else can work.
            $this->google->accessToken((string) $account->access_token);
        } catch (GoogleAdsException $e) {
            $account->update(['last_sync_error' => $e->getMessage()]);
            return ['counts' => [], 'warnings' => [$e->getMessage()]];
        }

        $this->progress->start('profile');
        $this->attempt('account details', fn () => $this->syncProfile());

        $this->progress->start('campaigns');
        $this->attempt('campaigns', function () use (&$counts) {
            $counts['campaigns'] = $this->syncCampaigns();
        });

        $this->progress->start('details');
        $this->syncCampaignDetails();

        $this->progress->start('daily');
        $this->attempt('daily results', function () use (&$counts) {
            $counts['days'] = $this->syncDaily();
        });

        $this->progress->start('audience');
        $names = array_merge(array_keys(config('google_ads.breakdowns')), self::HIDDEN_BREAKDOWNS);
        foreach ($names as $i => $name) {
            $this->attempt("results by $name", function () use ($name, &$counts) {
                $counts['ad breakdown rows'] += $this->syncBreakdown($name);
            });
            $this->progress->count($i + 1, count($names));
        }

        return $this->finish($account, $counts);
    }

    // ------------------------------------------------------------- Sections

    protected function syncProfile(): void
    {
        $c = $this->rows('SELECT customer.descriptive_name, customer.currency_code, customer.time_zone FROM customer LIMIT 1')[0]['customer'] ?? [];

        $this->account->update([
            'name' => ($c['descriptiveName'] ?? '') ?: $this->account->name,
            'meta' => array_merge($this->account->meta ?? [], array_filter([
                'currency' => $c['currencyCode'] ?? null,
                'time_zone' => $c['timeZone'] ?? null,
            ])),
        ]);
    }

    /**
     * Every campaign that isn't removed, with its results over the period (zero
     * when it didn't run), plus removed ones that still spent in the period.
     * Campaigns stored by an earlier fetch that are in neither list are deleted,
     * so the table always describes the period of the last fetch.
     */
    protected function syncCampaigns(): int
    {
        $base = 'campaign.id, campaign.name, campaign.status, campaign.serving_status, campaign.advertising_channel_type, campaign.start_date_time';

        // Budget and bidding come with the campaign list; without them if Google refuses.
        $fields = "$base, " . self::BUDGET_FIELDS;
        try {
            $listed = $this->rows("SELECT $fields FROM campaign WHERE campaign.status != 'REMOVED'");
        } catch (GoogleAdsException $e) {
            $fields = $base;
            $listed = $this->rows("SELECT $fields FROM campaign WHERE campaign.status != 'REMOVED'");
            $this->warn('campaign budgets and bidding', $e);
        }

        $campaigns = [];
        foreach ($listed as $row) {
            $campaigns[(string) $row['campaign']['id']] = ['attrs' => $row['campaign'], 'budget' => $row['campaignBudget'] ?? [], 'metrics' => []];
        }
        $this->checkStop();

        foreach ($this->withMetrics("SELECT $fields, {metrics} FROM campaign WHERE {range}", 'campaign results') as $row) {
            $id = (string) $row['campaign']['id'];
            $campaigns[$id] = [
                'attrs' => $row['campaign'] + ($campaigns[$id]['attrs'] ?? []),
                'budget' => ($row['campaignBudget'] ?? []) ?: ($campaigns[$id]['budget'] ?? []),
                'metrics' => $row['metrics'] ?? [],
            ];
        }

        $tz = $this->account->meta['time_zone'] ?? null;
        $done = 0;
        foreach ($campaigns as $id => ['attrs' => $a, 'budget' => $b, 'metrics' => $m]) {
            $this->checkStop();
            // A daily budget, or a total one for a custom period.
            $daily = ($b['period'] ?? 'DAILY') !== 'CUSTOM_PERIOD';
            $micros = $daily ? ($b['amountMicros'] ?? null) : ($b['totalAmountMicros'] ?? $b['amountMicros'] ?? null);
            SocialAd::updateOrCreate(
                ['social_account_id' => $this->account->id, 'external_id' => $id],
                [
                    'name' => $a['name'] ?? null,
                    'status' => $a['status'] ?? null,               // ENABLED | PAUSED | REMOVED
                    'effective_status' => $a['servingStatus'] ?? null, // SERVING | ENDED | PENDING | SUSPENDED | NONE
                    'campaign_name' => null,
                    'objective' => $a['advertisingChannelType'] ?? null, // SEARCH | PERFORMANCE_MAX | DISPLAY | VIDEO...
                    'started_at' => !empty($a['startDateTime'])
                        ? Carbon::parse($a['startDateTime'], $tz)->setTimezone(config('app.timezone'))
                        : null,
                    // Google's "no end date" is 2037-12-30.
                    'ended_at' => !empty($a['endDateTime']) && !str_starts_with($a['endDateTime'], '2037')
                        ? Carbon::parse($a['endDateTime'], $tz)->setTimezone(config('app.timezone'))
                        : null,
                    'budget' => $micros !== null ? round(((int) $micros) / 1_000_000, 2) : null,
                    'budget_period' => $micros !== null ? ($daily ? 'daily' : 'lifetime') : null,
                    'bid_strategy' => $a['biddingStrategyType'] ?? null, // MAXIMIZE_CONVERSIONS, TARGET_CPA...
                ] + $this->metricValues($m)
            );
            $this->progress->count(++$done, count($campaigns));
        }

        SocialAd::where('social_account_id', $this->account->id)
            ->whereNotIn('external_id', array_map('strval', array_keys($campaigns)))
            ->delete();

        return count($campaigns);
    }

    /**
     * Per campaign: search impression share (how often the ads showed, and why
     * not), video quartiles, and calls from ads. Kept in social_ads.stats; each
     * report is independent and a refusal is a warning.
     */
    protected function syncCampaignDetails(): void
    {
        $range = $this->range();
        $stats = [];
        $add = function (string $id, array $values) use (&$stats) {
            $stats[$id] = array_merge($stats[$id] ?? [], array_filter($values, fn ($v) => $v !== null));
        };
        $ratio = fn ($v) => $v === null ? null : round((float) $v * 100, 2);

        $this->attempt('search impression share', function () use ($range, $add, $ratio) {
            $rows = $this->rows('SELECT campaign.id, metrics.search_impression_share, metrics.search_budget_lost_impression_share, '
                . 'metrics.search_rank_lost_impression_share, metrics.search_top_impression_share, metrics.search_absolute_top_impression_share '
                . "FROM campaign WHERE $range AND campaign.advertising_channel_type = 'SEARCH'");
            foreach ($rows as $r) {
                $m = $r['metrics'] ?? [];
                $add((string) $r['campaign']['id'], [
                    'impression_share' => $ratio($m['searchImpressionShare'] ?? null),
                    'lost_to_budget' => $ratio($m['searchBudgetLostImpressionShare'] ?? null),
                    'lost_to_rank' => $ratio($m['searchRankLostImpressionShare'] ?? null),
                    'top_share' => $ratio($m['searchTopImpressionShare'] ?? null),
                    'absolute_top_share' => $ratio($m['searchAbsoluteTopImpressionShare'] ?? null),
                ]);
            }
        });
        $this->progress->at(0.3);

        $this->attempt('video watched', function () use ($range, $add, $ratio) {
            $rows = $this->rows('SELECT campaign.id, metrics.video_quartile_p25_rate, metrics.video_quartile_p50_rate, '
                . "metrics.video_quartile_p75_rate, metrics.video_quartile_p100_rate FROM campaign WHERE $range");
            foreach ($rows as $r) {
                $m = $r['metrics'] ?? [];
                if (!array_filter([$m['videoQuartileP25Rate'] ?? null, $m['videoQuartileP100Rate'] ?? null])) {
                    continue;
                }
                $add((string) $r['campaign']['id'], [
                    'video_p25' => $ratio($m['videoQuartileP25Rate'] ?? null),
                    'video_p50' => $ratio($m['videoQuartileP50Rate'] ?? null),
                    'video_p75' => $ratio($m['videoQuartileP75Rate'] ?? null),
                    'video_p100' => $ratio($m['videoQuartileP100Rate'] ?? null),
                ]);
            }
        });
        $this->progress->at(0.6);

        $this->attempt('calls from ads', function () use ($range, $add) {
            foreach ($this->rows("SELECT campaign.id, metrics.phone_calls, metrics.phone_impressions FROM campaign WHERE $range") as $r) {
                if (!empty($r['metrics']['phoneCalls'])) {
                    $add((string) $r['campaign']['id'], ['calls' => (int) $r['metrics']['phoneCalls'], 'call_impressions' => (int) ($r['metrics']['phoneImpressions'] ?? 0)]);
                }
            }

            // Each call's outcome and length (call reporting must be on in Google Ads).
            $from = $this->since->format('Y-m-d 00:00:00');
            $calls = $this->rows('SELECT campaign.id, call_view.call_status, call_view.call_duration_seconds FROM call_view '
                . "WHERE call_view.start_call_date_time >= '$from'");
            foreach (collect($calls)->groupBy(fn ($c) => (string) ($c['campaign']['id'] ?? '')) as $id => $list) {
                if ($id === '') {
                    continue;
                }
                $answered = $list->filter(fn ($c) => ($c['callView']['callStatus'] ?? '') === 'RECEIVED');
                $add((string) $id, [
                    'calls_answered' => $answered->count(),
                    'calls_missed' => $list->filter(fn ($c) => ($c['callView']['callStatus'] ?? '') === 'MISSED')->count(),
                    'call_avg_seconds' => $answered->isEmpty() ? null : (int) round($answered->avg(fn ($c) => (int) ($c['callView']['callDurationSeconds'] ?? 0))),
                ]);
            }
        });

        foreach (SocialAd::where('social_account_id', $this->account->id)->get() as $ad) {
            $ad->update(['stats' => ($stats[$ad->external_id] ?? []) ?: null]);
        }
    }

    /** The account's results per day. */
    protected function syncDaily(): int
    {
        $n = 0;
        foreach ($this->withMetrics('SELECT segments.date, {metrics} FROM customer WHERE {range}', 'daily results') as $row) {
            if (empty($row['segments']['date'])) {
                continue;
            }
            $values = $this->metricValues($row['metrics'] ?? []);
            unset($values['reach']);
            SocialAdDailyStat::updateOrCreate(
                ['social_account_id' => $this->account->id, 'date' => $row['segments']['date']],
                $values
            );
            $n++;
        }

        return $n;
    }

    /**
     * Each campaign's results split by one dimension, replacing the stored split.
     * Rows are read in full first, so a refused query keeps the previous data.
     */
    protected function syncBreakdown(string $name): int
    {
        $range = $this->range();
        $metrics = self::BREAKDOWN_METRICS;
        $limit = self::SEARCH_TERM_LIMIT;

        [$query, $segmentOf] = match ($name) {
            'age' => [
                "SELECT campaign.id, ad_group_criterion.age_range.type, $metrics FROM age_range_view WHERE $range",
                fn ($r) => $this->ageSegment($r['adGroupCriterion']['ageRange']['type'] ?? null),
            ],
            'gender' => [
                "SELECT campaign.id, ad_group_criterion.gender.type, $metrics FROM gender_view WHERE $range",
                fn ($r) => match ($r['adGroupCriterion']['gender']['type'] ?? null) {
                    'MALE' => 'male',
                    'FEMALE' => 'female',
                    default => 'unknown',
                },
            ],
            'country' => [
                "SELECT campaign.id, user_location_view.country_criterion_id, $metrics FROM user_location_view WHERE $range",
                fn ($r) => (string) ($r['userLocationView']['countryCriterionId'] ?? ''),
            ],
            'device' => [
                "SELECT campaign.id, segments.device, $metrics FROM campaign WHERE $range",
                fn ($r) => strtolower($r['segments']['device'] ?? 'unknown'),
            ],
            'network' => [
                "SELECT campaign.id, segments.ad_network_type, $metrics FROM campaign WHERE $range",
                fn ($r) => strtolower($r['segments']['adNetworkType'] ?? 'unknown'),
            ],
            'region' => [
                "SELECT campaign.id, segments.geo_target_region, $metrics FROM user_location_view WHERE $range",
                fn ($r) => $this->geoId($r['segments']['geoTargetRegion'] ?? null),
            ],
            'city' => [
                "SELECT campaign.id, segments.geo_target_city, $metrics FROM user_location_view WHERE $range",
                fn ($r) => $this->geoId($r['segments']['geoTargetCity'] ?? null),
            ],
            'hour' => [
                "SELECT campaign.id, segments.hour, $metrics FROM campaign WHERE $range",
                fn ($r) => isset($r['segments']['hour']) ? (string) (int) $r['segments']['hour'] : 'unknown',
            ],
            'day_of_week' => [
                "SELECT campaign.id, segments.day_of_week, $metrics FROM campaign WHERE $range",
                fn ($r) => strtolower($r['segments']['dayOfWeek'] ?? 'unknown'),
            ],
            'date' => [
                "SELECT campaign.id, segments.date, $metrics FROM campaign WHERE $range",
                fn ($r) => $r['segments']['date'] ?? 'unknown',
            ],
            // Named items keep their ID after a "|" so two with the same name stay apart.
            'ad_group' => [
                "SELECT campaign.id, ad_group.id, ad_group.name, $metrics FROM ad_group WHERE $range",
                fn ($r) => ($r['adGroup']['name'] ?? 'Ad group') . '|' . ($r['adGroup']['id'] ?? ''),
            ],
            'ad' => [
                "SELECT campaign.id, ad_group.name, ad_group_ad.ad.id, ad_group_ad.ad.name, ad_group_ad.ad.type, "
                    . "ad_group_ad.ad.responsive_search_ad.headlines, $metrics FROM ad_group_ad WHERE $range",
                fn ($r) => $this->adLabel($r) . '|' . ($r['adGroupAd']['ad']['id'] ?? ''),
            ],
            'keyword' => [
                "SELECT campaign.id, ad_group_criterion.criterion_id, ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type, "
                    . "ad_group_criterion.quality_info.quality_score, $metrics FROM keyword_view WHERE $range",
                fn ($r) => ($r['adGroupCriterion']['keyword']['text'] ?? '?') . '|' . ($r['adGroupCriterion']['criterionId'] ?? ''),
            ],
            'search_term' => [
                "SELECT campaign.id, search_term_view.search_term, $metrics FROM search_term_view WHERE $range ORDER BY metrics.impressions DESC LIMIT $limit",
                fn ($r) => $r['searchTermView']['searchTerm'] ?? 'unknown',
            ],
            // Conversions by action can't be read with cost: cost stays 0.
            'conversion_action' => [
                "SELECT campaign.id, segments.conversion_action_name, segments.conversion_action_category, metrics.conversions, metrics.conversions_value FROM campaign WHERE $range",
                fn ($r) => $r['segments']['conversionActionName'] ?? 'unknown',
            ],
            'landing_page' => [
                "SELECT campaign.id, landing_page_view.unexpanded_final_url, $metrics FROM landing_page_view WHERE $range",
                fn ($r) => $r['landingPageView']['unexpandedFinalUrl'] ?? 'unknown',
            ],
        };

        $extraOf = match ($name) {
            'keyword' => fn ($r) => array_filter([
                'match_type' => $r['adGroupCriterion']['keyword']['matchType'] ?? null,
                'quality_score' => $r['adGroupCriterion']['qualityInfo']['qualityScore'] ?? null,
            ]),
            'ad' => fn ($r) => array_filter(['type' => $r['adGroupAd']['ad']['type'] ?? null, 'ad_group' => $r['adGroup']['name'] ?? null]),
            'conversion_action' => fn ($r) => array_filter(['category' => $r['segments']['conversionActionCategory'] ?? null]),
            default => null,
        };

        $rows = $this->rows($query);

        if ($name === 'country') {
            // Google answers with geo target IDs: turn them into country codes.
            $codes = $this->countryCodes(array_map(fn ($r) => (int) ($r['userLocationView']['countryCriterionId'] ?? 0), $rows));
            $segmentOf = fn ($r) => $codes[(int) ($r['userLocationView']['countryCriterionId'] ?? 0)] ?? 'unknown';
        }
        if (in_array($name, ['region', 'city'], true)) {
            // ...and region / city IDs into names.
            $idOf = $segmentOf;
            $names = $this->geoNames(array_map(fn ($r) => (int) $idOf($r), $rows));
            $segmentOf = fn ($r) => $names[(int) $idOf($r)] ?? 'unknown';
        }

        $now = now();
        $records = [];
        foreach ($rows as $r) {
            $campaignId = (string) ($r['campaign']['id'] ?? '');
            $segment = mb_substr((string) $segmentOf($r), 0, 150) ?: 'unknown';
            if ($campaignId === '') {
                continue;
            }
            $m = $this->metricValues($r['metrics'] ?? []);
            $key = "$campaignId|$segment";
            $extra = array_merge(json_decode($records[$key]['extra'] ?? '[]', true) ?: [], $extraOf ? $extraOf($r) : []);
            $records[$key] = [
                'social_account_id' => $this->account->id,
                'ad_external_id' => $campaignId,
                'breakdown' => $name,
                'segment' => $segment,
                'spend' => ($records[$key]['spend'] ?? 0) + $m['spend'],
                'impressions' => ($records[$key]['impressions'] ?? 0) + $m['impressions'],
                'reach' => 0,
                'clicks' => ($records[$key]['clicks'] ?? 0) + $m['clicks'],
                'conversions' => ($records[$key]['conversions'] ?? 0) + $m['conversions'],
                'conversion_value' => ($records[$key]['conversion_value'] ?? 0) + $m['conversion_value'],
                'extra' => $extra ? json_encode($extra) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($name, $records) {
            SocialAdBreakdown::where('social_account_id', $this->account->id)->where('breakdown', $name)->delete();
            // Upsert, not insert: segments MySQL treats as equal are one key. Their results are added up.
            foreach (array_chunk(array_values($records), 500) as $chunk) {
                SocialAdBreakdown::upsert(
                    $chunk,
                    ['social_account_id', 'ad_external_id', 'breakdown', 'segment'],
                    [
                        'spend' => DB::raw('`spend` + VALUES(`spend`)'),
                        'impressions' => DB::raw('`impressions` + VALUES(`impressions`)'),
                        'clicks' => DB::raw('`clicks` + VALUES(`clicks`)'),
                        'conversions' => DB::raw('`conversions` + VALUES(`conversions`)'),
                        'conversion_value' => DB::raw('`conversion_value` + VALUES(`conversion_value`)'),
                        'updated_at',
                    ]
                );
            }
        });

        return count($records);
    }

    // -------------------------------------------------------------- Helpers

    /** Run a query on this account, through its manager account when it has one. */
    protected function rows(string $query): array
    {
        $this->checkStop();

        return $this->google->searchAll(
            $this->account->external_id,
            $query,
            (string) $this->account->access_token,
            $this->account->meta['login_customer_id'] ?? null
        );
    }

    /**
     * Run a query with {metrics} and {range} filled in. If Google refuses the
     * engagement metrics for this report, run it again without them.
     */
    protected function withMetrics(string $template, string $what): array
    {
        $build = fn (array $metrics) => strtr($template, ['{metrics}' => implode(', ', $metrics), '{range}' => $this->range()]);

        try {
            return $this->rows($build(array_merge(self::CORE_METRICS, self::ENGAGEMENT_METRICS)));
        } catch (GoogleAdsException $e) {
            $rows = $this->rows($build(self::CORE_METRICS)); // throws again if the problem wasn't the metrics
            $this->warn("engagement metrics of the $what", $e);

            return $rows;
        }
    }

    protected function range(): string
    {
        return "segments.date BETWEEN '{$this->since->toDateString()}' AND '" . now()->toDateString() . "'";
    }

    /** Google's metrics (camelCase, zeros left out, int64 as strings) as column values. */
    protected function metricValues(array $m): array
    {
        return [
            'spend' => round(((int) ($m['costMicros'] ?? 0)) / 1_000_000, 2),
            'impressions' => (int) ($m['impressions'] ?? 0),
            'reach' => 0, // Google Ads has no reach per campaign over a period
            'clicks' => (int) ($m['clicks'] ?? 0),
            'conversions' => round((float) ($m['conversions'] ?? 0), 2),
            'conversion_value' => round((float) ($m['conversionsValue'] ?? 0), 2),
            'interactions' => (int) ($m['interactions'] ?? 0),
            'engagements' => (int) ($m['engagements'] ?? 0),
            'video_views' => (int) ($m['videoTrueviewViews'] ?? 0),
        ];
    }

    /** "geoTargetConstants/1012873" → "1012873". */
    protected function geoId(?string $resource): string
    {
        return $resource && preg_match('#(\d+)$#', $resource, $m) ? $m[1] : '0';
    }

    /** An ad's name, else its first headline, else its type ("Responsive search ad"). */
    protected function adLabel(array $r): string
    {
        $ad = $r['adGroupAd']['ad'] ?? [];
        $headline = $ad['responsiveSearchAd']['headlines'][0]['text'] ?? null;

        return ($ad['name'] ?? '') ?: ($headline ?: \Illuminate\Support\Str::headline(strtolower($ad['type'] ?? 'ad')));
    }

    /** AGE_RANGE_25_34 → "25-34", AGE_RANGE_65_UP → "65+". */
    protected function ageSegment(?string $type): string
    {
        if ($type && preg_match('/^AGE_RANGE_(\d+)_(\d+|UP)$/', $type, $m)) {
            return $m[2] === 'UP' ? "{$m[1]}+" : "{$m[1]}-{$m[2]}";
        }

        return 'unknown';
    }

    /**
     * Country code of each geo target constant ID (2840 → "US").
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    protected function countryCodes(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        $missing = array_values(array_diff($ids, array_keys(self::$countryCodes)));

        foreach (array_chunk($missing, 200) as $chunk) {
            $rows = $this->rows('SELECT geo_target_constant.id, geo_target_constant.country_code FROM geo_target_constant '
                . 'WHERE geo_target_constant.id IN (' . implode(',', $chunk) . ')');
            foreach ($rows as $r) {
                $geo = $r['geoTargetConstant'] ?? [];
                if (isset($geo['id'])) {
                    self::$countryCodes[(int) $geo['id']] = $geo['countryCode'] ?? 'unknown';
                }
            }
        }

        return array_intersect_key(self::$countryCodes, array_flip($ids));
    }

    /**
     * Readable name of each region / city geo target ("Beirut, Beirut Governorate, Lebanon").
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    protected function geoNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        $missing = array_values(array_diff($ids, array_keys(self::$geoNames)));

        foreach (array_chunk($missing, 200) as $chunk) {
            $rows = $this->rows('SELECT geo_target_constant.id, geo_target_constant.name, geo_target_constant.canonical_name FROM geo_target_constant '
                . 'WHERE geo_target_constant.id IN (' . implode(',', $chunk) . ')');
            foreach ($rows as $r) {
                $geo = $r['geoTargetConstant'] ?? [];
                if (isset($geo['id'])) {
                    self::$geoNames[(int) $geo['id']] = str_replace(',', ', ', $geo['canonicalName'] ?? $geo['name'] ?? 'unknown');
                }
            }
        }

        return array_intersect_key(self::$geoNames, array_flip($ids));
    }
}
