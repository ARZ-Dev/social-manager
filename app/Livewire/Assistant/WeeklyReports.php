<?php

namespace App\Livewire\Assistant;

use App\Jobs\SyncSocialAccounts;
use App\Models\Assistant\AssistantReport;
use App\Models\Company;
use App\Services\Analytics\AccountScope;
use App\Services\Assistant\Allowance;
use App\Services\Assistant\WeeklyReport;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * A company's weekly AI reports. Written on Mondays by `assistant:reports`, or
 * here on request. Everyone with access to the company sees the same reports.
 */
class WeeklyReports extends Component
{
    use AuthorizesRequests;

    #[Url]
    public $company = '';

    #[Url]
    public $report = '';

    /** Runs on every request, so access taken away takes effect at once. */
    public function boot()
    {
        $this->authorize('ai-use');
        $this->authorize('social-list');
    }

    public function mount()
    {
        $viewer = auth()->user();
        if (!$viewer->canAccessAllCompanies()) {
            $this->company = $viewer->company_id ?? '';
        } elseif (!$this->currentCompany()) {
            $this->company = Company::visibleTo($viewer)->has('socialAccounts')->orderBy('name')->value('id')
                ?? Company::visibleTo($viewer)->orderBy('name')->value('id') ?? '';
        }
    }

    /** The company picker changed. */
    public function updatedCompany()
    {
        abort_unless(auth()->user()->canAccessAllCompanies(), 403);
        $this->reset('report');
    }

    public function open($id)
    {
        $this->report = $this->reports()->findOrFail($id)->id;
    }

    /** Write a report (again): the given one, or last week's. */
    public function generate($id = null)
    {
        $company = $this->currentCompany();
        abort_unless($company && WeeklyReport::configured(), 403);

        if ($problem = (new Allowance($company))->problem()) {
            $this->dispatch('swal:info', ['title' => 'No new reports now', 'text' => $problem]);
            return;
        }

        $week = $id ? $this->reports()->findOrFail($id)->week_start : AssistantReport::lastWeek();
        $existing = $this->reports()->whereDate('week_start', $week)->first();
        if ($existing?->isPending() && !$existing->isStale()) {
            $this->report = $existing->id;
            return;
        }
        if (SyncSocialAccounts::running($company->id)->exists()) {
            $this->dispatch('swal:info', ['title' => 'A fetch is running', 'text' => 'Generate the report once it has finished, so it has all the data.']);
            return;
        }

        $this->report = AssistantReport::queue($company, $week, auth()->user())->id;
    }

    protected function currentCompany(): ?Company
    {
        return $this->company ? Company::visibleTo(auth()->user())->find($this->company) : null;
    }

    protected function reports()
    {
        return AssistantReport::visibleTo(auth()->user())->where('company_id', $this->company ?: 0);
    }

    /** The week's totals next to the week before, for the tiles. */
    protected function tiles(AssistantReport $report): array
    {
        $f = $report->figures;
        if (!$f) {
            return [];
        }
        $tile = fn (string $label, $value, $before, string $text) => [
            'label' => $label, 'value' => $text,
            'change' => ($f['complete']['week'] && $f['complete']['before'] && $before > 0 && $value !== null) ? round(($value - $before) / $before * 100) : null,
        ];

        $tiles = [];
        foreach ($f['social'] ? ['reach' => 'Reach', 'engagement' => 'Engagement', 'posts' => 'Posts'] : [] as $key => $label) {
            $value = $f['social']['week'][$key];
            $tiles[] = $tile($label, $value, $f['social']['before'][$key], $value === null ? '–' : number_format($value));
        }
        foreach ($f['ads']['week'] as $i => $ad) {
            $tiles[] = $tile($ad['platform'] === 'ads' ? 'Meta ad spend' : 'Google ad spend', $ad['spend'], $f['ads']['before'][$i]['spend'] ?? 0,
                trim(number_format($ad['spend'], 2) . ' ' . $ad['currency']));
        }

        return $tiles;
    }

    public function render()
    {
        $viewer = auth()->user();
        $company = $this->currentCompany();
        $accounts = $company ? AccountScope::forCompany($company) : null;
        $fetched = $accounts ? $accounts->social()->concat($accounts->metaAds())->concat($accounts->googleAds()) : collect();
        $week = AssistantReport::lastWeek();
        $reports = $this->reports()->orderByDesc('week_start')->limit(52)->get();
        $current = $this->report ? $reports->firstWhere('id', (int) $this->report) : $reports->first();

        return view('livewire.assistant.weekly-reports', [
            'configured' => WeeklyReport::configured(),
            'currentCompany' => $company,
            'blocked' => $company ? (new Allowance($company))->problem() : null,
            'companies' => $viewer->canAccessAllCompanies() ? Company::visibleTo($viewer)->orderBy('name')->get(['id', 'name']) : collect(),
            'hasAccounts' => $fetched->isNotEmpty(),
            'reports' => $reports,
            'current' => $current,
            'tiles' => $current ? $this->tiles($current) : [],
            'pending' => $current && $current->isPending() && !$current->isStale(),
            'lastWeekLabel' => AssistantReport::label($week),
            'lastWeekMissing' => !$reports->contains(fn ($r) => $r->week_start->equalTo($week)),
            // Accounts not fetched since the week ended: the report would miss days.
            'behind' => $fetched->filter(fn ($a) => !$a->last_synced_at || $a->last_synced_at->lt($week->copy()->addWeek()))->count(),
        ]);
    }
}
