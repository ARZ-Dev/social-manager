<?php

namespace Tests\Feature;

use App\Jobs\SyncSocialAccounts;
use App\Livewire\Social\SocialMediaView;
use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\Social\SocialAd;
use App\Models\Social\SocialAdBreakdown;
use App\Models\Social\SocialAdDailyStat;
use App\Models\Social\SocialBalance;
use App\Models\Social\SocialBulkMessage;
use App\Models\Social\SocialConversation;
use App\Models\Social\SocialDemographic;
use App\Models\Social\SocialHashtag;
use App\Models\Social\SocialInsight;
use App\Models\Social\SocialLead;
use App\Models\Social\SocialMention;
use App\Models\Social\SocialPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SocialMediaViewTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Acme']);
        $this->user = User::create([
            'username' => 'tester', 'first_name' => 'Test', 'last_name' => 'User', 'phone' => '0',
            'email' => 'tester@example.test', 'password' => 'password', 'company_id' => $this->company->id,
        ]);
        foreach (['social-list', 'social-connect', 'social-sync', 'social-disconnect'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->user->givePermissionTo(['social-list', 'social-connect', 'social-sync', 'social-disconnect']);
    }

    protected function seedAccounts(): array
    {
        $page = SocialAccount::create(['company_id' => $this->company->id, 'platform' => 'facebook', 'external_id' => 'p1', 'name' => 'Acme Page', 'last_synced_at' => now()]);
        $conv = SocialConversation::create(['social_account_id' => $page->id, 'external_id' => 'c1', 'participant_name' => 'Rita', 'last_message_at' => now()->subHour()]);
        $conv->messages()->create(['external_id' => 'm1', 'from_page' => false, 'message' => 'Hi', 'sent_at' => now()->subHours(3)]);
        $conv->messages()->create(['external_id' => 'm2', 'from_page' => true, 'message' => 'Hello!', 'sent_at' => now()->subHours(3)->addMinutes(12)]);
        $conv->messages()->create(['external_id' => 'm3', 'from_page' => false, 'message' => 'Price?', 'sent_at' => now()->subHour()]);

        $google = SocialAccount::create([
            'company_id' => $this->company->id, 'platform' => 'google_ads', 'external_id' => '4445556666', 'name' => 'Client Shop',
            'meta' => ['currency' => 'USD', 'last_fetch_since' => now()->subDays(30)->toDateString()], 'last_synced_at' => now(),
        ]);
        SocialAd::create(['social_account_id' => $google->id, 'external_id' => '1', 'name' => 'Search - Brand', 'status' => 'ENABLED',
            'effective_status' => 'SERVING', 'objective' => 'PERFORMANCE_MAX', 'spend' => 120.5, 'impressions' => 5000, 'clicks' => 250, 'conversions' => 12.5, 'conversion_value' => 900]);
        SocialAdDailyStat::create(['social_account_id' => $google->id, 'date' => now()->subDay()->toDateString(), 'spend' => 20, 'impressions' => 900, 'clicks' => 40, 'conversions' => 2]);
        SocialAdBreakdown::create(['social_account_id' => $google->id, 'ad_external_id' => '1', 'breakdown' => 'age', 'segment' => '25-34', 'spend' => 60, 'impressions' => 2500, 'clicks' => 120, 'conversions' => 6]);

        $bsb = SocialAccount::create([
            'company_id' => $this->company->id, 'platform' => 'bsb', 'external_id' => SocialAccount::bsbFingerprint('k'), 'name' => 'Main BSB',
            'access_token' => json_encode(['api_key' => 'k', 'api_secret' => 's']), 'meta' => ['sms_balance' => 1250.5, 'wp_balance' => 30], 'last_synced_at' => now(),
        ]);
        foreach ([['1', 'DELIVERED', '96170123456', 'LB', 'sms'], ['2', 'FAILED', '971501234567', 'AE', 'sms'], ['3', 'PENDING', '96171222333', 'LB', 'wp'], ['4', 'READ', '96181800453', 'LB', 'wp']] as [$ack, $status, $to, $cc, $route]) {
            SocialBulkMessage::create(['social_account_id' => $bsb->id, 'route' => $route, 'ack' => $ack, 'status' => $status, 'recipient' => $to,
                'country' => $cc, 'first_seen_at' => now()->subHours(2), 'status_changed_at' => now()->subHour()]);
        }

        return compact('page', 'google', 'bsb');
    }

    public function test_every_tab_renders_with_google_ads_and_bsb(): void
    {
        $this->seedAccounts();

        $page = Livewire::actingAs($this->user)->test(SocialMediaView::class)
            ->assertSee('Client Shop')
            ->assertSee('SMS 1.3K');

        $page->call('setTab', 'messages')
            ->assertSee('Median first response')
            ->assertSee('12m')                // Rita's first reply
            ->assertSee('1 awaiting a reply') // her second message is unanswered
            ->call('setChatFilter', 'awaiting')
            ->assertSee('Rita');

        $page->call('setTab', 'ads')
            ->assertSet('adPlatform', 'google')
            ->assertSee('Search - Brand')
            ->assertSee('Performance Max')
            ->assertSee('Conversion value')
            ->assertSee('USD 9.64') // cost per conversion: 120.50 / 12.5
            ->call('setBreakdown', 'age')
            ->assertSee('25-34')
            ->call('setGoogleTrend', 'conversions')
            ->assertSee('Conversions per day');

        $page->call('setTab', 'sms')
            ->assertSee('All messages')
            ->assertSee('+96170123456')
            ->assertSee('Lebanon')
            ->assertSee('50%')   // 2 of 4 delivered: a read WhatsApp message counts
            ->assertSee('1 read on WhatsApp')
            ->call('setSmsStatus', 'delivered')
            ->assertSee('+96181800453')
            ->assertDontSee('+96171222333')
            ->call('setSmsStatus', 'failed')
            ->assertSee('+971501234567')
            ->assertDontSee('+96170123456');
    }

    public function test_bsb_whatsapp_chats_show_in_messages_and_can_be_set_up(): void
    {
        ['bsb' => $bsb] = $this->seedAccounts();
        $conv = SocialConversation::create(['social_account_id' => $bsb->id, 'external_id' => 'wa:96170555444',
            'participant_name' => 'Jane', 'snippet' => '🎤 Voice message', 'last_message_at' => now()->subMinutes(30)]);
        $conv->messages()->create(['external_id' => 'wamid.1', 'from_page' => false, 'message' => 'Do you have oat milk?', 'type' => 'text', 'sent_at' => now()->subHour()]);
        $conv->messages()->create(['external_id' => 'wamid.2', 'from_page' => true, 'status' => 'read', 'sent_at' => now()->subHour()->addMinutes(4)]);
        $voice = $conv->messages()->create(['external_id' => 'wamid.3', 'from_page' => false, 'type' => 'audio', 'message' => '🎤 *Voice Message*',
            'media' => ['voice' => true, 'download_url' => 'https://www.bestsmsbulk.com/x', 'expires_at' => now()->addDays(6)->toIso8601String()],
            'sent_at' => now()->subMinutes(30)]);

        $page = Livewire::actingAs($this->user)->test(SocialMediaView::class)
            ->call('setTab', 'messages')
            ->assertSee('Messenger, Instagram Direct and WhatsApp')
            ->assertSee('Main BSB') // its own row in the response times
            ->call('openChat', $conv->id)
            ->assertSee('WhatsApp · Main BSB · +96170555444')
            ->assertSee('Do you have oat milk?')
            ->assertSee('Message sent from BSB (text not shared)')
            ->assertSee(route('social.media', $voice))
            ->assertDontSee('*Voice Message*');

        // An order confirmation to someone who never wrote: listed, found by number, no response time.
        $oneWay = SocialConversation::create(['social_account_id' => $bsb->id, 'external_id' => 'wa:96171999999',
            'participant_name' => '+96171999999', 'snippet' => 'Sent from BSB · Read', 'last_message_at' => now()->subMinutes(5)]);
        $oneWay->messages()->create(['external_id' => 'wamid.order', 'from_page' => true, 'status' => 'read', 'sent_at' => now()->subMinutes(5)]);
        $inbox = Livewire::actingAs($this->user)->test(SocialMediaView::class)
            ->call('setTab', 'messages')
            ->assertSee('Sent from BSB · Read');
        $this->assertArrayNotHasKey($oneWay->id, $inbox->viewData('responseStats'));
        $this->assertArrayHasKey($conv->id, $inbox->viewData('responseStats'));
        $inbox->set('chatSearch', '71999')->assertSee('+96171999999')->assertDontSee('Do you have oat milk');

        // Setup dialog: URL, then the signing secret from BSB.
        $page->call('setTab', 'sms')
            ->assertSee('WhatsApp chats not set up')
            ->call('openWebhookSetup', $bsb->id)
            ->assertSee('/api/webhooks/bsb/' . $bsb->fresh()->webhook_key)
            ->assertSee('No signing secret yet')
            ->set('webhookSecret', 'short')->call('saveWebhookSecret')->assertHasErrors(['webhookSecret'])
            ->set('webhookSecret', ' a-long-signing-secret-from-bsb ')->call('saveWebhookSecret')->assertHasNoErrors()
            ->assertSee('Signature checked');

        $this->assertSame('a-long-signing-secret-from-bsb', $bsb->fresh()->webhook_secret);
    }

    public function test_whatsapp_chats_can_be_switched_off_and_on(): void
    {
        ['bsb' => $bsb] = $this->seedAccounts();
        $bsb->bsbWebhookUrl();
        $conv = SocialConversation::create(['social_account_id' => $bsb->id, 'external_id' => 'wa:96170555444',
            'participant_name' => 'Jane', 'snippet' => 'Do you have oat milk?', 'last_message_at' => now()->subMinutes(30)]);
        $conv->messages()->create(['external_id' => 'wamid.1', 'from_page' => false, 'message' => 'Do you have oat milk?', 'type' => 'text', 'sent_at' => now()->subMinutes(30)]);

        $page = Livewire::actingAs($this->user)->test(SocialMediaView::class)
            ->call('setTab', 'sms')
            ->assertSee('Chats: waiting for BSB')
            ->call('toggleWhatsAppChats', $bsb->id)
            ->assertSee('WhatsApp chats off');
        $this->assertFalse($bsb->fresh()->webhook_enabled);

        // Hidden from Messages and the response times, but kept.
        $page->call('setTab', 'messages')
            ->assertSee('Rita')
            ->assertDontSee('Jane')
            ->assertSee('Messenger and Instagram Direct, last');
        $this->assertArrayNotHasKey($conv->id, $page->viewData('responseStats'));
        $this->assertSame(1, SocialConversation::where('social_account_id', $bsb->id)->count());

        // Selecting the BSB account no longer stays on Messages.
        $page->call('setAccount', $bsb->id)->assertSet('tab', 'sms')
            ->call('toggleWhatsAppChats', $bsb->id)
            ->call('setAccount', '')->call('setTab', 'messages')
            ->assertSee('Jane');
        $this->assertTrue($bsb->fresh()->webhook_enabled);

        // Only people who can connect accounts may switch it.
        $viewer = User::create(['username' => 'viewer', 'first_name' => 'V', 'last_name' => 'U', 'phone' => '0',
            'email' => 'viewer@example.test', 'password' => 'password', 'company_id' => $this->company->id]);
        $viewer->givePermissionTo('social-list');
        Livewire::actingAs($viewer)->test(SocialMediaView::class)->call('toggleWhatsAppChats', $bsb->id)->assertForbidden();
        $this->assertTrue($bsb->fresh()->webhook_enabled);
    }

    public function test_selecting_an_account_opens_its_tab(): void
    {
        ['google' => $google, 'bsb' => $bsb] = $this->seedAccounts();

        Livewire::actingAs($this->user)->test(SocialMediaView::class)
            ->call('setAccount', $bsb->id)->assertSet('tab', 'sms')
            ->call('setAccount', $google->id)->assertSet('tab', 'ads')->assertSet('adPlatform', 'google')->assertSet('breakdown', 'age');
    }

    public function test_connect_bsb_checks_credentials_and_starts_a_fetch(): void
    {
        Bus::fake();
        Http::fake([
            '*/getBalanceJson.php' => Http::sequence()
                ->push(['status' => 300, 'message' => 'Invalid API key or secret'])
                ->push(['status' => 201, 'smsbalance' => '99', 'wpbalance' => '5']),
        ]);

        $page = Livewire::actingAs($this->user)->test(SocialMediaView::class)
            ->call('openBsbConnect')
            ->set('bsbName', 'Promo line')
            ->set('bsbKey', ' wrong ')
            ->set('bsbSecret', 'nope')
            ->call('connectBsb')
            ->assertHasErrors(['bsbKey']);
        $this->assertSame(0, SocialAccount::where('platform', 'bsb')->count());

        $page->set('bsbKey', 'key-1')->set('bsbSecret', 'secret-1')->call('connectBsb')
            ->assertHasNoErrors()
            ->assertSet('showBsbConnect', false)
            ->assertSet('tab', 'sms');

        $account = SocialAccount::where('platform', 'bsb')->firstOrFail();
        $this->assertSame('Promo line', $account->name);
        $this->assertSame(['api_key' => 'key-1', 'api_secret' => 'secret-1'], $account->bsbCredentials());
        $this->assertStringNotContainsString('key-1', $account->external_id);
        $this->assertEquals(99, $account->meta['sms_balance']);
        Bus::assertDispatchedAfterResponse(SyncSocialAccounts::class, fn ($job) => $job->accountIds === [$account->id]);
    }

    /** Instagram, Facebook, a Meta ad account, Google and BSB with the newer analytics. */
    protected function seedNewAnalytics(): array
    {
        ['page' => $page, 'google' => $google, 'bsb' => $bsb] = $this->seedAccounts();
        $ig = SocialAccount::create(['company_id' => $this->company->id, 'platform' => 'instagram', 'external_id' => 'ig1', 'username' => 'acme',
            'access_token' => 'tok', 'meta' => ['followers' => 500, 'media_count' => 80], 'last_synced_at' => now()]);

        SocialPost::create(['social_account_id' => $ig->id, 'external_id' => 'm1', 'media_type' => 'FEED', 'message' => 'Feed post here', 'posted_at' => now()->subDays(2), 'like_count' => 40]);
        SocialPost::create(['social_account_id' => $ig->id, 'external_id' => 'm2', 'media_type' => 'REELS', 'is_shared_to_feed' => false, 'message' => 'Trial reel here',
            'posted_at' => now()->subDays(3), 'insights' => ['reach' => 900, 'ig_reels_avg_watch_time' => 65000]]);
        SocialPost::create(['social_account_id' => $ig->id, 'external_id' => 's1', 'media_type' => 'STORY', 'message' => 'Story here',
            'posted_at' => now()->subHours(3), 'insights' => ['reach' => 50, 'replies' => 3, 'taps_forward' => 20]]);

        $day = now()->subDay()->toDateString();
        foreach (['profile_views' => 10, 'follows_and_unfollows.follower' => 4, 'follows_and_unfollows.non_follower' => 1, 'reach.follower' => 30,
            'reach.non_follower' => 70, 'profile_links_taps' => 3, 'profile_links_taps.call' => 2, 'profile_links_taps.direction' => 1] as $metric => $value) {
            SocialInsight::create(['social_account_id' => $ig->id, 'metric' => $metric, 'date' => $day, 'value' => $value]);
        }
        SocialInsight::create(['social_account_id' => $page->id, 'metric' => 'page_video_view_time', 'date' => $day, 'value' => 180000]);
        foreach ([9 => 40, 20 => 70, 3 => 5] as $hour => $n) {
            SocialDemographic::create(['social_account_id' => $ig->id, 'metric' => 'online_followers', 'dimension' => 'hour', 'segment' => (string) $hour, 'value' => $n]);
        }

        SocialMention::create(['social_account_id' => $ig->id, 'external_id' => 't1', 'kind' => 'tag', 'username' => 'happyfan', 'caption' => 'Love it', 'posted_at' => now()->subDay()]);
        $ig->competitors()->create(['username' => 'rival', 'name' => 'Rival Shop', 'followers' => 1200, 'media_count' => 300, 'fetched_at' => now(),
            'stats' => ['posts_30d' => 9, 'avg_likes' => 75, 'avg_comments' => 7, 'top' => [['caption' => 'Rival big sale', 'likes' => 100, 'comments' => 10, 'permalink' => 'https://instagram.test/p/r1', 'image' => null]]]]);
        $tag = $ig->hashtags()->create(['name' => 'summer', 'external_id' => 'h1', 'fetched_at' => now()]);
        $tag->posts()->create(['external_id' => 'hp1', 'is_top' => true, 'caption' => 'Summer top post', 'like_count' => 900, 'posted_at' => now()->subDays(2)]);

        SocialLead::create(['social_account_id' => $page->id, 'external_id' => 'l1', 'form_name' => 'Contact form', 'ad_name' => 'Lead ad',
            'fields' => ['full_name' => 'Rita K', 'phone_number' => '+9611'], 'submitted_at' => now()->subDay()]);

        $ads = SocialAccount::create(['company_id' => $this->company->id, 'platform' => 'ads', 'external_id' => 'act_1', 'name' => 'Acme ads', 'last_synced_at' => now(),
            'meta' => ['currency' => 'USD', 'amount_spent' => 1234.56, 'balance' => 5, 'spend_cap' => null, 'account_status' => 1, 'last_fetch_since' => now()->subDays(30)->toDateString()]]);
        SocialAd::create(['social_account_id' => $ads->id, 'external_id' => 'a1', 'name' => 'Lead ad', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE',
            'campaign_name' => 'Leads Q4', 'objective' => 'OUTCOME_LEADS', 'spend' => 100.5, 'impressions' => 10000, 'reach' => 4000, 'clicks' => 200,
            'budget' => 50, 'budget_period' => 'daily', 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP', 'started_at' => now()->subDays(10),
            'setup' => ['campaign_id' => 'c1', 'budget_level' => 'campaign', 'targeting' => ['People' => 'Women, 25–45', 'Places' => 'Lebanon']],
            'creative' => ['text' => 'Get 20% off', 'headline' => 'Sale', 'button' => 'SIGN_UP'],
            'stats' => ['leads' => 12, 'link_clicks' => 150, 'video_plays' => 800, 'thruplays' => 300, 'quality_ranking' => 'ABOVE_AVERAGE']]);
        SocialAdDailyStat::create(['social_account_id' => $ads->id, 'date' => $day, 'spend' => 50, 'impressions' => 5000, 'reach' => 2000, 'clicks' => 100, 'stats' => ['leads' => 6]]);

        SocialAd::where('social_account_id', $google->id)->update(['budget' => 25, 'budget_period' => 'daily', 'bid_strategy' => 'MAXIMIZE_CONVERSIONS',
            'stats' => json_encode(['impression_share' => 65.4, 'lost_to_budget' => 10, 'lost_to_rank' => 24.6, 'calls' => 3, 'calls_answered' => 1])]);
        SocialAdBreakdown::create(['social_account_id' => $google->id, 'ad_external_id' => '1', 'breakdown' => 'keyword', 'segment' => 'acme shoes|901',
            'spend' => 30, 'impressions' => 900, 'clicks' => 40, 'conversions' => 2, 'extra' => ['match_type' => 'PHRASE', 'quality_score' => 8]]);

        SocialBalance::create(['social_account_id' => $bsb->id, 'sms' => 1260, 'wp' => 31, 'checked_at' => now()->subHours(5)]);
        SocialBalance::create(['social_account_id' => $bsb->id, 'sms' => 1250.5, 'wp' => 30, 'checked_at' => now()->subHours(2)]);

        return compact('page', 'google', 'bsb', 'ig', 'ads');
    }

    public function test_new_analytics_show_on_every_tab(): void
    {
        ['ig' => $ig] = $this->seedNewAnalytics();
        $page = Livewire::actingAs($this->user)->test(SocialMediaView::class);

        // Overview: profile activity, contact taps, who was reached, stories.
        $page->assertSee('Profile activity')
            ->assertSee('Profile views')
            ->assertSee('Unfollows')
            ->assertSee('Net +3 followers')
            ->assertSee('Contact buttons tapped')
            ->assertSee('Directions')
            ->assertSee('Who Instagram reached')
            ->assertSee('70%')
            ->assertSee('Video watch time');

        // Posts: stories apart, trial reels on their own.
        $page->call('setTab', 'posts')
            ->assertSee('Feed post here')->assertSee('Trial reel here')->assertDontSee('Story here')
            ->call('setPostType', 'trial')->assertSee('Trial reel here')->assertDontSee('Feed post here')
            ->call('setPostType', 'stories')->assertSee('Story here')->assertDontSee('Trial reel here');

        $reel = SocialPost::where('external_id', 'm2')->first();
        $page->call('openPostDetail', $reel->id)
            ->assertSee('Average watch time')->assertSee('1 m 05 s')
            ->call('toggleTrial', $reel->id)
            ->assertSee('Mark as trial reel');
        $this->assertFalse($reel->fresh()->is_trial_reel);
        $this->assertFalse($reel->fresh()->trial_override);
        $page->call('toggleTrial', $reel->id);
        $this->assertNull($reel->fresh()->trial_override); // back to the automatic guess
        $page->call('closePost');

        $page->call('setTab', 'audience')->assertSee('When followers are online')->assertSee('09:00, 20:00');

        // Listening: mentions, competitors next to us, hashtags.
        $page->call('setTab', 'listening')
            ->assertSee('Tagged and mentioned')->assertSee('@happyfan')
            ->assertSee('Rival Shop')->assertSee('1,200')->assertSee('Rival big sale')
            ->assertSee('#summer')
            ->call('toggleHashtag', $ig->hashtags()->first()->id)->assertSee('Summer top post');

        // Meta ads: account, results, campaigns, leads, ad details.
        $page->call('setTab', 'ads')->call('setAdPlatform', 'meta')
            ->assertSee('Amount spent')->assertSee('1,234.56')
            ->assertSee('ThruPlays')
            ->assertSee('Leads Q4')->assertSee('Highest volume')
            ->assertSee('USD 8.38 each') // 100.50 / 12 leads
            ->assertSee('Lead form entries')->assertSee('Rita K')
            ->call('setMetaTrend', 'stats.leads')->assertSee('Leads per day')
            ->call('openAdDetail', SocialAd::where('external_id', 'a1')->value('id'))
            ->assertSee('Women, 25–45')->assertSee('Get 20% off')->assertSee('Quality: Above average')
            ->call('closeAd');

        // Google: budget, bidding, competition, calls, keywords with Quality Score.
        $page->call('setAdPlatform', 'google')
            ->assertSee('25.00 / day')->assertSee('Maximize conversions')
            ->assertSee('Search competition')->assertSee('65%')
            ->assertSee('Calls from ads')
            ->call('setBreakdown', 'keyword')
            ->assertSee('acme shoes')->assertSee('Phrase')->assertSee('8/10');

        // BSB: credit used.
        $page->call('setTab', 'sms')->assertSee('Credit used per day')->assertSee('9.50');
    }

    public function test_competitors_and_hashtags_can_be_added_and_removed(): void
    {
        $this->company->update(['meta_app_id' => '123', 'meta_app_secret' => 'app-secret']);
        ['ig' => $ig] = $this->seedNewAnalytics();
        Http::fake(fn ($r) => str_contains(urldecode($r->url()), 'business_discovery.username(newrival)')
            ? Http::response(['business_discovery' => ['username' => 'newrival', 'followers_count' => 77, 'media_count' => 5, 'media' => ['data' => []]]])
            : Http::response(['error' => ['message' => 'Instagram Public Content Access is required', 'code' => 10]], 400));

        $page = Livewire::actingAs($this->user)->test(SocialMediaView::class)->call('setTab', 'listening')
            ->set('competitorName', 'not a name!')->call('addCompetitor')->assertHasErrors(['competitorName'])
            ->set('competitorName', 'https://www.instagram.com/NewRival/')->call('addCompetitor')->assertHasNoErrors()
            ->assertSee('77');
        $this->assertSame(77, $ig->competitors()->where('username', 'newrival')->value('followers'));

        // A hashtag Meta refuses keeps the reason.
        $page->set('hashtagName', '#Summer Sale')->call('addHashtag')->assertHasNoErrors();
        $tag = $ig->hashtags()->where('name', 'summersale')->first();
        $this->assertStringContainsString('Public Content Access', $tag->error);

        // Instagram's limit of 30 hashtags.
        foreach (range(1, SocialHashtag::WEEKLY_LIMIT - 2) as $i) {
            $ig->hashtags()->create(['name' => "tag$i"]);
        }
        $page->set('hashtagName', 'onemore')->call('addHashtag')->assertHasErrors(['hashtagName']);

        $page->call('removeHashtag', $tag->id)->call('removeCompetitor', $ig->competitors()->where('username', 'newrival')->value('id'));
        $this->assertFalse($ig->competitors()->where('username', 'newrival')->exists());
        $this->assertFalse($ig->hashtags()->where('name', 'summersale')->exists());
    }

    public function test_inbox_can_show_one_account_and_accounts_are_grouped_by_platform(): void
    {
        ['page' => $page] = $this->seedAccounts();
        $ig = SocialAccount::create(['company_id' => $this->company->id, 'platform' => 'instagram', 'external_id' => 'ig1', 'username' => 'acme', 'last_synced_at' => now()]);
        $conv = SocialConversation::create(['social_account_id' => $ig->id, 'external_id' => 'c9', 'participant_name' => 'Nadine', 'last_message_at' => now()->subMinutes(20)]);
        $conv->messages()->create(['external_id' => 'x1', 'from_page' => false, 'message' => 'Is it in stock?', 'sent_at' => now()->subMinutes(20)]);

        $view = Livewire::actingAs($this->user)->test(SocialMediaView::class)
            // Accounts listed per platform, no scrolling strip.
            ->assertSee('Hide accounts')
            ->assertSee('Facebook · 1')
            ->assertSee('Instagram · 1')
            ->assertSee('Google Ads · 1')
            ->call('setTab', 'messages')
            ->assertSee('Rita')->assertSee('Nadine')
            ->assertSee('Awaiting reply · 2');

        $view->call('setChatAccount', $ig->id)
            ->assertSet('chatAccount', (string) $ig->id)
            ->assertSee('Nadine')->assertDontSee('Rita')
            ->assertSee('Awaiting reply · 1')
            ->call('setChatAccount', $page->id)
            ->assertSee('Rita')->assertDontSee('Nadine')
            ->call('setChatAccount', '')
            ->assertSee('Rita')->assertSee('Nadine');

        // Clicking the selected account's chip shows every account again.
        $view->call('setAccount', $ig->id)->assertSet('account', $ig->id)
            ->call('setAccount', '')->assertSet('account', '');
    }
}
