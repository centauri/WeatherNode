<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Models\Setting;
use App\Models\WeatherReading;
use App\Services\Weather\LocalFiles\ClientrawParser;
use App\Services\Weather\SensorTrackerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Issue #211. */
class ClientrawMissingSensorsTest extends TestCase
{
    use RefreshDatabase;

    /** Start of the file in the report: a Davis Vantage Pro2 without extra or soil sensors. */
    private const START = '12345 4.3 3.5 199 10.0 95 1019.9 1.3 52.8 274.6 0.00 0.30 19.7 50 100.0 5 0.0 0 0 5.3 -100.0 255.0 -100.0 -100.0 -100.0 -100.0 -100 -100 -100 13 33 17';

    private const EXTRA_COLUMNS = ['temp_1', 'temp_2', 'temp_3', 'humidity_1', 'humidity_2', 'humidity_3', 'soil_temp_1', 'soil_moisture_1'];

    /** @param array<int, string> $fields */
    private function file(array $fields = []): string
    {
        $parts = array_replace(array_fill(0, 178, '0.0'), explode(' ', self::START), [157 => '255.0'], [
            35 => now()->format('j'), 36 => now()->format('n'), 141 => now()->format('Y'),
        ]);

        return implode(' ', array_replace($parts, $fields));
    }

    public function test_a_station_without_extra_sensors_gets_none(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'clientraw');
        file_put_contents($path, $this->file());
        Setting::setValue('livedata.format', 'wd', 'select', 'livedata');
        Setting::setValue('livedata.fetch_mode', 'file', 'select', 'livedata');
        Setting::setValue('livedata.file_path', $path, 'string', 'livedata');

        try {
            $this->artisan('weather:fetch', ['--save' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }

        $reading = WeatherReading::sole();
        $this->assertSame([10.0, 19.7], [$reading->temperature, $reading->temperature_indoor]);
        foreach (self::EXTRA_COLUMNS as $column) {
            $this->assertNull($reading->{$column}, $column);
        }
        $this->assertSame([], preg_grep('/^(temp|humidity|soil)_\d/', SensorTrackerService::getSensorIdsFromReading($reading)));
    }

    public function test_real_extra_sensors_are_kept(): void
    {
        $data = (new ClientrawParser)->parseContent($this->file([
            4 => '-38.5', 14 => '-2.5', 20 => '-25.0', 21 => '0.0', 26 => '80', 157 => '200.0',
        ]));

        $this->assertSame(
            [-38.5, -2.5, -25.0, 0.0, 80.0, 200.0],
            [$data['temperature'], $data['soil_temp_1'], $data['temp_1'], $data['temp_2'], $data['humidity_1'], $data['soil_moisture_1']],
        );
        $this->assertArrayNotHasKey('temp_3', $data);
    }

    public function test_a_text_instead_of_a_number_is_no_measurement(): void
    {
        $data = (new ClientrawParser)->parseContent($this->file([20 => '--', 26 => '--', 79 => '--', 158 => '1x']));

        foreach (['temp_1', 'humidity_1', 'uv_index', 'wind_speed_avg_10m'] as $column) {
            $this->assertArrayNotHasKey($column, $data);
        }
    }

    public function test_the_average_wind_direction_is_the_one_over_ten_minutes(): void
    {
        $parser = new ClientrawParser;

        $this->assertSame(18, $parser->parseContent($this->file([117 => '341', 176 => '18']))['wind_direction_avg_10m']);
        // A file of an older version ends with the version at this place.
        $this->assertSame(341, $parser->parseContent($this->file([117 => '341', 176 => '!!C10.37S!!']))['wind_direction_avg_10m']);
    }

    public function test_the_update_removes_only_values_that_are_no_measurement(): void
    {
        $this->travelTo(now()->startOfMinute());
        $ghost = array_combine(self::EXTRA_COLUMNS, [-100, 255, -129.6, -100, -100, -100, 100, 255]);
        $real = array_combine(self::EXTRA_COLUMNS, [-25.0, 0.0, 40.0, 0, 80, 100, 35.5, 200]);
        WeatherReading::create(['recorded_at' => now()->subHour(), 'temperature' => 10.0] + $ghost);
        WeatherReading::create(['recorded_at' => now(), 'temperature' => 11.0] + $real);
        $before = DB::table('weather_readings')->orderBy('id')->get();

        $migration = require database_path('migrations/2027_01_02_160000_clear_clientraw_values_of_missing_sensors.php');
        $migration->up();
        $migration->up();

        $after = DB::table('weather_readings')->orderBy('id')->get();
        foreach (self::EXTRA_COLUMNS as $column) {
            $this->assertNull($after[0]->{$column}, $column);
        }
        $this->assertEquals(10.0, $after[0]->temperature);
        $this->assertSame($before[0]->updated_at, $after[0]->updated_at);
        $this->assertEquals($before[1], $after[1]);
    }
}
