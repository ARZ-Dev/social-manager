{{-- Change vs the previous period, e.g. "+12.5%". Renders nothing without a comparison.
     inverse: for numbers where less is better (unfollows), a rise shows red. --}}
@props(['value', 'inverse' => false])
@if(!is_null($value))
    @php $good = $inverse ? $value <= 0 : $value >= 0; @endphp
    <span {{ $attributes->class([
        'inline-flex items-center gap-0.5 text-xs font-semibold tabular-nums',
        'text-emerald-600 dark:text-emerald-400' => $good,
        'text-red-600 dark:text-red-400' => !$good,
    ]) }}>
        <x-icon :name="$value >= 0 ? 'trending-up' : 'trending-down'" class="size-3.5" />
        {{ $value > 0 ? '+' : '' }}{{ rtrim(rtrim(number_format($value, 1), '0'), '.') }}%
    </span>
@endif
