<?php

namespace App\Console\Commands;

use App\Jobs\SyncSocialAccounts;
use App\Models\Assistant\AssistantReport;
use App\Models\Company;
use App\Services\Assistant\Allowance;
use App\Services\Assistant\WeeklyFigures;
use App\Services\Assistant\WeeklyReport;
use Illuminate\Console\Command;

/**
 * Writes last week's report for every active company that has data and no report
 * yet. Scheduled every hour on Mondays (routes/console.php), so companies whose
 * daily fetch isn't done, or whose report failed, get their turn later.
 */
class WriteWeeklyReports extends Command
{
    protected $signature = 'assistant:reports {--company= : Only this companies.id}';

    protected $description = "Write last week's AI report for every company that doesn't have it yet";

    public function handle(WeeklyReport $writer): int
    {
        if (!WeeklyReport::configured()) {
            $this->line('Skipped: there is no ANTHROPIC_API_KEY.');
            return self::SUCCESS;
        }

        $week = AssistantReport::lastWeek();
        $companies = Company::where('is_active', true)->has('socialAccounts')
            ->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')->get();

        foreach ($companies as $company) {
            $report = AssistantReport::where('company_id', $company->id)->whereDate('week_start', $week)->first();
            if ($report && ($report->status === 'done' || ($report->isPending() && !$report->isStale()) || $report->tries >= config('assistant.reports.tries'))) {
                continue;
            }
            if ($problem = (new Allowance($company))->problem()) {
                $this->line("{$company->name}: {$problem}");
                continue;
            }
            if (SyncSocialAccounts::running($company->id)->exists() || (config('fetch.auto') && FetchAccounts::due($company)->isNotEmpty())) {
                $this->line("{$company->name}: waiting for today's fetch");
                continue;
            }
            if (!(new WeeklyFigures($company, $week))->any()) {
                $this->line("{$company->name}: no data for the week");
                continue;
            }

            $report = AssistantReport::queue($company, $week);
            $report->increment('tries');
            if ($report->claim()) {
                $writer->write($report);
            }
            $this->line("{$company->name}: {$report->status}" . ($report->error ? " ({$report->error})" : ''));
        }

        return self::SUCCESS;
    }
}
