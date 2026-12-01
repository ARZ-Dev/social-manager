@php
    $kindNames = \App\Models\Social\SocialMention::KINDS;
    $igCount = $accounts->where('platform', 'instagram')->count();
    $mentionTotal = $mentionCounts->sum();
    $canEdit = auth()->user()->can('social-sync');
    $change = fn ($n) => $n === null ? null : (($n >= 0 ? '+' : '') . number_format($n));
@endphp

@if(!$listenAccount)
    <div class="card"><x-ui.empty icon="brand-instagram" title="No Instagram account">Mentions, competitors and hashtags come from a linked Instagram account.</x-ui.empty></div>
@else
    @if($igCount > 1 && !$selectedAccount)
        <p class="mb-4 text-xs text-slate-500 dark:text-slate-400">
            Competitors and hashtags of <span class="font-medium text-slate-700 dark:text-slate-300">{{ $listenAccount->display_name }}</span>. Pick another Instagram account above to see its own.
        </p>
    @endif

    {{-- Tagged and mentioned --}}
    <div class="card mb-6 overflow-hidden">
        <div class="card-header">
            <div>
                <h2 class="card-title">Tagged and mentioned</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Public posts where other accounts tagged or @mentioned {{ $selectedAccount ? $selectedAccount->display_name : 'the Instagram ' . str('account')->plural($igCount) }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                @if($mentionTotal)
                    <div class="segmented" role="group" aria-label="Kind">
                        <button type="button" wire:click="setMentionKind('')" aria-pressed="{{ $mentionKind ? 'false' : 'true' }}">All <span class="ml-1 tabular-nums text-slate-400">{{ number_format($mentionTotal) }}</span></button>
                        @foreach($kindNames as $key => $name)
                            @continue(!($mentionCounts[$key] ?? 0))
                            <button type="button" wire:click="setMentionKind('{{ $key }}')" aria-pressed="{{ $mentionKind === $key ? 'true' : 'false' }}">{{ $name }} <span class="ml-1 tabular-nums text-slate-400">{{ number_format($mentionCounts[$key]) }}</span></button>
                        @endforeach
                    </div>
                @endif
                @can('social-connect')
                    <button type="button" class="btn btn-secondary btn-sm" wire:click="openMetaWebhook" wire:loading.attr="disabled" wire:target="openMetaWebhook">
                        <span wire:loading wire:target="openMetaWebhook" class="size-4 animate-spin rounded-full border-2 border-brand-200 border-t-brand-600 dark:border-brand-500/30 dark:border-t-brand-300"></span>
                        <x-icon name="at" class="size-4" wire:loading.remove wire:target="openMetaWebhook" /> {{ $metaWebhookLastAt ? 'Mentions settings' : 'Set up @mentions' }}
                    </button>
                @endcan
            </div>
        </div>
        @if($mentions->isEmpty())
            <x-ui.empty icon="at" title="No tags or mentions yet" compact>
                Posts where you're tagged come with each fetch.
                @if(!$metaWebhookLastAt)
                    @mentions in captions and comments need Meta's mentions webhook: use <em>Set up @mentions</em>.
                @endif
            </x-ui.empty>
        @else
            <div class="grid gap-4 p-5 transition-opacity sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4" wire:loading.class="opacity-50" wire:target="setMentionKind">
                @foreach($mentions as $m)
                    <article class="flex flex-col overflow-hidden rounded-xl border border-slate-200 dark:border-slate-800" wire:key="men-{{ $m->id }}">
                        <a href="{{ $m->permalink }}" target="_blank" rel="noopener" @class(['relative block aspect-square bg-slate-100 dark:bg-slate-800', 'pointer-events-none' => !$m->permalink])>
                            <x-icon name="photo" class="absolute inset-0 m-auto size-8 text-slate-300 dark:text-slate-600" />
                            @if($m->media_url)
                                <img src="{{ $m->media_url }}" alt="" loading="lazy" class="relative size-full object-cover" onerror="this.remove()">
                            @endif
                            <span class="absolute left-2 top-2 rounded-full bg-white/90 px-2 py-0.5 text-[11px] font-medium text-slate-700 shadow-sm dark:bg-slate-900/80 dark:text-slate-200">{{ $kindNames[$m->kind] ?? $m->kind }}</span>
                        </a>
                        <div class="flex flex-1 flex-col p-3">
                            <p class="text-xs text-slate-500 dark:text-slate-400">
                                <span class="font-medium text-slate-700 dark:text-slate-300">{{ $m->username ? '@' . $m->username : 'Someone' }}</span> · {{ $m->posted_at?->format('j M Y') }}
                            </p>
                            <p class="mt-1 line-clamp-3 flex-1 text-sm text-slate-700 dark:text-slate-300">{{ $m->caption ?: '(no caption)' }}</p>
                            <p class="mt-2 flex gap-4 border-t border-slate-100 pt-2 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
                                <span class="flex items-center gap-1"><x-icon name="heart" class="size-3.5" /> {{ $fmt($m->like_count) }}</span>
                                <span class="flex items-center gap-1"><x-icon name="message-circle" class="size-3.5" /> {{ $fmt($m->comment_count) }}</span>
                                @if($igCount > 1 && !$selectedAccount)<span class="ml-auto truncate">{{ $m->account->display_name }}</span>@endif
                            </p>
                        </div>
                    </article>
                @endforeach
            </div>
            @if($mentions->hasPages())
                <div class="border-t border-slate-200 p-4 dark:border-slate-800">{{ $mentions->links() }}</div>
            @endif
        @endif
    </div>

    {{-- Competitors --}}
    <div class="card mb-6 overflow-hidden">
        <div class="card-header">
            <div>
                <h2 class="card-title">Competitors</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Public Instagram business and creator accounts, next to {{ $listenAccount->display_name }}. Averages are over their last {{ config('meta.competitor_posts') }} posts.</p>
            </div>
            @if($canEdit)
                <form wire:submit="addCompetitor" class="flex items-start gap-2">
                    <div>
                        <label for="competitor" class="sr-only">Instagram username</label>
                        <input id="competitor" type="text" wire:model="competitorName" wire:loading.attr="readonly" wire:target="addCompetitor" class="input w-56 py-1.5" placeholder="@username" autocomplete="off">
                        @error('competitorName')<p class="mt-1 max-w-56 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm" wire:loading.attr="disabled" wire:target="addCompetitor">
                        <span wire:loading wire:target="addCompetitor" class="size-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                        <x-icon name="plus" class="size-4" wire:loading.remove wire:target="addCompetitor" />
                        <span wire:loading.remove wire:target="addCompetitor">Add</span>
                        <span wire:loading wire:target="addCompetitor">Adding…</span>
                    </button>
                </form>
            @endif
        </div>
        @if($competitors->isEmpty())
            <x-ui.empty icon="trophy" title="No competitors yet" compact>
                Add a competitor's Instagram username to follow their followers, posting rhythm and engagement. Private and personal accounts can't be read.
            </x-ui.empty>
        @else
            <div class="relative overflow-x-auto">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Account</th>
                            <th class="!text-right">Followers</th>
                            <th class="!text-right">30-day change</th>
                            <th class="!text-right">Posts</th>
                            <th class="!text-right">Posts, last 30 days</th>
                            <th class="!text-right">Avg. likes</th>
                            <th class="!text-right">Avg. comments</th>
                            <th>Best recent post</th>
                            <th><span class="sr-only">Remove</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @if($ourStats)
                            <tr class="bg-brand-50/50 dark:bg-brand-500/5">
                                <td>
                                    <span class="flex items-center gap-3">
                                        @include('livewire.social.partials.avatar', ['acc' => $listenAccount, 'size' => 'sm'])
                                        <span><span class="font-medium text-slate-900 dark:text-white">{{ $listenAccount->display_name }}</span> <span class="badge badge-blue ml-1">You</span></span>
                                    </span>
                                </td>
                                <td class="text-right tabular-nums">{{ $ourStats['followers'] !== null ? number_format($ourStats['followers']) : '—' }}</td>
                                <td class="text-right tabular-nums">{{ $change($ourStats['follower_change']) ?? '—' }}</td>
                                <td class="text-right tabular-nums">{{ $ourStats['media_count'] !== null ? number_format($ourStats['media_count']) : '—' }}</td>
                                <td class="text-right tabular-nums">{{ number_format($ourStats['posts_30d']) }}</td>
                                <td class="text-right tabular-nums">{{ $ourStats['avg_likes'] !== null ? number_format($ourStats['avg_likes']) : '—' }}</td>
                                <td class="text-right tabular-nums">{{ $ourStats['avg_comments'] !== null ? number_format($ourStats['avg_comments']) : '—' }}</td>
                                <td></td>
                                <td></td>
                            </tr>
                        @endif
                        @foreach($competitors as $c)
                            @php
                                $st = $c->stats ?? [];
                                $top = $st['top'][0] ?? null;
                            @endphp
                            <tr wire:key="comp-{{ $c->id }}">
                                <td class="max-w-xs">
                                    <a href="https://www.instagram.com/{{ $c->username }}/" target="_blank" rel="noopener" class="flex items-center gap-3 hover:underline">
                                        <span class="relative size-8 shrink-0 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                                            <x-icon name="brand-instagram" class="absolute inset-0 m-auto size-4 text-slate-300 dark:text-slate-600" />
                                            @if($c->picture_url)<img src="{{ $c->picture_url }}" alt="" class="relative size-full object-cover" onerror="this.remove()">@endif
                                        </span>
                                        <span class="min-w-0">
                                            <span class="block truncate font-medium text-slate-900 dark:text-white">{{ $c->name ?: '@' . $c->username }}</span>
                                            <span class="block truncate text-xs text-slate-500 dark:text-slate-400">{{ '@' . $c->username }}</span>
                                        </span>
                                    </a>
                                    @if($c->error)
                                        <p class="mt-1 text-xs text-red-600 dark:text-red-400" title="{{ $c->error }}">{{ \Illuminate\Support\Str::limit($c->error, 90) }}</p>
                                    @elseif(!$c->fetched_at)
                                        <p class="mt-1 text-xs text-slate-400">Read at the next fetch</p>
                                    @endif
                                </td>
                                <td class="text-right tabular-nums">{{ $c->followers !== null ? number_format($c->followers) : '—' }}</td>
                                <td class="text-right tabular-nums" title="Since this app started following the account">{{ $change($c->followerChange(30)) ?? '—' }}</td>
                                <td class="text-right tabular-nums">{{ $c->media_count !== null ? number_format($c->media_count) : '—' }}</td>
                                <td class="text-right tabular-nums">{{ isset($st['posts_30d']) ? number_format($st['posts_30d']) : '—' }}</td>
                                <td class="text-right tabular-nums">{{ isset($st['avg_likes']) ? number_format($st['avg_likes']) : '—' }}</td>
                                <td class="text-right tabular-nums">{{ isset($st['avg_comments']) ? number_format($st['avg_comments']) : '—' }}</td>
                                <td class="max-w-[14rem]">
                                    @if($top)
                                        <a href="{{ $top['permalink'] }}" target="_blank" rel="noopener" class="flex items-center gap-2 hover:underline">
                                            <span class="relative size-9 shrink-0 overflow-hidden rounded bg-slate-100 dark:bg-slate-800">
                                                @if($top['image'])<img src="{{ $top['image'] }}" alt="" loading="lazy" class="size-full object-cover" onerror="this.remove()">@endif
                                            </span>
                                            <span class="min-w-0 text-xs">
                                                <span class="block truncate text-slate-700 dark:text-slate-300">{{ $top['caption'] ?: '(no caption)' }}</span>
                                                <span class="text-slate-500 dark:text-slate-400">{{ number_format($top['likes']) }} likes · {{ number_format($top['comments']) }} comments</span>
                                            </span>
                                        </a>
                                    @endif
                                </td>
                                <td class="text-right">
                                    @if($canEdit)
                                        <button type="button" class="btn btn-ghost btn-icon btn-sm" title="Stop following" aria-label="Remove {{ $c->username }}"
                                            x-on:click="$dispatch('confirm', { title: {{ \Illuminate\Support\Js::from('Remove @' . $c->username . '?') }}, text: 'Its numbers stop updating and its follower history is deleted.', confirm: 'Remove', onConfirm: () => $wire.removeCompetitor({{ $c->id }}) })">
                                            <x-icon name="trash" class="size-4" />
                                        </button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="border-t border-slate-100 px-5 py-2.5 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
                Read with each fetch through Meta's Business Discovery. Follower changes build up from the day a competitor is added.
            </p>
        @endif
    </div>

    {{-- Hashtags --}}
    <div class="card overflow-hidden">
        <div class="card-header">
            <div>
                <h2 class="card-title">Hashtags</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Top and recent public posts. Instagram allows {{ \App\Models\Social\SocialHashtag::WEEKLY_LIMIT }} different hashtags per account in 7 days ({{ $hashtags->count() }} tracked).</p>
            </div>
            @if($canEdit)
                <form wire:submit="addHashtag" class="flex items-start gap-2">
                    <div>
                        <label for="hashtag" class="sr-only">Hashtag</label>
                        <input id="hashtag" type="text" wire:model="hashtagName" wire:loading.attr="readonly" wire:target="addHashtag" class="input w-56 py-1.5" placeholder="#hashtag" autocomplete="off">
                        @error('hashtagName')<p class="mt-1 max-w-56 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm" wire:loading.attr="disabled" wire:target="addHashtag">
                        <span wire:loading wire:target="addHashtag" class="size-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                        <x-icon name="plus" class="size-4" wire:loading.remove wire:target="addHashtag" />
                        <span wire:loading.remove wire:target="addHashtag">Track</span>
                        <span wire:loading wire:target="addHashtag">Tracking…</span>
                    </button>
                </form>
            @endif
        </div>
        @if($hashtags->isEmpty())
            <x-ui.empty icon="hash" title="No hashtags tracked" compact>Track a hashtag to see its most popular posts and what's posted with it each day.</x-ui.empty>
        @else
            <ul class="divide-y divide-slate-100 dark:divide-slate-800">
                @foreach($hashtags as $h)
                    @php $open = $openHashtag === $h->id; @endphp
                    <li wire:key="tag-{{ $h->id }}">
                        <div class="flex flex-wrap items-center gap-3 px-5 py-3">
                            <button type="button" wire:click="toggleHashtag({{ $h->id }})" class="flex min-w-0 flex-1 items-center gap-2 text-left" aria-expanded="{{ $open ? 'true' : 'false' }}">
                                <x-icon :name="$open ? 'chevron-down' : 'chevron-right'" class="size-4 shrink-0 text-slate-400" />
                                <span class="font-medium text-slate-900 dark:text-white">#{{ $h->name }}</span>
                                <span class="text-xs text-slate-500 dark:text-slate-400">
                                    {{ number_format($h->top_count) }} top posts · {{ number_format($h->recent_count) }} in the last 24 h
                                    · {{ $h->fetched_at ? 'read ' . $h->fetched_at->diffForHumans() : 'read at the next fetch' }}
                                </span>
                            </button>
                            @if($h->error)
                                <span class="badge badge-red max-w-xs truncate" title="{{ $h->error }}">{{ \Illuminate\Support\Str::limit($h->error, 60) }}</span>
                            @endif
                            @if($canEdit)
                                <button type="button" class="btn btn-ghost btn-icon btn-sm" title="Stop tracking" aria-label="Stop tracking #{{ $h->name }}"
                                    x-on:click="$dispatch('confirm', { title: {{ \Illuminate\Support\Js::from('Stop tracking #' . $h->name . '?') }}, text: {{ \Illuminate\Support\Js::from("Its posts are removed. It still counts toward Instagram's 30 hashtags for 7 days.") }}, confirm: 'Stop tracking', onConfirm: () => $wire.removeHashtag({{ $h->id }}) })">
                                    <x-icon name="trash" class="size-4" />
                                </button>
                            @endif
                        </div>
                        @if($open)
                            @if($hashtagPosts->isEmpty())
                                <p class="px-5 pb-4 text-sm text-slate-500 dark:text-slate-400">No posts read for this hashtag yet.</p>
                            @else
                                <div class="grid grid-cols-2 gap-3 px-5 pb-5 sm:grid-cols-4 lg:grid-cols-6">
                                    @foreach($hashtagPosts as $p)
                                        <a href="{{ $p->permalink }}" target="_blank" rel="noopener" class="group overflow-hidden rounded-lg border border-slate-200 dark:border-slate-800" wire:key="hp-{{ $p->id }}">
                                            <span class="relative block aspect-square bg-slate-100 dark:bg-slate-800">
                                                <x-icon name="photo" class="absolute inset-0 m-auto size-6 text-slate-300 dark:text-slate-600" />
                                                @if($p->media_url && $p->media_type !== 'VIDEO')
                                                    <img src="{{ $p->media_url }}" alt="" loading="lazy" class="relative size-full object-cover" onerror="this.remove()">
                                                @elseif($p->media_type === 'VIDEO')
                                                    <x-icon name="player-play" class="absolute inset-0 m-auto size-8 text-slate-400" />
                                                @endif
                                                @if($p->is_top)<span class="absolute left-1.5 top-1.5 rounded-full bg-amber-400/95 px-1.5 py-0.5 text-[10px] font-semibold text-amber-950">Top</span>@endif
                                            </span>
                                            <span class="block p-2">
                                                <span class="line-clamp-2 text-xs text-slate-700 group-hover:underline dark:text-slate-300">{{ $p->caption ?: '(no caption)' }}</span>
                                                <span class="mt-1 flex gap-3 text-[11px] text-slate-500 dark:text-slate-400">
                                                    <span>♥ {{ $fmt($p->like_count) }}</span><span>{{ $fmt($p->comment_count) }} comments</span>
                                                </span>
                                            </span>
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
            <p class="border-t border-slate-100 px-5 py-2.5 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
                Hashtag search needs the Meta app to have Instagram Public Content Access. Recent posts are those of the last 24 hours at each fetch, kept for 30 days.
            </p>
        @endif
    </div>
@endif
