<?php

namespace Tests\Unit\Assistant;

use App\Models\AssistantMessage;
use App\Models\User;
use App\Support\AssistantPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssistantPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_conversations_and_messages_are_linked_and_cast(): void
    {
        $user = User::factory()->create();
        $conversation = $user->assistantConversations()->create([
            'title' => 'Recent incidents',
        ]);

        $message = $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => 'No critical incidents in the last 24 hours.',
            'status' => AssistantMessage::STATUS_COMPLETED,
            'steps' => [[
                'step' => 1,
                'thought' => 'Checking recent incidents.',
                'tool_called' => 'search_incidents',
                'tool_parameters' => ['since' => '24h'],
                'tool_result' => '{"success":true}',
            ]],
            'provider' => 'openai',
            'model' => 'test-model',
            'total_tokens' => 42,
        ]);

        $this->assertSame($user->id, $conversation->user->id);
        $this->assertSame($conversation->id, $message->conversation->id);
        $this->assertSame('search_incidents', $message->fresh()->steps[0]['tool_called']);
        $this->assertSame(42, $message->fresh()->total_tokens);
    }

    public function test_the_presenter_normalizes_conversation_and_message_shapes(): void
    {
        $user = User::factory()->create();
        $conversation = $user->assistantConversations()->create([
            'title' => 'Blocked IPs',
        ]);

        $message = $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => 'One active ban.',
            'status' => AssistantMessage::STATUS_COMPLETED,
            'steps' => [[
                'step' => 1,
                'thought' => 'Listing active bans.',
                'tool_called' => 'list_active_bans',
                'tool_parameters' => ['limit' => 20],
                'tool_result' => '{"success":true}',
            ]],
        ]);

        $presentedConversation = AssistantPresenter::conversation($conversation);
        $presentedMessage = AssistantPresenter::message($message);

        $this->assertSame([
            'id' => $conversation->id,
            'title' => 'Blocked IPs',
            'updatedAt' => $conversation->updated_at?->toIso8601String(),
        ], $presentedConversation);

        $this->assertSame($message->id, $presentedMessage['id']);
        $this->assertSame('assistant', $presentedMessage['role']);
        $this->assertSame('COMPLETED', $presentedMessage['status']);
        $this->assertNull($presentedMessage['errorMessage']);
        $this->assertSame([[
            'step' => 1,
            'thought' => 'Listing active bans.',
            'toolCalled' => 'list_active_bans',
            'toolParameters' => ['limit' => 20],
            'toolResult' => '{"success":true}',
        ]], $presentedMessage['steps']);
    }

    public function test_the_presenter_defaults_missing_steps_and_tool_fields(): void
    {
        $user = User::factory()->create();
        $conversation = $user->assistantConversations()->create(['title' => null]);
        $message = $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'status' => AssistantMessage::STATUS_PENDING,
            'steps' => [['step' => 2, 'thought' => 'Thinking.', 'tool_called' => null]],
        ]);

        $presented = AssistantPresenter::message($message);

        $this->assertNull(AssistantPresenter::conversation($conversation)['title']);
        $this->assertSame([[
            'step' => 2,
            'thought' => 'Thinking.',
            'toolCalled' => null,
            'toolParameters' => null,
            'toolResult' => null,
        ]], $presented['steps']);
        $this->assertSame([], AssistantPresenter::steps(null));
    }

    public function test_deleting_a_conversation_deletes_its_messages(): void
    {
        $user = User::factory()->create();
        $conversation = $user->assistantConversations()->create(['title' => 'Temporary']);
        $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_USER,
            'content' => 'Hello',
            'status' => AssistantMessage::STATUS_COMPLETED,
        ]);

        $conversation->delete();

        $this->assertDatabaseCount('assistant_conversations', 0);
        $this->assertDatabaseCount('assistant_messages', 0);
    }

    public function test_deleting_a_user_deletes_conversations_and_messages(): void
    {
        $user = User::factory()->create();
        $conversation = $user->assistantConversations()->create(['title' => 'Temporary']);
        $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_USER,
            'content' => 'Hello',
            'status' => AssistantMessage::STATUS_COMPLETED,
        ]);

        $user->delete();

        $this->assertDatabaseCount('assistant_conversations', 0);
        $this->assertDatabaseCount('assistant_messages', 0);
    }
}
