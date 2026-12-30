<?php

declare(strict_types=1);

namespace App\Services\Weather\Supplemental;

use App\Support\StationDay;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * When a feed says its values were measured.
 *
 * A file that WeeWX no longer updates can still be fetched or pushed every
 * minute, so the time of arrival says nothing about how old the values are.
 */
final class MeasuredAt
{
    private const MILLISECONDS_FROM = 100_000_000_000;

    /**
     * Null when the value holds no usable time. Text without a timezone is
     * the station's own clock. A time in the future (a clock
     * that runs ahead) counts as now, so it cannot keep old values fresh.
     */
    public static function parse(mixed $value): ?CarbonInterface
    {
        try {
            $at = match (true) {
                $value instanceof CarbonInterface => $value->copy(),
                is_numeric($value) && (float) $value > 0 => self::fromUnix((float) $value),
                is_string($value) && preg_match('/\d{4}-\d{2}-\d{2}|\d{1,2} \w{3} \d{4}/', $value) === 1 => Carbon::parse(trim($value), StationDay::timezone()),
                default => null,
            };
        } catch (\Throwable) {
            return null;
        }

        return $at?->min(now());
    }

    private static function fromUnix(float $value): CarbonInterface
    {
        $seconds = $value >= self::MILLISECONDS_FROM ? $value / 1000 : $value;

        return Carbon::createFromTimestamp((int) $seconds, config('app.timezone'));
    }
}
