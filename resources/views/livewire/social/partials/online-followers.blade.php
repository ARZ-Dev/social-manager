{{-- When an Instagram account's followers are online, by hour. Expects $acc and $onlineFollowers. --}}
@php
    $hours = $onlineFollowers[$acc->id] ?? collect();
    $peak = $hours->max() ?: 1;
    $best = $hours->sortDesc()->take(3)->keys()->sort()->values();
@endphp
@if($hours->isNotEmpty())
    <div class="border-t border-slate-100 p-5 dark:border-slate-800">
        <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
            <h3 class="text-sm font-semibold">When followers are online</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400">
                Best hours: <span class="font-medium text-slate-700 dark:text-slate-200">{{ $best->map(fn ($h) => sprintf('%02d:00', $h))->join(', ') }}</span>
                · average over the last 30 days, Meta's Pacific time
            </p>
        </div>
        <div class="flex h-28 items-end gap-0.5" role="img" aria-label="Followers online by hour; most at {{ $best->map(fn ($h) => sprintf('%02d:00', $h))->join(', ') }}">
            @for($h = 0; $h < 24; $h++)
                @php $v = $hours[$h] ?? 0; @endphp
                <div class="flex h-full flex-1 flex-col items-center justify-end" title="{{ sprintf('%02d:00', $h) }} · {{ number_format($v) }} followers online">
                    <span @class(['w-full rounded-t-sm', 'bg-[#E1306C]' => $best->contains($h), 'bg-[#E1306C]/35' => !$best->contains($h)]) style="height: {{ max(2, round($v / $peak * 100)) }}%"></span>
                </div>
            @endfor
        </div>
        <div class="mt-1 flex justify-between text-[10px] tabular-nums text-slate-400">
            <span>00:00</span><span>06:00</span><span>12:00</span><span>18:00</span><span>23:00</span>
        </div>
    </div>
@endif
