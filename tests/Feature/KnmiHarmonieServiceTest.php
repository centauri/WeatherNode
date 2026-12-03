<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Forecast\KnmiHarmonieService;
use App\Support\ForecastCacheKeys;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Issue #77. KNMI HARMONIE through Open-Meteo's knmi_seamless model.
 */
class KnmiHarmonieServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));

        Setting::setValue('station.latitude', '52.51', 'float', 'station');
        Setting::setValue('station.longitude', '4.70', 'float', 'station');
        Setting::setValue('station.timezone', 'Europe/Amsterdam', 'string', 'station');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function samplePayload(): array
    {
        return [
            'utc_offset_seconds' => 3600,
            'timezone' => 'Europe/Amsterdam',
            'hourly' => [
                'time' => [
                    '2026-12-03T12:00',
                    '2026-12-03T13:00',
                ],
                'temperature_2m' => [11.2, 11.0],
                'relative_humidity_2m' => [80, 81],
                'precipitation' => [0.2, 0.0],
                'weather_code' => [61, 3],
                'cloud_cover' => [90, 100],
                'wind_speed_10m' => [18.5, 17.0],
                'wind_direction_10m' => [240, 250],
            ],
            'daily' => [
                'time' => ['2026-12-03', '2026-12-04'],
                'weather_code' => [61, 3],
                'temperature_2m_max' => [12.0, 10.5],
                'temperature_2m_min' => [7.0, 6.0],
                'precipitation_sum' => [1.4, 0.0],
                'wind_speed_10m_max' => [22.0, 15.0],
                'wind_direction_10m_dominant' => [240, 200],
            ],
        ];
    }

    public function test_it_returns_hourly_entries_with_every_field_the_interface_promises(): void
    {
        Http::fake(['api.open-meteo.com/*' => Http::response($this->samplePayload())]);

        $hours = app(KnmiHarmonieService::class)->getHourlyForecast(24);

        $this->assertCount(2, $hours);
        foreach (['time', 'temperature', 'wind_speed', 'wind_direction', 'symbol',
            'precipitation_1h', 'humidity', 'cloud_cover'] as $field) {
            $this->assertArrayHasKey($field, $hours[0], "hourly entry is missing {$field}");
        }
        $this->assertSame(11.2, $hours[0]['temperature']);
        $this->assertStringContainsString('rain', (string) $hours[0]['symbol']);
    }

    public function test_winter_timestamps_are_decoded_with_the_response_offset_before_converting_to_utc(): void
    {
        Http::fake(['api.open-meteo.com/*' => Http::response($this->samplePayload())]);

        $forecast = app(KnmiHarmonieService::class)->fetchForecast();

        $this->assertIsArray($forecast);
        $this->assertSame('2026-12-03T11:00:00+00:00', $forecast['forecast'][0]['time']);
        $this->assertSame('2026-12-03T12:00:00+00:00', $forecast['forecast'][1]['time']);
    }

    public function test_summer_timestamps_are_decoded_with_the_response_offset_before_converting_to_utc(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-03 08:00:00', 'UTC'));

        $payload = $this->samplePayload();
        $payload['utc_offset_seconds'] = 7200;
        $payload['hourly']['time'] = ['2026-07-03T12:00', '2026-07-03T22:00'];
        $payload['hourly']['weather_code'] = [0, 0];

        Http::fake(['api.open-meteo.com/*' => Http::response($payload)]);

        $forecast = app(KnmiHarmonieService::class)->fetchForecast();

        $this->assertIsArray($forecast);
        $this->assertSame('2026-07-03T10:00:00+00:00', $forecast['forecast'][0]['time']);
        $this->assertSame('2026-07-03T20:00:00+00:00', $forecast['forecast'][1]['time']);
        $this->assertSame('clearsky_day', $forecast['forecast'][0]['symbol']);
        $this->assertSame('clearsky_night', $forecast['forecast'][1]['symbol']);
    }

    public function test_get_hourly_forecast_skips_elapsed_hours_while_cache_keeps_the_full_day(): void
    {
        // 23:00 local in Europe/Amsterdam (+01:00) is 22:00 UTC.
        Carbon::setTestNow(Carbon::parse('2026-12-03 22:15:00', 'UTC'));

        $times = [];
        $temps = [];
        $codes = [];
        $start = Carbon::parse('2026-12-03T00:00', '+01:00');
        for ($h = 0; $h < 48; $h++) {
            $times[] = $start->copy()->addHours($h)->format('Y-m-d\TH:i');
            $temps[] = 8.0 + ($h % 5);
            $codes[] = 3;
        }

        Http::fake([
            'api.open-meteo.com/*' => Http::response([
                'utc_offset_seconds' => 3600,
                'timezone' => 'Europe/Amsterdam',
                'hourly' => [
                    'time' => $times,
                    'temperature_2m' => $temps,
                    'relative_humidity_2m' => array_fill(0, 48, 80),
                    'precipitation' => array_fill(0, 48, 0.0),
                    'weather_code' => $codes,
                    'cloud_cover' => array_fill(0, 48, 50),
                    'wind_speed_10m' => array_fill(0, 48, 12.0),
                    'wind_direction_10m' => array_fill(0, 48, 220),
                ],
            ]),
        ]);

        $service = app(KnmiHarmonieService::class);
        $upcoming = $service->getHourlyForecast(24);
        $cached = Cache::get(ForecastCacheKeys::forSource('fct_knmi_block.php'));

        $this->assertCount(24, $upcoming);
        $this->assertSame('2026-12-03T22:00:00+00:00', $upcoming[0]['time']);
        $this->assertSame('2026-12-04T21:00:00+00:00', $upcoming[23]['time']);
        $this->assertCount(48, $cached['forecast']);
    }

    public function test_it_returns_daily_entries_from_open_meteo(): void
    {
        Http::fake(['api.open-meteo.com/*' => Http::response($this->samplePayload())]);

        $days = app(KnmiHarmonieService::class)->getDailyForecast(7);

        $this->assertCount(2, $days);
        foreach (['date', 'temp_high', 'temp_low', 'symbol', 'precipitation', 'wind_speed', 'wind_direction'] as $field) {
            $this->assertArrayHasKey($field, $days[0], "daily entry is missing {$field}");
        }
        $this->assertSame('2026-12-03', $days[0]['date']);
        $this->assertSame(12.0, $days[0]['temp_high']);
        $this->assertSame(7.0, $days[0]['temp_low']);
    }

    public function test_the_payload_carries_a_forecast_key_like_every_other_source(): void
    {
        Http::fake(['api.open-meteo.com/*' => Http::response($this->samplePayload())]);

        $forecast = app(KnmiHarmonieService::class)->fetchForecast();

        $this->assertIsArray($forecast);
        $this->assertArrayHasKey('forecast', $forecast);
        $this->assertNotEmpty($forecast['forecast']);
        $this->assertNotNull(Cache::get(ForecastCacheKeys::forSource('fct_knmi_block.php')));
    }

    public function test_a_nan_body_returns_nothing_and_is_not_cached(): void
    {
        Http::fake([
            'api.open-meteo.com/*' => Http::response(
                '{"latitude":nan,"longitude":nan,"generationtime_ms":0.0027,"utc_offset_seconds":0,"timezone":"GMT","timezone_abbreviation":"GMT","elevation":nan}',
                200
            ),
        ]);

        $this->assertNull(app(KnmiHarmonieService::class)->fetchForecast());
        $this->assertNull(Cache::get(ForecastCacheKeys::forSource('fct_knmi_block.php')));
    }

    public function test_an_empty_hourly_array_returns_nothing_and_is_not_cached(): void
    {
        Http::fake([
            'api.open-meteo.com/*' => Http::response([
                'hourly' => [
                    'time' => [],
                    'temperature_2m' => [],
                ],
            ]),
        ]);

        $this->assertNull(app(KnmiHarmonieService::class)->fetchForecast());
        $this->assertNull(Cache::get(ForecastCacheKeys::forSource('fct_knmi_block.php')));
    }

    public function test_a_station_outside_the_domain_makes_no_request(): void
    {
        Setting::setValue('station.latitude', '40.71', 'float', 'station');
        Setting::setValue('station.longitude', '-74.01', 'float', 'station');
        Http::fake();

        $this->assertFalse(KnmiHarmonieService::coversStation());
        $this->assertNull(app(KnmiHarmonieService::class)->fetchForecast());
        Http::assertNothingSent();
    }

    public function test_rotated_domain_covers_european_and_northern_stations(): void
    {
        $this->assertTrue(KnmiHarmonieService::coversStation(52.51, 4.70));   // Uitgeest
        $this->assertTrue(KnmiHarmonieService::coversStation(64.15, -21.94)); // Reykjavík
        $this->assertTrue(KnmiHarmonieService::coversStation(60.17, 24.94));  // Helsinki
        $this->assertTrue(KnmiHarmonieService::coversStation(41.90, 12.50));  // Rome
    }

    public function test_rotated_domain_excludes_locations_outside_the_model_grid(): void
    {
        $this->assertFalse(KnmiHarmonieService::coversStation(40.42, -3.70));  // Madrid
        $this->assertFalse(KnmiHarmonieService::coversStation(37.98, 23.73));  // Athens
        $this->assertFalse(KnmiHarmonieService::coversStation(40.71, -74.01)); // New York
    }
}
