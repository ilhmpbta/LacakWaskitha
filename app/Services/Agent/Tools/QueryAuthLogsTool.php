<?php

namespace App\Services\Agent\Tools;

use App\Models\Log;
use App\Services\Agent\TimeWindow;
use Illuminate\Database\Eloquent\Collection;
use Prism\Prism\Tool;

class QueryAuthLogsTool extends Tool
{
    public function __construct()
    {
        $this->as('query_auth_logs')
            ->for('Query authentication logs for a specific source IP within a time window.')
            ->withStringParameter('source_ip', 'IPv4 or IPv6 source IP address.')
            ->withStringParameter('since', 'Time window, e.g. "30s", "5m", or "1h".')
            ->using(function (string $source_ip, string $since): string {
                if (filter_var($source_ip, FILTER_VALIDATE_IP) === false) {
                    return (string) json_encode([
                        'success' => false,
                        'error' => 'Invalid IP format',
                    ]);
                }

                $range = TimeWindow::range($since);

                if ($range === null) {
                    return (string) json_encode([
                        'success' => false,
                        'error' => 'Invalid time window. Use a value like 30s, 5m, 1h, or 2d (maximum 30d).',
                    ]);
                }

                $from = $range['from'];
                $to = $range['to'];

                /** @var Collection<int, Log> $logs */
                $logs = Log::query()
                    ->where('source_ip', $source_ip)
                    ->where('log_type', 'auth_log')
                    ->where('timestamp', '>=', $from->toIso8601String())
                    ->where('timestamp', '<=', $to->toIso8601String())
                    ->get(['event_type', 'metadata']);

                $failedAttempts = $logs->where('event_type', 'SSH_LOGIN_FAILED')->count();
                $successfulLogins = $logs->where('event_type', 'SSH_LOGIN_SUCCESS')->count();
                $attemptedUsers = $logs
                    ->pluck('metadata')
                    ->map(fn (mixed $metadata): ?string => is_array($metadata) && isset($metadata['attempted_user'])
                        ? (string) $metadata['attempted_user']
                        : null)
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                return (string) json_encode([
                    'success' => true,
                    'source_ip' => $source_ip,
                    'window' => $since,
                    'from' => $from->toIso8601String(),
                    'to' => $to->toIso8601String(),
                    'failed_attempts' => $failedAttempts,
                    'successful_logins' => $successfulLogins,
                    'attempted_users' => $attemptedUsers,
                ]);
            });
    }
}
