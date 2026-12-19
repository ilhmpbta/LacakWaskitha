<?php

namespace Tests\Unit\Assistant;

use App\Models\AgentRun;
use App\Models\BannedIp;
use App\Models\Incident;
use App\Models\Log;
use App\Models\Rule;
use App\Services\Agent\TimeWindow;
use App\Services\Agent\Tools\GetIncidentStatsTool;
use App\Services\Agent\Tools\GetIncidentTool;
use App\Services\Agent\Tools\ListActiveBansTool;
use App\Services\Agent\Tools\ListRulesTool;
use App\Services\Agent\Tools\SearchIncidentsTool;
use App\Services\Agent\Tools\SearchLogsTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssistantToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_time_window_parses_units_and_rejects_invalid_values(): void
    {
        $this->assertSame(30, TimeWindow::parseSeconds('30s'));
        $this->assertSame(300, TimeWindow::parseSeconds('5m'));
        $this->assertSame(7200, TimeWindow::parseSeconds('2h'));
        $this->assertSame(172800, TimeWindow::parseSeconds('2d'));
        $this->assertNull(TimeWindow::parseSeconds('0s'));
        $this->assertNull(TimeWindow::parseSeconds('soon'));
        $this->assertNull(TimeWindow::range('31d'));
        $this->assertSame(2_592_000, TimeWindow::parseSeconds('30d'));
    }

    public function test_search_incidents_applies_time_and_optional_filters(): void
    {
        $this->createIncident('inc-recent-1', 'SSH brute-force on auth-srv-01', [
            'severity' => 'CRITICAL',
            'status' => 'NEW',
            'attacker_ip' => '1.2.3.4',
            'target_server' => 'auth-srv-01',
            'triggered_rule_id' => 'RULE-SSH-01',
            'first_seen' => now()->subMinutes(10)->toIso8601String(),
        ]);
        $this->createIncident('inc-recent-2', 'Port scan on web-srv-01', [
            'severity' => 'LOW',
            'status' => 'RESOLVED',
            'attacker_ip' => '5.6.7.8',
            'target_server' => 'web-srv-01',
            'triggered_rule_id' => 'RULE-SCAN-01',
            'first_seen' => now()->subMinutes(20)->toIso8601String(),
        ]);
        $this->createIncident('inc-old-1', 'Old brute-force', [
            'first_seen' => now()->subDays(3)->toIso8601String(),
        ]);

        $decoded = $this->decode((new SearchIncidentsTool)->handle(since: '1h'));
        $this->assertTrue($decoded['success']);
        $this->assertSame(2, $decoded['count']);
        $this->assertSame('inc-recent-1', $decoded['incidents'][0]['incident_id']);

        $filtered = $this->decode((new SearchIncidentsTool)->handle(
            since: '1h',
            severity: 'CRITICAL',
            attacker_ip: '1.2.3.4',
            target_server: 'auth-srv-01',
            rule_id: 'RULE-SSH-01',
            search: 'brute',
        ));
        $this->assertSame(1, $filtered['count']);
        $this->assertSame('inc-recent-1', $filtered['incidents'][0]['incident_id']);
        $this->assertSame(5, $filtered['incidents'][0]['log_count_in_window']);

        $limited = $this->decode((new SearchIncidentsTool)->handle(since: '7d', limit: 1));
        $this->assertSame(1, $limited['count']);
        $this->assertSame(3, $this->decode((new SearchIncidentsTool)->handle(since: '7d'))['count']);
    }

    public function test_search_incidents_validates_inputs(): void
    {
        $tool = new SearchIncidentsTool;

        $this->assertFalse($this->decode($tool->handle(since: 'nope'))['success']);
        $this->assertFalse($this->decode($tool->handle(since: '40d'))['success']);
        $this->assertFalse($this->decode($tool->handle(since: '1h', severity: 'EXTREME'))['success']);
        $this->assertFalse($this->decode($tool->handle(since: '1h', status: 'BOGUS'))['success']);
        $this->assertFalse($this->decode($tool->handle(since: '1h', attacker_ip: 'not-an-ip'))['success']);
    }

    public function test_get_incident_returns_incident_and_latest_agent_run(): void
    {
        $incident = $this->createIncident('inc-detail-1', 'SSH brute-force', [
            'logs_summary' => [['event_type' => 'SSH_LOGIN_FAILED', 'count' => 5]],
        ]);

        AgentRun::create([
            'incident_id' => $incident->incident_id,
            'status' => 'COMPLETED',
            'execution_steps' => [],
            'final_response' => 'Earlier run',
            'conclusion_json' => ['verdict' => 'false_positive'],
        ]);
        AgentRun::create([
            'incident_id' => $incident->incident_id,
            'status' => 'FAILED',
            'execution_steps' => [],
            'error_message' => 'Gateway timeout',
        ]);

        $decoded = $this->decode((new GetIncidentTool)->handle(incident_id: $incident->incident_id));

        $this->assertTrue($decoded['success']);
        $this->assertSame('inc-detail-1', $decoded['incident']['incident_id']);
        $this->assertSame([['event_type' => 'SSH_LOGIN_FAILED', 'count' => 5]], $decoded['incident']['logs_summary']);
        $this->assertSame('FAILED', $decoded['latest_agent_run']['status']);
        $this->assertSame('Gateway timeout', $decoded['latest_agent_run']['error_message']);
        $this->assertNull($decoded['latest_agent_run']['conclusion']);
    }

    public function test_get_incident_reports_missing_incidents(): void
    {
        $tool = new GetIncidentTool;

        $this->assertFalse($this->decode($tool->handle(incident_id: 'inc-missing'))['success']);
        $this->assertFalse($this->decode($tool->handle(incident_id: '   '))['success']);
    }

    public function test_get_incident_stats_groups_within_the_window(): void
    {
        $this->createIncident('inc-stat-1', 'A', [
            'severity' => 'CRITICAL',
            'status' => 'NEW',
            'attacker_ip' => '1.2.3.4',
            'target_server' => 'auth-srv-01',
            'triggered_rule_id' => 'RULE-SSH-01',
            'first_seen' => now()->subMinutes(5)->toIso8601String(),
        ]);
        $this->createIncident('inc-stat-2', 'B', [
            'severity' => 'HIGH',
            'status' => 'NEW',
            'attacker_ip' => '1.2.3.4',
            'target_server' => 'web-srv-01',
            'triggered_rule_id' => 'RULE-SCAN-01',
            'first_seen' => now()->subMinutes(15)->toIso8601String(),
        ]);
        $this->createIncident('inc-stat-old', 'C', [
            'first_seen' => now()->subDays(5)->toIso8601String(),
        ]);

        $decoded = $this->decode((new GetIncidentStatsTool)->handle(since: '1h'));

        $this->assertTrue($decoded['success']);
        $this->assertSame(2, $decoded['total_incidents']);
        $this->assertSame(['NEW' => 2], $decoded['by_status']);
        $this->assertSame(['CRITICAL' => 1, 'HIGH' => 1], $decoded['by_severity']);
        $this->assertSame(['1.2.3.4' => 2], $decoded['top_attacker_ips']);
        $this->assertFalse($this->decode((new GetIncidentStatsTool)->handle(since: 'bad'))['success']);
    }

    public function test_search_logs_filters_and_limits_results(): void
    {
        $this->createLog('1.2.3.4', 'SSH_LOGIN_FAILED', 'auth_log', 'HIGH', now()->subMinutes(2)->toIso8601String());
        $this->createLog('1.2.3.4', 'SSH_LOGIN_SUCCESS', 'auth_log', 'LOW', now()->subMinutes(10)->toIso8601String());
        $this->createLog('5.6.7.8', 'SSH_LOGIN_FAILED', 'auth_log', 'HIGH', now()->subMinutes(5)->toIso8601String());
        $this->createLog('1.2.3.4', 'SSH_LOGIN_FAILED', 'auth_log', 'HIGH', now()->subHours(3)->toIso8601String());

        $decoded = $this->decode((new SearchLogsTool)->handle(
            since: '1h',
            source_ip: '1.2.3.4',
            event_type: 'SSH_LOGIN_FAILED',
            log_type: 'auth_log',
            severity: 'HIGH',
        ));

        $this->assertTrue($decoded['success']);
        $this->assertSame(1, $decoded['count']);
        $this->assertSame('1.2.3.4', $decoded['logs'][0]['source_ip']);
        $this->assertSame('auth-srv-01', $decoded['logs'][0]['source_server']);

        $this->assertSame(2, $this->decode((new SearchLogsTool)->handle(since: '1h', limit: 2))['count']);
        $this->assertFalse($this->decode((new SearchLogsTool)->handle(since: '1h', source_ip: 'bad'))['success']);
        $this->assertFalse($this->decode((new SearchLogsTool)->handle(since: '1h', log_type: 'bogus'))['success']);
        $this->assertFalse($this->decode((new SearchLogsTool)->handle(since: '1h', severity: 'bogus'))['success']);
    }

    public function test_list_rules_can_filter_active_rules(): void
    {
        Rule::create([
            'rule_id' => 'RULE-SSH-01',
            'name' => 'SSH brute force',
            'severity' => 'CRITICAL',
            'event_type' => 'SSH_LOGIN_FAILED',
            'log_type' => 'auth_log',
            'threshold' => 5,
            'window_seconds' => 60,
            'is_active' => true,
        ]);
        Rule::create([
            'rule_id' => 'RULE-SCAN-01',
            'name' => 'Port scan',
            'severity' => 'MEDIUM',
            'event_type' => 'PORT_SCAN',
            'log_type' => 'network_log',
            'threshold' => 20,
            'window_seconds' => 120,
            'is_active' => false,
        ]);

        $all = $this->decode((new ListRulesTool)->handle());
        $this->assertSame(2, $all['count']);
        $this->assertSame('RULE-SCAN-01', $all['rules'][0]['rule_id']);

        $active = $this->decode((new ListRulesTool)->handle(active_only: true));
        $this->assertSame(1, $active['count']);
        $this->assertSame('RULE-SSH-01', $active['rules'][0]['rule_id']);
        $this->assertTrue($active['rules'][0]['is_active']);
    }

    public function test_list_active_bans_excludes_expired_bans(): void
    {
        BannedIp::create([
            'ip_address' => '1.2.3.4',
            'reason' => 'ssh-bruteforce',
            'banned_at' => now()->subMinutes(5),
            'expires_at' => now()->addHour(),
        ]);
        BannedIp::create([
            'ip_address' => '5.6.7.8',
            'reason' => 'permanent',
            'banned_at' => now()->subDay(),
            'expires_at' => null,
        ]);
        BannedIp::create([
            'ip_address' => '9.9.9.9',
            'reason' => 'expired',
            'banned_at' => now()->subDays(2),
            'expires_at' => now()->subHour(),
        ]);

        $decoded = $this->decode((new ListActiveBansTool)->handle());

        $this->assertTrue($decoded['success']);
        $this->assertSame(2, $decoded['count']);
        $ips = array_column($decoded['bans'], 'ip_address');
        $this->assertContains('1.2.3.4', $ips);
        $this->assertContains('5.6.7.8', $ips);
        $this->assertNotContains('9.9.9.9', $ips);

        $this->assertSame(1, $this->decode((new ListActiveBansTool)->handle(limit: 1))['count']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createIncident(string $id, string $title, array $overrides = []): Incident
    {
        return Incident::create(array_merge([
            'incident_id' => $id,
            'title' => $title,
            'severity' => 'HIGH',
            'status' => 'NEW',
            'target_server' => 'auth-srv-01',
            'attacker_ip' => '1.2.3.4',
            'triggered_rule_id' => 'RULE-SSH-01',
            'log_count_in_window' => 5,
            'first_seen' => now()->subMinutes(10)->toIso8601String(),
            'last_seen' => now()->subMinutes(9)->toIso8601String(),
            'logs_summary' => [],
        ], $overrides));
    }

    private function createLog(
        string $sourceIp,
        string $eventType,
        string $logType,
        string $severity,
        string $timestamp,
    ): void {
        Log::create([
            'id' => (string) Str::uuid(),
            'timestamp' => $timestamp,
            'source_server' => 'auth-srv-01',
            'log_type' => $logType,
            'severity' => $severity,
            'source_ip' => $sourceIp,
            'destination_port' => 22,
            'event_type' => $eventType,
            'raw_message' => "{$eventType} from {$sourceIp}",
            'metadata' => ['attempted_user' => 'root'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true);

        $this->assertIsArray($decoded, 'Tool did not return a JSON object: '.$json);

        return $decoded;
    }
}
