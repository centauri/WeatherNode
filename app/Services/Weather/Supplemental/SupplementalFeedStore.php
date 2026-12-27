<?php

declare(strict_types=1);

namespace App\Services\Weather\Supplemental;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Latest parsed snapshot and last error for each Additional Sensor Feed.
 *
 * Snapshots live in cache for a day; freshness for merging is judged by each
 * feed's stale_minutes setting.
 */
final class SupplementalFeedStore
{
    private const SNAPSHOT_TTL_HOURS = 24;

    private const ERROR_TTL_DAYS = 7;

    /**
     * @param  array<string, mixed>  $fields  Normalized metric field => value
     */
    public function put(string $feedId, array $fields, ?CarbonInterface $receivedAt = null): void
    {
        $receivedAt ??= now();
        $payload = [
            'fields' => $fields,
            'received_at' => $receivedAt->toIso8601String(),
        ];

        Cache::put($this->snapshotKey($feedId), $payload, now()->addHours(self::SNAPSHOT_TTL_HOURS));
        $this->clearError($feedId);
    }

    /**
     * @return array{fields: array<string, mixed>, received_at: CarbonInterface}|null
     */
    public function get(string $feedId): ?array
    {
        $payload = Cache::get($this->snapshotKey($feedId));
        if (! is_array($payload) || ! isset($payload['fields']) || ! is_array($payload['fields'])) {
            return null;
        }

        $receivedAt = $payload['received_at'] ?? null;
        if (! is_string($receivedAt) || $receivedAt === '') {
            return null;
        }

        try {
            $at = Carbon::parse($receivedAt);
        } catch (\Throwable) {
            return null;
        }

        return [
            'fields' => $payload['fields'],
            'received_at' => $at,
        ];
    }

    public function forget(string $feedId): void
    {
        Cache::forget($this->snapshotKey($feedId));
        $this->clearError($feedId);
    }

    public function recordError(string $feedId, string $message): void
    {
        Cache::put($this->errorKey($feedId), [
            'message' => mb_substr(trim($message), 0, 300),
            'at' => now()->toIso8601String(),
        ], now()->addDays(self::ERROR_TTL_DAYS));
    }

    public function clearError(string $feedId): void
    {
        Cache::forget($this->errorKey($feedId));
    }

    /**
     * @param  array<string, mixed>  $feed
     * @return array{state: string, last_received: ?CarbonInterface, age_minutes: ?int, error: ?array{message: string, at: CarbonInterface}, fields: array<string, mixed>}
     */
    public function health(array $feed): array
    {
        $feedId = (string) ($feed['id'] ?? '');
        $staleMinutes = max(1, (int) ($feed['stale_minutes'] ?? 15));
        $snapshot = $feedId !== '' ? $this->get($feedId) : null;
        $error = $feedId !== '' ? $this->error($feedId) : null;

        if ($snapshot === null) {
            return [
                'state' => $error !== null ? 'error' : 'waiting',
                'last_received' => null,
                'age_minutes' => null,
                'error' => $error,
                'fields' => [],
            ];
        }

        $age = (int) round(abs(now()->diffInMinutes($snapshot['received_at'])));
        $state = $age >= $staleMinutes ? 'stale' : 'ok';
        if ($error !== null && $state === 'stale') {
            $state = 'error';
        }

        return [
            'state' => $state,
            'last_received' => $snapshot['received_at'],
            'age_minutes' => $age,
            'error' => $error,
            'fields' => $snapshot['fields'],
        ];
    }

    /**
     * @return array{message: string, at: CarbonInterface}|null
     */
    public function error(string $feedId): ?array
    {
        $payload = Cache::get($this->errorKey($feedId));
        if (! is_array($payload) || empty($payload['message'])) {
            return null;
        }

        try {
            $at = Carbon::parse((string) ($payload['at'] ?? now()->toIso8601String()));
        } catch (\Throwable) {
            $at = now();
        }

        return [
            'message' => (string) $payload['message'],
            'at' => $at,
        ];
    }

    private function snapshotKey(string $feedId): string
    {
        return "supplemental_feed:{$feedId}:snapshot";
    }

    private function errorKey(string $feedId): string
    {
        return "supplemental_feed:{$feedId}:error";
    }
}
