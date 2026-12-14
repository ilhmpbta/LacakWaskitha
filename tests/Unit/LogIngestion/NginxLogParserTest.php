<?php

namespace Tests\Unit\LogIngestion;

use App\Services\LogIngestion\Parsers\NginxLogParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NginxLogParserTest extends TestCase
{
    #[DataProvider('accessLogProvider')]
    public function test_it_normalizes_access_log_status_codes(string $line, string $eventType, string $severity, int $status): void
    {
        $log = (new NginxLogParser)->parse($line);

        $this->assertSame('application_log', $log->log_type);
        $this->assertSame($eventType, $log->event_type);
        $this->assertSame($severity, $log->severity);
        $this->assertSame($status, $log->metadata['status']);
    }

    #[DataProvider('errorLogProvider')]
    public function test_it_normalizes_error_log_levels(string $line, string $severity): void
    {
        $log = (new NginxLogParser)->parse($line);

        $this->assertSame('HTTP_ERROR', $log->event_type);
        $this->assertSame($severity, $log->severity);
        $this->assertSame('application_log', $log->log_type);
    }

    #[DataProvider('attackAccessLogProvider')]
    public function test_it_emits_specific_web_attack_event_types(
        string $line,
        string $eventType,
        string $severity,
    ): void {
        $log = (new NginxLogParser)->parse($line);

        $this->assertSame($eventType, $log->event_type);
        $this->assertSame($severity, $log->severity);
        $this->assertSame('application_log', $log->log_type);
    }

    /**
     * @return array<string, array{line: string, eventType: string, severity: string}>
     */
    public static function attackAccessLogProvider(): array
    {
        return [
            'SQL injection payload' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /api/v1/users?id=1%27%20OR%20%271%27=%271 HTTP/1.1" 500 512 "-" "sqlmap/1.5"',
                'eventType' => 'SQLI_ATTEMPT',
                'severity' => 'HIGH',
            ],
            'SQL injection with plus-encoded spaces' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /login?user=admin%27+OR+1%3D1-- HTTP/1.1" 500 12 "-" "curl/8.0"',
                'eventType' => 'SQLI_ATTEMPT',
                'severity' => 'HIGH',
            ],
            'SQL injection with plus-encoded union' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /s?q=1+UNION+SELECT+pw+FROM+users HTTP/1.1" 200 512 "-" "curl/8.0"',
                'eventType' => 'SQLI_ATTEMPT',
                'severity' => 'HIGH',
            ],
            'URL containing an apostrophe is not an injection' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /search?q=don%27t+panic HTTP/1.1" 200 512 "-" "curl/8.0"',
                'eventType' => 'HTTP_REQUEST',
                'severity' => 'LOW',
            ],
            'quoted filter value is not an injection' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /items?filter=name%3D%27bob%27 HTTP/1.1" 200 512 "-" "Mozilla/5.0"',
                'eventType' => 'HTTP_REQUEST',
                'severity' => 'LOW',
            ],
            'active exploitation attempt' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /owa/(X(A))/:%E2%80%9D,1)%E2%80%A8r.Write(NEMESIIS-R) HTTP/1.1" 403 162 "-" "nemesiis-go"',
                'eventType' => 'EXPLOIT_PATH',
                'severity' => 'CRITICAL',
            ],
            'path traversal attempt' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /static/..%2f..%2f..%2fetc/passwd HTTP/1.1" 403 162 "-" "curl/8.0"',
                'eventType' => 'EXPLOIT_PATH',
                'severity' => 'CRITICAL',
            ],
            'known rce gadget' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php HTTP/1.1" 404 20 "-" "python-requests/2.31"',
                'eventType' => 'EXPLOIT_PATH',
                'severity' => 'CRITICAL',
            ],
            'an ordinary path is not an exploit attempt' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /api/v1/incidents?page=2 HTTP/1.1" 200 900 "-" "Mozilla/5.0"',
                'eventType' => 'HTTP_REQUEST',
                'severity' => 'LOW',
            ],
            'a traversal-looking word in a query is not traversal' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /search?q=how+to+use+../+in+git HTTP/1.1" 200 300 "-" "Mozilla/5.0"',
                'eventType' => 'HTTP_REQUEST',
                'severity' => 'LOW',
            ],
            'plus signs alone are not an injection' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /search?q=c%2B%2B+tutorial HTTP/1.1" 200 512 "-" "Mozilla/5.0"',
                'eventType' => 'HTTP_REQUEST',
                'severity' => 'LOW',
            ],
            'sensitive path probe' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /x/.env HTTP/1.1" 404 20 "-" "curl/8.0"',
                'eventType' => 'PATH_PROBE',
                'severity' => 'MEDIUM',
            ],
            // Traversal reaching a sensitive file: the response succeeds, so a
            // DORK_HIT ("something sensitive was exposed") is true, but the
            // request is a traversal payload and that outranks it. EXPLOIT_PATH
            // wins deliberately.
            'sensitive file reached via traversal' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /%2e%2e/.env HTTP/1.1" 200 20 "-" "curl/8.0"',
                'eventType' => 'EXPLOIT_PATH',
                'severity' => 'CRITICAL',
            ],
            'sensitive file success' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /.env HTTP/1.1" 200 20 "-" "curl/8.0"',
                'eventType' => 'DORK_HIT',
                'severity' => 'CRITICAL',
            ],
            'scanner user agent' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /robots.txt HTTP/1.1" 200 20 "-" "nikto/2.1"',
                'eventType' => 'SCANNER_UA',
                'severity' => 'HIGH',
            ],
            'unauthorized request' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /api/login HTTP/1.1" 401 20 "-" "curl/8.0"',
                'eventType' => 'HTTP_401',
                'severity' => 'HIGH',
            ],
            'forbidden request' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /admin HTTP/1.1" 403 20 "-" "curl/8.0"',
                'eventType' => 'HTTP_403',
                'severity' => 'HIGH',
            ],
        ];
    }

    /**
     * @return array<string, array{line: string, eventType: string, severity: string, status: int}>
     */
    public static function accessLogProvider(): array
    {
        return [
            'successful request' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:00 +0000] "GET /health HTTP/1.1" 200 128 "-" "curl/8.0"',
                'eventType' => 'HTTP_REQUEST',
                'severity' => 'LOW',
                'status' => 200,
            ],
            'redirect' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:01 +0000] "GET /old HTTP/1.1" 302 0 "-" "curl/8.0"',
                'eventType' => 'HTTP_REQUEST',
                'severity' => 'LOW',
                'status' => 302,
            ],
            'client error' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:02 +0000] "GET /missing HTTP/1.1" 404 20 "-" "curl/8.0"',
                'eventType' => 'HTTP_404',
                'severity' => 'MEDIUM',
                'status' => 404,
            ],
            'server error' => [
                'line' => '203.0.113.10 - - [17/Oct/2026:12:00:03 +0000] "POST /login HTTP/1.1" 503 10 "-" "curl/8.0"',
                'eventType' => 'HTTP_ERROR',
                'severity' => 'HIGH',
                'status' => 503,
            ],
        ];
    }

    /**
     * @return array<string, array{line: string, severity: string}>
     */
    public static function errorLogProvider(): array
    {
        return [
            'warn error' => [
                'line' => '2026/10/17 12:00:00 [warn] 1234#0: *1 client 203.0.113.10, server: _, request: "GET / HTTP/1.1"',
                'severity' => 'MEDIUM',
            ],
            'error' => [
                'line' => '2026/10/17 12:00:01 [error] 1234#0: *1 client 203.0.113.10, server: _, request: "GET / HTTP/1.1"',
                'severity' => 'HIGH',
            ],
            'critical error' => [
                'line' => '2026/10/17 12:00:02 [crit] 1234#0: *1 client 203.0.113.10, server: _, request: "GET / HTTP/1.1"',
                'severity' => 'CRITICAL',
            ],
        ];
    }
}
