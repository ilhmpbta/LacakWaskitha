<?php

use App\DataObjects\NormalizedLogDTO;
use App\Http\Controllers\IngestLogController;
use App\Http\Middleware\EnsureIngestTokenIsValid;
use App\Jobs\ProcessIngestedLogJob;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

Route::prefix('ingest')->name('ingest.')->middleware([EnsureIngestTokenIsValid::class])->group(function () {
    Route::post('/logs', function (Request $request) {
        $data = Validator::validate($request->all(), [
            'id' => ['sometimes', 'string', 'uuid'],
            'timestamp' => ['required', 'date'],
            'source_server' => ['required', 'string'],
            'log_type' => ['required', 'string', 'in:auth_log,network_log,system_log,application_log,firewall_log,unknown'],
            'severity' => ['required', 'string', 'in:LOW,MEDIUM,HIGH,CRITICAL'],
            'source_ip' => ['required', 'string'],
            'destination_port' => ['required', 'integer', 'min:0', 'max:65535'],
            'event_type' => ['required', 'string'],
            'raw_message' => ['required', 'string'],
            'metadata' => ['nullable', 'array'],
        ]);

        $log = new NormalizedLogDTO(
            id: array_key_exists('id', $data) && $data['id'] !== null ? (string) $data['id'] : (string) Str::uuid(),
            timestamp: Carbon::parse((string) $data['timestamp'])->utc()->toIso8601String(),
            source_server: $data['source_server'],
            log_type: $data['log_type'],
            severity: $data['severity'],
            source_ip: $data['source_ip'],
            destination_port: (int) $data['destination_port'],
            event_type: $data['event_type'],
            raw_message: $data['raw_message'],
            metadata: $data['metadata'] ?? [],
        );

        ProcessIngestedLogJob::dispatch($log)->onQueue('ingestion');

        return response()->json(['message' => 'Log ingestion accepted.'], 202);
    });
});

Route::prefix('telemetry')->name('telemetry.')->middleware([EnsureIngestTokenIsValid::class])->group(function () {
    Route::post('/logs', [IngestLogController::class, 'store'])->name('logs');
});
