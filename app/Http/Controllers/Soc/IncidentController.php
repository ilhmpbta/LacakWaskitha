<?php

namespace App\Http\Controllers\Soc;

use App\Http\Controllers\Controller;
use App\Models\AgentRun;
use App\Models\Incident;
use App\Support\SocPresenter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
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

    /**
     * The agent run's current state as JSON, for the polling fallback.
     *
     * The incident page subscribes over a WebSocket. When that socket is down
     * the page would otherwise stop updating with no explanation, so it polls
     * this instead — the same presenter the page uses, so both paths return
     * identical data rather than two things that can drift.
     */
    public function feed(): JsonResponse
    {
        /** @var Collection<int, Incident> $incidents */
        $incidents = Incident::query()
            ->orderByDesc('first_seen')
            ->limit(100)
            ->get();

        return response()->json([
            'incidents' => $incidents->map(SocPresenter::incident(...))->all(),
        ]);
    }

    public function agentRun(string $incident): JsonResponse
    {
        $model = Incident::query()->where('incident_id', $incident)->firstOrFail();
        $run = AgentRun::query()
            ->where('incident_id', $model->incident_id)
            ->latest('id')
            ->first();

        return response()->json([
            'incidentId' => $model->incident_id,
            'status' => $model->status,
            'steps' => SocPresenter::agentSteps($run),
            ...SocPresenter::agentRunOutcome($run),
        ]);
    }
}
