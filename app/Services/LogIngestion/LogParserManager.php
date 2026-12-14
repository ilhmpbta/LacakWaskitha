<?php

namespace App\Services\LogIngestion;

use App\DataObjects\NormalizedLogDTO;
use App\Services\LogIngestion\Parsers\AuthLogParser;
use App\Services\LogIngestion\Parsers\LaravelLogParser;
use App\Services\LogIngestion\Parsers\NginxLogParser;
use App\Services\LogIngestion\Parsers\SyslogParser;
use Illuminate\Support\Str;

class LogParserManager
{
    /** @var array<string, LogParserInterface> */
    protected array $parsers = [];

    public function __construct()
    {
        $syslogParser = new SyslogParser;

        $this->register('auth_log', new AuthLogParser);
        $this->register('nginx', new NginxLogParser);
        $this->register('system_log', $syslogParser);
        $this->register('syslog', $syslogParser);
        $this->register('kern', $syslogParser);
        $this->register('laravel_log', new LaravelLogParser);
    }

    public function register(string $sourceType, LogParserInterface $parser): void
    {
        $this->parsers[$sourceType] = $parser;
    }

    public function has(string $sourceType): bool
    {
        return array_key_exists($sourceType, $this->parsers);
    }

    public function parse(string $sourceType, string $rawLine): NormalizedLogDTO
    {
        $parser = $this->parsers[$sourceType] ?? null;

        if (! $parser) {
            return $this->parseUnknown($rawLine);
        }

        return $parser->parse($rawLine);
    }

    protected function parseUnknown(string $rawLine): NormalizedLogDTO
    {
        return new NormalizedLogDTO(
            id: (string) Str::uuid(),
            timestamp: now()->toIso8601String(),
            source_server: '',
            log_type: 'unknown',
            severity: 'LOW',
            source_ip: '',
            destination_port: 0,
            event_type: 'unparsed',
            raw_message: $rawLine,
            metadata: [],
        );
    }
}
