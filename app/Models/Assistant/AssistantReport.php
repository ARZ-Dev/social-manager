<?php

namespace App\Models\Assistant;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** The AI-written report about one company's week (Monday to Sunday). */
class AssistantReport extends Model
{
    use WrittenByClaude;

    protected $guarded = [];

    protected $attributes = ['status' => 'queued'];

    protected function casts(): array
    {
        return ['week_start' => 'date', 'figures' => 'array', 'data_fetched_at' => 'datetime'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function scopeVisibleTo($query, User $viewer)
    {
        return $query->whereIn('company_id', Company::visibleTo($viewer)->select('id'));
    }

    /** The Monday of the last week that is over. */
    public static function lastWeek(): Carbon
    {
        return today()->startOfWeek(Carbon::MONDAY)->subWeek();
    }

    /** Put a company's report for a week in line; an earlier text stays until the new one is there. */
    public static function queue(Company $company, Carbon $week, ?User $by = null): self
    {
        $report = self::firstOrNew(['company_id' => $company->id, 'week_start' => $week->toDateString()]);
        $report->fill(['user_id' => $by?->id, 'status' => 'queued', 'error' => null, 'updated_at' => now()])->save();

        return $report;
    }

    public function weekEnd(): Carbon
    {
        return $this->week_start->copy()->addDays(6);
    }

    /** "14 – 20 Dec 2026" */
    public function weekLabel(): string
    {
        return self::label($this->week_start);
    }

    public static function label(Carbon $week): string
    {
        $end = $week->copy()->addDays(6);

        return $week->format($week->year !== $end->year ? 'j M Y' : ($week->month !== $end->month ? 'j M' : 'j')) . ' – ' . $end->format('j M Y');
    }
}
