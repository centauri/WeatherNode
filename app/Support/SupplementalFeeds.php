<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;
use App\Models\WeatherReading;
use Illuminate\Support\Str;

/**
 * Additional Sensor Feeds that stage readings beside the primary live source.
 *
 * Stored as sensors.supplemental_feeds (JSON). Each feed can map discovered
 * fields into empty primary columns, free extra-sensor channels, or the
 * More Sensors card without creating separate station rows.
 */
final class SupplementalFeeds
{
    public const SETTING = 'sensors.supplemental_feeds';

    public const DESTINATION_PRIMARY_FILL = 'primary_fill';

    public const DESTINATION_CHANNEL = 'channel';

    public const DESTINATION_MORE = 'more_sensors';

    public const TYPE_JSON_PUSH = 'json_push';

    public const TYPE_JSON_PULL = 'json_pull';

    public const TYPE_LOCAL_FILE = 'local_file';

    public const TYPE_WU_PUSH = 'wu_push';

    public const TYPE_ECOWITT_PUSH = 'ecowitt_push';

    /** @var list<string> */
    public const CLOUD_TYPES = ['netatmo', 'AWapi', 'wf', 'wu', 'DWL', 'DWL_v2api', 'wll_local', 'ecowittAPI'];

    /** @var list<string> */
    public const LOCAL_FILE_FORMATS = ['weewx', 'cumulus', 'weathercat', 'meteohub', 'wswin', 'weatherlink', 'wifilogger', 'MB_rt', 'wd'];

    /**
     * Primary columns that a supplemental feed may fill when the primary
     * reading left them null.
     *
     * @var array<string, array{label: string, kind: string, unit: string}>
     */
    public const PRIMARY_FILLABLE = [
        'temperature' => ['label' => 'Outdoor temperature', 'kind' => 'temp', 'unit' => '°C'],
        'humidity' => ['label' => 'Outdoor humidity', 'kind' => 'humidity', 'unit' => '%'],
        'temperature_indoor' => ['label' => 'Indoor temperature', 'kind' => 'temp', 'unit' => '°C'],
        'humidity_indoor' => ['label' => 'Indoor humidity', 'kind' => 'humidity', 'unit' => '%'],
        'dew_point' => ['label' => 'Dew point', 'kind' => 'temp', 'unit' => '°C'],
        'pressure_rel' => ['label' => 'Relative pressure', 'kind' => 'pressure', 'unit' => 'hPa'],
        'pressure_abs' => ['label' => 'Absolute pressure', 'kind' => 'pressure', 'unit' => 'hPa'],
        'wind_speed' => ['label' => 'Wind speed', 'kind' => 'wind', 'unit' => 'km/h'],
        'wind_gust' => ['label' => 'Wind gust', 'kind' => 'wind', 'unit' => 'km/h'],
        'wind_direction' => ['label' => 'Wind direction', 'kind' => 'number', 'unit' => '°'],
        'wind_speed_avg_10m' => ['label' => 'Wind speed (10m avg)', 'kind' => 'wind', 'unit' => 'km/h'],
        'wind_direction_avg_10m' => ['label' => 'Wind direction (10m avg)', 'kind' => 'number', 'unit' => '°'],
        'rain_rate' => ['label' => 'Rain rate', 'kind' => 'rain', 'unit' => 'mm'],
        'rain_hourly' => ['label' => 'Rain hourly', 'kind' => 'rain', 'unit' => 'mm'],
        'rain_daily' => ['label' => 'Rain daily', 'kind' => 'rain', 'unit' => 'mm'],
        'rain_weekly' => ['label' => 'Rain weekly', 'kind' => 'rain', 'unit' => 'mm'],
        'rain_monthly' => ['label' => 'Rain monthly', 'kind' => 'rain', 'unit' => 'mm'],
        'rain_yearly' => ['label' => 'Rain yearly', 'kind' => 'rain', 'unit' => 'mm'],
        'uv_index' => ['label' => 'UV index', 'kind' => 'number', 'unit' => ''],
        'solar_radiation' => ['label' => 'Solar radiation', 'kind' => 'number', 'unit' => 'W/m²'],
        'lux' => ['label' => 'Lux', 'kind' => 'number', 'unit' => 'lx'],
        'water_temperature' => ['label' => 'Water temperature', 'kind' => 'temp', 'unit' => '°C'],
        'co2' => ['label' => 'CO2', 'kind' => 'number', 'unit' => 'ppm'],
        'pm10' => ['label' => 'PM10', 'kind' => 'number', 'unit' => 'µg/m³'],
    ];

    /**
     * Channel families that map into temp_N / humidity_N / soil_* etc.
     *
     * @var array<string, array{prefix: string, max: int, kind: string, unit: string, label: string}>
     */
    public const CHANNEL_FAMILIES = [
        'temp' => ['prefix' => 'temp_', 'max' => 8, 'kind' => 'temp', 'unit' => '°C', 'label' => 'Extra temperature'],
        'humidity' => ['prefix' => 'humidity_', 'max' => 8, 'kind' => 'humidity', 'unit' => '%', 'label' => 'Extra humidity'],
        'soil_moisture' => ['prefix' => 'soil_moisture_', 'max' => 8, 'kind' => 'number', 'unit' => '%', 'label' => 'Soil moisture'],
        'soil_temp' => ['prefix' => 'soil_temp_', 'max' => 8, 'kind' => 'temp', 'unit' => '°C', 'label' => 'Soil temperature'],
        'pm25' => ['prefix' => 'pm25_ch', 'max' => 4, 'kind' => 'number', 'unit' => 'µg/m³', 'label' => 'PM2.5'],
        'leaf_wetness' => ['prefix' => 'leaf_wetness_', 'max' => 8, 'kind' => 'number', 'unit' => '%', 'label' => 'Leaf wetness'],
        'leak' => ['prefix' => 'leak_ch', 'max' => 4, 'kind' => 'state', 'unit' => '', 'label' => 'Leak'],
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $feeds = Setting::getValue(self::SETTING, []);
        if (! is_array($feeds)) {
            return [];
        }

        $normalized = [];
        foreach ($feeds as $feed) {
            if (! is_array($feed) || empty($feed['id'])) {
                continue;
            }
            $normalized[] = self::normalizeFeed($feed);
        }

        return $normalized;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function enabled(): array
    {
        return array_values(array_filter(self::all(), static fn (array $feed): bool => (bool) ($feed['enabled'] ?? false)));
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function find(string $id): ?array
    {
        foreach (self::all() as $feed) {
            if (($feed['id'] ?? '') === $id) {
                return $feed;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $feed
     */
    public static function save(array $feed): array
    {
        $feed = self::normalizeFeed($feed);
        $feeds = self::all();
        $found = false;
        foreach ($feeds as $index => $existing) {
            if (($existing['id'] ?? '') === $feed['id']) {
                $feeds[$index] = $feed;
                $found = true;
                break;
            }
        }
        if (! $found) {
            $feeds[] = $feed;
        }

        Setting::setValue(self::SETTING, array_values($feeds), 'json', 'sensors');

        return $feed;
    }

    public static function delete(string $id): bool
    {
        $feeds = self::all();
        $remaining = array_values(array_filter(
            $feeds,
            static fn (array $feed): bool => ($feed['id'] ?? '') !== $id
        ));

        if (count($remaining) === count($feeds)) {
            return false;
        }

        Setting::setValue(self::SETTING, $remaining, 'json', 'sensors');

        return true;
    }

    public static function makeId(): string
    {
        return Str::lower(Str::random(12));
    }

    public static function makeToken(): string
    {
        return Str::random(40);
    }

    /**
     * Default staleness window for a feed type.
     */
    public static function defaultStaleMinutes(string $type): int
    {
        return in_array($type, self::CLOUD_TYPES, true) ? 30 : 15;
    }

    /**
     * @return array<string, array{label: string, available: bool}>
     */
    public static function primaryOccupancy(?WeatherReading $reading = null): array
    {
        $reading ??= WeatherReading::mostRecent();
        $out = [];
        foreach (self::PRIMARY_FILLABLE as $column => $meta) {
            $out[$column] = [
                'label' => __($meta['label']),
                'available' => $reading === null || $reading->{$column} === null,
                'kind' => $meta['kind'],
                'unit' => $meta['unit'],
            ];
        }

        return $out;
    }

    /**
     * @return array<string, array{label: string, free: list<int>, occupied: list<int>}>
     */
    public static function channelOccupancy(?WeatherReading $reading = null): array
    {
        $reading ??= WeatherReading::mostRecent();
        $out = [];

        foreach (self::CHANNEL_FAMILIES as $family => $meta) {
            $free = [];
            $occupied = [];
            for ($i = 1; $i <= $meta['max']; $i++) {
                $column = $meta['prefix'].$i;
                $value = $reading?->{$column};
                if ($value === null) {
                    $free[] = $i;
                } else {
                    $occupied[] = $i;
                }
            }
            $out[$family] = [
                'label' => __($meta['label']),
                'prefix' => $meta['prefix'],
                'kind' => $meta['kind'],
                'unit' => $meta['unit'],
                'max' => $meta['max'],
                'free' => $free,
                'occupied' => $occupied,
            ];
        }

        return $out;
    }

    /**
     * Suggest a destination for a discovered source field.
     *
     * @param  array<string, mixed>  $occupancy
     * @param  array<string, mixed>  $channels
     * @return array{destination: string, target: string|null, kind: string, unit: string, label: string}
     */
    public static function suggestDestination(
        string $sourceField,
        mixed $value,
        array $occupancy,
        array $channels,
    ): array {
        $field = self::normalizeFieldName($sourceField);
        $kindMeta = self::inferKind($field, $value);

        if (isset(self::PRIMARY_FILLABLE[$field])) {
            $meta = self::PRIMARY_FILLABLE[$field];
            if (($occupancy[$field]['available'] ?? false) === true) {
                return [
                    'destination' => self::DESTINATION_PRIMARY_FILL,
                    'target' => $field,
                    'kind' => $meta['kind'],
                    'unit' => $meta['unit'],
                    'label' => __($meta['label']),
                ];
            }

            return [
                'destination' => self::DESTINATION_MORE,
                'target' => null,
                'kind' => $meta['kind'],
                'unit' => $meta['unit'],
                'label' => __($meta['label']),
            ];
        }

        foreach (self::CHANNEL_FAMILIES as $family => $meta) {
            if (! self::fieldMatchesFamily($field, $family, $meta['prefix'])) {
                continue;
            }

            $channel = self::channelFromField($field, $meta['prefix']);
            $free = $channels[$family]['free'] ?? [];
            if ($channel !== null && in_array($channel, $free, true)) {
                return [
                    'destination' => self::DESTINATION_CHANNEL,
                    'target' => $meta['prefix'].$channel,
                    'kind' => $meta['kind'],
                    'unit' => $meta['unit'],
                    'label' => __($meta['label']).' '.$channel,
                ];
            }

            if ($free !== []) {
                $next = $free[0];

                return [
                    'destination' => self::DESTINATION_CHANNEL,
                    'target' => $meta['prefix'].$next,
                    'kind' => $meta['kind'],
                    'unit' => $meta['unit'],
                    'label' => __($meta['label']).' '.$next,
                ];
            }

            return [
                'destination' => self::DESTINATION_MORE,
                'target' => null,
                'kind' => $meta['kind'],
                'unit' => $meta['unit'],
                'label' => __($meta['label']),
            ];
        }

        return [
            'destination' => self::DESTINATION_MORE,
            'target' => null,
            'kind' => $kindMeta['kind'],
            'unit' => $kindMeta['unit'],
            'label' => Str::headline(str_replace(['.', '_'], ' ', $sourceField)),
        ];
    }

    /**
     * Labels from supplemental channel mappings, keyed by weather_readings column.
     *
     * @return array<string, string>
     */
    public static function channelLabels(): array
    {
        $labels = [];
        foreach (self::enabled() as $feed) {
            foreach ($feed['mappings'] ?? [] as $mapping) {
                if (($mapping['destination'] ?? '') !== self::DESTINATION_CHANNEL) {
                    continue;
                }
                $target = (string) ($mapping['target'] ?? '');
                $label = trim((string) ($mapping['label'] ?? ''));
                if ($target === '' || $label === '') {
                    continue;
                }
                $labels[$target] = $label;
            }
        }

        return $labels;
    }

    /**
     * @param  array<string, mixed>  $feed
     * @return array<string, mixed>
     */
    public static function normalizeFeed(array $feed): array
    {
        $type = (string) ($feed['type'] ?? self::TYPE_JSON_PUSH);
        $config = is_array($feed['config'] ?? null) ? $feed['config'] : [];
        $mappings = [];
        foreach ($feed['mappings'] ?? [] as $mapping) {
            if (! is_array($mapping) || empty($mapping['source_field'])) {
                continue;
            }
            $mappings[] = [
                'enabled' => (bool) ($mapping['enabled'] ?? true),
                'source_field' => (string) $mapping['source_field'],
                'destination' => (string) ($mapping['destination'] ?? self::DESTINATION_MORE),
                'target' => isset($mapping['target']) && $mapping['target'] !== '' ? (string) $mapping['target'] : null,
                'label' => trim((string) ($mapping['label'] ?? '')),
                'kind' => (string) ($mapping['kind'] ?? 'number'),
                'unit' => (string) ($mapping['unit'] ?? ''),
            ];
        }

        return [
            'id' => (string) ($feed['id'] ?? self::makeId()),
            'name' => trim((string) ($feed['name'] ?? 'Additional feed')) ?: 'Additional feed',
            'enabled' => (bool) ($feed['enabled'] ?? true),
            'type' => $type,
            'config' => $config,
            'stale_minutes' => max(1, (int) ($feed['stale_minutes'] ?? self::defaultStaleMinutes($type))),
            'mappings' => $mappings,
        ];
    }

    /**
     * @return array{kind: string, unit: string}
     */
    private static function inferKind(string $field, mixed $value): array
    {
        $lower = strtolower($field);
        if (str_contains($lower, 'temp') || str_contains($lower, 'dew') || str_contains($lower, 'chill') || str_contains($lower, 'heat')) {
            return ['kind' => 'temp', 'unit' => '°C'];
        }
        if (str_contains($lower, 'humid')) {
            return ['kind' => 'humidity', 'unit' => '%'];
        }
        if (str_contains($lower, 'pressure') || str_contains($lower, 'barom')) {
            return ['kind' => 'pressure', 'unit' => 'hPa'];
        }
        if (str_contains($lower, 'wind') && ! str_contains($lower, 'dir')) {
            return ['kind' => 'wind', 'unit' => 'km/h'];
        }
        if (str_contains($lower, 'rain')) {
            return ['kind' => 'rain', 'unit' => 'mm'];
        }
        if (is_bool($value) || in_array(strtolower((string) $value), ['wet', 'dry', 'true', 'false'], true)) {
            return ['kind' => 'state', 'unit' => ''];
        }

        return ['kind' => 'number', 'unit' => ''];
    }

    private static function normalizeFieldName(string $field): string
    {
        $aliases = [
            'outtemp' => 'temperature',
            'tempf' => 'temperature',
            'temp_c' => 'temperature',
            'temp' => 'temperature',
            'outhumidity' => 'humidity',
            'humidity_out' => 'humidity',
            'indoortemp' => 'temperature_indoor',
            'tempin' => 'temperature_indoor',
            'indoortempf' => 'temperature_indoor',
            'indoorhumidity' => 'humidity_indoor',
            'humidityin' => 'humidity_indoor',
            'barometer' => 'pressure_rel',
            'pressure' => 'pressure_rel',
            'baromin' => 'pressure_rel',
            'windspeed' => 'wind_speed',
            'windspeedmph' => 'wind_speed',
            'windgust' => 'wind_gust',
            'windgustmph' => 'wind_gust',
            'winddir' => 'wind_direction',
            'rainrate' => 'rain_rate',
            'dailyrain' => 'rain_daily',
            'uv' => 'uv_index',
            'solarradiation' => 'solar_radiation',
        ];

        $key = strtolower(str_replace(['.', '-'], '_', $field));

        return $aliases[$key] ?? $key;
    }

    /**
     * @param  array{prefix: string, max: int, kind: string, unit: string, label: string}  $meta
     */
    private static function fieldMatchesFamily(string $field, string $family, string $prefix): bool
    {
        if (str_starts_with($field, $prefix)) {
            return true;
        }

        return match ($family) {
            'temp' => (bool) preg_match('/^(extra)?temp(_?\d+|f\d+|\d+)$/', $field),
            'humidity' => (bool) preg_match('/^(extra)?humid(ity)?(_?\d+|\d+)$/', $field),
            'soil_moisture' => str_contains($field, 'soil') && str_contains($field, 'moist'),
            'soil_temp' => str_contains($field, 'soil') && str_contains($field, 'temp'),
            'pm25' => str_contains($field, 'pm25') || str_contains($field, 'pm2_5'),
            'leaf_wetness' => str_contains($field, 'leaf'),
            'leak' => str_contains($field, 'leak'),
            default => false,
        };
    }

    private static function channelFromField(string $field, string $prefix): ?int
    {
        if (str_starts_with($field, $prefix) && preg_match('/(\d+)$/', $field, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/(\d+)$/', $field, $m)) {
            return (int) $m[1];
        }

        return null;
    }
}
