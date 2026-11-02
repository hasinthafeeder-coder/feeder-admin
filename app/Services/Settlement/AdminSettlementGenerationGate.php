<?php

namespace App\Services\Settlement;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Prevents overlapping Admin and scheduled generation for one generation type.
 *
 * The callback owns the settlement or bonus work. This gate does not calculate
 * payables, earnings, or introducer bonuses.
 *
 * Admin and the supplier daily schedule share Cache::lock() under the same lock
 * name. The schedule publishes owner-meta from its before/after hooks so a live
 * scheduler process is never mistaken for a stale orphan.
 *
 * Locks are released in finally and again during shutdown so FatalError paths
 * (for example memory exhaustion) do not leave a held lock until TTL expiry.
 * Stale recovery force-releases only when owner-meta names a process that is
 * no longer running. Missing meta is treated as busy so a live scheduler lock
 * is never deleted.
 */
final class AdminSettlementGenerationGate
{
    /**
     * @param  callable(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    public function attempt(string $name, int $seconds, callable $callback): array
    {
        try {
            $lock = $this->acquire($name, $seconds);
        } catch (Throwable $exception) {
            report($exception);

            return $this->unavailable($exception);
        }

        if ($lock === null) {
            return [
                'outcome' => 'busy',
                'message' => 'This generation is already running. Wait for it to finish before trying again.',
                'success_market_count' => 0,
                'failed_market_count' => 0,
                'skipped_market_count' => 0,
                'markets' => [],
            ];
        }

        $released = false;
        $release = function () use ($lock, $name, &$released): void {
            if ($released) {
                return;
            }

            $released = true;

            try {
                $lock->release();
            } catch (Throwable $exception) {
                report($exception);
            }

            self::clearOwnerMeta($name);
        };

        register_shutdown_function($release);

        try {
            return $callback();
        } finally {
            $release();
        }
    }

    /**
     * Record the live owner for a lock held outside attempt(), e.g. the
     * scheduler withoutOverlapping mutex that shares this lock name.
     */
    public static function publishOwnerMeta(string $name, int $seconds, string $source = 'schedule'): void
    {
        Cache::put(self::ownerMetaKey($name), [
            'owner' => $source,
            'pid' => getmypid(),
            'started_at' => gmdate('c'),
            'source' => $source,
        ], $seconds);
    }

    public static function clearOwnerMeta(string $name): void
    {
        Cache::forget(self::ownerMetaKey($name));
    }

    public static function ownerMetaKey(string $name): string
    {
        return $name.':owner-meta';
    }

    private function acquire(string $name, int $seconds): ?Lock
    {
        $lock = Cache::lock($name, $seconds);

        if ($lock->get() === true) {
            $this->rememberMeta($name, $lock->owner(), $seconds);

            return $lock;
        }

        if (! $this->recoverStaleLock($name)) {
            return null;
        }

        $lock = Cache::lock($name, $seconds);

        if ($lock->get() !== true) {
            return null;
        }

        $this->rememberMeta($name, $lock->owner(), $seconds);

        return $lock;
    }

    private function recoverStaleLock(string $name): bool
    {
        $meta = Cache::get(self::ownerMetaKey($name));

        if (! is_array($meta)) {
            // Shared with the scheduler Cache::lock. Without owner-meta we cannot
            // prove the holder is dead, so do not force-release.
            Log::info('settlement.generation_gate.lock_busy_without_owner_meta', [
                'lock' => $name,
            ]);

            return false;
        }

        $pid = (int) ($meta['pid'] ?? 0);
        if ($pid > 0 && $this->processIsRunning($pid)) {
            return false;
        }

        Log::warning('settlement.generation_gate.stale_lock_recovered', [
            'lock' => $name,
            'reason' => 'owner_process_gone',
            'pid' => $pid,
            'started_at' => $meta['started_at'] ?? null,
            'source' => $meta['source'] ?? null,
        ]);

        $this->forceRelease($name);
        self::clearOwnerMeta($name);

        return true;
    }

    private function rememberMeta(string $name, string $owner, int $seconds): void
    {
        Cache::put(self::ownerMetaKey($name), [
            'owner' => $owner,
            'pid' => getmypid(),
            'started_at' => gmdate('c'),
            'source' => 'admin',
        ], $seconds);
    }

    private function forceRelease(string $name): void
    {
        try {
            Cache::lock($name, 0)->forceRelease();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function processIsRunning(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        if (strncasecmp(PHP_OS, 'WIN', 3) === 0) {
            $lines = [];
            @exec('tasklist /FO CSV /NH /FI "PID eq '.$pid.'"', $lines);

            return str_contains(implode("\n", $lines), '"'.$pid.'"');
        }

        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }

        return file_exists('/proc/'.$pid);
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailable(Throwable $exception): array
    {
        return [
            'outcome' => 'failed',
            'message' => 'Generation could not start because the overlap lock is unavailable. '.$exception->getMessage(),
            'success_market_count' => 0,
            'failed_market_count' => 1,
            'skipped_market_count' => 0,
            'markets' => [],
        ];
    }
}
