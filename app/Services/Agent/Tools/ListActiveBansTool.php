<?php

namespace App\Services\Agent\Tools;

use App\Models\BannedIp;
use Illuminate\Database\Eloquent\Collection;
use Prism\Prism\Tool;

class ListActiveBansTool extends Tool
{
    public function __construct()
    {
        $this->as('list_active_bans')
            ->for('List currently active firewall IP bans. Read-only.')
            ->withNumberParameter('limit', 'Maximum bans to return (1-50, default 50).', false)
            ->using(function (int|float|string|null $limit = null): string {
                $limit = $this->normalizeLimit($limit, 50, 50);

                /** @var Collection<int, BannedIp> $bans */
                $bans = BannedIp::query()
                    ->where(function ($query): void {
                        $query->whereNull('expires_at')
                            ->orWhere('expires_at', '>', now());
                    })
                    ->orderByDesc('banned_at')
                    ->limit($limit)
                    ->get();

                return (string) json_encode([
                    'success' => true,
                    'count' => $bans->count(),
                    'limit' => $limit,
                    'bans' => $bans->map(fn (BannedIp $ban): array => [
                        'ip_address' => $ban->ip_address,
                        'reason' => $ban->reason,
                        'banned_at' => $ban->banned_at?->toIso8601String(),
                        'expires_at' => $ban->expires_at?->toIso8601String(),
                        'incident_id' => $ban->incident_id,
                    ])->all(),
                ]);
            });
    }

    private function normalizeLimit(int|float|string|null $limit, int $default, int $max): int
    {
        if ($limit === null || $limit === '') {
            return $default;
        }

        if (is_string($limit) && ! is_numeric($limit)) {
            return $default;
        }

        return max(1, min($max, (int) $limit));
    }
}
