<?php

namespace Tests\Feature\Ingestion;

use App\Jobs\ProcessIngestedLogJob;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IngestAuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.ingestion.token', 'test-agent-secret');
        Queue::fake();
    }

    public function test_valid_agent_token_accepts_the_log(): void
    {
        $response = $this->postJson('/api/ingest/logs', $this->validPayload(), [
            'X-Agent-Token' => 'test-agent-secret',
        ]);

        $response->assertAccepted();
        Queue::assertPushedOn('ingestion', ProcessIngestedLogJob::class);
    }

    public function test_ingest_endpoint_normalizes_timestamps_to_utc(): void
    {
        $this->postJson('/api/ingest/logs', [
            ...$this->validPayload(),
            'timestamp' => '2026-10-17T19:00:00+07:00',
        ], [
            'X-Agent-Token' => 'test-agent-secret',
        ])->assertAccepted();

        Queue::assertPushed(ProcessIngestedLogJob::class, function (ProcessIngestedLogJob $job): bool {
            return $job->log->timestamp === '2026-10-17T12:00:00+00:00';
        });
    }

    public function test_missing_agent_token_is_rejected(): void
    {
        $this->postJson('/api/ingest/logs', $this->validPayload())
            ->assertUnauthorized();

        Queue::assertNothingPushed();
    }

    public function test_invalid_agent_token_is_rejected(): void
    {
        $this->postJson('/api/ingest/logs', $this->validPayload(), [
            'X-Agent-Token' => 'wrong-secret',
        ])->assertUnauthorized();

        Queue::assertNothingPushed();
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(): array
    {
        return [
            'timestamp' => '2026-10-17T12:00:00+00:00',
            'source_server' => 'auth-srv-01',
            'log_type' => 'auth_log',
            'severity' => 'MEDIUM',
            'source_ip' => '1.2.3.4',
            'destination_port' => 22,
            'event_type' => 'SSH_LOGIN_FAILED',
            'raw_message' => 'Failed password for root from 1.2.3.4',
            'metadata' => [],
        ];
    }
}
