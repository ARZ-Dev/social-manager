<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * More analytics from the platforms already linked:
 *
 * - Posts: whether a reel is shared to the feed (trial reels aren't), a manual
 *   trial-reel mark, and stories (stored as posts with media_type STORY).
 * - Ads (Meta and Google): budget, bidding, end date, targeting, the creative,
 *   and the extra results (actions, video, rankings, impression share, calls).
 * - Daily ad results: reach and the day's actions.
 * - Breakdowns: conversion value and per-segment extras (e.g. Quality Score).
 * - BSB balance history, to show credit used per day.
 * - Instagram listening: tagged / mentioned posts, competitors, hashtags.
 * - Meta lead form entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_posts', function (Blueprint $table) {
            $table->boolean('is_shared_to_feed')->nullable()->after('media_type'); // Instagram reels only
            $table->boolean('trial_override')->nullable()->after('is_shared_to_feed'); // set by hand: true / false, null = automatic
            $table->json('meta')->nullable()->after('insights'); // e.g. video id of a Facebook video post
        });

        Schema::table('social_ads', function (Blueprint $table) {
            $table->decimal('budget', 14, 2)->nullable()->after('video_views');
            $table->string('budget_period', 10)->nullable()->after('budget'); // daily | lifetime
            $table->string('bid_strategy', 60)->nullable()->after('budget_period');
            $table->timestamp('ended_at')->nullable()->after('started_at');
            $table->json('setup')->nullable()->after('ended_at');    // ad set, targeting summary, optimization goal...
            $table->json('creative')->nullable()->after('setup');    // image, text, headline, button
            $table->json('stats')->nullable()->after('creative');    // actions, video, rankings, impression share, calls
        });

        Schema::table('social_ad_daily_stats', function (Blueprint $table) {
            $table->unsignedBigInteger('reach')->default(0)->after('impressions');
            $table->json('stats')->nullable()->after('video_views'); // Meta: link clicks, leads, purchases, messages
        });

        Schema::table('social_ad_breakdowns', function (Blueprint $table) {
            $table->decimal('conversion_value', 14, 2)->default(0)->after('conversions');
            $table->json('extra')->nullable()->after('conversion_value'); // Quality Score, match type, category...
        });

        // A BSB account's balance each time it changed, to work out credit used per day.
        Schema::create('social_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_account_id')->constrained()->cascadeOnDelete();
            $table->decimal('sms', 14, 2)->default(0);
            $table->decimal('wp', 14, 2)->default(0);
            $table->timestamp('checked_at');
            $table->index(['social_account_id', 'checked_at']);
        });

        // Posts where other accounts tagged or @mentioned an Instagram account.
        Schema::create('social_mentions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_account_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->string('kind', 10); // tag | caption | comment
            $table->string('username')->nullable();
            $table->text('caption')->nullable();
            $table->string('media_type', 30)->nullable();
            $table->text('media_url')->nullable();
            $table->text('permalink')->nullable();
            $table->unsignedBigInteger('like_count')->default(0);
            $table->unsignedBigInteger('comment_count')->default(0);
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['social_account_id', 'external_id', 'kind']);
            $table->index(['social_account_id', 'posted_at']);
        });

        // Public business accounts an Instagram account follows the numbers of.
        Schema::create('social_competitors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_account_id')->constrained()->cascadeOnDelete(); // our Instagram account
            $table->string('username', 100);
            $table->string('name')->nullable();
            $table->text('picture_url')->nullable();
            $table->unsignedBigInteger('followers')->nullable();
            $table->unsignedInteger('media_count')->nullable();
            $table->json('stats')->nullable();   // recent posts: count, average likes / comments, top posts
            $table->json('history')->nullable(); // date => followers
            $table->timestamp('fetched_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->unique(['social_account_id', 'username']);
        });

        // Hashtags an Instagram account tracks, and the posts found for them.
        Schema::create('social_hashtags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_account_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('external_id', 64)->nullable(); // Instagram's hashtag ID
            $table->timestamp('fetched_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->unique(['social_account_id', 'name']);
        });

        Schema::create('social_hashtag_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_hashtag_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->boolean('is_top')->default(false); // among the hashtag's top posts at the last fetch
            $table->text('caption')->nullable();
            $table->string('media_type', 30)->nullable();
            $table->text('media_url')->nullable();
            $table->text('permalink')->nullable();
            $table->unsignedBigInteger('like_count')->default(0);
            $table->unsignedBigInteger('comment_count')->default(0);
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['social_hashtag_id', 'external_id']);
        });

        // Lead form entries of a Facebook Page.
        Schema::create('social_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_account_id')->constrained()->cascadeOnDelete(); // the Page
            $table->string('external_id', 64);
            $table->string('form_id', 64)->nullable();
            $table->string('form_name')->nullable();
            $table->string('ad_id', 64)->nullable();
            $table->string('ad_name')->nullable();
            $table->string('campaign_name')->nullable();
            $table->boolean('is_organic')->default(false);
            $table->json('fields')->nullable(); // question => answer
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['social_account_id', 'external_id']);
            $table->index(['social_account_id', 'submitted_at']);
        });

        // Instagram mention webhooks: each company's own URL (its Meta app posts to it).
        Schema::table('companies', function (Blueprint $table) {
            $table->string('meta_webhook_key', 64)->nullable()->unique()->after('meta_app_secret');
            $table->timestamp('meta_webhook_last_at')->nullable()->after('meta_webhook_key');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique(['meta_webhook_key']);
            $table->dropColumn(['meta_webhook_key', 'meta_webhook_last_at']);
        });
        Schema::dropIfExists('social_leads');
        Schema::dropIfExists('social_hashtag_posts');
        Schema::dropIfExists('social_hashtags');
        Schema::dropIfExists('social_competitors');
        Schema::dropIfExists('social_mentions');
        Schema::dropIfExists('social_balances');
        Schema::table('social_ad_breakdowns', function (Blueprint $table) {
            $table->dropColumn(['conversion_value', 'extra']);
        });
        Schema::table('social_ad_daily_stats', function (Blueprint $table) {
            $table->dropColumn(['reach', 'stats']);
        });
        Schema::table('social_ads', function (Blueprint $table) {
            $table->dropColumn(['budget', 'budget_period', 'bid_strategy', 'ended_at', 'setup', 'creative', 'stats']);
        });
        Schema::table('social_posts', function (Blueprint $table) {
            $table->dropColumn(['is_shared_to_feed', 'trial_override', 'meta']);
        });
    }
};
