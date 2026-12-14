<?php

namespace App\Services\LogIngestion\Parsers;

use App\DataObjects\NormalizedLogDTO;
use App\Services\LogIngestion\ExploitPathMatcher;
use App\Services\LogIngestion\LogParserInterface;
use App\Services\LogIngestion\SensitivePathMatcher;
use Illuminate\Support\Str;

class NginxLogParser implements LogParserInterface
{
    /** @var list<string> */
    private const SQLI_PATTERNS = [
        'union select',
        'union all select',
        'or 1=1',
        "or '1'='1",
        'or "1"="1"',
        'sleep(',
        'benchmark(',
        'information_schema',
        'into outfile',
        'load_file(',
        'xp_cmdshell',
        'drop table',
    ];

    public function sourceType(): string
    {
        return 'nginx';
    }

    public function parse(string $rawLine): NormalizedLogDTO
    {
        $line = $rawLine;
        $sourceServer = '';
        $sourceIp = '';
        $destinationPort = 80;
        $eventType = 'HTTP_REQUEST';
        $severity = 'LOW';
        $metadata = [];

        // Nginx error log:
        // 2026/01/10 08:12:34 [error] 1234#0: *1 client 10.0.0.5, server: _, request: "GET / HTTP/1.1", host: "example.com"
        if (preg_match('/\[(error|warn|crit|alert|emerg)\]\s+\d+#\d+:\s*\*\d+\s+client\s+([\d.]+)/i', $line, $matches)) {
            $sourceIp = $matches[2];
            $eventType = 'HTTP_ERROR';
            $severity = match (strtolower($matches[1])) {
                'emerg', 'alert', 'crit' => 'CRITICAL',
                'error' => 'HIGH',
                'warn' => 'MEDIUM',
                default => 'LOW',
            };
            if (preg_match('/server:\s+(\S+)/', $line, $server)) {
                $sourceServer = $server[1];
            }
        } elseif (preg_match('/^([\d.]+)\s/', $line, $matches)) {
            // Nginx access log:
            // 10.0.0.5 - - [10/Jan/2026:08:12:34 +0000] "GET /api/login HTTP/1.1" 401 128 "-" "curl/7.0"
            $sourceIp = $matches[1];

            if (preg_match('/"([A-Z]+)\s+(\S+)\s+HTTP\/[\d.]+"\s+(\d{3})/', $line, $request)) {
                $status = (int) $request[3];
                $path = $request[2];
                $decodedPath = rawurldecode($path);
                $lowerPath = strtolower($decodedPath);
                $userAgent = '';

                if (preg_match('/"([^"]*)"\s*$/', $line, $agent)) {
                    $userAgent = $agent[1];
                }

                $isSqlAttempt = str_contains($lowerPath, 'union select')
                    || str_contains($lowerPath, 'or 1=1')
                    || str_contains($lowerPath, 'sleep(')
                    || str_contains($lowerPath, 'benchmark(')
                    || $this->containsSqlInjectionPattern($lowerPath);

                $isScanner = preg_match(
                    '/(?:nikto|sqlmap|dirbuster|masscan|zgrab|nmap|nuclei)/i',
                    $userAgent,
                ) === 1;

                $isExploitAttempt = (new ExploitPathMatcher)->matches($decodedPath);

                $eventType = match (true) {
                    // An exploitation attempt outranks everything else it might
                    // also look like: a scanner firing an Exchange RCE payload is
                    // not a 404, whatever the response code happens to be.
                    $isExploitAttempt => 'EXPLOIT_PATH',
                    $isSqlAttempt => 'SQLI_ATTEMPT',
                    $isScanner => 'SCANNER_UA',
                    $status === 401 => 'HTTP_401',
                    $status === 403 => 'HTTP_403',
                    (new SensitivePathMatcher)->matches($decodedPath) && $status >= 400 => 'PATH_PROBE',
                    (new SensitivePathMatcher)->matches($decodedPath) && $status >= 200 && $status < 400 => 'DORK_HIT',
                    $status === 404 => 'HTTP_404',
                    $status >= 400 => 'HTTP_ERROR',
                    default => 'HTTP_REQUEST',
                };
                $severity = match (true) {
                    $eventType === 'EXPLOIT_PATH' => 'CRITICAL',
                    $eventType === 'DORK_HIT' => 'CRITICAL',
                    ($eventType === 'SQLI_ATTEMPT'
                        || $eventType === 'SCANNER_UA'
                        || $status === 401
                        || $status === 403) => 'HIGH',
                    $status >= 500 => 'HIGH',
                    $status >= 400 => 'MEDIUM',
                    default => 'LOW',
                };
                $metadata = [
                    'method' => $request[1],
                    'path' => $path,
                    'status' => $status,
                    'user_agent' => $userAgent,
                ];
            }

            // default to the standard HTTP port.
            $destinationPort = 80;
        }

        return new NormalizedLogDTO(
            id: (string) Str::uuid(),
            timestamp: now()->toIso8601String(),
            source_server: $sourceServer,
            log_type: 'application_log',
            severity: $severity,
            source_ip: $sourceIp,
            destination_port: $destinationPort,
            event_type: $eventType,
            raw_message: $rawLine,
            metadata: $metadata,
        );
    }

    /**
     * SQL-injection signatures.
     *
     * A bare apostrophe used to be treated as an attempt — which made any URL
     * containing one (/search?q=don't, any JSON-ish path) a HIGH-severity SQLi
     * incident, and with the rule at threshold 2 it took two of them. Every
     * pattern below is multi-character SQL syntax that does not occur in an
     * ordinary URL, which is the only reason it is safe to match on.
     *
     * Percent-encoded quotes need no separate entry: the path is decoded before
     * this runs, so %27 arrives as ' and is matched like any other.
     *
     * @param  list<string>  $patterns
     */
    private function containsSqlInjectionPattern(string $lowerPath, array $patterns = self::SQLI_PATTERNS): bool
    {
        // Query strings encode spaces as + as often as %20, and a payload written
        // 1+OR+1=1 or 1+UNION+SELECT is the same attack as one written with
        // %20. The path is rawurldecoded above, which turns %20 into a space but
        // leaves + alone, so normalise it here or those variants walk straight
        // past the patterns.
        $normalized = str_replace('+', ' ', $lowerPath);

        foreach ($patterns as $pattern) {
            if (str_contains($lowerPath, $pattern) || str_contains($normalized, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
