{{-- One Meta ad: creative, budget and targeting, results, video and Meta's rankings. Expects $adDetail (and $adDetailPost). --}}
@php
    $ad = $adDetail;
    $cur = $ad->account->meta['currency'] ?? '';
    $money = fn ($v) => ($cur ? $cur . ' ' : '') . number_format((float) $v, 2);
    $s = $ad->stats ?? [];
    $c = $ad->creative ?? [];
    $setup = $ad->setup ?? [];
    $plays = (float) ($s['video_plays'] ?? 0);
    $pct = fn ($part) => $plays > 0 ? round($part / $plays * 100) . '%' : '—';
    $text = $c['text'] ?? $adDetailPost?->message;
    $image = $c['image'] ?? $adDetailPost?->thumbnail_url ?? $adDetailPost?->media_url;
    $rankings = collect(['quality_ranking' => 'Quality', 'engagement_rate_ranking' => 'Engagement rate', 'conversion_rate_ranking' => 'Conversion rate'])
        ->map(fn ($label, $key) => [$label, \App\Models\Social\SocialAd::rankingLabel($s[$key] ?? null), $s[$key] ?? ''])
        ->filter(fn ($r) => $r[1] !== null);
    $rankClass = fn ($raw) => str_starts_with(strtoupper($raw), 'ABOVE') ? 'badge-green' : (str_starts_with(strtoupper($raw), 'BELOW') ? 'badge-red' : 'badge-gray');
    $results = collect(\App\Models\Social\SocialAd::META_RESULTS)->filter(fn ($l, $k) => !empty($s[$k]));
@endphp

<x-ui.modal close="closeAd" size="5xl" :title="$ad->name">
    <x-slot:header>
        <div class="min-w-0">
            <p class="truncate text-sm font-semibold text-slate-900 dark:text-white">{{ $ad->name }}</p>
            <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                {{ collect([$ad->campaign_name, $setup['adset_name'] ?? null, $ad->account->display_name])->filter()->join(' · ') }}
            </p>
        </div>
    </x-slot:header>

    <div class="grid gap-6 md:grid-cols-5">
        {{-- Creative --}}
        <div class="md:col-span-2">
            <div class="overflow-hidden rounded-xl border border-slate-200 dark:border-slate-800">
                <div class="relative aspect-square bg-slate-100 dark:bg-slate-800">
                    <x-icon name="photo" class="absolute inset-0 m-auto size-10 text-slate-300 dark:text-slate-600" />
                    @if($image)
                        <img src="{{ $image }}" alt="" class="relative size-full object-cover" onerror="this.remove()">
                    @endif
                </div>
                <div class="space-y-2 p-4">
                    @if($text)
                        <p class="line-clamp-6 whitespace-pre-line text-sm text-slate-700 dark:text-slate-300">{{ $text }}</p>
                    @endif
                    @if(!empty($c['headline']))
                        <p class="text-sm font-semibold text-slate-900 dark:text-white">{{ $c['headline'] }}</p>
                    @endif
                    @if(!empty($c['button']))
                        <span class="inline-flex rounded-md bg-slate-100 px-3 py-1.5 text-xs font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-200">
                            {{ ucfirst(strtolower(str_replace('_', ' ', $c['button']))) }}
                        </span>
                    @endif
                    @if(!empty($c['link']))
                        <p class="truncate text-xs text-slate-500 dark:text-slate-400">{{ $c['link'] }}</p>
                    @endif
                    @if(!$text && empty($c['headline']) && !$image)
                        <p class="text-sm text-slate-500 dark:text-slate-400">Meta didn't share this ad's creative. Fetch again to load it.</p>
                    @endif
                </div>
            </div>
            @if($adDetailPost)
                <button type="button" class="btn btn-secondary mt-3 w-full" wire:click="openAdPost({{ $adDetailPost->id }})">
                    <x-icon name="photo" class="size-4" /> Open the boosted post
                </button>
            @endif
        </div>

        {{-- Numbers and setup --}}
        <div class="space-y-5 md:col-span-3">
            <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                @foreach([['Spend', $money($ad->spend)], ['Reach', number_format($ad->reach)], ['Frequency', isset($s['frequency']) ? number_format($s['frequency'], 2) : ($ad->reach ? number_format($ad->impressions / $ad->reach, 2) : '—')], ['Clicks', number_format($ad->clicks)]] as [$label, $value])
                    <div class="rounded-lg bg-slate-50 p-3 dark:bg-slate-800/60">
                        <dt class="text-[11px] font-medium uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ $label }}</dt>
                        <dd class="mt-0.5 font-semibold tabular-nums text-slate-900 dark:text-white">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>

            <section>
                <h3 class="mb-2 text-sm font-semibold">Results</h3>
                @if($results->isEmpty() && empty($s['purchase_value']))
                    <p class="text-sm text-slate-500 dark:text-slate-400">No results recorded for this ad in the period.</p>
                @else
                    <dl class="divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm dark:divide-slate-800 dark:border-slate-800">
                        @foreach($results as $key => $label)
                            <div class="flex justify-between px-3 py-2">
                                <dt class="text-slate-500 dark:text-slate-400">{{ $label }}</dt>
                                <dd class="tabular-nums text-slate-900 dark:text-white">
                                    <span class="font-medium">{{ number_format($s[$key]) }}</span>
                                    <span class="text-xs text-slate-400">· {{ $money((float) $ad->spend / $s[$key]) }} each</span>
                                </dd>
                            </div>
                        @endforeach
                        @if(!empty($s['purchase_value']))
                            <div class="flex justify-between px-3 py-2">
                                <dt class="text-slate-500 dark:text-slate-400">Purchase value</dt>
                                <dd class="tabular-nums text-slate-900 dark:text-white">
                                    <span class="font-medium">{{ $money($s['purchase_value']) }}</span>
                                    @if((float) $ad->spend > 0)<span class="text-xs text-slate-400">· return on spend {{ number_format($s['purchase_value'] / $ad->spend, 2) }}×</span>@endif
                                </dd>
                            </div>
                        @endif
                    </dl>
                @endif
            </section>

            @if($plays > 0)
                <section>
                    <h3 class="mb-2 text-sm font-semibold">Video</h3>
                    <p class="mb-2 text-xs text-slate-500 dark:text-slate-400">
                        {{ number_format($plays) }} plays of 3 s or more · {{ number_format($s['thruplays'] ?? 0) }} ThruPlays
                        @isset($s['video_avg_time']) · average watch {{ rtrim(rtrim(number_format($s['video_avg_time'], 1), '0'), '.') }} s @endisset
                    </p>
                    <div class="grid grid-cols-4 gap-2">
                        @foreach(['video_p25' => '25%', 'video_p50' => '50%', 'video_p75' => '75%', 'video_p100' => '100%'] as $key => $label)
                            <div class="text-center">
                                <div class="relative h-16 overflow-hidden rounded-md bg-slate-100 dark:bg-slate-800">
                                    <span class="absolute inset-x-0 bottom-0 bg-amber-500" style="height: {{ $plays > 0 ? min(100, round(($s[$key] ?? 0) / $plays * 100)) : 0 }}%"></span>
                                </div>
                                <p class="mt-1 text-xs font-medium tabular-nums text-slate-900 dark:text-white">{{ $pct($s[$key] ?? 0) }}</p>
                                <p class="text-[11px] text-slate-500 dark:text-slate-400">watched {{ $label }}</p>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

            @if($rankings->isNotEmpty())
                <section>
                    <h3 class="mb-2 text-sm font-semibold">Meta's rankings <span class="font-normal text-slate-400">vs ads competing for the same audience</span></h3>
                    <div class="flex flex-wrap gap-2">
                        @foreach($rankings as [$label, $value, $raw])
                            <span class="badge {{ $rankClass($raw) }}">{{ $label }}: {{ $value }}</span>
                        @endforeach
                    </div>
                </section>
            @endif

            <section>
                <h3 class="mb-2 text-sm font-semibold">Setup</h3>
                <dl class="divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm dark:divide-slate-800 dark:border-slate-800">
                    <div class="flex justify-between gap-4 px-3 py-2">
                        <dt class="text-slate-500 dark:text-slate-400">Budget</dt>
                        <dd class="text-right text-slate-900 dark:text-white">{{ $ad->budgetLabel() ?? '—' }}{{ !empty($setup['budget_level']) ? ' (' . $setup['budget_level'] . ')' : '' }}</dd>
                    </div>
                    <div class="flex justify-between gap-4 px-3 py-2">
                        <dt class="text-slate-500 dark:text-slate-400">Bid strategy</dt>
                        <dd class="text-right text-slate-900 dark:text-white">{{ \App\Models\Social\SocialAd::bidLabel($ad->bid_strategy) ?? '—' }}</dd>
                    </div>
                    @if(!empty($setup['optimization_goal']))
                        <div class="flex justify-between gap-4 px-3 py-2">
                            <dt class="text-slate-500 dark:text-slate-400">Optimized for</dt>
                            <dd class="text-right text-slate-900 dark:text-white">{{ ucfirst(strtolower(str_replace('_', ' ', $setup['optimization_goal']))) }}</dd>
                        </div>
                    @endif
                    <div class="flex justify-between gap-4 px-3 py-2">
                        <dt class="text-slate-500 dark:text-slate-400">Runs</dt>
                        <dd class="text-right text-slate-900 dark:text-white">
                            {{ $ad->started_at?->format('j M Y') ?? '?' }} → {{ $ad->ended_at?->format('j M Y') ?? 'no end date' }}
                        </dd>
                    </div>
                    @foreach($setup['targeting'] ?? [] as $label => $value)
                        <div class="flex justify-between gap-4 px-3 py-2">
                            <dt class="shrink-0 text-slate-500 dark:text-slate-400">{{ $label }}</dt>
                            <dd class="text-right text-slate-900 dark:text-white">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
                @if(empty($setup['targeting']))
                    <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">Targeting appears after the next fetch.</p>
                @endif
            </section>
        </div>
    </div>
</x-ui.modal>
