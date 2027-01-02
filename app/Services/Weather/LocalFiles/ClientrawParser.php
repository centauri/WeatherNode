<?php

namespace App\Services\Weather\LocalFiles;

use App\Services\Weather\Normalization\UnitConverter;
use App\Support\StationDay;
use Carbon\Carbon;

/**
 * Weather Display writes a fixed number for a sensor that is not there: -100,
 * but 100 for the soil temperature and 255 for the soil moisture. An extra
 * temperature sensor can have -100 or 255.
 */
class ClientrawParser
{
    private const NO_SENSOR = -100.0;

    private const NO_EXTRA_TEMPERATURE = 255.0;

    private const NO_SOIL_TEMPERATURE = 100.0;

    private const NO_SOIL_MOISTURE = 255.0;

    public function parse(string $filePath): ?array
    {
        if (!is_file($filePath)) {
            return null;
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            return null;
        }

        return $this->parseContent($content);
    }

    public function parseContent(string $content): ?array
    {
        $parts = preg_split('/\s+/', trim($content));
        if (!$parts || count($parts) < 142) {
            return null;
        }

        $recordedAt = $this->parseTimestamp($parts) ?? now();

        $data = [
            'recorded_at' => $recordedAt,
            'temperature' => $this->getFloat($parts, 4),
            'humidity' => $this->getFloat($parts, 5),
            'dew_point' => $this->getFloat($parts, 72),
            'heat_index' => $this->getFloat($parts, 112),
            'wind_chill' => $this->getFloat($parts, 44),
            'wet_bulb' => $this->getFloat($parts, 159),
            'temperature_indoor' => $this->getFloat($parts, 12),
            'humidity_indoor' => $this->getFloat($parts, 13),
            'indoor_temperature' => $this->getFloat($parts, 12),
            'indoor_humidity' => $this->getFloat($parts, 13),
            'pressure_rel' => $this->getFloat($parts, 6),
            'wind_speed' => UnitConverter::knotsToKmh($this->getFloat($parts, 2)),
            'wind_gust' => UnitConverter::knotsToKmh($this->getFloat($parts, 133)),
            'wind_direction' => $this->getInt($parts, 3),
            'wind_speed_avg_10m' => UnitConverter::knotsToKmh($this->getFloat($parts, 158)),
            // Older versions have no field 176, and an average without a stated period in 117.
            'wind_direction_avg_10m' => $this->getInt($parts, 176) ?? $this->getInt($parts, 117),
            'wind_gust_max_daily' => UnitConverter::knotsToKmh($this->getFloat($parts, 71)),
            'rain_rate' => $this->getFloat($parts, 10) !== null ? $this->getFloat($parts, 10) * 60 : null,
            'rain_daily' => $this->getFloat($parts, 7),
            'rain_monthly' => $this->getFloat($parts, 8),
            'rain_yearly' => $this->getFloat($parts, 9),
            'uv_index' => $this->getFloat($parts, 79),
            'solar_radiation' => $this->getFloat($parts, 127),
            'temp_1' => $this->getExtraTemperature($parts, 20),
            'temp_2' => $this->getExtraTemperature($parts, 21),
            'temp_3' => $this->getExtraTemperature($parts, 22),
            'humidity_1' => $this->getFloat($parts, 26),
            'humidity_2' => $this->getFloat($parts, 27),
            'humidity_3' => $this->getFloat($parts, 28),
        ];

        $soilTemp = $this->getFloat($parts, 14);
        if ($soilTemp !== null && $soilTemp != 0.0 && $soilTemp < self::NO_SOIL_TEMPERATURE) {
            $data['soil_temp_1'] = $soilTemp;
        }

        $soilMoisture = $this->getFloat($parts, 157);
        if ($soilMoisture !== null && $soilMoisture < self::NO_SOIL_MOISTURE) {
            $data['soil_moisture_1'] = $soilMoisture;
        }

        $leafWetness = $this->getFloat($parts, 156);
        if ($leafWetness !== null) {
            $data['leaf_wetness_1'] = $leafWetness;
        }

        if ($data['solar_radiation'] !== null) {
            $data['lux'] = (int) round($data['solar_radiation'] * 126.7);
        }

        return array_filter($data, static fn ($value) => $value !== null);
    }

    /** The file holds the station's own clock, without a timezone. */
    private function parseTimestamp(array $parts): ?Carbon
    {
        $hour = $this->getInt($parts, 29);
        $minute = $this->getInt($parts, 30);
        $second = $this->getInt($parts, 31);
        $month = $this->getInt($parts, 36);
        $day = $this->getInt($parts, 35);
        $year = $this->getInt($parts, 141);

        if ($hour === null || $minute === null || $second === null || $month === null || $day === null || $year === null) {
            return null;
        }

        return Carbon::create($year, $month, $day, $hour, $minute, $second, StationDay::timezone());
    }

    private function getFloat(array $parts, int $index): ?float
    {
        if (!array_key_exists($index, $parts)) {
            return null;
        }

        // Other programs write a text such as "--" for a missing value.
        $value = str_replace(',', '.', trim((string) $parts[$index]));
        if (!is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return $number <= self::NO_SENSOR ? null : $number;
    }

    private function getExtraTemperature(array $parts, int $index): ?float
    {
        $value = $this->getFloat($parts, $index);

        return $value !== null && $value < self::NO_EXTRA_TEMPERATURE ? $value : null;
    }

    private function getInt(array $parts, int $index): ?int
    {
        $value = $this->getFloat($parts, $index);
        return $value === null ? null : (int) round($value);
    }
}
