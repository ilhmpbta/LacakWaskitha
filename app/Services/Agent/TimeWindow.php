<?php

namespace App\Services\Agent;

use Carbon\CarbonInterface;

final class TimeWindow
{
    public const MAX_SECONDS = 2_592_000;

    /**
     * Parse a short duration such as "30s", "5m", "1h", or "2d" into seconds.
     */
    public static function parseSeconds(string $since): ?int
    {
        if (preg_match('/^(\d+)\s*([smhd])$/i', trim($since), $matches) !== 1) {
            return null;
        }

        $value = (int) $matches[1];

        if ($value < 1) {
            return null;
        }

        $multiplier = match (strtolower($matches[2])) {
            's' => 1,
            'm' => 60,
            'h' => 3600,
            'd' => 86400,
            default => 0,
        };

        return $multiplier === 0 ? null : $value * $multiplier;
    }

    /**
     * @return array{from: CarbonInterface, to: CarbonInterface, seconds: int}|null
     */
    public static function range(string $since, ?int $maxSeconds = null): ?array
    {
        $seconds = self::parseSeconds($since);

        if ($seconds === null || $seconds > ($maxSeconds ?? self::MAX_SECONDS)) {
            return null;
        }

        $to = now();

        return [
            'from' => $to->copy()->subSeconds($seconds)->startOfSecond(),
            'to' => $to,
            'seconds' => $seconds,
        ];
    }
}
