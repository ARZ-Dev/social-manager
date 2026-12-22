<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\Social\SocialAd;
use App\Models\User;
use App\Services\Analytics\AccountScope;
use App\Services\Analytics\AdAnalytics;
use App\Services\Analytics\OverviewAnalytics;
use App\Services\Analytics\PostAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Concerns\SeedsAnalytics;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase, SeedsAnalytics;

    protected Company $acme;

    protected Company $rival;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 12:00:00');
        $this->acme = Company::create(['name' => 'Acme']);
        $this->rival = Company::create(['name' => 'Rival']);
        $this->user = $this->makeUser('acme', $this->acme->id);

        $this->seedCompany($this->acme, 1);
        $this->seedCompany($this->rival, 1000); // the same data, 1000 times larger
    }

    public function test_overview_figures_and_change_vs_previous_period(): void
    {
        $data = app(OverviewAnalytics::class)->summary(AccountScope::for($this->user, $this->acme->id), 7);

        $this->assertTrue($data['comparable']);
        $this->assertSame(500, $data['kpis']['followers']['value']);
        // Last 7 days: 100 + 50. The 7 before: 60 + 40.
        $this->assertSame(150, $data['kpis']['reach']['value']);
        $this->assertSame(50.0, $data['kpis']['reach']['change']);
        // 10 + 30 against 20; the story isn't counted as a post.
        $this->assertSame(40, $data['kpis']['engagement']['value']);
        $this->assertSame(100.0, $data['kpis']['engagement']['change']);
        $this->assertSame(2, $data['kpis']['posts']['value']);
        $this->assertSame(['reel', 'new'], $data['topPosts']->pluck('external_id')->all());
        $this->assertSame(1, $data['storyStats']['count']);
    }

    public function test_overview_has_no_change_when_the_data_does_not_reach_back(): void
    {
        $data = app(OverviewAnalytics::class)->summary(AccountScope::for($this->user, $this->acme->id), 90);

        $this->assertFalse($data['comparable']);
        $this->assertNull($data['kpis']['reach']['change']);
    }

    public function test_posts_are_sorted_searched_and_counted(): void
    {
        $posts = app(PostAnalytics::class);
        $accounts = AccountScope::for($this->user, $this->acme->id)->social();

        $this->assertSame(['reel', 'old', 'new'], $posts->sorted($accounts, 'engagement')->pluck('external_id')->all());
        $this->assertSame(['old'], $posts->sorted($accounts, search: 'old')->pluck('external_id')->all());
        $this->assertSame(['' => 3, 'reels' => 1, 'trial' => 0, 'stories' => 1], $posts->countsByType($accounts)->all());
        $this->assertSame(['facebook' => 3], $posts->countsByPlatform($accounts)->all());
    }

    public function test_ad_figures(): void
    {
        $ads = app(AdAnalytics::class);
        $scope = AccountScope::for($this->user, $this->acme->id);

        $meta = $ads->meta($scope, breakdown: 'hour');
        $this->assertEquals(100, $meta['adTotals']->spend);
        $this->assertEquals(15, $meta['adTotals']->clicks);
        $this->assertEquals(6, $meta['adResults']['leads']);
        $this->assertSame(10.0, $meta['adCosts']['leads']); // 60 / 6: only the ad that got leads
        $this->assertEquals(100, $meta['adCampaigns']->sole()['spend']);
        $this->assertEquals(100, $meta['breakdownRows']->sole()->spend);
        $this->assertSame(25.0, $meta['mTrend']['series'][0]['summary']);
        $this->assertSame(now()->subDays(9)->toDateString(), $meta['adsSince']);

        $google = $ads->google($scope, breakdown: 'hour');
        $this->assertEquals(100, $google['gTotals']->spend);
        $this->assertEquals(4, $google['gTotals']->conversions);
        $this->assertSame(['1', '2'], $ads->googleCampaigns($scope)->pluck('external_id')->all());
    }

    public function test_a_user_gets_nothing_from_another_company(): void
    {
        $rivalAccount = SocialAccount::where('company_id', $this->rival->id)->where('platform', 'facebook')->value('id');
        $scopes = [
            'their company' => AccountScope::for($this->user, $this->rival->id),
            'their account, own company' => AccountScope::for($this->user, $this->acme->id, $rivalAccount),
            'no company' => AccountScope::for($this->user, null),
            'user without a company' => AccountScope::for($this->makeUser('nobody', null), $this->acme->id),
        ];

        foreach ($scopes as $case => $scope) {
            $this->assertCount(0, $scope->selected, $case);
            $overview = app(OverviewAnalytics::class)->summary($scope, 7);
            $this->assertSame(0, $overview['kpis']['followers']['value'], $case);
            $this->assertNull($overview['kpis']['reach']['value'], $case);
            $this->assertCount(0, $overview['topPosts'], $case);
            $this->assertSame(0, app(PostAnalytics::class)->query($scope->social())->count(), $case);
            $this->assertEquals(0, app(AdAnalytics::class)->meta($scope)['adTotals']->total, $case);
            $this->assertEquals(0, app(AdAnalytics::class)->google($scope)['gTotals']->total, $case);
        }
    }

    public function test_another_companys_ad_cannot_be_picked_for_a_breakdown(): void
    {
        $rivalAds = SocialAccount::where('company_id', $this->rival->id)->where('platform', 'ads')->value('id');
        $rivalAd = SocialAd::where('social_account_id', $rivalAds)->value('id');

        $data = app(AdAnalytics::class)->meta(AccountScope::for($this->user, $this->acme->id), 'spend', 'hour', $rivalAd);

        $this->assertNull($data['breakdownAdModel']);
        $this->assertEquals(100, $data['breakdownRows']->sum('spend')); // only our own ads
    }

    public function test_a_super_admin_sees_one_company_at_a_time(): void
    {
        $admin = $this->makeUser('admin', null);
        $admin->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));

        foreach ([[$this->acme, 500], [$this->rival, 500000]] as [$company, $followers]) {
            $data = app(OverviewAnalytics::class)->summary(AccountScope::for($admin, $company->id), 7);
            $this->assertSame($followers, $data['kpis']['followers']['value']);
        }
    }
}
