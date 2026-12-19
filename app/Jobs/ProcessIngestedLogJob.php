<?php

namespace App\Jobs;

use App\DataObjects\NormalizedLogDTO;
use App\Events\LogIngested;
use App\Models\Log;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessIngestedLogJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public NormalizedLogDTO $log,
    ) {}

    public function handle(): void
    {
        // A retry after the log row was written must still be able to broadcast
        // and correlate. Inserting again would hit the primary key and fail the
        // job, silently dropping the live update it was retrying to send.
        Log::updateOrCreate(
            ['id' => $this->log->id],
            [
                'timestamp' => $this->log->timestamp,
                'source_server' => $this->log->source_server,
                'log_type' => $this->log->log_type,
                'severity' => $this->log->severity,
                'source_ip' => $this->log->source_ip,
                'destination_port' => $this->log->destination_port,
                'event_type' => $this->log->event_type,
                'raw_message' => $this->log->raw_message,
                'metadata' => $this->log->metadata,
            ],
        );

        LogIngested::dispatch($this->log);

        CorrelationJob::dispatch($this->log)->onQueue('correlation');
    }
}
