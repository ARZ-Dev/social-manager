<?php

namespace App\Services\Analytics;

use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The linked accounts a user may see in one company, optionally narrowed to one
 * account. The analytics classes work from a scope, so their figures can't
 * include another company's. A company or account the user can't see gives an
 * empty scope.
 */
class AccountScope
{
    /**
     * @param Collection $all      every account of the company
     * @param Collection $selected the chosen account, or all of them
     */
    private function __construct(public readonly Collection $all, public readonly Collection $selected)
    {
    }

    public static function for(User $viewer, int|string|null $companyId, int|string|null $accountId = null): self
    {
        $all = self::query($viewer, $companyId)->orderedByPlatform()->orderBy('name')->get();

        return new self($all, $accountId ? $all->where('id', (int) $accountId)->values() : $all);
    }

    /** Every account of a company, for work no user started (the weekly report). */
    public static function forCompany(Company $company): self
    {
        $all = SocialAccount::where('company_id', $company->id)->orderedByPlatform()->orderBy('name')->get();

        return new self($all, $all);
    }

    /** The company's accounts, if the viewer may see them. */
    public static function query(User $viewer, int|string|null $companyId): Builder
    {
        return SocialAccount::visibleTo($viewer)->where('company_id', $companyId ?: 0);
    }

    /** Selected Facebook Pages and Instagram accounts. */
    public function social(): Collection
    {
        return $this->selected->whereIn('platform', SocialAccount::SOCIAL)->values();
    }

    /** Selected Meta ad accounts. */
    public function metaAds(): Collection
    {
        return $this->selected->where('platform', SocialAccount::ADS)->sortBy('id')->values();
    }

    /** Selected Google Ads accounts. */
    public function googleAds(): Collection
    {
        return $this->selected->where('platform', SocialAccount::GOOGLE_ADS)->values();
    }

    /** Selected accounts with conversations: Messenger, Instagram and BSB accounts whose WhatsApp chats are on. */
    public function messaging(): Collection
    {
        return $this->selected->filter(fn ($a) => in_array($a->platform, SocialAccount::SOCIAL, true) || $a->whatsAppChatsOn())->values();
    }
}
