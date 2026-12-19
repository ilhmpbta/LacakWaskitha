<?php

namespace Tests\Feature\Soc;

use App\Models\AgentRun;
use App\Models\Incident;
use App\Models\Log;
use App\Models\Rule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LiveDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_receives_persisted_logs_incidents_and_metrics(): void
    {
        $this->actingAs(User::factory()->create());
        $this->createLog('1.2.3.4');
        $this->createLog('1.2.3.5');
        $this->createIncident();

        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->has('logs', 2)
            ->has('incidents', 1)
            ->where('incidents.0.incident_id', 'inc-20261208-001')
            ->where('logs.0.source_ip', '1.2.3.4')
            ->has('metrics')
            ->where('metrics.activeIncidents', 1)
            ->where('metrics.protectedServers', 1)
            ->where('metrics.logsLastMinute', 2)
        );
    }

    public function test_incidents_index_returns_persisted_incidents(): void
    {
        $this->actingAs(User::factory()->create());
        $this->createIncident();

        $this->get('/incidents')->assertInertia(fn (Assert $page) => $page
            ->component('incidents/Index')
            ->has('incidents', 1)
            ->where('incidents.0.incident_id', 'inc-20261208-001')
            ->where('incidents.0.attacker_ip', '1.2.3.4')
        );
    }

    public function test_incident_show_returns_the_agent_conclusion(): void
    {
        $this->actingAs(User::factory()->create());
        $incident = $this->createIncident();
        $conclusion = 'Failed password attempts from 203.0.113.240 indicate a brute force against root.';
        AgentRun::create([
            'incident_id' => $incident->incident_id,
            'status' => 'COMPLETED',
            'execution_steps' => [],
            'final_response' => $conclusion,
        ]);

        $this->get('/incidents/'.$incident->incident_id)->assertInertia(fn (Assert $page) => $page
            ->component('incidents/Show')
            ->where('finalResponse', $conclusion)
        );
    }

    public function test_incident_show_omits_a_conclusion_when_the_run_died(): void
    {
        $this->actingAs(User::factory()->create());
        $incident = $this->createIncident();
        AgentRun::create([
            'incident_id' => $incident->incident_id,
            'status' => 'FAILED',
            'execution_steps' => [],
            'final_response' => null,
            'error_message' => 'OpenAI Error [404]: model not available',
        ]);

        $this->get('/incidents/'.$incident->incident_id)->assertInertia(fn (Assert $page) => $page
            ->component('incidents/Show')
            ->where('finalResponse', null)
            ->where('runError', 'OpenAI Error [404]: model not available')
        );
    }

    public function test_the_agent_run_endpoint_returns_the_same_steps_as_the_page(): void
    {
        $this->actingAs(User::factory()->create());
        $incident = $this->createIncident();
        AgentRun::create([
            'incident_id' => $incident->incident_id,
            'status' => 'COMPLETED',
            'execution_steps' => [
                [
                    'step' => 1,
                    'thought' => 'Inspecting logs.',
                    'tool_called' => 'query_auth_logs',
                    'tool_result' => '{"success":true}',
                    'current_status' => 'ANALYZING',
                ],
            ],
            'final_response' => 'Brute force confirmed.',
        ]);

        $this->getJson('/incidents/'.$incident->incident_id.'/agent-run')
            ->assertOk()
            ->assertJson([
                'incidentId' => $incident->incident_id,
                'status' => 'NEW',
                'runStatus' => 'COMPLETED',
                'finalResponse' => 'Brute force confirmed.',
            ])
            ->assertJsonCount(1, 'steps')
            ->assertJsonPath('steps.0.toolCalled', 'query_auth_logs');
    }

    public function test_the_agent_run_endpoint_requires_authentication(): void
    {
        $incident = $this->createIncident();

        $this->getJson('/incidents/'.$incident->incident_id.'/agent-run')
            ->assertUnauthorized();
    }

    public function test_the_agent_run_endpoint_returns_404_for_an_unknown_incident(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/incidents/inc-does-not-exist/agent-run')->assertNotFound();
    }

    public function test_the_agent_run_endpoint_reports_a_missing_run_without_failing(): void
    {
        $this->actingAs(User::factory()->create());
        $incident = $this->createIncident();

        // An incident the agent has not been dispatched for yet: the poll must
        // return a usable body rather than an error the UI has to survive.
        $this->getJson('/incidents/'.$incident->incident_id.'/agent-run')
            ->assertOk()
            ->assertJson([
                'incidentId' => $incident->incident_id,
                'status' => 'NEW',
                'steps' => [],
                'runStatus' => null,
                'runError' => null,
            ]);
    }

    public function test_incidents_feed_returns_persisted_incidents(): void
    {
        $this->actingAs(User::factory()->create());
        $this->createIncident();

        $this->getJson('/incidents/feed')
            ->assertOk()
            ->assertJsonCount(1, 'incidents')
            ->assertJsonPath('incidents.0.incident_id', 'inc-20261208-001')
            ->assertJsonPath('incidents.0.attacker_ip', '1.2.3.4');
    }

    public function test_incidents_feed_requires_authentication(): void
    {
        $this->getJson('/incidents/feed')->assertUnauthorized();
    }

    public function test_incident_show_returns_persisted_incident_and_agent_steps(): void
    {
        $this->actingAs(User::factory()->create());
        $incident = $this->createIncident();
        AgentRun::create([
            'incident_id' => $incident->incident_id,
            'status' => 'COMPLETED',
            'execution_steps' => [
                [
                    'incident_id' => $incident->incident_id,
                    'step' => 1,
                    'thought' => 'Checking authentication logs.',
                    'tool_called' => 'query_auth_logs',
                    'tool_parameters' => ['source_ip' => '1.2.3.4'],
                    'tool_result' => '{"success":true}',
                    'current_status' => 'ANALYZING',
                ],
            ],
            'provider' => 'openai',
            'model' => 'test-model',
            'total_tokens' => 100,
        ]);

        $this->get('/incidents/'.$incident->incident_id)->assertInertia(fn (Assert $page) => $page
            ->component('incidents/Show')
            ->where('incident.incident_id', $incident->incident_id)
            ->where('incidentId', $incident->incident_id)
            ->has('steps', 1)
            ->where('steps.0.thought', 'Checking authentication logs.')
            ->where('steps.0.toolCalled', 'query_auth_logs')
            ->where('steps.0.status', 'ANALYZING')
        );
    }

    public function test_incident_show_returns_the_failure_reason_for_a_failed_run(): void
    {
        $this->actingAs(User::factory()->create());
        $incident = $this->createIncident();
        AgentRun::create([
            'incident_id' => $incident->incident_id,
            'status' => 'FAILED',
            'execution_steps' => [],
            'error_message' => 'OpenAI Error [404]: model not available',
        ]);

        $this->get('/incidents/'.$incident->incident_id)->assertInertia(fn (Assert $page) => $page
            ->component('incidents/Show')
            ->where('runStatus', 'FAILED')
            ->where('runError', 'OpenAI Error [404]: model not available')
            ->has('steps', 0)
        );
    }

    public function test_incident_show_returns_not_found_for_unknown_incident(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/incidents/inc-does-not-exist')->assertNotFound();
    }

    public function test_logs_index_returns_persisted_logs_in_chronological_order(): void
    {
        $this->actingAs(User::factory()->create());
        $this->createLog('1.2.3.4', '2026-12-08T12:00:00+00:00');
        $this->createLog('5.6.7.8', '2026-12-08T12:01:00+00:00');

        $this->get('/logs')->assertInertia(fn (Assert $page) => $page
            ->component('logs/Index')
            ->has('logs', 2)
            ->where('logs.0.source_ip', '1.2.3.4')
            ->where('logs.1.source_ip', '5.6.7.8')
        );
    }

    public function test_logs_feed_returns_persisted_logs_in_chronological_order(): void
    {
        $this->actingAs(User::factory()->create());
        $this->createLog('1.2.3.4', '2026-12-08T12:00:00+00:00');
        $this->createLog('5.6.7.8', '2026-12-08T12:01:00+00:00');

        $this->getJson('/logs/feed')
            ->assertOk()
            ->assertJsonCount(2, 'logs')
            ->assertJsonPath('logs.0.source_ip', '1.2.3.4')
            ->assertJsonPath('logs.1.source_ip', '5.6.7.8');
    }

    public function test_logs_feed_returns_only_the_newest_two_hundred_logs(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (range(0, 204) as $index) {
            $this->createLog(
                '10.0.0.'.$index,
                sprintf('2026-12-08T12:%02d:%02d+00:00', intdiv($index, 60), $index % 60),
            );
        }

        $this->getJson('/logs/feed')
            ->assertOk()
            ->assertJsonCount(200, 'logs')
            ->assertJsonPath('logs.0.source_ip', '10.0.0.5')
            ->assertJsonPath('logs.199.source_ip', '10.0.0.204');
    }

    public function test_logs_feed_requires_authentication(): void
    {
        $this->getJson('/logs/feed')->assertUnauthorized();
    }

    public function test_rules_index_returns_persisted_rules(): void
    {
        $this->actingAs(User::factory()->create());
        $this->createRule();

        $this->get('/rules')->assertInertia(fn (Assert $page) => $page
            ->component('rules/Index')
            ->has('rules', 1)
            ->where('rules.0.rule_id', 'RULE-SSH-01')
            ->where('rules.0.is_active', true)
        );
    }

    public function test_a_rule_can_be_toggled(): void
    {
        $this->actingAs(User::factory()->create());
        $rule = $this->createRule();

        $this->patch('/rules/'.$rule->id)->assertRedirect();
        $this->assertFalse($rule->fresh()->is_active);

        $this->patch('/rules/'.$rule->id)->assertRedirect();
        $this->assertTrue($rule->fresh()->is_active);
    }

    public function test_soc_routes_require_authentication(): void
    {
        foreach (['/dashboard', '/incidents', '/logs', '/rules'] as $uri) {
            $this->get($uri)->assertRedirect('/login');
        }
    }

    private function createLog(string $sourceIp, ?string $timestamp = null): Log
    {
        return Log::create([
            'id' => (string) Str::uuid(),
            'timestamp' => $timestamp ?? now()->toIso8601String(),
            'source_server' => 'auth-srv-01',
            'log_type' => 'auth_log',
            'severity' => 'HIGH',
            'source_ip' => $sourceIp,
            'destination_port' => 22,
            'event_type' => 'SSH_LOGIN_FAILED',
            'raw_message' => "Failed password from {$sourceIp}",
            'metadata' => ['attempted_user' => 'root'],
        ]);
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
            'last_seen' => '2026-12-08T12:00:30+00:00',
            'logs_summary' => ['Failed password for root'],
        ]);
    }

    private function createRule(): Rule
    {
        return Rule::create([
            'rule_id' => 'RULE-SSH-01',
            'name' => 'Potential SSH Brute Force Attack',
            'severity' => 'CRITICAL',
            'event_type' => 'SSH_LOGIN_FAILED',
            'log_type' => 'auth_log',
            'threshold' => 5,
            'window_seconds' => 60,
            'is_active' => true,
        ]);
    }
}
