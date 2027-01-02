<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Models\ClimateRecord;
use App\Models\DailySummary;
use App\Models\Setting;
use App\Models\WeatherReading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Issue #208. A Netatmo module that misses one update is left out of the
 * answer. That reading used to wipe the rain total and the low of its day.
 */
class MissingSensorValuesTest extends TestCase
{
    use RefreshDatabase;

    private string $phpTimezone;

    private array $modules = [];

    private string $measured = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->phpTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        config(['app.timezone' => 'UTC']);
        Setting::setValue('station.timezone', 'Europe/London', 'string', 'station');
        Setting::setValue('livedata.format', 'netatmo', 'select', 'livedata');
        Setting::setValue('netatmo.client_id', 'client', 'string', 'netatmo');
        Setting::setValue('netatmo.client_secret', 'secret', 'encrypted', 'netatmo');
        Setting::setValue('netatmo.refresh_token', 'refresh', 'encrypted', 'netatmo');

        Http::fake([
            'api.netatmo.com/oauth2/token' => fn () => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 10800]),
            'api.netatmo.com/api/getstationsdata*' => fn () => Http::response(['status' => 'ok', 'body' => ['devices' => [[
                '_id' => '70:ee:50:00:00:01',
                'type' => 'NAMain',
                'station_name' => 'Test',
                'dashboard_data' => ['time_utc' => Carbon::parse($this->measured, 'UTC')->getTimestamp(), 'Temperature' => 20.1, 'Pressure' => 1012.0],
                'modules' => $this->modules,
            ]]]]),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->phpTimezone);
        parent::tearDown();
    }

    private function fetch(string $now, string $measured, ?float $temperature, ?float $rain): void
    {
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));
        $this->measured = $measured;
        $this->modules = [
            ['_id' => '02:00:00:00:00:01', 'type' => 'NAModule1']
                + ($temperature === null ? [] : ['dashboard_data' => ['time_utc' => Carbon::parse($measured, 'UTC')->getTimestamp(), 'Temperature' => $temperature, 'Humidity' => 90]]),
            ['_id' => '05:00:00:00:00:01', 'type' => 'NAModule3']
                + ($rain === null ? [] : ['dashboard_data' => ['sum_rain_1' => 0.0, 'sum_rain_24' => $rain]]),
        ];

        $this->artisan('weather:fetch', ['--save' => true])->assertSuccessful();
    }

    private function summary(string $date): DailySummary
    {
        return DailySummary::whereDate('date', $date)->sole();
    }

    /** The night of the report, with its times and values. */
    public function test_a_missing_last_rain_reading_does_not_wipe_the_day(): void
    {
        $this->fetch('2027-01-01 23:39', '2027-01-01 23:38:15', 2.4, 15.3);
        $this->assertSame(15.3, $this->summary('2027-01-01')->rain_total);

        $this->fetch('2027-01-01 23:49', '2027-01-01 23:48:30', 2.3, 15.4);
        $this->assertSame(15.4, $this->summary('2027-01-01')->rain_total);

        $this->fetch('2027-01-01 23:59', '2027-01-01 23:58:45', 2.2, null);
        $this->assertSame(15.4, $this->summary('2027-01-01')->rain_total);

        // The summary of the day runs at 00:05. Netatmo still gives the same
        // last reading after that, until its next update.
        Carbon::setTestNow(Carbon::parse('2027-01-02 00:05', 'UTC'));
        $this->artisan('weather:summarize')->assertSuccessful();
        $this->fetch('2027-01-02 00:08', '2027-01-01 23:58:45', 2.2, null);
        $this->assertSame(15.4, $this->summary('2027-01-01')->rain_total);

        $this->fetch('2027-01-02 00:11', '2027-01-02 00:09:01', 2.1, 0.0);
        $this->assertSame(15.4, $this->summary('2027-01-01')->rain_total);
        $this->assertSame(0.0, $this->summary('2027-01-02')->rain_total);
        $this->assertSame(4, WeatherReading::query()->count());
    }

    public function test_a_missing_temperature_does_not_wipe_the_low_or_the_record(): void
    {
        $this->fetch('2027-01-01 10:01', '2027-01-01 10:00', 2.0, 1.0);
        $this->fetch('2027-01-01 10:11', '2027-01-01 10:10', null, 1.2);
        $this->fetch('2027-01-01 10:21', '2027-01-01 10:20', 5.0, 1.2);

        $summary = $this->summary('2027-01-01');
        $this->assertEquals(2.0, $summary->temp_low);
        $this->assertSame('10:00', $summary->temp_low_time->format('H:i'));
        $this->assertEquals(5.0, $summary->temp_high);

        $record = ClimateRecord::sole();
        $this->assertEquals(2.0, $record->record_low);
        $this->assertEquals(1.2, $record->record_rain);
    }

    public function test_a_day_that_starts_without_an_outdoor_reading_still_gets_its_values(): void
    {
        $this->fetch('2027-01-01 00:11', '2027-01-01 00:10', null, null);

        $summary = $this->summary('2027-01-01');
        $this->assertNull($summary->temp_low);
        $this->assertNull($summary->temp_low_time);
        $this->assertNull($summary->rain_total);

        $this->fetch('2027-01-01 00:21', '2027-01-01 00:20', -3.0, 0.2);

        $summary = $this->summary('2027-01-01');
        $this->assertEquals([-3.0, -3.0, 0.2], [$summary->temp_low, $summary->temp_high, $summary->rain_total]);
    }
}
