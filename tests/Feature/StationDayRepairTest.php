<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DailySummary;
use App\Models\Setting;
use App\Models\User;
use App\Services\Weather\DailySummaryCalculator;
use App\Services\Weather\StationDayRepair;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** #193, part 2: repair what was saved while the server's day was used. */
class StationDayRepairTest extends TestCase
{
    use RefreshDatabase;

    private string $phpTimezone;

    private string $realStorage;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->phpTimezone = date_default_timezone_get();
        $this->server('UTC');

        // The plan and the backup go here instead of the real storage folder.
        $this->realStorage = storage_path();
        $this->storage = sys_get_temp_dir().'/station-day-repair-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->storage.'/framework/views');
        File::ensureDirectoryExists($this->storage.'/logs');
        $this->app->useStoragePath($this->storage);

        Setting::setValue(StationDayRepair::SETTING, ['status' => 'open'], 'json', 'internal');
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->phpTimezone);
        $this->app->useStoragePath($this->realStorage);
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function server(string $timezone): void
    {
        config(['app.timezone' => $timezone]);
        date_default_timezone_set($timezone);
    }

    private function station(string $timezone): void
    {
        Setting::setValue('station.timezone', $timezone, 'string', 'station');
    }

    private function repair(): StationDayRepair
    {
        return app(StationDayRepair::class);
    }

    /** @param string $recorded as stored, @param string|null $created as stored */
    private function row(string $recorded, ?string $created = null, array $values = []): int
    {
        return (int) DB::table('weather_readings')->insertGetId($values + [
            'recorded_at' => $recorded, 'created_at' => $created ?? $recorded, 'updated_at' => $created ?? $recorded,
            'temperature' => 10.0, 'humidity' => 80, 'pressure_rel' => 1013.0, 'wind_speed' => 5.0,
            'wind_gust' => 9.0, 'wind_direction' => 180, 'rain_daily' => 0.0, 'rain_rate' => 0.0,
        ]);
    }

    /**
     * Readings of an ordinary live source, every 30 minutes. It rains 5 mm on
     * the first day, and the counter of the station starts again at midnight.
     */
    private function live(string $timezone, string $firstDay, int $days, ?string $storage = null): void
    {
        $storage ??= config('app.timezone');
        $at = Carbon::parse($firstDay, $timezone);
        $end = $at->copy()->addDays($days);
        for (; $at < $end; $at = $at->copy()->addMinutes(30)) {
            $local = $at->copy()->setTimezone($timezone);
            $this->row($at->copy()->setTimezone($storage)->format('Y-m-d H:i:s'), null, [
                'temperature' => 10 + $local->hour / 2 + $local->day / 10,
                'rain_daily' => $local->toDateString() === $firstDay && $local->hour >= 12 ? 5.0 : 0.0,
            ]);
        }
    }

    /** The totals as the old version made them: by the date in the database. */
    private function oldSummaries(): void
    {
        $byDay = DB::table('weather_readings')->orderBy('recorded_at')->get()
            ->each(fn ($row) => $row->recorded_at = Carbon::parse($row->recorded_at))
            ->groupBy(fn ($row) => $row->recorded_at->toDateString());
        foreach ($byDay as $date => $rows) {
            DailySummary::create(['date' => $date] + app(DailySummaryCalculator::class)->calculate($rows, config('app.timezone')));
        }
    }

    private function rain(string $date): ?float
    {
        $value = DB::table('daily_summaries')->whereDate('date', $date)->value('rain_total');

        return $value === null ? null : (float) $value;
    }

    private function everything(): array
    {
        return [
            DB::table('weather_readings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('daily_summaries')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    private function check(): array
    {
        $plan = $this->repair()->check(true, 0);
        for ($i = 0; $plan['phase'] !== 'ready'; $i++) {
            $this->assertLessThan(500, $i, 'the check does not finish');
            $plan = $this->repair()->check(false, 0);
        }

        return $plan;
    }

    public function test_rain_that_was_counted_twice_goes_back_to_one_day(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 5);
        $this->oldSummaries();
        $this->assertSame(5.0, $this->rain('2026-07-02'), 'the old version counted it again');

        $before = $this->everything();
        $plan = $this->check();
        $this->assertSame($before, $this->everything(), 'the check changes nothing');
        $this->assertSame(0, $plan['moved']);
        $this->assertSame(1, $plan['rain_changed']);

        $this->repair()->apply();

        $this->assertSame(5.0, $this->rain('2026-07-01'));
        $this->assertSame(0.0, $this->rain('2026-07-02'));
        $summary = DailySummary::whereDate('date', '2026-07-03')->first();
        $this->assertStringStartsWith('23:00', (string) $summary->getRawOriginal('temp_high_time'));
        $this->assertStringStartsWith('00:00', (string) $summary->getRawOriginal('temp_low_time'));
        // Only existed because the evening of 5 July was 6 July on the server.
        $this->assertNull(DailySummary::whereDate('date', '2026-07-06')->first());
        $this->assertSame($before[0], $this->everything()[0], 'readings that were right stay as they are');
    }

    public function test_every_repaired_day_is_the_same_as_a_newly_made_summary(): void
    {
        foreach (['Europe/Amsterdam' => '2026-10-23', 'America/Chicago' => '2026-10-30', 'Asia/Kolkata' => '2026-07-01'] as $timezone => $firstDay) {
            DB::table('weather_readings')->delete();
            DB::table('daily_summaries')->delete();
            Setting::setValue(StationDayRepair::SETTING, ['status' => 'open'], 'json', 'internal');
            $this->travelTo('2026-12-01 12:00:00');
            $this->station($timezone);
            $this->live($timezone, $firstDay, 5);
            $this->oldSummaries();
            $this->check();
            $this->repair()->apply();

            $repaired = $this->everything()[1];
            $strip = fn (array $rows) => array_map(fn ($r) => array_diff_key($r, ['updated_at' => 1, 'created_at' => 1]), $rows);
            for ($i = 0; $i < 5; $i++) {
                $this->artisan('weather:summarize', ['date' => Carbon::parse($firstDay)->addDays($i)->toDateString()]);
            }
            $this->assertEquals($strip($repaired), $strip($this->everything()[1]), $timezone);
        }
    }

    public function test_undo_puts_everything_back_exactly(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 4);
        $this->fileReadings('America/Chicago', '2026-07-05 08:00', 20);
        $this->oldSummaries();
        $before = $this->everything();

        $this->check();
        $this->repair()->apply();
        $this->assertNotEquals($before, $this->everything());
        $this->assertFalse($this->repair()->needsAttention());

        $this->repair()->undo();
        $this->assertEquals($before, $this->everything());
        $this->assertTrue($this->repair()->needsAttention());

        // And it can be done again.
        $this->check();
        $this->repair()->apply();
        $this->assertSame(0.0, $this->rain('2026-07-02'));
    }

    /** What the old version stored for a station file, saved a little later. */
    private function fileReadings(string $timezone, string $start, int $count, int $stepMinutes = 5): array
    {
        $ids = [];
        $at = Carbon::parse($start, $timezone);
        for ($i = 0; $i < $count; $i++, $at = $at->copy()->addMinutes($stepMinutes)) {
            $saved = $at->copy()->addSeconds(20)->setTimezone(config('app.timezone'));
            $ids[] = $this->row($at->copy()->setTimezone($timezone)->format('Y-m-d H:i:s'), $saved->format('Y-m-d H:i:s'));
        }

        return $ids;
    }

    public function test_times_from_a_station_file_are_put_right_on_both_sides_of_utc(): void
    {
        $this->travelTo('2026-12-01 12:00:00');
        foreach (['Europe/Amsterdam', 'America/Chicago', 'Australia/Sydney', 'Asia/Kolkata'] as $timezone) {
            DB::table('weather_readings')->delete();
            $this->station($timezone);
            Setting::setValue(StationDayRepair::SETTING, ['status' => 'open'], 'json', 'internal');
            $this->fileReadings($timezone, '2026-07-01 22:00', 60);

            $this->assertSame(60, $this->check()['moved'], $timezone);
            $this->repair()->apply();

            foreach (DB::table('weather_readings')->get() as $row) {
                $this->assertSame(20.0, Carbon::parse($row->recorded_at)->diffInSeconds(Carbon::parse($row->created_at)), $timezone);
            }
        }
    }

    public function test_station_file_times_are_right_through_both_clock_changes(): void
    {
        $this->travelTo('2026-12-01 12:00:00');
        $this->station('Europe/Amsterdam');
        $this->fileReadings('Europe/Amsterdam', '2026-03-29 00:30', 60);
        $this->fileReadings('Europe/Amsterdam', '2026-10-25 00:30', 60);

        $plan = $this->check();
        $this->assertSame(120, $plan['moved']);
        // Winter, summer (the last of March and the first of October follow each other), winter.
        $this->assertCount(3, $plan['ranges']);
        $this->repair()->apply();

        foreach (DB::table('weather_readings')->get() as $row) {
            $this->assertSame(20.0, Carbon::parse($row->recorded_at)->diffInSeconds(Carbon::parse($row->created_at)), $row->created_at);
        }
    }

    public function test_a_file_that_was_read_again_after_the_station_stopped_is_put_right_too(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('Europe/Amsterdam');
        $this->fileReadings('Europe/Amsterdam', '2026-07-01 10:00', 3);
        $this->row('2026-07-01 10:10:00', '2026-07-01 08:40:00');
        $this->row('2026-07-01 10:10:00', '2026-07-01 11:40:00');

        $this->assertSame(5, $this->check()['moved']);
        $this->repair()->apply();
        $this->assertSame('2026-07-01 08:10:00', DB::table('weather_readings')->orderByDesc('id')->value('recorded_at'));
    }

    public function test_readings_with_a_right_time_are_never_moved(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 2);
        // Gap filled from the Ecowitt cloud: saved time is the measured time.
        $this->row('2026-07-03 10:00:00', '2026-07-03 10:00:00');
        // Import in one go, one of which is exactly five hours old.
        foreach (['04:50:00', '04:55:00', '05:00:00', '05:05:00'] as $time) {
            $this->row("2026-07-04 {$time}", '2026-07-04 10:00:00');
        }
        // A cloud service that kept repeating its last upload passes the five hours too.
        for ($minutes = 0; $minutes < 720; $minutes += 5) {
            $this->row('2026-07-05 05:00:00', Carbon::parse('2026-07-05 05:00:00')->addMinutes($minutes)->format('Y-m-d H:i:s'));
        }

        $this->assertSame(0, $this->check()['moved']);
    }

    public function test_file_station_totals_were_right_and_stay_the_same(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('Europe/Amsterdam');
        $this->fileReadings('Europe/Amsterdam', '2026-07-01 00:00', 96, 30);
        $this->oldSummaries();
        $before = $this->everything()[1];

        $plan = $this->check();
        $this->assertSame(96, $plan['moved']);
        $this->assertSame([], $plan['changes']);
        $this->repair()->apply();
        $this->assertSame($before, $this->everything()[1]);
    }

    public function test_a_file_station_day_made_again_between_the_upgrade_and_the_repair_is_put_right(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        foreach (['America/Chicago', 'Europe/Amsterdam'] as $timezone) {
            DB::table('weather_readings')->delete();
            DB::table('daily_summaries')->delete();
            Setting::setValue(StationDayRepair::SETTING, ['status' => 'open'], 'json', 'internal');
            $this->station($timezone);
            $ids = $this->fileReadings($timezone, '2026-07-01 00:00', 144, 30);
            foreach ($ids as $i => $id) {
                DB::table('weather_readings')->where('id', $id)->update(['temperature' => 10 + $i / 10, 'rain_daily' => intdiv($i, 48)]);
            }
            $this->oldSummaries();
            $right = DailySummary::whereDate('date', '2026-07-02')->first()->only(['temp_high', 'temp_low', 'temp_avg', 'rain_total', 'temp_high_time']);

            // The new version, while the times are still wrong.
            $this->artisan('weather:summarize', ['date' => '2026-07-02']);
            $this->assertNotEquals($right['temp_low'].$right['temp_high'], DailySummary::whereDate('date', '2026-07-02')->first()->temp_low.DailySummary::whereDate('date', '2026-07-02')->first()->temp_high);

            $this->assertSame(0, $this->check()['days_kept'], $timezone);
            $this->repair()->apply();
            $this->assertEquals($right, DailySummary::whereDate('date', '2026-07-02')->first()->only(array_keys($right)), $timezone);
        }
    }

    public function test_rain_that_was_corrected_by_hand_is_kept(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');

        // A day the old version made.
        $this->live('America/Chicago', '2026-07-01', 3);
        // Days of a station file, made again after the upgrade.
        foreach ($this->fileReadings('America/Chicago', '2026-07-05 00:00', 144, 30) as $i => $id) {
            DB::table('weather_readings')->where('id', $id)->update(['temperature' => 10 + $i / 10, 'rain_daily' => intdiv($i, 48)]);
        }
        $this->oldSummaries();
        $this->artisan('weather:summarize', ['date' => '2026-07-06']);
        DB::table('daily_summaries')->whereDate('date', '2026-07-02')->update(['rain_total' => 3.3]);
        DB::table('daily_summaries')->whereDate('date', '2026-07-06')->update(['rain_total' => 7]);

        $this->check();
        $this->repair()->apply();

        $this->assertSame(3.3, $this->rain('2026-07-02'));
        $this->assertSame(7.0, $this->rain('2026-07-06'));
        $this->assertEquals(14.8, DailySummary::whereDate('date', '2026-07-06')->first()->temp_low);
    }

    public function test_a_day_without_readings_stays_when_its_rain_was_corrected_by_hand(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 3);
        // Two readings of a station file that turn out to be from the next day.
        $this->fileReadings('America/Chicago', '2026-07-07 03:00', 2, 30);
        $this->oldSummaries();
        $this->artisan('weather:summarize', ['date' => '2026-07-06']);
        DB::table('daily_summaries')->whereDate('date', '2026-07-04')->update(['rain_total' => 7]);
        DB::table('daily_summaries')->whereDate('date', '2026-07-06')->update(['rain_total' => 8]);

        $this->assertSame(2, $this->check()['days_kept']);
        $this->repair()->apply();

        $this->assertSame(7.0, $this->rain('2026-07-04'));
        $this->assertSame(8.0, $this->rain('2026-07-06'));
    }

    public function test_days_from_another_source_are_kept(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 5);
        $this->oldSummaries();
        DB::table('daily_summaries')->whereDate('date', '2026-07-02')->update(['temp_high' => 31.4]);
        DailySummary::create(['date' => '2025-01-01', 'temp_high' => 3.0, 'temp_low' => 1.0, 'temp_avg' => 2.0, 'rain_total' => 7.0]);

        $plan = $this->check();
        $this->assertSame(2, $plan['days_kept']);
        $this->repair()->apply();
        $this->assertSame(5.0, $this->rain('2026-07-02'));
        $this->assertSame(7.0, $this->rain('2025-01-01'));
    }

    public function test_a_total_that_changed_after_the_check_or_the_repair_is_left_alone(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 5);
        $this->oldSummaries();
        $this->check();
        DB::table('daily_summaries')->whereDate('date', '2026-07-02')->update(['rain_total' => 1.5]);
        $this->assertSame(1, $this->repair()->apply()['skipped']);
        $this->assertSame(1.5, $this->rain('2026-07-02'));

        DB::table('daily_summaries')->whereDate('date', '2026-07-03')->update(['temp_high' => 40]);
        $this->assertSame(1, $this->repair()->undo()['skipped']);
        $this->assertEquals(40, DB::table('daily_summaries')->whereDate('date', '2026-07-03')->value('temp_high'));
    }

    public function test_undo_leaves_days_alone_that_the_repair_skipped(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 5);
        $this->oldSummaries();
        $plan = $this->check();

        // Both happen between the check and the repair, by other means.
        DB::table('daily_summaries')->whereDate('date', '2026-07-02')->update($plan['changes']['2026-07-02']['set']);
        DB::table('daily_summaries')->whereDate('date', '2026-07-06')->delete();
        $this->assertSame(2, $this->repair()->apply()['skipped']);

        $this->repair()->undo();
        $this->assertSame(0.0, $this->rain('2026-07-02'));
        $this->assertNull(DailySummary::whereDate('date', '2026-07-06')->first());
        $this->assertStringStartsWith('04:00', (string) DailySummary::whereDate('date', '2026-07-03')->first()->getRawOriginal('temp_high_time'));
    }

    public function test_a_right_reading_with_the_same_stored_time_as_the_last_wrong_one_stays(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('Europe/Amsterdam');
        $this->fileReadings('Europe/Amsterdam', '2026-07-01 11:50', 3);
        // Upgrade, and the first new file is from exactly two hours later.
        $fresh = $this->row('2026-07-01 12:00:00', '2026-07-01 12:00:20');

        $this->assertSame(3, $this->check()['moved']);
        $this->repair()->apply();
        $this->assertSame('2026-07-01 12:00:00', DB::table('weather_readings')->where('id', $fresh)->value('recorded_at'));
    }

    public function test_a_file_read_again_for_hours_is_moved_as_a_whole(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('Europe/Amsterdam');
        $this->fileReadings('Europe/Amsterdam', '2026-07-01 11:50', 3);
        for ($minutes = 5; $minutes <= 240; $minutes += 5) {
            $this->row('2026-07-01 12:00:00', Carbon::parse('2026-07-01 10:00:20')->addMinutes($minutes)->format('Y-m-d H:i:s'));
        }

        $this->assertSame(51, $this->check()['moved']);
    }

    public function test_hiding_the_message_from_an_old_tab_keeps_undo_available(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 5);
        $this->oldSummaries();
        $this->check();
        $this->repair()->apply();

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post('/admin/settings/history/day-repair/dismiss')->assertRedirect();
        $this->assertSame('done', $this->repair()->state()['status']);
        $this->repair()->undo();
        $this->assertSame(5.0, $this->rain('2026-07-02'));

        // While the repair runs, the message stays and says why.
        $lock = Cache::lock('station-day-repair', 60);
        $lock->get();
        $this->post('/admin/settings/history/day-repair/dismiss')->assertSessionHas('error');
        $this->assertSame('open', $this->repair()->state()['status']);
        $lock->release();
    }

    public function test_today_is_left_to_the_daily_summary(): void
    {
        $this->travelTo('2026-07-03 03:00:00'); // 2 July, 22:00 in Chicago
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 2);
        $this->oldSummaries();
        $this->assertSame(1, $this->check()['days_checked']);
    }

    public function test_nothing_shows_when_there_is_nothing_to_repair(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('Europe/Amsterdam');
        $this->assertFalse($this->repair()->needsAttention(), 'no readings');

        $this->live('Europe/Amsterdam', '2026-07-01', 1);
        $this->assertTrue($this->repair()->needsAttention());

        $this->station('UTC');
        $this->assertFalse($this->repair()->needsAttention(), 'both clocks are the same');

        $this->station('Europe/Amsterdam');
        DB::table('settings')->where('key', StationDayRepair::SETTING)->delete();
        $this->assertFalse($this->repair()->needsAttention(), 'a new install');
        $this->assertStringNotContainsString('day-repair', $this->actingAs(User::factory()->create(['is_admin' => true]))->get('/admin/settings/history')->assertOk()->getContent());
        $this->artisan('weather:repair-days')->expectsOutput('Nothing to repair.')->assertSuccessful();
    }

    public function test_the_migration_marks_only_installs_that_have_readings(): void
    {
        $migration = require database_path('migrations/2026_12_30_120000_mark_readings_from_before_station_days.php');
        DB::table('settings')->where('key', StationDayRepair::SETTING)->delete();
        $migration->up();
        $this->assertNull($this->repair()->state());

        $this->row('2026-07-01 10:00:00');
        $migration->up();
        $this->assertSame('open', $this->repair()->state()['status']);
        $migration->down();
        $this->assertNull($this->repair()->state());
    }

    public function test_another_station_timezone_makes_the_check_invalid(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 3);
        $this->oldSummaries();
        $this->check();
        $this->assertNotNull($this->repair()->plan());

        $this->station('Europe/Amsterdam');
        $this->assertNull($this->repair()->plan());
        $this->expectExceptionMessage('Check your history first.');
        $this->repair()->apply();
    }

    public function test_a_failed_repair_changes_nothing(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 2);
        $this->fileReadings('America/Chicago', '2026-07-05 08:00', 5);
        $this->oldSummaries();
        $this->check();
        $before = $this->everything();

        DailySummary::getConnectionResolver()->connection()->beforeExecuting(function (string $sql): void {
            if (str_starts_with($sql, 'delete from') && str_contains($sql, 'daily_summaries')) {
                throw new \RuntimeException('disk full');
            }
        });
        try {
            $this->repair()->apply();
            $this->fail('the repair should have failed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('disk full', $e->getMessage());
        }

        $this->assertSame($before, $this->everything());
        $this->assertSame('open', $this->repair()->state()['status']);
    }

    public function test_the_admin_can_check_repair_and_undo_from_the_history_page(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 5);
        $this->oldSummaries();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        $this->get('/admin')->assertOk()->assertSee('Older day totals can be wrong');
        $this->get('/admin/settings/history')->assertOk()
            ->assertSee('Check my history')->assertDontSee('Repair history')->assertDontSee('Older day totals can be wrong');

        $this->postJson('/admin/settings/history/day-repair/check', ['restart' => true])
            ->assertOk()->assertJson(['ready' => true, 'progress' => 100]);
        $this->get('/admin/settings/history')->assertOk()
            ->assertSee('Repair history')->assertSee('Days with another rain total: 1')->assertSeeInOrder(['2026-07-02', '0.2 in', '0.0 in']);

        $this->post('/admin/settings/history/day-repair/apply')->assertRedirect('/admin/settings/history')->assertSessionHas('success');
        $this->assertSame(0.0, $this->rain('2026-07-02'));
        $this->get('/admin/settings/history')->assertOk()->assertSee('Undo repair');
        $this->get('/admin')->assertDontSee('Older day totals can be wrong');
        $this->postJson('/admin/settings/history/day-repair/check', ['restart' => true])->assertStatus(409);
        $this->post('/admin/settings/history/day-repair/apply')->assertSessionHas('error');

        $this->post('/admin/settings/history/day-repair/undo')->assertSessionHas('success');
        $this->assertSame(5.0, $this->rain('2026-07-02'));
        $this->post('/admin/settings/history/day-repair/undo')->assertSessionHas('error');

        $this->post('/admin/settings/history/day-repair/dismiss')->assertRedirect();
        $this->get('/admin')->assertDontSee('Older day totals can be wrong');
        $this->get('/admin/settings/history')->assertSee('Check my history');
    }

    public function test_only_an_admin_can_use_it(): void
    {
        foreach (['check', 'apply', 'undo', 'dismiss'] as $action) {
            $this->post("/admin/settings/history/day-repair/{$action}")->assertRedirect();
        }
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        foreach (['check', 'apply', 'undo', 'dismiss'] as $action) {
            $this->assertContains($this->post("/admin/settings/history/day-repair/{$action}")->status(), [302, 403]);
        }
        $this->assertSame('open', $this->repair()->state()['status']);
    }

    public function test_the_command_shows_repairs_and_undoes(): void
    {
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 5);
        $this->oldSummaries();
        $before = $this->everything();

        $this->artisan('weather:repair-days', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($before, $this->everything());
        $this->artisan('weather:repair-days')->assertSuccessful();
        $this->assertSame(0.0, $this->rain('2026-07-02'));
        $this->artisan('weather:repair-days')->expectsOutput('Nothing to repair.')->assertSuccessful();
        $repaired = $this->everything();
        $this->artisan('weather:repair-days', ['--undo' => true, '--dry-run' => true])->assertFailed();
        $this->assertSame($repaired, $this->everything());
        $this->artisan('weather:repair-days', ['--undo' => true])->assertSuccessful();
        $this->assertEquals($before, $this->everything());
        $this->artisan('weather:repair-days', ['--undo' => true])->assertFailed();
    }

    public function test_a_server_with_its_own_timezone_works_too(): void
    {
        $this->server('Europe/Amsterdam');
        $this->travelTo('2026-07-10 12:00:00');
        $this->station('America/Chicago');
        $this->live('America/Chicago', '2026-07-01', 4);
        $ids = $this->fileReadings('America/Chicago', '2026-07-06 08:00', 10);
        $this->oldSummaries();
        $this->assertSame(5.0, $this->rain('2026-07-02'));

        $this->assertSame(10, $this->check()['moved']);
        $this->repair()->apply();
        $this->assertSame(0.0, $this->rain('2026-07-02'));
        $this->assertSame('2026-07-06 15:00:00', DB::table('weather_readings')->whereIn('id', $ids)->min('recorded_at'));
    }
}
