@php
    $groupLabels = ['facebook' => 'Facebook Pages', 'instagram' => 'Instagram', 'ads' => 'Meta ads', 'google_ads' => 'Google Ads', 'bsb' => 'BSB'];
    // Every platform spans as many columns as it has accounts (up to a full row), so
    // platforms with one or two accounts share a row. Classes written out for Tailwind.
    $span = fn (int $n) => implode(' ', [
        [1 => 'sm:col-span-1', 2 => 'sm:col-span-2'][min($n, 2)],
        [1 => 'lg:col-span-1', 2 => 'lg:col-span-2', 3 => 'lg:col-span-3', 4 => 'lg:col-span-4'][min($n, 4)],
        [1 => 'xl:col-span-1', 2 => 'xl:col-span-2', 3 => 'xl:col-span-3', 4 => 'xl:col-span-4', 5 => 'xl:col-span-5'][min($n, 5)],
    ]);
    $cols = fn (int $n) => implode(' ', [
        [1 => 'sm:grid-cols-1', 2 => 'sm:grid-cols-2'][min($n, 2)],
        [1 => 'lg:grid-cols-1', 2 => 'lg:grid-cols-2', 3 => 'lg:grid-cols-3', 4 => 'lg:grid-cols-4'][min($n, 4)],
        [1 => 'xl:grid-cols-1', 2 => 'xl:grid-cols-2', 3 => 'xl:grid-cols-3', 4 => 'xl:grid-cols-4', 5 => 'xl:grid-cols-5'][min($n, 5)],
    ]);
    $selected = collect($fetchAccounts)->map(fn ($id) => (int) $id);
    $groups = $accounts->groupBy('platform');
    $allOn = $accounts->every(fn ($a) => $selected->contains($a->id));
    $picked = $accounts->filter(fn ($a) => $selected->contains($a->id))->count();
    $periodStart = $fetchPeriod === 'custom'
        ? (strtotime($fetchFrom) ? \Illuminate\Support\Carbon::parse($fetchFrom) : null)
        : now()->subDays((int) $fetchPeriod);
@endphp

<x-ui.modal close="closeFetch" title="Fetch data" size="6xl">
    <form id="fetch-form" wire:submit="startFetch" class="space-y-5" novalidate>
        {{-- Period first: one choice for every account --}}
        <fieldset>
            <div class="mb-2 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                <legend class="text-sm font-semibold text-slate-900 dark:text-white">Period</legend>
                @if($periodStart)
                    <span class="text-xs font-medium text-slate-600 dark:text-slate-300">{{ $periodStart->format('j M Y') }} → today</span>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <div class="grid flex-1 grid-cols-3 gap-2 sm:grid-cols-6">
                    @foreach(\App\Models\Social\SocialAccount::FETCH_PERIODS as $value => $label)
                        <label class="cursor-pointer">
                            <input type="radio" class="peer sr-only" name="fetch-period" value="{{ $value }}" wire:model.live="fetchPeriod">
                            <span class="flex h-9 items-center justify-center rounded-lg border border-slate-200 text-sm font-medium text-slate-600 transition-colors hover:border-slate-300 peer-checked:border-brand-500 peer-checked:bg-brand-50 peer-checked:text-brand-700 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500 dark:border-slate-700 dark:text-slate-300 dark:peer-checked:border-brand-400 dark:peer-checked:bg-brand-500/10 dark:peer-checked:text-brand-200">
                                {{ $label }}
                            </span>
                        </label>
                    @endforeach
                </div>
                @if($fetchPeriod === 'custom')
                    <div class="flex items-center gap-2">
                        <label for="fetch-from" class="text-sm text-slate-700 dark:text-slate-300">From</label>
                        <input type="date" id="fetch-from" wire:model.live="fetchFrom"
                            min="{{ now()->subDays(\App\Models\Social\SocialAccount::FETCH_MAX_DAYS)->toDateString() }}" max="{{ now()->toDateString() }}"
                            @class(['input h-9 w-auto py-1', 'input-error' => $errors->has('fetchFrom')])>
                    </div>
                @endif
            </div>
            @error('fetchFrom') <p class="field-error">{{ $message }}</p> @enderror
            <p class="help">
                Longer periods take longer. Audience demographics are always the latest snapshot, and ad results cover the period you pick.
                @if($groups->has('bsb'))
                    BSB only reports today's messages, whatever the period: older ones come from the automatic checks.
                @endif
            </p>
        </fieldset>

        {{-- Accounts: one section per platform, its accounts side by side --}}
        <fieldset>
            <div class="mb-3 flex items-center justify-between gap-3">
                <legend class="text-sm font-semibold text-slate-900 dark:text-white">Accounts <span class="font-normal text-slate-500 dark:text-slate-400">· {{ $picked }} of {{ $accounts->count() }}</span></legend>
                <button type="button" class="link text-xs" wire:click="toggleFetchGroup">{{ $allOn ? 'Clear all' : 'Select all' }}</button>
            </div>

            <div class="grid grid-flow-row-dense gap-x-2 gap-y-4 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-5">
                @foreach($groups as $platform => $list)
                    @php
                        $groupOn = $list->every(fn ($a) => $selected->contains($a->id));
                        $groupCount = $list->filter(fn ($a) => $selected->contains($a->id))->count();
                    @endphp
                    <section wire:key="fetch-group-{{ $platform }}" aria-label="{{ $groupLabels[$platform] }}" class="min-w-0 {{ $span($list->count()) }}">
                        <div class="mb-1.5 flex items-center justify-between gap-3">
                            <label class="flex min-w-0 cursor-pointer items-center gap-2 truncate text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">
                                <input type="checkbox" class="checkbox" wire:click="toggleFetchGroup('{{ $platform }}')" @checked($groupOn)
                                    aria-label="Select all {{ $groupLabels[$platform] }}">
                                <x-icon :name="$platforms[$platform]['icon']" class="size-3.5" />
                                {{ $groupLabels[$platform] }}
                            </label>
                            <span class="text-xs tabular-nums text-slate-400">{{ $groupCount }} of {{ $list->count() }}</span>
                        </div>
                        <div class="grid gap-2 {{ $cols($list->count()) }}">
                            @foreach($list as $acc)
                                @php
                                    $on = $selected->contains($acc->id);
                                    $status = $acc->last_synced_at
                                        ? 'Fetched ' . $acc->last_synced_at->diffForHumans() . (isset($acc->meta['last_fetch_since']) ? ', from ' . \Illuminate\Support\Carbon::parse($acc->meta['last_fetch_since'])->format('j M Y') : '')
                                        : 'Never fetched';
                                @endphp
                                <label wire:key="fetch-acc-{{ $acc->id }}" title="{{ $acc->display_name }} · {{ $status }}"
                                    @class([
                                        'flex min-w-0 cursor-pointer items-center gap-2 rounded-lg border px-2 py-1.5 transition-colors',
                                        'border-brand-500 bg-brand-50/70 dark:border-brand-400/60 dark:bg-brand-500/10' => $on,
                                        'border-slate-200 hover:border-slate-300 hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800/40' => !$on,
                                    ])>
                                    <input type="checkbox" class="checkbox shrink-0" value="{{ $acc->id }}" wire:model.live="fetchAccounts">
                                    @include('livewire.social.partials.avatar', ['acc' => $acc, 'size' => 'sm'])
                                    <span class="min-w-0 flex-1 leading-tight">
                                        <span class="block truncate text-sm font-medium text-slate-900 dark:text-white">{{ $acc->display_name }}</span>
                                        <span class="block truncate text-[11px] text-slate-500 dark:text-slate-400">
                                            {{ $acc->last_synced_at ? $acc->last_synced_at->diffForHumans(short: true) : 'Never fetched' }}{{ $acc->last_synced_at && isset($acc->meta['last_fetch_since']) ? ' · from ' . \Illuminate\Support\Carbon::parse($acc->meta['last_fetch_since'])->format('j M') : '' }}
                                        </span>
                                    </span>
                                    @if($acc->last_sync_error)
                                        <x-icon name="alert-triangle" class="size-4 shrink-0 text-amber-500" aria-label="Last fetch had warnings" />
                                    @endif
                                </label>
                            @endforeach
                        </div>
                    </section>
                @endforeach
            </div>
            @error('fetchAccounts') <p class="field-error">{{ $message }}</p> @enderror
            @error('fetchAccounts.*') <p class="field-error">{{ $message }}</p> @enderror
        </fieldset>
    </form>

    <x-slot:footer>
        <button type="button" class="btn btn-secondary" x-on:click="close()">Cancel</button>
        <button type="submit" form="fetch-form" class="btn btn-primary" @disabled($picked === 0) wire:loading.attr="disabled" wire:target="startFetch">
            <x-icon name="refresh" class="size-4" />
            Fetch {{ $picked === $accounts->count() ? 'all ' . $picked : $picked }} {{ str('account')->plural($picked) }}
        </button>
    </x-slot:footer>
</x-ui.modal>
