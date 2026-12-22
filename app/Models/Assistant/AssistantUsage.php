<?php

namespace App\Models\Assistant;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** What one answer or weekly report cost. Holds no question or answer text. */
class AssistantUsage extends Model
{
    public const KINDS = ['chat' => 'Question', 'report' => 'Weekly report'];

    protected $table = 'assistant_usage';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['cost' => 'float'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeInMonth($query, Carbon $month)
    {
        return $query->whereBetween('created_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()]);
    }
}
