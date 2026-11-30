<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\Social\SocialMention;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Receives Meta's Instagram "mentions" webhook: someone @mentioned one of the
 * company's Instagram accounts in a caption or a comment. Meta only reports
 * these through a webhook (they can't be listed later), so the post or comment
 * is read and stored as soon as the notice arrives.
 *
 * Each company has its own URL, /api/webhooks/meta/{meta_webhook_key}; the key
 * is also the verify token entered in the Meta app's Webhooks settings.
 * Deliveries are signed with the app secret (X-Hub-Signature-256).
 */
class MetaWebhookController extends Controller
{
    /** Meta checks the URL once, when the webhook is saved. */
    public function verify(Request $request, string $key)
    {
        $company = Company::where('meta_webhook_key', $key)->first();
        if (!$company || $request->query('hub_mode') !== 'subscribe' || !hash_equals($key, (string) $request->query('hub_verify_token'))) {
            return response('Unknown webhook URL or verify token', 403);
        }

        return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request, string $key)
    {
        $company = Company::where('meta_webhook_key', $key)->first();
        if (!$company || !$company->hasMetaApp()) {
            return response()->json(['ok' => false, 'error' => 'Unknown webhook URL'], 404);
        }

        $raw = $request->getContent();
        if (!$this->signatureValid($raw, (string) $request->header('X-Hub-Signature-256'), $company->meta_app_secret)) {
            Log::warning('Meta webhook: invalid signature', ['company_id' => $company->id]);
            return response()->json(['ok' => false, 'error' => 'Invalid signature'], 401);
        }
        $company->forceFill(['meta_webhook_last_at' => now()])->saveQuietly();

        $payload = json_decode($raw, true);
        $stored = 0;
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            $account = SocialAccount::where('company_id', $company->id)
                ->where('platform', SocialAccount::INSTAGRAM)
                ->where('external_id', (string) ($entry['id'] ?? ''))
                ->first();
            if (!$account) {
                continue;
            }
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (($change['field'] ?? null) !== 'mentions') {
                    continue;
                }
                try {
                    $stored += $this->storeMention($company, $account, (array) ($change['value'] ?? []));
                } catch (MetaApiException $e) {
                    Log::warning('Meta webhook: mention could not be read', ['social_account_id' => $account->id, 'error' => $e->getMessage()]);
                }
            }
        }

        // Always 200 for a signed delivery, or Meta retries and eventually disables the webhook.
        return response()->json(['ok' => true, 'stored' => $stored]);
    }

    /** Read the mentioning post (or comment and its post) and keep it. */
    protected function storeMention(Company $company, SocialAccount $account, array $value): int
    {
        $mediaId = (string) ($value['media_id'] ?? '');
        $commentId = (string) ($value['comment_id'] ?? '');
        if ($mediaId === '') {
            return 0;
        }

        $meta = MetaClient::forCompany($company);
        $token = (string) $account->access_token;
        $fields = 'caption,media_type,media_url,timestamp,username,like_count,comments_count,permalink';

        if ($commentId !== '') {
            $res = $meta->get($account->external_id, [
                'fields' => "mentioned_comment.comment_id($commentId){text,timestamp,username,media{id,$fields}}",
            ], $token);
            $comment = $res['mentioned_comment'] ?? [];
            $media = $comment['media'] ?? [];
            $kind = 'comment';
            $caption = $comment['text'] ?? null;
            $username = $comment['username'] ?? $media['username'] ?? null;
            $posted = $comment['timestamp'] ?? $media['timestamp'] ?? null;
            $externalId = $commentId;
        } else {
            $res = $meta->get($account->external_id, ['fields' => "mentioned_media.media_id($mediaId){id,$fields}"], $token);
            $media = $res['mentioned_media'] ?? [];
            $kind = 'caption';
            $caption = $media['caption'] ?? null;
            $username = $media['username'] ?? null;
            $posted = $media['timestamp'] ?? null;
            $externalId = $mediaId;
        }

        SocialMention::updateOrCreate(
            ['social_account_id' => $account->id, 'external_id' => $externalId, 'kind' => $kind],
            [
                'username' => $username,
                'caption' => $caption,
                'media_type' => $media['media_type'] ?? null,
                'media_url' => $media['media_url'] ?? null,
                'permalink' => $media['permalink'] ?? null,
                'like_count' => $media['like_count'] ?? 0,
                'comment_count' => $media['comments_count'] ?? 0,
                'posted_at' => $posted ? Carbon::parse($posted) : now(),
            ]
        );

        return 1;
    }

    /** "sha256=<hex>" must match the HMAC of the raw body with the Meta app secret. */
    protected function signatureValid(string $raw, string $header, string $secret): bool
    {
        $given = strtolower(trim($header));
        if (!str_starts_with($given, 'sha256=')) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $raw, $secret), substr($given, 7));
    }
}
