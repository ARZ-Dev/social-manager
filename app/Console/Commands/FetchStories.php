<?php

namespace App\Console\Commands;

use App\Livewire\Social\SocialMediaView;
use App\Models\Social\SocialAccount;
use App\Services\Meta\MetaSyncService;
use Illuminate\Console\Command;

/**
 * Reads the live stories of every Facebook Page and Instagram account, with
 * their views, replies and taps. A story and its numbers disappear 24 hours
 * after it's posted, so this runs every hour (routes/console.php); the last
 * check before a story ends keeps its near-final numbers.
 */
class FetchStories extends Command
{
    protected $signature = 'social:stories {--account= : Only this social_accounts.id}';

    protected $description = 'Read the live stories of Facebook Pages and Instagram accounts';

    public function handle(): int
    {
        $accounts = SocialAccount::with('company', 'parent')
            ->whereIn('platform', SocialAccount::SOCIAL)
            ->when($this->option('account'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($accounts as $account) {
            if (!$account->company?->hasMetaApp() || !$account->access_token) {
                continue;
            }
            // Leave accounts a manual fetch is working on alone: it reads stories too.
            if ($account->sync_queued_at && $account->sync_queued_at->gt(now()->subMinutes(SocialMediaView::SYNC_STALE_MINUTES))) {
                $this->line("{$account->display_name}: skipped, a fetch is running");
                continue;
            }

            try {
                $result = app(MetaSyncService::class)->syncStoriesOnly($account);
                $this->line(sprintf('%s: %d %s%s', $account->display_name, $result['counts']['stories'] ?? 0,
                    str('story')->plural($result['counts']['stories'] ?? 0),
                    $result['warnings'] ? ' (warnings: ' . implode(' | ', $result['warnings']) . ')' : ''));
            } catch (\Throwable $e) {
                report($e);
                $this->error("{$account->display_name}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
