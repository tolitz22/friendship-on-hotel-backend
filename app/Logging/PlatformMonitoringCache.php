<?php

declare(strict_types=1);

namespace App\Logging;

use Closure;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class PlatformMonitoringCache
{
    private const TTL = 30;
    private const STALE_TTL = 900;
    private const SLOTS = 16;

    public function read(string $kind, array $filters, Closure $load): array
    {
        $connection = PlatformMonitoringConnection::settings();
        if ($connection === null || ! in_array($kind, ['events', 'metrics'], true)) {
            return $load();
        }

        // The fixed slots prevent unbounded accumulation of expired file-cache
        // keys from arbitrary request UUIDs. The full digest verifies identity.
        $digest = hash('sha256', json_encode([$kind, $filters, $connection], JSON_THROW_ON_ERROR));
        $key = 'pms:platform-monitoring:v2:'.$kind.':'.(hexdec(substr($digest, 0, 4)) % self::SLOTS);
        try {
            $store = Cache::store();
            $hit = $this->hit($store->get($key), $digest);
            if ($hit !== null) {
                return $hit;
            }
            $lock = $store->lock($key.':lock', 20);
            $acquired = $lock->get();
        } catch (Throwable) {
            // A cache outage must not block an authorized monitoring read.
            return $load();
        }
        if (! $acquired) {
            throw new HttpException(429, 'A monitoring query is already running. Try again shortly.', null, ['Retry-After' => '3']);
        }

        try {
            try {
                $entry = $store->get($key);
                $hit = $this->hit($entry, $digest);
                if ($hit !== null) {
                    return $hit;
                }
            } catch (Throwable) {
                $entry = null;
                // Continue with a fresh read while holding the lock.
            }
            $result = $load();
            if (($result['state'] ?? null) === 'ready') {
                try {
                    $store->put($key, ['digest' => $digest, 'expires' => now()->timestamp + self::TTL, 'staleUntil' => now()->timestamp + self::STALE_TTL, 'data' => $result], self::STALE_TTL);
                } catch (Throwable) {
                    // Return the fresh result even when caching fails.
                }
            } elseif (($result['state'] ?? null) === 'unavailable'
                && in_array($result['reason'] ?? null, ['upstream_unavailable', 'upstream_rate_limited', 'connection_failed'], true)
                && is_array($entry) && ($entry['digest'] ?? null) === $digest
                && ($entry['staleUntil'] ?? 0) > now()->timestamp
                && is_array($entry['data'] ?? null) && ($entry['data']['state'] ?? null) === 'ready') {
                // Keep the original observation time and filter identity. Never
                // extend the lifetime of stale data or mask authorization failures.
                return array_replace($entry['data'], [
                    'state' => 'unavailable',
                    'stale' => true,
                    'reason' => $result['reason'],
                    'attemptedAt' => $result['observedAt'] ?? now()->toIso8601String(),
                ]);
            }

            return $result;
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Lease expires automatically.
            }
        }
    }

    private function hit(mixed $entry, string $digest): ?array
    {
        return is_array($entry) && ($entry['digest'] ?? null) === $digest
            && ($entry['expires'] ?? 0) > now()->timestamp && is_array($entry['data'] ?? null)
            ? $entry['data'] : null;
    }
}
