<?php

namespace App\Livewire\Assistant;

use App\Models\Assistant\AssistantUsage;
use App\Models\Company;
use App\Services\Assistant\Allowance;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * What the AI features cost per company and month, with the log behind it.
 * Super Admins also switch them on or off and set the monthly limit; anyone
 * else with ai-manage only sees their own company's figures.
 */
class AiUsage extends Component
{
    use AuthorizesRequests, WithPagination;

    #[Url]
    public $month = '';

    /** Limit fields: company id => USD, '' = the default. */
    public array $limits = [];

    public function boot()
    {
        $this->authorize('ai-manage');
    }

    public function mount()
    {
        foreach ($this->companies()->get() as $c) {
            $this->limits[$c->id] = $this->limitField($c);
        }
    }

    public function updatedMonth()
    {
        $this->resetPage();
    }

    public function toggle($id)
    {
        $company = $this->editable($id);
        $company->forceFill(['ai_enabled' => !$company->ai_enabled])->save();
        $this->dispatch('swal:success', ['title' => $company->ai_enabled ? 'Switched on' : 'Switched off',
            'text' => $company->ai_enabled ? "$company->name can use the AI assistant and gets weekly reports." : "$company->name can't ask questions and gets no new reports. What's there stays readable."]);
    }

    public function saveLimit($id)
    {
        $company = $this->editable($id);
        $this->validate(["limits.$id" => 'nullable|numeric|min:0|max:100000'], [], ["limits.$id" => 'limit']);

        $value = $this->limits[$id] ?? '';
        $company->forceFill(['ai_monthly_limit' => $value === '' || $value === null ? null : round((float) $value, 2)])->save();
        $this->limits[$id] = $this->limitField($company);
        $this->dispatch('swal:success', ['title' => 'Limit saved', 'text' => $company->name . ' can spend $' . number_format((new Allowance($company))->limit(), 2) . ' a month.']);
    }

    protected function limitField(Company $company): string
    {
        return $company->ai_monthly_limit === null ? '' : number_format((float) $company->ai_monthly_limit, 2, '.', '');
    }

    protected function editable($id): Company
    {
        abort_unless(auth()->user()->canAccessAllCompanies(), 403);

        return $this->companies()->findOrFail($id);
    }

    protected function companies()
    {
        return Company::visibleTo(auth()->user())->orderBy('name');
    }

    public function render()
    {
        $months = collect(range(0, 11))->map(fn ($i) => now()->startOfMonth()->subMonths($i));
        $month = $months->first(fn (Carbon $m) => $m->format('Y-m') === $this->month) ?? $months->first();
        $companies = $this->companies()->get();
        $usage = AssistantUsage::whereIn('company_id', $companies->pluck('id'))->inMonth($month);
        $totals = (clone $usage)->selectRaw("company_id, SUM(cost) cost, SUM(kind = 'chat') questions, SUM(kind = 'report') reports")
            ->groupBy('company_id')->get()->keyBy('company_id');

        return view('livewire.assistant.ai-usage', [
            'months' => $months,
            'currentMonth' => $month,
            'canEdit' => auth()->user()->canAccessAllCompanies(),
            'defaultLimit' => (float) config('assistant.monthly_limit'),
            'rows' => $companies->map(fn ($c) => [
                'company' => $c,
                'limit' => $limit = (new Allowance($c))->limit(),
                'cost' => $cost = (float) ($totals[$c->id]->cost ?? 0),
                'percent' => $limit > 0 ? (int) min(100, floor($cost / $limit * 100)) : 100,
                'questions' => (int) ($totals[$c->id]->questions ?? 0),
                'reports' => (int) ($totals[$c->id]->reports ?? 0),
            ]),
            'total' => (float) $totals->sum('cost'),
            'log' => $usage->with('company', 'user')->latest('id')->paginate(25),
        ]);
    }
}
