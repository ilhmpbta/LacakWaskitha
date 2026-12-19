<?php

namespace App\Services\Agent\Tools;

use App\Models\AgentRun;
use App\Models\Incident;
use Illuminate\Support\Str;
use Prism\Prism\Tool;

class GetIncidentTool extends Tool
{
    public function __construct()
    {
        $this->as('get_incident')
            ->for('Get one incident, its logs summary, and the latest agent investigation conclusion. Read-only.')
            ->withStringParameter('incident_id', 'Exact incident identifier, e.g. "inc-20261219-001".')
            ->using(function (string $incident_id): string {
                $incidentId = trim($incident_id);

                if ($incidentId === '') {
                    return (string) json_encode([
                        'success' => false,
                        'error' => 'Incident ID is required.',
                    ]);
                }

                $incident = Incident::query()
                    ->where('incident_id', $incidentId)
                    ->first();

                if ($incident === null) {
                    return (string) json_encode([
                        'success' => false,
                        'error' => 'Incident not found.',
                    ]);
                }

                $run = AgentRun::query()
                    ->where('incident_id', $incident->incident_id)
                    ->latest('id')
                    ->first();

                return (string) json_encode([
                    'success' => true,
                    'incident' => [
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
                        'logs_summary' => $this->normalizeLogsSummary($incident->logs_summary),
                    ],
                    'latest_agent_run' => $run === null ? null : [
                        'status' => $run->status,
                        'conclusion' => $run->conclusion_json,
                        'final_response' => $run->final_response === null
                            ? null
                            : Str::limit($run->final_response, 2000),
                        'error_message' => $run->error_message === null
                            ? null
                            : Str::limit($run->error_message, 500),
                    ],
                ]);
            });
    }

    /**
     * @return array<int, mixed>
     */
    private function normalizeLogsSummary(mixed $summary): array
    {
        if (is_string($summary)) {
            $decoded = json_decode($summary, true);
            $summary = is_array($decoded) ? $decoded : [];
        }

        return is_array($summary) ? array_values($summary) : [];
    }
}
