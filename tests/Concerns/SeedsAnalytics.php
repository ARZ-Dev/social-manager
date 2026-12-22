<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\Social\SocialAd;
use App\Models\Social\SocialAdBreakdown;
use App\Models\Social\SocialAdDailyStat;
use App\Models\Social\SocialInsight;
use App\Models\Social\SocialPost;
use App\Models\User;

/** A small company with a Page, a Meta and a Google ad account; every figure times $x. */
trait SeedsAnalytics
{
    protected function makeUser(string $name, ?int $companyId): User
    {
        return User::create([
            'username' => $name, 'first_name' => $name, 'last_name' => 'User', 'phone' => '0',
            'email' => $name . '@example.test', 'password' => 'password', 'company_id' => $companyId,
        ]);
    }

    protected function seedCompany(Company $company, int $x): void
    {
        $account = fn (string $platform, array $meta) => SocialAccount::create([
            'company_id' => $company->id, 'platform' => $platform, 'external_id' => $platform . $company->id,
            'name' => $company->name . ' ' . $platform, 'last_synced_at' => now(), 'meta' => $meta,
        ]);

        $page = $account('facebook', ['followers' => 500 * $x, 'fetched_from' => now()->subDays(60)->toDateString()]);
        $reach = collect(config('meta.daily_metrics'))->filter(fn ($m) => ($m['kpi'] ?? null) === 'reach')->keys()->first();
        foreach ([[1, 100], [6, 50], [7, 60], [13, 40]] as [$daysAgo, $value]) {
            SocialInsight::create(['social_account_id' => $page->id, 'metric' => $reach, 'date' => now()->subDays($daysAgo)->toDateString(), 'value' => $value * $x]);
        }
        foreach ([['new', 1, null, 10], ['reel', 2, 'REELS', 30], ['story', 1, 'STORY', 999], ['old', 10, null, 20]] as [$id, $daysAgo, $type, $likes]) {
            SocialPost::create(['social_account_id' => $page->id, 'external_id' => $id, 'message' => "$id post", 'media_type' => $type,
                'posted_at' => now()->subDays($daysAgo), 'like_count' => $likes * $x, 'comment_count' => 0, 'share_count' => 0]);
        }

        foreach (['ads', 'google_ads'] as $platform) {
            $ads = $account($platform, ['currency' => 'USD', 'last_fetch_since' => now()->subDays(9)->toDateString()]);
            foreach ([['1', 60, 10, ['leads' => 6]], ['2', 40, 5, []]] as [$id, $spend, $clicks, $stats]) {
                SocialAd::create(['social_account_id' => $ads->id, 'external_id' => $id, 'name' => "Ad $id", 'campaign_name' => 'Winter',
                    'spend' => $spend * $x, 'clicks' => $clicks * $x, 'conversions' => 2 * $x, 'impressions' => 100, 'reach' => 50, 'stats' => $stats]);
                SocialAdBreakdown::create(['social_account_id' => $ads->id, 'ad_external_id' => $id, 'breakdown' => 'hour', 'segment' => '10', 'spend' => $spend * $x]);
            }
            SocialAdDailyStat::create(['social_account_id' => $ads->id, 'date' => now()->subDay()->toDateString(), 'spend' => 25 * $x, 'impressions' => 1, 'clicks' => 1]);
        }
    }
}
