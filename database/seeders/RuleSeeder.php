<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RuleSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $rules = [
            [
                'rule_id' => 'RULE-SSH-01',
                'name' => 'Potential SSH Brute Force Attack',
                'severity' => 'HIGH',
                'event_type' => 'SSH_LOGIN_FAILED',
                'log_type' => 'auth_log',
                'threshold' => 5,
                'window_seconds' => 60,
                'is_active' => true,
            ],
            [
                'rule_id' => 'RULE-SQLI-04',
                'name' => 'Potential SQL Injection Attempt',
                'severity' => 'HIGH',
                'event_type' => 'SQLI_ATTEMPT',
                'log_type' => 'application_log',
                // The stock sqli scenario sends two payload logs; one or two
                // payloads within one minute should be enough to flag a test.
                'threshold' => 2,
                'window_seconds' => 60,
                'is_active' => true,
            ],
            // 25 failures/300 seconds and 3 failures/600 seconds provide both
            // a tight and a slow SSH brute-force signal for the same source.
            [
                'rule_id' => 'RULE-SSH-02',
                'name' => 'Sustained SSH Brute Force Attack',
                'severity' => 'MEDIUM',
                'event_type' => 'SSH_LOGIN_FAILED',
                'log_type' => 'auth_log',
                'threshold' => 25,
                'window_seconds' => 300,
                'is_active' => true,
            ],
            // Three sudo commands in ten minutes are unusual enough to warrant review.
            [
                'rule_id' => 'RULE-SUDO-01',
                'name' => 'Privilege Escalation Chatter',
                'severity' => 'HIGH',
                'event_type' => 'SUDO_COMMAND',
                'log_type' => 'auth_log',
                'threshold' => 3,
                'window_seconds' => 600,
                'is_active' => true,
            ],
            // Twenty HTTP errors in one minute indicate an error storm or endpoint probing.
            [
                'rule_id' => 'RULE-EXPLOIT-01',
                'name' => 'Active Exploitation Attempt',
                'severity' => 'CRITICAL',
                'event_type' => 'EXPLOIT_PATH',
                'log_type' => 'application_log',
                // 5 in 60 seconds: the source this was calibrated against fires
                // 25-29 payloads a minute, so it trips on a genuine burst while
                // a single probe stays invisible.
                'threshold' => 5,
                'window_seconds' => 60,
                'is_active' => true,
            ],
            [
                'rule_id' => 'RULE-APP-01',
                'name' => 'Application Logged an Error',
                'severity' => 'HIGH',
                'event_type' => 'APP_ERROR',
                'log_type' => 'application_log',
                // One error is an incident: a SOC that watches only auth and web
                // logs is blind to its own application failing, which is usually
                // the visible half of an attack. This fires on a real host whose
                // own log is full of SQLite lock errors.
                'threshold' => 1,
                'window_seconds' => 60,
                'is_active' => true,
            ],
            [
                'rule_id' => 'RULE-HTTP-01',
                'name' => 'HTTP Error Storm',
                'severity' => 'MEDIUM',
                'event_type' => 'HTTP_ERROR',
                'log_type' => 'application_log',
                'threshold' => 20,
                'window_seconds' => 60,
                'is_active' => true,
            ],
            // Thirty dropped packets in one minute is a fast port sweep.
            [
                'rule_id' => 'RULE-FW-01',
                'name' => 'Potential Port Scan',
                'severity' => 'MEDIUM',
                'event_type' => 'FW_DROP',
                'log_type' => 'firewall_log',
                'threshold' => 30,
                'window_seconds' => 60,
                'is_active' => true,
            ],
            // 200 drops in five minutes identifies a sustained patient scan.
            [
                'rule_id' => 'RULE-FW-02',
                'name' => 'Sustained Firewall Drop Scan',
                'severity' => 'HIGH',
                'event_type' => 'FW_DROP',
                'log_type' => 'firewall_log',
                'threshold' => 200,
                'window_seconds' => 300,
                'is_active' => true,
            ],
            [
                'rule_id' => 'RULE-DORK-01',
                'name' => 'Sensitive Path Probe',
                'severity' => 'MEDIUM',
                'event_type' => 'PATH_PROBE',
                'log_type' => 'application_log',
                'threshold' => 10,
                'window_seconds' => 120,
                'is_active' => true,
            ],
            [
                'rule_id' => 'RULE-DORK-02',
                'name' => 'Sensitive File Exposed',
                'severity' => 'CRITICAL',
                'event_type' => 'DORK_HIT',
                'log_type' => 'application_log',
                'threshold' => 1,
                'window_seconds' => 1,
                'is_active' => true,
            ],
            [
                'rule_id' => 'RULE-HTTP-02',
                'name' => 'HTTP 404 Scan or Enumeration',
                'severity' => 'MEDIUM',
                'event_type' => 'HTTP_404',
                'log_type' => 'application_log',
                'threshold' => 25,
                'window_seconds' => 120,
                'is_active' => true,
            ],
            [
                'rule_id' => 'RULE-SCANNER-01',
                'name' => 'Security Scanner User Agent Detected',
                'severity' => 'HIGH',
                'event_type' => 'SCANNER_UA',
                'log_type' => 'application_log',
                'threshold' => 1,
                'window_seconds' => 300,
                'is_active' => true,
            ],
            [
                'rule_id' => 'RULE-AUTHSTUFF-01',
                'name' => 'Credential Stuffing or Authentication Probing',
                'severity' => 'HIGH',
                'event_type' => 'HTTP_401',
                'log_type' => 'application_log',
                'threshold' => 15,
                'window_seconds' => 300,
                'is_active' => true,
            ],
            [
                'rule_id' => 'RULE-HTTP-02',
                'name' => 'Endpoint Enumeration via Repeated Not Found',
                'severity' => 'MEDIUM',
                'event_type' => 'HTTP_404',
                'log_type' => 'application_log',
                // 404s are the shape of a content-discovery scan, and the volume
                // is what separates one from a broken link.
                'threshold' => 25,
                'window_seconds' => 120,
                'is_active' => true,
            ],
        ];

        foreach ($rules as $rule) {
            $existing = DB::table('rules')->where('rule_id', $rule['rule_id'])->first();

            if ($existing !== null) {
                DB::table('rules')
                    ->where('rule_id', $rule['rule_id'])
                    ->update([...$rule, 'updated_at' => now()]);

                continue;
            }

            DB::table('rules')->insert([
                ...$rule,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
