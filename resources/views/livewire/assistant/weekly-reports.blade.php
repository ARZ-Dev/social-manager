<div>
    <x-ui.page-header title="Weekly reports" subtitle="What happened last week, what worked and what to try next.">
        @if($companies->isNotEmpty())
            <x-slot:actions>
                <label for="reports-company" class="sr-only">Company</label>
                <select id="reports-company" wire:model.live="company" class="select w-auto">
                    @foreach($companies as $c)
                        <option value="{{ $c->id }}">{{ $c->name }}</option>
                    @endforeach
                </select>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @if(!$currentCompany)
        <div class="card">
            <x-ui.empty icon="building-off" title="You're not assigned to a company">
                Reports are about a company's accounts. Ask an administrator to add you to one.
            </x-ui.empty>
        </div>
    @elseif(!$configured && $reports->isEmpty())
        <div class="card">
            <x-ui.empty icon="key" title="The assistant isn't set up yet">
                An administrator needs to add an Anthropic API key (ANTHROPIC_API_KEY) to the app's .env file.
            </x-ui.empty>
        </div>
    @elseif(!$hasAccounts && $reports->isEmpty())
        <div class="card">
            <x-ui.empty icon="plug-connected" title="No accounts linked yet">
                Link {{ $currentCompany->name }}'s accounts and fetch their data first.
                <x-slot:action><a href="{{ route('social') }}" wire:navigate class="btn btn-primary">Go to Social Media</a></x-slot:action>
            </x-ui.empty>
        </div>
    @else
        @if($blocked)
            <div class="alert alert-info mb-6" role="status">{{ $blocked }}</div>
        @elseif($configured && $hasAccounts && $lastWeekMissing)
            <div class="card mb-6 flex flex-wrap items-center justify-between gap-4 p-5">
                <div class="min-w-0">
                    <h2 class="card-title">{{ $lastWeekLabel }}</h2>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                        @if($behind)
                            {{ $behind }} {{ str('account')->plural($behind) }} {{ $behind === 1 ? "hasn't" : "haven't" }} been fetched since this week ended.
                            <a href="{{ route('social', ['company' => $currentCompany->id]) }}" wire:navigate class="link">Fetch data first</a> for a complete report.
                        @else
                            There's no report for this week yet.
                        @endif
                    </p>
                </div>
                <button type="button" wire:click="generate" wire:loading.attr="disabled" @class(['btn', 'btn-primary' => !$behind, 'btn-secondary' => $behind])>
                    <x-icon name="sparkles" class="size-4" /> Generate now
                </button>
            </div>
        @endif

        @if($current)
            <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-[14rem_minmax(0,1fr)]">
                <nav class="card order-last lg:order-first" aria-label="Reports by week">
                    <h2 class="card-title border-b border-slate-200 px-4 py-3 dark:border-slate-800">Weeks</h2>
                    <ul class="max-h-80 overflow-y-auto p-2 scrollbar-thin lg:max-h-[34rem]">
                        @foreach($reports as $r)
                            <li wire:key="week-{{ $r->id }}">
                                <button type="button" wire:click="open({{ $r->id }})" @if($r->is($current)) aria-current="true" @endif
                                    @class([
                                        'w-full rounded-lg px-3 py-2 text-left text-sm transition-colors',
                                        'bg-brand-50 font-medium text-brand-700 dark:bg-brand-500/10 dark:text-brand-300' => $r->is($current),
                                        'hover:bg-slate-100 dark:hover:bg-slate-800' => !$r->is($current),
                                    ])>{{ $r->weekLabel() }}</button>
                            </li>
                        @endforeach
                    </ul>
                </nav>

                <article class="card" wire:key="report-{{ $current->id }}" @if($pending) wire:poll.2s @endif>
                    <div class="card-header">
                        <h2 class="card-title">{{ $current->weekLabel() }}</h2>
                        @if($configured && !$blocked && !$pending && $current->answer)
                            <button type="button" wire:click="generate({{ $current->id }})" wire:loading.attr="disabled" class="btn btn-secondary btn-sm">
                                <x-icon name="refresh" class="size-4" /> Generate again
                            </button>
                        @endif
                    </div>
                    <div class="space-y-5 p-5" aria-live="polite">
                        @if($pending)
                            {{-- The first page to show a queued report asks the server to write it, then polls. --}}
                            <div @if($current->status === 'queued') wire:key="start-{{ $current->updated_at->timestamp }}" x-data="{ lost: false }"
                                    x-init="fetch(@js(route('reports.write', $current)), { method: 'POST', headers: { 'X-CSRF-TOKEN': @js(csrf_token()), Accept: 'application/json' } })
                                        .then((r) => lost = !r.ok).catch(() => {})"
                                @else wire:key="wait" x-data="{ lost: false }" @endif
                                class="flex items-center gap-3 text-sm text-slate-500 dark:text-slate-400" role="status">
                                <span x-show="!lost" class="size-4 shrink-0 animate-spin rounded-full border-2 border-slate-200 border-t-brand-600 dark:border-slate-700 dark:border-t-brand-400"></span>
                                <span x-show="!lost">Writing the report. This can take a minute.</span>
                                <span x-show="lost" x-cloak>The report couldn't be started. Reload the page to try again.</span>
                            </div>
                        @elseif($current->status !== 'done')
                            <div class="alert alert-danger flex flex-wrap items-center justify-between gap-3">
                                <span>{{ $current->error ?? 'The report never arrived. Try again.' }}</span>
                                @if($configured && !$blocked && !$current->answer)
                                    <button type="button" wire:click="generate({{ $current->id }})" class="btn btn-secondary btn-sm">
                                        <x-icon name="refresh" class="size-4" /> Try again
                                    </button>
                                @endif
                            </div>
                        @endif

                        @if($current->answer)
                            @if($tiles)
                                <dl class="grid grid-cols-2 gap-4 sm:grid-cols-3">
                                    @foreach($tiles as $t)
                                        <div>
                                            <dt class="text-xs text-slate-500 dark:text-slate-400">{{ $t['label'] }}</dt>
                                            <dd class="mt-0.5 text-lg font-semibold tabular-nums">{{ $t['value'] }}
                                                @if($t['change'] !== null)
                                                    <span class="block whitespace-nowrap text-xs font-normal text-slate-500 dark:text-slate-400">{{ ($t['change'] > 0 ? '+' : '') . $t['change'] }}% vs week before</span>
                                                @endif
                                            </dd>
                                        </div>
                                    @endforeach
                                </dl>
                            @endif
                            <div class="answer max-w-prose break-words">{!! $current->answerHtml() !!}</div>
                            <p class="border-t border-slate-100 pt-2.5 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
                                Written by AI, so check important figures.
                                @if($current->data_fetched_at) Data fetched {{ $current->data_fetched_at->format('j M Y') }}. @endif
                                @if(!($current->figures['complete']['week'] ?? true)) The stored data doesn't cover the whole week. @endif
                            </p>
                        @endif
                    </div>
                </article>
            </div>
        @elseif(!$lastWeekMissing || !$configured || !$hasAccounts || $blocked)
            <div class="card"><x-ui.empty icon="file-text" title="No reports yet" /></div>
        @endif
    @endif
</div>
