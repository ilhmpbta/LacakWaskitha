<?php

namespace Tests\Unit\Correlation;

use App\DataObjects\NormalizedLogDTO;
use App\Services\Correlation\CorrelationContext;
use PHPUnit\Framework\TestCase;

class CorrelationContextTest extends TestCase
{
    public function test_it_orders_window_timestamps_by_instant_not_by_string(): void
    {
        $context = new CorrelationContext($this->log());
        $context->windowLogs = [
            // 15:30 WIB is 08:30 UTC, earlier than 09:00 UTC even though its
            // local wall-clock string sorts later.
            ['timestamp' => '2026-10-17T15:30:00+07:00', 'raw_message' => 'first'],
            ['timestamp' => '2026-10-17T09:00:00+00:00', 'raw_message' => 'last'],
        ];

        $this->assertSame('2026-10-17T08:30:00+00:00', $context->firstSeen());
        $this->assertSame('2026-10-17T09:00:00+00:00', $context->lastSeen());
    }

    private function log(): NormalizedLogDTO
    {
        return new NormalizedLogDTO(
            id: '0192a8b6-5d5b-7d8b-9f32-6b3ac6f4d10b',
            timestamp: '2026-10-17T09:00:00+00:00',
            source_server: 'auth-srv-01',
            log_type: 'auth_log',
            severity: 'MEDIUM',
            source_ip: '1.2.3.4',
            destination_port: 22,
            event_type: 'SSH_LOGIN_FAILED',
            raw_message: 'Failed password',
            metadata: [],
        );
    }
}
