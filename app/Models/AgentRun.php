<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property array<int, array<string, mixed>>|null $execution_steps
 * @property string|null $error_message
 * @property array<string, mixed>|null $conclusion_json
 */
class AgentRun extends Model
{
    protected $fillable = [
        'incident_id', 'status', 'execution_steps',
        'final_response', 'provider', 'model', 'total_tokens', 'error_message',
        'conclusion_json',
    ];

    protected function casts(): array
    {
        return [
            'execution_steps' => 'array',
            'conclusion_json' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Incident, $this>
     */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class, 'incident_id', 'incident_id');
    }
}
