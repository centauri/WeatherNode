<?php

namespace App\Services\Astronomy;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\Setting;

class ISSService
{
    private const ISS_LOCATION_URL = 'http://api.open-notify.org/iss-now.json';
    private const ASTRO_URL = 'http://api.open-notify.org/astros.json'; // Fallback
    private const ASTRO_URL_CORQUAID = 'https://corquaid.github.io/international-space-station-APIs/JSON/people-in-space.json';
    private const N2YO_BASE_URL = 'https://api.n2yo.com/rest/v1/satellite';
    private const ELEMENTS_URL = 'https://celestrak.org/NORAD/elements/gp.php';

    /** Orbits change by drag and by engine burns. Older elements give wrong times. */
    private const ELEMENTS_MAX_AGE_DAYS = 10;

    private const PASS_DAYS = 5;
    
    // NORAD IDs
    private const ISS_NORAD_ID = 25544;
    private const TIANGONG_NORAD_ID = 48274; // Tiangong Space Station
    
    private float $latitude;
    private float $longitude;

    public function __construct()
    {
        $this->latitude = Setting::latitude();
        $this->longitude = Setting::longitude();
    }

    /**
     * Get current ISS location
     */
    public function getCurrentLocation(): array
    {
        return $this->getStationLocation(self::ISS_NORAD_ID, 'iss_location');
    }

    /**
     * Get current Tiangong location
     */
    public function getTiangongLocation(): array
    {
        return $this->getStationLocation(self::TIANGONG_NORAD_ID, 'tiangong_location');
    }

    /**
     * Get station location by NORAD ID
     */
    private function getStationLocation(int $noradId, string $cacheKey): array
    {
        $this->refreshElements($noradId);
        if ($position = $this->calculatedPosition($noradId)) {
            return $position;
        }

        return Cache::remember($cacheKey, 30, function () use ($noradId) {
            try {
                // Try N2YO API first if configured
                $n2yoApiKey = Setting::getValue('iss.n2yo_api_key', '');
                if ($n2yoApiKey) {
                    // Use N2YO for more accurate position (works for both ISS and Tiangong)
                    $response = Http::timeout(10)->get(self::N2YO_BASE_URL . "/positions/{$noradId}/{$this->latitude}/{$this->longitude}/0/1", [
                        'apiKey' => $n2yoApiKey,
                    ]);

                    if ($response->successful()) {
                        $data = $response->json();
                        if (isset($data['positions'][0])) {
                            $pos = $data['positions'][0];
                            $defaultAltitude = $noradId === self::TIANGONG_NORAD_ID ? 380 : 408;
                            return [
                                'success' => true,
                                'latitude' => (float) ($pos['satlatitude'] ?? 0),
                                'longitude' => (float) ($pos['satlongitude'] ?? 0),
                                'altitude' => (float) ($pos['sataltitude'] ?? $defaultAltitude),
                                'timestamp' => $pos['timestamp'] ?? time(),
                                'formatted_time' => date('H:i:s', $pos['timestamp'] ?? time()),
                                'source' => 'n2yo',
                            ];
                        }
                    }
                }

                // Fallback to Open Notify for ISS only
                if ($noradId === self::ISS_NORAD_ID) {
                    $response = Http::timeout(10)->get(self::ISS_LOCATION_URL);

                    if ($response->successful()) {
                        $data = $response->json();

                        if (($data['message'] ?? '') === 'success') {
                            $position = $data['iss_position'] ?? [];

                            return [
                                'success' => true,
                                'latitude' => (float) ($position['latitude'] ?? 0),
                                'longitude' => (float) ($position['longitude'] ?? 0),
                                'altitude' => 408, // Default ISS altitude
                                'timestamp' => $data['timestamp'] ?? time(),
                                'formatted_time' => date('H:i:s', $data['timestamp'] ?? time()),
                                'source' => 'open-notify',
                            ];
                        }
                    }
                }

                return $this->getDefaultLocationResponse();

            } catch (\Exception $e) {
                Log::error('Failed to fetch station location', [
                    'norad_id' => $noradId,
                    'error' => $e->getMessage(),
                ]);
                return $this->getDefaultLocationResponse();
            }
        });
    }

    /**
     * Get upcoming ISS passes for the configured location
     */
    public function getUpcomingPasses(): array
    {
        return $this->getStationPasses(self::ISS_NORAD_ID, "iss_passes_{$this->latitude}_{$this->longitude}");
    }

    /**
     * Get upcoming Tiangong passes for the configured location
     */
    public function getTiangongPasses(): array
    {
        return $this->getStationPasses(self::TIANGONG_NORAD_ID, "tiangong_passes_{$this->latitude}_{$this->longitude}");
    }

    /**
     * Get station passes by NORAD ID. Without usable orbit data there are none:
     * no times are better than made-up ones.
     */
    private function getStationPasses(int $noradId, string $cacheKey): array
    {
        return Cache::remember($cacheKey, 3600, function () use ($noradId) {
            // N2YO only knows visible passes, and there can be none for weeks.
            $passes = $this->fetchPassesFromN2YO($noradId);
            if (!empty($passes['passes'])) {
                return $passes;
            }

            return $this->calculatePasses($noradId);
        });
    }

    /**
     * Fetch passes from N2YO API
     */
    private function fetchPassesFromN2YO(int $noradId): array
    {
        try {
            $n2yoApiKey = Setting::getValue('iss.n2yo_api_key', '');
            if (!$n2yoApiKey) {
                return [];
            }

            $observerAlt = 0; // Sea level
            $days = 2;
            $minVisibility = 60; // Minimum 60 seconds visible

            $response = Http::timeout(10)->get(self::N2YO_BASE_URL . "/visualpasses/{$noradId}/{$this->latitude}/{$this->longitude}/{$observerAlt}/{$days}/{$minVisibility}", [
                'apiKey' => $n2yoApiKey,
            ]);

            if (!$response->successful()) {
                return [];
            }

            $data = $response->json();

            if (!isset($data['passes']) || !is_array($data['passes'])) {
                return [];
            }

            $passes = [];
            foreach ($data['passes'] as $pass) {
                $passes[] = [
                    ...$this->passTimes((int) ($pass['startUTC'] ?? 0), (int) ($pass['duration'] ?? 0)),
                    'visible' => true, // N2YO only returns visible passes
                    'max_elevation' => $pass['maxEl'] ?? 0,
                    'magnitude' => $pass['mag'] ?? null,
                    'source' => 'n2yo',
                ];
            }

            return [
                'success' => true,
                'passes' => $passes,
                'source' => 'n2yo',
            ];

        } catch (\Exception $e) {
            Log::error('Failed to fetch passes from N2YO', [
                'norad_id' => $noradId,
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Calculate the passes from the orbit
     */
    private function calculatePasses(int $noradId): array
    {
        $this->refreshElements($noradId);
        $now = now()->getTimestamp();
        $passes = $this->orbit($noradId)?->passes($this->latitude, $this->longitude, $now, $now + self::PASS_DAYS * 86400) ?? [];

        return [
            'success' => $passes !== [],
            'passes' => array_map(fn (array $pass): array => [
                ...$this->passTimes($pass['start'], $pass['duration']),
                'visible' => $pass['visible'],
                'max_elevation' => $pass['max_elevation'],
            ], $passes),
            'source' => 'calculated',
            'note' => $noradId === self::ISS_NORAD_ID
                ? 'Estimated times. Check spotthestation.nasa.gov for exact times.'
                : 'Estimated times.',
        ];
    }

    /** @return array{rise_time: int, rise_time_formatted: string, duration_seconds: int, duration_formatted: string} */
    private function passTimes(int $start, int $duration): array
    {
        return [
            'rise_time' => $start,
            'rise_time_formatted' => Carbon::createFromTimestamp($start, Setting::timezone())->format('d M H:i'),
            'duration_seconds' => $duration,
            'duration_formatted' => gmdate('i:s', $duration),
        ];
    }

    /**
     * Where the ISS is right now. Does not wait for another site, so a page can ask for it.
     */
    public function currentIssPosition(): ?array
    {
        return $this->calculatedPosition(self::ISS_NORAD_ID);
    }

    /**
     * Where Tiangong is right now. Does not wait for another site, so a page can ask for it.
     */
    public function currentTiangongPosition(): ?array
    {
        return $this->calculatedPosition(self::TIANGONG_NORAD_ID);
    }

    private function calculatedPosition(int $noradId): ?array
    {
        $now = now();
        $position = $this->orbit($noradId)?->positionAt($now->getTimestamp());

        return $position === null ? null : [
            'success' => true,
            'latitude' => round($position['latitude'], 4),
            'longitude' => round($position['longitude'], 4),
            'altitude' => round($position['altitude'], 1),
            'timestamp' => $now->getTimestamp(),
            'formatted_time' => $now->copy()->setTimezone(Setting::timezone())->format('H:i:s'),
            'source' => 'calculated',
        ];
    }

    private function orbit(int $noradId): ?SatelliteOrbit
    {
        $orbit = SatelliteOrbit::fromElements(Cache::get("satellite_elements_{$noradId}", []));

        return $orbit !== null && abs(now()->getTimestamp() - $orbit->epoch) < self::ELEMENTS_MAX_AGE_DAYS * 86400
            ? $orbit
            : null;
    }

    /**
     * Get new orbital elements from CelesTrak, at most twice a day. It is free
     * and needs no key, but blocks sites that ask too often.
     */
    private function refreshElements(int $noradId): void
    {
        $waitKey = "satellite_elements_wait_{$noradId}";
        if (! Cache::add($waitKey, true, now()->addHours(2))) {
            return;
        }

        try {
            $response = Http::timeout(10)->get(self::ELEMENTS_URL, ['CATNR' => $noradId, 'FORMAT' => 'JSON']);
            $elements = $response->successful() ? $response->json('0') : null;

            if (is_array($elements) && SatelliteOrbit::fromElements($elements) !== null) {
                Cache::put("satellite_elements_{$noradId}", $elements, now()->addDays(self::ELEMENTS_MAX_AGE_DAYS));
                Cache::put($waitKey, true, now()->addHours(12));
            } else {
                Log::warning('No usable orbit data from CelesTrak', ['norad_id' => $noradId, 'status' => $response->status()]);
            }
        } catch (\Exception $e) {
            Log::warning('Failed to fetch orbit data from CelesTrak', ['norad_id' => $noradId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Get people currently in space
     * Uses configured API source (corquaid, open-notify, or n2yo)
     */
    public function getPeopleInSpace(): array
    {
        $apiSource = Setting::getValue('iss.astronauts_api_source', 'corquaid');
        $cacheKey = "astros_in_space_{$apiSource}";
        $cacheDuration = Setting::getValue('iss.astronauts_poll_frequency', 60) * 60; // Convert minutes to seconds
        
        return Cache::remember($cacheKey, $cacheDuration, function () use ($apiSource) {
            try {
                switch ($apiSource) {
                    case 'n2yo':
                        return $this->fetchFromN2YO();
                    case 'open-notify':
                        return $this->fetchAstronautsFromOpenNotify();
                    case 'corquaid':
                    default:
                        return $this->fetchFromCorquaid();
                }
            } catch (\Exception $e) {
                Log::error('Failed to fetch astronauts in space', [
                    'source' => $apiSource,
                    'error' => $e->getMessage(),
                ]);
                return $this->getDefaultAstrosResponse();
            }
        });
    }

    /**
     * Fetch from corquaid.github.io API
     */
    private function fetchFromCorquaid(): array
    {
        $response = Http::timeout(10)->get(self::ASTRO_URL_CORQUAID);

        if (!$response->successful()) {
            return $this->getDefaultAstrosResponse();
        }

        $data = $response->json();
        
        if (!isset($data['people']) || !is_array($data['people'])) {
            return $this->getDefaultAstrosResponse();
        }

        // Filter ISS astronauts (iss: true)
        $issPeople = array_filter($data['people'], function($person) {
            return ($person['iss'] ?? false) === true;
        });
        
        // Filter Tiangong astronauts (iss: false, spacecraft contains Shenzhou)
        $tiangongPeople = array_filter($data['people'], function($person) {
            return ($person['iss'] ?? false) === false && 
                   isset($person['spacecraft']) && 
                   strpos($person['spacecraft'], 'Shenzhou') !== false;
        });
        
        // Format people for display
        $issPeopleFormatted = array_map(function($person) {
            return [
                'name' => $person['name'] ?? '',
                'craft' => 'ISS',
            ];
        }, array_values($issPeople));
        
        return [
            'success' => true,
            'number' => count($issPeople), // Only ISS count
            'people' => $issPeopleFormatted,
            'total_in_space' => $data['number'] ?? count($data['people']),
            'breakdown' => [
                'iss' => count($issPeople),
                'tiangong' => count($tiangongPeople),
            ],
            'source' => 'corquaid-api',
            'expedition' => $data['iss_expedition'] ?? null,
        ];
    }

    /**
     * Fetch astronauts from Open Notify API
     */
    private function fetchAstronautsFromOpenNotify(): array
    {
        $response = Http::timeout(10)->get(self::ASTRO_URL);

        if (!$response->successful()) {
            return $this->getDefaultAstrosResponse();
        }

        $data = $response->json();

        if (($data['message'] ?? '') !== 'success') {
            return $this->getDefaultAstrosResponse();
        }

        // Count astronauts by craft
        $people = $data['people'] ?? [];
        $issPeople = array_filter($people, function($person) {
            return ($person['craft'] ?? '') === 'ISS';
        });
        $tiangongPeople = array_filter($people, function($person) {
            return ($person['craft'] ?? '') === 'Tiangong';
        });
        
        return [
            'success' => true,
            'number' => count($issPeople), // Only ISS count
            'people' => array_values($issPeople), // Only ISS people
            'total_in_space' => $data['number'] ?? 0, // Total from API
            'breakdown' => [
                'iss' => count($issPeople),
                'tiangong' => count($tiangongPeople),
            ],
            'source' => 'open-notify',
            'note' => 'Data from Open Notify (may be outdated)',
        ];
    }

    /**
     * Fetch from N2YO.com API
     * Note: N2YO doesn't provide astronaut data directly, so we fall back to corquaid
     */
    private function fetchFromN2YO(): array
    {
        // N2YO doesn't provide astronaut data, so we fall back to corquaid
        // But we could use N2YO for satellite position/pass data
        return $this->fetchFromCorquaid();
    }

    /**
     * Get ISS info summary
     */
    public function getIssSummary(): array
    {
        $location = $this->getCurrentLocation();
        $passes = $this->getUpcomingPasses();
        $astros = $this->getPeopleInSpace();

        // Calculate distance from station
        $distance = null;
        if ($location['success']) {
            $distance = $this->calculateDistance(
                $this->latitude,
                $this->longitude,
                $location['latitude'],
                $location['longitude']
            );
        }

        // Get next visible pass
        $nextVisiblePass = null;
        if ($passes['success'] && !empty($passes['passes'])) {
            foreach ($passes['passes'] as $pass) {
                if ($pass['visible'] ?? false) {
                    $nextVisiblePass = $pass;
                    break;
                }
            }
            // If no visible pass found, use first pass
            if (!$nextVisiblePass) {
                $nextVisiblePass = $passes['passes'][0] ?? null;
            }
        }

        return [
            'location' => $location,
            'next_pass' => $nextVisiblePass,
            'all_passes' => $passes['passes'] ?? [],
            'pass_source' => $passes['source'] ?? 'unknown',
            'pass_note' => $passes['note'] ?? null,
            'astronauts' => $astros,
            'distance_km' => $distance ? round($distance) : null,
            'altitude_km' => 408, // Average ISS altitude
            'speed_kmh' => 27600, // Average orbital speed
        ];
    }

    /**
     * Calculate distance between two points using Haversine formula
     */
    private function calculateDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371; // km

        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLon / 2) * sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    private function getDefaultLocationResponse(): array
    {
        return [
            'success' => false,
            'latitude' => null,
            'longitude' => null,
            'timestamp' => null,
        ];
    }

    private function getDefaultAstrosResponse(): array
    {
        return [
            'success' => false,
            'number' => null,
            'people' => [],
        ];
    }
}
