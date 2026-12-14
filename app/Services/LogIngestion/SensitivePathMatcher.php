<?php

namespace App\Services\LogIngestion;

class SensitivePathMatcher
{
    /** @var list<string> */
    private const SENSITIVE_SUFFIXES = [
        '/.env',
        '/.git',
        '/.git/config',
        '/.aws',
        '/.ssh',
        '/wp-admin',
        '/wp-login.php',
        '/phpmyadmin',
        '/admin',
        '/administrator',
        '/server-status',
        '/swagger',
        '/api-docs',
        '/backup',
        '/config',
        '/database.sql',
    ];

    public function matches(string $path): bool
    {
        $decodedPath = $path;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $next = rawurldecode($decodedPath);
            if ($next === $decodedPath) {
                break;
            }
            $decodedPath = $next;
        }

        $decodedPath = strtolower($decodedPath);

        foreach (self::SENSITIVE_SUFFIXES as $suffix) {
            if ($decodedPath === $suffix
                || str_ends_with($decodedPath, $suffix)
                || str_contains($decodedPath, $suffix.'/')
                || str_contains($decodedPath, $suffix.'?')) {
                return true;
            }
        }

        return false;
    }
}
