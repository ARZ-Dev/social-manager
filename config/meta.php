<?php

/*
|--------------------------------------------------------------------------
| Meta (Facebook / Instagram / Ads) integration
|--------------------------------------------------------------------------
|
| Metric names change between Graph API versions. If Meta deprecates one,
| the fetch reports it as a warning and keeps going; adjust the lists here.
|
*/

return [
    'graph_version' => env('META_GRAPH_VERSION', 'v23.0'),

    // How far back the Fetch button reads.
    'history_days' => (int) env('META_HISTORY_DAYS', 90),

    // Safety cap on pages of results per list call (each page is up to 100 items).
    'max_pages' => (int) env('META_MAX_PAGES', 20),

    // Read-only permissions requested when connecting.
    'scopes' => [
        'business_management',
        'pages_show_list',
        'pages_read_engagement',
        'pages_read_user_content',
        'read_insights',
        'pages_messaging',
        'instagram_basic',
        'instagram_manage_insights',
        'instagram_manage_comments',
        'instagram_manage_messages',
        'ads_read',
    ],

    // Lead form entries. Off by default: reading leads needs three more
    // permissions, two of which can change ads, and Meta must approve
    // leads_retrieval for the app before other businesses can grant it.
    // Turn on (META_LEADS=true) once the app has it, then reconnect Facebook.
    'leads' => (bool) env('META_LEADS', false),
    'lead_scopes' => ['leads_retrieval', 'pages_manage_ads', 'ads_management'],

    // Meta retired page_impressions_unique / post_impressions_unique ("reach")
    // in favour of the "Viewers" metrics *_total_media_view_unique. Data stored
    // under the old names still shows; the new ones take priority.
    'metrics' => [
        'facebook_page' => [
            'page_total_media_view_unique', 'page_media_view', 'page_post_engagements', 'page_views_total', 'page_follows',
            'page_daily_follows_unique', 'page_daily_unfollows_unique', 'page_video_views', 'page_video_view_time',
        ],
        'facebook_post' => ['post_total_media_view_unique', 'post_media_view', 'post_clicks', 'post_reactions_by_type_total'],
        // Video posts only (times in milliseconds).
        'facebook_video' => ['post_video_views', 'post_video_avg_time_watched', 'post_video_view_time'],
        // Facebook Reels, read on the reel's video (GET /{video-id}/video_insights).
        // (post_impressions_unique is refused there: "must be a valid insights metric".)
        'facebook_reel' => ['blue_reels_play_count', 'fb_reels_replay_count', 'post_video_avg_time_watched', 'post_video_view_time', 'post_video_followers'],
        // Page stories, read on the story's post. Meta only takes story metrics there;
        // they are stored under Instagram's story names (see 'metric_aliases').
        'facebook_story' => ['story_total_media_view_unique', 'story_media_view', 'pages_fb_story_replies', 'pages_fb_story_shares',
            'story_interaction', 'pages_fb_story_thread_lightweight_reactions', 'pages_fb_story_sticker_interactions'],
        'instagram_account' => ['reach', 'follower_count'],
        // Per media product type: Meta refuses a metric the type doesn't support.
        'instagram_media' => [
            'FEED' => ['reach', 'views', 'likes', 'comments', 'saved', 'shares', 'total_interactions', 'profile_visits', 'follows'],
            'REELS' => ['reach', 'views', 'likes', 'comments', 'saved', 'shares', 'total_interactions', 'ig_reels_avg_watch_time', 'ig_reels_video_view_total_time'],
            'STORY' => ['reach', 'views', 'replies', 'shares', 'total_interactions', 'follows', 'profile_visits'],
        ],
    ],

    // Per-post metrics stored under another name, so Facebook and Instagram stories read alike.
    'metric_aliases' => [
        'facebook_story' => [
            'story_total_media_view_unique' => 'reach', 'story_media_view' => 'views', 'pages_fb_story_replies' => 'replies',
            'pages_fb_story_shares' => 'shares', 'story_interaction' => 'total_interactions',
            'pages_fb_story_thread_lightweight_reactions' => 'reactions', 'pages_fb_story_sticker_interactions' => 'sticker_taps',
        ],
    ],

    // Instagram account metrics Meta only gives as a total for a period
    // (metric_type=total_value). Each is read one day at a time and stored as a
    // daily value: the metric itself, or metric.segment per breakdown value
    // (follows_and_unfollows.follower = new followers, .non_follower = unfollows).
    // 'optional': not in Meta's current reference, so a refusal isn't a warning.
    'instagram_daily_totals' => [
        ['metrics' => ['profile_views', 'website_clicks'], 'breakdown' => null, 'optional' => true],
        ['metrics' => ['follows_and_unfollows', 'reach'], 'breakdown' => 'follow_type'],
        ['metrics' => ['profile_links_taps'], 'breakdown' => 'contact_button_type', 'total' => true],
    ],
    // Meta keeps these account metrics for about 90 days.
    'instagram_daily_totals_days' => 89,

    // Daily metrics Meta only serves for its last N days, today excluded.
    // Each fetch asks for that window only; older days stay as stored.
    'recent_only' => [
        'instagram_account' => ['follower_count' => 30],
    ],

    // How daily account metrics appear on the Overview tab, in chart order.
    // agg: 'sum' adds the daily values, 'last' shows the latest one (running totals).
    // kpi: 'reach' counts toward the Reach card, 'new_followers' / 'followers_total'
    // toward the follower growth line. Metrics sharing a label share a chart (one
    // line per account, its first metric with data). 'divide' scales the stored
    // value for display (milliseconds → minutes); 'chart' => false keeps a metric
    // off the chart (shown elsewhere). Metrics not listed chart under their raw name.
    'daily_metrics' => [
        'reach' => ['label' => 'Reach', 'agg' => 'sum', 'kpi' => 'reach'],
        // Meta calls this "Viewers"; it replaced Page reach in 2025, so it charts with Instagram reach.
        'page_total_media_view_unique' => ['label' => 'Reach', 'agg' => 'sum', 'kpi' => 'reach'],
        'page_impressions_unique' => ['label' => 'Reach', 'agg' => 'sum', 'kpi' => 'reach'],
        'page_media_view' => ['label' => 'Views', 'agg' => 'sum'],
        'page_post_engagements' => ['label' => 'Post engagements', 'agg' => 'sum'],
        'page_views_total' => ['label' => 'Profile views', 'agg' => 'sum', 'kpi' => 'profile_views'],
        'profile_views' => ['label' => 'Profile views', 'agg' => 'sum', 'kpi' => 'profile_views'],
        'follower_count' => ['label' => 'New followers', 'agg' => 'sum', 'kpi' => 'new_followers'],
        'follows_and_unfollows.follower' => ['label' => 'New followers', 'agg' => 'sum', 'kpi' => 'follows'],
        'page_daily_follows_unique' => ['label' => 'New followers', 'agg' => 'sum', 'kpi' => 'follows'],
        'follows_and_unfollows.non_follower' => ['label' => 'Unfollows', 'agg' => 'sum', 'kpi' => 'unfollows'],
        'page_daily_unfollows_unique' => ['label' => 'Unfollows', 'agg' => 'sum', 'kpi' => 'unfollows'],
        'page_follows' => ['label' => 'Followers', 'agg' => 'last', 'kpi' => 'followers_total'],
        'website_clicks' => ['label' => 'Website taps', 'agg' => 'sum', 'kpi' => 'website_clicks'],
        'profile_links_taps' => ['label' => 'Contact button taps', 'agg' => 'sum', 'kpi' => 'contact_taps'],
        'page_video_views' => ['label' => 'Video views', 'agg' => 'sum', 'kpi' => 'video_views'],
        'page_video_view_time' => ['label' => 'Video watch time (minutes)', 'agg' => 'sum', 'kpi' => 'video_time', 'divide' => 60000],
        // Shown in the Overview's "Who you reached" and "Contact button taps" cards instead.
        'reach.follower' => ['label' => 'Reach from followers', 'chart' => false],
        'reach.non_follower' => ['label' => 'Reach from non-followers', 'chart' => false],
        'reach.unknown' => ['label' => 'Reach (unknown)', 'chart' => false],
        'profile_links_taps.*' => ['chart' => false],
    ],

    // Readable names for per-post metrics (likes / comments are shown separately).
    // Watch times are in milliseconds and shown as durations (see 'post_metric_times').
    'post_metric_labels' => [
        'post_impressions_unique' => 'Reach',
        'post_total_media_view_unique' => 'Reach', // Meta's "Viewers"
        'post_media_view' => 'Views',
        'post_clicks' => 'Clicks',
        'post_reactions_by_type_total' => 'Reactions',
        'post_video_views' => 'Video views (3 s+)',
        'post_video_avg_time_watched' => 'Average watch time',
        'post_video_view_time' => 'Total watch time',
        'blue_reels_play_count' => 'Plays',
        'fb_reels_replay_count' => 'Replays',
        'post_video_followers' => 'New followers',
        'reach' => 'Reach',
        'views' => 'Views',
        'saved' => 'Saves',
        'shares' => 'Shares',
        'total_interactions' => 'Interactions',
        'profile_visits' => 'Profile visits',
        'follows' => 'New followers',
        'replies' => 'Replies',
        'reactions' => 'Reactions',
        'sticker_taps' => 'Sticker taps',
        'ig_reels_avg_watch_time' => 'Average watch time',
        'ig_reels_video_view_total_time' => 'Total watch time',
        'taps_forward' => 'Taps forward',
        'taps_back' => 'Taps back',
        'exits' => 'Exits',
        'swipes_forward' => 'Swipes to next story',
    ],
    'post_metric_times' => ['post_video_avg_time_watched', 'post_video_view_time', 'ig_reels_avg_watch_time', 'ig_reels_video_view_total_time'],

    // Instagram account → stories are checked this often by `social:stories`
    // (a story disappears, with its insights, 24 hours after it's posted).
    'stories_every_minutes' => (int) env('META_STORIES_MINUTES', 60),

    // Posts read per competitor (most recent first) and per hashtag list.
    'competitor_posts' => 25,
    'hashtag_posts' => 50,

    // Audience demographics. Each fetch replaces the previous snapshot.
    'demographics' => [
        // Facebook Pages: metric => dimension. Meta removed age and gender for
        // Pages in 2024, so only follower location is left.
        'facebook_page' => [
            'page_follows_country' => 'country',
            'page_follows_city' => 'city',
        ],
        // Instagram: each metric is requested once per breakdown. Meta returns
        // nothing below 100 followers (or 100 engagements for the engaged audience).
        'instagram_account' => [
            'metrics' => ['follower_demographics', 'engaged_audience_demographics', 'reached_audience_demographics'],
            // Not in Meta's current reference for every account: no warning when refused.
            'optional' => ['reached_audience_demographics'],
            'breakdowns' => ['age', 'gender', 'country', 'city'],
            'timeframe' => 'this_month', // this_week | this_month
        ],
    ],

    // Ad results over the history window, split by these Ads Insights
    // breakdowns (name => comma-separated breakdowns Meta allows together).
    // Meta reports no reach by hour.
    'ad_breakdowns' => [
        'age_gender' => 'age,gender',
        'country' => 'country',
        'region' => 'region',
        'placement' => 'publisher_platform,platform_position',
        'device' => 'device_platform',
        'hour' => 'hourly_stats_aggregated_by_advertiser_time_zone',
    ],

    // Meta money amounts (budgets, amount spent, balance, spending limit) come in
    // the currency's smallest unit (cents), except for these currencies.
    'zero_decimal_currencies' => ['CLP', 'COP', 'CRC', 'HUF', 'ISK', 'IDR', 'JPY', 'KRW', 'PYG', 'TWD', 'VND'],
];
