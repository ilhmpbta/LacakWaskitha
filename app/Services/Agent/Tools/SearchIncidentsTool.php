<?php

namespace App\Services\Agent\Tools;

use App\Models\Incident;
use App\Services\Agent\TimeWindow;
use Illuminate\Database\Eloquent\Collection;
use Prism\Prism\Tool;

class SearchIncidentsTool extends Tool
{
    /** @var list<string> */
    private const SEVERITIES = ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'];

    /** @var list<string> */
    private const STATUSES = ['NEW', 'ANALYZING', 'MITIGATING', 'MITIGATED', 'RESOLVED', 'FALSE_POSITIVE'];

    public function __construct()
    {
        $this->as('search_incidents')
            ->for('Search recent security incidents with optional filters. Read-only.')
            ->withStringParameter('since', 'Time window ending now, e.g. "30m", "6h", or "7d". Defaults to 24h; maximum 30d.', false)
            ->withEnumParameter('severity', 'Filter by incident severity.', self::SEVERITIES, false)
            ->withEnumParameter('status', 'Filter by incident status.', self::STATUSES, false)
            ->withStringParameter('attacker_ip', 'Filter by exact attacker IP address.', false)
            ->withStringParameter('target_server', 'Filter by exact target server name.', false)
            ->withStringParameter('rule_id', 'Filter by exact triggered rule ID.', false)
            ->withStringParameter('search', 'Case-insensitive substring to match in the incident title.', false)
            ->withNumberParameter('limit', 'Maximum results to return (1-20, default 20).', false)
            ->using(function (
                string $since = '24h',
                ?string $severity = null,
                ?string $status = null,
                ?string $attacker_ip = null,
                ?string $target_server = null,
                ?string $rule_id = null,
                ?string $search = null,
                int|float|string|null $limit = null,
            ): string {
                $range = TimeWindow::range(trim($since));

                if ($range === null) {
                    return (string) json_encode([
                        'success' => false,
                        'error' => 'Invalid time window. Use a value like 30m, 6h, or 7d (maximum 30d).',
                    ]);
                }

                $severity = $this->normalizeFilter($severity);
                if ($severity !== null && ! in_array(strtoupper($severity), self::SEVERITIES, true)) {
                    return (string) json_encode([
                        'success' => false,
                        'error' => 'Severity must be one of LOW, MEDIUM, HIGH, or CRITICAL.',
                    ]);
                }
                $severity = $severity !== null ? strtoupper($severity) : null;

                $status = $this->normalizeFilter($status);
                if ($status !== null && ! in_array(strtoupper($status), self::STATUSES, true)) {
                    return (string) json_encode([
                        'success' => false,
                        'error' => 'Status must be one of NEW, ANALYZING, MITIGATING, MITIGATED, RESOLVED, or FALSE_POSITIVE.',
                    ]);
                }
                $status = $status !== null ? strtoupper($status) : null;

                $attackerIp = $this->normalizeFilter($attacker_ip);
                if ($attackerIp !== null && filter_var($attackerIp, FILTER_VALIDATE_IP) === false) {
                    return (string) json_encode([
                        'success' => false,
                        'error' => 'Invalid IP format',
                    ]);
                }

                $targetServer = $this->normalizeFilter($target_server);
                $ruleId = $this->normalizeFilter($rule_id);
                $search = $this->normalizeFilter($search);
                $limit = $this->normalizeLimit($limit, 20, 20);

                $query = Incident::query()
                    ->where('first_seen', '>=', $range['from']->toIso8601String())
                    ->where('first_seen', '<=', $range['to']->toIso8601String());

                if ($severity !== null) {
                    $query->where('severity', $severity);
                }
                if ($status !== null) {
                    $query->where('status', $status);
                }
                if ($attackerIp !== null) {
                    $query->where('attacker_ip', $attackerIp);
                }
                if ($targetServer !== null) {
                    $query->where('target_server', $targetServer);
                }
                if ($ruleId !== null) {
                    $query->where('triggered_rule_id', $ruleId);
                }
                if ($search !== null) {
                    $query->where('title', 'like', '%'.$search.'%');
                }

                /** @var Collection<int, Incident> $incidents */
                $incidents = $query
                    ->orderByDesc('first_seen')
                    ->limit($limit)
                    ->get();

                return (string) json_encode([
                    'success' => true,
                    'window' => $since,
                    'from' => $range['from']->toIso8601String(),
                    'to' => $range['to']->toIso8601String(),
                    'count' => $incidents->count(),
                    'limit' => $limit,
                    'incidents' => $incidents->map(fn (Incident $incident): array => [
                        'incident_id' => $incident->incident_id,
                        'title' => $incident->title,
                        'severity' => $incident->severity,
                        'status' => $incident->status,
                        'target_server' => $incident->target_server,
                        'attacker_ip' => $incident->attacker_ip,
                        'triggered_rule_id' => $incident->triggered_rule_id,
                        'log_count_in_window' => (int) $incident->log_count_in_window,
                        'first_seen' => $incident->first_seen,
                        'last_seen' => $incident->last_seen,
                    ])->all(),
                ]);
            });
    }

    private function normalizeFilter(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeLimit(int|float|string|null $limit, int $default, int $max): int
    {
        if ($limit === null || $limit === '') {
            return $default;
        }

        if (is_string($limit) && ! is_numeric($limit)) {
            return $default;
        }

        return max(1, min($max, (int) $limit));
    }
}
