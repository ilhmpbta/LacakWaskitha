<?php

namespace Tests\Feature\Correlation;

use App\DataObjects\NormalizedLogDTO;
use App\Jobs\CorrelationJob;
use App\Jobs\ProcessIngestedLogJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class IngestionCorrelationHandoffTest extends TestCase
{
    use RefreshDatabase;

    public function test_persisting_a_log_dispatches_correlation_on_the_correlation_queue(): void
    {
        Queue::fake();

        $log = new NormalizedLogDTO(
            id: (string) Str::uuid(),
            timestamp: '2026-10-17T12:00:00+00:00',
            source_server: 'auth-srv-01',
            log_type: 'auth_log',
            severity: 'MEDIUM',
            source_ip: '1.2.3.4',
            destination_port: 22,
            event_type: 'SSH_LOGIN_FAILED',
            raw_message: 'Failed password for root from 1.2.3.4',
            metadata: [],
        );

        (new ProcessIngestedLogJob($log))->handle();

        $this->assertDatabaseCount('logs', 1);
        Queue::assertPushedOn('correlation', CorrelationJob::class);
        Queue::assertPushed(
            CorrelationJob::class,
            fn (CorrelationJob $job): bool => $job->log->id === $log->id,
        );
    }

    public function test_reprocessing_the_same_log_is_retry_safe(): void
    {
        Queue::fake();

        $log = new NormalizedLogDTO(
            id: (string) Str::uuid(),
            timestamp: '2026-10-17T12:00:00+00:00',
            source_server: 'auth-srv-01',
            log_type: 'auth_log',
            severity: 'MEDIUM',
            source_ip: '1.2.3.4',
            destination_port: 22,
            event_type: 'SSH_LOGIN_FAILED',
            raw_message: 'Failed password for root from 1.2.3.4',
            metadata: [],
        );

        (new ProcessIngestedLogJob($log))->handle();
        (new ProcessIngestedLogJob($log))->handle();

        $this->assertDatabaseCount('logs', 1);
    }
}
