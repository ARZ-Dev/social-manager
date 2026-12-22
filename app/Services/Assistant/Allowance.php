<?php

namespace App\Services\Assistant;

use App\Models\Assistant\AssistantUsage;
use App\Models\Company;

/**
 * Whether a company may use the AI features now: its on/off switch and what it
 * may spend per calendar month. Checked before every answer and report, so the
 * last one before the limit can go slightly over it.
 */
class Allowance
{
    public function __construct(protected Company $company)
    {
    }

    /** USD per month. */
    public function limit(): float
    {
        return (float) ($this->company->ai_monthly_limit ?? config('assistant.monthly_limit'));
    }

    /** USD this month. */
    public function spent(): float
    {
        return (float) AssistantUsage::where('company_id', $this->company->id)->inMonth(now())->sum('cost');
    }

    /** Why the company can't use the AI features now, for the person asking. Null if it can. */
    public function problem(): ?string
    {
        if (!$this->company->ai_enabled) {
            return 'The AI assistant is switched off for this company.';
        }
        if ($this->spent() >= $this->limit()) {
            return 'This company has used its AI allowance for ' . now()->format('F') . '. It starts again on ' . now()->startOfMonth()->addMonth()->format('j F') . '.';
        }

        return null;
    }

    /**
     * USD cost of a response. Every attempt is counted at its own model's
     * prices, declined ones too, so this is at most slightly too high.
     */
    public static function cost(object $response): float
    {
        $attempts = $response->usage->iterations ?? null ?: [$response->usage];

        return array_sum(array_map(function (object $u) use ($response) {
            $prices = config('assistant.prices');
            // The totals carry no model of their own, and the SDK throws on unknown properties.
            $model = (property_exists($u, 'model') ? $u->model : null) ?? $response->model;
            [$input, $write, $read, $output] = $prices[$model] ?? $prices['other'];

            return ($u->inputTokens * $input + ($u->cacheCreationInputTokens ?? 0) * $write
                + ($u->cacheReadInputTokens ?? 0) * $read + $u->outputTokens * $output) / 1_000_000;
        }, $attempts));
    }
}
