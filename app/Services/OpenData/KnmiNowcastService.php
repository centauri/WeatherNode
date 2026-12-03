<?php

declare(strict_types=1);

namespace App\Services\OpenData;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class KnmiNowcastService
{
    private const DATASET = 'radar_forecast';

    private const LAYER = 'precipitationfc';

    private const CAPABILITIES_CACHE_KEY = 'knmi_nowcast_capabilities_v2';

    private const CAPABILITIES_CACHE_MINUTES = 5;

    // Forecast range: 0 to 120 minutes (2 hours), 5-minute intervals = 25 time steps.
    private const FORECAST_STEPS = 25;

    // Conservative fallback steps (0..110 min) when GetCapabilities is unreachable,
    // leaving a 10-minute buffer for KNMI radar ingestion lag.
    private const FALLBACK_FORECAST_STEPS = 23;

    private const STEP_INTERVAL = 5; // minutes

    /**
     * Get available time steps for nowcast in UTC ISO-8601 Z format.
     *
     * KNMI's ADAGUC WMS server ignores non-Z timezone offsets (treating the clock
     * digits as UTC) and returns 404 XML for timestamps past its latest published
     * forecast run. Every timestamp is therefore formatted in UTC (Z) and clamped
     * to the time dimension advertised by GetCapabilities.
     *
     * @return list<string>
     */
    public function getAvailableTimes(): array
    {
        $nowUtc = Carbon::now('UTC')->setSecond(0)->setMicrosecond(0);
        $nowUtc->minute((int) (floor($nowUtc->minute / self::STEP_INTERVAL) * self::STEP_INTERVAL));
        $windowEnd = $nowUtc->copy()->addMinutes((self::FORECAST_STEPS - 1) * self::STEP_INTERVAL);

        $capabilities = $this->getCapabilities();
        if ($capabilities !== null) {
            return $this->timesFromCapabilities($capabilities, $nowUtc, $windowEnd);
        }

        return $this->fallbackUtcTimes($nowUtc);
    }

    /**
     * Get WMS GetMap URL for a specific time step.
     *
     * @param  string  $time  ISO-8601 timestamp (or 'latest')
     * @param  array<int, int|float>|null  $bbox  Bounding box [minx, miny, maxx, maxy] in EPSG:3857
     */
    public function getWmsUrl(string $time, ?array $bbox = null, int $width = 512, int $height = 512): string
    {
        if ($bbox === null) {
            // Netherlands approximate bounds in Web Mercator
            $bbox = [300000, 6500000, 800000, 7200000];
        }

        $params = [
            'DATASET' => self::DATASET,
            'SERVICE' => 'WMS',
            'VERSION' => '1.3.0',
            'REQUEST' => 'GetMap',
            'LAYERS' => self::LAYER,
            'CRS' => 'EPSG:3857',
            'BBOX' => implode(',', $bbox),
            'WIDTH' => $width,
            'HEIGHT' => $height,
            'FORMAT' => 'image/png',
            // Keep non-precipitation pixels transparent so overlay blends with base map.
            'TRANSPARENT' => 'true',
        ];

        if ($time !== 'latest') {
            $params['TIME'] = $this->normalizeUtcTime($time);
        }

        return KnmiWmsConfig::baseUrl().'?'.http_build_query($params);
    }

    /**
     * Get nowcast metadata (times, URLs, etc.).
     *
     * @return array<string, mixed>
     */
    public function getNowcastMetadata(): array
    {
        $times = $this->getAvailableTimes();
        $urls = [];

        foreach ($times as $time) {
            $urls[$time] = $this->getWmsUrl($time);
        }

        return [
            'times' => $times,
            'urls' => $urls,
            'latest_time' => $times !== [] ? $times[count($times) - 1] : null,
            'step_interval' => self::STEP_INTERVAL,
            'forecast_hours' => 2,
            'total_steps' => count($times),
        ];
    }

    /**
     * Validate cached metadata before serving it.
     *
     * Rejects empty payloads or legacy cached entries that stored local-offset
     * timestamps (e.g. +01:00) instead of UTC Z.
     */
    public function isValidMetadata(mixed $metadata): bool
    {
        if (! is_array($metadata) || empty($metadata['times']) || ! is_array($metadata['times'])) {
            return false;
        }

        foreach ($metadata['times'] as $time) {
            if (! is_string($time) || ! str_ends_with($time, 'Z')) {
                return false;
            }
        }

        $expectedBaseUrl = KnmiWmsConfig::baseUrl();
        if (isset($metadata['urls']) && is_array($metadata['urls'])) {
            foreach ($metadata['urls'] as $url) {
                if (! is_string($url) || ! str_starts_with($url, $expectedBaseUrl)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Query GetCapabilities to read the actual available time dimension.
     *
     * Failed requests are never cached so transient upstream errors recover on the
     * next call.
     *
     * @return array{start: string, end: string, step_minutes: int, times: list<string>|null, time_values: string}|null
     */
    public function getCapabilities(): ?array
    {
        $cached = Cache::get(self::CAPABILITIES_CACHE_KEY);
        if (is_array($cached) && isset($cached['start'], $cached['end'])) {
            return $cached;
        }

        try {
            $url = KnmiWmsConfig::baseUrl().'?'.http_build_query([
                'DATASET' => self::DATASET,
                'SERVICE' => 'WMS',
                'VERSION' => '1.3.0',
                'REQUEST' => 'GetCapabilities',
            ]);

            $headers = KnmiWmsConfig::headersForUrl($url);
            $http = Http::timeout(10);
            if ($headers !== []) {
                $http = $http->withHeaders($headers);
            }

            $response = $http->get($url);

            if (! $response->successful()) {
                Log::warning('KNMI nowcast GetCapabilities returned non-200', [
                    'status' => $response->status(),
                ]);

                return null;
            }

            $parsed = $this->parseTimeDimension($response->body());
            if ($parsed !== null) {
                Cache::put(self::CAPABILITIES_CACHE_KEY, $parsed, now()->addMinutes(self::CAPABILITIES_CACHE_MINUTES));
            }

            return $parsed;
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch KNMI nowcast GetCapabilities', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Check if nowcast data is available.
     */
    public function isAvailable(): bool
    {
        $metadata = $this->getNowcastMetadata();

        return ! empty($metadata['times']);
    }

    /**
     * Parse the WMS `<Dimension name="time">` element into UTC bounds / discrete steps.
     *
     * @return array{start: string, end: string, step_minutes: int, times: list<string>|null, time_values: string}|null
     */
    private function parseTimeDimension(string $xml): ?array
    {
        if (! preg_match('/<Dimension\b[^>]*\bname=["\']time["\'][^>]*>(.*?)<\/Dimension>/is', $xml, $matches)) {
            return null;
        }

        $raw = trim($matches[1]);
        if ($raw === '') {
            return null;
        }

        // Standard ADAGUC interval syntax: 2026-11-26T11:35:00Z/2026-12-03T13:25:00Z/PT5M
        if (str_contains($raw, '/')) {
            $parts = array_map('trim', explode('/', $raw));
            if (count($parts) < 2) {
                return null;
            }

            try {
                $start = Carbon::parse($parts[0], 'UTC')->utc();
                $end = Carbon::parse($parts[1], 'UTC')->utc();
            } catch (\Throwable) {
                return null;
            }

            if ($end->lt($start)) {
                return null;
            }

            $stepMinutes = $this->parseIsoStepMinutes($parts[2] ?? 'PT5M');

            return [
                'start' => $start->format('Y-m-d\TH:i:s\Z'),
                'end' => $end->format('Y-m-d\TH:i:s\Z'),
                'step_minutes' => $stepMinutes,
                'times' => null,
                'time_values' => $raw,
            ];
        }

        // Comma-separated discrete ISO-8601 timestamps
        $parsedTimes = [];
        foreach (explode(',', $raw) as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }

            try {
                $parsedTimes[] = Carbon::parse($token, 'UTC')->utc();
            } catch (\Throwable) {
                continue;
            }
        }

        if ($parsedTimes === []) {
            return null;
        }

        usort($parsedTimes, static fn (Carbon $a, Carbon $b): int => $a->timestamp <=> $b->timestamp);
        $formatted = array_values(array_unique(array_map(
            static fn (Carbon $t): string => $t->format('Y-m-d\TH:i:s\Z'),
            $parsedTimes
        )));

        return [
            'start' => $formatted[0],
            'end' => $formatted[count($formatted) - 1],
            'step_minutes' => self::STEP_INTERVAL,
            'times' => $formatted,
            'time_values' => $raw,
        ];
    }

    private function parseIsoStepMinutes(string $duration): int
    {
        if (preg_match('/^PT(\d+)M$/i', $duration, $m)) {
            return max(1, (int) $m[1]);
        }

        if (preg_match('/^PT(\d+)H$/i', $duration, $m)) {
            return max(1, (int) $m[1] * 60);
        }

        return self::STEP_INTERVAL;
    }

    /**
     * Build the upcoming UTC time list clamped to GetCapabilities bounds.
     *
     * @param  array{start: string, end: string, step_minutes: int, times: list<string>|null, time_values: string}  $capabilities
     * @return list<string>
     */
    private function timesFromCapabilities(array $capabilities, Carbon $nowUtc, Carbon $windowEnd): array
    {
        if (is_array($capabilities['times'] ?? null)) {
            $times = [];
            foreach ($capabilities['times'] as $iso) {
                $ts = Carbon::parse($iso, 'UTC')->utc();
                if ($ts->gte($nowUtc) && $ts->lte($windowEnd)) {
                    $times[] = $ts->format('Y-m-d\TH:i:s\Z');
                }
            }

            return $times;
        }

        $capStart = Carbon::parse($capabilities['start'], 'UTC')->utc();
        $capEnd = Carbon::parse($capabilities['end'], 'UTC')->utc();
        $stepMinutes = max(1, (int) ($capabilities['step_minutes'] ?? self::STEP_INTERVAL));
        $stepSeconds = $stepMinutes * 60;

        $rangeStart = $nowUtc->lt($capStart) ? $capStart->copy() : $nowUtc->copy();
        $offsetSeconds = $rangeStart->timestamp - $capStart->timestamp;
        $remainder = $offsetSeconds % $stepSeconds;
        if ($remainder !== 0) {
            $rangeStart->addSeconds($stepSeconds - $remainder);
        }

        $rangeEnd = $windowEnd->gt($capEnd) ? $capEnd->copy() : $windowEnd->copy();
        if ($rangeStart->gt($rangeEnd)) {
            return [];
        }

        $times = [];
        $cursor = $rangeStart->copy();
        while ($cursor->lte($rangeEnd) && count($times) < self::FORECAST_STEPS) {
            $times[] = $cursor->format('Y-m-d\TH:i:s\Z');
            $cursor->addMinutes($stepMinutes);
        }

        return $times;
    }

    /**
     * Conservative UTC fallback window when GetCapabilities cannot be reached.
     *
     * @return list<string>
     */
    private function fallbackUtcTimes(Carbon $nowUtc): array
    {
        $times = [];
        for ($step = 0; $step < self::FALLBACK_FORECAST_STEPS; $step++) {
            $times[] = $nowUtc->copy()
                ->addMinutes($step * self::STEP_INTERVAL)
                ->format('Y-m-d\TH:i:s\Z');
        }

        return $times;
    }

    private function normalizeUtcTime(string $time): string
    {
        try {
            return Carbon::parse($time, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return $time;
        }
    }
}
