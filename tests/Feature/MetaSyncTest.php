<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\Social\SocialAd;
use App\Models\Social\SocialAdBreakdown;
use App\Models\Social\SocialAdDailyStat;
use App\Models\Social\SocialCompetitor;
use App\Models\Social\SocialDemographic;
use App\Models\Social\SocialHashtag;
use App\Models\Social\SocialInsight;
use App\Models\Social\SocialMention;
use App\Models\Social\SocialPost;
use App\Services\Meta\MetaSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function company(): Company
    {
        return Company::create(['name' => 'Acme', 'meta_app_id' => '123', 'meta_app_secret' => 'app-secret']);
    }

    /** Path after the Graph version, and the query, of a faked request. */
    protected function parts(Request $request): array
    {
        $url = parse_url($request->url());
        parse_str($url['query'] ?? '', $q);

        return [preg_replace('#^/v[\d.]+/#', '', $url['path']), $q];
    }

    protected function error(string $message, int $code = 100)
    {
        return Http::response(['error' => ['message' => $message, 'code' => $code]], 400);
    }

    /** Fake Graph API for an Instagram account "ig1". */
    protected function fakeInstagram(): void
    {
        $data = fn (array $rows) => Http::response(['data' => $rows]);
        $byType = fn (array $results, string $key) => ['breakdowns' => [['dimension_keys' => [$key], 'results' => $results]]];

        Http::fake(function (Request $request) use ($data, $byType) {
            [$path, $q] = $this->parts($request);
            $metric = $q['metric'] ?? '';

            return match (true) {
                $path === 'ig1' && str_contains($q['fields'] ?? '', 'business_discovery') => Http::response(['business_discovery' => [
                    'username' => 'rival', 'name' => 'Rival Shop', 'followers_count' => 1200, 'media_count' => 300,
                    'media' => ['data' => [
                        ['id' => 'r1', 'like_count' => 100, 'comments_count' => 10, 'timestamp' => now()->subDays(2)->toIso8601String(), 'permalink' => 'https://instagram.test/p/r1', 'caption' => 'Big sale'],
                        ['id' => 'r2', 'like_count' => 50, 'comments_count' => 4, 'timestamp' => now()->subDays(40)->toIso8601String()],
                    ]],
                ]]),
                $path === 'ig1' => Http::response(['username' => 'acme', 'name' => 'Acme', 'followers_count' => 500, 'follows_count' => 20, 'media_count' => 80]),
                $path === 'ig1/media' => $data([
                    ['id' => 'm1', 'media_type' => 'IMAGE', 'media_product_type' => 'FEED', 'timestamp' => now()->subDay()->toIso8601String(), 'like_count' => 10, 'comments_count' => 0],
                    ['id' => 'm2', 'media_type' => 'VIDEO', 'media_product_type' => 'REELS', 'is_shared_to_feed' => false, 'timestamp' => now()->subDays(2)->toIso8601String(), 'comments_count' => 0],
                    ['id' => 'm3', 'media_type' => 'VIDEO', 'media_product_type' => 'REELS', 'is_shared_to_feed' => true, 'timestamp' => now()->subDays(3)->toIso8601String(), 'comments_count' => 0],
                ]),
                $path === 'm1/insights' => $data([['name' => 'reach', 'values' => [['value' => 300]]], ['name' => 'profile_visits', 'values' => [['value' => 7]]], ['name' => 'follows', 'values' => [['value' => 2]]]]),
                in_array($path, ['m2/insights', 'm3/insights']) => $data([['name' => 'reach', 'values' => [['value' => 900]]], ['name' => 'ig_reels_avg_watch_time', 'values' => [['value' => 4200]]]]),
                $path === 'ig1/stories' => $data([['id' => 's1', 'media_type' => 'IMAGE', 'timestamp' => now()->subHours(2)->toIso8601String(), 'permalink' => 'https://instagram.test/s/s1']]),
                $path === 's1/insights' && $metric === 'navigation' => $data([['name' => 'navigation', 'total_value' => $byType([
                    ['dimension_values' => ['tap_forward'], 'value' => 20], ['dimension_values' => ['tap_exit'], 'value' => 5],
                ], 'story_navigation_action_type')]]),
                $path === 's1/insights' => $data([['name' => 'reach', 'values' => [['value' => 50]]], ['name' => 'replies', 'values' => [['value' => 3]]]]),

                // Totals per day
                $path === 'ig1/insights' && $metric === 'profile_views,website_clicks' => $this->error('(#100) metric[0] must be one of the following values: reach, ...'),
                $path === 'ig1/insights' && $metric === 'follows_and_unfollows,reach' => $data([
                    ['name' => 'follows_and_unfollows', 'total_value' => $byType([['dimension_values' => ['FOLLOWER'], 'value' => 4], ['dimension_values' => ['NON_FOLLOWER'], 'value' => 1]], 'follow_type')],
                    ['name' => 'reach', 'total_value' => $byType([['dimension_values' => ['FOLLOWER'], 'value' => 30], ['dimension_values' => ['NON_FOLLOWER'], 'value' => 70]], 'follow_type')],
                ]),
                $path === 'ig1/insights' && $metric === 'profile_links_taps' => $data([
                    ['name' => 'profile_links_taps', 'total_value' => ['value' => 3] + $byType([['dimension_values' => ['CALL'], 'value' => 2], ['dimension_values' => ['DIRECTION'], 'value' => 1]], 'contact_button_type')],
                ]),
                $path === 'ig1/insights' && $metric === 'online_followers' => $data([['name' => 'online_followers', 'values' => [
                    ['value' => ['0' => 10, '9' => 40, '20' => 60], 'end_time' => now()->subDays(2)->toIso8601String()],
                    ['value' => ['0' => 20, '9' => 60, '20' => 80], 'end_time' => now()->subDay()->toIso8601String()],
                ]]]),
                $path === 'ig1/insights' && $metric === 'reached_audience_demographics' => $this->error('(#100) Invalid metric'),
                $path === 'ig1/insights' && $metric === 'follower_demographics' && ($q['breakdown'] ?? '') === 'age' => $data([
                    ['name' => 'follower_demographics', 'total_value' => $byType([['dimension_values' => ['25-34'], 'value' => 300]], 'age')],
                ]),
                $path === 'ig1/insights' => $data([]),

                // Listening
                $path === 'ig1/tags' => $data([['id' => 't1', 'username' => 'fan', 'caption' => 'Love @acme', 'media_type' => 'IMAGE', 'timestamp' => now()->subDay()->toIso8601String(), 'like_count' => 5, 'comments_count' => 1]]),
                $path === 'ig_hashtag_search' => $data([['id' => 'h1']]),
                $path === 'h1/top_media' => $data([['id' => 'hp1', 'like_count' => 900, 'comments_count' => 30, 'timestamp' => now()->subDays(3)->toIso8601String(), 'media_type' => 'IMAGE']]),
                $path === 'h1/recent_media' => $data([['id' => 'hp2', 'like_count' => 2, 'timestamp' => now()->subHour()->toIso8601String(), 'media_type' => 'IMAGE']]),
                default => $this->error("Unexpected call: $path"),
            };
        });
    }

    protected function instagram(): SocialAccount
    {
        $account = SocialAccount::create([
            'company_id' => $this->company()->id, 'platform' => SocialAccount::INSTAGRAM,
            'external_id' => 'ig1', 'username' => 'acme', 'access_token' => 'tok',
        ]);
        $account->competitors()->create(['username' => 'rival']);
        $account->hashtags()->create(['name' => 'summer']);

        return $account->load('company');
    }

    public function test_instagram_fetch_reads_trial_reels_stories_daily_totals_and_listening(): void
    {
        $this->fakeInstagram();
        $account = $this->instagram();

        $result = app(MetaSyncService::class)->syncAccount($account, now()->subDays(5));
        $account->refresh();
        $posts = SocialPost::where('social_account_id', $account->id)->get()->keyBy('external_id');

        // Reels: one not shared to the feed counts as a trial reel; metrics by product type.
        $this->assertTrue($posts['m2']->is_trial_reel);
        $this->assertFalse($posts['m3']->is_trial_reel);
        $this->assertSame('Trial reel', $posts['m2']->type_label);
        $this->assertSame(4200, $posts['m2']->insights['ig_reels_avg_watch_time']);
        $this->assertSame(7, $posts['m1']->insights['profile_visits']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'm2/insights') && str_contains(urldecode($r->url()), 'ig_reels_video_view_total_time'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'm1/insights') && str_contains(urldecode($r->url()), 'ig_reels_avg_watch_time'));

        // Story with its replies and taps.
        $story = $posts['s1'];
        $this->assertSame(SocialPost::STORY, $story->media_type);
        $this->assertSame(3, $story->insights['replies']);
        $this->assertSame(20, $story->insights['taps_forward']);
        $this->assertSame(5, $story->insights['exits']);
        $this->assertSame(['m1', 'm2', 'm3'], SocialPost::where('social_account_id', $account->id)->notStories()->orderBy('external_id')->pluck('external_id')->all());

        // Daily totals: follows, unfollows, reach by followers, contact taps; profile views refused quietly.
        $days = SocialInsight::where('social_account_id', $account->id)->where('metric', 'follows_and_unfollows.follower')->count();
        $this->assertGreaterThanOrEqual(4, $days);
        $this->assertSame($days * 4, (int) SocialInsight::where('metric', 'follows_and_unfollows.follower')->sum('value'));
        $this->assertSame($days, (int) SocialInsight::where('metric', 'follows_and_unfollows.non_follower')->sum('value'));
        $this->assertSame($days * 70, (int) SocialInsight::where('metric', 'reach.non_follower')->sum('value'));
        $this->assertSame($days * 3, (int) SocialInsight::where('metric', 'profile_links_taps')->sum('value'));
        $this->assertSame($days * 2, (int) SocialInsight::where('metric', 'profile_links_taps.call')->sum('value'));
        $this->assertNull($account->last_sync_error, (string) $account->last_sync_error);
        $this->assertSame(now('America/Los_Angeles')->subDay()->toDateString(), $account->meta['daily_totals']['until']);

        // Followers online: the average of each hour.
        $online = SocialDemographic::where('social_account_id', $account->id)->where('metric', 'online_followers')->pluck('value', 'segment');
        $this->assertSame(50, (int) $online['9']);
        $this->assertSame(70, (int) $online['20']);

        // Tagged posts, competitors and hashtags.
        $this->assertSame('fan', SocialMention::where('social_account_id', $account->id)->where('kind', 'tag')->value('username'));
        $rival = SocialCompetitor::where('username', 'rival')->first();
        $this->assertSame(1200, $rival->followers);
        $this->assertSame(1, $rival->stats['posts_30d']);
        $this->assertSame(75, $rival->stats['avg_likes']);
        $this->assertSame(1200, $rival->history[now()->toDateString()]);
        $tag = SocialHashtag::where('name', 'summer')->first();
        $this->assertSame('h1', $tag->external_id);
        $this->assertTrue((bool) $tag->posts()->where('external_id', 'hp1')->value('is_top'));
        $this->assertFalse((bool) $tag->posts()->where('external_id', 'hp2')->value('is_top'));
        $this->assertSame(1, $result['counts']['stories']);

        // A second fetch only reads the last days of totals again.
        $firstRun = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'metric_type=total_value') && str_contains($pair[0]->url(), 'period=day'))->count();
        app(MetaSyncService::class)->syncAccount($account->fresh()->load('company'), now()->subDays(5));
        $both = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'metric_type=total_value') && str_contains($pair[0]->url(), 'period=day'))->count();
        $this->assertLessThan($firstRun, $both - $firstRun);
    }

    public function test_stories_command_reads_live_stories_only(): void
    {
        $this->fakeInstagram();
        $account = $this->instagram();

        $this->artisan('social:stories')->assertSuccessful();

        $this->assertSame(['s1'], SocialPost::where('social_account_id', $account->id)->pluck('external_id')->all());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'ig1/media'));
    }

    protected function fakeAds(bool $refuseFullFields = false): void
    {
        $data = fn (array $rows) => Http::response(['data' => $rows]);

        Http::fake(function (Request $request) use ($data, $refuseFullFields) {
            [$path, $q] = $this->parts($request);

            return match (true) {
                $path === 'act_1' => Http::response(['currency' => 'USD', 'account_status' => 1, 'amount_spent' => '123456', 'balance' => '500', 'spend_cap' => '0']),
                $path === 'act_1/ads' && $refuseFullFields && str_contains($q['fields'], 'adset{') => $this->error('(#100) Tried accessing nonexisting field (targeting)'),
                $path === 'act_1/ads' => $data([[
                    'id' => 'a1', 'name' => 'Lead ad', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'created_time' => now()->subDays(10)->toIso8601String(),
                    'campaign' => ['id' => 'c1', 'name' => 'Leads Q4', 'objective' => 'OUTCOME_LEADS', 'daily_budget' => '5000', 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP'],
                    'adset' => ['id' => 's1', 'name' => 'Beirut women', 'end_time' => '2026-12-31T00:00:00+0000', 'optimization_goal' => 'LEAD_GENERATION', 'targeting' => [
                        'age_min' => 25, 'age_max' => 45, 'genders' => [2],
                        'geo_locations' => ['countries' => ['LB'], 'cities' => [['name' => 'Beirut', 'radius' => 10, 'distance_unit' => 'kilometer']]],
                        'flexible_spec' => [['interests' => [['name' => 'Fashion']]]],
                    ]],
                    'creative' => ['image_url' => 'https://img.test/a.jpg', 'body' => 'Get 20% off', 'title' => 'Sale', 'call_to_action_type' => 'SIGN_UP'],
                    'insights' => ['data' => [[
                        'spend' => '100.50', 'impressions' => '10000', 'reach' => '4000', 'clicks' => '200', 'frequency' => '2.5',
                        'actions' => [['action_type' => 'link_click', 'value' => '150'], ['action_type' => 'lead', 'value' => '12'], ['action_type' => 'video_view', 'value' => '800']],
                        'video_thruplay_watched_actions' => [['action_type' => 'video_view', 'value' => '300']],
                        'quality_ranking' => 'ABOVE_AVERAGE',
                    ]]],
                ]]),
                $path === 'act_1/insights' && ($q['level'] ?? '') === 'account' => $data([[
                    'date_start' => now()->subDay()->toDateString(), 'spend' => '50', 'impressions' => '5000', 'reach' => '2000', 'clicks' => '100',
                    'actions' => [['action_type' => 'lead', 'value' => '6'], ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '4']],
                ]]),
                $path === 'act_1/insights' && ($q['breakdowns'] ?? '') === 'hourly_stats_aggregated_by_advertiser_time_zone' => $data([
                    ['ad_id' => 'a1', 'hourly_stats_aggregated_by_advertiser_time_zone' => '09:00:00 - 09:59:59', 'spend' => '10', 'impressions' => '100', 'clicks' => '5'],
                ]),
                $path === 'act_1/insights' => $data([]),
                default => $this->error("Unexpected call: $path"),
            };
        });
    }

    protected function adAccount(): SocialAccount
    {
        return SocialAccount::create([
            'company_id' => $this->company()->id, 'platform' => SocialAccount::ADS,
            'external_id' => 'act_1', 'access_token' => 'tok', 'token_expires_at' => now()->addMonth(),
        ])->load('company');
    }

    public function test_ads_fetch_reads_setup_creative_results_daily_and_account(): void
    {
        $this->fakeAds();
        $account = $this->adAccount();

        app(MetaSyncService::class)->syncAccount($account, now()->subDays(30));
        $account->refresh();
        $ad = SocialAd::where('external_id', 'a1')->first();

        // Budget (cents → dollars), bidding, end date and targeting in words.
        $this->assertSame('50.00', $ad->budget);
        $this->assertSame('daily', $ad->budget_period);
        $this->assertSame('campaign', $ad->setup['budget_level']);
        $this->assertSame('Highest volume', SocialAd::bidLabel($ad->bid_strategy));
        $this->assertSame('2026-12-31', $ad->ended_at->toDateString());
        $this->assertSame('Women, 25–45', $ad->setup['targeting']['People']);
        $this->assertStringContainsString('Lebanon', $ad->setup['targeting']['Places']);
        $this->assertStringContainsString('Beirut +10 kilometer', $ad->setup['targeting']['Places']);
        $this->assertSame('Fashion', $ad->setup['targeting']['Interests']);

        // Creative and results.
        $this->assertSame('Get 20% off', $ad->creative['text']);
        $this->assertSame('SIGN_UP', $ad->creative['button']);
        $this->assertEquals(12, $ad->stats['leads']);
        $this->assertEquals(150, $ad->stats['link_clicks']);
        $this->assertEquals(300, $ad->stats['thruplays']);
        $this->assertSame(800, $ad->video_views);
        $this->assertSame('ABOVE_AVERAGE', $ad->stats['quality_ranking']);
        $this->assertSame(['key' => 'leads', 'label' => 'Leads', 'value' => 12], $ad->mainResult());

        // Account money and status.
        $this->assertEquals(1234.56, $account->meta['amount_spent']);
        $this->assertEquals(5.0, $account->meta['balance']);
        $this->assertNull($account->meta['spend_cap']);
        $this->assertSame(1, $account->meta['account_status']);

        // Day by day, and the hour split.
        $day = SocialAdDailyStat::where('social_account_id', $account->id)->first();
        $this->assertSame(2000, $day->reach);
        $this->assertEquals(6, $day->stats['leads']);
        $this->assertEquals(4, $day->stats['messages']);
        $hour = SocialAdBreakdown::where('breakdown', 'hour')->first();
        $this->assertSame('09:00', SocialAdBreakdown::label('hour', $hour->segment));
        $this->assertNull($account->last_sync_error, (string) $account->last_sync_error);
    }

    public function test_refused_ad_details_fall_back_to_the_basic_fields(): void
    {
        $this->fakeAds(refuseFullFields: true);
        $account = $this->adAccount();

        app(MetaSyncService::class)->syncAccount($account, now()->subDays(30));

        $this->assertSame('100.50', SocialAd::where('external_id', 'a1')->value('spend'));
        $this->assertStringContainsString('Ad details (budget, targeting, creative, results)', $account->fresh()->last_sync_error);
    }

    public function test_facebook_fetch_reads_video_reels_stories_follows_and_leads(): void
    {
        config(['meta.leads' => true]);
        $data = fn (array $rows) => Http::response(['data' => $rows]);
        Http::fake(function (Request $request) use ($data) {
            [$path, $q] = $this->parts($request);
            $metric = $q['metric'] ?? '';

            return match (true) {
                $path === 'p1' => Http::response(['name' => 'Acme Page', 'followers_count' => 900]),
                $path === 'p1/posts' => $data([
                    ['id' => 'p1_100', 'status_type' => 'added_video', 'created_time' => now()->subDay()->toIso8601String(), 'message' => 'Our reel',
                        'attachments' => ['data' => [['media_type' => 'video', 'type' => 'video_inline', 'target' => ['id' => 'v100']]]]],
                    ['id' => 'p1_200', 'status_type' => 'added_photos', 'created_time' => now()->subDays(2)->toIso8601String()],
                ]),
                $path === 'p1_100/insights' => $data([['name' => 'post_total_media_view_unique', 'values' => [['value' => 100]]], ['name' => 'post_video_avg_time_watched', 'values' => [['value' => 12000]]]]),
                $path === 'p1_200/insights' => $data([['name' => 'post_total_media_view_unique', 'values' => [['value' => 40]]]]),
                $path === 'p1/video_reels' => $data([
                    ['id' => 'v100', 'description' => 'Our reel', 'created_time' => now()->subDay()->toIso8601String()],
                    ['id' => 'v300', 'description' => 'Reel only', 'created_time' => now()->subDays(3)->toIso8601String(), 'permalink_url' => '/reel/v300'],
                ]),
                str_ends_with($path, '/video_insights') => $data([['name' => 'blue_reels_play_count', 'values' => [['value' => 500]]]]),
                $path === 'p1/stories' => $data([['post_id' => 'p1_400', 'status' => 'PUBLISHED', 'creation_time' => (string) now()->subHours(3)->timestamp, 'media_type' => 'photo', 'url' => 'https://facebook.test/story']]),
                $path === 'p1_400/insights' => $data([['name' => 'story_total_media_view_unique', 'values' => [['value' => 80]]], ['name' => 'pages_fb_story_replies', 'values' => [['value' => 2]]]]),
                $path === 'p1/insights' && $metric === 'page_daily_follows_unique' => $data([['name' => 'page_daily_follows_unique', 'values' => [['value' => 3, 'end_time' => now()->startOfDay()->toIso8601String()]]]]),
                $path === 'p1/insights' => $data([]),
                $path === 'p1/conversations' => $data([]),
                $path === 'p1/leadgen_forms' => $data([['id' => 'f1', 'name' => 'Contact form']]),
                $path === 'f1/leads' => $data([['id' => 'l1', 'created_time' => now()->subDay()->toIso8601String(), 'ad_name' => 'Lead ad',
                    'field_data' => [['name' => 'full_name', 'values' => ['Rita K']], ['name' => 'phone_number', 'values' => ['+9611']]]]]),
                default => $this->error("Unexpected call: $path"),
            };
        });
        $page = SocialAccount::create(['company_id' => $this->company()->id, 'platform' => SocialAccount::FACEBOOK, 'external_id' => 'p1', 'access_token' => 'tok'])->load('company');

        app(MetaSyncService::class)->syncAccount($page, now()->subDays(7));
        $posts = SocialPost::where('social_account_id', $page->id)->get()->keyBy('external_id');

        // The video post is the reel v100: one post with both sets of numbers.
        $this->assertSame('REELS', $posts['p1_100']->media_type);
        $this->assertSame(12000, $posts['p1_100']->insights['post_video_avg_time_watched']);
        $this->assertSame(500, $posts['p1_100']->insights['blue_reels_play_count']);
        $this->assertArrayNotHasKey('v100', $posts->all());
        // A reel without a post gets its own.
        $this->assertSame('https://www.facebook.com/reel/v300', $posts['v300']->permalink);
        // Video metrics are only asked for video posts.
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'p1_200/insights') && str_contains(urldecode($r->url()), 'post_video'));

        // Story metrics come under Meta's story names and are kept under Instagram's.
        $this->assertSame(SocialPost::STORY, $posts['p1_400']->media_type);
        $this->assertSame(80, $posts['p1_400']->reach);
        $this->assertSame(2, $posts['p1_400']->insights['replies']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'p1_400/insights') && str_contains(urldecode($r->url()), 'pages_fb_story_replies'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'video_insights') && str_contains(urldecode($r->url()), 'post_impressions_unique'));
        $this->assertSame(3, (int) SocialInsight::where('metric', 'page_daily_follows_unique')->sum('value'));

        $lead = $page->leads()->first();
        $this->assertSame('Rita K', $lead->person);
        $this->assertSame('+9611', $lead->fields['phone_number']);
        $this->assertSame('Contact form', $lead->form_name);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'dialog') === false && str_contains($r->url(), 'f1/leads') && str_contains(urldecode($r->url()), 'time_created'));
    }

    public function test_reels_and_stories_refused_for_permissions_are_skipped_quietly(): void
    {
        Http::fake(function (Request $request) {
            [$path] = $this->parts($request);

            return match (true) {
                $path === 'p1' => Http::response(['name' => 'Acme Page']),
                $path === 'p1/video_reels' => $this->error('(#200) Requires pages_manage_posts permission to manage the object', 200),
                $path === 'p1/stories' => $this->error('(#10) This endpoint requires the pages_manage_engagement permission', 10),
                $path === 'p1/insights' && str_contains($request->url(), 'page_video_views') => $this->error('(#100) Invalid metric'),
                default => Http::response(['data' => []]),
            };
        });
        $page = SocialAccount::create(['company_id' => $this->company()->id, 'platform' => SocialAccount::FACEBOOK, 'external_id' => 'p1', 'access_token' => 'tok'])->load('company');

        app(MetaSyncService::class)->syncAccount($page, now()->subDays(7));

        // Only the real problem is reported.
        $error = (string) $page->fresh()->last_sync_error;
        $this->assertStringContainsString("page_video_views", $error);
        $this->assertStringNotContainsString('Reels', $error);
        $this->assertStringNotContainsString('Stories', $error);
    }

    public function test_step_names_fit_the_progress_column(): void
    {
        // social_accounts.sync_step is 30 characters: a longer name stopped Instagram fetches.
        foreach (\App\Services\Meta\SyncProgress::LABELS as $step => $label) {
            $this->assertLessThanOrEqual(30, mb_strlen($label), "Step '$step' is too long");
        }

        $seen = [];
        $this->fakeInstagram();
        app(MetaSyncService::class)->syncAccount($this->instagram(), now()->subDays(2), onProgress: function ($percent, $step) use (&$seen) {
            $seen[] = $step;
        });
        $this->assertContains('Listening', $seen);
    }

    public function test_lead_permissions_are_only_asked_for_when_turned_on(): void
    {
        $client = new \App\Services\Meta\MetaClient('123', 'secret');

        config(['meta.leads' => false]);
        $this->assertStringNotContainsString('leads_retrieval', $client->loginUrl('https://app.test/cb', 's'));

        config(['meta.leads' => true]);
        $this->assertStringContainsString('leads_retrieval', urldecode($client->loginUrl('https://app.test/cb', 's')));
    }

    public function test_mentions_webhook_is_verified_signed_and_stored(): void
    {
        $company = $this->company();
        $key = str_repeat('k', 40);
        $company->forceFill(['meta_webhook_key' => $key])->save();
        $account = SocialAccount::create(['company_id' => $company->id, 'platform' => SocialAccount::INSTAGRAM, 'external_id' => 'ig1', 'access_token' => 'tok']);

        $this->get("/api/webhooks/meta/$key?hub.mode=subscribe&hub.verify_token=$key&hub.challenge=4242")->assertOk()->assertSee('4242');
        $this->get("/api/webhooks/meta/$key?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1")->assertForbidden();

        Http::fake(fn (Request $r) => str_contains(urldecode($r->url()), 'mentioned_media.media_id(m9)')
            ? Http::response(['mentioned_media' => ['id' => 'm9', 'caption' => 'Thanks @acme', 'username' => 'fan2', 'timestamp' => now()->toIso8601String(), 'like_count' => 3]])
            : $this->error('Unexpected'));

        $body = json_encode(['object' => 'instagram', 'entry' => [['id' => 'ig1', 'changes' => [['field' => 'mentions', 'value' => ['media_id' => 'm9']]]]]]);
        $post = fn (string $signature) => $this->call('POST', "/api/webhooks/meta/$key", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $signature], $body);

        $post('sha256=bad')->assertStatus(401);
        $post('sha256=' . hash_hmac('sha256', $body, 'app-secret'))->assertOk()->assertJson(['stored' => 1]);

        $mention = SocialMention::where('social_account_id', $account->id)->first();
        $this->assertSame('caption', $mention->kind);
        $this->assertSame('fan2', $mention->username);
        $this->assertNotNull($company->fresh()->meta_webhook_last_at);
    }
}
