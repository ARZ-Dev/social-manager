<?php

namespace App\Models\Assistant;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A user's conversation with the AI assistant about one company. */
class AssistantConversation extends Model
{
    protected $guarded = [];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(AssistantQuestion::class);
    }

    /** Only the viewer's own conversations, about companies they can still see. */
    public function scopeVisibleTo($query, User $viewer)
    {
        return $query->where('user_id', $viewer->id)
            ->whereIn('company_id', Company::visibleTo($viewer)->select('id'));
    }
}
