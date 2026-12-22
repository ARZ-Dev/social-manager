<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Company extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name', 'email', 'phone', 'address', 'is_active',
        'meta_app_id', 'meta_app_secret',
        'google_ads_developer_token', 'google_ads_client_id', 'google_ads_client_secret',
    ];

    protected $hidden = ['meta_app_secret', 'google_ads_developer_token', 'google_ads_client_secret'];

    protected $attributes = ['ai_enabled' => true];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'ai_enabled' => 'boolean',
            'meta_app_secret' => 'encrypted',
            'google_ads_developer_token' => 'encrypted',
            'google_ads_client_secret' => 'encrypted',
            'meta_webhook_last_at' => 'datetime',
        ];
    }

    /**
     * The URL the company's Meta app posts Instagram mentions to (created on
     * first use). Its key is also the verify token Meta asks for.
     */
    public function metaWebhookUrl(): string
    {
        if (!$this->meta_webhook_key) {
            $this->forceFill(['meta_webhook_key' => \Illuminate\Support\Str::random(40)])->save();
        }

        return route('webhooks.meta', $this->meta_webhook_key);
    }

    /** True when the company has entered its own Meta app ID and secret. */
    public function hasMetaApp(): bool
    {
        return filled($this->meta_app_id) && filled($this->meta_app_secret);
    }

    /** True when the company has entered its Google Ads developer token and OAuth client. */
    public function hasGoogleAdsApp(): bool
    {
        return filled($this->google_ads_developer_token)
            && filled($this->google_ads_client_id)
            && filled($this->google_ads_client_secret);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /**
     * Limit companies to the viewer's own company (no limit for Super Admins).
     */
    public function scopeVisibleTo($query, User $viewer)
    {
        if ($viewer->canAccessAllCompanies()) {
            return $query;
        }

        return $query->whereKey($viewer->company_id ?? 0);
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(\App\Models\Social\SocialAccount::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
