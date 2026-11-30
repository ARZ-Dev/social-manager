@php
    $money = fn ($v) => ($currency ? $currency . ' ' : '') . number_format((float) $v, 2);
    $dec = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.') ?: '0';
    $pct = fn ($part, $whole) => $whole ? number_format($part / $whole * 100, 2) . '%' : '—';
    $spend = (float) $adTotals->spend;
    $impr = (int) $adTotals->impressions;
    $reach = (int) $adTotals->reach;
    $clicks = (int) $adTotals->clicks;
    $r = $adResults;
    $plays = (float) $r['video_plays'];

    // group => [[label, value, icon, note], ...]; groups with nothing to show are left out.
    $kpiGroups = [
        'Performance' => [
            ['Spend', $money($spend), 'cash', null],
            ['Impressions', $fmt($impr), 'eye', 'CPM ' . ($impr ? $money($spend / $impr * 1000) : '—')],
            ['Reach', $fmt($reach), 'users', $reach ? 'Frequency ' . number_format($impr / $reach, 2) . ' per person' : null],
            ['Clicks', $fmt($clicks), 'click', 'CTR ' . $pct($clicks, $impr) . ' · CPC ' . ($clicks ? $money($spend / $clicks) : '—')],
        ],
        'Results' => collect(\App\Models\Social\SocialAd::META_RESULTS)
            ->filter(fn ($label, $key) => $r[$key] > 0)
            ->map(fn ($label, $key) => [$label, $fmt($r[$key]), ['messages' => 'messages', 'leads' => 'forms', 'purchases' => 'shopping-cart', 'add_to_cart' => 'shopping-cart-plus', 'landing_page_views' => 'browser', 'link_clicks' => 'link'][$key], $adCosts[$key] !== null ? $money($adCosts[$key]) . ' each' : null])
            ->when($r['purchase_value'] > 0, fn ($c) => $c->push(['Purchase value', $money($r['purchase_value']), 'wallet', $purchaseSpend > 0 ? 'Return on ad spend ' . number_format($r['purchase_value'] / $purchaseSpend, 2) . '×' : null]))
            ->values()->all(),
        'Video' => $plays > 0 ? [
            ['3-second plays', $fmt($plays), 'player-play', null],
            ['ThruPlays', $fmt($r['thruplays']), 'player-track-next', 'Watched 15 s or to the end · ' . $pct($r['thruplays'], $plays)],
            ['Watched to the end', $pct($r['video_p100'], $plays), 'chart-arrows', '25% ' . $pct($r['video_p25'], $plays) . ' · 50% ' . $pct($r['video_p50'], $plays) . ' · 75% ' . $pct($r['video_p75'], $plays)],
            ['Average watch time', $r['video_avg_time'] !== null ? $dec($r['video_avg_time']) . ' s' : '—', 'clock', null],
        ] : [],
    ];
    $breakdownLabels = ['age_gender' => 'Age & gender', 'country' => 'Country', 'region' => 'Region', 'placement' => 'Placement', 'device' => 'Device', 'hour' => 'Hour'];
    $spendTotal = (float) $breakdownRows->sum('spend') ?: 1;
    $period = $adsSince ? 'From ' . \Illuminate\Support\Carbon::parse($adsSince)->format('j M Y') . ' to the last fetch' : 'Period of the last fetch';
    $accountStatus = [1 => ['Active', 'badge-green'], 2 => ['Disabled', 'badge-red'], 3 => ['Unsettled', 'badge-red'], 7 => ['Risk review', 'badge-yellow'],
        8 => ['Pending settlement', 'badge-yellow'], 9 => ['Grace period', 'badge-yellow'], 100 => ['Closing', 'badge-gray'], 101 => ['Closed', 'badge-gray']];
    $objectiveLabel = fn ($o) => $o ? \Illuminate\Support\Str::of($o)->replace(['OUTCOME_', '_'], ['', ' '])->lower()->ucfirst() : null;
    $mColors = ['#F59E0B', '#D97706', '#FBBF24'];
@endphp

@if($mixedCurrency)
    <div class="alert alert-warning mb-4">
        <x-icon name="alert-triangle" class="size-5 shrink-0" />
        <p>These ad accounts use different currencies, so totals mix them. Pick one ad account above for exact figures.</p>
    </div>
@endif

{{-- Ad accounts: spending, balance, limit, status --}}
@if($adAccountsInfo->contains(fn ($a) => isset($a->meta['amount_spent']) || isset($a->meta['account_status'])))
    <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        @foreach($adAccountsInfo as $acc)
            @php
                $m = $acc->meta ?? [];
                $cur = $m['currency'] ?? '';
                [$stLabel, $stClass] = $accountStatus[$m['account_status'] ?? 0] ?? [null, null];
                $cap = $m['spend_cap'] ?? null;
            @endphp
            <div class="card p-4" wire:key="adacc-{{ $acc->id }}">
                <div class="flex items-center gap-3">
                    @include('livewire.social.partials.avatar', ['acc' => $acc, 'size' => 'sm'])
                    <p class="min-w-0 flex-1 truncate text-sm font-medium text-slate-900 dark:text-white">{{ $acc->display_name }}</p>
                    @if($stLabel)<span class="badge {{ $stClass }}">{{ $stLabel }}</span>@endif
                </div>
                <dl class="mt-3 grid grid-cols-3 gap-2">
                    <div>
                        <dt class="text-xs text-slate-500 dark:text-slate-400">Amount spent</dt>
                        <dd class="font-semibold tabular-nums text-slate-900 dark:text-white">{{ isset($m['amount_spent']) ? number_format((float) $m['amount_spent'], 2) : '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500 dark:text-slate-400">Balance due</dt>
                        <dd class="font-semibold tabular-nums text-slate-900 dark:text-white">{{ isset($m['balance']) ? number_format((float) $m['balance'], 2) : '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500 dark:text-slate-400">Spending limit</dt>
                        <dd class="font-semibold tabular-nums text-slate-900 dark:text-white">{{ $cap ? number_format((float) $cap, 2) : 'None' }}</dd>
                    </div>
                </dl>
                @if($cap && isset($m['amount_spent']))
                    <div class="meter mt-3" title="{{ round($m['amount_spent'] / $cap * 100) }}% of the spending limit used"><span class="!bg-amber-500" style="width: {{ min(100, round($m['amount_spent'] / $cap * 100, 1)) }}%"></span></div>
                @endif
                <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">{{ $cur }}{{ $cap ? ' · amount spent counts toward the limit' : ' · amount spent since the account opened' }}</p>
            </div>
        @endforeach
    </div>
@endif

{{-- KPIs --}}
<p class="mb-3 text-xs text-slate-500 dark:text-slate-400">{{ $period }}{{ $selectedAccount ? ' · ' . $selectedAccount->display_name : '' }}</p>
<div class="mb-6 space-y-5">
    @foreach($kpiGroups as $group => $cards)
        @continue(empty($cards))
        <section aria-label="{{ $group }}">
            <h3 class="mb-2 text-[11px] font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500">{{ $group }}</h3>
            <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                @foreach($cards as [$label, $value, $icon, $note])
                    <div class="card p-4">
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">{{ $label }}</p>
                            <x-icon :name="$icon" class="size-4 shrink-0 text-slate-300 dark:text-slate-600" />
                        </div>
                        <p class="mt-1.5 break-words text-xl font-semibold tracking-tight text-slate-900 dark:text-white">{{ $value }}</p>
                        @if($note)
                            <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">{{ $note }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endforeach
</div>

{{-- Daily results --}}
<div class="card mb-6">
    <div class="card-header">
        <div>
            <h2 class="card-title">{{ $mTrend['label'] }} per day</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">Whole ad account, {{ lcfirst($period) }}</p>
        </div>
        <div class="segmented flex-wrap" role="group" aria-label="Metric">
            @foreach(\App\Livewire\Social\SocialMediaView::META_TREND_METRICS as $key => $label)
                <button type="button" wire:click="setMetaTrend('{{ $key }}')" aria-pressed="{{ $metaTrend === $key ? 'true' : 'false' }}">{{ $label }}</button>
            @endforeach
        </div>
    </div>
    <div class="card-body">
        @if(empty($mTrend['series']))
            <x-ui.empty icon="chart-line" title="No daily results yet" compact>They appear after the next fetch.</x-ui.empty>
        @else
            <div wire:ignore wire:key="mtrend-{{ md5(json_encode($mTrend)) }}" x-data="trendChart(@js($mTrend))">
                <div x-ref="canvas" class="h-[300px]" role="img" aria-label="{{ $mTrend['label'] }} per day"></div>
            </div>
            <ul class="mt-4 flex flex-wrap gap-x-6 gap-y-2 border-t border-slate-100 pt-4 dark:border-slate-800">
                @foreach($mTrend['series'] as $i => $s)
                    <li class="flex items-center gap-2 text-sm">
                        <svg class="h-2 w-6 shrink-0" viewBox="0 0 24 8" aria-hidden="true">
                            <line x1="0" y1="4" x2="24" y2="4" stroke="{{ $mColors[$i % count($mColors)] }}" stroke-width="2.5" stroke-dasharray="{{ [0, 6, 2][$i % 3] ?: 'none' }}" />
                        </svg>
                        <span class="text-slate-600 dark:text-slate-300">{{ $s['name'] }}</span>
                        <span class="font-semibold tabular-nums text-slate-900 dark:text-white">{{ $metaTrend === 'spend' ? $money($s['summary']) : number_format($s['summary']) }}</span>
                        <span class="text-xs text-slate-400">total</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>

{{-- Campaigns: budget, bidding, end date, results --}}
@if($adCampaigns->isNotEmpty())
    <div class="card mb-6 overflow-hidden">
        <div class="card-header">
            <div>
                <h2 class="card-title">Campaigns</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Budget and bidding as set now; spend and results over {{ lcfirst($period) }}</p>
            </div>
        </div>
        <div class="relative overflow-x-auto">
            <table class="table">
                <thead>
                    <tr>
                        <th>Campaign</th>
                        <th>Budget</th>
                        <th>Bidding</th>
                        <th>Ends</th>
                        <th class="!text-right">Spend</th>
                        <th class="!text-right">Results</th>
                        <th class="!text-right">Cost / result</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($adCampaigns as $c)
                        <tr wire:key="mc-{{ $loop->index }}">
                            <td class="max-w-xs">
                                <p class="flex items-center gap-2 truncate font-medium text-slate-900 dark:text-white">
                                    <span @class(['size-2 shrink-0 rounded-full', 'bg-emerald-500' => $c['active'], 'bg-slate-300 dark:bg-slate-600' => !$c['active']]) title="{{ $c['active'] ? 'Has active ads' : 'No active ads' }}"></span>
                                    <span class="truncate">{{ $c['name'] }}</span>
                                </p>
                                <p class="truncate pl-4 text-xs text-slate-500 dark:text-slate-400">{{ collect([$objectiveLabel($c['objective']), $c['ads'] . ' ' . str('ad')->plural($c['ads'])])->filter()->join(' · ') }}</p>
                            </td>
                            <td class="whitespace-nowrap">
                                @if($c['budget'])
                                    <span class="tabular-nums">{{ number_format($c['budget'], 2) }}</span>
                                    <span class="text-xs text-slate-500 dark:text-slate-400">{{ $c['budget_period'] === 'lifetime' ? 'total' : ($c['budget_period'] ? '/ day' : '') }}</span>
                                    <p class="text-xs text-slate-400">{{ $c['budget_level'] === 'campaign' ? 'Campaign budget' : 'Ad set budgets' }}</p>
                                @else
                                    <span class="text-slate-400">—</span>
                                @endif
                            </td>
                            <td class="text-sm">{{ $c['bid_strategies']->map(fn ($b) => \App\Models\Social\SocialAd::bidLabel($b))->join(', ') ?: '—' }}</td>
                            <td class="whitespace-nowrap text-sm">{{ $c['ends'] ? \Illuminate\Support\Carbon::parse($c['ends'])->format('j M Y') : 'No end date' }}</td>
                            <td class="text-right tabular-nums">{{ number_format($c['spend'], 2) }}</td>
                            <td class="text-right tabular-nums">
                                @if($c['results'])
                                    {{ number_format($c['results']) }}
                                    <p class="text-xs text-slate-400">{{ \App\Models\Social\SocialAd::META_RESULTS[$c['result_key']] }}</p>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="text-right tabular-nums">{{ $c['results'] ? number_format($c['spend'] / $c['results'], 2) : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif

{{-- Breakdown --}}
<div class="card mb-6 overflow-hidden">
    <div class="card-header">
        <div class="min-w-0">
            <h2 class="card-title">Results by audience and placement</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">
                @if($breakdownAdModel)
                    Ad: <span class="font-medium text-slate-700 dark:text-slate-300">{{ $breakdownAdModel->name }}</span> ·
                    <button type="button" class="link" wire:click="toggleAdBreakdown({{ $breakdownAdModel->id }})">show all ads</button>
                @else
                    All ads{{ $adsSince ? ', from ' . \Illuminate\Support\Carbon::parse($adsSince)->format('j M Y') . ' to the last fetch' : '' }}. Use <x-icon name="chart-pie" class="inline size-3.5 align-text-bottom" /> on an ad to see it alone.
                @endif
            </p>
        </div>
        <div class="segmented flex-wrap" role="group" aria-label="Breakdown">
            @foreach(array_keys(config('meta.ad_breakdowns')) as $name)
                <button type="button" wire:click="setBreakdown('{{ $name }}')" aria-pressed="{{ $breakdown === $name ? 'true' : 'false' }}">
                    {{ $breakdownLabels[$name] ?? \Illuminate\Support\Str::headline($name) }}
                </button>
            @endforeach
        </div>
    </div>
    @if($breakdownRows->isEmpty())
        <x-ui.empty icon="chart-pie" title="No breakdown yet" compact>It's filled in by the next fetch.</x-ui.empty>
    @else
        <div class="relative overflow-x-auto">
            <table class="table">
                <thead>
                    <tr>
                        <th>{{ $breakdown === 'hour' ? 'Hour (ad account time)' : 'Segment' }}</th>
                        <th class="w-1/4">Share of spend</th>
                        <th class="!text-right">Spend</th>
                        <th class="!text-right">Impressions</th>
                        @if($breakdownAdModel && $breakdown !== 'hour')<th class="!text-right">Reach</th>@endif
                        <th class="!text-right">Clicks</th>
                        <th class="!text-right">CTR</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($breakdownRows as $row)
                        @php $share = (float) $row->spend / $spendTotal * 100; @endphp
                        <tr>
                            <td class="whitespace-nowrap font-medium text-slate-900 dark:text-white">{{ \App\Models\Social\SocialAdBreakdown::label($breakdown, $row->segment) }}</td>
                            <td>
                                <div class="flex items-center gap-2">
                                    <div class="meter"><span class="!bg-amber-500" style="width: {{ round($share, 1) }}%"></span></div>
                                    <span class="w-10 shrink-0 text-right text-xs tabular-nums text-slate-500 dark:text-slate-400">{{ round($share) }}%</span>
                                </div>
                            </td>
                            <td class="text-right tabular-nums">{{ number_format((float) $row->spend, 2) }}</td>
                            <td class="text-right tabular-nums">{{ number_format((int) $row->impressions) }}</td>
                            @if($breakdownAdModel && $breakdown !== 'hour')<td class="text-right tabular-nums">{{ number_format((int) $row->reach) }}</td>@endif
                            <td class="text-right tabular-nums">{{ number_format((int) $row->clicks) }}</td>
                            <td class="text-right tabular-nums">{{ $row->impressions ? number_format($row->clicks / $row->impressions * 100, 2) . '%' : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @unless($breakdownAdModel)
            <p class="border-t border-slate-100 px-5 py-2.5 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
                Reach shows for one ad at a time: the same person can see several ads, so it can't be added up.{{ $breakdown === 'hour' ? ' Meta gives no reach by hour.' : '' }}
            </p>
        @endunless
    @endif
</div>

{{-- Ads --}}
<div class="card overflow-hidden">
    <div class="card-header">
        <div>
            <h2 class="card-title">Ads and boosted posts</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">{{ (int) $adTotals->total }} {{ str('ad')->plural((int) $adTotals->total) }}, {{ (int) $adTotals->active }} active</p>
        </div>
        <div class="flex items-center gap-2">
            <label for="ad-sort" class="text-xs text-slate-500 dark:text-slate-400">Sort by</label>
            <select id="ad-sort" wire:model.live="adSort" class="select w-auto py-1.5">
                <option value="spend">Highest spend</option>
                <option value="reach">Most reach</option>
                <option value="clicks">Most clicks</option>
                <option value="newest">Newest</option>
            </select>
        </div>
    </div>
    @if($ads->isEmpty())
        <x-ui.empty icon="speakerphone" title="No ads in this period">Ads and boosts from the linked ad accounts appear after a fetch.</x-ui.empty>
    @else
        <div class="relative overflow-x-auto">
            <table class="table">
                <thead>
                    <tr>
                        <th>Ad</th>
                        <th>Status</th>
                        <th class="!text-right">Spend</th>
                        <th class="!text-right">Reach</th>
                        <th class="!text-right">Clicks</th>
                        <th class="!text-right">CTR</th>
                        <th class="!text-right">Results</th>
                        <th class="!text-right">Cost / result</th>
                        <th><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($ads as $ad)
                        @php
                            $on = $breakdownAd === $ad->id;
                            $main = $ad->mainResult();
                            $st = strtoupper($ad->effective_status ?? $ad->status ?? '');
                        @endphp
                        <tr wire:key="ad-{{ $ad->id }}" @class(['bg-brand-50/60 dark:bg-brand-500/5' => $on])>
                            <td class="max-w-xs">
                                <button type="button" wire:click="openAdDetail({{ $ad->id }})" class="flex max-w-full items-center gap-3 text-left">
                                    <span class="relative size-10 shrink-0 overflow-hidden rounded-lg bg-slate-100 dark:bg-slate-800">
                                        <x-icon name="photo" class="absolute inset-0 m-auto size-4 text-slate-300 dark:text-slate-600" />
                                        @if(!empty($ad->creative['image']))
                                            <img src="{{ $ad->creative['image'] }}" alt="" loading="lazy" class="relative size-full object-cover" onerror="this.remove()">
                                        @endif
                                    </span>
                                    <span class="min-w-0">
                                        <span class="block truncate font-medium text-slate-900 hover:underline dark:text-white">{{ $ad->name }}</span>
                                        <span class="block truncate text-xs text-slate-500 dark:text-slate-400">
                                            {{ collect([$ad->campaign_name, $objectiveLabel($ad->objective), $ad->started_at ? 'started ' . $ad->started_at->format('j M') : null])->filter()->join(' · ') }}
                                        </span>
                                    </span>
                                </button>
                            </td>
                            <td>
                                <span @class(['badge', 'badge-green' => $st === 'ACTIVE', 'badge-yellow' => in_array($st, ['PENDING_REVIEW', 'IN_PROCESS', 'WITH_ISSUES']), 'badge-red' => in_array($st, ['DISAPPROVED']), 'badge-gray' => !in_array($st, ['ACTIVE', 'PENDING_REVIEW', 'IN_PROCESS', 'WITH_ISSUES', 'DISAPPROVED'])])>
                                    {{ ucfirst(strtolower(str_replace('_', ' ', $st ?: 'unknown'))) }}
                                </span>
                            </td>
                            <td class="whitespace-nowrap text-right tabular-nums">{{ number_format((float) $ad->spend, 2) }} <span class="text-xs text-slate-400">{{ $ad->account->meta['currency'] ?? '' }}</span></td>
                            <td class="text-right tabular-nums">{{ number_format($ad->reach) }}</td>
                            <td class="text-right tabular-nums">{{ number_format($ad->clicks) }}</td>
                            <td class="text-right tabular-nums">{{ $ad->impressions ? number_format($ad->clicks / $ad->impressions * 100, 2) . '%' : '—' }}</td>
                            <td class="text-right tabular-nums">
                                @if($main)
                                    {{ number_format($main['value']) }}
                                    <p class="whitespace-nowrap text-xs text-slate-400">{{ $main['label'] }}</p>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="text-right tabular-nums">{{ $main && $main['value'] ? number_format((float) $ad->spend / $main['value'], 2) : '—' }}</td>
                            <td class="whitespace-nowrap text-right">
                                <button type="button" wire:click="openAdDetail({{ $ad->id }})" class="btn btn-ghost btn-icon btn-sm" title="Ad details" aria-label="Details of {{ $ad->name }}">
                                    <x-icon name="info-circle" class="size-4" />
                                </button>
                                <button type="button" wire:click="toggleAdBreakdown({{ $ad->id }})" aria-pressed="{{ $on ? 'true' : 'false' }}"
                                    @class(['btn btn-icon btn-sm', 'btn-primary' => $on, 'btn-ghost' => !$on]) title="Breakdown for this ad" aria-label="Breakdown for {{ $ad->name }}">
                                    <x-icon name="chart-pie" class="size-4" />
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($ads->hasPages())
            <div class="border-t border-slate-200 p-4 dark:border-slate-800">{{ $ads->links() }}</div>
        @endif
    @endif
</div>

{{-- Lead form entries --}}
@if($leadsOn)
    <div class="card mt-6 overflow-hidden">
        <div class="card-header">
            <div>
                <h2 class="card-title">Lead form entries</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ number_format($leadTotal) }} {{ str('entry')->plural($leadTotal) }} on the company's Facebook Pages, {{ lcfirst($period) }}{{ $leadTotal > $leadList->count() ? ' · latest ' . $leadList->count() . ' shown' : '' }}</p>
            </div>
        </div>
        @if($leadList->isEmpty())
            <x-ui.empty icon="forms" title="No lead form entries" compact>
                @if(config('meta.leads'))
                    Entries from lead ads and Page forms appear after the next fetch of the Facebook Pages.
                @else
                    Reading lead entries is turned off (META_LEADS). Entries fetched before are kept.
                @endif
            </x-ui.empty>
        @else
            <div class="relative overflow-x-auto">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Received</th>
                            <th>Person</th>
                            <th>Answers</th>
                            <th>Form · ad</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($leadList as $lead)
                            <tr wire:key="lead-{{ $lead->id }}">
                                <td class="whitespace-nowrap text-sm">{{ $lead->submitted_at?->format('j M Y, H:i') }}</td>
                                <td class="whitespace-nowrap font-medium text-slate-900 dark:text-white">{{ $lead->person ?? '—' }}</td>
                                <td class="max-w-md">
                                    <dl class="space-y-0.5 text-xs">
                                        @foreach(collect($lead->fields)->except(['full_name', 'first_name', 'last_name', 'name'])->take(5) as $q => $a)
                                            <div class="flex gap-1.5"><dt class="shrink-0 text-slate-500 dark:text-slate-400">{{ \Illuminate\Support\Str::headline($q) }}:</dt><dd class="truncate text-slate-700 dark:text-slate-300">{{ $a }}</dd></div>
                                        @endforeach
                                    </dl>
                                </td>
                                <td class="max-w-xs text-xs">
                                    <p class="truncate text-slate-700 dark:text-slate-300">{{ $lead->form_name ?? 'Form' }}</p>
                                    <p class="truncate text-slate-500 dark:text-slate-400">{{ $lead->is_organic ? 'Organic (no ad)' : ($lead->ad_name ?? '') }}{{ $lead->campaign_name ? ' · ' . $lead->campaign_name : '' }}</p>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endif
