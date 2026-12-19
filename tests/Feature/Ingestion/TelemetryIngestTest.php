<?php

namespace Tests\Feature\Ingestion;

use App\Jobs\ProcessIngestedLogJob;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelemetryIngestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.ingestion.token', 'test-agent-secret');
        Queue::fake();
    }

    public function test_raw_telemetry_is_accepted_and_parsed(): void
    {
        $response = $this->withHeader('X-Agent-Token', 'test-agent-secret')->postJson('/api/telemetry/logs', [
            'host' => 'auth-srv-01',
            'source' => 'auth.log',
            'payload' => 'Oct 17 12:00:00 auth-srv-01 sshd[123]: Failed password for root from 203.0.113.10 port 22222 ssh2',
            'timestamp' => '2026-10-17T12:00:00+00:00',
        ]);

        $response->assertAccepted();
        Queue::assertPushedOn('ingestion', ProcessIngestedLogJob::class);
        Queue::assertPushed(ProcessIngestedLogJob::class, function (ProcessIngestedLogJob $job): bool {
            return $job->log->source_server === 'auth-srv-01'
                && $job->log->timestamp === '2026-10-17T12:00:00+00:00'
                && $job->log->log_type === 'auth_log'
                && $job->log->event_type === 'SSH_LOGIN_FAILED';
        });
    }

    public function test_raw_telemetry_timestamps_are_normalized_to_utc(): void
    {
        $this->withHeader('X-Agent-Token', 'test-agent-secret')->postJson('/api/telemetry/logs', [
            'host' => 'auth-srv-01',
            'source' => 'auth.log',
            'payload' => 'Oct 17 19:00:00 auth-srv-01 sshd[123]: Failed password for root from 203.0.113.10 port 22222 ssh2',
            'timestamp' => '2026-10-17T19:00:00+07:00',
        ])->assertAccepted();

        Queue::assertPushed(ProcessIngestedLogJob::class, function (ProcessIngestedLogJob $job): bool {
            return $job->log->timestamp === '2026-10-17T12:00:00+00:00';
        });
    }

    public function test_raw_telemetry_rejects_an_invalid_token(): void
    {
        $this->withHeader('X-Agent-Token', 'wrong-secret')->postJson('/api/telemetry/logs', $this->payload())
            ->assertUnauthorized();

        Queue::assertNothingPushed();
    }

    public function test_raw_telemetry_rejects_an_unsupported_source(): void
    {
        $this->withHeader('X-Agent-Token', 'test-agent-secret')->postJson('/api/telemetry/logs', [
            ...$this->payload(),
            'source' => 'unknown.log',
        ])->assertUnprocessable();

        Queue::assertNothingPushed();
    }

    public function test_raw_telemetry_requires_a_payload(): void
    {
        $this->withHeader('X-Agent-Token', 'test-agent-secret')->postJson('/api/telemetry/logs', [
            'host' => 'auth-srv-01',
            'source' => 'auth.log',
        ])->assertUnprocessable();

        Queue::assertNothingPushed();
    }

    /**
     * @return array<string, string>
     */
    private function payload(): array
    {
        return [
            'host' => 'auth-srv-01',
            'source' => 'auth.log',
            'payload' => 'Oct 17 12:00:00 auth-srv-01 sshd[123]: Failed password for root from 203.0.113.10 port 22222 ssh2',
        ];
    }
}
