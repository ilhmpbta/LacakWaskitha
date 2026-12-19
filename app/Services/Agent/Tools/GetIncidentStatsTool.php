<?php

namespace App\Services\Agent\Tools;

use App\Services\Agent\TimeWindow;
use Illuminate\Support\Facades\DB;
use Prism\Prism\Tool;

class GetIncidentStatsTool extends Tool
{
    public function __construct()
    {
        $this->as('get_incident_stats')
            ->for('Summarize incident counts by status, severity, attacker IP, target server, and rule for a time window. Read-only.')
            ->withStringParameter('since', 'Time window ending now, e.g. "30m", "6h", or "7d". Defaults to 24h; maximum 30d.', false)
            ->using(function (string $since = '24h'): string {
                $range = TimeWindow::range(trim($since));

                if ($range === null) {
                    return (string) json_encode([
                        'success' => false,
                        'error' => 'Invalid time window. Use a value like 30m, 6h, or 7d (maximum 30d).',
                    ]);
                }

                $from = $range['from']->toIso8601String();
                $to = $range['to']->toIso8601String();

                $total = DB::table('incidents')
                    ->where('first_seen', '>=', $from)
                    ->where('first_seen', '<=', $to)
                    ->count();

                return (string) json_encode([
                    'success' => true,
                    'window' => $since,
                    'from' => $from,
                    'to' => $to,
                    'total_incidents' => $total,
                    'by_status' => $this->countsBy('status', $from, $to, 50),
                    'by_severity' => $this->countsBy('severity', $from, $to, 10),
                    'top_attacker_ips' => $this->countsBy('attacker_ip', $from, $to, 5),
                    'top_target_servers' => $this->countsBy('target_server', $from, $to, 5),
                    'top_rules' => $this->countsBy('triggered_rule_id', $from, $to, 5),
                ]);
            });
    }

    /**
     * @return array<string, int>
     */
    private function countsBy(string $column, string $from, string $to, int $limit): array
    {
        $rows = DB::table('incidents')
            ->where('first_seen', '>=', $from)
            ->where('first_seen', '<=', $to)
            ->select([$column, DB::raw('count(*) as total')])
            ->groupBy($column)
            ->orderByDesc('total')
            ->orderBy($column)
            ->limit($limit)
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $data = (array) $row;
            $counts[(string) $data[$column]] = (int) $data['total'];
        }

        return $counts;
    }
}
