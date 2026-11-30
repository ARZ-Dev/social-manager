<?php

namespace App\Models\Social;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Meta ad (or boosted post) or a Google Ads campaign, with its results over
 * the period of the last fetch.
 */
class SocialAd extends Model
{
    protected $guarded = [];

    /** Meta results: stats key => label, in the order they are shown. */
    public const META_RESULTS = [
        'messages' => 'Messaging conversations started',
        'leads' => 'Leads',
        'purchases' => 'Purchases',
        'add_to_cart' => 'Adds to cart',
        'landing_page_views' => 'Landing page views',
        'link_clicks' => 'Link clicks',
    ];

    /** Which result counts for a Meta campaign objective (Ads Manager's "Results" column). */
    public const OBJECTIVE_RESULT = [
        'OUTCOME_LEADS' => 'leads', 'LEAD_GENERATION' => 'leads',
        'OUTCOME_SALES' => 'purchases', 'CONVERSIONS' => 'purchases', 'PRODUCT_CATALOG_SALES' => 'purchases',
        'MESSAGES' => 'messages', 'OUTCOME_ENGAGEMENT' => 'messages',
        'OUTCOME_TRAFFIC' => 'link_clicks', 'LINK_CLICKS' => 'link_clicks',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'spend' => 'decimal:2',
            'budget' => 'decimal:2',
            'conversions' => 'decimal:2',
            'conversion_value' => 'decimal:2',
            'setup' => 'array',
            'creative' => 'array',
            'stats' => 'array',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    /**
     * A Meta ad's main result: the one its objective aims for, else the first
     * result it has. ['key' => 'leads', 'label' => 'Leads', 'value' => 12] or null.
     */
    public function mainResult(): ?array
    {
        $stats = $this->stats ?? [];
        $key = self::OBJECTIVE_RESULT[strtoupper((string) $this->objective)] ?? null;
        if (!$key || empty($stats[$key])) {
            $key = collect(array_keys(self::META_RESULTS))->first(fn ($k) => !empty($stats[$k]));
        }

        return $key ? ['key' => $key, 'label' => self::META_RESULTS[$key], 'value' => (int) $stats[$key]] : null;
    }

    /** Readable bid strategy, Meta's or Google's. */
    public static function bidLabel(?string $value): ?string
    {
        if (!$value) {
            return null;
        }

        return [
            // Meta
            'LOWEST_COST_WITHOUT_CAP' => 'Highest volume', 'LOWEST_COST_WITH_BID_CAP' => 'Bid cap',
            'COST_CAP' => 'Cost per result goal', 'LOWEST_COST_WITH_MIN_ROAS' => 'ROAS goal',
            // Google
            'TARGET_SPEND' => 'Maximize clicks', 'TARGET_CPA' => 'Target CPA', 'TARGET_ROAS' => 'Target ROAS',
            'MANUAL_CPC' => 'Manual CPC', 'ENHANCED_CPC' => 'Enhanced CPC', 'MANUAL_CPM' => 'Manual CPM', 'MANUAL_CPV' => 'Manual CPV',
            'TARGET_CPM' => 'Target CPM', 'TARGET_IMPRESSION_SHARE' => 'Target impression share',
        ][strtoupper($value)] ?? ucfirst(strtolower(str_replace('_', ' ', $value)));
    }

    /** "250.00 / day" or "1,000.00 total". */
    public function budgetLabel(): ?string
    {
        if ($this->budget === null) {
            return null;
        }

        return number_format((float) $this->budget, 2) . ($this->budget_period === 'lifetime' ? ' total' : ' / day');
    }

    /** "Above average" for Meta's ABOVE_AVERAGE, "Below average (bottom 10%)" for BELOW_AVERAGE_10... */
    public static function rankingLabel(?string $value): ?string
    {
        return match (strtoupper((string) $value)) {
            '', 'UNKNOWN' => null,
            'ABOVE_AVERAGE' => 'Above average',
            'AVERAGE' => 'Average',
            'BELOW_AVERAGE_35' => 'Below average (bottom 35%)',
            'BELOW_AVERAGE_20' => 'Below average (bottom 20%)',
            'BELOW_AVERAGE_10' => 'Below average (bottom 10%)',
            default => ucfirst(strtolower(str_replace('_', ' ', $value))),
        };
    }
}
