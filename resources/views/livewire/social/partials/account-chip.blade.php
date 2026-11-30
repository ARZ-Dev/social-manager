{{-- One linked account as a filter chip, with its disconnect button. Expects $acc. --}}
@php $active = (int) $account === $acc->id; @endphp
<div wire:key="chip-{{ $acc->id }}" @class([
    'flex min-w-0 items-center rounded-full border pr-1 transition-colors',
    'border-brand-500 bg-brand-50 dark:border-brand-400 dark:bg-brand-500/10' => $active,
    'border-slate-200 hover:border-slate-300 hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800' => !$active,
])>
    <button type="button" wire:click="setAccount({{ $active ? "''" : $acc->id }})" aria-pressed="{{ $active ? 'true' : 'false' }}"
        title="{{ $active ? 'Show all accounts again' : 'Show only ' . $acc->display_name }}"
        class="flex min-w-0 items-center gap-2 rounded-full py-1 pl-1 pr-1.5 text-left">
        @include('livewire.social.partials.avatar', ['acc' => $acc, 'size' => 'sm'])
        <span class="min-w-0 leading-tight">
            <span class="block max-w-[11rem] truncate text-sm font-medium text-slate-900 dark:text-white">{{ $acc->display_name }}</span>
            <span class="block truncate text-[11px] text-slate-500 dark:text-slate-400">
                @if(isset($acc->meta['followers']))
                    {{ $fmt($acc->meta['followers']) }} followers
                @elseif($acc->platform === 'ads')
                    Meta ads{{ isset($acc->meta['currency']) ? ' · ' . $acc->meta['currency'] : '' }}
                @elseif($acc->platform === 'google_ads')
                    {{ \App\Services\GoogleAds\GoogleAdsClient::formatCustomerId($acc->external_id) }}{{ isset($acc->meta['currency']) ? ' · ' . $acc->meta['currency'] : '' }}
                @elseif($acc->platform === 'bsb' && isset($acc->meta['sms_balance']))
                    SMS {{ $fmt($acc->meta['sms_balance']) }} · WA {{ $fmt($acc->meta['wp_balance'] ?? 0) }}
                @else
                    {{ $platforms[$acc->platform]['label'] }}
                @endif
            </span>
        </span>
        @if($acc->platform === 'ads' && $acc->token_expires_at?->isPast())
            <x-icon name="clock-exclamation" class="size-4 shrink-0 text-red-500" aria-label="Access expired" />
        @elseif($acc->last_sync_error)
            <x-icon name="alert-triangle" class="size-4 shrink-0 text-amber-500" aria-label="Last fetch had warnings" />
        @endif
    </button>
    @can('social-disconnect')
        <button type="button" class="flex size-7 shrink-0 items-center justify-center rounded-full text-slate-400 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10 dark:hover:text-red-400"
            title="Disconnect" aria-label="Disconnect {{ $acc->display_name }}"
            x-on:click="$dispatch('confirm', {
                title: @js('Disconnect ' . $acc->display_name . '?'),
                text: @js($acc->platform === 'facebook' ? 'Its linked Instagram account and all fetched data are removed too.' : 'All data fetched for it is removed.'),
                confirm: 'Disconnect',
                onConfirm: () => $wire.disconnect({{ $acc->id }})
            })">
            <x-icon name="unlink" class="size-3.5" />
        </button>
    @endcan
</div>
