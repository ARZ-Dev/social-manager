<?php

namespace App\Http\Controllers;

use App\Models\Assistant\AssistantReport;
use App\Services\Assistant\WeeklyReport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Writes a queued weekly report. Called in the background by the page, like AssistantAnswerController. */
class AssistantReportController extends Controller
{
    public function __invoke(Request $request, AssistantReport $report): Response
    {
        $user = $request->user();
        abort_unless($user->can('ai-use') && $user->can('social-list'), 403);
        abort_unless(AssistantReport::visibleTo($user)->whereKey($report->id)->exists(), 404);

        if ($report->claim()) {
            @set_time_limit(0);
            ignore_user_abort(true); // finish even if the page is closed
            app(WeeklyReport::class)->write($report);
        }

        return response()->noContent();
    }
}
