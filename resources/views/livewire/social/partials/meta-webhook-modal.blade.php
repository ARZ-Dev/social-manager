{{-- Setup of Meta's Instagram mentions webhook for the company's Meta app. --}}
@php
    $url = $currentCompany->metaWebhookUrl();
    $token = $currentCompany->meta_webhook_key;
    $copy = fn ($value) => "navigator.clipboard.writeText(" . \Illuminate\Support\Js::from($value) . "); copied = true; setTimeout(() => copied = false, 2000)";
@endphp

<x-ui.modal close="closeMetaWebhook" title="Instagram @mentions" size="2xl">
    <div class="space-y-5">
        <div class="flex flex-wrap items-center gap-2" wire:poll.15s>
            @if($currentCompany->meta_webhook_last_at)
                <span class="badge badge-green"><x-icon name="circle-check" class="size-3.5" /> Receiving</span>
                <span class="text-sm text-slate-600 dark:text-slate-300">Last delivery {{ $currentCompany->meta_webhook_last_at->diffForHumans() }}</span>
            @else
                <span class="badge badge-gray"><x-icon name="clock" class="size-3.5" /> Waiting for Meta</span>
                <span class="text-sm text-slate-600 dark:text-slate-300">Nothing received yet.</span>
            @endif
        </div>

        <p class="text-sm text-slate-600 dark:text-slate-300">
            Meta only reports @mentions in captions and comments as they happen, through a webhook of the company's Meta app.
            Posts that <em>tag</em> the account don't need this: they come with each fetch.
        </p>

        <ol class="space-y-4 text-sm text-slate-700 dark:text-slate-300">
            <li class="flex gap-3">
                <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-slate-900 text-xs font-semibold text-white dark:bg-white dark:text-slate-900">1</span>
                <div class="min-w-0 flex-1">
                    In the <strong>Meta app dashboard</strong> ({{ $currentCompany->meta_app_id ? 'app ' . $currentCompany->meta_app_id : 'the company\'s app' }}), open <strong>Webhooks</strong>, pick <strong>Instagram</strong> and <strong>Subscribe to this object</strong> with this callback URL:
                    <div class="mt-2 flex gap-2" x-data="{ copied: false }">
                        <input type="text" class="input font-mono text-xs" value="{{ $url }}" readonly aria-label="Callback URL">
                        <button type="button" class="btn btn-secondary shrink-0" x-on:click="{{ $copy($url) }}">
                            <x-icon name="copy" class="size-4" /> <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
                        </button>
                    </div>
                    @unless(str_starts_with($url, 'https://'))
                        <p class="mt-1.5 text-xs text-amber-700 dark:text-amber-400">Meta only calls public HTTPS addresses: set this up on the live site.</p>
                    @endunless
                </div>
            </li>
            <li class="flex gap-3">
                <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-slate-900 text-xs font-semibold text-white dark:bg-white dark:text-slate-900">2</span>
                <div class="min-w-0 flex-1">
                    As the <strong>Verify token</strong>, enter:
                    <div class="mt-2 flex gap-2" x-data="{ copied: false }">
                        <input type="text" class="input font-mono text-xs" value="{{ $token }}" readonly aria-label="Verify token">
                        <button type="button" class="btn btn-secondary shrink-0" x-on:click="{{ $copy($token) }}">
                            <x-icon name="copy" class="size-4" /> <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
                        </button>
                    </div>
                </div>
            </li>
            <li class="flex gap-3">
                <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-slate-900 text-xs font-semibold text-white dark:bg-white dark:text-slate-900">3</span>
                <div class="min-w-0 flex-1">
                    Subscribe to the <strong>mentions</strong> field. Meta signs every delivery with the app secret saved for this company, and the app checks it.
                    The app must be live, with advanced access to <code class="rounded bg-slate-100 px-1 dark:bg-slate-800">instagram_manage_comments</code>.
                </div>
            </li>
        </ol>
    </div>

    <x-slot:footer>
        <button type="button" class="btn btn-secondary" x-on:click="close()">Done</button>
    </x-slot:footer>
</x-ui.modal>
