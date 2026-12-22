<div>
    <x-ui.page-header title="AI usage" subtitle="What questions and weekly reports cost, per company and month.">
        <x-slot:actions>
            <label for="usage-month" class="sr-only">Month</label>
            <select id="usage-month" wire:model.live="month" class="select w-auto">
                @foreach($months as $i => $m)
                    <option value="{{ $i ? $m->format('Y-m') : '' }}">{{ $m->format('F Y') }}</option>
                @endforeach
            </select>
        </x-slot:actions>
    </x-ui.page-header>

    <section class="card mb-6 overflow-hidden" aria-labelledby="usage-companies">
        <div class="card-header">
            <h2 class="card-title" id="usage-companies">{{ $canEdit ? 'Companies' : 'Your company' }}</h2>
            <p class="text-sm text-slate-500 dark:text-slate-400">Total <span class="font-semibold tabular-nums text-slate-900 dark:text-white">${{ number_format($total, 2) }}</span></p>
        </div>
        <div class="overflow-x-auto">
            <table class="table">
                <thead>
                    <tr>
                        <th>Company</th>
                        <th>Assistant</th>
                        <th>Spent</th>
                        <th class="!text-right">Questions</th>
                        <th class="!text-right">Reports</th>
                        <th>Limit per month</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($rows as $row)
                        @php $c = $row['company']; @endphp
                        <tr wire:key="usage-{{ $c->id }}">
                            <td class="font-medium text-slate-900 dark:text-white">{{ $c->name }}</td>
                            <td>
                                @if($canEdit)
                                    <label class="flex items-center gap-2 text-sm">
                                        <input type="checkbox" class="checkbox" wire:click="toggle({{ $c->id }})" @checked($c->ai_enabled) wire:key="switch-{{ $c->id }}-{{ (int) $c->ai_enabled }}" aria-label="AI assistant for {{ $c->name }}">
                                        {{ $c->ai_enabled ? 'On' : 'Off' }}
                                    </label>
                                @else
                                    <span @class(['badge', 'badge-green' => $c->ai_enabled, 'badge-gray' => !$c->ai_enabled])>{{ $c->ai_enabled ? 'On' : 'Off' }}</span>
                                @endif
                            </td>
                            <td>
                                <span class="tabular-nums">${{ number_format($row['cost'], 2) }}</span>
                                <span class="text-xs text-slate-500 dark:text-slate-400">of ${{ number_format($row['limit'], 2) }}</span>
                                <div class="mt-1.5 h-1.5 w-32 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800" aria-hidden="true">
                                    <div @class(['h-full rounded-full', 'bg-red-600' => $row['percent'] >= 100, 'bg-amber-500' => $row['percent'] >= 80 && $row['percent'] < 100, 'bg-brand-600 dark:bg-brand-500' => $row['percent'] < 80]) style="width: {{ $row['percent'] }}%"></div>
                                </div>
                            </td>
                            <td class="text-right tabular-nums">{{ number_format($row['questions']) }}</td>
                            <td class="text-right tabular-nums">{{ number_format($row['reports']) }}</td>
                            <td>
                                @if($canEdit)
                                    <form wire:submit="saveLimit({{ $c->id }})" class="flex items-center gap-2">
                                        <span class="text-slate-500 dark:text-slate-400" aria-hidden="true">$</span>
                                        <input type="number" min="0" step="0.01" wire:model="limits.{{ $c->id }}" aria-label="Monthly limit for {{ $c->name }} in US dollars"
                                            placeholder="{{ number_format($defaultLimit, 2) }}" @class(['input w-24', 'input-error' => $errors->has('limits.' . $c->id)])>
                                        <button type="submit" class="btn btn-secondary btn-sm">Save</button>
                                    </form>
                                    @error('limits.' . $c->id) <p class="field-error">{{ $message }}</p> @enderror
                                @else
                                    <span class="tabular-nums">${{ number_format($row['limit'], 2) }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="border-t border-slate-200 p-4 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
            Worked out from Anthropic's token prices, so your invoice can differ a little. Limits are checked before each answer; the last one can go slightly over.
            @if($canEdit) Leave a limit empty for the default of ${{ number_format($defaultLimit, 2) }}. @endif
        </p>
    </section>

    <section class="card overflow-hidden" aria-labelledby="usage-log">
        <div class="card-header"><h2 class="card-title" id="usage-log">Log for {{ $currentMonth->format('F Y') }}</h2></div>
        @if($log->isEmpty())
            <x-ui.empty icon="coin" title="Nothing used this month">Questions and reports appear here with their cost.</x-ui.empty>
        @else
            <div class="overflow-x-auto">
                <table class="table">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>What</th>
                            <th>Asked by</th>
                            @if($canEdit) <th>Company</th> @endif
                            <th>Model</th>
                            <th class="!text-right">Tokens in / out</th>
                            <th class="!text-right">Cost</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($log as $u)
                            <tr wire:key="log-{{ $u->id }}">
                                <td class="whitespace-nowrap">{{ $u->created_at->format('j M, H:i') }}</td>
                                <td class="whitespace-nowrap">{{ \App\Models\Assistant\AssistantUsage::KINDS[$u->kind] ?? $u->kind }}</td>
                                <td>{{ $u->user ? trim($u->user->first_name . ' ' . $u->user->last_name) : ($u->kind === 'report' ? 'Automatic' : 'Deleted user') }}</td>
                                @if($canEdit) <td>{{ $u->company?->name ?? '—' }}</td> @endif
                                <td class="whitespace-nowrap">{{ $u->model }}</td>
                                <td class="whitespace-nowrap text-right tabular-nums">{{ number_format($u->input_tokens) }} / {{ number_format($u->output_tokens) }}</td>
                                <td class="text-right tabular-nums">${{ number_format($u->cost, 3) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($log->hasPages())
                <div class="border-t border-slate-200 p-4 dark:border-slate-800">{{ $log->links() }}</div>
            @endif
        @endif
    </section>
</div>
