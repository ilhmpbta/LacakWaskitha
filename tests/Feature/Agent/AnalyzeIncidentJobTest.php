<?php

namespace Tests\Feature\Agent;

use App\Events\AgentExecutionUpdated;
use App\Jobs\AnalyzeIncidentJob;
use App\Models\AgentRun;
use App\Models\Incident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Testing\TextStepFake;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;
use Tests\TestCase;

class AnalyzeIncidentJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_runs_the_react_loop_and_persists_each_step(): void
    {
        config()->set('prism.providers.openai.model', 'fake-model');
        Event::fake([AgentExecutionUpdated::class]);

        $incident = $this->createIncident();
        Prism::fake([$this->fakeResponse()]);

        (new AnalyzeIncidentJob($incident->incident_id))->handle();

        $this->assertSame('MITIGATED', $incident->fresh()->status);

        $run = AgentRun::query()->where('incident_id', $incident->incident_id)->firstOrFail();

        $this->assertSame('COMPLETED', $run->status);
        $this->assertSame('Containment complete.', $run->final_response);
        $this->assertSame('openai', $run->provider);
        $this->assertSame('fake-model', $run->model);
        $this->assertSame(150, $run->total_tokens);
        $this->assertCount(4, $run->execution_steps);
        $this->assertSame('query_auth_logs', $run->execution_steps[1]['tool_called']);
        $this->assertSame('block_ip', $run->execution_steps[2]['tool_called']);
        $this->assertSame('MITIGATING', $run->execution_steps[2]['current_status']);
        $this->assertSame('MITIGATED', $run->execution_steps[3]['current_status']);

        Event::assertDispatchedTimes(AgentExecutionUpdated::class, 4);
        Event::assertDispatched(
            AgentExecutionUpdated::class,
            fn (AgentExecutionUpdated $event): bool => $event->payload->tool_called === 'block_ip'
                && $event->payload->current_status === 'MITIGATING'
        );
    }

    public function test_it_persists_the_structured_verdict(): void
    {
        config()->set('prism.providers.openai.model', 'fake-model');
        Event::fake([AgentExecutionUpdated::class]);

        $incident = $this->createIncident();
        Prism::fake([
            TextResponseFake::make()
                ->withSteps(collect([
                    TextStepFake::make()
                        ->withText('Benign probe.')
                        ->withFinishReason(FinishReason::Stop),
                ]))
                ->withText("Benign probe.\n\n".AnalyzeIncidentJob::VERDICT_MARKER.'{"verdict":"BENIGN","findings":["No failed attempts"],"actions":["query_auth_logs"],"recommendation":"Close as false positive."}')
                ->withUsage(new Usage(20, 10))
                ->withMeta(new Meta('fake-id', 'fake-model')),
        ]);

        (new AnalyzeIncidentJob($incident->incident_id))->handle();

        $run = AgentRun::query()->where('incident_id', $incident->incident_id)->firstOrFail();
        $this->assertSame('FALSE_POSITIVE', $incident->fresh()->status);
        $this->assertSame('BENIGN', $run->conclusion_json['verdict']);
        $this->assertSame(['No failed attempts'], $run->conclusion_json['findings']);
        $this->assertSame('Close as false positive.', $run->conclusion_json['recommendation']);
    }

    public function test_a_action_the_model_claims_but_did_not_take_is_not_trusted(): void
    {
        config()->set('prism.providers.openai.model', 'fake-model');
        Event::fake([AgentExecutionUpdated::class]);

        $incident = $this->createIncident();
        Prism::fake([
            TextResponseFake::make()
                ->withSteps(collect([
                    TextStepFake::make()
                        ->withText('Blocked it.')
                        ->withFinishReason(FinishReason::Stop),
                ]))
                // The model claims a block it never performed, and a notify it did.
                ->withText("Blocked it.\n\n".AnalyzeIncidentJob::VERDICT_MARKER.'{"verdict":"MALICIOUS","findings":["Brute force"],"actions":["block_ip on 1.2.3.4","notify_oncall"],"recommendation":"Monitor."}')
                ->withUsage(new Usage(20, 10))
                ->withMeta(new Meta('fake-id', 'fake-model')),
        ]);

        (new AnalyzeIncidentJob($incident->incident_id))->handle();

        $run = AgentRun::query()->where('incident_id', $incident->incident_id)->firstOrFail();

        // Verdict is stored as claimed — the claim is not laundered into fact —
        // and nothing was recorded as contained.
        $this->assertSame('MALICIOUS', $run->conclusion_json['verdict']);
        $this->assertSame('NEW', $incident->fresh()->status);
        $this->assertDatabaseCount('banned_ips', 0);
    }

    public function test_a_model_returning_no_structured_verdict_is_left_for_a_human(): void
    {
        config()->set('prism.providers.openai.model', 'fake-model');
        Event::fake([AgentExecutionUpdated::class]);

        $incident = $this->createIncident();
        Prism::fake([
            TextResponseFake::make()
                ->withSteps(collect([
                    TextStepFake::make()
                        ->withText('This is clearly a false positive and no action is required.')
                        ->withFinishReason(FinishReason::Stop),
                ]))
                ->withText('This is clearly a false positive and no action is required.')
                ->withUsage(new Usage(20, 10))
                ->withMeta(new Meta('fake-id', 'fake-model')),
        ]);

        (new AnalyzeIncidentJob($incident->incident_id))->handle();

        // Prose that reads like a false positive no longer closes the incident:
        // the old regex turned phrasing into a status. No verdict means NEW.
        $run = AgentRun::query()->where('incident_id', $incident->incident_id)->firstOrFail();
        $this->assertSame('NEW', $incident->fresh()->status);
        $this->assertNull($run->conclusion_json);
    }

    public function test_it_marks_an_unactionable_investigation_as_new(): void
    {
        config()->set('prism.providers.openai.model', 'fake-model');
        Event::fake([AgentExecutionUpdated::class]);

        $incident = $this->createIncident();
        Prism::fake([
            TextResponseFake::make()
                ->withSteps(collect([
                    TextStepFake::make()
                        ->withText('I could not gather enough evidence.')
                        ->withFinishReason(FinishReason::Stop),
                ]))
                ->withText('I could not gather enough evidence.')
                ->withMeta(new Meta('fake-id', 'fake-model'))
                ->withUsage(new Usage(20, 10)),
        ]);

        (new AnalyzeIncidentJob($incident->incident_id))->handle();

        $this->assertSame('NEW', $incident->fresh()->status);
        $this->assertDatabaseHas('agent_runs', [
            'incident_id' => $incident->incident_id,
            'status' => 'COMPLETED',
            'total_tokens' => 30,
        ]);
    }

    public function test_it_omits_the_firewall_tool_when_containment_is_disabled(): void
    {
        config()->set('prism.providers.openai.model', 'fake-model');
        config()->set('services.agent.firewall_enabled', false);
        Event::fake([AgentExecutionUpdated::class]);

        $incident = $this->createIncident();
        $prism = Prism::fake([
            TextResponseFake::make()
                ->withSteps(collect([
                    TextStepFake::make()
                        ->withText('Recommending containment instead of executing it.')
                        ->withFinishReason(FinishReason::Stop),
                ]))
                ->withText('Recommend blocking 1.2.3.4 for one hour.')
                ->withUsage(new Usage(20, 10))
                ->withMeta(new Meta('fake-id', 'fake-model')),
        ]);

        (new AnalyzeIncidentJob($incident->incident_id))->handle();

        $prism->assertRequest(function (array $requests): void {
            /** @var TextRequest $request */
            $request = $requests[0];
            $toolNames = array_map(fn (Tool $tool): string => $tool->name(), $request->tools());

            $this->assertNotContains('block_ip', $toolNames);
            $this->assertContains('notify_oncall', $toolNames);
            $this->assertStringContainsString('Firewall containment is disabled', $request->systemPrompts()[0]->content);
        });

        $this->assertSame('NEW', $incident->fresh()->status);
    }

    public function test_it_keeps_the_firewall_tool_enabled_by_default(): void
    {
        config()->set('prism.providers.openai.model', 'fake-model');
        Event::fake([AgentExecutionUpdated::class]);

        $incident = $this->createIncident();
        $prism = Prism::fake([$this->fakeResponse()]);

        (new AnalyzeIncidentJob($incident->incident_id))->handle();

        $prism->assertRequest(function (array $requests): void {
            /** @var TextRequest $request */
            $request = $requests[0];
            $toolNames = array_map(fn (Tool $tool): string => $tool->name(), $request->tools());

            $this->assertContains('block_ip', $toolNames);
        });

        $this->assertSame('MITIGATED', $incident->fresh()->status);
    }

    private function fakeResponse(): TextResponseFake
    {
        return TextResponseFake::make()
            ->withSteps(collect([
                TextStepFake::make()
                    ->withText('I will inspect authentication logs.')
                    ->withFinishReason(FinishReason::ToolCalls),
                TextStepFake::make()
                    ->withText('I found repeated failures and will check the firewall.')
                    ->withFinishReason(FinishReason::ToolCalls)
                    ->withToolCalls([
                        new ToolCall('call-1', 'query_auth_logs', ['source_ip' => '1.2.3.4', 'since' => '5m']),
                    ])
                    ->withToolResults([
                        new ToolResult(
                            toolCallId: 'call-1',
                            toolName: 'query_auth_logs',
                            args: ['source_ip' => '1.2.3.4', 'since' => '5m'],
                            result: json_encode(['success' => true, 'failed_attempts' => 5]),
                        ),
                    ]),
                TextStepFake::make()
                    ->withText('The source is brute-forcing SSH, so I will block it.')
                    ->withFinishReason(FinishReason::ToolCalls)
                    ->withToolCalls([
                        new ToolCall('call-2', 'block_ip', [
                            'ip' => '1.2.3.4',
                            'duration_seconds' => 3600,
                            'reason' => 'ssh-bruteforce',
                        ]),
                    ])
                    ->withToolResults([
                        new ToolResult(
                            toolCallId: 'call-2',
                            toolName: 'block_ip',
                            args: [
                                'ip' => '1.2.3.4',
                                'duration_seconds' => 3600,
                                'reason' => 'ssh-bruteforce',
                            ],
                            result: json_encode(['success' => true]),
                        ),
                    ]),
                TextStepFake::make()
                    ->withText('Containment complete.')
                    ->withFinishReason(FinishReason::Stop),
            ]))
            ->withText('Containment complete.')
            ->withUsage(new Usage(100, 50))
            ->withMeta(new Meta('fake-id', 'fake-model'));
    }

    private function createIncident(): Incident
    {
        return Incident::create([
            'incident_id' => 'inc-20261208-001',
            'title' => 'SSH brute-force attack on auth-srv-01',
            'severity' => 'CRITICAL',
            'status' => 'NEW',
            'target_server' => 'auth-srv-01',
            'attacker_ip' => '1.2.3.4',
            'triggered_rule_id' => 'RULE-SSH-01',
            'log_count_in_window' => 5,
            'first_seen' => '2026-12-08T12:00:00+00:00',
            'last_seen' => '2026-12-08T12:01:00+00:00',
            'logs_summary' => [],
        ]);
    }
}
