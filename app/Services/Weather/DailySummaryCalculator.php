<?php

declare(strict_types=1);

namespace App\Services\Weather;

use Illuminate\Support\Collection;

/**
 * The values of one daily summary, from the readings of that day.
 */
class DailySummaryCalculator
{
    public function __construct(private readonly SunshineHoursCalculator $sunshineHours) {}

    /**
     * @param  Collection<int, object>  $readings  at least one, each with recorded_at as a Carbon
     * @param  string  $timezone  the clock the times of the extremes are given in
     */
    public function calculate(Collection $readings, string $timezone): array
    {
        $humidityMax = $readings->max('humidity');
        $humidityMin = $readings->min('humidity');
        $humidityAvg = $readings->avg('humidity');
        $clock = static fn (string $field, mixed $value): string => $readings
            ->where($field, $value)->first()->recorded_at->copy()->setTimezone($timezone)->format('H:i:s');

        return [
            'temp_high' => $readings->max('temperature'),
            'temp_high_time' => $clock('temperature', $readings->max('temperature')),
            'temp_low' => $readings->min('temperature'),
            'temp_low_time' => $clock('temperature', $readings->min('temperature')),
            'temp_avg' => round((float) $readings->avg('temperature'), 1),
            'humidity_high' => $humidityMax !== null ? (int) $humidityMax : null,
            'humidity_low' => $humidityMin !== null ? (int) $humidityMin : null,
            'humidity_avg' => $humidityAvg !== null ? (int) round($humidityAvg) : null,
            'pressure_high' => $readings->max('pressure_rel'),
            'pressure_low' => $readings->min('pressure_rel'),
            'pressure_avg' => round((float) $readings->avg('pressure_rel'), 1),
            'wind_max' => $readings->max('wind_gust'),
            'wind_max_time' => $clock('wind_gust', $readings->max('wind_gust')),
            'wind_avg' => round((float) $readings->avg('wind_speed'), 1),
            'wind_dominant_direction' => $this->dominantDirection($readings),
            'rain_total' => $readings->max('rain_daily'),
            'rain_rate_max' => $readings->max('rain_rate'),
            'uv_max' => $readings->max('uv_index'),
            'solar_max' => $readings->max('solar_radiation'),
            'solar_hours' => $this->sunshineHours->resolveFromReadings($readings),
        ];
    }

    private function dominantDirection(Collection $readings): ?int
    {
        $directions = $readings->pluck('wind_direction')->filter(static fn ($direction) => $direction !== null);
        $sin = $directions->sum(static fn ($direction) => sin(deg2rad((float) $direction)));
        $cos = $directions->sum(static fn ($direction) => cos(deg2rad((float) $direction)));

        if (abs($sin) <= 0.000001 && abs($cos) <= 0.000001) {
            return null;
        }

        return ((int) round(fmod(rad2deg(atan2($sin, $cos)) + 360, 360))) % 360;
    }
}
