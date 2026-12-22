<?php

namespace App\Services\Assistant;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Models\Assistant\AssistantUsage;
use App\Models\Company;
use Illuminate\Database\Eloquent\Model;

/**
 * What the chat and the weekly report share: requests to Claude, and saving the
 * text, tokens and errors on a row (a question or a report).
 */
abstract class ClaudeWriter
{
    /** The log entry of the answer or report being written. */
    protected ?AssistantUsage $usage = null;

    public function __construct(protected Client $client)
    {
    }

    public static function configured(): bool
    {
        return filled(config('assistant.api_key'));
    }

    /** Who the row's cost is for: user_id (null = automatic) and kind. */
    abstract protected function owner(Model $row): array;

    abstract protected function company(Model $row): Company;

    /** Send one request and add its tokens to the row. */
    protected function request(Model $row, string $system, array $messages, array $tools = [], ?array $toolChoice = null): object
    {
        $response = $this->client->beta->messages->create(...array_filter([
            'model' => config('assistant.model'),
            'maxTokens' => (int) config('assistant.max_tokens'),
            'system' => $system,
            'tools' => $tools,
            'toolChoice' => $toolChoice,
            'messages' => $messages,
            'outputConfig' => ['effort' => config('assistant.effort')],
            'cacheControl' => $tools ? ['type' => 'ephemeral'] : null, // only pays off when the prompt is sent again
            // If a safety check wrongly declines, another Claude model answers instead.
            'fallbacks' => 'default',
            'betas' => ['server-side-fallback-2026-07-01'],
        ]));
        $this->countTokens($row, $response);

        return $response;
    }

    /** The columns that record how the last response ended. */
    protected function result(object $response): array
    {
        $text = trim(collect($response->content)->filter(fn ($b) => $b->type === 'text')->map(fn ($b) => $b->text)->implode("\n\n"));
        $error = match (true) {
            $response->stopReason === 'refusal' => 'The assistant declined to answer this. Try again, or ask it another way.',
            $text === '' => 'The assistant gave no answer. Try again.',
            default => null,
        };

        return ['status' => $error ? 'failed' : 'done', 'step' => null, 'error' => $error] + ($error ? [] : [
            'answer' => $text . ($response->stopReason === 'max_tokens' ? "\n\n*This answer was cut off because it got too long.*" : ''),
        ]);
    }

    /** Run $work if the company may use the AI now; if it can't or it breaks, save why on the row. */
    protected function saveErrors(Model $row, \Closure $work): void
    {
        $this->usage = null;
        try {
            if ($problem = (new Allowance($this->company($row)))->problem()) {
                $row->update(['status' => 'failed', 'step' => null, 'error' => $problem]);
                return;
            }
            $work();
        } catch (\Throwable $e) {
            report($e);
            $row->update(['status' => 'failed', 'step' => null, 'error' => $this->explain($e)]);
        }
    }

    protected function countTokens(Model $row, object $response): void
    {
        $usage = $response->usage;
        $this->usage ??= new AssistantUsage(['company_id' => $this->company($row)->id] + $this->owner($row));
        $this->usage->fill([
            'model' => $response->model,
            'requests' => $this->usage->requests + 1,
            'input_tokens' => $this->usage->input_tokens + $usage->inputTokens + ($usage->cacheCreationInputTokens ?? 0) + ($usage->cacheReadInputTokens ?? 0),
            'output_tokens' => $this->usage->output_tokens + $usage->outputTokens,
            'cost' => $this->usage->cost + Allowance::cost($response),
        ])->save();
        $row->update([
            'model' => $response->model,
            'input_tokens' => $row->input_tokens + $usage->inputTokens,
            'cache_write_tokens' => $row->cache_write_tokens + ($usage->cacheCreationInputTokens ?? 0),
            'cache_read_tokens' => $row->cache_read_tokens + ($usage->cacheReadInputTokens ?? 0),
            'output_tokens' => $row->output_tokens + $usage->outputTokens,
        ]);
    }

    /** What went wrong, for the person asking. */
    protected function explain(\Throwable $e): string
    {
        return match (true) {
            $e instanceof AuthenticationException, $e instanceof PermissionDeniedException => 'The AI service refused the API key. Ask an administrator to check it.',
            $e instanceof PaymentRequiredException, str_contains($e->getMessage(), 'credit balance is too low') => 'The AI service account has no credit left. Ask an administrator to top it up.',
            $e instanceof RateLimitException, $e instanceof OverloadedException => 'The AI service is busy. Try again in a minute.',
            $e instanceof APIConnectionException => 'The AI service could not be reached. Try again in a minute.',
            default => 'Something went wrong while answering. Try again.',
        };
    }
}
