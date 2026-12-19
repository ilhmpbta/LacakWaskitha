<?php

namespace App\Services\Agent\Tools;

use App\Models\Rule;
use Illuminate\Database\Eloquent\Collection;
use Prism\Prism\Tool;

class ListRulesTool extends Tool
{
    public function __construct()
    {
        $this->as('list_rules')
            ->for('List detection rules and whether each is active. Read-only.')
            ->withBooleanParameter('active_only', 'When true, return only active rules. Defaults to false.', false)
            ->using(function (mixed $active_only = null): string {
                $activeOnly = filter_var($active_only ?? false, FILTER_VALIDATE_BOOLEAN);

                $query = Rule::query();

                if ($activeOnly) {
                    $query->where('is_active', true);
                }

                /** @var Collection<int, Rule> $rules */
                $rules = $query
                    ->orderBy('rule_id')
                    ->limit(100)
                    ->get();

                return (string) json_encode([
                    'success' => true,
                    'count' => $rules->count(),
                    'rules' => $rules->map(fn (Rule $rule): array => [
                        'id' => $rule->id,
                        'rule_id' => $rule->rule_id,
                        'name' => $rule->name,
                        'severity' => $rule->severity,
                        'event_type' => $rule->event_type,
                        'log_type' => $rule->log_type,
                        'threshold' => (int) $rule->threshold,
                        'window_seconds' => (int) $rule->window_seconds,
                        'is_active' => (bool) $rule->is_active,
                    ])->all(),
                ]);
            });
    }
}
