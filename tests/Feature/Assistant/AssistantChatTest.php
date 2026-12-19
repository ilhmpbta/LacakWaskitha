<?php

namespace Tests\Feature\Assistant;

use App\Jobs\RunAssistantMessageJob;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AssistantChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_assistant_routes_require_authentication(): void
    {
        $this->get('/assistant')->assertRedirect('/login');
        $this->getJson('/assistant/conversations/1')->assertUnauthorized();
        $this->postJson('/assistant/conversations')->assertUnauthorized();
        $this->postJson('/assistant/conversations/1/messages', ['content' => 'Hello'])->assertUnauthorized();
        $this->deleteJson('/assistant/conversations/1')->assertUnauthorized();
    }

    public function test_index_lists_only_the_users_conversations_in_recent_order(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $older = AssistantConversation::create([
            'user_id' => $user->id,
            'title' => 'Older chat',
        ]);
        $older->forceFill(['updated_at' => now()->subMinutes(10)])->save();

        $newer = AssistantConversation::create([
            'user_id' => $user->id,
            'title' => 'Newer chat',
        ]);
        $newer->forceFill(['updated_at' => now()->subMinute()])->save();

        AssistantConversation::create([
            'user_id' => $other->id,
            'title' => 'Someone else',
        ]);

        $this->actingAs($user)->get('/assistant')->assertInertia(fn (Assert $page) => $page
            ->component('assistant/Index')
            ->has('conversations', 2)
            ->where('conversations.0.id', $newer->id)
            ->where('conversations.0.title', 'Newer chat')
            ->where('conversations.1.id', $older->id)
            ->where('conversations.1.title', 'Older chat')
        );
    }

    public function test_a_user_can_create_a_conversation(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/assistant/conversations', [
            'title' => '  Blocked IPs  ',
        ]);

        $response->assertCreated()
            ->assertJsonPath('conversation.title', 'Blocked IPs');

        $this->assertDatabaseHas('assistant_conversations', [
            'user_id' => $user->id,
            'title' => 'Blocked IPs',
        ]);

        $this->actingAs($user)->postJson('/assistant/conversations')
            ->assertCreated()
            ->assertJsonPath('conversation.title', null);

        $this->actingAs($user)->postJson('/assistant/conversations', [
            'title' => str_repeat('a', 121),
        ])->assertUnprocessable()->assertJsonValidationErrors('title');
    }

    public function test_show_returns_the_conversation_and_presented_messages(): void
    {
        $user = User::factory()->create();
        $conversation = AssistantConversation::create([
            'user_id' => $user->id,
            'title' => 'Incident review',
        ]);
        $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_USER,
            'content' => 'What happened?',
            'status' => AssistantMessage::STATUS_COMPLETED,
        ]);
        $message = $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => 'An SSH brute-force incident.',
            'status' => AssistantMessage::STATUS_COMPLETED,
            'steps' => [[
                'step' => 1,
                'thought' => 'Searching incidents.',
                'tool_called' => 'search_incidents',
                'tool_parameters' => ['since' => '24h'],
                'tool_result' => '{"success":true}',
            ]],
            'provider' => 'openai',
            'model' => 'test-model',
            'total_tokens' => 50,
        ]);

        $this->actingAs($user)
            ->getJson('/assistant/conversations/'.$conversation->id)
            ->assertOk()
            ->assertJsonPath('conversation.id', $conversation->id)
            ->assertJsonPath('conversation.title', 'Incident review')
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.role', 'user')
            ->assertJsonPath('messages.1.id', $message->id)
            ->assertJsonPath('messages.1.role', 'assistant')
            ->assertJsonPath('messages.1.status', 'COMPLETED')
            ->assertJsonPath('messages.1.steps.0.toolCalled', 'search_incidents')
            ->assertJsonPath('messages.1.steps.0.toolParameters.since', '24h')
            ->assertJsonPath('messages.1.errorMessage', null);
    }

    public function test_show_returns_not_found_for_another_users_conversation(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $conversation = AssistantConversation::create([
            'user_id' => $owner->id,
            'title' => 'Private chat',
        ]);

        $this->actingAs($intruder)
            ->getJson('/assistant/conversations/'.$conversation->id)
            ->assertNotFound();
    }

    public function test_posting_a_message_creates_the_pair_and_dispatches_the_agent_job(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $conversation = AssistantConversation::create([
            'user_id' => $user->id,
            'title' => null,
        ]);

        $response = $this->actingAs($user)->postJson(
            '/assistant/conversations/'.$conversation->id.'/messages',
            ['content' => '  Show critical incidents from the last hour  '],
        );

        $response->assertCreated()
            ->assertJsonPath('conversation.title', 'Show critical incidents from the last hour')
            ->assertJsonPath('userMessage.role', 'user')
            ->assertJsonPath('userMessage.content', 'Show critical incidents from the last hour')
            ->assertJsonPath('userMessage.status', 'COMPLETED')
            ->assertJsonPath('assistantMessage.role', 'assistant')
            ->assertJsonPath('assistantMessage.status', 'PENDING')
            ->assertJsonPath('assistantMessage.content', null);

        $userMessage = $conversation->messages()
            ->where('role', AssistantMessage::ROLE_USER)
            ->firstOrFail();
        $assistantMessage = $conversation->messages()
            ->where('role', AssistantMessage::ROLE_ASSISTANT)
            ->firstOrFail();

        $this->assertGreaterThan($userMessage->id, $assistantMessage->id);

        Queue::assertPushedOn(
            'agents',
            RunAssistantMessageJob::class,
            fn (RunAssistantMessageJob $job): bool => $job->conversationId === $conversation->id
                && $job->assistantMessageId === $assistantMessage->id,
        );

        // A later message keeps the automatically derived title.
        $this->actingAs($user)->postJson(
            '/assistant/conversations/'.$conversation->id.'/messages',
            ['content' => 'Thanks, list active bans too.'],
        )->assertCreated();

        $this->assertSame(
            'Show critical incidents from the last hour',
            $conversation->fresh()->title,
        );
        Queue::assertPushed(RunAssistantMessageJob::class, 2);
    }

    public function test_posting_a_message_validates_content(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $conversation = AssistantConversation::create([
            'user_id' => $user->id,
            'title' => 'Validation',
        ]);

        $uri = '/assistant/conversations/'.$conversation->id.'/messages';

        $this->actingAs($user)->postJson($uri, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');

        $this->actingAs($user)->postJson($uri, ['content' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');

        $this->actingAs($user)->postJson($uri, ['content' => str_repeat('x', 4001)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');

        $this->assertDatabaseCount('assistant_messages', 0);
        Queue::assertNothingPushed();
    }

    public function test_another_user_cannot_post_to_or_delete_a_conversation(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $conversation = AssistantConversation::create([
            'user_id' => $owner->id,
            'title' => 'Owner chat',
        ]);

        $this->actingAs($intruder)->postJson(
            '/assistant/conversations/'.$conversation->id.'/messages',
            ['content' => 'Read this for me'],
        )->assertNotFound();

        $this->actingAs($intruder)
            ->deleteJson('/assistant/conversations/'.$conversation->id)
            ->assertNotFound();

        $this->assertDatabaseCount('assistant_messages', 0);
        $this->assertDatabaseHas('assistant_conversations', ['id' => $conversation->id]);
        Queue::assertNothingPushed();
    }

    public function test_deleting_a_conversation_removes_its_messages(): void
    {
        $user = User::factory()->create();
        $conversation = AssistantConversation::create([
            'user_id' => $user->id,
            'title' => 'Temporary chat',
        ]);
        $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_USER,
            'content' => 'Hello',
            'status' => AssistantMessage::STATUS_COMPLETED,
        ]);

        $this->actingAs($user)
            ->deleteJson('/assistant/conversations/'.$conversation->id)
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertDatabaseCount('assistant_conversations', 0);
        $this->assertDatabaseCount('assistant_messages', 0);
    }

    public function test_posting_messages_is_rate_limited_per_user(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $conversation = AssistantConversation::create([
            'user_id' => $user->id,
            'title' => 'Rate limited',
        ]);
        $uri = '/assistant/conversations/'.$conversation->id.'/messages';

        for ($i = 1; $i <= 10; $i++) {
            $this->actingAs($user)->postJson($uri, ['content' => "Message {$i}"])
                ->assertCreated();
        }

        $this->actingAs($user)->postJson($uri, ['content' => 'One too many'])
            ->assertStatus(429);

        $this->assertDatabaseCount('assistant_messages', 20);

        // The window is per user: another operator is unaffected.
        $other = User::factory()->create();
        $otherConversation = AssistantConversation::create([
            'user_id' => $other->id,
            'title' => 'Own quota',
        ]);

        $this->actingAs($other)->postJson(
            '/assistant/conversations/'.$otherConversation->id.'/messages',
            ['content' => 'Hello from another user'],
        )->assertCreated();
    }
}
