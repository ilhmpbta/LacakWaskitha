<?php

namespace App\Http\Controllers\Soc;

use App\Http\Controllers\Controller;
use App\Models\Log;
use App\Support\SocPresenter;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class LogController extends Controller
{
    public function __invoke(): Response
    {
        $logs = Log::query()
            ->orderByDesc('timestamp')
            ->limit(200)
            ->get()
            ->reverse()
            ->values();

        return Inertia::render('logs/Index', [
            'logs' => $logs->map(SocPresenter::log(...))->all(),
        ]);
    }

    /**
     * The newest persisted logs as JSON, for the polling fallback.
     *
     * The live stream subscribes over a WebSocket. When that socket is down
     * the page polls this instead, using the same presenter as the page payload.
     */
    public function feed(): JsonResponse
    {
        $logs = Log::query()
            ->orderByDesc('timestamp')
            ->limit(200)
            ->get()
            ->reverse()
            ->values();

        return response()->json([
            'logs' => $logs->map(SocPresenter::log(...))->all(),
        ]);
    }
}
