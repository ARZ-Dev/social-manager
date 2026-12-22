<?php

namespace App\Console\Commands;

use App\Jobs\SyncSocialAccounts;
use App\Models\Company;
use App\Models\Social\SocialAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The automatic daily fetch of Facebook, Instagram, Meta Ads and Google Ads
 * accounts. Scheduled every hour (routes/console.php); an account already
 * fetched today, by hand or by this command, is skipped. So a server that was
 * off in the night catches up, and a failed account is tried again.
 * It shows on the Social Media page like a fetch started there, Stop included.
 */
class FetchAccounts extends Command
{
    protected $signature = 'social:fetch {--company= : Only this companies.id} {--force : Also accounts already fetched today}';

    protected $description = 'Fetch the Facebook, Instagram, Meta Ads and Google Ads accounts not fetched yet today';

    public function handle(): int
    {
        $companies = Company::where('is_active', true)
            ->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')->get();

        foreach ($companies as $company) {
            if (SyncSocialAccounts::running($company->id)->exists()) {
                $this->line("{$company->name}: skipped, a fetch is running");
                continue;
            }

            $accounts = self::due($company, (bool) $this->option('force'));
            if ($accounts->isNotEmpty()) {
                $this->fetch($company, $accounts);
            }
        }

        return self::SUCCESS;
    }

    /** The company's accounts still to fetch today (with $all: every one that can be fetched). */
    public static function due(Company $company, bool $all = false): Collection
    {
        return SocialAccount::where('company_id', $company->id)
            ->whereIn('platform', array_merge(SocialAccount::SOCIAL, SocialAccount::AD_PLATFORMS))
            ->orderedByPlatform()->orderBy('id')->get()
            ->filter(fn ($a) => $a->access_token
                && ($a->platform === SocialAccount::GOOGLE_ADS ? $company->hasGoogleAdsApp() : $company->hasMetaApp())
                && ($all || ((!$a->last_synced_at || $a->last_synced_at->lt(today())) && self::tries($a) < config('fetch.tries'))))
            ->values();
    }

    protected function fetch(Company $company, Collection $accounts): void
    {
        $runId = SyncSocialAccounts::queue($accounts->pluck('id')->all());

        foreach ($accounts as $account) {
            // One job per account: they don't all read the same period.
            (new SyncSocialAccounts([$account->id], $runId, $this->since($account)->toDateString()))->handle();

            $fresh = $account->fresh();
            if (!$fresh) {
                continue; // disconnected meanwhile
            }
            Cache::put(self::triesKey($account), $fresh->sync_state === 'stopped'
                ? config('fetch.tries') // someone pressed Stop: leave it for today
                : self::tries($account) + 1, now()->addDay());
            $this->line("{$company->name} · {$account->display_name}: {$fresh->sync_state}"
                . ($fresh->last_sync_error ? ' (' . str_replace("\n", ' | ', $fresh->last_sync_error) . ')' : ''));
        }
    }

    /** Where to start: far enough back to leave no gap since the last fetch. */
    protected function since(SocialAccount $account): Carbon
    {
        $last = $account->last_synced_at;
        if (!$last) {
            return today()->subDays(config('meta.history_days'));
        }

        $days = config('fetch.days');
        if (in_array($account->platform, SocialAccount::AD_PLATFORMS, true)) {
            $from = $account->meta['last_fetch_since'] ?? null;
            $days = $from ? (int) Carbon::parse($from)->diffInDays($last->copy()->startOfDay()) : config('meta.history_days');
        }

        return today()->subDays($days)
            ->min($last->copy()->startOfDay()->subDays(3)) // the last days' figures were still being counted
            ->max(today()->subDays(SocialAccount::FETCH_MAX_DAYS));
    }

    protected static function tries(SocialAccount $account): int
    {
        return (int) Cache::get(self::triesKey($account), 0);
    }

    protected static function triesKey(SocialAccount $account): string
    {
        return "social-fetch:{$account->id}:" . today()->toDateString();
    }
}
