<?php

namespace Tests\Feature;

use App\Jobs\SyncSocialAccounts;
use App\Livewire\Assistant\WeeklyReports;
use App\Models\Assistant\AssistantReport;
use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\Social\SocialConversation;
use App\Models\User;
use App\Services\Assistant\WeeklyReport;
use App\Services\GoogleAds\GoogleAdsSyncService;
use App\Services\Meta\MetaSyncService;
use App\Services\Meta\SyncStopped;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\FakesClaude;
use Tests\Concerns\SeedsAnalytics;
use Tests\TestCase;

/** The automatic daily fetch and the weekly AI report. */
class WeeklyReportTest extends TestCase
{
    use FakesClaude, RefreshDatabase, SeedsAnalytics;

    protected Company $acme;

    protected Company $rival;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['assistant.api_key' => 'test-key', 'fetch.auto' => true]);
        foreach (['ai-use', 'social-list'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        // Figures as of Tuesday the 15th; "now" is the Monday after: last week is the 14th to the 20th.
        $this->travelTo('2026-12-15 12:00:00');
        $this->acme = Company::create(['name' => 'Acme', 'is_active' => true, 'meta_app_id' => '1', 'meta_app_secret' => 's',
            'google_ads_developer_token' => 't', 'google_ads_client_id' => 'c', 'google_ads_client_secret' => 's']);
        $this->rival = Company::create(['name' => 'Rival', 'is_active' => true]);
        $this->user = $this->makeUser('acme', $this->acme->id)->givePermissionTo(['ai-use', 'social-list']);
        $this->seedCompany($this->acme, 1);
        $this->seedCompany($this->rival, 1000);
        SocialAccount::query()->each(fn ($a) => $a->update(['access_token' => 'token']));
        $this->travelTo('2026-12-21 07:00:00');
    }

    protected function fetchedNow(): void
    {
        SocialAccount::query()->update(['last_synced_at' => now()]);
    }

    /** Replace the fetch services; $on(account) runs in place of the fetch. Returns the fetches made. */
    protected function fakeFetch(?\Closure $on = null): \ArrayObject
    {
        $calls = new \ArrayObject;
        foreach ([MetaSyncService::class, GoogleAdsSyncService::class] as $class) {
            $this->mock($class)->shouldReceive('syncAccount')->andReturnUsing(function ($account, $since) use ($calls, $on) {
                $calls[] = [$account->company_id, $account->platform, $since->toDateString()];
                $on && $on($account);
                $account->update(['last_synced_at' => now()]);

                return ['counts' => ['posts' => 1], 'warnings' => []];
            });
        }

        return $calls;
    }

    public function test_the_daily_fetch_reads_every_account_once_a_day(): void
    {
        $calls = $this->fakeFetch();
        SocialAccount::create(['company_id' => $this->acme->id, 'platform' => 'bsb', 'external_id' => 'b', 'access_token' => 'x', 'meta' => []]);

        $this->artisan('social:fetch')->assertSuccessful();

        // 14 days for the Page; ads keep the 9 days of their last fetch, so the Ads tab still covers the same length.
        // Rival has no Meta or Google app, and BSB has its own check.
        $this->assertSame([
            [$this->acme->id, 'facebook', '2026-12-07'],
            [$this->acme->id, 'ads', '2026-12-12'],
            [$this->acme->id, 'google_ads', '2026-12-12'],
        ], $calls->getArrayCopy());
        $this->assertSame(['done'], SocialAccount::where('company_id', $this->acme->id)->where('platform', '!=', 'bsb')->distinct()->pluck('sync_state')->all());
        $this->assertFalse(SyncSocialAccounts::running($this->acme->id)->exists());

        $this->artisan('social:fetch');
        $this->assertCount(3, $calls); // already fetched today
        $this->travelTo('2026-12-22 03:00:00');
        $this->artisan('social:fetch');
        $this->assertCount(6, $calls);
    }

    public function test_the_daily_fetch_leaves_no_gap_after_a_long_break(): void
    {
        $calls = $this->fakeFetch();
        $this->travelTo('2027-01-31 03:00:00');
        SocialAccount::where('platform', 'google_ads')->update(['last_synced_at' => null]);

        $this->artisan('social:fetch');

        $this->assertSame(['2026-12-12', '2026-12-12', '2026-11-02'], array_column($calls->getArrayCopy(), 2));
    }

    public function test_a_failing_fetch_is_tried_three_times_and_a_stopped_one_is_left_alone(): void
    {
        $calls = $this->fakeFetch(function ($account) {
            match ($account->platform) {
                'ads' => throw new \RuntimeException('down'),
                'google_ads' => throw new SyncStopped('stopped'),
                default => null,
            };
        });

        for ($i = 0; $i < 5; $i++) {
            $this->artisan('social:fetch')->assertSuccessful();
        }

        $this->assertSame(['facebook' => 1, 'ads' => 3, 'google_ads' => 1], array_count_values(array_column($calls->getArrayCopy(), 1)));
    }

    public function test_the_daily_fetch_stays_out_of_a_running_one(): void
    {
        $calls = $this->fakeFetch();
        SyncSocialAccounts::queue([SocialAccount::where('company_id', $this->acme->id)->value('id')]);

        $this->artisan('social:fetch');

        $this->assertCount(0, $calls);
    }

    public function test_monday_reports_are_written_once_per_company(): void
    {
        $this->fetchedNow();
        Company::create(['name' => 'Empty', 'is_active' => true]);
        $this->fakeClaude($this->text('Acme went **well**.'), $this->text('Rival too.'));

        $this->artisan('assistant:reports')->assertSuccessful();
        $this->artisan('assistant:reports')->assertSuccessful(); // nothing left to do

        $this->assertCount(2, $this->sent);
        $report = AssistantReport::where('company_id', $this->acme->id)->sole();
        $this->assertSame(['done', 'Acme went **well**.', '2026-12-14', '14 – 20 Dec 2026'],
            [$report->status, $report->answer, $report->week_start->toDateString(), $report->weekLabel()]);
        $this->assertSame([100, 20], [$report->input_tokens, $report->output_tokens]);

        // Reach on the 14th; the 9th, 8th and 2nd are before it. Posts of the 14th; the 13th and 5th are before it.
        $this->assertEquals(['reach' => 100, 'engagement' => 10, 'posts' => 1, 'stories' => 1], $report->figures['social']['week']);
        $this->assertEquals(['reach' => 110, 'engagement' => 30, 'posts' => 1, 'stories' => 0], $report->figures['social']['before']);
        $this->assertEquals([25, 0], [$report->figures['ads']['week'][0]['spend'], $report->figures['ads']['before'][0]['spend']]);
        $this->assertEquals(['week' => true, 'before' => true], $report->figures['complete']); // ads were fetched from the 6th on
    }

    public function test_only_the_companys_own_figures_and_no_personal_data_are_sent(): void
    {
        $this->fetchedNow();
        $page = SocialAccount::where('company_id', $this->acme->id)->where('platform', 'facebook')->first();
        $chat = SocialConversation::create(['social_account_id' => $page->id, 'external_id' => 'c', 'participant_name' => 'SECRET', 'snippet' => 'SECRET', 'last_message_at' => now()]);
        foreach ([['m1', false, '2026-12-16 10:00'], ['m2', true, '2026-12-16 10:20'], ['m3', false, '2026-12-21 06:00']] as [$id, $fromPage, $at]) {
            $chat->messages()->create(['external_id' => $id, 'from_page' => $fromPage, 'message' => 'SECRET', 'sent_at' => $at]);
        }
        $page->update(['last_sync_error' => 'SECRET detail']);
        $this->fakeClaude($this->text('Fine.'));

        $this->artisan('assistant:reports', ['--company' => $this->acme->id]);

        $body = $this->body(0);
        $this->assertArrayNotHasKey('tools', $body);
        $this->assertArrayNotHasKey('tool_choice', $body);
        $json = json_encode($body);
        $this->assertStringNotContainsString('SECRET', $json);
        $this->assertStringNotContainsString('Rival', $json);
        $data = json_decode(substr($body['messages'][0]['content'], strpos($body['messages'][0]['content'], '{')), true);
        $this->assertSame(['new post'], array_column($data['posts_of_the_week']['posts'], 'caption'));
        $this->assertTrue($data['accounts'][0]['last_fetch_had_problems']);
        // Monday's message isn't part of the week.
        $this->assertEquals([1, 20, 0], [$data['response_times']['week']['conversations'], $data['response_times']['week']['median_first_response'], $data['response_times']['week']['still_waiting']]);
    }

    public function test_reports_wait_for_the_days_fetch(): void
    {
        $this->fakeClaude($this->text('Rival.'), $this->text('Acme.'));

        $this->artisan('assistant:reports'); // Acme's accounts are still to be fetched; Rival's can't be
        $this->assertSame([$this->rival->id], AssistantReport::pluck('company_id')->all());

        $this->fetchedNow();
        $this->artisan('assistant:reports');
        $this->assertSame(2, AssistantReport::where('status', 'done')->count());
    }

    public function test_failed_reports_are_tried_three_times(): void
    {
        $this->fetchedNow();
        $error = new Response(500, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"api_error","message":"x"}}');
        $this->fakeClaude($error, $error, $error, $error);

        for ($i = 0; $i < 5; $i++) {
            $this->artisan('assistant:reports', ['--company' => $this->acme->id]);
        }

        $this->assertCount(3, $this->sent);
        $this->assertSame('failed', AssistantReport::sole()->status);
    }

    public function test_no_reports_without_a_key_or_data(): void
    {
        $this->fakeClaude();
        config(['assistant.api_key' => null]);
        $this->artisan('assistant:reports')->assertSuccessful();

        config(['assistant.api_key' => 'test-key']);
        $this->travelTo('2027-03-01 07:00:00');
        $this->fetchedNow();
        $this->artisan('assistant:reports')->assertSuccessful();

        $this->assertSame(0, AssistantReport::count());
    }

    public function test_generate_now_on_the_page(): void
    {
        $page = Livewire::actingAs($this->user)->test(WeeklyReports::class)
            ->assertSee("3 accounts haven't been fetched since this week ended.")
            ->call('generate')->assertSee('Writing the report');
        $report = AssistantReport::sole();
        $page->call('generate'); // still one
        $this->assertSame(1, AssistantReport::count());

        $this->fakeClaude($this->text("Good week.\n\n## What worked\n\n- **Reels** <img src=x>"), $this->text('Second version.'));
        $this->actingAs($this->user)->post(route('reports.write', $report))->assertNoContent();
        $this->post(route('reports.write', $report))->assertNoContent();
        $this->assertCount(1, $this->sent);

        $page->call('$refresh')
            ->assertSeeHtml('<strong>Reels</strong>')->assertDontSeeHtml('<img src=x>')
            ->assertSee('14 – 20 Dec 2026')->assertSee('25.00 USD')
            ->assertSee("The stored data doesn't cover the whole week.", false)
            ->assertDontSee('vs week before');

        // Again: the old text stays until the new one is there.
        $page->call('generate', $report->id)->assertSee('Writing the report')->assertSee('Good week.');
        $this->post(route('reports.write', $report));
        $page->call('$refresh')->assertSee('Second version.')->assertDontSee('Good week.');
    }

    public function test_a_failed_rewrite_keeps_the_old_text(): void
    {
        $report = AssistantReport::queue($this->acme, AssistantReport::lastWeek());
        $report->update(['answer' => 'Old text.']);
        $this->fakeClaude(new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"x"}}'));
        $report->claim();
        app(WeeklyReport::class)->write($report);

        Livewire::actingAs($this->user)->test(WeeklyReports::class)
            ->assertSee('refused the API key')->assertSee('Old text.');
    }

    public function test_access(): void
    {
        $rivals = AssistantReport::queue($this->rival, AssistantReport::lastWeek());
        $rivals->update(['answer' => 'Rival text']);
        $this->fakeClaude();

        $this->actingAs($this->user)->post(route('reports.write', $rivals))->assertNotFound();
        Livewire::actingAs($this->user)->test(WeeklyReports::class)->set('report', $rivals->id)->assertDontSee('Rival text');
        Livewire::actingAs($this->user)->test(WeeklyReports::class)->set('company', $this->rival->id)->assertForbidden();
        try {
            Livewire::actingAs($this->user)->test(WeeklyReports::class)->call('generate', $rivals->id);
            $this->fail('Generated another company\'s report');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }
        $this->assertSame('queued', $rivals->fresh()->status);

        $limited = $this->makeUser('limited', $this->rival->id)->givePermissionTo('social-list');
        Livewire::actingAs($limited)->test(WeeklyReports::class)->assertForbidden();
        $this->actingAs($limited)->post(route('reports.write', $rivals))->assertForbidden();
    }
}
