<?php

namespace App\Models\Social;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A BSB account's SMS and WhatsApp balance at a check where it had changed.
 */
class SocialBalance extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['sms' => 'decimal:2', 'wp' => 'decimal:2', 'checked_at' => 'datetime'];
    }

    /**
     * Credit used per day and channel: every drop between two balances counts,
     * rises (top-ups) don't. The drop is put on the day of the later balance.
     *
     * @param Collection<int, self> $balances one account's, in checked_at order
     * @return array<string, array{sms: float, wp: float}> date => used
     */
    public static function usedPerDay(Collection $balances): array
    {
        $out = [];
        $prev = null;
        foreach ($balances as $b) {
            if ($prev) {
                $day = $b->checked_at->toDateString();
                $out[$day] ??= ['sms' => 0.0, 'wp' => 0.0];
                $out[$day]['sms'] += max(0, (float) $prev->sms - (float) $b->sms);
                $out[$day]['wp'] += max(0, (float) $prev->wp - (float) $b->wp);
            }
            $prev = $b;
        }

        return $out;
    }
}
