<?php

namespace Tests\Feature;

use App\Livewire\Assistant\AiUsage;
use App\Livewire\Assistant\AssistantChat;
use App\Livewire\Assistant\WeeklyReports;
use App\Models\Assistant\AssistantConversation;
use App\Models\Assistant\AssistantQuestion;
use App\Models\Assistant\AssistantReport;
use App\Models\Assistant\AssistantUsage;
use App\Models\Company;
use App\Models\Social\SocialAccount;
use App\Models\User;
use App\Services\Assistant\Allowance;
use App\Services\Assistant\Assistant;
use App\Services\Assistant\WeeklyReport;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\FakesClaude;
use Tests\Concerns\SeedsAnalytics;
use Tests\TestCase;

/** What the AI features cost, the monthly limit and the on/off switch. */
class AiUsageTest extends TestCase
{
    use FakesClaude, RefreshDatabase, SeedsAnalytics;

    protected Company $acme;

    protected Company $rival;

    protected User $user;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 12:00:00');
        config(['assistant.api_key' => 'test-key', 'assistant.monthly_limit' => 10]);
        foreach (['ai-use', 'social-list', 'ai-manage'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->acme = Company::create(['name' => 'Acme', 'is_active' => true]);
        $this->rival = Company::create(['name' => 'Rival', 'is_active' => true]);
        $this->user = $this->makeUser('acme', $this->acme->id)->givePermissionTo(['ai-use', 'social-list']);
        $this->admin = $this->makeUser('admin', null)->givePermissionTo(['ai-use', 'social-list', 'ai-manage']);
        $this->admin->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->seedCompany($this->acme, 1);
    }

    protected function question(): AssistantQuestion
    {
        return AssistantConversation::create(['company_id' => $this->acme->id, 'user_id' => $this->user->id, 'title' => 'Chat'])
            ->questions()->create(['question' => 'How did we do?']);
    }

    protected function spend(float $cost, ?Company $company = null, ?string $at = null): void
    {
        (new AssistantUsage)->forceFill(['company_id' => ($company ?? $this->acme)->id, 'user_id' => $this->user->id, 'kind' => 'chat', 'model' => 'claude-opus-5-6',
            'cost' => $cost, 'created_at' => $at ?? now()])->save();
    }

    public function test_an_answer_is_logged_once_with_its_cost(): void
    {
        $this->fakeClaude(
            ['stop' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'audience', 'input' => []]]],
            $this->text('Fine.'),
        );
        $q = $this->question();
        app(Assistant::class)->answer($q);

        $u = AssistantUsage::sole();
        $this->assertSame([$this->acme->id, $this->user->id, 'chat', 2, 224, 40], [$u->company_id, $u->user_id, $u->kind, $u->requests, $u->input_tokens, $u->output_tokens]);
        // Twice: 100 in × $4, 7 written × $5, 5 read × $0.20, 20 out × $20, per million.
        $this->assertEqualsWithDelta(2 * (400 + 35 + 1 + 400) / 1e6, $u->cost, 1e-9);

        $q->conversation->delete(); // deleting the chat frees no allowance
        $this->assertSame(1, AssistantUsage::count());
    }

    public function test_every_attempt_is_counted_at_its_own_models_price(): void
    {
        $attempt = fn (string $type, string $model) => ['type' => $type, 'model' => $model, 'input_tokens' => 1000, 'output_tokens' => 100, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0];
        $this->fakeClaude(new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-4-8', 'content' => $this->text('Hi.'), 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 100, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0,
                'iterations' => [$attempt('message', 'claude-opus-5-6'), $attempt('fallback_message', 'claude-opus-4-8')]],
        ])));
        app(Assistant::class)->answer($this->question());

        $this->assertEqualsWithDelta((4000 + 2000 + 5000 + 2500) / 1e6, AssistantUsage::sole()->cost, 1e-9);
    }

    public function test_at_the_limit_nothing_is_sent_until_next_month(): void
    {
        $this->spend(9.99);
        $this->spend(500, at: '2026-11-30 23:59:59'); // last month doesn't count
        $this->spend(500, $this->rival);              // nor does another company
        $this->assertNull((new Allowance($this->acme))->problem());
        $this->spend(0.01);

        $this->fakeClaude();
        app(Assistant::class)->answer($q = $this->question());
        $this->assertSame('This company has used its AI allowance for December. It starts again on 1 January.', $q->fresh()->error);
        app(WeeklyReport::class)->write($report = AssistantReport::queue($this->acme, AssistantReport::lastWeek()));
        $this->assertStringContainsString('AI allowance', $report->fresh()->error);

        Livewire::actingAs($this->user)->test(AssistantChat::class)
            ->assertSee('AI allowance for December')->assertDontSeeHtml('id="assistant-question"')
            ->call('ask', 'Hi')->assertHasErrors('question')
            ->set('conversation', $q->assistant_conversation_id)->call('retry', $q->id);
        $this->assertSame(1, AssistantQuestion::count());
        $this->assertModelExists($q);

        $this->travelTo('2027-01-01 00:00:01');
        $this->assertNull((new Allowance($this->acme))->problem());
    }

    public function test_switched_off_companies_get_nothing_new(): void
    {
        SocialAccount::query()->update(['last_synced_at' => now()]);
        $this->acme->forceFill(['ai_enabled' => false])->save();
        $this->fakeClaude();

        $this->artisan('assistant:reports')->assertSuccessful();
        Livewire::actingAs($this->user)->test(WeeklyReports::class)
            ->assertSee('switched off for this company')->assertDontSee('Generate now')->call('generate');

        $this->assertSame(0, AssistantReport::count());
    }

    public function test_super_admins_set_limits_and_the_switch(): void
    {
        $this->spend(4);
        $this->spend(1.5, $this->rival);
        $page = Livewire::actingAs($this->admin)->test(AiUsage::class)
            ->assertSee('$5.50')->assertSee('of $10.00')->assertSee('claude-opus-5-6')
            ->set("limits.{$this->acme->id}", '-1')->call('saveLimit', $this->acme->id)->assertHasErrors()
            ->set("limits.{$this->acme->id}", '25')->call('saveLimit', $this->acme->id)->assertHasNoErrors()->assertSee('of $25.00')
            ->call('toggle', $this->rival->id);
        $this->assertSame([25.0, 10.0], [(new Allowance($this->acme->fresh()))->limit(), (new Allowance($this->rival->fresh()))->limit()]);
        $this->assertFalse($this->rival->fresh()->ai_enabled);

        $page->set("limits.{$this->acme->id}", '')->call('saveLimit', $this->acme->id);
        $this->assertNull($this->acme->fresh()->ai_monthly_limit);
        $page->set('month', '2026-11')->assertSee('Nothing used this month');
    }

    public function test_others_only_see_their_own_company(): void
    {
        Livewire::actingAs($this->user)->test(AiUsage::class)->assertForbidden();

        $this->spend(3, $this->rival);
        $this->user->givePermissionTo('ai-manage');
        Livewire::actingAs($this->user)->test(AiUsage::class)->assertSee('Acme')->assertDontSee('Rival')->assertDontSee('$3.00');
        Livewire::actingAs($this->user)->test(AiUsage::class)->call('toggle', $this->acme->id)->assertForbidden();
        Livewire::actingAs($this->user)->test(AiUsage::class)->set("limits.{$this->acme->id}", '999')->call('saveLimit', $this->acme->id)->assertForbidden();
        $this->assertNull($this->acme->fresh()->ai_monthly_limit);
    }
}
