<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\Forecast\AemetService;
use App\Services\Forecast\EnvironmentCanadaService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegionalForecastSourceGatingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_environment_canada_coverage_bounds(): void
    {
        // Inside Canada
        $this->assertTrue(EnvironmentCanadaService::coversStation(43.65, -79.38)); // Toronto
        $this->assertTrue(EnvironmentCanadaService::coversStation(49.28, -123.12)); // Vancouver
        $this->assertTrue(EnvironmentCanadaService::coversStation(48.43, -123.37)); // Victoria
        $this->assertTrue(EnvironmentCanadaService::coversStation(45.50, -73.57)); // Montreal
        $this->assertTrue(EnvironmentCanadaService::coversStation(47.56, -52.71)); // St. John's
        $this->assertTrue(EnvironmentCanadaService::coversStation(60.72, -135.06)); // Whitehorse
        $this->assertTrue(EnvironmentCanadaService::coversStation(82.50, -62.35)); // Alert

        // Outside Canada
        $this->assertFalse(EnvironmentCanadaService::coversStation(37.64, -122.13)); // San Jose
        $this->assertFalse(EnvironmentCanadaService::coversStation(47.61, -122.33)); // Seattle
        $this->assertFalse(EnvironmentCanadaService::coversStation(40.71, -74.01)); // New York
        $this->assertFalse(EnvironmentCanadaService::coversStation(52.51, 4.70)); // Uitgeest
    }

    public function test_aemet_coverage_bounds(): void
    {
        // Inside Spain (Iberia, Balearics, Ceuta/Melilla, Canary Islands)
        $this->assertTrue(AemetService::coversStation(40.42, -3.70)); // Madrid
        $this->assertTrue(AemetService::coversStation(41.39, 2.17)); // Barcelona
        $this->assertTrue(AemetService::coversStation(39.57, 2.65)); // Palma de Mallorca
        $this->assertTrue(AemetService::coversStation(35.89, -5.32)); // Ceuta
        $this->assertTrue(AemetService::coversStation(28.47, -16.25)); // Tenerife

        // Outside Spain
        $this->assertFalse(AemetService::coversStation(52.51, 4.70)); // Uitgeest
        $this->assertFalse(AemetService::coversStation(51.51, -0.13)); // London
        $this->assertFalse(AemetService::coversStation(37.64, -122.13)); // San Jose
        $this->assertFalse(AemetService::coversStation(43.65, -79.38)); // Toronto
    }

    public function test_san_jose_greys_out_all_three_regional_forecast_sources(): void
    {
        $this->seed(SettingsSeeder::class);
        Setting::setValue('station.latitude', '37.64', 'float', 'station');
        Setting::setValue('station.longitude', '-122.13', 'float', 'station');

        $response = $this->actingAs($this->admin())
            ->get('/admin/settings/forecast')
            ->assertOk()
            ->assertSee('Environment Canada (outside station coverage)')
            ->assertSee('AEMET (outside station coverage)')
            ->assertSee('KNMI HARMONIE via Open-Meteo (outside station coverage)');

        $html = $response->getContent();
        foreach (['fct_ec_block.php', 'fct_aemet_block.php', 'fct_knmi_block.php'] as $source) {
            $this->assertMatchesRegularExpression(
                '/<option[^>]*value="'.preg_quote($source, '/').'"[^>]*disabled/i',
                $html
            );
        }

        // Global sources stay enabled
        foreach (['fct_yrno_block.php', 'fct_dwd_block.php', 'fct_darksky_block.php'] as $source) {
            $this->assertDoesNotMatchRegularExpression(
                '/<option[^>]*value="'.preg_quote($source, '/').'"[^>]*disabled/i',
                $html
            );
        }
    }

    public function test_canadian_station_can_select_environment_canada_while_european_sources_are_disabled(): void
    {
        $this->seed(SettingsSeeder::class);
        Setting::setValue('station.latitude', '43.65', 'float', 'station');
        Setting::setValue('station.longitude', '-79.38', 'float', 'station');

        $admin = $this->admin();

        $response = $this->actingAs($admin)
            ->get('/admin/settings/forecast')
            ->assertOk()
            ->assertDontSee('Environment Canada (outside station coverage)')
            ->assertSee('AEMET (outside station coverage)')
            ->assertSee('KNMI HARMONIE via Open-Meteo (outside station coverage)');

        $this->assertDoesNotMatchRegularExpression(
            '/<option[^>]*value="fct_ec_block\.php"[^>]*disabled/i',
            $response->getContent()
        );

        $this->actingAs($admin)
            ->post('/admin/settings/forecast', ['forecast_default_source' => 'fct_ec_block.php'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('fct_ec_block.php', Setting::getValue('forecast.default_source'));
    }

    public function test_spanish_station_can_select_aemet_and_out_of_region_post_is_rejected(): void
    {
        $this->seed(SettingsSeeder::class);
        Setting::setValue('station.latitude', '40.42', 'float', 'station');
        Setting::setValue('station.longitude', '-3.70', 'float', 'station');

        $admin = $this->admin();

        $response = $this->actingAs($admin)
            ->get('/admin/settings/forecast')
            ->assertOk()
            ->assertDontSee('AEMET (outside station coverage)')
            ->assertSee('Environment Canada (outside station coverage)');

        $this->assertDoesNotMatchRegularExpression(
            '/<option[^>]*value="fct_aemet_block\.php"[^>]*disabled/i',
            $response->getContent()
        );

        $this->actingAs($admin)
            ->post('/admin/settings/forecast', ['forecast_default_source' => 'fct_aemet_block.php'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('fct_aemet_block.php', Setting::getValue('forecast.default_source'));

        // Selecting Environment Canada from Madrid is rejected server-side
        $this->actingAs($admin)
            ->from('/admin/settings/forecast')
            ->post('/admin/settings/forecast', ['forecast_default_source' => 'fct_ec_block.php'])
            ->assertRedirect('/admin/settings/forecast')
            ->assertSessionHasErrors('forecast_default_source');

        $this->assertSame('fct_aemet_block.php', Setting::getValue('forecast.default_source'));
    }

    public function test_selecting_aemet_outside_spain_is_rejected(): void
    {
        $this->seed(SettingsSeeder::class);
        Setting::setValue('station.latitude', '52.51', 'float', 'station');
        Setting::setValue('station.longitude', '4.70', 'float', 'station');

        $this->actingAs($this->admin())
            ->from('/admin/settings/forecast')
            ->post('/admin/settings/forecast', ['forecast_default_source' => 'fct_aemet_block.php'])
            ->assertRedirect('/admin/settings/forecast')
            ->assertSessionHasErrors('forecast_default_source');

        $this->assertSame('fct_yrno_block.php', Setting::getValue('forecast.default_source'));
    }
}
