<?php

namespace App\Services\Analytics;

use App\Models\Social\SocialMessage;
use App\Support\ResponseTimes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Response times in Messenger, Instagram and WhatsApp conversations. */
class MessageAnalytics
{
    /**
     * Response times per conversation over the last days (until $until, default
     * now), and the account each conversation belongs to. ResponseTimes::summary() adds them up.
     *
     * @param Collection $accountIds from AccountScope::messaging()
     * @return array{conversations: array, accountOf: Collection}
     */
    public function responses(Collection $accountIds, int $days, ?Carbon $until = null): array
    {
        $since = ($until ?? now())->copy()->startOfDay()->subDays($days - 1);

        $messages = SocialMessage::query()
            ->join('social_conversations', 'social_conversations.id', '=', 'social_messages.social_conversation_id')
            ->whereIn('social_conversations.social_account_id', $accountIds)
            ->where('social_messages.sent_at', '>=', $since)
            ->when($until, fn ($q) => $q->where('social_messages.sent_at', '<=', $until))
            // One-way chats (WhatsApp order confirmations, campaigns) have no response time to measure.
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('social_messages as customer')
                ->whereColumn('customer.social_conversation_id', 'social_conversations.id')
                ->where('customer.from_page', false))
            ->get(['social_messages.social_conversation_id', 'social_messages.from_page', 'social_messages.sent_at', 'social_messages.status', 'social_messages.type', 'social_conversations.social_account_id']);

        return [
            'conversations' => ResponseTimes::perConversation($messages, $since),
            'accountOf' => $messages->pluck('social_account_id', 'social_conversation_id'),
        ];
    }
}
