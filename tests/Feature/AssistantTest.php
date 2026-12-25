<?php

namespace Tests\Feature;

use App\Livewire\Assistant\AssistantChat;
use App\Models\Assistant\AssistantConversation;
use App\Models\Assistant\AssistantQuestion;
use App\Models\Assistant\AssistantReport;
use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\Social\SocialComment;
use App\Models\Social\SocialConversation;
use App\Models\Social\SocialLead;
use App\Models\Social\SocialPost;
use App\Models\User;
use App\Services\Assistant\Assistant;
use App\Services\Assistant\LookupException;
use App\Services\Assistant\Lookups;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\FakesClaude;
use Tests\Concerns\SeedsAnalytics;
use Tests\TestCase;

/** The AI assistant, with simulated answers from the Claude API. */
class AssistantTest extends TestCase
{
    use FakesClaude, RefreshDatabase, SeedsAnalytics;

    protected Company $acme;

    protected Company $rival;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 12:00:00');
        config(['assistant.api_key' => 'test-key']);
        foreach (['ai-use', 'social-list'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->acme = Company::create(['name' => 'Acme']);
        $this->rival = Company::create(['name' => 'Rival']);
        $this->user = $this->makeUser('acme', $this->acme->id)->givePermissionTo(['ai-use', 'social-list']);
        $this->seedCompany($this->acme, 1);
        $this->seedCompany($this->rival, 1000);
    }

    protected function lookup(string $name, array $input, string $id = 'toolu_1'): array
    {
        return ['stop' => 'tool_use', 'content' => [
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-1'],
            ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input],
        ]];
    }

    protected function question(string $text = 'How did we do?', ?User $user = null, ?Company $company = null): AssistantQuestion
    {
        return AssistantConversation::create(['company_id' => ($company ?? $this->acme)->id, 'user_id' => ($user ?? $this->user)->id, 'title' => 'Chat'])
            ->questions()->create(['question' => $text]);
    }

    public function test_it_looks_up_figures_and_answers(): void
    {
        $this->fakeClaude($this->lookup('account_overview', ['days' => 7]), $this->text('You reached **150** people.'));
        $q = $this->question();

        app(Assistant::class)->answer($q);

        $q->refresh();
        $this->assertSame('done', $q->status, (string) $q->error);
        $this->assertSame('You reached **150** people.', $q->answer);
        $this->assertSame([['label' => 'Overview', 'period' => '16 Dec – 22 Dec 2026']], $q->sources);
        $this->assertTrue($q->data_fetched_at->equalTo(now()));
        $this->assertSame([200, 40, 10, 14], [$q->input_tokens, $q->output_tokens, $q->cache_read_tokens, $q->cache_write_tokens]);

        $first = $this->body(0);
        $this->assertSame('claude-opus-5-6', $first['model']);
        $this->assertSame('default', $first['fallbacks']);
        $this->assertSame('medium', $first['output_config']['effort']);
        $this->assertArrayHasKey('input_schema', $first['tools'][0]);
        $this->assertStringContainsString('Acme facebook', $first['system']);
        $this->assertStringNotContainsString('Rival', $first['system']);

        // The second request repeats the model's turn unchanged, then the page's own figures.
        [, $turn, $result] = $this->body(1)['messages'];
        $this->assertSame(['thinking', 'tool_use'], array_column($turn['content'], 'type'));
        $this->assertSame('sig-1', $turn['content'][0]['signature']);
        $this->assertSame('toolu_1', $result['content'][0]['tool_use_id']);
        $data = json_decode($result['content'][0]['content'], true);
        $this->assertSame(150, $data['totals']['reach']['value']);
        $this->assertEquals(50, $data['totals']['reach']['change']);
    }

    public function test_the_model_cannot_reach_another_company(): void
    {
        $rivalPage = SocialAccount::where('company_id', $this->rival->id)->where('platform', 'facebook')->value('id');
        $this->fakeClaude($this->lookup('account_overview', ['days' => 7, 'account_id' => $rivalPage]), $this->text('No such account.'));

        app(Assistant::class)->answer($q = $this->question());

        $result = $this->body(1)['messages'][2]['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertStringContainsString('No account with this ID', $result['content']);
        $this->assertSame([], $q->fresh()->sources);
    }

    public function test_every_lookup_returns_figures_of_the_own_company_and_no_personal_data(): void
    {
        $page = SocialAccount::where('company_id', $this->acme->id)->where('platform', 'facebook')->first();
        $chat = SocialConversation::create(['social_account_id' => $page->id, 'external_id' => 'c', 'participant_name' => 'SECRET Rita', 'snippet' => 'SECRET', 'last_message_at' => now()]);
        $chat->messages()->create(['external_id' => 'm1', 'from_page' => false, 'from_name' => 'SECRET Rita', 'message' => 'SECRET', 'sent_at' => now()->subHours(3)]);
        $chat->messages()->create(['external_id' => 'm2', 'from_page' => true, 'message' => 'SECRET', 'sent_at' => now()->subHours(3)->addMinutes(12)]);
        SocialLead::create(['social_account_id' => $page->id, 'external_id' => 'l', 'fields' => ['name' => 'SECRET'], 'submitted_at' => now()]);
        SocialComment::create(['social_post_id' => SocialPost::where('social_account_id', $page->id)->value('id'), 'external_id' => 'k', 'author_name' => 'SECRET', 'message' => 'SECRET']);

        $lookups = new Lookups($this->user, $this->acme);
        $run = fn (string $name, array $input = []) => json_decode(json_encode($lookups->run($name, $input)['data'], JSON_THROW_ON_ERROR), true);
        $all = [
            'overview' => $run('account_overview', ['days' => 30]),
            'compare' => $run('compare_periods', ['first_from' => '2026-12-09', 'first_to' => '2026-12-15', 'second_from' => '2026-12-16', 'second_to' => '2026-12-22']),
            'posts' => $run('top_posts', ['days' => 30, 'limit' => 2]),
            'meta' => $run('ad_performance', ['platform' => 'meta', 'breakdown' => 'hour']),
            'google' => $run('ad_performance', ['platform' => 'google', 'breakdown' => 'hour']),
            'audience' => $run('audience'),
            'times' => $run('response_times', ['days' => 7]),
        ];

        $this->assertStringNotContainsString('SECRET', json_encode($all));
        $this->assertStringNotContainsString('Rival', json_encode($all));

        // The same totals as the overview for the same days.
        $this->assertSame(100, $all['compare']['first']['social']['reach']);
        $this->assertSame(150, $all['compare']['second']['social']['reach']);
        $this->assertSame(40, $all['compare']['second']['social']['engagement']);
        $this->assertEquals(25, $all['compare']['second']['ads'][0]['spend']);
        $this->assertFalse($all['compare']['first']['complete']); // ads were only fetched from 13 December
        $this->assertTrue($all['compare']['second']['complete']);

        $this->assertSame(3, $all['posts']['posts_in_period']);
        $this->assertSame(['reel post', 'old post'], array_column($all['posts']['posts'], 'caption'));
        $this->assertEquals(100, $all['meta']['totals']['spend']);
        $this->assertEquals(10, $all['meta']['cost_per_result']['leads']);
        $this->assertEquals(10, $all['meta']['ads'][0]['cost_per_result']);
        $this->assertEquals(30, $all['google']['campaigns'][0]['cost_per_result']); // 60 / 2
        $this->assertEquals(12, $all['times']['total']['median_first_response']);
    }

    public function test_bad_lookup_input_is_explained_to_the_model(): void
    {
        $lookups = new Lookups($this->user, $this->acme);
        foreach ([
            ['account_overview', ['days' => 12]], ['account_overview', []], ['no_such_lookup', []],
            ['ad_performance', ['platform' => 'google', 'breakdown' => 'search_term']],
            ['compare_periods', ['first_from' => 'x', 'first_to' => 'y', 'second_from' => 'z', 'second_to' => 'w']],
            ['compare_periods', ['first_from' => '2020-01-01', 'first_to' => '2026-01-01', 'second_from' => '2026-01-01', 'second_to' => '2026-01-02']],
        ] as [$name, $input]) {
            try {
                $lookups->run($name, $input);
                $this->fail("$name accepted " . json_encode($input));
            } catch (LookupException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_earlier_answers_are_sent_along_as_text(): void
    {
        $q = $this->question('First?');
        $q->update(['status' => 'done', 'answer' => 'One.']);
        $q->conversation->questions()->create(['question' => 'Broken?', 'status' => 'failed']);
        $next = $q->conversation->questions()->create(['question' => 'Second?']);
        $this->fakeClaude($this->text('Two.'));

        app(Assistant::class)->answer($next);

        $this->assertSame([['user', 'First?'], ['assistant', 'One.'], ['user', 'Second?']],
            array_map(fn ($m) => [$m['role'], $m['content']], $this->body(0)['messages']));
    }

    public function test_the_last_round_must_answer(): void
    {
        config(['assistant.max_rounds' => 2]);
        $this->fakeClaude($this->lookup('audience', []), $this->text('Done.'));

        app(Assistant::class)->answer($q = $this->question());

        $this->assertSame('auto', $this->body(0)['tool_choice']['type']);
        $this->assertSame('none', $this->body(1)['tool_choice']['type']);
        $this->assertSame('done', $q->fresh()->status);
    }

    public function test_failures_are_explained(): void
    {
        $error = fn (int $status, string $type) => new Response($status, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => $type, 'message' => 'internal detail']]));
        foreach ([
            [$error(401, 'authentication_error'), 'refused the API key'],
            [$error(429, 'rate_limit_error'), 'busy'],
            [$error(500, 'api_error'), 'Something went wrong'],
            [['stop' => 'refusal', 'content' => []], 'declined'],
            [[], 'gave no answer'],
        ] as [$reply, $expected]) {
            $this->fakeClaude($reply);
            app(Assistant::class)->answer($q = $this->question());
            $q->refresh();
            $this->assertSame('failed', $q->status);
            $this->assertStringContainsString($expected, $q->error);
            $this->assertStringNotContainsString('internal detail', $q->error);
        }
    }

    /** E.g. deployed without `composer install`: the page must say so instead of "Thinking" for minutes. */
    public function test_a_crash_before_the_assistant_starts_is_shown(): void
    {
        $this->app->bind(\Anthropic\Client::class, fn () => throw new \Error('Class "Anthropic\Client" not found'));
        $q = $this->question();
        $report = AssistantReport::queue($this->acme, AssistantReport::lastWeek());

        $this->actingAs($this->user)->post(route('assistant.answer', $q));
        $this->post(route('reports.write', $report));

        foreach ([$q->fresh(), $report->fresh()] as $row) {
            $this->assertSame('failed', $row->status);
            $this->assertStringContainsString("couldn't start", $row->error);
        }
    }

    public function test_answers_are_shown_without_html_links_or_images(): void
    {
        $q = new AssistantQuestion(['answer' => "**Bold** <script>alert(1)</script> ![x](https://evil.test/?d=1) [click](https://evil.test)\n\n| A | B |\n|---|---|\n| 1 | 2 |"]);
        $html = $q->answerHtml();

        $this->assertStringContainsString('<strong>Bold</strong>', $html);
        $this->assertStringContainsString('<td>1</td>', $html);
        foreach (['<script', '<img', '<a', 'evil.test'] as $bad) {
            $this->assertStringNotContainsString($bad, $html);
        }
    }

    public function test_the_page_asks_and_shows_the_answer(): void
    {
        $page = Livewire::actingAs($this->user)->test(AssistantChat::class)
            ->assertSee('What do you want to know about Acme?')
            ->assertSee('Which Meta ads cost the most per result?')
            ->call('ask')->assertHasErrors('question')
            ->set('question', 'How did we do?')->call('ask')->assertHasNoErrors()
            ->assertSet('question', '')
            ->assertSee('Thinking')
            ->set('question', 'And now?')->call('ask')->assertHasErrors('question'); // one at a time

        $q = AssistantQuestion::sole();
        $this->fakeClaude($this->lookup('account_overview', ['days' => 7]), $this->text('You reached **150** people.'));
        $this->actingAs($this->user)->post(route('assistant.answer', $q))->assertNoContent();
        $this->post(route('assistant.answer', $q))->assertNoContent(); // already answered: not asked again
        $this->assertCount(2, $this->sent);

        $page->call('$refresh')
            ->assertSeeHtml('<strong>150</strong>')
            ->assertSee('Based on: Overview (16 Dec – 22 Dec 2026)')
            ->call('newChat')->assertDontSeeHtml('<strong>150</strong>')
            ->call('open', $q->assistant_conversation_id)->assertSeeHtml('<strong>150</strong>')
            ->call('delete', $q->assistant_conversation_id);
        $this->assertSame(0, AssistantQuestion::count());
    }

    public function test_a_failed_or_stuck_question_can_be_retried(): void
    {
        $q = $this->question('Stuck?');
        $this->travel(11)->minutes();

        Livewire::actingAs($this->user)->test(AssistantChat::class, ['conversation' => $q->assistant_conversation_id])
            ->set('conversation', $q->assistant_conversation_id)
            ->assertSee('The answer never arrived')
            ->call('retry', $q->id)->assertHasNoErrors()
            ->assertSee('Thinking');

        $this->assertNotSame($q->id, AssistantQuestion::sole()->id);
        $this->assertSame('Stuck?', AssistantQuestion::sole()->question);
    }

    public function test_only_people_with_access_get_in(): void
    {
        foreach ([[], ['ai-use'], ['social-list']] as $i => $permissions) {
            $user = $this->makeUser("limited$i", $this->acme->id)->givePermissionTo($permissions);
            Livewire::actingAs($user)->test(AssistantChat::class)->assertForbidden();
            $this->actingAs($user)->post(route('assistant.answer', $this->question(user: $user)))->assertForbidden();
        }
    }

    public function test_conversations_are_private(): void
    {
        $colleague = $this->makeUser('colleague', $this->acme->id)->givePermissionTo(['ai-use', 'social-list']);
        $q = $this->question('Private?');
        $this->fakeClaude();

        $this->actingAs($colleague)->post(route('assistant.answer', $q))->assertNotFound();
        $this->assertSame('queued', $q->fresh()->status);
        Livewire::actingAs($colleague)->test(AssistantChat::class)
            ->set('conversation', $q->assistant_conversation_id)->assertDontSee('Private?');

        // Moved to another company: the old company's conversations are gone too.
        $this->user->update(['company_id' => $this->rival->id]);
        $this->actingAs($this->user->fresh())->post(route('assistant.answer', $q))->assertNotFound();
    }

    public function test_company_choice(): void
    {
        // Changing the company is for Super Admins only.
        Livewire::actingAs($this->user)->test(AssistantChat::class)->set('company', $this->rival->id)->assertForbidden();
        Livewire::actingAs($this->user)->withQueryParams(['company' => $this->rival->id])->test(AssistantChat::class)
            ->assertSet('company', $this->acme->id);

        $admin = $this->makeUser('admin', null)->givePermissionTo(['ai-use', 'social-list']);
        $admin->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        Livewire::actingAs($admin)->withQueryParams([])->test(AssistantChat::class)
            ->assertSet('company', $this->acme->id)
            ->set('company', $this->rival->id)->assertSee('What do you want to know about Rival?');
    }

    public function test_without_an_api_key_the_page_says_so(): void
    {
        config(['assistant.api_key' => null]);

        Livewire::actingAs($this->user)->test(AssistantChat::class)
            ->assertSee("The assistant isn't set up yet")
            ->call('ask', 'Hi')->assertForbidden();
    }
}
