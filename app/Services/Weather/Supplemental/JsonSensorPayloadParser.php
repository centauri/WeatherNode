<?php

declare(strict_types=1);

namespace App\Services\Weather\Supplemental;

use App\Services\Weather\Normalization\UnitConverter;
use Carbon\CarbonInterface;

/**
 * Flat or nested JSON sensor payloads into normalized metric WeatherNode fields.
 *
 * Supports WeeWX-style keys (outTemp, extraTemp1), optional top-level units
 * (metric / us / imperial), and per-field {value, unit} objects.
 */
final class JsonSensorPayloadParser
{
    /**
     * Common aliases mapped to WeatherNode column names after unit conversion.
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        'outtemp' => 'temperature',
        'temp_out' => 'temperature',
        'tempf' => 'temperature',
        'temp_c' => 'temperature',
        'temp' => 'temperature',
        'outhumidity' => 'humidity',
        'humidity_out' => 'humidity',
        'hum' => 'humidity',
        'indoortemp' => 'temperature_indoor',
        'tempin' => 'temperature_indoor',
        'temp_in' => 'temperature_indoor',
        'indoortempf' => 'temperature_indoor',
        'indoorhumidity' => 'humidity_indoor',
        'humidityin' => 'humidity_indoor',
        'humidity_in' => 'humidity_indoor',
        'dewpoint' => 'dew_point',
        'dewpt' => 'dew_point',
        'dewptf' => 'dew_point',
        'barometer' => 'pressure_rel',
        'pressure' => 'pressure_rel',
        'baromin' => 'pressure_rel',
        'pressure_rel' => 'pressure_rel',
        'pressure_abs' => 'pressure_abs',
        'windspeed' => 'wind_speed',
        'windspeedmph' => 'wind_speed',
        'wind_speed' => 'wind_speed',
        'windgust' => 'wind_gust',
        'windgustmph' => 'wind_gust',
        'wind_gust' => 'wind_gust',
        'winddir' => 'wind_direction',
        'wind_direction' => 'wind_direction',
        'rainrate' => 'rain_rate',
        'rain_rate' => 'rain_rate',
        'dailyrain' => 'rain_daily',
        'dailyrainin' => 'rain_daily',
        'rain_daily' => 'rain_daily',
        'hourlyrain' => 'rain_hourly',
        'rainin' => 'rain_hourly',
        'rain_hourly' => 'rain_hourly',
        'uv' => 'uv_index',
        'uv_index' => 'uv_index',
        'solarradiation' => 'solar_radiation',
        'solar_radiation' => 'solar_radiation',
        'watertemp' => 'water_temperature',
        'water_temperature' => 'water_temperature',
        'co2' => 'co2',
        'pm10' => 'pm10',
        'pm25' => 'pm25_ch1',
        'pm2_5' => 'pm25_ch1',
    ];

    /**
     * Wunderground-style keys whose name carries a US unit (tempf, baromin, ...).
     * They are read as US units unless the field sends its own unit.
     *
     * @var list<string>
     */
    private const US_UNIT_KEYS = [
        'tempf', 'dewptf', 'indoortempf', 'baromin',
        'windspeedmph', 'windgustmph', 'rainin', 'dailyrainin',
    ];

    /**
     * Top-level keys that hold the time of measurement, not a sensor value.
     *
     * @var list<string>
     */
    private const TIME_KEYS = ['datetime', 'recorded_at', 'timestamp'];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function parse(array $payload): array
    {
        $units = $this->detectUnits($payload);
        unset($payload['units'], $payload['unit_system'], $payload['unitSystem']);
        $payload = array_filter(
            $payload,
            fn ($key): bool => ! in_array($this->normalizeKey((string) $key), self::TIME_KEYS, true),
            ARRAY_FILTER_USE_KEY
        );

        $flat = $this->flatten($payload);
        $out = [];

        foreach ($flat as $key => $raw) {
            [$value, $unitHint] = $this->extractValue($raw);
            if ($value === null) {
                continue;
            }

            $normalizedKey = $this->normalizeKey((string) $key);
            $column = $this->resolveColumn($normalizedKey);
            $converted = $this->convert($column, $value, $unitHint ?? ($this->namesUsUnit($normalizedKey) ? 'us' : $units));
            if ($converted === null) {
                continue;
            }

            // A nested key keeps its path: greenhouse.temp and shed.temp are two
            // sensors, and neither is the main outdoor temperature.
            if (str_contains($normalizedKey, '.')) {
                $out[(string) $key] = $converted;

                continue;
            }

            $out[$column] = $converted;
            // Keep the original key too so mappings that use WeeWX names still match.
            if ($column !== $normalizedKey && ! array_key_exists($normalizedKey, $out)) {
                $out[$normalizedKey] = $converted;
            }
            if ($column !== (string) $key && ! array_key_exists((string) $key, $out)) {
                $out[(string) $key] = $converted;
            }
        }

        return $out;
    }

    /**
     * When the payload says it was measured, or null when it does not say.
     *
     * @param  array<string, mixed>  $payload
     */
    public function measuredAt(array $payload): ?CarbonInterface
    {
        foreach ($payload as $key => $value) {
            if (in_array($this->normalizeKey((string) $key), self::TIME_KEYS, true)) {
                $at = MeasuredAt::parse($value);
                if ($at !== null) {
                    return $at;
                }
            }
        }

        return null;
    }

    /**
     * The WeatherNode name for a payload key, so outTemp and tempf both give
     * temperature. An unknown key gives its own lowercase form.
     */
    public function columnFor(string $key): string
    {
        return $this->resolveColumn($this->normalizeKey($key));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function flatten(array $payload, string $prefix = ''): array
    {
        $out = [];
        foreach ($payload as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value) && ! $this->isValueObject($value)) {
                foreach ($this->flatten($value, $path) as $childKey => $childValue) {
                    $out[$childKey] = $childValue;
                }

                continue;
            }
            $out[$path] = $value;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function isValueObject(array $value): bool
    {
        return array_key_exists('value', $value);
    }

    /**
     * @return array{0: float|int|bool|null, 1: ?string}
     */
    private function extractValue(mixed $raw): array
    {
        if (is_array($raw) && array_key_exists('value', $raw)) {
            $unit = isset($raw['unit']) ? strtolower(trim((string) $raw['unit'])) : null;
            $value = $raw['value'];
            if (is_bool($value)) {
                return [$value, $unit];
            }
            if (is_numeric($value) && is_finite((float) $value)) {
                return [(float) $value, $unit];
            }

            return [null, $unit];
        }

        if (is_bool($raw)) {
            return [$raw, null];
        }
        if (is_numeric($raw) && is_finite((float) $raw)) {
            return [(float) $raw, null];
        }

        return [null, null];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function detectUnits(array $payload): string
    {
        $raw = $payload['units'] ?? $payload['unit_system'] ?? $payload['unitSystem'] ?? 'metric';
        $normalized = strtolower(trim((string) $raw));

        return match ($normalized) {
            'us', 'imperial', 'english' => 'us',
            default => 'metric',
        };
    }

    private function normalizeKey(string $key): string
    {
        $key = strtolower(str_replace(['-', ' '], '_', $key));

        return $key;
    }

    private function namesUsUnit(string $key): bool
    {
        $last = str_contains($key, '.') ? substr($key, strrpos($key, '.') + 1) : $key;

        return in_array($last, self::US_UNIT_KEYS, true);
    }

    private function resolveColumn(string $key): string
    {
        $last = str_contains($key, '.') ? substr($key, strrpos($key, '.') + 1) : $key;

        if (isset(self::ALIASES[$last])) {
            return self::ALIASES[$last];
        }
        if (preg_match('/^(extra)?temp(?:erature)?[_]?(\d+)$/', $last, $m)) {
            return 'temp_'.(int) $m[2];
        }
        if (preg_match('/^(extra)?humid(?:ity)?[_]?(\d+)$/', $last, $m)) {
            return 'humidity_'.(int) $m[2];
        }
        if (preg_match('/^soil(?:moisture|moist|_moisture)?[_]?(\d+)$/', $last, $m)) {
            return 'soil_moisture_'.(int) $m[1];
        }
        if (preg_match('/^soiltemp(?:erature)?[_]?(\d+)$/', $last, $m)) {
            return 'soil_temp_'.(int) $m[1];
        }
        if (preg_match('/^pm25(?:_ch)?[_]?(\d+)$/', $last, $m)) {
            return 'pm25_ch'.(int) $m[1];
        }
        if (preg_match('/^leaf(?:wetness|_wetness)?[_]?(\d+)$/', $last, $m)) {
            return 'leaf_wetness_'.(int) $m[1];
        }
        if (preg_match('/^leak(?:_ch)?[_]?(\d+)$/', $last, $m)) {
            return 'leak_ch'.(int) $m[1];
        }

        return $last;
    }

    private function convert(string $column, float|int|bool $value, string $units): float|int|bool|null
    {
        if (is_bool($value)) {
            return $value;
        }

        $numeric = (float) $value;
        $isUs = $units === 'us'
            || str_contains($units, 'f')
            || str_contains($units, '℉')
            || in_array($units, ['inhg', 'in', 'mph', 'inch', 'inches'], true);

        if ($this->isTempColumn($column)) {
            return $isUs || str_contains($units, 'f')
                ? UnitConverter::fahrenheitToCelsius($numeric, 2)
                : round($numeric, 2);
        }

        if ($this->isPressureColumn($column)) {
            return $isUs || str_contains($units, 'in')
                ? UnitConverter::inHgToHpa($numeric, 1)
                : round($numeric, 1);
        }

        if ($this->isWindColumn($column)) {
            if (str_contains($units, 'm/s') || $units === 'ms') {
                return UnitConverter::msToKmh($numeric, 1);
            }
            if (str_contains($units, 'kt')) {
                return UnitConverter::knotsToKmh($numeric, 1);
            }

            return $isUs || str_contains($units, 'mph')
                ? UnitConverter::mphToKmh($numeric, 1)
                : round($numeric, 1);
        }

        if ($this->isRainColumn($column)) {
            return $isUs || str_contains($units, 'in')
                ? UnitConverter::inchesToMm($numeric, 2)
                : round($numeric, 2);
        }

        if ($this->isHumidityColumn($column) || str_starts_with($column, 'humidity_') || str_ends_with($column, 'humidity')) {
            return (int) round($numeric);
        }

        if (str_starts_with($column, 'leak_')) {
            return (bool) $numeric;
        }

        if ($column === 'lightning_distance') {
            return round($units === 'us' || str_starts_with($units, 'mi') ? $numeric * 1.609344 : $numeric, 1);
        }

        return is_int($value) ? $value : round($numeric, 2);
    }

    private function isTempColumn(string $column): bool
    {
        return in_array($column, ['temperature', 'temperature_indoor', 'indoor_temperature', 'dew_point', 'heat_index', 'wind_chill', 'wet_bulb', 'water_temperature'], true)
            || str_starts_with($column, 'temp_')
            || str_starts_with($column, 'soil_temp_');
    }

    private function isPressureColumn(string $column): bool
    {
        return in_array($column, ['pressure_rel', 'pressure_abs'], true);
    }

    private function isWindColumn(string $column): bool
    {
        return in_array($column, ['wind_speed', 'wind_gust', 'wind_speed_avg_10m', 'wind_gust_max_daily'], true);
    }

    private function isRainColumn(string $column): bool
    {
        return str_starts_with($column, 'rain_');
    }

    private function isHumidityColumn(string $column): bool
    {
        return in_array($column, ['humidity', 'humidity_indoor', 'indoor_humidity', 'co2_humidity'], true);
    }
}
