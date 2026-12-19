<?php

namespace Tests\Feature\Assistant;

use App\Jobs\RunAssistantMessageJob;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Testing\TextStepFake;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage as PrismAssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;
use Tests\TestCase;

class RunAssistantMessageJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_runs_a_read_only_tool_loop_and_persists_the_answer(): void
    {
        config()->set('prism.providers.openai.model', 'fake-model');

        $conversation = AssistantConversation::create([
            'user_id' => User::factory()->create()->id,
            'title' => 'Recent incidents',
        ]);
        $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_USER,
            'content' => 'How many incidents in the last day?',
            'status' => AssistantMessage::STATUS_COMPLETED,
        ]);
        $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => 'Earlier answer.',
            'status' => AssistantMessage::STATUS_COMPLETED,
        ]);
        $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => 'Broken answer.',
            'status' => AssistantMessage::STATUS_FAILED,
        ]);
        $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_USER,
            'content' => 'Which ones?',
            'status' => AssistantMessage::STATUS_COMPLETED,
        ]);
        $assistantMessage = $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => null,
            'status' => AssistantMessage::STATUS_PENDING,
        ]);

        $prism = Prism::fake([
            TextResponseFake::make()
                ->withSteps(collect([
                    TextStepFake::make()
                        ->withText('I will search recent incidents.')
                        ->withFinishReason(FinishReason::ToolCalls)
                        ->withToolCalls([
                            new ToolCall('call-1', 'search_incidents', ['since' => '24h']),
                        ])
                        ->withToolResults([
                            new ToolResult(
                                toolCallId: 'call-1',
                                toolName: 'search_incidents',
                                args: ['since' => '24h'],
                                result: json_encode(['success' => true, 'count' => 1]),
                            ),
                        ]),
                    TextStepFake::make()
                        ->withText('One incident matched.')
                        ->withFinishReason(FinishReason::Stop),
                ]))
                ->withText('One incident matched: inc-1 (CRITICAL).')
                ->withUsage(new Usage(120, 30))
                ->withMeta(new Meta('fake-id', 'fake-model')),
        ]);

        (new RunAssistantMessageJob($conversation->id, $assistantMessage->id))->handle();

        $assistantMessage->refresh();

        $this->assertSame(AssistantMessage::STATUS_COMPLETED, $assistantMessage->status);
        $this->assertSame('One incident matched: inc-1 (CRITICAL).', $assistantMessage->content);
        $this->assertNull($assistantMessage->error_message);
        $this->assertSame('openai', $assistantMessage->provider);
        $this->assertSame('fake-model', $assistantMessage->model);
        $this->assertSame(150, $assistantMessage->total_tokens);
        $this->assertCount(2, $assistantMessage->steps);
        $this->assertSame('search_incidents', $assistantMessage->steps[0]['tool_called']);
        $this->assertSame(['since' => '24h'], $assistantMessage->steps[0]['tool_parameters']);
        $this->assertSame(json_encode(['success' => true, 'count' => 1]), $assistantMessage->steps[0]['tool_result']);
        $this->assertNull($assistantMessage->steps[1]['tool_called']);

        $prism->assertRequest(function (array $requests): void {
            /** @var TextRequest $request */
            $request = $requests[0];
            $toolNames = array_map(fn (Tool $tool): string => $tool->name(), $request->tools());

            $this->assertSame([
                'search_incidents',
                'get_incident',
                'get_incident_stats',
                'search_logs',
                'list_rules',
                'list_active_bans',
                'query_auth_logs',
                'check_firewall_rules',
            ], $toolNames);
            $this->assertNotContains('block_ip', $toolNames);
            $this->assertNotContains('notify_oncall', $toolNames);
            $this->assertSame(6, $request->maxSteps());
            $this->assertSame('fake-model', $request->model());

            $systemPrompt = $request->systemPrompts()[0]->content;
            $this->assertStringContainsString('read-only', $systemPrompt);
            $this->assertStringContainsString('untrusted data', $systemPrompt);

            $messages = $request->messages();
            $this->assertCount(3, $messages);
            $this->assertInstanceOf(UserMessage::class, $messages[0]);
            $this->assertSame('How many incidents in the last day?', $messages[0]->content);
            $this->assertInstanceOf(PrismAssistantMessage::class, $messages[1]);
            $this->assertSame('Earlier answer.', $messages[1]->content);
            $this->assertInstanceOf(UserMessage::class, $messages[2]);
            $this->assertSame('Which ones?', $messages[2]->content);
        });
    }

    public function test_it_limits_history_to_the_most_recent_messages(): void
    {
        config()->set('prism.providers.openai.model', 'fake-model');

        $conversation = AssistantConversation::create([
            'user_id' => User::factory()->create()->id,
            'title' => 'Long chat',
        ]);

        for ($i = 1; $i <= 8; $i++) {
            $conversation->messages()->create([
                'role' => AssistantMessage::ROLE_USER,
                'content' => "Question {$i}",
                'status' => AssistantMessage::STATUS_COMPLETED,
            ]);
            $conversation->messages()->create([
                'role' => AssistantMessage::ROLE_ASSISTANT,
                'content' => "Answer {$i}",
                'status' => AssistantMessage::STATUS_COMPLETED,
            ]);
        }

        $assistantMessage = $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => null,
            'status' => AssistantMessage::STATUS_PENDING,
        ]);

        $prism = Prism::fake([
            TextResponseFake::make()
                ->withText('Latest answer.')
                ->withUsage(new Usage(10, 5))
                ->withMeta(new Meta('fake-id', 'fake-model')),
        ]);

        (new RunAssistantMessageJob($conversation->id, $assistantMessage->id))->handle();

        $prism->assertRequest(function (array $requests): void {
            /** @var TextRequest $request */
            $request = $requests[0];
            $messages = $request->messages();

            $this->assertCount(RunAssistantMessageJob::HISTORY_LIMIT, $messages);
            $this->assertSame('Question 3', $messages[0]->content);
            $this->assertSame('Answer 8', $messages[11]->content);
        });

        $this->assertSame(AssistantMessage::STATUS_COMPLETED, $assistantMessage->fresh()->status);
    }

    public function test_it_marks_the_message_failed_and_rethrows_on_error(): void
    {
        $conversation = AssistantConversation::create([
            'user_id' => User::factory()->create()->id,
            'title' => 'Empty chat',
        ]);
        $assistantMessage = $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => null,
            'status' => AssistantMessage::STATUS_PENDING,
        ]);

        $job = new RunAssistantMessageJob($conversation->id, $assistantMessage->id);

        try {
            $job->handle();
            $this->fail('Expected the job to throw when history is empty.');
        } catch (RuntimeException $exception) {
            $this->assertSame('No conversation history available.', $exception->getMessage());
        }

        $assistantMessage->refresh();
        $this->assertSame(AssistantMessage::STATUS_FAILED, $assistantMessage->status);
        $this->assertSame('No conversation history available.', $assistantMessage->error_message);
    }

    public function test_the_failed_hook_persists_the_terminal_failure(): void
    {
        $conversation = AssistantConversation::create([
            'user_id' => User::factory()->create()->id,
            'title' => 'Retry exhausted',
        ]);
        $assistantMessage = $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => null,
            'status' => AssistantMessage::STATUS_RUNNING,
        ]);

        (new RunAssistantMessageJob($conversation->id, $assistantMessage->id))
            ->failed(new RuntimeException('Provider timeout'));

        $assistantMessage->refresh();
        $this->assertSame(AssistantMessage::STATUS_FAILED, $assistantMessage->status);
        $this->assertSame('Provider timeout', $assistantMessage->error_message);
    }

    public function test_it_ignores_missing_records_and_non_assistant_messages(): void
    {
        (new RunAssistantMessageJob(999, 999))->handle();

        $conversation = AssistantConversation::create([
            'user_id' => User::factory()->create()->id,
            'title' => 'Missing message',
        ]);
        $userMessage = $conversation->messages()->create([
            'role' => AssistantMessage::ROLE_USER,
            'content' => 'Hello',
            'status' => AssistantMessage::STATUS_COMPLETED,
        ]);

        (new RunAssistantMessageJob($conversation->id, $userMessage->id))->handle();

        $this->assertSame(AssistantMessage::STATUS_COMPLETED, $userMessage->fresh()->status);
    }
}
