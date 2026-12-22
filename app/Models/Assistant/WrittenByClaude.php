<?php

namespace App\Models\Assistant;

use Illuminate\Support\Str;

/** A row whose `answer` is written in the background: queued → running → done or failed. */
trait WrittenByClaude
{
    public const PENDING = ['queued', 'running'];

    public function isPending(): bool
    {
        return in_array($this->status, self::PENDING, true);
    }

    /** Waiting so long that whatever was answering must have died. */
    public function isStale(): bool
    {
        return $this->isPending() && $this->updated_at->lt(now()->subMinutes(config('assistant.stale_minutes')));
    }

    /**
     * The answer as HTML. Only text formatting is kept: no raw HTML, links or
     * images, so text planted in a post caption can't send the reader's
     * browser anywhere.
     */
    public function answerHtml(): string
    {
        $html = Str::markdown((string) $this->answer, ['html_input' => 'escape', 'allow_unsafe_links' => false]);

        return strip_tags($html, ['p', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'code', 'pre', 'blockquote', 'hr']);
    }

    /** Take a queued row to work on. Only one caller gets it. */
    public function claim(): bool
    {
        $claimed = static::whereKey($this->getKey())->where('status', 'queued')->update(['status' => 'running', 'updated_at' => now()]) === 1;
        $this->refresh();

        return $claimed;
    }
}
