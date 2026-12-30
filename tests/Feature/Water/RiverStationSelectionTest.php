<?php

declare(strict_types=1);

namespace Tests\Feature\Water;

use App\Models\Setting;
use App\Models\User;
use App\Services\River\RijkswaterstaatRiverService;
use App\Services\River\RiverProviderRegistry;
use App\Services\River\RwsStationCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Someone who only added their own station also got Lobith and Nijmegen (#184). */
class RiverStationSelectionTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<list<string>> */
    private array $fetched = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Setting::setValue('rivers.rws.enabled', true, 'boolean', 'rivers');
        $this->mock(RwsStationCatalogService::class, function ($mock): void {
            $mock->shouldReceive('getRiverStations')->andReturn([]);
            $mock->shouldReceive('cachedAt')->andReturn(null);
        });
        $this->mock(RijkswaterstaatRiverService::class, function ($mock): void {
            $mock->shouldReceive('fetch')->andReturnUsing(function (array $codes): array {
                $this->fetched[] = array_values($codes);

                return [];
            });
        });
    }

    private function choose(array $stations, array $custom): void
    {
        Setting::setValue('rivers.rws.stations', json_encode($stations), 'string', 'rivers');
        Setting::setValue('rivers.rws.custom_stations', json_encode($custom), 'string', 'rivers');
        Cache::forget(RiverProviderRegistry::cacheKey('rws'));
    }

    public function test_only_the_custom_station_is_shown_when_no_other_is_picked(): void
    {
        $this->choose([], [['code' => 'utrecht.vecht', 'name' => 'Utrecht', 'river' => 'Vecht']]);

        $this->get('/water/rivers')->assertOk();
        $this->artisan('weather:poll-external', ['--source' => 'rivers', '--force' => true]);

        $this->assertGreaterThanOrEqual(2, count($this->fetched));
        foreach ($this->fetched as $codes) {
            $this->assertSame(['utrecht.vecht'], $codes);
        }
    }

    /** Otherwise the next save would store the defaults as if they were picked. */
    public function test_the_settings_page_does_not_bring_the_defaults_back(): void
    {
        $this->choose([], [['code' => 'utrecht.vecht', 'name' => 'Utrecht', 'river' => 'Vecht']]);

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get('/admin/settings/rivers')
            ->assertOk()
            ->assertSee('utrecht.vecht')
            ->assertDontSee('lobith.bovenrijn.tolkamer');
    }

    public function test_the_defaults_stay_when_nothing_is_chosen(): void
    {
        $this->assertSame(RijkswaterstaatRiverService::DEFAULT_STATIONS, RiverProviderRegistry::selectedStations('rws'));

        $this->choose([], []);
        $this->assertSame(RijkswaterstaatRiverService::DEFAULT_STATIONS, RiverProviderRegistry::selectedStations('rws'));
    }

    public function test_picked_stations_are_kept_next_to_a_custom_one(): void
    {
        $this->choose(['nijmegen.waal'], [['code' => 'utrecht.vecht', 'name' => 'Utrecht', 'river' => 'Vecht']]);

        $this->assertSame(['nijmegen.waal'], RiverProviderRegistry::selectedStations('rws'));
    }
}
