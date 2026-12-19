<?php

namespace App\Http\Controllers;

use App\DataObjects\NormalizedLogDTO;
use App\Jobs\ProcessIngestedLogJob;
use App\Services\LogIngestion\LogParserManager;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class IngestLogController extends Controller
{
    public function store(Request $request, LogParserManager $parserManager): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'host' => ['required', 'string', 'max:255'],
            'source' => ['required', 'string', 'max:255'],
            'payload' => ['required', 'string'],
            'timestamp' => ['sometimes', 'date'],
        ])->validate();

        $sourceType = $this->parserTypeFor((string) $validated['source']);

        if ($sourceType === null) {
            return response()->json(['message' => 'Unsupported log source.'], 422);
        }

        $parsed = $parserManager->parse($sourceType, $validated['payload']);
        $timestamp = isset($validated['timestamp'])
            ? Carbon::parse((string) $validated['timestamp'])->utc()->toIso8601String()
            : $parsed->timestamp;

        $log = new NormalizedLogDTO(
            id: $parsed->id,
            timestamp: $timestamp,
            source_server: $validated['host'],
            log_type: $parsed->log_type,
            severity: $parsed->severity,
            source_ip: $parsed->source_ip,
            destination_port: $parsed->destination_port,
            event_type: $parsed->event_type,
            raw_message: $parsed->raw_message,
            metadata: $parsed->metadata,
        );

        ProcessIngestedLogJob::dispatch($log)->onQueue('ingestion');

        return response()->json(['message' => 'Log ingestion accepted.'], 202);
    }

    private function parserTypeFor(string $source): ?string
    {
        return match (strtolower(trim($source))) {
            'auth.log', 'auth', 'auth_log' => 'auth_log',
            'nginx.access.log', 'nginx', 'nginx_access' => 'nginx',
            'kern.log', 'syslog', 'kern', 'system', 'system_log' => 'system_log',
            'laravel.log', 'laravel', 'app' => 'laravel_log',
            default => null,
        };
    }
}
