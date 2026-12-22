<?php

namespace Tests\Concerns;

use Anthropic\Client;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/** Simulated answers from the Claude API, through the real SDK. */
trait FakesClaude
{
    /** Requests sent to the simulated API. */
    protected array $sent = [];

    protected function fakeClaude(Response|array ...$replies): void
    {
        $this->sent = [];
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($r) => $r instanceof Response ? $r : $this->reply($r), $replies)));
        $stack->push(Middleware::history($this->sent));
        $this->app->bind(Client::class, fn () => new Client(apiKey: 'test-key', requestOptions: ['transporter' => new Guzzle(['handler' => $stack, 'http_errors' => false]), 'maxRetries' => 0]));
    }

    protected function reply(array $content, string $stop = 'end_turn'): Response
    {
        if (isset($content['stop'])) {
            [$stop, $content] = [$content['stop'], $content['content']];
        }

        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'content' => $content,
            'stop_reason' => $stop, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 5, 'cache_creation_input_tokens' => 7],
        ]));
    }

    protected function text(string $text): array
    {
        return [['type' => 'text', 'text' => $text]];
    }

    protected function body(int $n): array
    {
        return json_decode((string) $this->sent[$n]['request']->getBody(), true);
    }
}
