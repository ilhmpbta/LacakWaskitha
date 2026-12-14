<?php

namespace Tests\Feature\Correlation;

use App\Jobs\AnalyzeIncidentJob;
use App\Models\Incident;
use App\Services\Correlation\IncidentIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Tests\TestCase;

class IncidentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-17T12:00:00+00:00'));
    }

    public function test_incident_ids_increment_sequentially_per_day(): void
    {
        $this->createIncident('inc-20261017-001');

        $this->assertSame('inc-20261017-002', IncidentIdGenerator::next());
    }

    public function test_the_incident_model_generates_an_id_when_none_is_provided(): void
    {
        $incident = $this->createIncident();

        $this->assertSame('inc-20261017-001', $incident->incident_id);
    }

    public function test_the_incident_model_increments_ids_for_later_incidents(): void
    {
        $this->createIncident();
        $second = $this->createIncident();

        $this->assertSame('inc-20261017-002', $second->incident_id);
    }

    public function test_analyzing_an_incident_completes_the_analysis(): void
    {
        $incident = $this->createIncident();

        Prism::fake([
            TextResponseFake::make()->withText(
                'Investigation complete.'
                ."\n\n"
                .AnalyzeIncidentJob::VERDICT_MARKER
                .'{"verdict":"MALICIOUS","findings":["repeated failures"],"actions":[],"recommendation":"Escalate."}'
            ),
        ]);

        (new AnalyzeIncidentJob($incident->incident_id))->handle();

        $this->assertSame('NEW', $incident->fresh()?->status);
    }

    public function test_prose_that_reads_like_a_false_positive_does_not_close_the_incident(): void
    {
        $incident = $this->createIncident();

        // No structured verdict. The status used to come from regexing this
        // sentence, which let phrasing decide an incident's outcome.
        Prism::fake([
            TextResponseFake::make()->withText('This is a false positive.'),
        ]);

        (new AnalyzeIncidentJob($incident->incident_id))->handle();

        $this->assertSame('NEW', $incident->fresh()?->status);
    }

    public function test_a_structured_benign_verdict_closes_the_incident(): void
    {
        $incident = $this->createIncident();

        Prism::fake([
            TextResponseFake::make()->withText(
                'Benign.'
                ."\n\n"
                .AnalyzeIncidentJob::VERDICT_MARKER
                .'{"verdict":"BENIGN","findings":["no failed attempts"],"actions":[],"recommendation":"Close."}'
            ),
        ]);

        (new AnalyzeIncidentJob($incident->incident_id))->handle();

        $this->assertSame('FALSE_POSITIVE', $incident->fresh()?->status);
    }

    private function createIncident(?string $incidentId = null): Incident
    {
        $attributes = [
            'title' => 'SSH brute-force attack on auth-srv-01',
            'severity' => 'CRITICAL',
            'status' => 'NEW',
            'target_server' => 'auth-srv-01',
            'attacker_ip' => '1.2.3.4',
            'triggered_rule_id' => 'RULE-SSH-01',
            'log_count_in_window' => 5,
            'first_seen' => '2026-10-17T11:59:00+00:00',
            'last_seen' => '2026-10-17T12:00:00+00:00',
            'logs_summary' => [],
        ];

        if ($incidentId !== null) {
            $attributes['incident_id'] = $incidentId;
        }

        return Incident::create($attributes);
    }
}
