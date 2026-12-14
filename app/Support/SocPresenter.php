<?php

namespace App\Support;

use App\Models\AgentRun;
use App\Models\Incident;
use App\Models\Log;
use App\Models\Rule;

final class SocPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function log(Log $log): array
    {
        return [
            'id' => $log->id,
            'timestamp' => (string) $log->timestamp,
            'source_server' => $log->source_server,
            'log_type' => $log->log_type,
            'severity' => $log->severity,
            'source_ip' => $log->source_ip,
            'destination_port' => (int) $log->destination_port,
            'event_type' => $log->event_type,
            'raw_message' => $log->raw_message,
            'metadata' => is_array($log->metadata) ? $log->metadata : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function incident(Incident $incident): array
    {
        return [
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
            'logs_summary' => self::stringList($incident->logs_summary),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rule(Rule $rule): array
    {
        return [
            'id' => $rule->id,
            'rule_id' => $rule->rule_id,
            'name' => $rule->name,
            'severity' => $rule->severity,
            'log_type' => $rule->log_type,
            'threshold' => $rule->threshold,
            'window_seconds' => $rule->window_seconds,
            'is_active' => $rule->is_active,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function agentSteps(?AgentRun $run): array
    {
        $timestamp = $run?->updated_at?->toIso8601String()
            ?? $run?->created_at?->toIso8601String()
            ?? now()->toIso8601String();

        $persistedSteps = $run === null ? [] : $run->execution_steps;

        return array_values(collect($persistedSteps)
            ->map(function (array $step) use ($timestamp): array {
                return [
                    'step' => (int) ($step['step'] ?? 0),
                    'thought' => (string) ($step['thought'] ?? ''),
                    'toolCalled' => $step['tool_called'] ?? null,
                    'toolParameters' => is_array($step['tool_parameters'] ?? null) ? $step['tool_parameters'] : null,
                    'toolResult' => isset($step['tool_result']) ? (string) $step['tool_result'] : null,
                    'status' => (string) ($step['current_status'] ?? 'ANALYZING'),
                    'timestamp' => isset($step['timestamp']) ? (string) $step['timestamp'] : $timestamp,
                ];
            })
            ->filter(fn (array $step): bool => $step['step'] > 0)
            ->sortBy('step')
            ->values()
            ->all());
    }

    /**
     * The run's outcome, so a failure can be shown instead of an empty stream.
     *
     * @return array{runStatus: string|null, runError: string|null, finalResponse: string|null, conclusion: array<string, mixed>|null}
     */
    public static function agentRunOutcome(?AgentRun $run): array
    {
        return [
            'runStatus' => $run?->status,
            'runError' => $run?->error_message,
            // The verdict the agent exists to produce. Until it reached the page
            // the operator saw the tool calls and never the conclusion.
            'finalResponse' => $run?->final_response,
            'conclusion' => $run?->conclusion_json,
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        return collect($value)
            ->map(fn (mixed $item): string => is_scalar($item) ? (string) $item : (json_encode($item) ?: ''))
            ->filter(fn (string $item): bool => $item !== '')
            ->values()
            ->all();
    }
}
