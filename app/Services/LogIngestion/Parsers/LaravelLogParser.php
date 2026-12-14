<?php

namespace App\Services\LogIngestion\Parsers;

use App\DataObjects\NormalizedLogDTO;
use App\Services\LogIngestion\LogParserInterface;
use Illuminate\Support\Str;

/**
 * Parses Laravel's own log lines.
 *
 * [2026-12-14 09:45:30] local.ERROR: SQLSTATE[HY000]: General error: 5 database is locked {...}
 *
 * The application's errors are a signal in their own right — a SOC that only
 * watches auth and web logs is blind to its own application failing, which is
 * often the visible half of an attack.
 */
class LaravelLogParser implements LogParserInterface
{
    public function sourceType(): string
    {
        return 'laravel_log';
    }

    public function parse(string $rawLine): NormalizedLogDTO
    {
        $eventType = 'APP_EVENT';
        $severity = 'LOW';
        $level = null;
        $timestamp = now()->toIso8601String();

        // Laravel writes "[timestamp] environment.LEVEL: message", where the
        // environment part is optional in some configurations.
        if (preg_match('/^\[([^\]]+)\]\s+(?:[^\s.]+\.)?(DEBUG|INFO|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY):\s*(.*)$/is', $rawLine, $matches)) {
            $parsedStamp = strtotime($matches[1]);

            if ($parsedStamp !== false) {
                $timestamp = date('c', $parsedStamp);
            }

            $level = strtolower($matches[2]);

            [$eventType, $severity] = match (strtoupper($level)) {
                'ERROR' => ['APP_ERROR', 'HIGH'],
                'CRITICAL', 'ALERT', 'EMERGENCY' => ['APP_CRITICAL', 'CRITICAL'],
                'WARNING' => ['APP_WARNING', 'MEDIUM'],
                default => ['APP_EVENT', 'LOW'],
            };
        }

        return new NormalizedLogDTO(
            id: (string) Str::uuid(),
            timestamp: $timestamp,
            source_server: '',
            // The application log is application_log: the endpoint's log_type
            // enum has no better fit, and correlation keys off event_type.
            log_type: 'application_log',
            severity: $severity,
            source_ip: '',
            destination_port: 0,
            event_type: $eventType,
            raw_message: $rawLine,
            metadata: array_filter(['level' => $level]),
        );
    }
}
