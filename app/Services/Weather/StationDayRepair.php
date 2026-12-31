<?php

declare(strict_types=1);

namespace App\Services\Weather;

use App\Models\Setting;
use App\Services\Dashboard\DashboardPayloadService;
use App\Support\StationDay;
use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Repairs what was saved while the day of the server counted as the day at the
 * station (#193):
 *
 * 1. Readings from station files (Cumulus and the like). Their local time was
 *    stored as if it were server time.
 * 2. Day totals that were added up over the server's day.
 *
 * check() only looks. It works in short steps, because years of readings do
 * not fit in one web request, and writes a plan with the old and new values.
 * apply() carries out that plan and nothing else, and undo() turns it back.
 */
class StationDayRepair
{
    public const SETTING = 'history.station_day_repair';

    private const ROWS_PER_STEP = 5000;

    /** A file is read at most this long after the station wrote it. */
    private const FILE_AGE_SECONDS = 600;

    private const CLOCK_SKEW_SECONDS = 120;

    private const READING_FIELDS = [
        'temperature', 'humidity', 'pressure_rel', 'wind_speed', 'wind_gust', 'wind_direction',
        'rain_daily', 'rain_rate', 'uv_index', 'solar_radiation', 'solar_hours',
    ];

    public function __construct(private readonly DailySummaryCalculator $calculator) {}

    // ── state ───────────────────────────────────────────────────────────────

    /** Null on an install that never had day totals by server day. */
    public function state(): ?array
    {
        $state = Setting::getValue(self::SETTING);

        return is_array($state) && isset($state['status']) ? $state : null;
    }

    /** Whether there can be something to repair: the two clocks were not the same. */
    public function applies(): bool
    {
        $state = $this->state();
        $first = $state !== null ? DB::table('weather_readings')->min('recorded_at') : null;
        if ($first === null) {
            return false;
        }

        $from = Carbon::parse($first, StationDay::storageTimezone());

        return StationDay::localColumn($from, Carbon::now()) !== 'recorded_at';
    }

    public function needsAttention(): bool
    {
        return ($this->state()['status'] ?? null) === 'open' && $this->applies();
    }

    /** Hide the notice. The repair stays available. */
    public function dismiss(): void
    {
        $this->locked(function (): array {
            // An old tab must not hide a finished repair, or it cannot be undone.
            if (($this->state()['status'] ?? null) === 'open') {
                $this->remember(['status' => 'dismissed']);
            }

            return [];
        });
    }

    /** The finished check, when it still fits the current timezones. */
    public function plan(): ?array
    {
        $plan = $this->readPlan();

        return $plan !== null && $plan['phase'] === 'ready' ? $plan : null;
    }

    // ── check ───────────────────────────────────────────────────────────────

    /**
     * Work on the check for about $seconds. Call again until phase is "ready".
     *
     * @return array the plan so far
     */
    public function check(bool $restart, float $seconds = 5.0): array
    {
        return $this->locked(function () use ($restart, $seconds): array {
            $state = $this->state();
            if ($state === null || ! $this->applies()) {
                throw new RuntimeException('There is nothing to repair on this install.');
            }
            if ($state['status'] === 'done') {
                throw new RuntimeException('The repair has already been done.');
            }

            $plan = $restart ? null : $this->readPlan();
            $plan ??= $this->newPlan();

            $stop = microtime(true) + $seconds;
            do {
                match ($plan['phase']) {
                    'readings' => $this->checkReadings($plan),
                    'days' => $this->checkDays($plan, $stop),
                    default => null,
                };
            } while ($plan['phase'] !== 'ready' && microtime(true) < $stop);

            $this->writeJson($this->planPath(), $plan);

            return $plan;
        });
    }

    private function newPlan(): array
    {
        return [
            'phase' => 'readings',
            'station' => StationDay::timezone(),
            'storage' => StationDay::storageTimezone(),
            'last_id' => (int) DB::table('weather_readings')->max('id'),
            'before' => StationDay::today(),
            'cursor' => 0,
            'previous' => null,
            'moved' => 0,
            'ranges' => [],
            'day_cursor' => '',
            'days_total' => 0,
            'days_checked' => 0,
            'days_kept' => 0,
            'rain_changed' => 0,
            'changes' => [],
        ];
    }

    /** Percentage, for the progress bar. */
    public function progress(array $plan): int
    {
        return match ($plan['phase']) {
            'readings' => (int) floor(20 * min(1, $plan['cursor'] / max(1, $plan['last_id']))),
            'days' => 20 + (int) floor(79 * min(1, $plan['days_checked'] / max(1, $plan['days_total']))),
            default => 100,
        };
    }

    /**
     * Find readings whose time is the station's clock instead of the server's.
     *
     * They differ from the moment they were saved by exactly the difference
     * between the two clocks. When that puts them in the future there is no
     * other explanation. When it puts them in the past it could also be an old
     * upload that a cloud service kept repeating, so then the reading next to
     * it has to move along with the clock as well.
     */
    private function checkReadings(array &$plan): void
    {
        $rows = DB::table('weather_readings')
            ->where('id', '>', $plan['cursor'])
            ->where('id', '<=', $plan['last_id'])
            ->orderBy('id')
            ->limit(self::ROWS_PER_STEP)
            ->get(['id', 'recorded_at', 'created_at']);

        $utc = new DateTimeZone('UTC');
        $storage = new DateTimeZone($plan['storage']);
        $shifts = [];
        $shiftAt = static function (int $timestamp) use (&$shifts): int {
            return $shifts[intdiv($timestamp, 900)] ??= StationDay::shiftAt(intdiv($timestamp, 900) * 900);
        };

        foreach ($rows as $row) {
            $previous = $plan['previous'];
            $current = [
                'id' => (int) $row->id,
                'before_id' => $previous['id'] ?? 0,
                'recorded' => (new DateTimeImmutable((string) $row->recorded_at, $utc))->getTimestamp(),
                'created' => null,
                'shift' => null,
                'sure' => false,
            ];

            if ($row->created_at !== null) {
                $current['created'] = (new DateTimeImmutable((string) $row->created_at, $utc))->getTimestamp();
                $savedAt = (new DateTimeImmutable((string) $row->created_at, $storage))->getTimestamp();
                // Around a clock change the file can still be from before it.
                foreach ([$savedAt, $savedAt - self::FILE_AGE_SECONDS] as $moment) {
                    $shift = $shiftAt($moment);
                    $age = $current['created'] + $shift - $current['recorded'];
                    if ($shift !== 0 && $age >= -self::CLOCK_SKEW_SECONDS && $age <= self::FILE_AGE_SECONDS) {
                        $current['shift'] = $shift;
                        break;
                    }
                }
            }

            if ($previous !== null && $previous['sure'] && $previous['recorded'] === $current['recorded']
                && ! $this->isFreshReading($previous, $current)) {
                // The same file, read again after the station stopped writing it.
                $current['shift'] = $previous['shift'];
                $current['sure'] = true;
            } elseif ($current['shift'] !== null) {
                if ($previous !== null && $previous['shift'] !== null && $this->moveTogether($previous, $current)) {
                    if (! $previous['sure']) {
                        $this->addToRanges($plan, $previous);
                    }
                    $current['sure'] = true;
                } else {
                    $current['sure'] = $current['shift'] > 0;
                }
            }

            if ($current['sure']) {
                $this->addToRanges($plan, $current);
            }

            $plan['previous'] = $current;
            $plan['cursor'] = $current['id'];
        }

        if ($rows->count() < self::ROWS_PER_STEP) {
            $plan['phase'] = 'days';
            $plan['days_total'] = DB::table('daily_summaries')->whereDate('date', '<', $plan['before'])->count();
        }
    }

    /**
     * A new reading, stored the right way, that happens to have the same time
     * as the wrong one before it. That takes a gap as long as the difference
     * between the clocks. A file that is read again has no such gap.
     */
    private function isFreshReading(array $previous, array $current): bool
    {
        if ($current['created'] === null || $previous['created'] === null) {
            return false;
        }
        $age = $current['created'] - $current['recorded'];

        return $age >= -self::CLOCK_SKEW_SECONDS && $age <= self::FILE_AGE_SECONDS
            && $current['created'] - $previous['created'] > self::FILE_AGE_SECONDS;
    }

    private function moveTogether(array $previous, array $current): bool
    {
        $saved = $current['created'] - $previous['created'];
        $measured = $current['recorded'] - $previous['recorded'];

        return $saved >= 30 && $measured >= $saved / 2 && abs($saved - $measured) <= self::CLOCK_SKEW_SECONDS;
    }

    /** Readings next to each other with the same correction become one range. */
    private function addToRanges(array &$plan, array $row): void
    {
        $plan['moved']++;
        $last = array_key_last($plan['ranges']);
        if ($last !== null && $plan['ranges'][$last]['to'] === $row['before_id'] && $plan['ranges'][$last]['seconds'] === -$row['shift']) {
            $plan['ranges'][$last]['to'] = $row['id'];

            return;
        }

        $plan['ranges'][] = ['from' => $row['id'], 'to' => $row['id'], 'seconds' => -$row['shift']];
    }

    private function checkDays(array &$plan, float $stop): void
    {
        do {
            $stored = DB::table('daily_summaries')
                ->whereDate('date', '>', $plan['day_cursor'] ?: '0001-01-01')
                ->whereDate('date', '<', $plan['before'])
                ->orderBy('date')
                ->first();
            if ($stored === null) {
                $plan['phase'] = 'ready';
                $plan['checked_at'] = now()->getTimestamp();

                return;
            }

            $date = substr((string) $stored->date, 0, 10);
            $this->checkDay($plan, $date, (array) $stored);
            $plan['day_cursor'] = $date;
            $plan['days_checked']++;
        } while (microtime(true) < $stop);
    }

    private function checkDay(array &$plan, string $date, array $stored): void
    {
        [$byServer, $byStation, $uncorrected] = $this->readingsOf($date, $plan['ranges']);

        // Only touch a total that came from our own readings: adding those up
        // the old way has to give what is stored. That leaves days imported
        // from Weather Underground, or changed by hand, as they are.
        $old = $byServer->isNotEmpty() ? $this->calculator->calculate($byServer, $plan['storage']) : null;
        $madeAgain = false;
        if (($old === null || ! $this->cameFrom($old, $stored)) && $uncorrected->isNotEmpty()) {
            // Made after the upgrade, by station day, but while the readings of
            // the station file still had the wrong time.
            $old = $this->calculator->calculate($uncorrected, $plan['station']);
            $madeAgain = true;
        }
        if ($old === null || ! $this->cameFrom($old, $stored)) {
            $plan['days_kept']++;

            return;
        }

        // Readings of a few hours on either side of midnight can all belong to
        // the day next to this one.
        if ($byStation->isEmpty()) {
            if (! $this->same($old['rain_total'], $stored['rain_total'])) {
                // Corrected by hand, so not ours to remove.
                $plan['days_kept']++;

                return;
            }
            $plan['changes'][$date] = ['remove' => true, 'old' => $stored];

            return;
        }

        $new = $this->calculator->calculate($byStation, $plan['station']);
        $set = [];
        foreach ($new as $field => $value) {
            // Someone can have corrected the rain by hand. Other fields can
            // differ a little because an older version rounded in another way,
            // but not on a day that this version made.
            if (($madeAgain || $field === 'rain_total') && ! $this->same($old[$field], $stored[$field])) {
                continue;
            }
            if (! $this->same($value, $old[$field]) && ! $this->same($value, $stored[$field])) {
                $set[$field] = $value;
            }
        }

        if ($set !== []) {
            $plan['changes'][$date] = ['set' => $set, 'old' => $stored];
            $plan['rain_changed'] += array_key_exists('rain_total', $set) ? 1 : 0;
        }
    }

    /**
     * The readings of one day as the server counted it, as the station does, and
     * as the station does with the times not put right yet. The last one is empty
     * when no times are wrong.
     *
     * @return array{0: Collection, 1: Collection, 2: Collection}
     */
    private function readingsOf(string $date, array $ranges): array
    {
        $storage = StationDay::storageTimezone();
        [$start, $end] = StationDay::bounds($date);
        $serverStart = Carbon::parse($date, $storage);
        $margin = $ranges === [] ? 0 : max(array_map(static fn (array $range): int => abs($range['seconds']), $ranges));

        $rows = DB::table('weather_readings')
            ->where('recorded_at', '>=', $start->min($serverStart)->copy()->subSeconds($margin)->format('Y-m-d H:i:s'))
            ->where('recorded_at', '<', $end->max($serverStart->copy()->addDay())->copy()->addSeconds($margin)->format('Y-m-d H:i:s'))
            ->orderBy('recorded_at')
            ->get(['id', 'recorded_at', ...self::READING_FIELDS]);

        $byServer = $byStation = $uncorrected = [];
        $wrongTimes = false;
        foreach ($rows as $row) {
            foreach (self::READING_FIELDS as $field) {
                $row->{$field} = $row->{$field} !== null ? (float) $row->{$field} : null;
            }

            $onServerDay = str_starts_with((string) $row->recorded_at, $date);
            $row->recorded_at = Carbon::parse((string) $row->recorded_at, $storage);
            if ($onServerDay) {
                $byServer[] = $row;
            }
            if ($row->recorded_at >= $start && $row->recorded_at < $end) {
                $uncorrected[] = $row;
            }

            $seconds = $this->correction((int) $row->id, $ranges);
            if ($seconds !== 0) {
                $wrongTimes = true;
                $row = clone $row;
                $row->recorded_at = $row->recorded_at->copy()->addSeconds($seconds);
            }
            if ($row->recorded_at >= $start && $row->recorded_at < $end) {
                $byStation[] = $row;
            }
        }

        return [
            collect($byServer),
            collect($byStation)->sortBy(static fn ($row) => $row->recorded_at->getTimestamp())->values(),
            collect($wrongTimes ? $uncorrected : []),
        ];
    }

    private function correction(int $id, array $ranges): int
    {
        $low = 0;
        $high = count($ranges) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            if ($id < $ranges[$middle]['from']) {
                $high = $middle - 1;
            } elseif ($id > $ranges[$middle]['to']) {
                $low = $middle + 1;
            } else {
                return $ranges[$middle]['seconds'];
            }
        }

        return 0;
    }

    private function cameFrom(array $calculated, array $stored): bool
    {
        foreach (['temp_high', 'temp_low', 'temp_avg'] as $field) {
            if (($calculated[$field] === null) !== ($stored[$field] === null)
                || abs((float) $calculated[$field] - (float) $stored[$field]) > 0.06) {
                return false;
            }
        }

        return true;
    }

    /** Databases give numbers back as text or with other decimals. */
    private function same(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return is_numeric($a) && is_numeric($b) ? abs((float) $a - (float) $b) < 0.006 : (string) $a === (string) $b;
    }

    // ── apply and undo ──────────────────────────────────────────────────────

    /**
     * Carry out the plan. The old values are saved first.
     *
     * @return array{readings: int, days: int, skipped: int}
     */
    public function apply(): array
    {
        return $this->locked(function (): array {
            $plan = $this->plan();
            if ($plan === null || ($this->state()['status'] ?? 'done') === 'done') {
                throw new RuntimeException('Check your history first.');
            }

            $backup = 'backup-'.now()->format('Ymd-His').'.json';
            $this->writeJson($this->path($backup), $plan);

            $result = DB::transaction(function () use ($plan, $backup): array {
                $this->moveReadings($plan['ranges'], 1);

                $days = 0;
                $skipped = [];
                foreach ($plan['changes'] as $date => $change) {
                    // A total that changed after the check is no longer ours to replace.
                    $fields = isset($change['remove']) ? ['temp_high', 'temp_low', 'rain_total'] : array_keys($change['set']);
                    $current = DB::table('daily_summaries')->where('id', $change['old']['id'])->first();
                    if ($current === null || ! $this->hasValues((array) $current, $change['old'], $fields)) {
                        $skipped[] = (string) $date;

                        continue;
                    }

                    $query = DB::table('daily_summaries')->where('id', $change['old']['id']);
                    isset($change['remove']) ? $query->delete() : $query->update($change['set']);
                    $days++;
                }

                $result = ['readings' => $plan['moved'], 'days' => $days, 'skipped' => count($skipped)];
                $this->remember(['status' => 'done', 'backup' => $backup, 'done_at' => now()->getTimestamp(), 'result' => $result, 'skipped_days' => $skipped]);

                return $result;
            });

            File::delete($this->planPath());
            $this->forgetCaches($plan);

            return $result;
        });
    }

    /** Put back the values from before the repair. */
    public function undo(): array
    {
        return $this->locked(function (): array {
            $state = $this->state();
            $plan = ($state['status'] ?? null) === 'done' && isset($state['backup'])
                ? $this->readJson($this->path(basename($state['backup'])))
                : null;
            if ($plan === null) {
                throw new RuntimeException('There is no repair to undo.');
            }

            // Days the repair did not touch are not ours to put back.
            $changes = array_diff_key($plan['changes'], array_flip($state['skipped_days'] ?? []));

            $result = DB::transaction(function () use ($plan, $changes): array {
                $this->moveReadings($plan['ranges'], -1);

                $days = $skipped = 0;
                foreach ($changes as $date => $change) {
                    if (isset($change['remove'])) {
                        $free = DB::table('daily_summaries')->whereDate('date', $date)->doesntExist();
                        $free ? DB::table('daily_summaries')->insert($change['old']) : null;
                        $free ? $days++ : $skipped++;

                        continue;
                    }

                    $current = DB::table('daily_summaries')->where('id', $change['old']['id'])->first();
                    if ($current === null || ! $this->hasValues((array) $current, $change['set'], array_keys($change['set']))) {
                        $skipped++;

                        continue;
                    }
                    DB::table('daily_summaries')->where('id', $change['old']['id'])
                        ->update(array_intersect_key($change['old'], $change['set']));
                    $days++;
                }

                $this->remember(['status' => 'open', 'backup' => null, 'done_at' => null, 'result' => null, 'skipped_days' => null]);

                return ['readings' => $plan['moved'], 'days' => $days, 'skipped' => $skipped];
            });

            $this->forgetCaches($plan);

            return $result;
        });
    }

    private function moveReadings(array $ranges, int $direction): void
    {
        foreach ($ranges as $range) {
            DB::table('weather_readings')
                ->whereBetween('id', [$range['from'], $range['to']])
                ->update(['recorded_at' => DB::raw(StationDay::shifted('recorded_at', $direction * $range['seconds']))]);
        }
    }

    private function hasValues(array $current, array $expected, array $fields): bool
    {
        foreach ($fields as $field) {
            if (! $this->same($current[$field], $expected[$field])) {
                return false;
            }
        }

        return true;
    }

    private function forgetCaches(array $plan): void
    {
        foreach (['history.first_recorded_day', 'fire_weather_current', 'fire_weather_history_90', 'today_summary_'.$plan['station']] as $key) {
            Cache::forget($key);
        }
        foreach (array_unique(array_map(static fn ($date): string => substr((string) $date, 0, 4), array_keys($plan['changes']))) as $year) {
            Cache::forget("phenology_{$year}");
        }
        app(DashboardPayloadService::class)->forgetDashboardPayloadCaches();
    }

    // ── files and locking ───────────────────────────────────────────────────

    private function remember(array $values): void
    {
        $state = $this->state();
        if ($state !== null) {
            Setting::setValue(self::SETTING, array_merge($state, $values), 'json', 'internal');
        }
    }

    private function locked(callable $work): array
    {
        // On a slow disk this can outlast the browser's request. Finish anyway.
        // Shared hosting often switches these functions off, and calling one
        // that is off is a fatal error.
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        $lock = Cache::lock('station-day-repair', 900);
        if (! $lock->get()) {
            throw new RuntimeException('The check or repair is already running. Try again in a minute.');
        }

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    private function readPlan(): ?array
    {
        $plan = $this->readJson($this->planPath());

        return $plan !== null
            && $plan['station'] === StationDay::timezone()
            && $plan['storage'] === StationDay::storageTimezone()
                ? $plan
                : null;
    }

    private function readJson(string $path): ?array
    {
        $data = File::exists($path) ? json_decode(File::get($path), true) : null;

        return is_array($data) && isset($data['phase'], $data['ranges'], $data['changes']) ? $data : null;
    }

    private function writeJson(string $path, array $data): void
    {
        File::ensureDirectoryExists(dirname($path));
        $temporary = $path.'.tmp';
        if (File::put($temporary, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)) === false || ! File::move($temporary, $path)) {
            throw new RuntimeException('Could not write to storage/app/station-day-repair.');
        }
    }

    private function planPath(): string
    {
        return $this->path('plan.json');
    }

    private function path(string $file): string
    {
        return storage_path('app/station-day-repair/'.$file);
    }
}
