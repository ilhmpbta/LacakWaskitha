<?php

namespace Tests\Unit\LogIngestion;

use App\Services\LogIngestion\LogParserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LaravelLogParserTest extends TestCase
{
    #[DataProvider('logLineProvider')]
    public function test_it_classifies_by_level(string $line, string $eventType, string $severity): void
    {
        $log = app(LogParserManager::class)->parse('laravel_log', $line);

        $this->assertSame('application_log', $log->log_type);
        $this->assertSame($eventType, $log->event_type);
        $this->assertSame($severity, $log->severity);
    }

    public function test_it_uses_the_log_line_own_timestamp(): void
    {
        $log = app(LogParserManager::class)->parse(
            'laravel_log',
            '[2026-12-14 09:45:30] local.ERROR: something failed',
        );

        $this->assertStringStartsWith('2026-12-14T09:45:30', $log->timestamp);
    }

    public function test_an_unparseable_line_does_not_crash_or_invent_a_level(): void
    {
        $log = app(LogParserManager::class)->parse('laravel_log', 'not a laravel line');

        $this->assertSame('APP_EVENT', $log->event_type);
        $this->assertSame('LOW', $log->severity);
        $this->assertSame([], $log->metadata);
    }

    /**
     * @return array<string, array{line: string, eventType: string, severity: string}>
     */
    public static function logLineProvider(): array
    {
        return [
            'error' => [
                'line' => '[2026-12-14 09:45:30] local.ERROR: SQLSTATE[HY000]: General error: 5 database is locked',
                'eventType' => 'APP_ERROR',
                'severity' => 'HIGH',
            ],
            'critical' => [
                'line' => '[2026-12-14 09:45:30] production.CRITICAL: disk full',
                'eventType' => 'APP_CRITICAL',
                'severity' => 'CRITICAL',
            ],
            'alert' => [
                'line' => '[2026-12-14 09:45:30] production.ALERT: service down',
                'eventType' => 'APP_CRITICAL',
                'severity' => 'CRITICAL',
            ],
            'warning' => [
                'line' => '[2026-12-14 09:45:30] local.WARNING: queue is slow',
                'eventType' => 'APP_WARNING',
                'severity' => 'MEDIUM',
            ],
            'info stays quiet' => [
                'line' => '[2026-12-14 09:45:30] local.INFO: Server running',
                'eventType' => 'APP_EVENT',
                'severity' => 'LOW',
            ],
            'level without an environment prefix' => [
                'line' => '[2026-12-14 09:45:30] ERROR: bare level',
                'eventType' => 'APP_ERROR',
                'severity' => 'HIGH',
            ],
        ];
    }
}
