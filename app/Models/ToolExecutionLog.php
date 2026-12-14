<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property array<string, mixed> $arguments_payload
 */
class ToolExecutionLog extends Model
{
    protected $fillable = [
        'agent_run_id', 'user_id', 'incident_id', 'tool_name',
        'arguments_payload', 'status', 'output_summary', 'duration_ms',
    ];

    protected function casts(): array
    {
        return [
            'arguments_payload' => 'array',
        ];
    }

    /**
     * @return BelongsTo<AgentRun, $this>
     */
    public function agentRun(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class);
    }
}
