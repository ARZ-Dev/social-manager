<?php

namespace App\Services\Assistant;

use App\Models\Company;
use App\Models\Social\SocialPost;
use App\Services\Analytics\AccountScope;
use App\Services\Analytics\AdAnalytics;
use App\Services\Analytics\MessageAnalytics;
use App\Services\Analytics\OverviewAnalytics;
use Illuminate\Support\Carbon;

/**
 * One company's figures for a week (Monday to Sunday) and the week before.
 * Like Lookups: figures, captions and account names, never customers' messages,
 * comments or leads.
 */
class WeeklyFigures
{
    protected AccountScope $scope;

    protected Carbon $to;

    protected Carbon $prevFrom;

    protected Carbon $prevTo;

    public function __construct(Company $company, protected Carbon $from)
    {
        $this->scope = AccountScope::forCompany($company);
        $this->to = $from->copy()->addDays(6)->endOfDay();
        $this->prevFrom = $from->copy()->subWeek();
        $this->prevTo = $from->copy()->subDay()->endOfDay();
    }

    /** Whether there is anything to report: a fetched account with a figure in either week. */
    public function any(): bool
    {
        $t = $this->totals();
        foreach (['week', 'before'] as $w) {
            if (array_filter($t['social'][$w] ?? []) || collect($t['ads'][$w])->contains(fn ($ad) => $ad['spend'] > 0 || $ad['impressions'] > 0)) {
                return true;
            }
        }

        return $this->responses($this->to)['conversations'] > 0;
    }

    /** Totals of both weeks, for the tiles above the report. */
    public function totals(): array
    {
        $both = fn (\Closure $of) => ['week' => $of($this->from, $this->to), 'before' => $of($this->prevFrom, $this->prevTo)];

        return [
            'complete' => ['week' => $this->covers($this->from, $this->to), 'before' => $this->covers($this->prevFrom, $this->prevTo)],
            'social' => $this->scope->social()->isEmpty() ? null : $both(fn ($a, $b) => app(OverviewAnalytics::class)->period($this->scope, $a, $b)),
            'ads' => $both(fn ($a, $b) => app(AdAnalytics::class)->period($this->scope, $a, $b)->all()),
        ];
    }

    /** Everything the report is written from. */
    public function all(array $totals): array
    {
        $posts = SocialPost::with('account')->whereIn('social_account_id', $this->scope->social()->pluck('id'))
            ->notStories()->whereBetween('posted_at', [$this->from, $this->to])->get()
            ->sortByDesc(fn ($p) => $p->engagement)->values();

        return [
            'week' => $this->from->toDateString() . ' to ' . $this->to->toDateString(),
            'week_before' => $this->prevFrom->toDateString() . ' to ' . $this->prevTo->toDateString(),
            'complete' => $totals['complete'],
            'accounts' => $this->accounts()->map(fn ($a) => [
                'platform' => $a->platform, 'name' => $a->display_name, 'last_fetched' => $a->last_synced_at?->toDateString() ?? 'never',
                'last_fetch_had_problems' => filled($a->last_sync_error),
            ]),
            'social' => $totals['social'],
            'ads' => $totals['ads'],
            'posts_of_the_week' => Lookups::postFigures($posts, 10),
            'response_times' => ['week' => $this->responses($this->to), 'before' => $this->responses($this->prevTo)],
        ];
    }

    /** When the least recently fetched account was fetched. */
    public function fetchedAt(): ?Carbon
    {
        return $this->accounts()->min('last_synced_at');
    }

    protected function accounts()
    {
        return $this->scope->social()->concat($this->scope->metaAds())->concat($this->scope->googleAds());
    }

    protected function responses(Carbon $until): array
    {
        return Lookups::responseFigures(app(MessageAnalytics::class)->responses($this->scope->messaging()->pluck('id'), 7, $until)['conversations']);
    }

    /** Whether every account was fetched from $from on and again after $to. */
    protected function covers(Carbon $from, Carbon $to): bool
    {
        return $this->accounts()->every(function ($a) use ($from, $to) {
            $start = $a->meta['fetched_from'] ?? $a->meta['last_fetch_since'] ?? null;

            return $start && Carbon::parse($start)->lte($from) && $a->last_synced_at?->gt($to);
        });
    }
}
