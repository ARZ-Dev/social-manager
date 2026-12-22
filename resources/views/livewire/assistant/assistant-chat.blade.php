<div>
    <x-ui.page-header title="Assistant" subtitle="Ask about your posts, audience, ads and response times in plain words.">
        <x-slot:actions>
            @if($companies->isNotEmpty())
                <label for="assistant-company" class="sr-only">Company</label>
                <select id="assistant-company" wire:model.live="company" class="select w-auto">
                    @foreach($companies as $c)
                        <option value="{{ $c->id }}">{{ $c->name }}</option>
                    @endforeach
                </select>
            @endif
            @if($questions->isNotEmpty())
                <button type="button" wire:click="newChat" class="btn btn-secondary">
                    <x-icon name="plus" class="size-4" /> New chat
                </button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    @if(!$currentCompany)
        <div class="card">
            <x-ui.empty icon="building-off" title="You're not assigned to a company">
                The assistant answers questions about a company's accounts. Ask an administrator to add you to one.
            </x-ui.empty>
        </div>
    @elseif(!$configured)
        <div class="card">
            <x-ui.empty icon="key" title="The assistant isn't set up yet">
                An administrator needs to add an Anthropic API key (ANTHROPIC_API_KEY) to the app's .env file.
            </x-ui.empty>
        </div>
    @elseif(!$hasAccounts)
        <div class="card">
            <x-ui.empty icon="plug-connected" title="No accounts linked yet">
                Link {{ $currentCompany->name }}'s accounts and fetch their data first.
                <x-slot:action><a href="{{ route('social') }}" wire:navigate class="btn btn-primary">Go to Social Media</a></x-slot:action>
            </x-ui.empty>
        </div>
    @else
        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-[16rem_minmax(0,1fr)]">
            {{-- Earlier conversations --}}
            <aside class="card order-last lg:order-first" aria-label="Your conversations">
                <h2 class="card-title border-b border-slate-200 px-4 py-3 dark:border-slate-800">Your conversations</h2>
                <ul class="max-h-80 overflow-y-auto p-2 scrollbar-thin lg:max-h-[34rem]">
                    @forelse($conversations as $c)
                        @php $active = $c->id === (int) $conversation; @endphp
                        <li wire:key="chat-{{ $c->id }}" class="flex items-center gap-1">
                            <button type="button" wire:click="open({{ $c->id }})" @if($active) aria-current="true" @endif title="{{ $c->title }}"
                                @class([
                                    'min-w-0 flex-1 rounded-lg px-3 py-2 text-left text-sm transition-colors',
                                    'bg-brand-50 font-medium text-brand-700 dark:bg-brand-500/10 dark:text-brand-300' => $active,
                                    'hover:bg-slate-100 dark:hover:bg-slate-800' => !$active,
                                ])>
                                <span class="block truncate">{{ $c->title }}</span>
                                <span class="block text-xs font-normal text-slate-500 dark:text-slate-400">{{ $c->updated_at->diffForHumans() }}</span>
                            </button>
                            <button type="button" class="btn btn-ghost btn-icon btn-sm shrink-0" aria-label="Delete “{{ $c->title }}”"
                                x-on:click="$dispatch('confirm', {
                                    title: 'Delete this conversation?',
                                    text: @js($c->title),
                                    confirm: 'Delete',
                                    onConfirm: () => $wire.delete({{ $c->id }})
                                })">
                                <x-icon name="trash" class="size-4" />
                            </button>
                        </li>
                    @empty
                        <li class="px-3 py-4 text-sm text-slate-500 dark:text-slate-400">Your questions will be kept here. Only you can see them.</li>
                    @endforelse
                </ul>
            </aside>

            <section class="card flex min-h-[30rem] flex-col" aria-label="Conversation" @if($pending) wire:poll.2s @endif>
                <div class="flex-1 space-y-6 p-5" aria-live="polite">
                    @forelse($questions as $q)
                        <div wire:key="q-{{ $q->id }}" class="space-y-4">
                            <div class="flex justify-end">
                                <p class="max-w-[85%] whitespace-pre-line break-words rounded-2xl rounded-br-md bg-brand-600 px-4 py-2.5 text-sm text-white dark:bg-brand-500 dark:text-slate-950">{{ $q->question }}</p>
                            </div>

                            @if($q->status === 'done')
                                <div class="answer break-words">{!! $q->answerHtml() !!}</div>
                                @if($q->sources)
                                    <p class="border-t border-slate-100 pt-2.5 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
                                        Based on: {{ collect($q->sources)->map(fn ($s) => $s['label'] . ($s['period'] ? ' (' . $s['period'] . ')' : ''))->join(' · ') }}.
                                        @if($q->data_fetched_at)
                                            <span title="{{ $q->data_fetched_at->format('d M Y H:i') }}">Data fetched {{ $q->data_fetched_at->format('j M Y') }}.</span>
                                        @endif
                                    </p>
                                @endif
                            @elseif($q->isPending() && !$q->isStale())
                                {{-- The first page to show a queued question asks the server to answer it, then polls. --}}
                                <div @if($q->status === 'queued') wire:key="start-{{ $q->id }}" x-data="{ lost: false }"
                                        x-init="fetch(@js(route('assistant.answer', $q)), { method: 'POST', headers: { 'X-CSRF-TOKEN': @js(csrf_token()), Accept: 'application/json' } })
                                            .then((r) => lost = !r.ok).catch(() => {})"
                                    @else wire:key="wait-{{ $q->id }}" x-data="{ lost: false }" @endif
                                    class="flex items-center gap-3 text-sm text-slate-500 dark:text-slate-400" role="status">
                                    <span x-show="!lost" class="size-4 shrink-0 animate-spin rounded-full border-2 border-slate-200 border-t-brand-600 dark:border-slate-700 dark:border-t-brand-400"></span>
                                    <span x-show="!lost">{{ $q->step ? 'Looking up: ' . lcfirst($q->step) . '…' : ($q->input_tokens ? 'Writing the answer…' : 'Thinking…') }}</span>
                                    <span x-show="lost" x-cloak>The question couldn't be sent. Reload the page to try again.</span>
                                </div>
                            @else
                                <div class="alert alert-danger flex flex-wrap items-center justify-between gap-3">
                                    <span>{{ $q->error ?? 'The answer never arrived. Try again.' }}</span>
                                    @if(!$blocked)
                                        <button type="button" wire:click="retry({{ $q->id }})" class="btn btn-secondary btn-sm">
                                            <x-icon name="refresh" class="size-4" /> Try again
                                        </button>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @empty
                        <x-ui.empty icon="sparkles" :title="'What do you want to know about ' . $currentCompany->name . '?'">
                            Answers use the data from your last fetch.
                            <x-slot:action>
                                <div class="flex max-w-2xl flex-wrap justify-center gap-2">
                                    @foreach($blocked ? [] : $suggestions as $s)
                                        <button type="button" wire:click="ask(@js($s))" wire:loading.attr="disabled" class="btn btn-secondary btn-sm h-auto whitespace-normal py-1.5 text-left">{{ $s }}</button>
                                    @endforeach
                                </div>
                            </x-slot:action>
                        </x-ui.empty>
                    @endforelse
                    @if($last = $questions->last())
                        <div wire:key="end-{{ $last->id }}-{{ $last->status }}" x-data x-init="$nextTick(() => $el.scrollIntoView({ block: 'nearest' }))"></div>
                    @endif
                </div>

                @if($blocked)
                    <p class="border-t border-slate-200 p-5 text-sm text-slate-500 dark:border-slate-800 dark:text-slate-400" role="status">{{ $blocked }}</p>
                @else
                <form wire:submit="ask" class="border-t border-slate-200 p-4 dark:border-slate-800">
                    <label for="assistant-question" class="sr-only">Your question</label>
                    <div class="flex items-end gap-2">
                        <textarea id="assistant-question" wire:model="question" rows="2" maxlength="{{ config('assistant.max_question') }}"
                            @class(['textarea min-h-0 resize-none', 'input-error' => $errors->has('question')]) placeholder="Ask a question"
                            x-on:keydown.enter="if (!$event.shiftKey && !$event.isComposing) { $event.preventDefault(); $el.form.requestSubmit(); }"></textarea>
                        <button type="submit" class="btn btn-primary" @disabled($pending) wire:loading.attr="disabled" wire:target="ask">
                            <x-icon name="send" class="size-4" /> Ask
                        </button>
                    </div>
                    @error('question') <p class="field-error">{{ $message }}</p> @enderror
                    <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">
                        AI can make mistakes, so check important figures. Your question and the figures it needs are sent to Anthropic; customers' messages and leads are not.
                    </p>
                </form>
                @endif
            </section>
        </div>
    @endif
</div>
