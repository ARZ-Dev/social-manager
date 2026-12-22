<?php

namespace App\Livewire\Social;

use App\Jobs\SyncSocialAccounts;
use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\Social\SocialBalance;
use App\Models\Social\SocialBulkMessage;
use App\Models\Social\SocialCompetitor;
use App\Models\Social\SocialConversation;
use App\Models\Social\SocialDemographic;
use App\Models\Social\SocialHashtag;
use App\Models\Social\SocialInsight;
use App\Models\Social\SocialLead;
use App\Models\Social\SocialMention;
use App\Models\Social\SocialPost;
use App\Services\Analytics\AccountScope;
use App\Services\Analytics\AdAnalytics;
use App\Services\Analytics\MessageAnalytics;
use App\Services\Analytics\OverviewAnalytics;
use App\Services\Analytics\PostAnalytics;
use App\Services\Bsb\BsbClient;
use App\Services\Bsb\BsbException;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaSyncService;
use App\Support\ResponseTimes;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Social Media page. Super Admins first pick a company; everyone else sees
 * their own. Shows the company's linked accounts (Facebook, Instagram, Meta and
 * Google ad accounts, BSB) and the data fetched from them: overview, posts,
 * audience, messages with response times, ads, and SMS / WhatsApp delivery.
 */
class SocialMediaView extends Component
{
    use AuthorizesRequests, WithPagination;

    public const TABS = ['overview', 'posts', 'audience', 'messages', 'listening', 'ads', 'sms'];
    public const PERIODS = [7, 30, 90];

    /** Tabs that show a 7 / 30 / 90 days switch. */
    public const PERIOD_TABS = ['overview', 'messages', 'sms'];

    /** Google Ads daily chart: metric => label. */
    public const GOOGLE_TREND_METRICS = AdAnalytics::GOOGLE_TREND_METRICS;

    /** Meta ads daily chart: metric => label. */
    public const META_TREND_METRICS = AdAnalytics::META_TREND_METRICS;

    /** Posts tab: what to show. '' = posts and reels (no stories). */
    public const POST_TYPES = PostAnalytics::TYPES;

    /** A fetch with no sign of life for this long is treated as dead (e.g. the server restarted). */
    public const SYNC_STALE_MINUTES = SyncSocialAccounts::STALE_MINUTES;

    #[Url]
    public $company = '';

    #[Url]
    public string $tab = 'overview';

    #[Url]
    public $account = ''; // limit everything to one linked account

    #[Url]
    public int $days = 30; // Overview period

    #[Url(as: 'metric')]
    public string $trendMetric = '';

    #[Url(as: 'q')]
    public string $postSearch = '';

    #[Url(as: 'sort')]
    public string $postSort = 'newest';

    #[Url(as: 'platform')]
    public string $postPlatform = ''; // Posts tab: '' | facebook | instagram

    #[Url(as: 'show')]
    public string $postType = ''; // Posts tab: '' | reels | trial | stories

    #[Url(as: 'ads')]
    public string $adPlatform = ''; // Ads tab: meta | google ('' = the first the company has)

    #[Url(as: 'status')]
    public string $smsStatus = ''; // SMS tab: '' | delivered | progress | failed

    #[Url(as: 'route')]
    public string $smsRoute = ''; // SMS tab: '' | sms | wp

    public string $smsSearch = '';
    public string $companySearch = '';
    public string $chatSearch = '';
    public string $chatFilter = ''; // Messages tab: '' | awaiting

    #[Url(as: 'inbox')]
    public string $chatAccount = ''; // Messages tab: one account's conversations ('' = all)
    public string $audienceMetric = 'follower_demographics';
    public string $breakdown = 'age_gender';
    public string $adSort = 'spend';
    public string $googleTrend = 'spend';
    public string $metaTrend = 'spend';

    // Listening tab
    public string $mentionKind = '';
    public string $competitorName = '';
    public string $hashtagName = '';
    public ?int $openHashtag = null;
    public bool $showMetaWebhook = false;

    // "Connect BSB" dialog
    public bool $showBsbConnect = false;
    public string $bsbName = '';
    public string $bsbKey = '';
    public string $bsbSecret = '';

    // "WhatsApp chats" setup dialog (BSB webhook)
    public ?int $webhookAccount = null;
    public string $webhookSecret = '';

    public ?int $openPost = null;
    public ?int $openConversation = null;
    public ?int $breakdownAd = null;
    public ?int $openAd = null; // Meta ad details

    /** A background fetch is running for this company; the page polls checkSync(). */
    public bool $syncing = false;

    // Fetch dialog: which accounts and which period.
    public bool $showFetch = false;
    public array $fetchAccounts = [];
    public string $fetchPeriod = '90';
    public string $fetchFrom = '';

    public function mount()
    {
        $this->authorize('social-list');

        $viewer = auth()->user();
        if (!$viewer->canAccessAllCompanies()) {
            $this->company = $viewer->company_id ?? '';
        } elseif ($this->company && !Company::visibleTo($viewer)->whereKey($this->company)->exists()) {
            $this->company = '';
        }

        // Older links used "insights" and "boosts".
        $this->tab = match ($this->tab) {
            'insights' => 'overview',
            'boosts' => 'ads',
            default => in_array($this->tab, self::TABS) ? $this->tab : 'overview',
        };
        $this->days = in_array($this->days, self::PERIODS) ? $this->days : 30;
        $this->syncing = $this->company && $this->runningSync()->exists();
    }

    // ------------------------------------------------------------ Navigation

    public function selectCompany($id)
    {
        abort_unless(auth()->user()->canAccessAllCompanies(), 403);

        $this->company = Company::visibleTo(auth()->user())->findOrFail($id)->id;
        $this->reset('account', 'trendMetric', 'postSearch', 'chatSearch', 'companySearch', 'openPost', 'openConversation', 'breakdownAd',
            'adPlatform', 'chatFilter', 'smsStatus', 'smsRoute', 'smsSearch', 'webhookAccount', 'webhookSecret', 'openAd', 'openHashtag', 'postType', 'mentionKind', 'chatAccount');
        $this->syncing = $this->runningSync()->exists();
        $this->resetPage();
    }

    /** Back to the company picker. */
    public function clearCompany()
    {
        abort_unless(auth()->user()->canAccessAllCompanies(), 403);

        $this->reset('company', 'account', 'trendMetric', 'postSearch', 'chatSearch', 'openPost', 'openConversation', 'breakdownAd', 'syncing',
            'adPlatform', 'chatFilter', 'smsStatus', 'smsRoute', 'smsSearch', 'webhookAccount', 'webhookSecret', 'openAd', 'openHashtag', 'postType', 'mentionKind', 'chatAccount');
        $this->tab = 'overview';
        $this->resetPage();
    }

    public function setTab($tab)
    {
        $this->tab = in_array($tab, self::TABS) ? $tab : 'overview';
        $this->reset('openPost', 'openConversation', 'breakdownAd', 'openAd', 'openHashtag');
        $this->resetPage();
    }

    public function setAccount($id = '')
    {
        $acc = $id ? $this->accountsQuery()->find($id) : null;
        $this->account = $acc?->id ?? '';
        $this->reset('trendMetric', 'openPost', 'openConversation', 'breakdownAd');
        $this->resetPage();

        // A platform filter that excludes the chosen account no longer makes sense.
        if ($acc && $this->postPlatform && $acc->platform !== $this->postPlatform) {
            $this->postPlatform = '';
        }

        // Jump to a tab that has data for this kind of account.
        if (in_array($acc?->platform, SocialAccount::AD_PLATFORMS, true)) {
            $this->tab = 'ads';
            $this->adPlatform = $acc->platform === SocialAccount::GOOGLE_ADS ? 'google' : 'meta';
        } elseif ($acc?->platform === SocialAccount::BSB) {
            // Its WhatsApp chats (when on) are in Messages; everything else in SMS & WhatsApp.
            $this->tab = $this->tab === 'messages' && $acc->whatsAppChatsOn() ? 'messages' : 'sms';
        } elseif ($acc && in_array($this->tab, ['ads', 'sms'], true)) {
            $this->tab = 'overview';
        } elseif ($acc?->platform === SocialAccount::FACEBOOK && $this->tab === 'listening') {
            $this->tab = 'overview'; // mentions, competitors and hashtags are Instagram's
        }
        $this->syncBreakdownChoice();
    }

    /** Ads tab: Meta or Google ad accounts. */
    public function setAdPlatform($platform)
    {
        $this->adPlatform = in_array($platform, ['meta', 'google'], true) ? $platform : '';
        $this->reset('breakdownAd');
        $this->resetPage();

        // Drop an account filter that belongs to the other platform.
        $wanted = $this->adPlatform === 'google' ? SocialAccount::GOOGLE_ADS : SocialAccount::ADS;
        if ($this->account && $this->accountsQuery()->whereKey($this->account)->value('platform') !== $wanted) {
            $this->account = '';
        }
        $this->syncBreakdownChoice();
    }

    /** Keep the breakdown on one the current ad platform offers. */
    protected function syncBreakdownChoice(): void
    {
        $options = $this->adPlatform === 'google' ? config('google_ads.breakdowns') : config('meta.ad_breakdowns');
        if (!array_key_exists($this->breakdown, $options)) {
            $this->breakdown = array_key_first($options);
        }
    }

    public function setGoogleTrend($metric)
    {
        $this->googleTrend = array_key_exists($metric, self::GOOGLE_TREND_METRICS) ? $metric : 'spend';
    }

    public function setMetaTrend($metric)
    {
        $this->metaTrend = array_key_exists($metric, self::META_TREND_METRICS) ? $metric : 'spend';
    }

    public function openAdDetail($id)
    {
        $this->openAd = (int) $id;
    }

    public function closeAd()
    {
        $this->openAd = null;
    }

    /** From an ad's details: the boosted post it promotes. */
    public function openAdPost($postId)
    {
        $this->openAd = null;
        $this->openPost = (int) $postId;
    }

    /** Posts tab: posts & reels, reels, trial reels or stories. */
    public function setPostType($type = '')
    {
        $this->postType = array_key_exists($type, self::POST_TYPES) ? $type : '';
        $this->reset('openPost');
        $this->resetPage();
    }

    /** From the Overview's stories card: the Posts tab, showing stories. */
    public function openStories()
    {
        $this->setTab('posts');
        $this->setPostType('stories');
    }

    /**
     * Mark an Instagram reel as a trial reel or not, overriding the automatic
     * guess. Back at the guess, the override is cleared.
     */
    public function toggleTrial($id)
    {
        $this->authorize('social-sync');
        $post = SocialPost::with('account')->whereIn('social_account_id', $this->accountsQuery()->pluck('id'))->findOrFail($id);
        abort_unless($post->can_be_trial, 422);

        $want = !$post->is_trial_reel;
        $guess = $post->is_shared_to_feed === false;
        $post->update(['trial_override' => $want === $guess ? null : $want]);
    }

    /** Messages tab: only one account's conversations ('' = every account). */
    public function setChatAccount($id = '')
    {
        $this->chatAccount = $id !== '' && $id !== null ? (string) (int) $id : '';
        $this->reset('openConversation');
        $this->resetPage();
    }

    /** Messages tab: '' = all conversations, 'awaiting' = the customer is waiting for a reply. */
    public function setChatFilter($filter = '')
    {
        $this->chatFilter = $filter === 'awaiting' ? 'awaiting' : '';
        $this->resetPage();
    }

    /** SMS tab filters. */
    public function setSmsStatus($status = '')
    {
        $this->smsStatus = in_array($status, ['delivered', 'progress', 'failed'], true) ? $status : '';
        $this->resetPage();
    }

    public function setSmsRoute($route = '')
    {
        $this->smsRoute = array_key_exists($route, SocialBulkMessage::ROUTES) ? $route : '';
        $this->resetPage();
    }

    public function updatedSmsSearch()
    {
        $this->resetPage();
    }

    public function setDays($days)
    {
        $this->days = in_array((int) $days, self::PERIODS) ? (int) $days : 30;
    }

    public function setTrendMetric($key)
    {
        $this->trendMetric = (string) $key;
    }

    public function setAudienceMetric($metric)
    {
        $metrics = config('meta.demographics.instagram_account.metrics');
        $this->audienceMetric = in_array($metric, $metrics) ? $metric : $metrics[0];
    }

    public function setBreakdown($name)
    {
        $this->breakdown = (string) $name;
        $this->syncBreakdownChoice();
    }

    public function toggleAdBreakdown($id)
    {
        $this->breakdownAd = $this->breakdownAd === (int) $id ? null : (int) $id;
    }

    public function openPostDetail($id)
    {
        $this->openPost = (int) $id;
    }

    public function closePost()
    {
        $this->openPost = null;
    }

    public function openChat($id)
    {
        $this->openConversation = (int) $id;
    }

    public function closeChat()
    {
        $this->openConversation = null;
    }

    public function updatedPostSearch()
    {
        $this->resetPage();
    }

    public function updatedPostSort()
    {
        $this->resetPage();
    }

    /** Posts tab: show one platform only ('' = all). */
    public function setPostPlatform($platform = '')
    {
        $this->postPlatform = in_array($platform, [SocialAccount::FACEBOOK, SocialAccount::INSTAGRAM], true) ? $platform : '';
        $this->reset('openPost');
        $this->resetPage();

        // Drop an account filter that belongs to the other platform.
        if ($this->postPlatform && $this->account
            && $this->accountsQuery()->whereKey($this->account)->value('platform') !== $this->postPlatform) {
            $this->account = '';
        }
    }

    /** Posts tab: clear search, platform and account filters. */
    public function clearPostFilters()
    {
        $this->reset('postSearch', 'postPlatform', 'account', 'openPost', 'postType');
        $this->resetPage();
    }

    public function updatedChatSearch()
    {
        $this->resetPage();
    }

    // ---------------------------------------------------------- Listening

    public function setMentionKind($kind = '')
    {
        $this->mentionKind = array_key_exists($kind, SocialMention::KINDS) ? $kind : '';
        $this->resetPage();
    }

    public function toggleHashtag($id)
    {
        $this->openHashtag = $this->openHashtag === (int) $id ? null : (int) $id;
    }

    /** The Instagram account the Listening tab works on: the selected one, else the first. */
    protected function listeningAccount(): ?SocialAccount
    {
        return $this->accountsQuery()->where('platform', SocialAccount::INSTAGRAM)
            ->when($this->account, fn ($q) => $q->whereKey($this->account))
            ->orderBy('name')
            ->first();
    }

    /** Follow a public Instagram business / creator account, and read it straight away. */
    public function addCompetitor()
    {
        $this->authorize('social-sync');
        $account = $this->listeningAccount();
        abort_unless($account, 404);

        $name = trim(preg_replace('#^https?://(www\.)?instagram\.com/#i', '', trim($this->competitorName)));
        $this->competitorName = strtolower(trim(ltrim($name, '@'), '/'));
        $this->validate([
            'competitorName' => ['required', 'string', 'max:30', 'regex:/^[a-z0-9._]+$/',
                Rule::unique('social_competitors', 'username')->where('social_account_id', $account->id)],
        ], [
            'competitorName.regex' => 'An Instagram username has only letters, numbers, dots and underscores.',
            'competitorName.unique' => 'This account is already on the list.',
        ], ['competitorName' => 'username']);

        $account->competitors()->create(['username' => $this->competitorName]);
        $this->competitorName = '';
        $this->refreshListening($account, 'competitors');
    }

    public function removeCompetitor($id)
    {
        $this->authorize('social-sync');
        SocialCompetitor::whereIn('social_account_id', $this->accountsQuery()->pluck('id'))->findOrFail($id)->delete();
    }

    /** Track a hashtag (Instagram allows 30 different ones in 7 days), and read it straight away. */
    public function addHashtag()
    {
        $this->authorize('social-sync');
        $account = $this->listeningAccount();
        abort_unless($account, 404);

        $this->hashtagName = SocialHashtag::normalize($this->hashtagName);
        $this->validate([
            'hashtagName' => ['required', 'string', 'max:100', 'regex:/^[\pL\pN_]+$/u',
                Rule::unique('social_hashtags', 'name')->where('social_account_id', $account->id)],
        ], [
            'hashtagName.regex' => 'A hashtag has only letters, numbers and underscores.',
            'hashtagName.unique' => 'This hashtag is already tracked.',
        ], ['hashtagName' => 'hashtag']);

        if ($account->hashtags()->count() >= SocialHashtag::WEEKLY_LIMIT) {
            $this->addError('hashtagName', 'Instagram allows ' . SocialHashtag::WEEKLY_LIMIT . ' different hashtags per account in 7 days. Remove one first.');
            return;
        }

        $account->hashtags()->create(['name' => $this->hashtagName]);
        $this->hashtagName = '';
        $this->refreshListening($account, 'hashtags');
    }

    public function removeHashtag($id)
    {
        $this->authorize('social-sync');
        $hashtag = SocialHashtag::whereIn('social_account_id', $this->accountsQuery()->pluck('id'))->findOrFail($id);
        $hashtag->posts()->delete();
        $hashtag->delete();
        if ($this->openHashtag === (int) $id) {
            $this->openHashtag = null;
        }
    }

    /** Read competitors or hashtags now, so a new one shows its numbers at once. */
    protected function refreshListening(SocialAccount $account, string $what): void
    {
        try {
            app(MetaSyncService::class)->syncListening($account, $what);
        } catch (MetaApiException $e) {
            $this->dispatch('swal:warning', ['title' => 'Added, not read yet', 'text' => $e->getMessage()]);
        }
    }

    public function openMetaWebhook()
    {
        $this->authorize('social-connect');
        $this->currentCompany()?->metaWebhookUrl();
        $this->showMetaWebhook = true;
    }

    public function closeMetaWebhook()
    {
        $this->showMetaWebhook = false;
    }

    public function updatedAdSort()
    {
        $this->resetPage();
    }

    // --------------------------------------------------------------- Actions

    /** Open the Fetch dialog with every account ticked and the default period. */
    public function openFetch()
    {
        $this->authorize('social-sync');

        if ($this->runningSync()->exists()) {
            $this->syncing = true;
            $this->dispatch('swal:info', ['title' => 'Already fetching', 'text' => 'Stop the running fetch first, or wait for it to finish.']);
            return;
        }

        $ids = $this->orderedAccountIds();
        if ($ids->isEmpty()) {
            $this->dispatch('swal:error', ['title' => 'Nothing to fetch', 'text' => 'Connect an account first.']);
            return;
        }

        $this->fetchAccounts = $ids->map(fn ($id) => (string) $id)->all();
        $default = (string) config('meta.history_days');
        $this->fetchPeriod = array_key_exists($default, SocialAccount::FETCH_PERIODS) ? $default : '90';
        $this->fetchFrom = now()->subDays(30)->toDateString();
        $this->resetValidation();
        $this->showFetch = true;
    }

    public function closeFetch()
    {
        $this->showFetch = false;
    }

    /**
     * Tick every account (of one platform, or all), or untick them if they all are.
     */
    public function toggleFetchGroup(?string $platform = null)
    {
        $group = $this->accountsQuery()
            ->when($platform, fn ($q) => $q->where('platform', $platform))
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $allOn = count(array_intersect($group, $this->fetchAccounts)) === count($group);
        $this->fetchAccounts = $allOn
            ? array_values(array_diff($this->fetchAccounts, $group))
            : array_values(array_unique(array_merge($this->fetchAccounts, $group)));
    }

    /**
     * Start fetching the ticked accounts for the chosen period. The work runs
     * after this request has answered (see SyncSocialAccounts), so a long fetch
     * can't time out in the browser; the page polls checkSync() for progress.
     */
    public function startFetch()
    {
        $this->authorize('social-sync');

        $all = $this->orderedAccountIds();
        $this->validate([
            'fetchAccounts' => ['required', 'array', 'min:1'],
            'fetchAccounts.*' => [Rule::in($all->map(fn ($id) => (string) $id)->all())],
            'fetchPeriod' => ['required', Rule::in(array_keys(SocialAccount::FETCH_PERIODS))],
            'fetchFrom' => ['exclude_unless:fetchPeriod,custom', 'required', 'date', 'before_or_equal:today',
                'after_or_equal:' . now()->subDays(SocialAccount::FETCH_MAX_DAYS)->toDateString()],
        ], [
            'fetchAccounts.required' => 'Pick at least one account.',
            'fetchAccounts.min' => 'Pick at least one account.',
            'fetchFrom.after_or_equal' => 'Meta keeps about 2 years of data: pick a date after :date.',
        ], ['fetchFrom' => 'start date']);

        if ($this->runningSync()->exists()) {
            $this->showFetch = false;
            $this->syncing = true;
            return;
        }

        $since = $this->fetchPeriod === 'custom'
            ? Carbon::parse($this->fetchFrom)->startOfDay()
            : now()->subDays((int) $this->fetchPeriod)->startOfDay();
        // Keep Pages before their Instagram accounts and ad accounts.
        $this->queueFetch($all->filter(fn ($id) => in_array((string) $id, $this->fetchAccounts, true))->values(), $since);

        $this->showFetch = false;
    }

    /** Fetch these accounts in the background, right after this request answers. */
    protected function queueFetch(Collection $ids, Carbon $since): void
    {
        $runId = SyncSocialAccounts::queue($ids->all());
        SyncSocialAccounts::dispatchAfterResponse($ids->all(), $runId, $since->toDateString());

        $this->syncing = true;
    }

    // ------------------------------------------------------------ Connect BSB

    public function openBsbConnect()
    {
        $this->authorize('social-connect');
        $this->reset('bsbName', 'bsbKey', 'bsbSecret');
        $this->resetValidation();
        $this->showBsbConnect = true;
    }

    // ------------------------------------------------------ WhatsApp chats setup

    /** Open the setup of a BSB account's WhatsApp chats webhook (creates its URL). */
    public function openWebhookSetup($id)
    {
        $this->authorize('social-connect');
        $account = $this->accountsQuery()->where('platform', SocialAccount::BSB)->findOrFail($id);
        $account->bsbWebhookUrl();

        $this->webhookAccount = $account->id;
        $this->webhookSecret = '';
        $this->resetValidation();
    }

    public function closeWebhookSetup()
    {
        $this->reset('webhookAccount', 'webhookSecret');
    }

    /**
     * Switch a BSB account's WhatsApp chats on or off. Off: the webhook drops what
     * BSB sends, and the chats and their files are hidden. Nothing is deleted.
     */
    public function toggleWhatsAppChats($id)
    {
        $this->authorize('social-connect');
        $account = $this->accountsQuery()->where('platform', SocialAccount::BSB)->findOrFail($id);

        $on = !$account->whatsAppChatsOn();
        $account->update(['webhook_enabled' => $on]);
        $this->reset('webhookAccount', 'webhookSecret', 'openConversation');

        $this->dispatch('swal:success', $on ? [
            'title' => 'WhatsApp chats on',
            'text' => 'Chats received before are back in Messages. Messages BSB sent while they were off are not.',
        ] : [
            'title' => 'WhatsApp chats off',
            'text' => 'BSB\'s deliveries are ignored and the chats are hidden; nothing is deleted. To stop BSB sending them, also untick "Enable webhook delivery" in BSB.',
        ]);
    }

    /** Save the signing secret BSB shows after the webhook is saved there. */
    public function saveWebhookSecret()
    {
        $this->authorize('social-connect');
        $account = $this->accountsQuery()->where('platform', SocialAccount::BSB)->findOrFail($this->webhookAccount);

        $this->webhookSecret = trim($this->webhookSecret);
        $this->validate(['webhookSecret' => ['required', 'string', 'min:16', 'max:255']], [], ['webhookSecret' => 'signing secret']);

        $account->update(['webhook_secret' => $this->webhookSecret]);
        $this->webhookSecret = '';
        $this->dispatch('swal:success', [
            'title' => 'Signing secret saved',
            'text' => 'From now on only deliveries signed by BSB are accepted. Use "Send test" in BSB to check.',
        ]);
    }

    public function closeBsbConnect()
    {
        $this->showBsbConnect = false;
        $this->reset('bsbKey', 'bsbSecret');
    }

    /**
     * Link a BSB account with its API key and secret (from BSB's MANAGE APIs page).
     * The credentials are checked by reading the balance, then today's messages
     * are fetched straight away.
     */
    public function connectBsb()
    {
        $this->authorize('social-connect');
        $company = $this->currentCompany();
        abort_unless($company, 404);

        $this->bsbKey = trim($this->bsbKey);
        $this->bsbSecret = trim($this->bsbSecret);
        $this->validate([
            'bsbName' => ['nullable', 'string', 'max:100'],
            'bsbKey' => ['required', 'string', 'max:255'],
            'bsbSecret' => ['required', 'string', 'max:255'],
        ], [], ['bsbName' => 'name', 'bsbKey' => 'API key', 'bsbSecret' => 'API secret']);

        try {
            $balance = (new BsbClient($this->bsbKey, $this->bsbSecret))->balance();
        } catch (BsbException $e) {
            $this->addError('bsbKey', 'BSB refused these credentials: ' . $e->getMessage());
            return;
        }

        $fingerprint = SocialAccount::bsbFingerprint($this->bsbKey);
        $existing = SocialAccount::where('company_id', $company->id)->where('platform', SocialAccount::BSB)->where('external_id', $fingerprint)->first();

        $account = SocialAccount::updateOrCreate(
            ['company_id' => $company->id, 'platform' => SocialAccount::BSB, 'external_id' => $fingerprint],
            [
                'name' => trim($this->bsbName) ?: ($existing?->name ?? 'BSB'),
                'access_token' => json_encode(['api_key' => $this->bsbKey, 'api_secret' => $this->bsbSecret]),
                'meta' => array_merge($existing?->meta ?? [], [
                    'sms_balance' => $balance['sms'],
                    'wp_balance' => $balance['wp'],
                    'balance_at' => now()->toIso8601String(),
                ]),
                'connected_by' => auth()->id(),
                'last_sync_error' => null,
            ]
        );

        $this->closeBsbConnect();
        $this->tab = 'sms';
        $this->account = '';
        $this->resetPage();

        if (auth()->user()->can('social-sync') && !$this->runningSync()->exists()) {
            $this->queueFetch(collect([$account->id]), now()->startOfDay());
        }

        $this->dispatch('swal:success', [
            'title' => $existing ? 'BSB account updated' : 'BSB account connected',
            'text' => 'Messages sent today are being loaded. From now on new messages are picked up every ' . config('bsb.poll_minutes') . ' minutes.',
        ]);
    }

    /** Stop the running fetch. What was saved so far is kept. */
    public function stopFetch()
    {
        $this->authorize('social-sync');

        // The run id stays so the accounts keep showing in the run's list; the job sees "stopped".
        $this->runningSync()->update(['sync_queued_at' => null, 'sync_state' => 'stopped']);
        $this->syncing = false;
        $this->dispatch('swal:info', [
            'title' => 'Fetch stopped',
            'text' => 'Data fetched so far is kept. The account in progress stops after its current step.',
        ]);
    }

    protected function orderedAccountIds(): Collection
    {
        return $this->accountsQuery()
            ->orderedByPlatform()
            ->orderBy('id')
            ->pluck('id');
    }

    /**
     * Polled every few seconds while a fetch runs. Returns how many accounts are
     * left and each account's state; the page only re-renders once all are done.
     *
     * @return array{left: int, states: array<int, array{state: string, note: string, warn: bool}>}
     */
    public function checkSync(): array
    {
        $runId = $this->currentRunId();
        $left = $this->runningSync()->count();
        if ($left > 0) {
            $this->skipRender();
            return ['left' => $left, 'states' => $this->runStates($runId)];
        }

        if ($this->syncing) {
            $this->syncing = false;
            $warned = $this->accountsQuery()->whereNotNull('last_sync_error')->count();
            $this->dispatch($warned ? 'swal:warning' : 'swal:success', [
                'title' => $warned ? 'Fetched, with warnings' : 'Data updated',
                'text' => $warned
                    ? "Part of the fetch was refused on $warned " . str('account')->plural($warned) . '. The warnings panel lists what.'
                    : 'All accounts are up to date.',
            ]);
        }

        return ['left' => 0, 'states' => []];
    }

    /** The run the company's waiting/running accounts belong to. */
    protected function currentRunId(): ?string
    {
        return $this->runningSync()->value('sync_run_id');
    }

    /** Accounts of a fetch run, in the order they are fetched. */
    protected function runAccounts(?string $runId): Collection
    {
        if (!$runId) {
            return collect();
        }

        return $this->accountsQuery()
            ->where('sync_run_id', $runId)
            ->orderedByPlatform()
            ->orderBy('id')
            ->get();
    }

    /**
     * State of every account of a run for the progress list, e.g.
     * [12 => ['state' => 'running', 'note' => 'Posts and comments', 'warn' => false, 'progress' => 42]].
     * progress: 0-100 while running, 100 once finished (whatever the outcome), 0 while waiting.
     */
    protected function runStates(?string $runId): array
    {
        return $this->runAccounts($runId)->mapWithKeys(fn ($a) => [$a->id => [
            'state' => $a->sync_state ?? 'queued',
            'note' => $this->runNote($a),
            'warn' => $a->sync_state === 'done' && filled($a->last_sync_error),
            'progress' => match ($a->sync_state) {
                'done', 'failed', 'stopped' => 100,
                'running' => (int) $a->sync_progress,
                default => 0,
            },
        ]])->all();
    }

    protected function runNote(SocialAccount $a): string
    {
        return match ($a->sync_state) {
            'done' => collect(['posts', 'reels', 'stories', 'comments', 'conversations', 'leads', 'mentions', 'ads', 'campaigns', 'new messages', 'status updates'])
                ->filter(fn ($k) => ($a->meta['last_fetch_counts'][$k] ?? 0) > 0)
                ->map(fn ($k) => number_format($a->meta['last_fetch_counts'][$k]) . ' ' . ($a->meta['last_fetch_counts'][$k] == 1 ? Str::singular($k) : $k))
                ->join(' · ') ?: 'Up to date',
            'failed' => Str::limit(Str::after((string) $a->last_sync_error, 'The fetch stopped: '), 80),
            'stopped' => 'Stopped before it finished',
            // In progress: the step it's on.
            'running' => $a->sync_step ?: 'Starting…',
            // Waiting: say what kind of account it is.
            default => [
                'facebook' => 'Facebook Page', 'instagram' => 'Instagram account', 'ads' => 'Meta ad account',
                'google_ads' => 'Google Ads account', 'bsb' => 'BSB account',
            ][$a->platform] ?? '',
        };
    }

    /** Accounts of this company still waiting for or in the middle of a fetch. */
    protected function runningSync()
    {
        return $this->accountsQuery()
            ->whereNotNull('sync_queued_at')
            ->where('sync_queued_at', '>', now()->subMinutes(self::SYNC_STALE_MINUTES));
    }

    public function disconnect($id)
    {
        $this->authorize('social-disconnect');

        // Unlinking a Page also removes its Instagram account.
        $this->accountsQuery()->findOrFail($id)->delete();

        if ((int) $this->account === (int) $id) {
            $this->account = '';
        }

        $this->dispatch('swal:success', ['title' => 'Disconnected', 'text' => 'The account and its fetched data were removed.']);
    }

    // ----------------------------------------------------------------- Data

    protected function currentCompany(): ?Company
    {
        return $this->company
            ? Company::visibleTo(auth()->user())->find($this->company)
            : null;
    }

    protected function accountsQuery()
    {
        return AccountScope::query(auth()->user(), $this->company);
    }

    protected function companiesList(bool $search): Collection
    {
        $term = trim($this->companySearch);

        return Company::visibleTo(auth()->user())
            ->when($search && $term !== '', fn ($q) => $q->where('name', 'like', '%' . $term . '%'))
            ->withCount('socialAccounts')
            ->withMax('socialAccounts', 'last_synced_at')
            ->orderBy('name')
            ->get();
    }

    public function render()
    {
        $viewer = auth()->user();
        $company = $this->currentCompany();

        if (!$company) {
            return view('livewire.social.social-media-view', [
                'mode' => $viewer->canAccessAllCompanies() ? 'picker' : 'no-company',
                'pickerCompanies' => $viewer->canAccessAllCompanies() ? $this->companiesList(true) : collect(),
                'companyTotal' => $viewer->canAccessAllCompanies() ? Company::count() : 0,
            ]);
        }

        $scope = AccountScope::for($viewer, $this->company, $this->account);
        $accounts = $scope->all;
        $platforms = $accounts->pluck('platform')->unique();
        $hasSocial = $platforms->intersect(SocialAccount::SOCIAL)->isNotEmpty();
        $hasMetaAds = $platforms->contains(SocialAccount::ADS);
        $hasGoogleAds = $platforms->contains(SocialAccount::GOOGLE_ADS);
        $hasAds = $hasMetaAds || $hasGoogleAds;
        $hasBsb = $platforms->contains(SocialAccount::BSB);
        $hasInstagram = $platforms->contains(SocialAccount::INSTAGRAM);
        // WhatsApp chats only from BSB accounts whose chats are switched on.
        $hasWhatsAppChats = $accounts->contains(fn ($a) => $a->whatsAppChatsOn());

        // Keep the tab on something this company has.
        $available = array_keys(array_filter([
            'overview' => $hasSocial, 'posts' => $hasSocial, 'audience' => $hasSocial, 'messages' => $hasSocial || $hasWhatsAppChats,
            'listening' => $hasInstagram, 'ads' => $hasAds, 'sms' => $hasBsb,
        ]));
        if ($available && !in_array($this->tab, $available, true)) {
            $this->tab = $available[0];
        }
        // ...and the Ads tab on an ad platform it has.
        if ($this->adPlatform === 'google' ? !$hasGoogleAds : ($this->adPlatform === 'meta' ? !$hasMetaAds : true)) {
            $this->adPlatform = $hasMetaAds ? 'meta' : ($hasGoogleAds ? 'google' : '');
            $this->syncBreakdownChoice();
        }

        $scoped = $scope->selected;
        $socialIds = $scope->social()->pluck('id');
        $bsbIds = $scoped->where('platform', SocialAccount::BSB)->pluck('id');
        $hasMetaAccounts = $platforms->intersect(SocialAccount::META)->isNotEmpty();

        $data = [
            'mode' => 'company',
            'currentCompany' => $company,
            'switchCompanies' => $viewer->canAccessAllCompanies() ? $this->companiesList(false) : collect(),
            'accounts' => $accounts,
            'selectedAccount' => $this->account ? $accounts->firstWhere('id', (int) $this->account) : null,
            'hasSocial' => $hasSocial,
            'hasAds' => $hasAds,
            'hasMetaAds' => $hasMetaAds,
            'hasGoogleAds' => $hasGoogleAds,
            'hasBsb' => $hasBsb,
            'hasInstagram' => $hasInstagram,
            'hasWhatsAppChats' => $hasWhatsAppChats,
            'metaConfigured' => $company->hasMetaApp(),
            'googleConfigured' => $company->hasGoogleAdsApp(),
            // A missing app only matters once accounts depend on it.
            'metaMissing' => $hasMetaAccounts && !$company->hasMetaApp(),
            'googleMissing' => $hasGoogleAds && !$company->hasGoogleAdsApp(),
            'lastFetched' => $accounts->max('last_synced_at'),
            'neverFetched' => $accounts->isNotEmpty() && $accounts->every(fn ($a) => !$a->last_synced_at),
            'warningAccounts' => $accounts->filter(fn ($a) => $a->last_sync_error)->values(),
            'expiringAds' => $accounts->filter(fn ($a) => $a->platform === SocialAccount::ADS
                && $a->token_expires_at && $a->token_expires_at->lt(now()->addDays(7)))->values(),
            'postDetail' => null,
            'syncLeft' => $this->syncing ? $this->runningSync()->count() : 0,
            'syncRun' => $this->syncing ? $this->runAccounts($runId = $this->currentRunId()) : collect(),
            'syncStates' => $this->syncing ? $this->runStates($runId ?? null) : [],
            'webhookSetup' => $this->webhookAccount ? $accounts->where('platform', SocialAccount::BSB)->firstWhere('id', $this->webhookAccount) : null,
        ];

        if ($accounts->isNotEmpty()) {
            $data += match ($this->tab) {
                'overview' => app(OverviewAnalytics::class)->summary($scope, $this->days, $this->trendMetric),
                'posts' => $this->postsData($scope),
                'audience' => $this->audienceData($scope->social()),
                // Messenger, Instagram and the WhatsApp chats of BSB accounts that have them on
                'messages' => $this->messagesData($scope->messaging()->pluck('id')),
                'listening' => $this->listeningData($company, $scoped->where('platform', SocialAccount::INSTAGRAM)->pluck('id')),
                'ads' => $this->adPlatform === 'google' ? $this->googleAdsData($scope) : $this->adsData($scope),
                'sms' => $this->bulkData($bsbIds),
            };

            if ($this->openPost) {
                $data = array_merge($data, $this->postDetailData($socialIds));
            }
        }

        return view('livewire.social.social-media-view', $data);
    }

    /**
     * Posts of the accounts in scope, optionally one platform only, with the
     * counts per platform and the accounts offered in the filter.
     */
    protected function postsData(AccountScope $scope): array
    {
        $posts = app(PostAnalytics::class);
        $term = trim($this->postSearch);
        $accounts = $scope->social()->when($this->postPlatform, fn ($c) => $c->where('platform', $this->postPlatform));
        $social = $scope->all->whereIn('platform', SocialAccount::SOCIAL)->values();

        return [
            'posts' => $posts->sorted($accounts, $this->postSort, $this->postType, $term)->paginate(12),
            'postTotal' => $posts->query($social, $this->postType)->count(),
            // How many of each type the current account / platform filters hold.
            'typeCounts' => $posts->countsByType($accounts, $term),
            // Matching posts per platform across all the company's accounts (search
            // applied, account and platform filters not), so the switch always offers both.
            'platformCounts' => $posts->countsByPlatform($social, $this->postType, $term),
            'postAccounts' => $social,
        ];
    }

    /** The open post with its comments as a two-level thread. */
    protected function postDetailData(Collection $socialIds): array
    {
        $post = SocialPost::with('account')->whereIn('social_account_id', $socialIds)->find($this->openPost);
        if (!$post) {
            return ['postDetail' => null];
        }

        $comments = $post->comments()->orderBy('commented_at')->get();
        $byId = $comments->keyBy('external_id');
        // Attach every reply to its top-level comment, however deep it is nested.
        $rootOf = function ($c) use ($byId) {
            $seen = 0;
            while ($c->parent_external_id && isset($byId[$c->parent_external_id]) && $seen++ < 20) {
                $c = $byId[$c->parent_external_id];
            }
            return $c->external_id;
        };
        $grouped = $comments->groupBy($rootOf);

        return [
            'postDetail' => $post,
            'postThreads' => $comments->filter(fn ($c) => $rootOf($c) === $c->external_id)
                ->map(fn ($c) => ['comment' => $c, 'replies' => $grouped[$c->external_id]->reject(fn ($r) => $r->is($c))->values()])
                ->values(),
        ];
    }

    protected function audienceData(Collection $socialAccounts): array
    {
        $ids = $socialAccounts->pluck('id');

        return [
            'audienceAccounts' => $socialAccounts,
            // Average followers online at each hour of the day (Instagram).
            'onlineFollowers' => SocialDemographic::whereIn('social_account_id', $ids)->where('metric', 'online_followers')->get()
                ->groupBy('social_account_id')
                ->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [(int) $r->segment => (int) $r->value])->sortKeys()),
            // Instagram audiences Meta returned something for (reached audience isn't given to every account).
            'igAudiences' => collect(['follower_demographics' => 'Followers', 'engaged_audience_demographics' => 'Engaged audience'])
                ->when(SocialDemographic::whereIn('social_account_id', $ids)->where('metric', 'reached_audience_demographics')->exists(),
                    fn ($c) => $c->put('reached_audience_demographics', 'Reached audience')),
            'demographics' => SocialDemographic::whereIn('social_account_id', $socialAccounts->pluck('id'))
                ->whereIn('metric', array_merge([$this->audienceMetric], array_keys(config('meta.demographics.facebook_page'))))
                ->orderByDesc('value')
                ->get()
                ->groupBy(['social_account_id', 'dimension']),
        ];
    }

    /**
     * Conversations with their response times over the period: totals, a
     * distribution, one row per account, and the conversations still waiting.
     */
    protected function messagesData(Collection $socialIds): array
    {
        $term = trim($this->chatSearch);
        ['conversations' => $stats, 'accountOf' => $accountOf] = app(MessageAnalytics::class)->responses($socialIds, $this->days);
        $awaitingIds = array_keys(array_filter($stats, fn ($c) => $c['awaitingSince'] !== null));

        $socialAccounts = SocialAccount::whereIn('id', $socialIds)->orderedByPlatform()->orderBy('name')->get();

        // The inbox can show one account's conversations; an account outside the scope shows them all.
        $inboxIds = $this->chatAccount !== '' && $socialIds->contains((int) $this->chatAccount) ? collect([(int) $this->chatAccount]) : $socialIds;

        $chat = $this->openConversation
            ? SocialConversation::with(['account', 'messages' => fn ($q) => $q->orderBy('sent_at')])
                ->whereIn('social_account_id', $socialIds)
                ->find($this->openConversation)
            : null;

        return [
            'conversations' => SocialConversation::with('account')
                ->whereIn('social_account_id', $inboxIds)
                ->when($this->chatFilter === 'awaiting', fn ($q) => $q->whereKey($awaitingIds))
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                    ->where('participant_name', 'like', '%' . $term . '%')
                    ->orWhere('snippet', 'like', '%' . $term . '%')
                    // WhatsApp chats by number: "wa:96170123456"
                    ->when(ltrim($term, '+') !== '', fn ($n) => $n->orWhere('external_id', 'like', 'wa:%' . ltrim($term, '+') . '%'))))
                ->latest('last_message_at')
                ->paginate(20),
            'chat' => $chat,
            'inboxAccounts' => $socialAccounts,
            'inboxCounts' => SocialConversation::whereIn('social_account_id', $socialIds)->selectRaw('social_account_id, COUNT(*) as n')->groupBy('social_account_id')->pluck('n', 'social_account_id'),
            'inboxAccount' => $inboxIds->count() === 1 && $this->chatAccount !== '' ? $socialAccounts->firstWhere('id', $inboxIds->first()) : null,
            'inboxAwaiting' => count(array_filter($awaitingIds, fn ($id) => $inboxIds->contains((int) ($accountOf[$id] ?? 0)))),
            'chatDays' => $chat ? $chat->messages->groupBy(fn ($m) => $m->sent_at?->toDateString() ?? '') : collect(),
            'responseStats' => $stats,
            'responseSummary' => ResponseTimes::summary($stats),
            'responseByAccount' => $socialAccounts->map(fn ($acc) => [
                'account' => $acc,
                'summary' => ResponseTimes::summary(array_filter($stats, fn ($id) => (int) ($accountOf[$id] ?? 0) === $acc->id, ARRAY_FILTER_USE_KEY)),
            ])->filter(fn ($row) => $row['summary']['conversations'] > 0 || $row['summary']['responses'] > 0)->values(),
        ];
    }

    /**
     * Instagram listening: posts that tagged or mentioned the account(s),
     * competitors' numbers next to ours, and tracked hashtags with their posts.
     */
    protected function listeningData(Company $company, Collection $igIds): array
    {
        $listen = $this->listeningAccount();
        $mentions = SocialMention::with('account')->whereIn('social_account_id', $igIds);
        $ourPosts = $listen ? SocialPost::where('social_account_id', $listen->id)->notStories()->latest('posted_at')->limit((int) config('meta.competitor_posts'))->get() : collect();
        $avg = fn ($key) => $ourPosts->isEmpty() ? null : (int) round($ourPosts->avg($key));

        return [
            'listenAccount' => $listen,
            'mentions' => (clone $mentions)->when($this->mentionKind, fn ($q) => $q->where('kind', $this->mentionKind))->latest('posted_at')->paginate(12),
            'mentionCounts' => (clone $mentions)->selectRaw('kind, COUNT(*) as n')->groupBy('kind')->pluck('n', 'kind'),
            'competitors' => $listen ? $listen->competitors()->orderByDesc('followers')->get() : collect(),
            'ourStats' => $listen ? [
                'followers' => $listen->meta['followers'] ?? null,
                'media_count' => $listen->meta['media_count'] ?? null,
                'posts_30d' => $ourPosts->where('posted_at', '>=', now()->subDays(30))->count(),
                'avg_likes' => $avg('like_count'),
                'avg_comments' => $avg('comment_count'),
                'follower_change' => $this->followerChange($listen, 30),
            ] : null,
            'hashtags' => $listen ? $listen->hashtags()
                ->withCount(['posts', 'posts as top_count' => fn ($q) => $q->where('is_top', true), 'posts as recent_count' => fn ($q) => $q->where('posted_at', '>=', now()->subDay())])
                ->orderBy('name')->get() : collect(),
            'hashtagPosts' => $this->openHashtag && $listen
                ? SocialHashtag::where('social_account_id', $listen->id)->find($this->openHashtag)?->posts()->orderByDesc('is_top')->orderByDesc('like_count')->limit(24)->get() ?? collect()
                : collect(),
            'metaWebhookUrl' => $company->meta_webhook_key ? route('webhooks.meta', $company->meta_webhook_key) : null,
            'metaWebhookKey' => $company->meta_webhook_key,
            'metaWebhookLastAt' => $company->meta_webhook_last_at,
        ];
    }

    /** Followers gained over the last $days days, from Instagram's daily new followers / follows and unfollows. */
    protected function followerChange(SocialAccount $account, int $days): ?int
    {
        $rows = SocialInsight::where('social_account_id', $account->id)->where('date', '>=', now()->subDays($days)->toDateString())
            ->whereIn('metric', ['follows_and_unfollows.follower', 'follows_and_unfollows.non_follower', 'follower_count'])->get();
        if ($rows->whereIn('metric', ['follows_and_unfollows.follower'])->isNotEmpty()) {
            return (int) $rows->where('metric', 'follows_and_unfollows.follower')->sum('value') - (int) $rows->where('metric', 'follows_and_unfollows.non_follower')->sum('value');
        }

        return $rows->isEmpty() ? null : (int) $rows->where('metric', 'follower_count')->sum('value');
    }

    /** Google Ads: figures from AdAnalytics, and the campaign list. */
    protected function googleAdsData(AccountScope $scope): array
    {
        $ads = app(AdAnalytics::class);

        return $ads->google($scope, $this->googleTrend, $this->breakdown, $this->breakdownAd) + [
            'gCampaigns' => $ads->googleCampaigns($scope, $this->adSort)->paginate(15),
        ];
    }

    /**
     * BSB messages first seen in the period: the delivery funnel, per channel,
     * per day and per country, and the message list with its filters.
     */
    protected function bulkData(Collection $ids): array
    {
        $since = now()->startOfDay()->subDays($this->days - 1);
        $inPeriod = fn () => SocialBulkMessage::whereIn('social_account_id', $ids)->where('first_seen_at', '>=', $since);
        // Funnel groups: delivered (read included), still on the way (sent / pending / unknown), failed.
        $group = SocialBulkMessage::groupSql();
        $delivered = "'" . implode("','", SocialBulkMessage::DELIVERED) . "'";
        $failed = "'" . implode("','", SocialBulkMessage::FAILED) . "'";

        $byRoute = $inPeriod()->selectRaw("route, $group as grp, COUNT(*) as n, SUM(status = 'READ') as r")->groupBy('route', 'grp')->get();
        $funnel = fn (Collection $rows) => [
            'total' => (int) $rows->sum('n'),
            'delivered' => (int) $rows->where('grp', 'delivered')->sum('n'),
            'read' => (int) $rows->sum('r'), // WhatsApp only: opened by the recipient
            'progress' => (int) $rows->where('grp', 'progress')->sum('n'),
            'failed' => (int) $rows->where('grp', 'failed')->sum('n'),
        ];

        $dates = collect(CarbonPeriod::create($since, now()->startOfDay()))->map(fn ($d) => $d->toDateString());
        $daily = $inPeriod()->selectRaw("DATE(first_seen_at) as d, $group as grp, COUNT(*) as n")->groupBy('d', 'grp')->get()
            ->groupBy('grp')->map(fn ($rows) => $rows->pluck('n', 'd'));
        $line = fn (string $grp, string $name) => [
            'name' => $name, 'platform' => $grp,
            'data' => $dates->map(fn ($d) => (int) ($daily[$grp][$d] ?? 0))->all(),
            'summary' => (int) collect($daily[$grp] ?? [])->sum(),
        ];

        $term = preg_replace('/\D/', '', $this->smsSearch);
        $list = $inPeriod()->with('account')
            ->when($this->smsRoute, fn ($q) => $q->where('route', $this->smsRoute))
            ->when($this->smsStatus === 'delivered', fn ($q) => $q->whereIn('status', SocialBulkMessage::DELIVERED))
            ->when($this->smsStatus === 'failed', fn ($q) => $q->whereIn('status', SocialBulkMessage::FAILED))
            ->when($this->smsStatus === 'progress', fn ($q) => $q->where(fn ($w) => $w->whereNull('status')
                ->orWhereNotIn('status', array_merge(SocialBulkMessage::DELIVERED, SocialBulkMessage::FAILED))))
            ->when($term !== '', fn ($q) => $q->where('recipient', 'like', '%' . $term . '%'))
            ->latest('first_seen_at')
            ->orderByDesc('id');

        $bsbAccounts = SocialAccount::whereIn('id', $ids)->orderBy('name')->get();
        $staleAfter = now()->subMinutes(max(30, 3 * (int) config('bsb.poll_minutes')));

        // Credit used per day: the drops between balances (top-ups don't count).
        // The last balance before the period is the starting point.
        $used = [];
        foreach ($ids as $id) {
            $start = SocialBalance::where('social_account_id', $id)->where('checked_at', '<', $since)->latest('checked_at')->latest('id')->first();
            $balances = SocialBalance::where('social_account_id', $id)->where('checked_at', '>=', $since)->orderBy('checked_at')->orderBy('id')->get();
            foreach (SocialBalance::usedPerDay($start ? $balances->prepend($start) : $balances) as $day => $u) {
                $used[$day]['sms'] = ($used[$day]['sms'] ?? 0) + $u['sms'];
                $used[$day]['wp'] = ($used[$day]['wp'] ?? 0) + $u['wp'];
            }
        }
        $creditLine = fn (string $route, string $name) => [
            'name' => $name, 'platform' => $route,
            'data' => $dates->map(fn ($d) => round($used[$d][$route] ?? 0, 2))->all(),
            'summary' => round(collect($used)->sum($route), 2),
        ];
        $creditUsed = ['sms' => round(collect($used)->sum('sms'), 2), 'wp' => round(collect($used)->sum('wp'), 2)];
        $sent = $byRoute->groupBy('route')->map->sum('n');

        return [
            'bsbAccounts' => $bsbAccounts,
            'smsFunnel' => $funnel($byRoute),
            'smsByRoute' => collect(SocialBulkMessage::ROUTES)->map(fn ($label, $route) => ['label' => $label] + $funnel($byRoute->where('route', $route)))
                ->filter(fn ($r) => $r['total'] > 0),
            'smsTrend' => [
                'label' => 'Messages',
                'agg' => 'sum',
                'dates' => $dates->all(),
                'series' => [$line('delivered', 'Delivered'), $line('progress', 'On the way'), $line('failed', 'Failed')],
                'colors' => ['#16A34A', '#94A3B8', '#DC2626'],
            ],
            'smsCountries' => $inPeriod()->selectRaw("country, COUNT(*) as n, SUM(status IN ($delivered)) as delivered, SUM(status IN ($failed)) as failed")
                ->groupBy('country')->orderByDesc('n')->limit(10)->get(),
            'smsMessages' => $list->paginate(25),
            'creditUsed' => $creditUsed,
            // Average credit per message, per channel: credit used ÷ messages in the period.
            'creditPerMessage' => [
                'sms' => ($sent['sms'] ?? 0) > 0 && $creditUsed['sms'] > 0 ? round($creditUsed['sms'] / $sent['sms'], 3) : null,
                'wp' => ($sent['wp'] ?? 0) > 0 && $creditUsed['wp'] > 0 ? round($creditUsed['wp'] / $sent['wp'], 3) : null,
            ],
            'creditTrend' => [
                'label' => 'Credit used',
                'agg' => 'sum',
                'dates' => $dates->all(),
                'series' => [$creditLine('sms', 'SMS'), $creditLine('wp', 'WhatsApp')],
                'colors' => ['#7C3AED', '#25D366'],
            ],
            'creditSince' => SocialBalance::whereIn('social_account_id', $ids)->min('checked_at'),
            'smsLogStart' => SocialBulkMessage::whereIn('social_account_id', $ids)->min('first_seen_at'),
            // Automatic checks look stopped when no account was checked recently.
            'smsChecksStale' => $bsbAccounts->isNotEmpty() && $bsbAccounts->every(fn ($a) => !$a->last_synced_at || $a->last_synced_at->lt($staleAfter)),
        ];
    }

    /** Meta ads: figures from AdAnalytics, the ad list, the open ad and lead form entries. */
    protected function adsData(AccountScope $scope): array
    {
        $ads = app(AdAnalytics::class);
        $figures = $ads->meta($scope, $this->metaTrend, $this->breakdown, $this->breakdownAd);
        $since = $figures['adsSince'];

        // Lead form entries of the company's Pages over the period.
        $pageIds = $scope->all->where('platform', SocialAccount::FACEBOOK)->pluck('id');
        $leads = SocialLead::with('account')->whereIn('social_account_id', $pageIds)
            ->when($since, fn ($q) => $q->where('submitted_at', '>=', $since))
            ->latest('submitted_at');

        $adDetail = $this->openAd ? $ads->metaAds($scope)->find($this->openAd) : null;

        return $figures + [
            'ads' => $ads->metaAds($scope, $this->adSort)->paginate(15),
            'leadsOn' => config('meta.leads') || (clone $leads)->exists(),
            'leadTotal' => (clone $leads)->count(),
            'leadList' => $leads->limit(50)->get(),
            'adDetail' => $adDetail,
            'adDetailPost' => $adDetail?->story_id
                ? SocialPost::whereIn('social_account_id', $scope->all->whereIn('platform', SocialAccount::SOCIAL)->pluck('id'))->where('external_id', $adDetail->story_id)->first()
                : null,
        ];
    }
}
