<?php

declare(strict_types=1);

namespace App\Services\Forecast;

use App\Contracts\Forecast\ForecastServiceInterface;
use App\Models\Setting;
use App\Support\CacheFreshness;
use App\Support\ForecastCacheKeys;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * KNMI HARMONIE via Open-Meteo.
 *
 * Open-Meteo's knmi_seamless model: HARMONIE for the first sixty-odd hours,
 * then a blended continuation so the seven-day page is not empty. No key.
 *
 * Outside the European domain Open-Meteo answers with a bare `nan`, which is
 * not JSON. That is treated as "no forecast", never as a blank page.
 */
class KnmiHarmonieService implements ForecastServiceInterface
{
    private const URL = 'https://api.open-meteo.com/v1/forecast';

    private const MODEL = 'knmi_seamless';

    private const CACHE_TTL = 1800;

    /** Approximate envelope of the KNMI HARMONIE Europe domain. */
    private const LAT_MIN = 38.75;

    private const LAT_MAX = 62.6;

    private const LON_MIN = -25.0;

    private const LON_MAX = 16.0;

    public static function coversStation(?float $latitude = null, ?float $longitude = null): bool
    {
        $latitude ??= Setting::latitude();
        $longitude ??= Setting::longitude();

        return $latitude >= self::LAT_MIN
            && $latitude <= self::LAT_MAX
            && $longitude >= self::LON_MIN
            && $longitude <= self::LON_MAX;
    }

    public function fetchForecast(): ?array
    {
        if (! self::coversStation()) {
            return null;
        }

        $latitude = Setting::latitude();
        $longitude = Setting::longitude();
        $cacheKey = ForecastCacheKeys::forSource('fct_knmi_block.php', $latitude, $longitude);

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ! empty($cached['forecast'])) {
            return $cached;
        }

        try {
            $response = Http::timeout(20)->get(self::URL, [
                'latitude' => round($latitude, 4),
                'longitude' => round($longitude, 4),
                'models' => self::MODEL,
                'forecast_days' => 7,
                'timezone' => Setting::timezone(),
                // The UI stores wind in km/h, the same base Yr.no uses.
                'wind_speed_unit' => 'kmh',
                'hourly' => implode(',', [
                    'temperature_2m',
                    'relative_humidity_2m',
                    'precipitation',
                    'weather_code',
                    'cloud_cover',
                    'wind_speed_10m',
                    'wind_direction_10m',
                ]),
                'daily' => implode(',', [
                    'weather_code',
                    'temperature_2m_max',
                    'temperature_2m_min',
                    'precipitation_sum',
                    'wind_speed_10m_max',
                    'wind_direction_10m_dominant',
                ]),
            ]);

            if (! $response->successful()) {
                Log::warning('KNMI HARMONIE request failed', [
                    'status' => $response->status(),
                ]);

                return null;
            }

            $data = json_decode($response->body(), true);

            if (! is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
                Log::warning('KNMI HARMONIE response was not JSON', [
                    'json_error' => json_last_error_msg(),
                ]);

                return null;
            }

            $parsed = $this->parse($data);

            if ($parsed === null) {
                return null;
            }

            return CacheFreshness::put($cacheKey, $parsed, self::CACHE_TTL);
        } catch (\Throwable $e) {
            Log::warning('KNMI HARMONIE exception', ['error' => $e->getMessage()]);

            return null;
        }
    }

    public function getHourlyForecast(int $hours = 48): array
    {
        $forecast = $this->fetchForecast();

        if (! is_array($forecast) || empty($forecast['forecast'])) {
            return [];
        }

        return array_slice($forecast['forecast'], 0, $hours);
    }

    public function getDailyForecast(int $days = 7): array
    {
        $forecast = $this->fetchForecast();

        if (! is_array($forecast)) {
            return [];
        }

        if (! empty($forecast['daily'])) {
            return array_slice($forecast['daily'], 0, $days);
        }

        if (empty($forecast['forecast'])) {
            return [];
        }

        return array_slice($this->summariseByDay($forecast['forecast']), 0, $days);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{updated_at: string, forecast: list<array<string, mixed>>, daily: list<array<string, mixed>>}|null
     */
    private function parse(array $data): ?array
    {
        $times = $data['hourly']['time'] ?? null;

        if (! is_array($times) || $times === []) {
            return null;
        }

        $hourly = $data['hourly'];
        $forecast = [];

        foreach ($times as $i => $time) {
            if (! is_string($time) || $time === '') {
                continue;
            }

            $temperature = $this->number($hourly['temperature_2m'][$i] ?? null);

            // A slot past the HARMONIE horizon that Open-Meteo left empty is
            // skipped rather than stored as a blank hour.
            if ($temperature === null && ($hourly['weather_code'][$i] ?? null) === null) {
                continue;
            }

            $forecast[] = [
                'time' => Carbon::parse($time)->utc()->toIso8601String(),
                'temperature' => $temperature,
                'humidity' => $this->integer($hourly['relative_humidity_2m'][$i] ?? null),
                'precipitation_1h' => $this->number($hourly['precipitation'][$i] ?? null),
                'cloud_cover' => $this->number($hourly['cloud_cover'][$i] ?? null),
                'wind_speed' => $this->number($hourly['wind_speed_10m'][$i] ?? null),
                'wind_direction' => $this->number($hourly['wind_direction_10m'][$i] ?? null),
                'symbol' => $this->symbol($hourly['weather_code'][$i] ?? null, $time),
            ];
        }

        if ($forecast === []) {
            return null;
        }

        return [
            'updated_at' => now()->toIso8601String(),
            'forecast' => $forecast,
            'daily' => $this->parseDaily($data['daily'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $daily
     * @return list<array<string, mixed>>
     */
    private function parseDaily(?array $daily): array
    {
        $dates = $daily['time'] ?? null;

        if (! is_array($dates) || $dates === []) {
            return [];
        }

        $days = [];
        foreach ($dates as $i => $date) {
            if (! is_string($date) || $date === '') {
                continue;
            }

            $days[] = [
                'date' => substr($date, 0, 10),
                'temp_high' => $this->number($daily['temperature_2m_max'][$i] ?? null),
                'temp_low' => $this->number($daily['temperature_2m_min'][$i] ?? null),
                'symbol' => $this->symbol($daily['weather_code'][$i] ?? null, $date.'T12:00'),
                'precipitation' => $this->number($daily['precipitation_sum'][$i] ?? null),
                'wind_speed' => $this->number($daily['wind_speed_10m_max'][$i] ?? null),
                'wind_direction' => $this->number($daily['wind_direction_10m_dominant'][$i] ?? null),
            ];
        }

        return $days;
    }

    /** @param list<array<string, mixed>> $hourly */
    private function summariseByDay(array $hourly): array
    {
        $byDate = [];

        foreach ($hourly as $hour) {
            $date = Carbon::parse($hour['time'])->format('Y-m-d');
            $byDate[$date][] = $hour;
        }

        $days = [];
        foreach ($byDate as $date => $hours) {
            $temps = array_values(array_filter(array_column($hours, 'temperature'), 'is_numeric'));
            $winds = array_values(array_filter(array_column($hours, 'wind_speed'), 'is_numeric'));
            $rain = array_values(array_filter(array_column($hours, 'precipitation_1h'), 'is_numeric'));

            $days[] = [
                'date' => $date,
                'temp_high' => $temps === [] ? null : round(max($temps), 1),
                'temp_low' => $temps === [] ? null : round(min($temps), 1),
                'symbol' => $this->middaySymbol($hours),
                'precipitation' => $rain === [] ? null : round(array_sum($rain), 1),
                'wind_speed' => $winds === [] ? null : round(max($winds), 1),
                'wind_direction' => $hours[0]['wind_direction'] ?? null,
            ];
        }

        return $days;
    }

    /** @param list<array<string, mixed>> $hours */
    private function middaySymbol(array $hours): ?string
    {
        foreach ($hours as $hour) {
            if (Carbon::parse($hour['time'])->hour === 12 && ($hour['symbol'] ?? null) !== null) {
                return $hour['symbol'];
            }
        }

        return $hours[0]['symbol'] ?? null;
    }

    /**
     * Open-Meteo WMO weather interpretation codes to the Yr.no style names
     * the icon service already draws.
     */
    private function symbol(mixed $code, string $time): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        $ww = (int) $code;
        $hour = Carbon::parse($time)->hour;
        $suffix = ($hour >= 6 && $hour < 20) ? '_day' : '_night';

        return match (true) {
            $ww === 0 => 'clearsky'.$suffix,
            $ww === 1 => 'fair'.$suffix,
            $ww === 2 => 'partlycloudy'.$suffix,
            $ww === 3 => 'cloudy',
            $ww === 45, $ww === 48 => 'fog',
            $ww === 51, $ww === 53, $ww === 56 => 'lightrain',
            $ww === 55, $ww === 57 => 'rain',
            $ww === 61 => 'lightrain',
            $ww === 63, $ww === 65, $ww === 66, $ww === 67 => 'rain',
            $ww === 71 => 'lightsnow',
            $ww === 73, $ww === 75, $ww === 77 => 'snow',
            $ww === 80 => 'lightrainshowers'.$suffix,
            $ww === 81, $ww === 82 => 'rainshowers'.$suffix,
            $ww === 85 => 'lightsnowshowers'.$suffix,
            $ww === 86 => 'snowshowers'.$suffix,
            $ww >= 95 => 'rainandthunder',
            default => 'cloudy',
        };
    }

    private function number(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    private function integer(mixed $value): ?int
    {
        $number = $this->number($value);

        return $number === null ? null : (int) round($number);
    }
}
