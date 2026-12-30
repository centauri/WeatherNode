<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Models\Setting;
use App\Models\User;
use App\Models\WeatherReading;
use App\Services\Weather\WeatherLinkService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #188. A Weather Envoy that uploads through the WeatherLink software answers
 * with sensor type 24 and data structure 2. WeatherNode knew neither, dropped
 * the whole record and told the owner to check the credentials.
 */
class WeatherLinkDataLoggerTest extends TestCase
{
    use RefreshDatabase;

    private const MEASURED_AT = 1798197317;

    /** What the fake WeatherLink API answers next. */
    private array $answer = [];

    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::createFromTimestamp(self::MEASURED_AT)->addMinutes(3));

        Setting::setValue('livedata.format', 'DWL_v2api', 'select', 'livedata');
        Setting::setValue('weatherlink.demo_mode', '0', 'boolean', 'weatherlink');
        Setting::setValue('weatherlink.api_key', 'key', 'string', 'weatherlink');
        Setting::setValue('weatherlink.api_secret', 'secret', 'string', 'weatherlink');
        Setting::setValue('weatherlink.station_id', '12345', 'string', 'weatherlink');

        Http::fake(['api.weatherlink.com/v2/current/*' => fn () => Http::response($this->answer, $this->status)]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function answerWith(int $sensorType, int $structure, array $record): void
    {
        $this->answer = ['sensors' => [[
            'sensor_type' => $sensorType,
            'data_structure_type' => $structure,
            'data' => [$record],
        ]]];
    }

    /** The record from the report. */
    private function record(array $changes = []): array
    {
        return array_merge([
            'ts' => self::MEASURED_AT,
            'bar' => 30.11,
            'temp_in' => 67.2,
            'hum_in' => 50,
            'temp_out' => 48.8,
            'hum_out' => 95,
            'wind_speed' => 5,
            'wind_dir' => 169,
            'wind_gust_10_min' => 9,
            'rain_rate_mm' => 0,
            'rain_day_mm' => 3.048,
            'uv' => 0,
            'solar_rad' => 44,
            'dew_point' => 47,
            'heat_index' => 49,
            'wind_chill' => 47,
        ], $changes);
    }

    private function conditions(): ?array
    {
        return app(WeatherLinkService::class)->getCurrentConditions();
    }

    private function fetchAndSave(): void
    {
        // WeatherLink answers are cached for a minute; a next run comes later.
        Cache::flush();
        $this->artisan('weather:fetch', ['--save' => true]);
    }

    public static function dataLoggerStructures(): array
    {
        return ['revision A' => [1], 'revision B, as in the report' => [2]];
    }

    #[DataProvider('dataLoggerStructures')]
    public function test_a_data_logger_record_is_read(int $structure): void
    {
        $this->answerWith(24, $structure, $this->record());

        $data = $this->conditions();

        $expected = [
            'temperature' => 9.3,
            'humidity' => 95,
            'dew_point' => 8.3,
            'pressure' => 1019.6,
            'wind_speed' => 8.0,
            'wind_gust' => 14.5,
            'wind_direction' => 169,
            'rain_rate' => 0,
            'rain_daily' => 3.048,
            'uv_index' => 0,
            'solar_radiation' => 44,
            'indoor_temperature' => 19.6,
            'indoor_humidity' => 50,
        ];
        foreach ($expected as $field => $value) {
            $this->assertArrayHasKey($field, $data);
            $this->assertEqualsWithDelta($value, $data[$field], 0.06, $field);
        }
        $this->assertSame(self::MEASURED_AT, $data['recorded_at']);
    }

    /** The device number says nothing about the fields, so another one works too. */
    public function test_the_sensor_type_does_not_matter_for_a_data_logger(): void
    {
        $this->answerWith(37, 2, $this->record());

        $this->assertEqualsWithDelta(9.3, $this->conditions()['temperature'], 0.06);
    }

    public function test_the_reading_is_stored_with_the_time_of_the_measurement(): void
    {
        config(['app.timezone' => 'Europe/Amsterdam']);
        $before = date_default_timezone_get();
        date_default_timezone_set('Europe/Amsterdam');

        try {
            $this->answerWith(24, 2, $this->record());
            $this->fetchAndSave();

            $reading = WeatherReading::mostRecent();
            $this->assertNotNull($reading);
            $this->assertSame(self::MEASURED_AT, $reading->recorded_at->getTimestamp());
            $this->assertEqualsWithDelta(9.3, (float) $reading->temperature, 0.06);
        } finally {
            date_default_timezone_set($before);
        }
    }

    public function test_the_same_upload_is_stored_once_and_a_new_one_again(): void
    {
        $this->answerWith(24, 2, $this->record());
        $this->fetchAndSave();
        $this->fetchAndSave();
        $this->assertSame(1, WeatherReading::count());

        $this->answerWith(24, 2, $this->record(['ts' => self::MEASURED_AT + 60, 'temp_out' => 50.0]));
        $this->fetchAndSave();

        $this->assertSame(2, WeatherReading::count());
        $this->assertEqualsWithDelta(10.0, (float) WeatherReading::mostRecent()->temperature, 0.06);
    }

    /** Only the data logger gets its own time; the others keep the moment of fetching. */
    public function test_an_enviromonitor_station_is_read_as_before(): void
    {
        $this->answerWith(23, 6, $this->record());

        $data = $this->conditions();

        $this->assertEqualsWithDelta(9.3, $data['temperature'], 0.06);
        $this->assertArrayNotHasKey('recorded_at', $data);
        $this->assertArrayNotHasKey('indoor_temperature', $data);
    }

    // ── sensors WeatherNode does not know ───────────────────────────────────

    public function test_unknown_sensors_are_named_in_the_log(): void
    {
        Log::spy();
        $this->answerWith(999, 77, ['something' => 1]);

        $this->assertSame([], $this->conditions());

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $context === ['sensors' => [['sensor_type' => 999, 'data_structure_type' => 77]]],
        );
    }

    public static function connectionTests(): array
    {
        return [
            'live data page' => [['service' => 'livedata', 'format' => 'DWL_v2api']],
            'WeatherLink page' => [['service' => 'weatherlink', 'type' => 'v2']],
        ];
    }

    private function testConnection(array $request): TestResponse
    {
        return $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->postJson(route('admin.settings.test-api'), $request);
    }

    #[DataProvider('connectionTests')]
    public function test_the_connection_test_passes_for_a_data_logger(array $request): void
    {
        $this->answerWith(24, 2, $this->record());

        $this->testConnection($request)->assertJson(['success' => true]);
    }

    #[DataProvider('connectionTests')]
    public function test_the_connection_test_does_not_blame_the_credentials_for_unknown_sensors(array $request): void
    {
        $this->answerWith(999, 77, ['something' => 1]);

        $response = $this->testConnection($request)->assertJson(['success' => false]);

        $this->assertStringContainsString('does not recognise the sensors', $response->json('message'));
    }

    #[DataProvider('connectionTests')]
    public function test_the_connection_test_still_points_to_the_credentials_when_the_call_fails(array $request): void
    {
        $this->status = 401;
        $this->answer = ['code' => 401, 'message' => 'Unauthorized'];

        $response = $this->testConnection($request)->assertJson(['success' => false]);

        $this->assertStringContainsString('No data returned. Check', $response->json('message'));
    }
}
