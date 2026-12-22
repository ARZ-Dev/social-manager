<?php

namespace App\Models\Assistant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A question to the AI assistant, with its answer once there. */
class AssistantQuestion extends Model
{
    use WrittenByClaude;

    protected $guarded = [];

    protected $attributes = ['status' => 'queued'];

    protected function casts(): array
    {
        return ['sources' => 'array', 'data_fetched_at' => 'datetime'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'assistant_conversation_id');
    }
}
