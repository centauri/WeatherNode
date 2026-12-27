<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Http\Middleware\ApiKeyMiddleware;
use App\Models\Setting;
use App\Models\WeatherReading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplementalDashboardSensorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_payload_includes_extra_humidities_and_supplemental_more_sensors(): void
    {
        $this->withoutMiddleware(ApiKeyMiddleware::class);

        WeatherReading::query()->create([
            'recorded_at' => now(),
            'temperature' => 18.4,
            'temp_2' => 21.5,
            'humidity_2' => 55,
            'extra_sensors' => [
                'supplemental' => [[
                    'id' => 'feed1:pressure_rel',
                    'label' => 'Workshop Barometer',
                    'value' => 1014.2,
                    'unit' => 'hPa',
                    'kind' => 'pressure',
                ]],
            ],
        ]);

        $payload = $this->getJson('/api/weather/dashboard')->assertOk()->json();

        $this->assertSame(21.5, $payload['extra_sensors']['temps']['temp_2']);
        $this->assertSame(55, $payload['extra_sensors']['humidities']['humidity_2']);

        $more = collect($payload['extra_sensors']['more'] ?? []);
        $this->assertTrue($more->contains(fn ($line) => ($line['label'] ?? '') === 'Workshop Barometer'));
        $barometer = $more->first(fn ($line) => ($line['label'] ?? '') === 'Workshop Barometer');
        $this->assertTrue($barometer['raw_label'] ?? false);
        $this->assertSame('pressure', $barometer['kind']);
    }

    public function test_day_history_detects_extra_sensors_on_channel_two(): void
    {
        Setting::setValue('widgets.enabled', ['current'], 'json', 'widgets');

        WeatherReading::query()->create([
            'recorded_at' => now(),
            'temperature' => 18.4,
            'temp_2' => 21.5,
            'humidity_2' => 55,
        ]);

        $response = $this->get(route('history.day', ['date' => now()->toDateString()]));
        $response->assertOk();
        $this->assertTrue($response->viewData('availableSensors')['extra_sensors']);
    }
}
