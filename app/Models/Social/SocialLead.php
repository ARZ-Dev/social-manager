<?php

namespace App\Models\Social;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One lead form entry on a Facebook Page (from an ad, or organic). */
class SocialLead extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['fields' => 'array', 'submitted_at' => 'datetime', 'is_organic' => 'boolean'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    /** The person's name, from whichever name question the form asked. */
    public function getPersonAttribute(): ?string
    {
        $f = collect($this->fields ?? [])->mapWithKeys(fn ($v, $k) => [strtolower($k) => $v]);
        $full = $f['full_name'] ?? $f['name'] ?? null;

        return $full ?: (trim(($f['first_name'] ?? '') . ' ' . ($f['last_name'] ?? '')) ?: null);
    }
}
