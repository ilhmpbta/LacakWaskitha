<?php

namespace Tests\Feature\Incidents;

use App\Models\BannedIp;
use App\Models\Incident;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BannedIpTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_belongs_to_an_incident_and_casts_timestamps(): void
    {
        $incident = $this->createIncident();

        $ban = BannedIp::create([
            'ip_address' => '203.0.113.10',
            'reason' => 'ssh-bruteforce',
            'banned_at' => now()->subHour(),
            'expires_at' => now()->addHour(),
            'incident_id' => $incident->incident_id,
        ]);

        $this->assertTrue($ban->isActive());
        $this->assertInstanceOf(CarbonInterface::class, $ban->banned_at);
        $this->assertInstanceOf(CarbonInterface::class, $ban->expires_at);
        $this->assertTrue($incident->is($ban->incident));
    }

    public function test_an_expired_ban_is_not_active(): void
    {
        $ban = BannedIp::create([
            'ip_address' => '203.0.113.11',
            'reason' => 'ssh-bruteforce',
            'banned_at' => now()->subDays(8),
            'expires_at' => now()->subDay(),
        ]);

        $this->assertFalse($ban->isActive());
    }

    private function createIncident(): Incident
    {
        return Incident::create([
            'incident_id' => str_repeat('b', 32),
            'title' => 'SSH brute-force attack on auth-srv-01',
            'severity' => 'CRITICAL',
            'status' => 'NEW',
            'target_server' => 'auth-srv-01',
            'attacker_ip' => '203.0.113.10',
            'triggered_rule_id' => 'RULE-SSH-01',
            'log_count_in_window' => 5,
            'first_seen' => '2026-12-08T09:59:00+00:00',
            'last_seen' => '2026-12-08T10:00:00+00:00',
            'logs_summary' => [],
        ]);
    }
}
