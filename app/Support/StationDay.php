<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * The calendar day at the station.
 *
 * Readings are stored in the timezone of the server (app.timezone, UTC in the
 * Docker image). The station can be somewhere else, so a day in the database is
 * not a day at the station: around midnight readings landed on the wrong date,
 * and a dry day could take over the rain total of the day before (#193).
 *
 * Stored times stay as they are. Everything that groups, picks or shows
 * readings by day or by clock time goes through here. When both timezones are
 * the same, nothing changes.
 */
final class StationDay
{
    public static function timezone(): string
    {
        $timezone = Setting::timezone();

        try {
            new DateTimeZone($timezone);
        } catch (\Throwable) {
            return self::storageTimezone();
        }

        return $timezone;
    }

    public static function now(): Carbon
    {
        return Carbon::now(self::timezone());
    }

    /** Today at the station, as Y-m-d. */
    public static function today(): string
    {
        return self::now()->toDateString();
    }

    public static function yesterday(): string
    {
        return self::now()->startOfDay()->subDay()->toDateString();
    }

    /** The same moment on the station's clock. */
    public static function local(CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->setTimezone(self::timezone());
    }

    /** The day a moment falls on at the station, as Y-m-d. */
    public static function of(CarbonInterface $at): string
    {
        return self::local($at)->toDateString();
    }

    /**
     * First moment of the first day, and first moment after the last day, in
     * the timezone the readings are stored in. A day is 23 or 25 hours long
     * when the clock changes.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function bounds(string $firstDay, ?string $lastDay = null): array
    {
        $timezone = self::timezone();
        $start = Carbon::parse($firstDay, $timezone)->startOfDay();
        $end = Carbon::parse($lastDay ?? $firstDay, $timezone)->startOfDay()->addDay()->startOfDay();

        return [
            $start->setTimezone(self::storageTimezone()),
            $end->setTimezone(self::storageTimezone()),
        ];
    }

    /** Whole minutes since the day at the station began. */
    public static function minutesIntoDay(): int
    {
        $now = self::now();

        return (int) $now->copy()->startOfDay()->diffInMinutes($now, true);
    }

    /**
     * SQL for recorded_at on the station's clock, for readings between two
     * moments. Used to group by day or by hour in the database.
     */
    public static function localColumn(CarbonInterface $from, CarbonInterface $to, string $column = 'recorded_at'): string
    {
        $segments = self::shifts($from, $to);
        $last = array_pop($segments);

        $sql = self::shifted($column, $last['shift']);
        if ($segments === []) {
            return $sql;
        }

        // Each segment runs until the next one starts.
        $cases = '';
        $ends = array_merge(array_slice(array_column($segments, 'from'), 1), [$last['from']]);
        foreach ($segments as $i => $segment) {
            $until = Carbon::createFromTimestamp($ends[$i], self::storageTimezone())->format('Y-m-d H:i:s');
            $cases .= " WHEN {$column} < '{$until}' THEN ".self::shifted($column, $segment['shift']);
        }

        return "CASE{$cases} ELSE {$sql} END";
    }

    /** Seconds to add to a stored time to get the station's clock, at one moment. */
    public static function shiftAt(int $timestamp): int
    {
        $at = new \DateTimeImmutable('@'.$timestamp);

        return (new DateTimeZone(self::timezone()))->getOffset($at)
            - (new DateTimeZone(self::storageTimezone()))->getOffset($at);
    }

    /**
     * Seconds to add to a stored time to get the station's clock, per stretch
     * in which that number stays the same.
     *
     * @return non-empty-list<array{from: int, shift: int}>
     */
    private static function shifts(CarbonInterface $from, CarbonInterface $to): array
    {
        $station = new DateTimeZone(self::timezone());
        $storage = new DateTimeZone(self::storageTimezone());
        $start = $from->getTimestamp();
        $end = max($start, $to->getTimestamp());

        $moments = [$start];
        foreach ([$station, $storage] as $zone) {
            // Plus one second, because a change exactly at the end is left out.
            // False for a fixed offset such as "+02:00", which never changes.
            foreach ($zone->getTransitions($start, $end + 1) ?: [] as $transition) {
                $moments[] = (int) $transition['ts'];
            }
        }
        $moments = array_unique($moments);
        sort($moments);

        $segments = [];
        foreach ($moments as $moment) {
            $at = new \DateTimeImmutable('@'.$moment);
            $shift = $station->getOffset($at) - $storage->getOffset($at);
            if ($segments === [] || $segments[array_key_last($segments)]['shift'] !== $shift) {
                $segments[] = ['from' => $moment, 'shift' => $shift];
            }
        }

        return $segments;
    }

    /** SQL for a stored time moved by a number of seconds. */
    public static function shifted(string $column, int $seconds): string
    {
        if ($seconds === 0) {
            return $column;
        }

        return match (DB::connection()->getDriverName()) {
            'sqlite' => sprintf("datetime(%s, '%+d seconds')", $column, $seconds),
            'pgsql' => sprintf("(%s + interval '%d seconds')", $column, $seconds),
            default => sprintf('DATE_ADD(%s, INTERVAL %d SECOND)', $column, $seconds),
        };
    }

    /** The timezone readings are stored in. */
    public static function storageTimezone(): string
    {
        return (string) config('app.timezone', 'UTC');
    }
}
