<?php

namespace App\Livewire\Assistant;

use App\Models\Assistant\AssistantConversation;
use App\Models\Assistant\AssistantQuestion;
use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Services\Analytics\AccountScope;
use App\Services\Assistant\Allowance;
use App\Services\Assistant\Assistant;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Chat with the AI assistant about one company's figures. Super Admins pick the
 * company; everyone else gets their own. People only see their own conversations.
 */
class AssistantChat extends Component
{
    use AuthorizesRequests;

    #[Url]
    public $company = '';

    #[Url(as: 'chat')]
    public $conversation = '';

    public string $question = '';

    /** Runs on every request, so access taken away takes effect at once. */
    public function boot()
    {
        $this->authorize('ai-use');
        $this->authorize('social-list');
    }

    public function mount()
    {
        $viewer = auth()->user();
        if (!$viewer->canAccessAllCompanies()) {
            $this->company = $viewer->company_id ?? '';
        } elseif (!$this->currentCompany()) {
            $this->company = Company::visibleTo($viewer)->has('socialAccounts')->orderBy('name')->value('id')
                ?? Company::visibleTo($viewer)->orderBy('name')->value('id') ?? '';
        }
        if (!$this->currentConversation()) {
            $this->conversation = '';
        }
    }

    /** The company picker changed. */
    public function updatedCompany()
    {
        abort_unless(auth()->user()->canAccessAllCompanies(), 403);
        $this->reset('conversation', 'question');
        $this->resetValidation();
    }

    public function newChat()
    {
        $this->reset('conversation', 'question');
        $this->resetValidation();
    }

    public function open($id)
    {
        $this->conversation = $this->conversations()->findOrFail($id)->id;
        $this->reset('question');
        $this->resetValidation();
    }

    public function delete($id)
    {
        $this->conversations()->findOrFail($id)->delete();
        if ((int) $this->conversation === (int) $id) {
            $this->newChat();
        }
    }

    public function ask(?string $suggestion = null)
    {
        $company = $this->currentCompany();
        abort_unless($company && Assistant::configured(), 403);

        $this->question = trim($suggestion ?? $this->question);
        $this->validate(['question' => ['required', 'string', 'max:' . config('assistant.max_question')]], ['question.required' => 'Type a question first.']);

        if ($problem = (new Allowance($company))->problem()) {
            $this->addError('question', $problem);
            return;
        }

        // One answer at a time per person.
        $busy = AssistantQuestion::whereIn('status', AssistantQuestion::PENDING)
            ->whereIn('assistant_conversation_id', AssistantConversation::where('user_id', auth()->id())->select('id'))
            ->get()->contains(fn ($q) => !$q->isStale());
        if ($busy) {
            $this->addError('question', 'Wait for the current answer first.');
            return;
        }

        $conversation = $this->currentConversation() ?? AssistantConversation::create([
            'company_id' => $company->id, 'user_id' => auth()->id(), 'title' => Str::limit(Str::squish($this->question), 80),
        ]);
        $conversation->questions()->create(['question' => $this->question]);
        $conversation->touch();

        $this->conversation = $conversation->id;
        $this->reset('question');
    }

    /** Ask a failed question again. */
    public function retry($id)
    {
        $question = $this->currentConversation()?->questions()->findOrFail($id);
        abort_unless($question, 404);
        $blocked = (new Allowance($this->currentCompany()))->problem();
        if (!$blocked && ($question->status === 'failed' || $question->isStale())) {
            $text = $question->question;
            $question->delete();
            $this->ask($text);
        }
    }

    // ----------------------------------------------------------------- Data

    protected function currentCompany(): ?Company
    {
        return $this->company ? Company::visibleTo(auth()->user())->find($this->company) : null;
    }

    protected function conversations()
    {
        return AssistantConversation::visibleTo(auth()->user())->where('company_id', $this->company ?: 0);
    }

    protected function currentConversation(): ?AssistantConversation
    {
        return $this->conversation ? $this->conversations()->find($this->conversation) : null;
    }

    /** Questions to start with, for the kinds of accounts the company has. */
    protected function suggestions(Collection $accounts): array
    {
        $has = fn (array $platforms) => $accounts->whereIn('platform', $platforms)->isNotEmpty();

        return array_keys(array_filter([
            'How did we do in the last 30 days compared to the 30 before?' => $has(SocialAccount::SOCIAL),
            'Which posts worked best this month, and what do they have in common?' => $has(SocialAccount::SOCIAL),
            'Do our reels do better than our other posts?' => $has([SocialAccount::INSTAGRAM]),
            'Which Meta ads cost the most per result?' => $has([SocialAccount::ADS]),
            'Which Google campaigns spend money without conversions?' => $has([SocialAccount::GOOGLE_ADS]),
            'How fast do we answer customers, and how many are still waiting?' => $has(SocialAccount::SOCIAL),
        ]));
    }

    public function render()
    {
        $viewer = auth()->user();
        $company = $this->currentCompany();
        $accounts = $company ? AccountScope::for($viewer, $company->id)->all : collect();
        $current = $this->currentConversation();
        $questions = $current ? $current->questions()->orderBy('id')->get() : collect();

        return view('livewire.assistant.assistant-chat', [
            'configured' => Assistant::configured(),
            'currentCompany' => $company,
            'blocked' => $company ? (new Allowance($company))->problem() : null,
            'companies' => $viewer->canAccessAllCompanies() ? Company::visibleTo($viewer)->orderBy('name')->get(['id', 'name']) : collect(),
            'hasAccounts' => $accounts->isNotEmpty(),
            'suggestions' => $this->suggestions($accounts),
            'conversations' => $this->conversations()->latest('updated_at')->limit(50)->get(),
            'questions' => $questions,
            'pending' => $questions->contains(fn ($q) => $q->isPending() && !$q->isStale()),
        ]);
    }
}
