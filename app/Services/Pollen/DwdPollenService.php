<?php

declare(strict_types=1);

namespace App\Services\Pollen;

use App\Services\UserAgentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Deutscher Wetterdienst (DWD) Pollenflug-Gefahrenindex service.
 *
 * Open data, no API key required, Germany (27 regions/subregions):
 * https://opendata.dwd.de/climate_environment/health/alerts/s31fg.json
 */
class DwdPollenService
{
    public const FEED_URL = 'https://opendata.dwd.de/climate_environment/health/alerts/s31fg.json';

    public const FEED_CACHE_KEY = 'dwd_pollen_feed';

    private const CACHE_TTL_MINUTES = 60;

    /**
     * All 27 DWD Pollenflug regions keyed by effective region ID
     * (`partregion_id` when present, otherwise `region_id`).
     *
     * @var array<int, string>
     */
    public const REGIONS = [
        11 => 'Schleswig-Holstein und Hamburg — Inseln und Marschen',
        12 => 'Schleswig-Holstein und Hamburg — Geest, Schleswig-Holstein und Hamburg',
        20 => 'Mecklenburg-Vorpommern',
        31 => 'Niedersachsen und Bremen — Westl. Niedersachsen/Bremen',
        32 => 'Niedersachsen und Bremen — Östl. Niedersachsen',
        41 => 'Nordrhein-Westfalen — Rhein.-Westfäl. Tiefland',
        42 => 'Nordrhein-Westfalen — Ostwestfalen',
        43 => 'Nordrhein-Westfalen — Mittelgebirge NRW',
        50 => 'Brandenburg und Berlin',
        61 => 'Sachsen-Anhalt — Tiefland Sachsen-Anhalt',
        62 => 'Sachsen-Anhalt — Harz',
        71 => 'Thüringen — Tiefland Thüringen',
        72 => 'Thüringen — Mittelgebirge Thüringen',
        81 => 'Sachsen — Tiefland Sachsen',
        82 => 'Sachsen — Mittelgebirge Sachsen',
        91 => 'Hessen — Nordhessen und hess. Mittelgebirge',
        92 => 'Hessen — Rhein-Main',
        101 => 'Rheinland-Pfalz und Saarland — Rhein, Pfalz, Nahe und Mosel',
        102 => 'Rheinland-Pfalz und Saarland — Mittelgebirgsbereich Rheinland-Pfalz',
        103 => 'Rheinland-Pfalz und Saarland — Saarland',
        111 => 'Baden-Württemberg — Oberrhein und unteres Neckartal',
        112 => 'Baden-Württemberg — Hohenlohe/mittlerer Neckar/Oberschwaben',
        113 => 'Baden-Württemberg — Mittelgebirge Baden-Württemberg',
        121 => 'Bayern — Allgäu/Oberbayern/Bay. Wald',
        122 => 'Bayern — Donauniederungen',
        123 => 'Bayern — Bayern nördl. der Donau, o. Bayr. Wald, o. Mainfranken',
        124 => 'Bayern — Mainfranken',
    ];

    /**
     * Mapping of DWD German pollen keys to WeatherNode category and display name.
     *
     * @var array<string, array{category: string, name: string}>
     */
    private const SPECIES_MAP = [
        'Birke' => ['category' => 'tree', 'name' => 'Birch'],
        'Erle' => ['category' => 'tree', 'name' => 'Alder'],
        'Esche' => ['category' => 'tree', 'name' => 'Ash'],
        'Hasel' => ['category' => 'tree', 'name' => 'Hazel'],
        'Graeser' => ['category' => 'grass', 'name' => 'Grass'],
        'Roggen' => ['category' => 'grass', 'name' => 'Rye'],
        'Beifuss' => ['category' => 'weed', 'name' => 'Mugwort'],
        'Ambrosia' => ['category' => 'weed', 'name' => 'Ragweed'],
    ];

    /**
     * Official DWD 0–3 load codes mapped to WeatherNode's 0–4 risk index.
     *
     * @var array<string, int>
     */
    private const RISK_MAP = [
        '0' => 0,
        '0-1' => 1,
        '1' => 1,
        '1-2' => 2,
        '2' => 2,
        '2-3' => 3,
        '3' => 4,
    ];

    /**
     * Fetch normalized pollen data for the configured DWD region ID.
     *
     * @return array<string, mixed>|null
     */
    public function fetch(int $regionId): ?array
    {
        $payload = $this->fetchFeed();
        if ($payload === null) {
            return null;
        }

        $regionEntry = $this->findRegionEntry($payload['content'] ?? [], $regionId);
        if ($regionEntry === null) {
            Log::warning('DWD pollen region not found in feed', ['region_id' => $regionId]);

            return null;
        }

        return $this->parseRegion($regionEntry, (string) ($payload['last_update'] ?? ''));
    }

    /**
     * Map a DWD pollen load string ("0", "0-1", ..., "3") to WeatherNode's 0-4 scale.
     * Returns null for "-1" (not published, e.g. dayafter_to on weekends) or invalid codes.
     */
    public static function mapRiskCode(mixed $raw): ?int
    {
        if (! is_scalar($raw)) {
            return null;
        }

        $key = trim((string) $raw);
        if ($key === '' || $key === '-1') {
            return null;
        }

        return self::RISK_MAP[$key] ?? null;
    }

    /**
     * Fetch and cache the decoded DWD s31fg.json payload.
     *
     * Failed or malformed responses are never cached so transient errors recover immediately.
     *
     * @return array<string, mixed>|null
     */
    private function fetchFeed(): ?array
    {
        $cached = Cache::get(self::FEED_CACHE_KEY);
        if (is_array($cached) && ! empty($cached['content']) && is_array($cached['content'])) {
            return $cached;
        }

        try {
            $http = Http::timeout(15);
            if (! app()->environment('production') && env('HTTP_SKIP_TLS_VERIFY')) {
                $http = $http->withoutVerifying();
            }

            $response = $http
                ->withHeaders([
                    'User-Agent' => UserAgentService::forExternalApi(),
                ])
                ->get(self::FEED_URL);

            if (! $response->successful()) {
                Log::warning('DWD pollen request failed', ['status' => $response->status()]);

                return null;
            }

            $decoded = $response->json();
            if (! is_array($decoded) || empty($decoded['content']) || ! is_array($decoded['content'])) {
                Log::warning('DWD pollen returned invalid or empty payload');

                return null;
            }

            Cache::put(self::FEED_CACHE_KEY, $decoded, now()->addMinutes(self::CACHE_TTL_MINUTES));

            return $decoded;
        } catch (\Throwable $e) {
            Log::warning('DWD pollen exception', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Locate a matching region entry by effective ID (`partregion_id` != -1 ? `partregion_id` : `region_id`).
     *
     * @param  array<int, mixed>  $content
     * @return array<string, mixed>|null
     */
    private function findRegionEntry(array $content, int $regionId): ?array
    {
        $parentFallback = null;

        foreach ($content as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $partId = (int) ($entry['partregion_id'] ?? -1);
            $parentId = (int) ($entry['region_id'] ?? -1);
            $effectiveId = $partId !== -1 ? $partId : $parentId;

            if ($effectiveId === $regionId) {
                return $entry;
            }

            if ($parentFallback === null && $parentId === $regionId) {
                $parentFallback = $entry;
            }
        }

        return $parentFallback;
    }

    /**
     * Normalize one DWD region entry into PollenAggregator's forecast & species shape.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function parseRegion(array $entry, string $lastUpdate): ?array
    {
        $baseDate = $this->parseBaseDate($lastUpdate);
        $pollen = is_array($entry['Pollen'] ?? null) ? $entry['Pollen'] : [];

        $daySlots = [
            0 => 'today',
            1 => 'tomorrow',
            2 => 'dayafter_to',
        ];

        // Keep days on or after the earlier of UTC today and Berlin today so
        // (a) pre-11:00 CET mornings shift yesterday's `tomorrow` slot into today, and
        // (b) 22:00–23:59 UTC (00:00–01:59 CEST) still aligns with Open-Meteo's UTC date.
        $berlinToday = Carbon::now('Europe/Berlin')->startOfDay();
        $utcToday = Carbon::now('UTC')->startOfDay();
        $earliestValidDate = $utcToday->format('Y-m-d') < $berlinToday->format('Y-m-d')
            ? $utcToday->format('Y-m-d')
            : $berlinToday->format('Y-m-d');

        $forecast = [];
        $speciesByDate = [];
        foreach ($daySlots as $offset => $field) {
            $date = $baseDate->copy()->addDays($offset)->format('Y-m-d');
            if ($date < $earliestValidDate) {
                continue;
            }

            $categoryMax = [
                'grass' => null,
                'tree' => null,
                'weed' => null,
            ];
            $daySpecies = [
                'tree' => [],
                'grass' => [],
                'weed' => [],
            ];

            foreach (self::SPECIES_MAP as $dwdKey => $meta) {
                $speciesData = $pollen[$dwdKey] ?? null;
                if (! is_array($speciesData)) {
                    continue;
                }

                $riskIndex = self::mapRiskCode($speciesData[$field] ?? null);
                if ($riskIndex === null) {
                    continue;
                }

                $cat = $meta['category'];
                $categoryMax[$cat] = $categoryMax[$cat] === null
                    ? $riskIndex
                    : max($categoryMax[$cat], $riskIndex);

                $daySpecies[$cat][$meta['name']] = [
                    'risk_index' => $riskIndex,
                    'risk' => PollenAggregator::riskLabel($riskIndex),
                ];
            }

            // Skip unpublished forecast days (e.g. dayafter_to = "-1" on weekends).
            if ($categoryMax['grass'] === null && $categoryMax['tree'] === null && $categoryMax['weed'] === null) {
                continue;
            }

            $day = ['date' => $date];

            foreach (['grass', 'tree', 'weed'] as $cat) {
                $idx = $categoryMax[$cat] ?? 0;
                $day[$cat] = [
                    'risk_index' => $idx,
                    'risk' => PollenAggregator::riskLabel($idx),
                ];
            }

            $forecast[] = $day;
            $speciesByDate[$date] = $daySpecies;
        }

        if ($forecast === []) {
            Log::warning('DWD pollen feed has no current or upcoming forecast days', [
                'last_update' => $lastUpdate,
            ]);

            return null;
        }

        $berlinTodayStr = $berlinToday->format('Y-m-d');
        $species = $speciesByDate[$berlinTodayStr] ?? reset($speciesByDate);

        $partId = (int) ($entry['partregion_id'] ?? -1);
        $parentId = (int) ($entry['region_id'] ?? -1);
        $effectiveId = $partId !== -1 ? $partId : $parentId;
        $regionName = trim((string) ($entry['region_name'] ?? ''));
        $partName = trim((string) ($entry['partregion_name'] ?? ''));
        $displayName = $partName !== '' ? "{$regionName} — {$partName}" : $regionName;

        return [
            'source' => 'dwd',
            'region_id' => $effectiveId,
            'region_name' => $displayName,
            'last_update' => $lastUpdate,
            'forecast' => $forecast,
            'species' => $species,
            'species_by_date' => $speciesByDate,
        ];
    }

    private function parseBaseDate(string $lastUpdate): Carbon
    {
        if (preg_match('/(\d{4}-\d{2}-\d{2})/', $lastUpdate, $matches)) {
            try {
                return Carbon::createFromFormat('Y-m-d', $matches[1], 'Europe/Berlin')->startOfDay();
            } catch (\Throwable) {
                // Fall through to current Berlin date.
            }
        }

        return Carbon::now('Europe/Berlin')->startOfDay();
    }
}
