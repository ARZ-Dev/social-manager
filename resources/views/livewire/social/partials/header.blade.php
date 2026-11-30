{{-- Company, switcher, actions and the account filter --}}
<div class="card mb-6">
    <div class="flex flex-wrap items-center justify-between gap-4 p-5">
        <div class="flex min-w-0 items-center gap-4">
            <span class="hidden size-12 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-base font-semibold text-brand-700 sm:flex dark:bg-brand-500/10 dark:text-brand-300">
                {{ strtoupper(mb_substr($currentCompany->name, 0, 2)) }}
            </span>
            <div class="min-w-0">
                <p class="text-xs font-medium uppercase tracking-wide text-slate-400 dark:text-slate-500">Social Media</p>

                @if($switchCompanies->isNotEmpty())
                    <div x-data="{ open: false, q: '' }" class="relative" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
                        <button type="button" class="group -ml-1 flex max-w-full items-center gap-1.5 rounded-lg px-1 py-0.5 hover:bg-slate-100 dark:hover:bg-slate-800"
                            x-on:click="open = !open; $nextTick(() => $refs.search?.focus())" :aria-expanded="open" aria-haspopup="listbox" aria-label="Switch company">
                            <span class="truncate text-xl font-semibold text-slate-900 dark:text-white">{{ $currentCompany->name }}</span>
                            <x-icon name="selector" class="size-4 shrink-0 text-slate-400 group-hover:text-slate-600 dark:group-hover:text-slate-300" />
                        </button>
                        <div x-show="open" x-transition.origin.top.left x-cloak class="dropdown-panel left-0 w-72 p-0">
                            <div class="border-b border-slate-100 p-2 dark:border-slate-800">
                                <input x-ref="search" x-model="q" type="search" class="input py-1.5" placeholder="Search companies" aria-label="Search companies">
                            </div>
                            <ul class="max-h-72 overflow-y-auto p-1" role="listbox" aria-label="Companies">
                                @foreach($switchCompanies as $c)
                                    <li x-show="!q || @js(mb_strtolower($c->name)).includes(q.toLowerCase())" wire:key="switch-{{ $c->id }}">
                                        <button type="button" class="dropdown-item justify-between" role="option" aria-selected="{{ $c->id == $currentCompany->id ? 'true' : 'false' }}"
                                            wire:click="selectCompany({{ $c->id }})" x-on:click="open = false">
                                            <span class="truncate {{ $c->id == $currentCompany->id ? 'font-semibold' : '' }}">{{ $c->name }}</span>
                                            @if($c->id == $currentCompany->id)
                                                <x-icon name="check" class="size-4 text-brand-600 dark:text-brand-400" />
                                            @else
                                                <span class="shrink-0 text-xs text-slate-400">{{ $c->social_accounts_count ?: 'No' }} {{ str('account')->plural($c->social_accounts_count) }}</span>
                                            @endif
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                            <div class="border-t border-slate-100 p-1 dark:border-slate-800">
                                <button type="button" class="dropdown-item" wire:click="clearCompany">
                                    <x-icon name="layout-grid" class="size-4" /> All companies
                                </button>
                            </div>
                        </div>
                    </div>
                @else
                    <h1 class="truncate text-xl font-semibold">{{ $currentCompany->name }}</h1>
                @endif

                <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">
                    {{ $accounts->count() }} {{ str('account')->plural($accounts->count()) }} linked
                    @if($lastFetched)
                        · <span title="{{ $lastFetched->format('d M Y H:i') }}">last fetched {{ $lastFetched->diffForHumans() }}</span>
                    @endif
                </p>
            </div>
        </div>

        <div class="flex flex-wrap gap-2">
            @can('social-sync')
                @if($accounts->isNotEmpty())
                    @if($syncing)
                        <button type="button" wire:click="stopFetch" wire:loading.attr="disabled" wire:target="stopFetch"
                            class="btn btn-secondary text-red-600 hover:text-red-700 dark:text-red-400 dark:hover:text-red-300">
                            <x-icon name="player-stop" class="size-4" /> Stop fetching
                        </button>
                    @else
                        <button type="button" wire:click="openFetch" wire:loading.attr="disabled" wire:target="openFetch" class="btn btn-secondary">
                            <x-icon name="refresh" class="size-4" /> Fetch data
                        </button>
                    @endif
                @endif
            @endcan
            @can('social-connect')
                {{-- One menu for every platform; ones needing setup say so --}}
                <div x-data="{ open: false }" class="relative" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
                    <button type="button" class="btn btn-primary" x-on:click="open = !open" :aria-expanded="open" aria-haspopup="menu">
                        <x-icon name="plug-connected" class="size-4" /> {{ $accounts->isEmpty() ? 'Connect accounts' : 'Connect more' }}
                        <x-icon name="chevron-down" class="size-4 opacity-80" />
                    </button>
                    <div x-show="open" x-transition.origin.top.right x-cloak class="dropdown-panel right-0 w-80 p-1" role="menu">
                        @include('livewire.social.partials.connect-options', ['menu' => true])
                    </div>
                </div>
            @endcan
        </div>
    </div>

    @if($accounts->isNotEmpty())
        {{-- Accounts, one row per platform (wrapping, no sideways scrolling). Hidden or shown, remembered in the browser. --}}
        @php
            $groups = $accounts->groupBy('platform');
            $groupNames = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'ads' => 'Meta ads', 'google_ads' => 'Google Ads', 'bsb' => 'BSB'];
        @endphp
        <div x-data="{ open: $persist(true).as('social-accounts-open') }" class="border-t border-slate-200 dark:border-slate-800">
            <div class="flex flex-wrap items-center gap-2 px-5 py-3">
                <button type="button" wire:click="setAccount('')" aria-pressed="{{ $account ? 'false' : 'true' }}"
                    @class([
                        'flex shrink-0 items-center gap-2 rounded-full border py-1 pl-1 pr-3 text-sm font-medium transition-colors',
                        'border-brand-500 bg-brand-50 text-brand-800 dark:border-brand-400 dark:bg-brand-500/10 dark:text-brand-200' => !$account,
                        'border-slate-200 text-slate-600 hover:border-slate-300 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800' => $account,
                    ])>
                    <span class="flex size-8 items-center justify-center rounded-full bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400"><x-icon name="layout-grid" class="size-4" /></span>
                    All accounts
                </button>
                {{-- With the list hidden, the account shown stays in sight --}}
                @if($selectedAccount)
                    <div x-show="!open" x-cloak class="flex min-w-0 items-center gap-2">
                        <x-icon name="chevron-right" class="size-4 shrink-0 text-slate-300 dark:text-slate-600" />
                        @include('livewire.social.partials.account-chip', ['acc' => $selectedAccount])
                    </div>
                @endif
                <button type="button" x-on:click="open = !open" :aria-expanded="open" aria-controls="account-groups"
                    class="ml-auto flex items-center gap-1.5 rounded-lg px-2 py-1 text-xs font-medium text-slate-500 hover:bg-slate-100 hover:text-slate-800 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-200">
                    <span x-text="open ? 'Hide accounts' : 'Show all {{ $accounts->count() }} accounts'">Hide accounts</span>
                    <span class="transition-transform" :class="open && 'rotate-180'"><x-icon name="chevron-down" class="size-4" /></span>
                </button>
            </div>

            <div id="account-groups" x-show="open" x-collapse role="group" aria-label="Show data for">
                <div class="divide-y divide-slate-100 border-t border-slate-100 dark:divide-slate-800 dark:border-slate-800">
                    @foreach($groups as $platform => $list)
                        <div class="flex flex-col gap-2 px-5 py-2.5 sm:flex-row sm:items-start sm:gap-4" wire:key="group-{{ $platform }}">
                            <p class="flex shrink-0 items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wide text-slate-400 sm:w-32 sm:pt-3 dark:text-slate-500">
                                <x-icon :name="$platforms[$platform]['icon']" class="size-3.5" />
                                {{ $groupNames[$platform] ?? $platform }} · {{ $list->count() }}
                            </p>
                            <div class="flex min-w-0 flex-1 flex-wrap gap-2">
                                @foreach($list as $acc)
                                    @include('livewire.social.partials.account-chip', ['acc' => $acc])
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif
</div>
