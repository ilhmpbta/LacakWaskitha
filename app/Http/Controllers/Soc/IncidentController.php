<?php

namespace App\Http\Controllers\Soc;

use App\Http\Controllers\Controller;
use App\Models\AgentRun;
use App\Models\Incident;
use App\Support\SocPresenter;
use Illuminate\Database\Eloquent\Collection;
use Inertia\Inertia;
use Inertia\Response;

class IncidentController extends Controller
{
    public function index(): Response
    {
        /** @var Collection<int, Incident> $incidents */
        $incidents = Incident::query()
            ->orderByDesc('first_seen')
            ->limit(100)
            ->get();

        return Inertia::render('incidents/Index', [
            'incidents' => $incidents->map(SocPresenter::incident(...))->all(),
        ]);
    }

    public function show(string $incident): Response
    {
        $model = Incident::query()->where('incident_id', $incident)->firstOrFail();
        $run = AgentRun::query()
            ->where('incident_id', $model->incident_id)
            ->latest('id')
            ->first();

        return Inertia::render('incidents/Show', [
            'incident' => SocPresenter::incident($model),
            'incidentId' => $model->incident_id,
            'steps' => SocPresenter::agentSteps($run),
            ...SocPresenter::agentRunOutcome($run),
        ]);
    }
}
