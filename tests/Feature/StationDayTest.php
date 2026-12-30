<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Api\WeatherController;
use App\Http\Controllers\OgImageController;
use App\Models\ClimateRecord;
use App\Models\DailySummary;
use App\Models\Setting;
use App\Models\User;
use App\Models\WeatherReading;
use App\Services\Dashboard\DashboardPayloadService;
use App\Services\Weather\LocalFiles\ClientrawParser;
use App\Services\Weather\LocalFiles\RealtimeTxtParser;
use App\Services\Weather\Normalization\WeatherReadingWriter;
use App\Services\Weather\Supplemental\MeasuredAt;
use App\Support\StationDay;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #193. Readings are stored in the timezone of the server, and history,
 * dashboard and day totals took the server's day for the station's day.
 */
class StationDayTest extends TestCase
{
    use RefreshDatabase;

    private string $phpTimezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->phpTimezone = date_default_timezone_get();
        $this->server('UTC');
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->phpTimezone);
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

    private function nowAt(string $time, string $timezone): void
    {
        Carbon::setTestNow(Carbon::parse($time, $timezone));
    }

    /** A reading taken when the clock at the station shows $time. */
    private function readingAt(string $time, string $timezone, array $values = []): WeatherReading
    {
        return WeatherReading::create($values + [
            'recorded_at' => Carbon::parse($time, $timezone)->setTimezone(config('app.timezone')),
            'temperature' => 10.0,
            'humidity' => 80,
            'pressure_rel' => 1013.0,
            'wind_speed' => 5.0,
            'wind_gust' => 9.0,
            'wind_direction' => 180,
            'rain_daily' => 0.0,
        ]);
    }

    private function times(string $date): array
    {
        return array_column($this->getJson("/history/{$date}/readings")->assertOk()->json('data'), 'time');
    }

    public static function stations(): array
    {
        return [
            'east of UTC' => ['Europe/Amsterdam'],
            'west of UTC' => ['America/Chicago'],
            'half an hour off' => ['Asia/Kolkata'],
            'same as the server' => ['UTC'],
        ];
    }

    // ── the day itself ──────────────────────────────────────────────────────

    public function test_a_day_is_23_or_25_hours_when_the_clock_changes(): void
    {
        $this->station('Europe/Amsterdam');

        foreach (['2026-03-29' => 23, '2026-10-25' => 25, '2026-12-26' => 24] as $date => $hours) {
            [$start, $end] = StationDay::bounds($date);
            $this->assertSame((float) $hours, $start->diffInHours($end), $date);
            $this->assertSame('UTC', $start->getTimezone()->getName());
        }
    }

    public function test_an_unknown_timezone_falls_back_to_the_server(): void
    {
        $this->station('Mars/Olympus');

        $this->assertSame('UTC', StationDay::timezone());
    }

    // ── history ─────────────────────────────────────────────────────────────

    #[DataProvider('stations')]
    public function test_history_puts_readings_on_the_day_and_time_at_the_station(string $timezone): void
    {
        $this->station($timezone);
        $this->nowAt('2026-12-28 12:00', $timezone);
        foreach (['2026-12-26 23:59', '2026-12-27 00:00', '2026-12-27 12:00', '2026-12-27 23:59', '2026-12-28 00:00'] as $time) {
            $this->readingAt($time, $timezone);
        }

        $this->assertSame(['23:59'], $this->times('2026-12-26'));
        $this->assertSame(['00:00', '12:00', '23:59'], $this->times('2026-12-27'));
        $this->assertSame(['00:00'], $this->times('2026-12-28'));
    }

    #[DataProvider('stations')]
    public function test_the_day_page_groups_by_the_hour_at_the_station(string $timezone): void
    {
        $this->station($timezone);
        $this->nowAt('2026-12-28 12:00', $timezone);
        $this->readingAt('2026-12-27 00:10', $timezone, ['temperature' => 1.0]);
        $this->readingAt('2026-12-27 14:20', $timezone, ['temperature' => 9.0, 'wind_gust' => 40.0]);
        $this->readingAt('2026-12-27 23:50', $timezone, ['temperature' => 3.0]);

        $response = $this->get('/history/2026-12-27')->assertOk();

        $high = $response->viewData('dayChart')['series']['temp_high'];
        $this->assertSame([0 => 1.0, 14 => 9.0, 23 => 3.0], array_filter($high, static fn ($value) => $value !== null));
        $summary = $response->viewData('summary');
        $this->assertSame('14:20', $summary->temp_high_time->format('H:i'));
        $this->assertSame('00:10', $summary->temp_low_time->format('H:i'));
        $this->assertSame('14:20', $summary->wind_max_time->format('H:i'));
    }

    public function test_the_hours_are_right_on_days_the_clock_changes(): void
    {
        $this->station('Europe/Amsterdam');
        $this->nowAt('2026-12-28 12:00', 'Europe/Amsterdam');
        $hours = fn (string $date): array => array_keys(array_filter(
            $this->get("/history/{$date}")->assertOk()->viewData('dayChart')['series']['temp_high'],
            static fn ($value) => $value !== null,
        ));

        // Forward: 02:00 to 03:00 does not exist.
        foreach (['2026-03-29 00:30', '2026-03-29 01:30', '2026-03-29 03:30', '2026-03-29 23:30'] as $time) {
            $this->readingAt($time, 'Europe/Amsterdam');
        }
        $this->assertSame([0, 1, 3, 23], $hours('2026-03-29'));

        // Back: 02:30 comes twice, 00:30 and 01:30 UTC.
        foreach (['2026-10-24 22:30', '2026-10-25 00:30', '2026-10-25 01:30', '2026-10-25 02:30', '2026-10-25 22:30'] as $utc) {
            $this->readingAt($utc, 'UTC');
        }
        $this->assertSame([0, 2, 3, 23], $hours('2026-10-25'));
        $this->assertSame(['00:30', '02:30', '02:30', '03:30', '23:30'], $this->times('2026-10-25'));
    }

    #[DataProvider('stations')]
    public function test_the_month_page_averages_per_day_at_the_station(string $timezone): void
    {
        $this->station($timezone);
        $this->nowAt('2026-12-28 12:00', $timezone);
        $this->readingAt('2026-11-30 23:50', $timezone, ['dew_point' => 9.0]);
        $this->readingAt('2026-12-01 00:10', $timezone, ['dew_point' => 1.0]);
        $this->readingAt('2026-12-01 23:50', $timezone, ['dew_point' => 3.0]);
        $this->readingAt('2026-12-02 00:10', $timezone, ['dew_point' => 5.0]);

        $dewPoint = $this->get('/history?year=2026&month=12')->assertOk()->viewData('historyChart')['series']['dew_point_avg'];

        $this->assertSame([2.0, 5.0, null], array_slice($dewPoint, 0, 3));
    }

    public function test_the_first_and_last_day_with_a_page_are_days_at_the_station(): void
    {
        $this->station('Europe/Amsterdam');
        $this->readingAt('2026-12-26 00:10', 'Europe/Amsterdam');
        $this->nowAt('2026-12-27 00:30', 'Europe/Amsterdam');

        $this->get('/history/2026-12-25')->assertNotFound();
        $this->get('/history/2026-12-26')->assertOk()->assertSee('/history/2026-12-27');
        $this->get('/history/2026-12-27')->assertOk()->assertDontSee('/history/2026-12-28');
        $this->get('/history/2026-12-28')->assertNotFound();
    }

    // ── dashboard and API ───────────────────────────────────────────────────

    #[DataProvider('stations')]
    public function test_today_starts_at_midnight_at_the_station(string $timezone): void
    {
        $this->station($timezone);
        $this->readingAt('2026-12-26 14:00', $timezone, ['temperature' => 15.0, 'rain_daily' => 8.0]);
        $this->readingAt('2026-12-27 00:20', $timezone, ['temperature' => 4.0]);
        $this->nowAt('2026-12-27 00:30', $timezone);

        $today = app(DashboardPayloadService::class)->getDashboardPayload(Request::create('/'))['today'];
        $this->assertEquals(4.0, $today['temp_high']);
        $this->assertEquals(0.0, $today['rain_total']);

        $api = app(WeatherController::class)->today()->getData(true);
        $this->assertSame('2026-12-27', $api['data']['date']);
        $this->assertSame('00:20', $api['data']['temp_high_time']);
    }

    // ── day totals ──────────────────────────────────────────────────────────

    /** The gauge starts again at midnight at the station, so its day must too. */
    #[DataProvider('stations')]
    public function test_rain_is_not_counted_again_on_the_next_dry_day(string $timezone): void
    {
        $this->station($timezone);
        for ($hour = 0; $hour < 48; $hour++) {
            $at = Carbon::parse('2026-11-10 00:30', $timezone)->addHours($hour);
            $this->readingAt($at->format('Y-m-d H:i'), $timezone, ['rain_daily' => $hour >= 8 && $hour < 24 ? 10.0 : 0.0]);
        }

        $this->nowAt('2026-11-11 00:05', $timezone);
        $this->artisan('weather:summarize')->assertSuccessful();
        $this->nowAt('2026-11-12 00:05', $timezone);
        $this->artisan('weather:summarize')->assertSuccessful();

        $this->assertSame(
            ['2026-11-10' => 10.0, '2026-11-11' => 0.0],
            DailySummary::orderBy('date')->get()->mapWithKeys(fn ($day) => [$day->date->toDateString() => $day->rain_total])->all(),
        );
    }

    #[DataProvider('stations')]
    public function test_a_new_reading_updates_the_summary_and_record_of_its_day_at_the_station(string $timezone): void
    {
        $this->station($timezone);
        Setting::setValue('livedata.format', 'wuPush', 'select', 'livedata');
        $this->nowAt('2027-01-01 00:20', $timezone);
        $this->readingAt('2027-01-01 00:19', $timezone, ['temperature' => 2.0]);

        $this->artisan('weather:fetch', ['--save' => true]);

        $summary = DailySummary::sole();
        $this->assertSame('2027-01-01', $summary->date->toDateString());
        $this->assertSame('00:19', $summary->temp_high_time->format('H:i'));
        $record = ClimateRecord::sole();
        $this->assertSame([1, 1, 2027], [(int) $record->month, (int) $record->day, (int) $record->record_high_year]);
    }

    public function test_the_admin_finds_missing_days_at_the_station(): void
    {
        $this->station('Europe/Amsterdam');
        $this->nowAt('2026-12-28 12:00', 'Europe/Amsterdam');
        $this->readingAt('2026-07-01 00:30', 'Europe/Amsterdam');
        $this->readingAt('2026-12-27 00:30', 'Europe/Amsterdam');

        $controller = app(SettingsController::class);
        $missing = (new \ReflectionMethod($controller, 'getHistoryMissingDates'))->invoke($controller);
        $this->assertSame(['2026-07-01', '2026-12-27'], $missing->all());

        $this->assertTrue((new \ReflectionMethod($controller, 'generateSummaryForDate'))->invoke($controller, '2026-07-01'));
        $this->assertSame('00:30', DailySummary::sole()->temp_high_time->format('H:i'));
    }

    /** The last reading of the old year can be handled in the new one. */
    public function test_a_record_keeps_the_year_the_reading_was_taken_in(): void
    {
        $this->station('Europe/Amsterdam');
        Setting::setValue('livedata.format', 'wuPush', 'select', 'livedata');
        $this->readingAt('2026-12-31 23:59', 'Europe/Amsterdam', ['temperature' => 17.0]);
        $this->nowAt('2027-01-01 00:00:30', 'Europe/Amsterdam');

        $this->artisan('weather:fetch', ['--save' => true]);

        $record = ClimateRecord::sole();
        $this->assertSame([12, 31], [(int) $record->month, (int) $record->day]);
        foreach (['record_high_year', 'record_low_year', 'record_wind_year', 'record_rain_year'] as $field) {
            $this->assertSame(2026, (int) $record->{$field}, $field);
        }
    }

    /** Santiago goes from UTC-3 to UTC-4 at 03:00 UTC, which makes it 23:00 again. */
    public function test_a_last_reading_exactly_at_a_clock_change_is_on_the_right_day(): void
    {
        $this->station('America/Santiago');
        $this->readingAt('2026-04-05 02:00:00', 'UTC');
        $this->readingAt('2026-04-05 03:00:00', 'UTC');

        $controller = app(SettingsController::class);
        $dates = (new \ReflectionMethod($controller, 'getReadingDates'))->invoke($controller);

        $this->assertSame(['2026-04-04'], $dates->all());
    }

    public function test_the_hours_in_the_chart_do_not_follow_the_clock_of_the_server(): void
    {
        $this->server('Europe/Amsterdam');
        $this->station('UTC');
        $this->nowAt('2026-12-28 12:00', 'UTC');
        $this->readingAt('2026-03-29 02:30', 'UTC');

        $dates = $this->get('/history/2026-03-29')->assertOk()->viewData('dayChart')['dates'];

        $this->assertSame('2026-03-29 02:00:00', $dates[2]);
        $this->assertCount(24, array_unique($dates));
    }

    public function test_the_share_image_groups_the_forecast_by_day_at_the_station(): void
    {
        $this->station('Asia/Kolkata');
        $controller = app(OgImageController::class);

        $days = (new \ReflectionMethod($controller, 'hourlyByStationDay'))->invoke($controller, [
            ['time' => '2026-12-26T18:00:00Z', 'temperature' => 9.0],
            ['time' => '2026-12-26T19:00:00Z', 'temperature' => 8.0, 'symbol' => 'night'],
            ['time' => '2026-12-27T06:00:00Z', 'temperature' => 20.0, 'symbol' => 'day'],
        ]);

        $this->assertSame(['2026-12-26', '2026-12-27'], array_keys($days));
        $this->assertSame([8.0, 20.0], $days['2026-12-27']['temps']);
        $this->assertSame(['day'], $days['2026-12-27']['day_symbols']);
        $this->assertSame(['night'], $days['2026-12-27']['all_symbols']);
    }

    public function test_the_admin_dashboard_shows_the_clock_at_the_station(): void
    {
        $this->station('Europe/Amsterdam');
        $this->nowAt('2026-12-27 00:35', 'Europe/Amsterdam');
        $this->readingAt('2026-12-27 00:30', 'Europe/Amsterdam');

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('27-12 00:30');
    }

    // ── the nightly run ─────────────────────────────────────────────────────

    public static function nights(): array
    {
        return [
            'Amsterdam' => ['Europe/Amsterdam', '2026-12-27', '00:05'],
            'Chicago' => ['America/Chicago', '2026-12-27', '00:05'],
            'Kolkata' => ['Asia/Kolkata', '2026-12-27', '00:05'],
            'Kathmandu, 45 minutes off' => ['Asia/Kathmandu', '2026-12-27', '00:05'],
            'clock goes forward' => ['Europe/Amsterdam', '2026-03-29', '00:05'],
            'clock goes back' => ['Europe/Amsterdam', '2026-10-25', '00:05'],
            'midnight does not exist' => ['America/Santiago', '2026-09-06', '01:05'],
        ];
    }

    #[DataProvider('nights')]
    public function test_the_summary_runs_once_a_day_just_after_midnight_at_the_station(string $timezone, string $date, string $expected): void
    {
        $this->station($timezone);
        $event = collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains((string) $event->command, 'weather-summary'));

        [$start, $end] = StationDay::bounds($date);
        $runs = [];
        for ($at = $start->copy(); $at < $end; $at->addMinute()) {
            Carbon::setTestNow($at);
            if ($event->isDue(app()) && $event->filtersPass(app())) {
                $runs[] = $at->copy()->setTimezone($timezone)->format('H:i');
            }
        }

        $this->assertSame([$expected], $runs);
    }

    // ── sources without a timezone ──────────────────────────────────────────

    public function test_station_files_are_read_on_the_clock_of_the_station(): void
    {
        $this->station('Europe/Amsterdam');
        $this->nowAt('2026-12-26 13:01', 'Europe/Amsterdam');
        $expected = Carbon::parse('2026-12-26 12:00:00', 'UTC')->getTimestamp();

        $realtime = new \ReflectionMethod(RealtimeTxtParser::class, 'parseDateTime');
        foreach (['26/12/26', '2026-12-26'] as $date) {
            $this->assertSame($expected, $realtime->invoke(new RealtimeTxtParser, $date, '13:00:00')->getTimestamp(), $date);
        }

        $parts = array_fill(0, 142, '0');
        [$parts[29], $parts[30], $parts[31], $parts[35], $parts[36], $parts[141]] = ['13', '00', '00', '26', '12', '2026'];
        $clientraw = (new \ReflectionMethod(ClientrawParser::class, 'parseTimestamp'))->invoke(new ClientrawParser, $parts);
        $this->assertSame($expected, $clientraw->getTimestamp());

        $this->assertSame($expected, MeasuredAt::parse('2026-12-26 13:00:00')->getTimestamp());
        $this->assertSame($expected, MeasuredAt::parse('Sat, 26 Dec 2026 12:00:00 GMT')->getTimestamp());
        $this->assertSame($expected, MeasuredAt::parse('2026-12-26T12:00:00Z')->getTimestamp());

        // Stored an hour ahead before, which made the station look offline.
        app(WeatherReadingWriter::class)->store(['recorded_at' => $clientraw, 'temperature' => 5.0]);
        $this->assertSame('2026-12-26 12:00:00', DB::table('weather_readings')->value('recorded_at'));
        $this->artisan('weather:check-sensor-health');
        $this->assertFalse(Cache::get('data_source_health')['sensor']['is_stale']);
    }

    // ── servers that already run on local time ──────────────────────────────

    public function test_nothing_changes_when_the_server_runs_on_the_time_of_the_station(): void
    {
        $this->server('Europe/Amsterdam');
        $this->station('Europe/Amsterdam');
        $this->nowAt('2026-12-28 12:00', 'Europe/Amsterdam');
        $this->readingAt('2026-12-26 23:59', 'Europe/Amsterdam');
        $this->readingAt('2026-12-27 00:00', 'Europe/Amsterdam');

        $this->assertSame('recorded_at', StationDay::localColumn(...StationDay::bounds('2026-12-27')));
        $this->assertSame('recorded_at', StationDay::localColumn(...StationDay::bounds('2026-10-25')));
        $this->assertSame(['23:59'], $this->times('2026-12-26'));
        $this->assertSame(['00:00'], $this->times('2026-12-27'));
    }
}
