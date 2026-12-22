<?php

namespace App\Http\Controllers;

use App\Models\Assistant\AssistantConversation;
use App\Models\Assistant\AssistantQuestion;
use App\Services\Assistant\Assistant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Works out the answer to a queued question. The page calls this in the
 * background and polls for the result, so an answer that takes a minute blocks
 * nothing, on any web server and without a queue worker.
 */
class AssistantAnswerController extends Controller
{
    public function __invoke(Request $request, AssistantQuestion $question): Response
    {
        $user = $request->user();
        abort_unless($user->can('ai-use') && $user->can('social-list'), 403);
        abort_unless(AssistantConversation::visibleTo($user)->whereKey($question->assistant_conversation_id)->exists(), 404);

        // Only one request gets to answer, however often the page calls.
        if ($question->claim()) {
            @set_time_limit(0);
            ignore_user_abort(true); // finish even if the page is closed
            app(Assistant::class)->answer($question);
        }

        return response()->noContent();
    }
}
