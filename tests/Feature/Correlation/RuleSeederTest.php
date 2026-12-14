<?php

namespace Tests\Feature\Correlation;

use Database\Seeders\RuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RuleSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_active_seeded_rules_use_event_types_a_parser_can_emit(): void
    {
        $this->seed(RuleSeeder::class);

        $producerEventTypes = [
            'SSH_LOGIN_FAILED',
            'SSH_LOGIN_SUCCESS',
            'SUDO_COMMAND',
            'AUTH_EVENT',
            'HTTP_REQUEST',
            'HTTP_ERROR',
            'EXPLOIT_PATH',
            'APP_ERROR',
            'APP_CRITICAL',
            'APP_WARNING',
            'APP_EVENT',
            'HTTP_404',
            'HTTP_401',
            'HTTP_403',
            'SQLI_ATTEMPT',
            'PATH_PROBE',
            'DORK_HIT',
            'SCANNER_UA',
            'FW_DROP',
            'FW_ACCEPT',
            'SERVICE_RELOAD',
            'KERNEL',
            'unparsed',
        ];

        $activeRules = DB::table('rules')->where('is_active', true)->get();

        $this->assertNotEmpty($activeRules);

        foreach ($activeRules as $rule) {
            $this->assertContains(
                $rule->event_type,
                $producerEventTypes,
                "Rule {$rule->rule_id} uses a dead event_type.",
            );
        }
    }

    public function test_the_seeder_is_idempotent_by_rule_id(): void
    {
        $this->seed(RuleSeeder::class);
        $countAfterFirstSeed = DB::table('rules')->count();

        $this->seed(RuleSeeder::class);

        $this->assertSame($countAfterFirstSeed, DB::table('rules')->count());
        $this->assertSame(
            $countAfterFirstSeed,
            DB::table('rules')->distinct()->count('rule_id'),
        );
    }

    public function test_reachable_demo_thresholds_are_recorded_for_data_rules(): void
    {
        $this->seed(RuleSeeder::class);

        $this->assertDatabaseHas('rules', [
            'rule_id' => 'RULE-SUDO-01',
            'threshold' => 3,
            'window_seconds' => 600,
        ]);
        $this->assertDatabaseHas('rules', [
            'rule_id' => 'RULE-HTTP-01',
            'threshold' => 20,
            'window_seconds' => 60,
        ]);
        $this->assertDatabaseHas('rules', [
            'rule_id' => 'RULE-FW-01',
            'threshold' => 30,
            'window_seconds' => 60,
        ]);
    }
}
