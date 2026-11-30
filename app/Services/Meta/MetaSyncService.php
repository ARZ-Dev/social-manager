<?php

namespace App\Services\Meta;

use App\Models\Social\SocialAccount;
use App\Models\Social\SocialAd;
use App\Models\Social\SocialAdBreakdown;
use App\Models\Social\SocialAdDailyStat;
use App\Models\Social\SocialCompetitor;
use App\Models\Social\SocialConversation;
use App\Models\Social\SocialDemographic;
use App\Models\Social\SocialHashtag;
use App\Models\Social\SocialHashtagPost;
use App\Models\Social\SocialInsight;
use App\Models\Social\SocialLead;
use App\Models\Social\SocialMention;
use App\Models\Social\SocialPost;
use App\Services\Sync\SyncsAccount;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Pulls posts, reels, stories, comments, insights, audience demographics,
 * messages, lead form entries, mentions, competitors, hashtags, ads and their
 * breakdowns for linked accounts and stores them. Each section is independent:
 * a failure (missing permission, deprecated metric...) is recorded as a warning
 * and the rest continues.
 */
class MetaSyncService implements SyncsAccount
{
    /** @var string[] */
    protected array $warnings = [];

    /** @var string[] Metrics Meta rejected during this fetch. */
    protected array $badMetrics = [];

    protected CarbonInterface $since;

    protected MetaClient $meta;

    /** Returns true when the fetch should stop (Stop pressed or a newer fetch took over). */
    protected ?\Closure $shouldStop = null;

    protected ?SyncProgress $progress = null;

    /**
     * Steps of a fetch per platform, with their rough share of the time.
     * Reading posts dominates: every post costs an insights and a comments call.
     */
    protected const STEPS = [
        SocialAccount::FACEBOOK => ['profile' => 2, 'posts' => 48, 'reels' => 8, 'stories' => 3, 'insights' => 14, 'audience' => 4, 'messages' => 15, 'leads' => 6],
        SocialAccount::INSTAGRAM => ['profile' => 2, 'posts' => 44, 'stories' => 3, 'insights' => 7, 'totals' => 14, 'audience' => 9, 'listening' => 9, 'messages' => 12],
        SocialAccount::ADS => ['account' => 2, 'ads' => 40, 'daily' => 13, 'breakdowns' => 45],
    ];

    /** Instagram's story navigation breakdown → the key it is stored under. */
    protected const STORY_NAVIGATION = [
        'tap_forward' => 'taps_forward', 'tap_back' => 'taps_back', 'tap_exit' => 'exits', 'swipe_forward' => 'swipes_forward',
    ];

    /**
     * Fetch one account from $since (default: META_HISTORY_DAYS ago) until today.
     * $shouldStop is checked between steps; when it returns true a SyncStopped
     * exception ends the fetch, keeping what was saved so far.
     * $onProgress(int $percent, string $step) is called as the fetch moves on.
     *
     * @return array{counts: array<string,int>, warnings: string[]}
     */
    public function syncAccount(SocialAccount $account, ?CarbonInterface $since = null, ?callable $shouldStop = null, ?callable $onProgress = null): array
    {
        $this->warnings = [];
        $this->badMetrics = [];
        $this->shouldStop = $shouldStop ? \Closure::fromCallable($shouldStop) : null;

        $steps = self::STEPS[$account->platform] ?? [];
        if ($account->platform === SocialAccount::INSTAGRAM && !$account->parent) {
            unset($steps['messages']); // Instagram DMs need the linked Page
        }
        if (!config('meta.leads')) {
            unset($steps['leads']);
        }
        $this->progress = new SyncProgress($steps, $onProgress ? \Closure::fromCallable($onProgress) : null);

        // Calls go through the owning company's own Meta app.
        try {
            $this->meta = MetaClient::forCompany($account->company);
        } catch (MetaApiException $e) {
            $account->update(['last_sync_error' => $e->getMessage()]);
            return ['counts' => [], 'warnings' => [$e->getMessage()]];
        }

        $this->since = $since
            ? Carbon::instance($since)->startOfDay()
            : now()->subDays(config('meta.history_days'))->startOfDay();
        $counts = [];

        match ($account->platform) {
            SocialAccount::FACEBOOK => $counts = $this->syncFacebook($account),
            SocialAccount::INSTAGRAM => $counts = $this->syncInstagram($account),
            SocialAccount::ADS => $counts = $this->syncAds($account),
        };

        // Remember which period the stored data covers: the Overview uses it to
        // know when a comparison with the previous period is meaningful.
        $meta = $account->fresh()->meta ?? [];
        $from = isset($meta['fetched_from']) ? Carbon::parse($meta['fetched_from'])->min($this->since) : $this->since;
        $account->update([
            'last_synced_at' => now(),
            'last_sync_error' => $this->warnings ? implode("\n", array_slice($this->warnings, 0, 10)) : null,
            'meta' => array_merge($meta, [
                'fetched_from' => $from->toDateString(),
                'last_fetch_since' => $this->since->toDateString(),
            ]),
        ]);

        return ['counts' => $counts, 'warnings' => $this->warnings];
    }

    /**
     * Only the live stories of a Page or Instagram account, with their insights.
     * Run every hour or so (`social:stories`): a story and its numbers are gone
     * 24 hours after it's posted.
     *
     * @return array{counts: array<string,int>, warnings: string[]}
     */
    public function syncStoriesOnly(SocialAccount $account): array
    {
        $this->warnings = [];
        $this->badMetrics = [];
        $this->shouldStop = null;
        $this->progress = null;
        $this->since = now()->subDays(2)->startOfDay();

        try {
            $this->meta = MetaClient::forCompany($account->company);
        } catch (MetaApiException $e) {
            return ['counts' => [], 'warnings' => [$e->getMessage()]];
        }

        $n = 0;
        $this->attempt($account, 'stories', function () use ($account, &$n) {
            $n = $account->platform === SocialAccount::INSTAGRAM
                ? $this->syncInstagramStories($account, (string) $account->access_token)
                : $this->syncFacebookStories($account, (string) $account->access_token);
        });

        return ['counts' => ['stories' => $n], 'warnings' => $this->warnings];
    }

    /**
     * An Instagram account's competitors ('competitors') or hashtags
     * ('hashtags'), read now, e.g. right after one is added. Each item keeps
     * its own error; a missing Meta app throws.
     *
     * @throws MetaApiException
     */
    public function syncListening(SocialAccount $account, string $what): int
    {
        $this->warnings = [];
        $this->badMetrics = [];
        $this->shouldStop = null;
        $this->progress = null;
        $this->since = now()->subDays(30)->startOfDay();
        $this->meta = MetaClient::forCompany($account->company);

        return $what === 'hashtags'
            ? $this->syncHashtags($account, (string) $account->access_token)
            : $this->syncCompetitors($account, (string) $account->access_token);
    }

    // ---------------------------------------------------------------- Facebook

    protected function syncFacebook(SocialAccount $account): array
    {
        $token = $account->access_token;
        $counts = ['posts' => 0, 'comments' => 0, 'reels' => 0, 'stories' => 0, 'insights' => 0, 'audience segments' => 0, 'conversations' => 0];

        $this->progress?->start('profile');
        $this->attempt($account, 'page info', function () use ($account, $token) {
            $info = $this->meta->get($account->external_id, ['fields' => 'name,followers_count,fan_count,picture{url}'], $token);
            $account->update([
                'name' => $info['name'] ?? $account->name,
                'picture_url' => $info['picture']['data']['url'] ?? $account->picture_url,
                'meta' => array_merge($account->meta ?? [], [
                    'followers' => $info['followers_count'] ?? null,
                    'fans' => $info['fan_count'] ?? null,
                ]),
            ]);
        });

        $this->progress?->start('posts');
        $this->attempt($account, 'posts', function () use ($account, $token, &$counts) {
            $posts = $this->meta->paginate($account->external_id . '/posts', [
                'fields' => 'id,message,created_time,permalink_url,full_picture,status_type,shares,'
                    . 'reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0),'
                    . 'attachments{media_type,type,target{id}}',
                'since' => $this->since->timestamp,
                'limit' => 100,
            ], $token);

            foreach ($posts as $item) {
                $this->checkStop();
                $videoId = $this->videoIdOf($item);
                $post = SocialPost::firstOrNew(['social_account_id' => $account->id, 'external_id' => $item['id']]);
                $post->fill([
                    // A post already recognised as a reel keeps that type.
                    'media_type' => $post->media_type === 'REELS' ? 'REELS' : ($item['status_type'] ?? null),
                    'message' => $item['message'] ?? null,
                    'media_url' => $item['full_picture'] ?? null,
                    'permalink' => $item['permalink_url'] ?? null,
                    'posted_at' => isset($item['created_time']) ? Carbon::parse($item['created_time']) : null,
                    'like_count' => $item['reactions']['summary']['total_count'] ?? 0,
                    'comment_count' => $item['comments']['summary']['total_count'] ?? 0,
                    'share_count' => $item['shares']['count'] ?? 0,
                    'meta' => array_filter(array_merge($post->meta ?? [], ['video_id' => $videoId])),
                ])->save();
                $counts['posts']++;

                $counts['comments'] += $this->syncFacebookComments($account, $post, $token);
                $this->syncPostInsights($account, $post, 'facebook_post', $token);
                if ($videoId) {
                    $this->syncPostInsights($account, $post, 'facebook_video', $token);
                }
                $this->progress?->at($this->periodFraction($post->posted_at));
            }
        });

        // Reels and stories are extras: Meta may want permissions this app doesn't ask
        // for (video posts already carry their watch time), so a refusal for that is skipped.
        $this->progress?->start('reels');
        $this->attempt($account, 'reels', fn () => $this->unlessNotAllowed(function () use ($account, $token, &$counts) {
            $counts['reels'] = $this->syncFacebookReels($account, $token);
        }));

        $this->progress?->start('stories');
        $this->attempt($account, 'stories', fn () => $this->unlessNotAllowed(function () use ($account, $token, &$counts) {
            $counts['stories'] = $this->syncFacebookStories($account, $token);
        }));

        $this->progress?->start('insights');
        $this->attempt($account, 'page insights', function () use ($account, $token, &$counts) {
            $counts['insights'] = $this->syncAccountInsights($account, 'facebook_page', $token, 90);
        });

        $this->progress?->start('audience');
        $counts['audience segments'] = $this->syncPageDemographics($account, $token);

        $this->progress?->start('messages');
        $this->attempt($account, 'Messenger conversations', function () use ($account, $token, &$counts) {
            $counts['conversations'] = $this->syncConversations($account, $account->external_id, null, $token);
        });

        if (config('meta.leads')) {
            $this->progress?->start('leads');
            $this->attempt($account, 'lead form entries', function () use ($account, $token, &$counts) {
                $counts['leads'] = $this->syncLeads($account, $token);
            });
        }

        return $counts;
    }

    /** The video behind a Facebook video post, if it is one. */
    protected function videoIdOf(array $item): ?string
    {
        foreach ($item['attachments']['data'] ?? [] as $att) {
            $type = strtolower(($att['media_type'] ?? '') . ' ' . ($att['type'] ?? ''));
            if (str_contains($type, 'video') && !empty($att['target']['id'])) {
                return (string) $att['target']['id'];
            }
        }

        return null;
    }

    protected function syncFacebookComments(SocialAccount $account, SocialPost $post, string $token): int
    {
        if ($post->comment_count == 0) {
            return 0;
        }

        $n = 0;
        $this->attempt($account, "comments on post {$post->external_id}", function () use ($post, $token, &$n) {
            $comments = $this->meta->paginate($post->external_id . '/comments', [
                'fields' => 'id,message,created_time,from{name},like_count,parent{id}',
                'filter' => 'stream',
                'limit' => 100,
            ], $token);

            foreach ($comments as $c) {
                $post->comments()->updateOrCreate(
                    ['external_id' => $c['id']],
                    [
                        'parent_external_id' => $c['parent']['id'] ?? null,
                        'author_name' => $c['from']['name'] ?? null,
                        'message' => $c['message'] ?? null,
                        'like_count' => $c['like_count'] ?? 0,
                        'commented_at' => isset($c['created_time']) ? Carbon::parse($c['created_time']) : null,
                    ]
                );
                $n++;
            }
        });

        return $n;
    }

    /**
     * The Page's reels with their plays and watch time. A reel that also came in
     * as a video post is that post; otherwise it gets its own.
     */
    protected function syncFacebookReels(SocialAccount $account, string $token): int
    {
        $n = 0;
        $reels = $this->meta->paginate($account->external_id . '/video_reels', [
            'fields' => 'id,description,created_time,permalink_url,picture',
            'since' => $this->since->timestamp,
            'limit' => 50,
        ], $token);

        foreach ($reels as $reel) {
            $this->checkStop();
            $created = isset($reel['created_time']) ? Carbon::parse($reel['created_time']) : null;
            if ($created && $created->lt($this->since)) {
                continue;
            }
            $id = (string) $reel['id'];
            $post = SocialPost::where('social_account_id', $account->id)
                ->where(fn ($q) => $q->where('external_id', $id)
                    ->orWhere('external_id', 'like', '%\_' . $id)
                    ->orWhere('meta->video_id', $id))
                ->first()
                ?? new SocialPost(['social_account_id' => $account->id, 'external_id' => $id]);

            $permalink = $reel['permalink_url'] ?? null;
            if ($permalink && str_starts_with($permalink, '/')) {
                $permalink = 'https://www.facebook.com' . $permalink;
            }
            $post->fill([
                'media_type' => 'REELS',
                'message' => $post->message ?? ($reel['description'] ?? null),
                'media_url' => $post->media_url ?? ($reel['picture'] ?? null),
                'permalink' => $post->permalink ?? $permalink,
                'posted_at' => $post->posted_at ?? $created,
                'meta' => array_merge($post->meta ?? [], ['video_id' => $id]),
            ])->save();

            $this->syncPostInsights($account, $post, 'facebook_reel', $token, $id . '/video_insights');
            $n++;
            $this->progress?->at($this->periodFraction($created));
        }

        return $n;
    }

    /** The Page's stories (live and recent), with their views. */
    protected function syncFacebookStories(SocialAccount $account, string $token): int
    {
        $n = 0;
        $stories = $this->meta->paginate($account->external_id . '/stories', [
            'fields' => 'post_id,status,creation_time,media_type,media_id,url',
            'limit' => 50,
        ], $token, 3);

        foreach ($stories as $story) {
            $this->checkStop();
            $created = isset($story['creation_time']) ? Carbon::createFromTimestamp(is_numeric($story['creation_time']) ? $story['creation_time'] : strtotime($story['creation_time'])) : null;
            if ($created && $created->lt($this->since)) {
                continue;
            }
            $id = (string) ($story['post_id'] ?? $story['media_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $post = SocialPost::updateOrCreate(
                ['social_account_id' => $account->id, 'external_id' => $id],
                [
                    'media_type' => SocialPost::STORY,
                    'permalink' => $story['url'] ?? null,
                    'posted_at' => $created,
                    'meta' => array_filter(['story_media_type' => $story['media_type'] ?? null, 'status' => $story['status'] ?? null]),
                ]
            );
            if (!empty($story['post_id'])) {
                $this->syncPostInsights($account, $post, 'facebook_story', $token);
            }
            $n++;
        }

        return $n;
    }

    /**
     * Lead form entries of the Page's forms since the start of the period.
     */
    protected function syncLeads(SocialAccount $account, string $token): int
    {
        $n = 0;
        $forms = iterator_to_array($this->meta->paginate($account->external_id . '/leadgen_forms', ['fields' => 'id,name,status', 'limit' => 100], $token), false);

        foreach ($forms as $i => $form) {
            $this->checkStop();
            $filter = json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $this->since->timestamp]]);
            $leads = $this->meta->paginate($form['id'] . '/leads', [
                'fields' => 'id,created_time,ad_id,ad_name,campaign_name,is_organic,field_data',
                'filtering' => $filter,
                'limit' => 100,
            ], $token);

            foreach ($leads as $lead) {
                $fields = [];
                foreach ($lead['field_data'] ?? [] as $f) {
                    $fields[$f['name'] ?? '?'] = implode(', ', (array) ($f['values'] ?? []));
                }
                SocialLead::updateOrCreate(
                    ['social_account_id' => $account->id, 'external_id' => (string) $lead['id']],
                    [
                        'form_id' => (string) $form['id'],
                        'form_name' => $form['name'] ?? null,
                        'ad_id' => $lead['ad_id'] ?? null,
                        'ad_name' => $lead['ad_name'] ?? null,
                        'campaign_name' => $lead['campaign_name'] ?? null,
                        'is_organic' => (bool) ($lead['is_organic'] ?? false),
                        'fields' => $fields,
                        'submitted_at' => isset($lead['created_time']) ? Carbon::parse($lead['created_time']) : null,
                    ]
                );
                $n++;
            }
            $this->progress?->count($i + 1, count($forms));
        }

        return $n;
    }

    // --------------------------------------------------------------- Instagram

    protected function syncInstagram(SocialAccount $account): array
    {
        $token = $account->access_token;
        $counts = ['posts' => 0, 'comments' => 0, 'stories' => 0, 'insights' => 0, 'audience segments' => 0, 'mentions' => 0, 'conversations' => 0];

        $this->progress?->start('profile');
        $this->attempt($account, 'profile', function () use ($account, $token) {
            $info = $this->meta->get($account->external_id, [
                'fields' => 'username,name,profile_picture_url,followers_count,follows_count,media_count',
            ], $token);
            $account->update([
                'username' => $info['username'] ?? $account->username,
                'name' => $info['name'] ?? $account->name,
                'picture_url' => $info['profile_picture_url'] ?? $account->picture_url,
                'meta' => array_merge($account->meta ?? [], [
                    'followers' => $info['followers_count'] ?? null,
                    'following' => $info['follows_count'] ?? null,
                    'media_count' => $info['media_count'] ?? null,
                ]),
            ]);
        });

        $this->progress?->start('posts');
        $this->attempt($account, 'media', function () use ($account, $token, &$counts) {
            $media = $this->meta->paginate($account->external_id . '/media', [
                'fields' => 'id,caption,media_type,media_product_type,media_url,thumbnail_url,permalink,timestamp,like_count,comments_count,is_shared_to_feed',
                'since' => $this->since->timestamp,
                'limit' => 100,
            ], $token);

            foreach ($media as $item) {
                $this->checkStop();
                $type = $item['media_product_type'] ?? $item['media_type'] ?? null;
                $post = SocialPost::updateOrCreate(
                    ['social_account_id' => $account->id, 'external_id' => $item['id']],
                    [
                        'media_type' => $type,
                        'is_shared_to_feed' => $type === 'REELS' && array_key_exists('is_shared_to_feed', $item) ? (bool) $item['is_shared_to_feed'] : null,
                        'message' => $item['caption'] ?? null,
                        'media_url' => $item['media_url'] ?? null,
                        'thumbnail_url' => $item['thumbnail_url'] ?? null,
                        'permalink' => $item['permalink'] ?? null,
                        'posted_at' => isset($item['timestamp']) ? Carbon::parse($item['timestamp']) : null,
                        'like_count' => $item['like_count'] ?? 0,
                        'comment_count' => $item['comments_count'] ?? 0,
                    ]
                );
                $counts['posts']++;

                $counts['comments'] += $this->syncInstagramComments($account, $post, $token);
                $this->syncInstagramMediaInsights($account, $post, $token);
                $this->progress?->at($this->periodFraction($post->posted_at));
            }
        });

        $this->progress?->start('stories');
        $this->attempt($account, 'stories', function () use ($account, $token, &$counts) {
            $counts['stories'] = $this->syncInstagramStories($account, $token);
        });

        // Instagram allows at most 30 days per insights request.
        $this->progress?->start('insights');
        $this->attempt($account, 'account insights', function () use ($account, $token, &$counts) {
            $counts['insights'] = $this->syncAccountInsights($account, 'instagram_account', $token, 30);
        });

        $this->progress?->start('totals');
        $counts['insights'] += $this->syncInstagramDailyTotals($account, $token);

        $this->progress?->start('audience');
        $counts['audience segments'] = $this->syncInstagramDemographics($account, $token);
        $this->attempt($account, 'followers online', function () use ($account, $token, &$counts) {
            $counts['audience segments'] += $this->syncOnlineFollowers($account, $token);
        });

        $this->progress?->start('listening');
        $this->attempt($account, 'tagged posts', function () use ($account, $token, &$counts) {
            $counts['mentions'] = $this->syncTags($account, $token);
        });
        $this->progress?->at(0.2);
        $this->syncCompetitors($account, $token);
        $this->progress?->at(0.5);
        $this->syncHashtags($account, $token);

        // Instagram DMs are read through the linked Facebook Page.
        if ($account->parent) {
            $this->progress?->start('messages');
            $this->attempt($account, 'Instagram conversations', function () use ($account, $token, &$counts) {
                try {
                    $counts['conversations'] = $this->syncConversations($account, $account->parent->external_id, 'instagram', $token);
                } catch (MetaApiException $e) {
                    // Meta's generic "unknown error" (code 1) here means the account
                    // doesn't let apps read its inbox. Only its owner can change that.
                    if ($e->getCode() !== 1) {
                        throw $e;
                    }
                    throw new MetaApiException(rtrim($e->getMessage(), '.') . '. In the Instagram app, turn on Settings → Messages and story replies → Message controls → Connected tools → "Allow access to messages", then fetch again.', 1, $e);
                }
            });
        }

        return $counts;
    }

    protected function syncInstagramComments(SocialAccount $account, SocialPost $post, string $token): int
    {
        if ($post->comment_count == 0) {
            return 0;
        }

        $n = 0;
        $this->attempt($account, "comments on media {$post->external_id}", function () use ($post, $token, &$n) {
            $comments = $this->meta->paginate($post->external_id . '/comments', [
                'fields' => 'id,text,timestamp,username,like_count,replies{id,text,timestamp,username,like_count}',
                'limit' => 100,
            ], $token);

            $store = function (array $c, ?string $parent) use ($post, &$n) {
                $post->comments()->updateOrCreate(
                    ['external_id' => $c['id']],
                    [
                        'parent_external_id' => $parent,
                        'author_name' => $c['username'] ?? null,
                        'message' => $c['text'] ?? null,
                        'like_count' => $c['like_count'] ?? 0,
                        'commented_at' => isset($c['timestamp']) ? Carbon::parse($c['timestamp']) : null,
                    ]
                );
                $n++;
            };

            foreach ($comments as $c) {
                $store($c, null);
                foreach ($c['replies']['data'] ?? [] as $reply) {
                    $store($reply, $c['id']);
                }
            }
        });

        return $n;
    }

    /** A post's or reel's metrics, by its product type (feed posts and reels support different ones). */
    protected function syncInstagramMediaInsights(SocialAccount $account, SocialPost $post, string $token): void
    {
        $type = strtoupper((string) $post->media_type);
        $set = config("meta.metrics.instagram_media.$type") ? $type : (in_array($type, ['IMAGE', 'VIDEO', 'CAROUSEL_ALBUM']) ? 'FEED' : null);
        if ($set) {
            $this->syncPostInsights($account, $post, "instagram_media.$set", $token);
        }
    }

    /**
     * The account's live stories (Instagram keeps them 24 hours) with their
     * reach, views, replies, shares and taps forward / back / exits.
     */
    protected function syncInstagramStories(SocialAccount $account, string $token): int
    {
        $n = 0;
        $stories = $this->meta->paginate($account->external_id . '/stories', [
            'fields' => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp',
            'limit' => 50,
        ], $token, 3);

        foreach ($stories as $item) {
            $this->checkStop();
            $post = SocialPost::firstOrNew(['social_account_id' => $account->id, 'external_id' => $item['id']]);
            $post->fill([
                'media_type' => SocialPost::STORY,
                'message' => $item['caption'] ?? null,
                // The media link expires: keep the first one, it's what the list shows.
                'media_url' => $item['media_url'] ?? $post->media_url,
                'thumbnail_url' => $item['thumbnail_url'] ?? $post->thumbnail_url,
                'permalink' => $item['permalink'] ?? $post->permalink,
                'posted_at' => isset($item['timestamp']) ? Carbon::parse($item['timestamp']) : $post->posted_at,
                'meta' => array_filter(array_merge($post->meta ?? [], ['story_media_type' => $item['media_type'] ?? null])),
            ])->save();

            $this->syncPostInsights($account, $post, 'instagram_media.STORY', $token);
            $this->syncStoryNavigation($account, $post, $token);
            $n++;
        }

        return $n;
    }

    /** Taps forward / back, exits and swipes on one story. */
    protected function syncStoryNavigation(SocialAccount $account, SocialPost $post, string $token): void
    {
        if (in_array('story.navigation', $this->badMetrics, true)) {
            return;
        }

        try {
            $res = $this->meta->get($post->external_id . '/insights', [
                'metric' => 'navigation',
                'breakdown' => 'story_navigation_action_type',
            ], $token);
        } catch (MetaApiException $e) {
            if (!$this->isQuiet($e)) {
                $this->badMetrics[] = 'story.navigation';
                $this->warnOnce($account, "story metric 'navigation'", $e);
            }
            return;
        }

        $values = $post->insights ?? [];
        foreach ($this->segments($res, 'story_navigation_action_type') as $action => $value) {
            $key = self::STORY_NAVIGATION[strtolower($action)] ?? null;
            if ($key) {
                $values[$key] = $value;
            }
        }
        $post->update(['insights' => $values]);
    }

    /**
     * Account metrics Meta only gives as a total for a period (profile views,
     * website and contact button taps, follows and unfollows, reach from
     * followers and non-followers), read one day at a time and stored per day.
     *
     * Days already read stay as they are, except the last three (Meta can take
     * up to 48 hours to settle them). The days covered are kept in the account's
     * meta (daily_totals.from / .until).
     */
    protected function syncInstagramDailyTotals(SocialAccount $account, string $token): int
    {
        $tz = 'America/Los_Angeles'; // Meta's insights day
        $yesterday = now($tz)->startOfDay()->subDay();
        $first = Carbon::parse($this->since->toDateString(), $tz)
            ->max(now($tz)->startOfDay()->subDays((int) config('meta.instagram_daily_totals_days')));
        if ($first->gt($yesterday)) {
            return 0;
        }

        $done = $account->fresh()->meta['daily_totals'] ?? null;
        $doneFrom = isset($done['from']) ? Carbon::parse($done['from'], $tz) : null;
        $doneUntil = isset($done['until']) ? Carbon::parse($done['until'], $tz)->subDays(3) : null;
        $days = collect(CarbonPeriod::create($first, $yesterday))
            ->reject(fn ($d) => $doneFrom && $doneUntil && $d->gte($doneFrom) && $d->lte($doneUntil))
            ->values();

        $groups = config('meta.instagram_daily_totals');
        $skip = []; // groups Meta refused this run
        $complete = true;
        $n = 0;

        foreach ($days as $i => $day) {
            $this->checkStop();
            foreach ($groups as $g => $group) {
                if (isset($skip[$g])) {
                    continue;
                }
                $params = [
                    'metric' => implode(',', $group['metrics']),
                    'period' => 'day',
                    'metric_type' => 'total_value',
                    'since' => $day->getTimestamp(),
                    'until' => $day->copy()->addDay()->getTimestamp(),
                ];
                if ($group['breakdown']) {
                    $params['breakdown'] = $group['breakdown'];
                }

                try {
                    $res = $this->meta->get($account->external_id . '/insights', $params, $token);
                } catch (MetaApiException $e) {
                    $skip[$g] = true;
                    if (!($group['optional'] ?? false) && !$this->isQuiet($e)) {
                        $complete = false;
                        $this->warnOnce($account, "account metric '" . implode("', '", $group['metrics']) . "'", $e);
                    }
                    continue;
                }

                foreach ($res['data'] ?? [] as $row) {
                    $name = $row['name'] ?? null;
                    if (!$name) {
                        continue;
                    }
                    $values = [];
                    if ($group['breakdown']) {
                        foreach ($this->segments(['data' => [$row]], $group['breakdown']) as $segment => $value) {
                            $values[$name . '.' . strtolower($segment)] = $value;
                        }
                        if ($group['total'] ?? false) {
                            $values[$name] = (int) ($row['total_value']['value'] ?? array_sum($values));
                        }
                    } else {
                        $values[$name] = (int) ($row['total_value']['value'] ?? $row['values'][0]['value'] ?? 0);
                    }
                    foreach ($values as $metric => $value) {
                        SocialInsight::updateOrCreate(
                            ['social_account_id' => $account->id, 'metric' => $metric, 'date' => $day->toDateString()],
                            ['value' => (int) $value]
                        );
                        $n++;
                    }
                }
            }
            $this->progress?->count($i + 1, $days->count());
        }

        // Remember the days read, unless part of them failed.
        if ($complete && $days->isNotEmpty()) {
            $meta = $account->fresh()->meta ?? [];
            $from = $doneFrom ? $doneFrom->min($first) : $first;
            $account->update(['meta' => array_merge($meta, ['daily_totals' => [
                'from' => $from->toDateString(),
                'until' => $yesterday->toDateString(),
            ]])]);
        }

        return $n;
    }

    // ---------------------------------------------------------- Instagram listening

    /** Posts other accounts tagged this account in, since the start of the period. */
    protected function syncTags(SocialAccount $account, string $token): int
    {
        $n = 0;
        $tags = $this->meta->paginate($account->external_id . '/tags', [
            'fields' => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,username,like_count,comments_count',
            'posted_after' => $this->since->toIso8601String(),
            'limit' => 50,
        ], $token, 10);

        foreach ($tags as $item) {
            $this->checkStop();
            $posted = isset($item['timestamp']) ? Carbon::parse($item['timestamp']) : null;
            if ($posted && $posted->lt($this->since)) {
                continue;
            }
            SocialMention::updateOrCreate(
                ['social_account_id' => $account->id, 'external_id' => (string) $item['id'], 'kind' => 'tag'],
                [
                    'username' => $item['username'] ?? null,
                    'caption' => $item['caption'] ?? null,
                    'media_type' => $item['media_type'] ?? null,
                    'media_url' => $item['thumbnail_url'] ?? $item['media_url'] ?? null,
                    'permalink' => $item['permalink'] ?? null,
                    'like_count' => $item['like_count'] ?? 0,
                    'comment_count' => $item['comments_count'] ?? 0,
                    'posted_at' => $posted,
                ]
            );
            $n++;
        }

        return $n;
    }

    /**
     * Each tracked competitor's followers, post count and recent posts, through
     * Business Discovery. A failure is kept on the competitor, not as a warning.
     */
    public function syncCompetitors(SocialAccount $account, string $token): int
    {
        $n = 0;
        $limit = (int) config('meta.competitor_posts');
        foreach ($account->competitors()->get() as $competitor) {
            $this->checkStop();
            $username = $competitor->username;
            try {
                $res = $this->meta->get($account->external_id, [
                    'fields' => "business_discovery.username($username){username,name,profile_picture_url,followers_count,media_count,"
                        . "media.limit($limit){id,caption,like_count,comments_count,view_count,media_type,media_product_type,permalink,timestamp,media_url,thumbnail_url}}",
                ], $token);
            } catch (MetaApiException $e) {
                $competitor->update(['error' => mb_substr($e->getMessage(), 0, 500), 'fetched_at' => now()]);
                continue;
            }

            $bd = $res['business_discovery'] ?? [];
            $media = collect($bd['media']['data'] ?? []);
            $recent = $media->filter(fn ($m) => isset($m['timestamp']) && Carbon::parse($m['timestamp'])->gte(now()->subDays(30)));
            $avg = fn ($list, $key) => $list->isEmpty() ? null : (int) round($list->avg(fn ($m) => (int) ($m[$key] ?? 0)));
            $history = $competitor->history ?? [];
            if (isset($bd['followers_count'])) {
                $history[now()->toDateString()] = (int) $bd['followers_count'];
                ksort($history);
                $history = array_slice($history, -400, null, true);
            }

            $competitor->update([
                'name' => $bd['name'] ?? $competitor->name,
                'picture_url' => $bd['profile_picture_url'] ?? $competitor->picture_url,
                'followers' => $bd['followers_count'] ?? $competitor->followers,
                'media_count' => $bd['media_count'] ?? $competitor->media_count,
                'history' => $history,
                'stats' => [
                    'posts_30d' => $recent->count(),
                    'avg_likes' => $avg($media, 'like_count'),
                    'avg_comments' => $avg($media, 'comments_count'),
                    'avg_views' => $media->contains(fn ($m) => isset($m['view_count'])) ? $avg($media->filter(fn ($m) => isset($m['view_count'])), 'view_count') : null,
                    'sample' => $media->count(),
                    'last_post_at' => $media->pluck('timestamp')->filter()->max(),
                    'top' => $media->sortByDesc(fn ($m) => (int) ($m['like_count'] ?? 0) + (int) ($m['comments_count'] ?? 0))->take(3)->map(fn ($m) => [
                        'caption' => mb_substr((string) ($m['caption'] ?? ''), 0, 200),
                        'likes' => (int) ($m['like_count'] ?? 0),
                        'comments' => (int) ($m['comments_count'] ?? 0),
                        'permalink' => $m['permalink'] ?? null,
                        'image' => $m['thumbnail_url'] ?? $m['media_url'] ?? null,
                        'type' => $m['media_product_type'] ?? $m['media_type'] ?? null,
                        'posted_at' => $m['timestamp'] ?? null,
                    ])->values()->all(),
                ],
                'fetched_at' => now(),
                'error' => null,
            ]);
            $n++;
        }

        return $n;
    }

    /**
     * Top and recent public posts of each tracked hashtag. Instagram allows 30
     * different hashtags per account in 7 days. A failure is kept on the hashtag.
     */
    public function syncHashtags(SocialAccount $account, string $token): int
    {
        $n = 0;
        $fields = 'id,caption,media_type,media_url,permalink,timestamp,like_count,comments_count';
        $limit = (int) config('meta.hashtag_posts');

        foreach ($account->hashtags()->get() as $hashtag) {
            $this->checkStop();
            try {
                if (!$hashtag->external_id) {
                    $found = $this->meta->get('ig_hashtag_search', ['user_id' => $account->external_id, 'q' => $hashtag->name], $token);
                    $id = $found['data'][0]['id'] ?? null;
                    if (!$id) {
                        throw new MetaApiException('Instagram has no hashtag #' . $hashtag->name . '.');
                    }
                    $hashtag->update(['external_id' => (string) $id]);
                }

                $top = $this->meta->get($hashtag->external_id . '/top_media', ['user_id' => $account->external_id, 'fields' => $fields, 'limit' => $limit], $token)['data'] ?? [];
                $recent = $this->meta->get($hashtag->external_id . '/recent_media', ['user_id' => $account->external_id, 'fields' => $fields, 'limit' => $limit], $token)['data'] ?? [];
            } catch (MetaApiException $e) {
                $hashtag->update(['error' => mb_substr($e->getMessage(), 0, 500), 'fetched_at' => now()]);
                continue;
            }

            DB::transaction(function () use ($hashtag, $top, $recent) {
                $hashtag->posts()->update(['is_top' => false]);
                $topIds = array_map(fn ($m) => (string) $m['id'], $top);
                foreach (array_merge($recent, $top) as $m) {
                    SocialHashtagPost::updateOrCreate(
                        ['social_hashtag_id' => $hashtag->id, 'external_id' => (string) $m['id']],
                        [
                            'is_top' => in_array((string) $m['id'], $topIds, true),
                            'caption' => $m['caption'] ?? null,
                            'media_type' => $m['media_type'] ?? null,
                            'media_url' => $m['media_url'] ?? null,
                            'permalink' => $m['permalink'] ?? null,
                            'like_count' => $m['like_count'] ?? 0,
                            'comment_count' => $m['comments_count'] ?? 0,
                            'posted_at' => isset($m['timestamp']) ? Carbon::parse($m['timestamp']) : null,
                        ]
                    );
                }
                // Recent posts are kept for 30 days.
                $hashtag->posts()->where('is_top', false)->where('posted_at', '<', now()->subDays(30))->delete();
            });
            $hashtag->update(['fetched_at' => now(), 'error' => null]);
            $n++;
        }

        return $n;
    }

    // ---------------------------------------------------------------- Shared

    /**
     * Lifetime metrics for one post, stored as metric => value on the post.
     * All metrics go in one request; if Meta rejects it (one retired or
     * unsupported metric fails the whole call), they are retried one by one so
     * the rest still come through, and the rejected one is skipped from then on.
     * $path defaults to the post's own insights (Facebook reels use video_insights).
     */
    protected function syncPostInsights(SocialAccount $account, SocialPost $post, string $metricSet, string $token, ?string $path = null): void
    {
        $values = $post->insights ?? [];
        $metrics = array_values(array_filter(
            config("meta.metrics.$metricSet") ?? [],
            fn ($m) => !in_array("$metricSet.$m", $this->badMetrics)
        ));
        if (!$metrics) {
            return;
        }
        $path ??= $post->external_id . '/insights';

        $aliases = config('meta.metric_aliases.' . strtok($metricSet, '.'), []);
        $collect = function (array $res) use (&$values, $aliases) {
            foreach ($res['data'] ?? [] as $row) {
                $value = $row['values'][0]['value'] ?? $row['total_value']['value'] ?? null;
                $name = strtolower($row['name']);
                // Breakdown metrics (e.g. reactions by type) come back as arrays: sum them.
                $values[$aliases[$name] ?? $name] = is_array($value) ? array_sum($value) : $value;
            }
        };

        try {
            $collect($this->meta->get($path, ['metric' => implode(',', $metrics)], $token));
        } catch (MetaApiException $e) {
            if (!$this->isQuiet($e)) {
                foreach ($metrics as $metric) {
                    try {
                        $collect($this->meta->get($path, ['metric' => $metric], $token));
                    } catch (MetaApiException $e) {
                        if ($this->isQuiet($e)) {
                            continue;
                        }
                        $this->badMetrics[] = "$metricSet.$metric";
                        $this->warnOnce($account, "post metric '$metric'", $e);
                    }
                }
            }
        }

        $post->update(['insights' => $values]);
    }

    /**
     * Daily account metrics over the history window, chunked by $maxDays per request.
     */
    protected function syncAccountInsights(SocialAccount $account, string $metricSet, string $token, int $maxDays): int
    {
        $n = 0;
        $end = now(); // fixed once, so the loop always terminates
        $recentOnly = config("meta.recent_only.$metricSet", []);
        $metrics = array_values(config("meta.metrics.$metricSet"));

        foreach ($metrics as $i => $metric) {
            $from = $this->since->copy();
            $until = $end;
            if (isset($recentOnly[$metric])) {
                // Only the last N days, today excluded, in Meta's Insights day
                // (Pacific time). One day of margin so the edge is never rejected.
                $until = now('America/Los_Angeles')->startOfDay();
                $from = $from->max($until->copy()->subDays($recentOnly[$metric] - 1));
            }
            $first = $from->getTimestamp();
            $span = max(1, $until->getTimestamp() - $first);
            try {
                while ($from->lt($until)) {
                    $this->checkStop();
                    $to = $from->copy()->addDays($maxDays)->min($until);
                    $res = $this->meta->get($account->external_id . '/insights', [
                        'metric' => $metric,
                        'period' => 'day',
                        'since' => $from->timestamp,
                        'until' => $to->timestamp,
                    ], $token);

                    foreach ($res['data'] ?? [] as $row) {
                        foreach ($row['values'] ?? [] as $v) {
                            if (!isset($v['end_time'])) {
                                continue;
                            }
                            $value = $v['value'] ?? 0;
                            SocialInsight::updateOrCreate(
                                [
                                    'social_account_id' => $account->id,
                                    'metric' => $row['name'],
                                    'date' => Carbon::parse($v['end_time'])->subDay()->toDateString(),
                                ],
                                ['value' => is_array($value) ? array_sum($value) : (int) $value]
                            );
                            $n++;
                        }
                    }
                    $from = $to;
                    $this->progress?->at(($i + ($from->getTimestamp() - $first) / $span) / count($metrics));
                }
            } catch (MetaApiException $e) {
                if (!$this->isQuiet($e)) {
                    $this->warnOnce($account, "account metric '$metric'", $e);
                }
            }
            $this->progress?->count($i + 1, count($metrics));
        }

        return $n;
    }

    // ------------------------------------------------------------ Audience

    /**
     * Followers by country and city of a Facebook Page.
     */
    protected function syncPageDemographics(SocialAccount $account, string $token): int
    {
        $n = 0;
        $requests = config('meta.demographics.facebook_page');
        $done = 0;

        foreach ($requests as $metric => $dimension) {
            $this->checkStop();
            try {
                $res = $this->meta->get($account->external_id . '/insights', ['metric' => $metric], $token);
                $n += $this->storeDemographics($account, $metric, $dimension, $this->segments($res, $dimension));
            } catch (MetaApiException $e) {
                $this->warnOnce($account, "audience metric '$metric'", $e);
            }
            $this->progress?->count(++$done, count($requests));
        }

        return $n;
    }

    /**
     * Followers, engaged and reached audience of an Instagram account by age,
     * gender, country and city. One request per metric and breakdown.
     */
    protected function syncInstagramDemographics(SocialAccount $account, string $token): int
    {
        $cfg = config('meta.demographics.instagram_account');
        $n = 0;
        $requests = count($cfg['metrics']) * count($cfg['breakdowns']);
        $done = 0;

        foreach ($cfg['metrics'] as $metric) {
            foreach ($cfg['breakdowns'] as $dimension) {
                $this->checkStop();
                try {
                    $res = $this->meta->get($account->external_id . '/insights', [
                        'metric' => $metric,
                        'period' => 'lifetime',
                        'metric_type' => 'total_value',
                        'timeframe' => $cfg['timeframe'],
                        'breakdown' => $dimension,
                    ], $token);
                    $n += $this->storeDemographics($account, $metric, $dimension, $this->segments($res, $dimension));
                } catch (MetaApiException $e) {
                    // Under Meta's 100 followers / engagements threshold there is
                    // simply no data yet: not an error, so no warning.
                    if (in_array($metric, $cfg['optional'] ?? [], true)) {
                        $done += count($cfg['breakdowns']) - array_search($dimension, $cfg['breakdowns']) - 1;
                        $this->progress?->count(++$done, $requests);
                        break; // refused for one breakdown: the others won't do better
                    }
                    if (!$this->isQuiet($e)) {
                        $this->warnOnce($account, "audience metric '$metric'", $e);
                    }
                }
                $this->progress?->count(++$done, $requests);
            }
        }

        return $n;
    }

    /**
     * When followers are on Instagram: the average number online at each hour of
     * the day over the last 30 days, stored as demographics (online_followers ·
     * hour · 0-23). Hours are in Meta's Pacific time, as Instagram reports them.
     */
    protected function syncOnlineFollowers(SocialAccount $account, string $token): int
    {
        try {
            $res = $this->meta->get($account->external_id . '/insights', [
                'metric' => 'online_followers',
                'period' => 'lifetime',
                'since' => now()->subDays(29)->startOfDay()->timestamp,
                'until' => now()->timestamp,
            ], $token);
        } catch (MetaApiException $e) {
            if ($this->isQuiet($e)) {
                return 0;
            }
            throw $e;
        }

        $sums = [];
        $days = [];
        foreach ($res['data'] ?? [] as $row) {
            foreach ($row['values'] ?? [] as $v) {
                if (!is_array($v['value'] ?? null) || !$v['value']) {
                    continue;
                }
                $days[] = true;
                foreach ($v['value'] as $hour => $count) {
                    $sums[(string) (int) $hour] = ($sums[(string) (int) $hour] ?? 0) + (int) $count;
                }
            }
        }
        if (!$days) {
            return 0;
        }

        return $this->storeDemographics($account, 'online_followers', 'hour', array_map(fn ($s) => (int) round($s / count($days)), $sums));
    }

    /**
     * Turn a demographics response into [segment => count]. Handles both shapes:
     * Instagram's total_value.breakdowns and the Page metrics' map of
     * segment => count in values[].value (the latest one wins).
     *
     * @return array<string,int>
     */
    protected function segments(array $res, string $dimension): array
    {
        $out = [];

        foreach ($res['data'] ?? [] as $row) {
            foreach ($row['total_value']['breakdowns'] ?? [] as $breakdown) {
                $i = array_search($dimension, $breakdown['dimension_keys'] ?? [], true);
                foreach ($breakdown['results'] ?? [] as $result) {
                    $values = $result['dimension_values'] ?? [];
                    $segment = $i !== false ? ($values[$i] ?? null) : ($values ? $values[count($values) - 1] : null);
                    if ($segment !== null && $segment !== '') {
                        $out[$segment] = ($out[$segment] ?? 0) + (int) ($result['value'] ?? 0);
                    }
                }
            }

            $latest = collect($row['values'] ?? [])->last(fn ($v) => is_array($v['value'] ?? null) && $v['value']);
            foreach ($latest['value'] ?? [] as $segment => $value) {
                $out[(string) $segment] = (int) $value;
            }
        }

        return $out;
    }

    /**
     * Replace an account's snapshot for one metric and dimension.
     */
    protected function storeDemographics(SocialAccount $account, string $metric, string $dimension, array $segments): int
    {
        $now = now();
        $rows = [];
        foreach ($segments as $segment => $value) {
            $rows[] = [
                'social_account_id' => $account->id,
                'metric' => $metric,
                'dimension' => $dimension,
                'segment' => mb_substr((string) $segment, 0, 150),
                'value' => $value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($account, $metric, $dimension, $rows) {
            SocialDemographic::where('social_account_id', $account->id)
                ->where('metric', $metric)
                ->where('dimension', $dimension)
                ->delete();
            // Upsert, not insert: segments that differ only by accent, case or a
            // trailing space are one key to MySQL. Their counts are added up.
            foreach (array_chunk($rows, 500) as $chunk) {
                SocialDemographic::upsert(
                    $chunk,
                    ['social_account_id', 'metric', 'dimension', 'segment'],
                    ['value' => DB::raw('`value` + VALUES(`value`)'), 'updated_at']
                );
            }
        });

        return count($rows);
    }

    /**
     * Conversations of a Page (Messenger) or its Instagram inbox, with recent messages.
     */
    protected function syncConversations(SocialAccount $account, string $pageId, ?string $platform, string $token): int
    {
        $params = [
            'fields' => 'id,updated_time,participants,messages.limit(50){id,message,from,created_time}',
            'limit' => 50,
        ];
        if ($platform) {
            $params['platform'] = $platform;
        }

        $selfIds = array_filter([$pageId, $account->external_id]);
        $n = 0;

        foreach ($this->meta->paginate($pageId . '/conversations', $params, $token) as $conv) {
            $this->checkStop();
            $updated = isset($conv['updated_time']) ? Carbon::parse($conv['updated_time']) : null;
            if ($updated && $updated->lt($this->since)) {
                break; // newest first; the rest are older than the window
            }

            $other = collect($conv['participants']['data'] ?? [])
                ->first(fn ($p) => !in_array($p['id'] ?? null, $selfIds));
            $messages = $conv['messages']['data'] ?? [];

            $conversation = SocialConversation::updateOrCreate(
                ['social_account_id' => $account->id, 'external_id' => $conv['id']],
                [
                    'participant_name' => $other['name'] ?? $other['username'] ?? null,
                    'snippet' => $messages[0]['message'] ?? null,
                    'last_message_at' => $updated,
                ]
            );

            foreach ($messages as $m) {
                $conversation->messages()->updateOrCreate(
                    ['external_id' => $m['id']],
                    [
                        'from_name' => $m['from']['name'] ?? $m['from']['username'] ?? null,
                        'from_id' => $m['from']['id'] ?? null,
                        'from_page' => in_array($m['from']['id'] ?? null, $selfIds),
                        'message' => $m['message'] ?? null,
                        'sent_at' => isset($m['created_time']) ? Carbon::parse($m['created_time']) : null,
                    ]
                );
            }
            $n++;
            $this->progress?->at($this->periodFraction($updated));
        }

        return $n;
    }

    // ------------------------------------------------------------------- Ads

    protected function syncAds(SocialAccount $account): array
    {
        $counts = ['ads' => 0, 'days' => 0, 'ad breakdown rows' => 0];

        if ($account->token_expires_at && $account->token_expires_at->isPast()) {
            $this->warnings[] = 'Ad account access expired. Reconnect Facebook to renew it.';
            return $counts;
        }

        $this->progress?->start('account');
        $this->attempt($account, 'ad account details', function () use ($account) {
            $info = $this->meta->get($account->external_id, ['fields' => 'currency,account_status,amount_spent,balance,spend_cap'], $account->access_token);
            $currency = $info['currency'] ?? $account->meta['currency'] ?? null;
            $account->update(['meta' => array_merge($account->fresh()->meta ?? [], [
                'currency' => $currency,
                'account_status' => $info['account_status'] ?? null,
                'amount_spent' => MetaClient::money($info['amount_spent'] ?? null, $currency),
                'balance' => MetaClient::money($info['balance'] ?? null, $currency),
                // 0 means no spending limit.
                'spend_cap' => ($cap = MetaClient::money($info['spend_cap'] ?? null, $currency)) ? $cap : null,
            ])]);
        });
        $currency = $account->fresh()->meta['currency'] ?? null;

        $this->progress?->start('ads');
        $this->attempt($account, 'boosts / ads', function () use ($account, $currency, &$counts) {
            foreach ($this->fetchAds($account) as $ad) {
                $this->checkStop();
                $stats = $ad['insights']['data'][0] ?? [];
                $setup = $this->adSetup($ad, $currency);
                $extra = $this->adStats($stats);
                SocialAd::updateOrCreate(
                    ['social_account_id' => $account->id, 'external_id' => $ad['id']],
                    [
                        'name' => $ad['name'] ?? null,
                        'status' => $ad['status'] ?? null,
                        'effective_status' => $ad['effective_status'] ?? null,
                        'campaign_name' => $ad['campaign']['name'] ?? null,
                        'objective' => $ad['campaign']['objective'] ?? null,
                        'story_id' => $ad['creative']['effective_object_story_id'] ?? $ad['creative']['effective_instagram_media_id'] ?? null,
                        'spend' => $stats['spend'] ?? 0,
                        'impressions' => $stats['impressions'] ?? 0,
                        'reach' => $stats['reach'] ?? 0,
                        'clicks' => $stats['clicks'] ?? 0,
                        'conversion_value' => $extra['purchase_value'] ?? 0,
                        'video_views' => (int) ($extra['video_plays'] ?? 0),
                        'started_at' => isset($ad['created_time']) ? Carbon::parse($ad['created_time']) : null,
                        'budget' => $setup['budget'],
                        'budget_period' => $setup['budget_period'],
                        'bid_strategy' => $setup['bid_strategy'],
                        'ended_at' => $setup['ended_at'],
                        'setup' => $setup['setup'] ?: null,
                        'creative' => $this->adCreative($ad['creative'] ?? []) ?: null,
                        'stats' => $extra ?: null,
                    ]
                );
                $counts['ads']++;
                // Meta doesn't say how many ads there are: creep toward the end of the step.
                $this->progress?->at($counts['ads'] / ($counts['ads'] + 20));
            }
        });

        $this->progress?->start('daily');
        $this->attempt($account, 'daily ad results', function () use ($account, &$counts) {
            $counts['days'] = $this->syncAdDaily($account);
        });

        $this->progress?->start('breakdowns');
        $breakdownSets = config('meta.ad_breakdowns');
        $done = 0;
        foreach ($breakdownSets as $name => $breakdowns) {
            $this->attempt($account, "ad breakdown '$name'", function () use ($account, $name, $breakdowns, &$counts) {
                $counts['ad breakdown rows'] += $this->syncAdBreakdown($account, $name, $breakdowns);
            });
            $this->progress?->count(++$done, count($breakdownSets));
        }

        return $counts;
    }

    /**
     * The ad account's ads updated in the period, with campaign, ad set, creative
     * and results. If Meta refuses the full field list, the basic one is used
     * (and a warning says the extra details are missing).
     */
    protected function fetchAds(SocialAccount $account): array
    {
        $range = json_encode(['since' => $this->since->toDateString(), 'until' => now()->toDateString()]);
        $params = fn (string $fields) => [
            'fields' => $fields,
            'filtering' => json_encode([[
                'field' => 'updated_time', 'operator' => 'GREATER_THAN', 'value' => $this->since->timestamp,
            ]]),
            'limit' => 100,
        ];

        $full = 'id,name,status,effective_status,created_time,'
            . 'campaign{id,name,objective,daily_budget,lifetime_budget,bid_strategy,stop_time},'
            . 'adset{id,name,daily_budget,lifetime_budget,bid_strategy,end_time,optimization_goal,targeting},'
            . 'creative{effective_object_story_id,effective_instagram_media_id,thumbnail_url,image_url,body,title,call_to_action_type,object_story_spec},'
            . "insights.time_range($range){spend,impressions,reach,clicks,frequency,inline_link_clicks,actions,action_values,"
            . 'video_thruplay_watched_actions,video_p25_watched_actions,video_p50_watched_actions,video_p75_watched_actions,'
            . 'video_p100_watched_actions,video_avg_time_watched_actions,quality_ranking,engagement_rate_ranking,conversion_rate_ranking}';
        $basic = 'id,name,status,effective_status,created_time,campaign{name,objective},'
            . 'creative{effective_object_story_id,effective_instagram_media_id},'
            . "insights.time_range($range){spend,impressions,reach,clicks}";

        try {
            return iterator_to_array($this->meta->paginate($account->external_id . '/ads', $params($full), $account->access_token), false);
        } catch (MetaApiException $e) {
            $ads = iterator_to_array($this->meta->paginate($account->external_id . '/ads', $params($basic), $account->access_token), false);
            $this->warnOnce($account, 'ad details (budget, targeting, creative, results)', $e);

            return $ads;
        }
    }

    /**
     * Results of an ad (or a day) from Ads Insights: link clicks, leads,
     * purchases and their value, messaging conversations, video plays and how
     * far they were watched, frequency and Meta's rankings. Missing ones are left out.
     */
    protected function adStats(array $i): array
    {
        $find = function (string $field, array $types) use ($i) {
            $list = collect($i[$field] ?? [])->keyBy('action_type');
            foreach ($types as $t) {
                if (isset($list[$t]['value'])) {
                    return (float) $list[$t]['value'];
                }
            }
            return null;
        };
        $purchase = ['omni_purchase', 'purchase', 'offsite_conversion.fb_pixel_purchase', 'onsite_conversion.purchase'];

        $stats = [
            'link_clicks' => $find('actions', ['link_click']) ?? (isset($i['inline_link_clicks']) ? (float) $i['inline_link_clicks'] : null),
            'landing_page_views' => $find('actions', ['landing_page_view', 'omni_landing_page_view']),
            'leads' => $find('actions', ['lead', 'onsite_conversion.lead_grouped', 'offsite_conversion.fb_pixel_lead']),
            'purchases' => $find('actions', $purchase),
            'add_to_cart' => $find('actions', ['omni_add_to_cart', 'add_to_cart', 'offsite_conversion.fb_pixel_add_to_cart']),
            'messages' => $find('actions', ['onsite_conversion.messaging_conversation_started_7d']),
            'post_engagement' => $find('actions', ['post_engagement']),
            'purchase_value' => $find('action_values', $purchase),
            'video_plays' => $find('actions', ['video_view']),
            'thruplays' => $find('video_thruplay_watched_actions', ['video_view']),
            'video_p25' => $find('video_p25_watched_actions', ['video_view']),
            'video_p50' => $find('video_p50_watched_actions', ['video_view']),
            'video_p75' => $find('video_p75_watched_actions', ['video_view']),
            'video_p100' => $find('video_p100_watched_actions', ['video_view']),
            'video_avg_time' => $find('video_avg_time_watched_actions', ['video_view']),
            'frequency' => isset($i['frequency']) ? round((float) $i['frequency'], 2) : null,
            'quality_ranking' => $i['quality_ranking'] ?? null,
            'engagement_rate_ranking' => $i['engagement_rate_ranking'] ?? null,
            'conversion_rate_ranking' => $i['conversion_rate_ranking'] ?? null,
        ];

        return array_filter($stats, fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Budget, bidding, end date and targeting of an ad. The budget is the ad
     * set's, or the campaign's when the campaign shares it across its ad sets.
     *
     * @return array{budget: ?float, budget_period: ?string, bid_strategy: ?string, ended_at: ?Carbon, setup: array}
     */
    protected function adSetup(array $ad, ?string $currency): array
    {
        $set = $ad['adset'] ?? [];
        $camp = $ad['campaign'] ?? [];

        [$budget, $period, $level] = match (true) {
            !empty($set['daily_budget']) => [$set['daily_budget'], 'daily', 'ad set'],
            !empty($set['lifetime_budget']) => [$set['lifetime_budget'], 'lifetime', 'ad set'],
            !empty($camp['daily_budget']) => [$camp['daily_budget'], 'daily', 'campaign'],
            !empty($camp['lifetime_budget']) => [$camp['lifetime_budget'], 'lifetime', 'campaign'],
            default => [null, null, null],
        };
        $end = $set['end_time'] ?? $camp['stop_time'] ?? null;

        return [
            'budget' => MetaClient::money($budget, $currency),
            'budget_period' => $period,
            'bid_strategy' => $set['bid_strategy'] ?? $camp['bid_strategy'] ?? null,
            'ended_at' => $end ? Carbon::parse($end) : null,
            'setup' => array_filter([
                'campaign_id' => $camp['id'] ?? null,
                'adset_id' => $set['id'] ?? null,
                'adset_name' => $set['name'] ?? null,
                'budget_level' => $level,
                'optimization_goal' => $set['optimization_goal'] ?? null,
                'targeting' => $this->targetingSummary($set['targeting'] ?? []) ?: null,
            ]),
        ];
    }

    /**
     * Who an ad set targets, in words: ['People' => 'Women, 25-45', 'Places' => 'Lebanon', ...].
     */
    protected function targetingSummary(array $t): array
    {
        if (!$t) {
            return [];
        }
        $out = [];

        $genders = $t['genders'] ?? [];
        $who = match (true) {
            $genders === [1] => 'Men',
            $genders === [2] => 'Women',
            default => 'All genders',
        };
        $min = $t['age_min'] ?? null;
        $max = $t['age_max'] ?? null;
        $out['People'] = $who . ($min || $max ? ', ' . ($min ?? 18) . '–' . (($max ?? 65) >= 65 ? '65+' : $max) : '');

        $geo = $t['geo_locations'] ?? [];
        $places = array_merge(
            array_map(fn ($c) => SocialDemographic::label('country', (string) $c), $geo['countries'] ?? []),
            array_map(fn ($r) => $r['name'] ?? '', $geo['regions'] ?? []),
            array_map(fn ($c) => trim(($c['name'] ?? '') . (isset($c['radius']) ? ' +' . $c['radius'] . ' ' . ($c['distance_unit'] ?? 'km') : '')), $geo['cities'] ?? []),
        );
        if (!empty($geo['custom_locations'])) {
            $places[] = count($geo['custom_locations']) . ' custom ' . str('location')->plural(count($geo['custom_locations']));
        }
        if ($places = array_filter($places)) {
            $out['Places'] = implode(', ', array_slice($places, 0, 8)) . (count($places) > 8 ? ' and ' . (count($places) - 8) . ' more' : '');
        }

        $interests = [];
        foreach ($t['flexible_spec'] ?? [] as $spec) {
            foreach (['interests', 'behaviors', 'life_events', 'work_positions', 'education_majors'] as $kind) {
                foreach ($spec[$kind] ?? [] as $item) {
                    $interests[] = $item['name'] ?? null;
                }
            }
        }
        if ($interests = array_values(array_unique(array_filter($interests)))) {
            $out['Interests'] = implode(', ', array_slice($interests, 0, 8)) . (count($interests) > 8 ? ' and ' . (count($interests) - 8) . ' more' : '');
        }

        $audiences = array_filter(array_map(fn ($a) => $a['name'] ?? null, $t['custom_audiences'] ?? []));
        if ($audiences) {
            $out['Audiences'] = implode(', ', $audiences);
        }
        if (!empty($t['targeting_automation']['advantage_audience'])) {
            $out['Advantage+'] = 'Meta may widen the audience';
        }
        if (!empty($t['publisher_platforms'])) {
            $out['Placements'] = implode(', ', array_map(fn ($p) => ucfirst(str_replace('_', ' ', $p)), $t['publisher_platforms']));
        }

        return $out;
    }

    /** The ad's picture, text, headline and button, wherever Meta keeps them. */
    protected function adCreative(array $c): array
    {
        $oss = $c['object_story_spec'] ?? [];
        $link = $oss['link_data'] ?? [];
        $video = $oss['video_data'] ?? [];
        $photo = $oss['photo_data'] ?? [];

        return array_filter([
            'image' => $c['image_url'] ?? $link['picture'] ?? $video['image_url'] ?? $photo['url'] ?? $c['thumbnail_url'] ?? null,
            'text' => $c['body'] ?? $link['message'] ?? $video['message'] ?? $photo['caption'] ?? null,
            'headline' => $c['title'] ?? $link['name'] ?? $video['title'] ?? null,
            'button' => $c['call_to_action_type'] ?? $link['call_to_action']['type'] ?? $video['call_to_action']['type'] ?? null,
            'link' => $link['link'] ?? $link['call_to_action']['value']['link'] ?? $video['call_to_action']['value']['link'] ?? null,
        ]);
    }

    /** The ad account's results day by day over the period. */
    protected function syncAdDaily(SocialAccount $account): int
    {
        $rows = $this->meta->paginate($account->external_id . '/insights', [
            'level' => 'account',
            'time_increment' => 1,
            'fields' => 'spend,impressions,reach,clicks,inline_link_clicks,actions,action_values',
            'time_range' => json_encode(['since' => $this->since->toDateString(), 'until' => now()->toDateString()]),
            'limit' => 500,
        ], $account->access_token);

        $n = 0;
        foreach ($rows as $row) {
            if (empty($row['date_start'])) {
                continue;
            }
            $stats = $this->adStats($row);
            SocialAdDailyStat::updateOrCreate(
                ['social_account_id' => $account->id, 'date' => $row['date_start']],
                [
                    'spend' => (float) ($row['spend'] ?? 0),
                    'impressions' => (int) ($row['impressions'] ?? 0),
                    'reach' => (int) ($row['reach'] ?? 0),
                    'clicks' => (int) ($row['clicks'] ?? 0),
                    'conversion_value' => $stats['purchase_value'] ?? 0,
                    'stats' => array_intersect_key($stats, array_flip(['link_clicks', 'landing_page_views', 'leads', 'purchases', 'messages'])) ?: null,
                ]
            );
            $n++;
        }

        return $n;
    }

    /**
     * Per-ad results over the history window split by one breakdown set. Rows
     * are read in full before the old ones are replaced, so a failed request
     * keeps the previous data.
     */
    protected function syncAdBreakdown(SocialAccount $account, string $name, string $breakdowns): int
    {
        $dims = explode(',', $breakdowns);
        $rows = $this->meta->paginate($account->external_id . '/insights', [
            'level' => 'ad',
            'fields' => 'ad_id,spend,impressions,reach,clicks',
            'breakdowns' => $breakdowns,
            'time_range' => json_encode(['since' => $this->since->toDateString(), 'until' => now()->toDateString()]),
            'limit' => 500,
        ], $account->access_token);

        $now = now();
        $records = [];
        foreach ($rows as $row) {
            if (empty($row['ad_id'])) {
                continue;
            }
            $segment = mb_substr(collect($dims)->map(fn ($d) => $row[$d] ?? 'unknown')->join('|'), 0, 150);
            $key = $row['ad_id'] . '|' . $segment;

            $records[$key] = [
                'social_account_id' => $account->id,
                'ad_external_id' => $row['ad_id'],
                'breakdown' => $name,
                'segment' => $segment,
                'spend' => ($records[$key]['spend'] ?? 0) + (float) ($row['spend'] ?? 0),
                'impressions' => ($records[$key]['impressions'] ?? 0) + (int) ($row['impressions'] ?? 0),
                'reach' => ($records[$key]['reach'] ?? 0) + (int) ($row['reach'] ?? 0),
                'clicks' => ($records[$key]['clicks'] ?? 0) + (int) ($row['clicks'] ?? 0),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($account, $name, $records) {
            SocialAdBreakdown::where('social_account_id', $account->id)->where('breakdown', $name)->delete();
            // Upsert, not insert: segments that differ only by accent, case or a
            // trailing space are one key to MySQL. Their results are added up.
            foreach (array_chunk(array_values($records), 500) as $chunk) {
                SocialAdBreakdown::upsert(
                    $chunk,
                    ['social_account_id', 'ad_external_id', 'breakdown', 'segment'],
                    [
                        'spend' => DB::raw('`spend` + VALUES(`spend`)'),
                        'impressions' => DB::raw('`impressions` + VALUES(`impressions`)'),
                        'reach' => DB::raw('`reach` + VALUES(`reach`)'),
                        'clicks' => DB::raw('`clicks` + VALUES(`clicks`)'),
                        'updated_at',
                    ]
                );
            }
        });

        return count($records);
    }

    // --------------------------------------------------------------- Helpers

    protected function attempt(SocialAccount $account, string $what, callable $fn): void
    {
        $this->checkStop();
        try {
            $fn();
        } catch (MetaApiException $e) {
            $this->warnings[] = ucfirst($what) . ': ' . $e->getMessage();
        }
    }

    /** @throws SyncStopped */
    protected function checkStop(): void
    {
        if ($this->shouldStop && ($this->shouldStop)()) {
            throw new SyncStopped('The fetch was stopped.');
        }
    }

    /**
     * How far back in the fetch period $date is: 0 = now, 1 = the period's
     * start. Posts and conversations come newest first, so this tracks how
     * much of the period has been read.
     */
    protected function periodFraction(?CarbonInterface $date): float
    {
        $span = now()->getTimestamp() - $this->since->getTimestamp();
        if (!$date || $span <= 0) {
            return 0;
        }

        return (now()->getTimestamp() - $date->getTimestamp()) / $span;
    }

    /** Meta's answer when an account is too small for a metric (e.g. under 100 engagements). */
    protected function isBelowThreshold(MetaApiException $e): bool
    {
        return stripos($e->getMessage(), 'not enough users') !== false;
    }

    /**
     * Refusals that only mean "no data": an account under Meta's 100 followers /
     * engagements threshold, or a story with fewer than 5 viewers.
     */
    protected function isQuiet(MetaApiException $e): bool
    {
        return $this->isBelowThreshold($e)
            || stripos($e->getMessage(), 'not enough viewers') !== false
            || stripos($e->getMessage(), 'fewer than 100 followers') !== false;
    }

    /** Run $fn; a refusal for a missing permission is ignored, any other error is thrown. */
    protected function unlessNotAllowed(callable $fn): void
    {
        try {
            $fn();
        } catch (MetaApiException $e) {
            $permission = in_array($e->getCode(), [10, 200, 210, 230], true) || stripos($e->getMessage(), 'permission') !== false;
            if (!$permission || stripos($e->getMessage(), 'not enough viewers') !== false) {
                throw $e;
            }
        }
    }

    /** One warning per metric, not one per post. */
    protected function warnOnce(SocialAccount $account, string $what, MetaApiException $e): void
    {
        $line = ucfirst($what) . ': ' . $e->getMessage();
        if (!in_array($line, $this->warnings)) {
            $this->warnings[] = $line;
        }
    }
}
