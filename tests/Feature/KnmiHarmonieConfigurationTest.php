<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\Forecast\ForecastServiceFactory;
use App\Services\Forecast\KnmiHarmonieService;
use App\Support\CacheFreshness;
use App\Support\ForecastCacheKeys;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Issue #77. The source has to be reachable from Settings → Forecast, and only
 * for stations that sit inside the KNMI Europe domain.
 */
class KnmiHarmonieConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_knmi_is_offered_in_the_forecast_source_picker_for_uitgeest(): void
    {
        $this->seed(SettingsSeeder::class);
        Setting::setValue('station.latitude', '52.51', 'float', 'station');
        Setting::setValue('station.longitude', '4.70', 'float', 'station');

        $this->actingAs($this->admin())
            ->get('/admin/settings/forecast')
            ->assertOk()
            ->assertSee('fct_knmi_block.php', false)
            ->assertSee('KNMI HARMONIE via Open-Meteo');
    }

    public function test_an_admin_can_select_knmi_and_it_is_the_service_that_answers(): void
    {
        $this->seed(SettingsSeeder::class);
        Setting::setValue('station.latitude', '52.51', 'float', 'station');
        Setting::setValue('station.longitude', '4.70', 'float', 'station');

        $this->actingAs($this->admin())
            ->post('/admin/settings/forecast', ['forecast_default_source' => 'fct_knmi_block.php'])
            ->assertRedirect();

        $this->assertSame('fct_knmi_block.php', Setting::getValue('forecast.default_source'));
        $this->assertInstanceOf(KnmiHarmonieService::class, ForecastServiceFactory::make());
    }

    public function test_a_station_outside_the_domain_does_not_see_the_option(): void
    {
        $this->seed(SettingsSeeder::class);
        Setting::setValue('station.latitude', '40.71', 'float', 'station');
        Setting::setValue('station.longitude', '-74.01', 'float', 'station');

        $this->actingAs($this->admin())
            ->get('/admin/settings/forecast')
            ->assertOk()
            ->assertDontSee('fct_knmi_block.php', false);
    }

    public function test_selecting_knmi_from_outside_the_domain_is_rejected(): void
    {
        $this->seed(SettingsSeeder::class);
        Setting::setValue('station.latitude', '40.71', 'float', 'station');
        Setting::setValue('station.longitude', '-74.01', 'float', 'station');

        $this->actingAs($this->admin())
            ->from('/admin/settings/forecast')
            ->post('/admin/settings/forecast', ['forecast_default_source' => 'fct_knmi_block.php'])
            ->assertRedirect('/admin/settings/forecast')
            ->assertSessionHasErrors('forecast_default_source');

        $this->assertSame('fct_yrno_block.php', Setting::getValue('forecast.default_source'));
    }

    public function test_the_poll_names_knmi_when_it_fails(): void
    {
        Setting::setValue('forecast.default_source', 'fct_knmi_block.php', 'string', 'forecast');
        Setting::setValue('station.latitude', '52.51', 'float', 'station');
        Setting::setValue('station.longitude', '4.70', 'float', 'station');
        Http::fake(['api.open-meteo.com/*' => Http::response('gone', 404)]);

        $this->artisan('weather:poll-external --source=forecast')
            ->expectsOutputToContain('KNMI HARMONIE')
            ->run();
    }

    public function test_a_failed_poll_keeps_the_previous_cache(): void
    {
        Setting::setValue('forecast.default_source', 'fct_knmi_block.php', 'string', 'forecast');
        Setting::setValue('station.latitude', '52.51', 'float', 'station');
        Setting::setValue('station.longitude', '4.70', 'float', 'station');

        $key = ForecastCacheKeys::forSource('fct_knmi_block.php');
        $previous = [
            'updated_at' => now()->toIso8601String(),
            'forecast' => [
                ['time' => now()->toIso8601String(), 'temperature' => 10.0, 'symbol' => 'cloudy'],
            ],
        ];
        CacheFreshness::put($key, $previous, now()->addMinutes(120));
        CacheFreshness::put(ForecastCacheKeys::generic(), $previous, now()->addMinutes(120));

        Http::fake(['api.open-meteo.com/*' => Http::response('gone', 404)]);

        $this->artisan('weather:poll-external --source=forecast')->run();

        $this->assertSame($previous, Cache::get($key));
    }

    public function test_the_migration_appends_the_option_once(): void
    {
        $this->seed(SettingsSeeder::class);

        // Reset to a string without KNMI, as an older install would have.
        Setting::where('key', 'forecast.default_source')->update([
            'options' => 'fct_yrno_block.php:Yr.no,fct_dwd_block.php:DWD',
        ]);

        $migration = require database_path('migrations/2026_12_03_010000_add_knmi_harmonie_forecast_source.php');
        $migration->up();
        $migration->up();

        $options = (string) Setting::where('key', 'forecast.default_source')->value('options');

        $this->assertSame(1, substr_count($options, 'fct_knmi_block.php'));
        $this->assertStringContainsString('KNMI HARMONIE via Open-Meteo', $options);
    }
}
