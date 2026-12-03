<?php

declare(strict_types=1);

namespace App\Services\Radar;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DwdFutureFramesService
{
    public const WMS_HOST = 'maps.dwd.de';

    private const CAPABILITIES_URL = 'https://maps.dwd.de/geoserver/dwd/Radar_rv_product_1x1km_ger/wms';

    private const WMS_BASE_URL = 'https://maps.dwd.de/geoserver/dwd/wms';

    private const LAYER = 'dwd:Radar_rv_product_1x1km_ger';

    private const CAPABILITIES_CACHE_NAME = 'dwd_rv_capabilities';

    private const CAPABILITIES_CACHE_MINUTES = 5;

    private const STEP_INTERVAL_MINUTES = 5;

    // 0 to +120 minutes at 5-minute intervals = 25 steps (matches DWD RV 2-hour nowcast).
    private const FORECAST_STEPS = 25;

    private const IMAGE_SIZE = 512;

    /**
     * Exact geographic extent advertised by DWD GeoServer for Radar_rv_product_1x1km_ger
     * ([[southLat, westLon], [northLat, eastLon]]), covering Germany and Central Europe.
     *
     * @var array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}
     */
    private const BOUNDS = [
        [45.684606, 1.463302],
        [56.219403, 18.731616],
    ];

    /**
     * Matching EPSG:3857 Web Mercator bounding box for BOUNDS.
     */
    private const BBOX_3857 = '162893.98,5729950.33,2085194.01,7602217.19';

    public function isStationInCoverage(float $stationLat, float $stationLon): bool
    {
        [[$south, $west], [$north, $east]] = self::BOUNDS;

        return $stationLat >= $south
            && $stationLat <= $north
            && $stationLon >= $west
            && $stationLon <= $east;
    }

    /**
     * Build normalized 2-hour DWD RV radar nowcast future frames.
     *
     * @return array{success: bool, provider: string, frames: list<array<string, mixed>>, message: ?string}
     */
    public function getFutureFrames(float $stationLat, float $stationLon): array
    {
        if (! $this->isStationInCoverage($stationLat, $stationLon)) {
            return [
                'success' => false,
                'provider' => 'dwd',
                'frames' => [],
                'message' => 'Station is outside DWD radar coverage',
            ];
        }

        $capabilities = $this->getCapabilities();
        if ($capabilities === null) {
            return [
                'success' => false,
                'provider' => 'dwd',
                'frames' => [],
                'message' => 'DWD radar capabilities unavailable',
            ];
        }

        $nowUtc = Carbon::now('UTC')->setSecond(0)->setMicrosecond(0);
        $nowUtc->minute((int) (floor($nowUtc->minute / self::STEP_INTERVAL_MINUTES) * self::STEP_INTERVAL_MINUTES));
        $windowEnd = $nowUtc->copy()->addMinutes((self::FORECAST_STEPS - 1) * self::STEP_INTERVAL_MINUTES);

        $times = $this->timesFromCapabilities($capabilities, $nowUtc, $windowEnd);
        if ($times === []) {
            return [
                'success' => false,
                'provider' => 'dwd',
                'frames' => [],
                'message' => 'No upcoming DWD radar nowcast times available',
            ];
        }

        $referenceTime = is_string($capabilities['reference_time'] ?? null) && $capabilities['reference_time'] !== ''
            ? $capabilities['reference_time']
            : null;

        $frames = [];
        foreach ($times as $time) {
            $frames[] = [
                'provider' => 'dwd',
                'kind' => 'image_overlay',
                'time' => $time,
                'timestamp' => $this->parseTimestamp($time),
                'url' => $this->buildGetMapUrl($time, $referenceTime),
                'requires_proxy' => true,
                'bounds' => self::BOUNDS,
                'attribution' => 'DWD',
                'opacity' => 0.7,
            ];
        }

        return [
            'success' => true,
            'provider' => 'dwd',
            'frames' => $frames,
            'message' => null,
        ];
    }

    /**
     * Build a WMS 1.3.0 GetMap URL for the DWD RV radar nowcast layer in EPSG:3857.
     */
    public function buildGetMapUrl(
        string $time,
        ?string $referenceTime = null,
        int $width = self::IMAGE_SIZE,
        int $height = self::IMAGE_SIZE
    ): string {
        $params = [
            'SERVICE' => 'WMS',
            'VERSION' => '1.3.0',
            'REQUEST' => 'GetMap',
            'LAYERS' => self::LAYER,
            'STYLES' => '',
            'CRS' => 'EPSG:3857',
            'BBOX' => self::BBOX_3857,
            'WIDTH' => $width,
            'HEIGHT' => $height,
            'FORMAT' => 'image/png',
            'TRANSPARENT' => 'true',
            'TIME' => $this->normalizeUtcTime($time),
        ];

        if ($referenceTime !== null && trim($referenceTime) !== '') {
            $params['DIM_REFERENCE_TIME'] = $this->normalizeUtcTime($referenceTime);
        }

        return self::WMS_BASE_URL.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Fetch layer-scoped GetCapabilities from DWD GeoServer.
     *
     * Failed or unparseable responses are never cached so transient errors recover immediately.
     *
     * @return array{start: string, end: string, step_minutes: int, times: list<string>|null, reference_time: ?string}|null
     */
    public function getCapabilities(): ?array
    {
        $cached = Cache::get(self::CAPABILITIES_CACHE_NAME);
        if (is_array($cached) && isset($cached['start'], $cached['end'])) {
            return $cached;
        }

        try {
            $response = Http::timeout(10)->get(self::CAPABILITIES_URL, [
                'SERVICE' => 'WMS',
                'VERSION' => '1.3.0',
                'REQUEST' => 'GetCapabilities',
            ]);

            if (! $response->successful()) {
                Log::warning('DWD radar nowcast GetCapabilities returned non-200', [
                    'status' => $response->status(),
                ]);

                return null;
            }

            $parsed = $this->parseCapabilitiesXml($response->body());
            if ($parsed !== null) {
                Cache::put(self::CAPABILITIES_CACHE_NAME, $parsed, now()->addMinutes(self::CAPABILITIES_CACHE_MINUTES));
            }

            return $parsed;
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch DWD radar nowcast GetCapabilities', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Parse the `<Dimension name="time">` and `<Dimension name="REFERENCE_TIME">` elements.
     *
     * @return array{start: string, end: string, step_minutes: int, times: list<string>|null, reference_time: ?string}|null
     */
    private function parseCapabilitiesXml(string $xml): ?array
    {
        $timeDimension = $this->parseTimeDimension($xml);
        if ($timeDimension === null) {
            return null;
        }

        $timeDimension['reference_time'] = $this->parseReferenceTime($xml);

        return $timeDimension;
    }

    /**
     * @return array{start: string, end: string, step_minutes: int, times: list<string>|null}|null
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

        // Standard GeoServer interval syntax: 2026-11-30T00:00:00.000Z/2026-12-03T21:25:00.000Z/PT5M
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

            return [
                'start' => $start->format('Y-m-d\TH:i:s\Z'),
                'end' => $end->format('Y-m-d\TH:i:s\Z'),
                'step_minutes' => $this->parseIsoStepMinutes($parts[2] ?? 'PT5M'),
                'times' => null,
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
            'step_minutes' => self::STEP_INTERVAL_MINUTES,
            'times' => $formatted,
        ];
    }

    /**
     * Extract the default/latest REFERENCE_TIME advertised by DWD GeoServer.
     *
     * Pinning DIM_REFERENCE_TIME avoids GeoServer scanning days of historical runs
     * and keeps all frames aligned to the latest radar forecast run.
     */
    private function parseReferenceTime(string $xml): ?string
    {
        if (! preg_match('/<Dimension\b([^>]*\bname=["\']REFERENCE_TIME["\'][^>]*)>(.*?)<\/Dimension>/is', $xml, $matches)) {
            return null;
        }

        $attributes = $matches[1];
        if (preg_match('/\bdefault=["\']([^"\']+)["\']/i', $attributes, $defaultMatch)) {
            $defaultVal = trim($defaultMatch[1]);
            if ($defaultVal !== '' && strtolower($defaultVal) !== 'current') {
                return $this->normalizeUtcTime($defaultVal);
            }
        }

        $raw = trim($matches[2]);
        if ($raw === '') {
            return null;
        }

        $tokens = array_values(array_filter(array_map('trim', explode(',', $raw))));
        if ($tokens === []) {
            return null;
        }

        $latest = $tokens[count($tokens) - 1];

        return $this->normalizeUtcTime($latest);
    }

    private function parseIsoStepMinutes(string $duration): int
    {
        if (preg_match('/^PT(\d+)M$/i', $duration, $m)) {
            return max(1, (int) $m[1]);
        }

        if (preg_match('/^PT(\d+)H$/i', $duration, $m)) {
            return max(1, (int) $m[1] * 60);
        }

        return self::STEP_INTERVAL_MINUTES;
    }

    /**
     * @param  array{start: string, end: string, step_minutes: int, times: list<string>|null, reference_time: ?string}  $capabilities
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
        $stepMinutes = max(1, (int) ($capabilities['step_minutes'] ?? self::STEP_INTERVAL_MINUTES));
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

    private function normalizeUtcTime(string $time): string
    {
        try {
            return Carbon::parse($time, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return $time;
        }
    }

    private function parseTimestamp(string $time): ?int
    {
        try {
            return Carbon::parse($time, 'UTC')->timestamp;
        } catch (\Throwable) {
            return null;
        }
    }
}
