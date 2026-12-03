<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\Pollen\DwdPollenService;
use App\Services\Pollen\PollenAggregator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DwdPollenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-05-10T12:00:00+02:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sampleDwdFeed(bool $weekendNoDayAfter = false): array
    {
        $dayAfter = $weekendNoDayAfter ? '-1' : '2-3';

        return [
            'last_update' => '2026-05-10 11:00 Uhr',
            'next_update' => '2026-05-11 11:00 Uhr',
            'content' => [
                [
                    'region_id' => 50,
                    'region_name' => 'Brandenburg und Berlin',
                    'partregion_id' => -1,
                    'partregion_name' => '',
                    'Pollen' => [
                        'Birke' => ['today' => '3', 'tomorrow' => '2-3', 'dayafter_to' => $dayAfter],
                        'Erle' => ['today' => '0', 'tomorrow' => '0', 'dayafter_to' => $weekendNoDayAfter ? '-1' : '0'],
                        'Esche' => ['today' => '1-2', 'tomorrow' => '1', 'dayafter_to' => $weekendNoDayAfter ? '-1' : '0-1'],
                        'Hasel' => ['today' => '0', 'tomorrow' => '0', 'dayafter_to' => $weekendNoDayAfter ? '-1' : '0'],
                        'Graeser' => ['today' => '2', 'tomorrow' => '2-3', 'dayafter_to' => $dayAfter],
                        'Roggen' => ['today' => '1', 'tomorrow' => '1-2', 'dayafter_to' => $weekendNoDayAfter ? '-1' : '1'],
                        'Beifuss' => ['today' => '0-1', 'tomorrow' => '0', 'dayafter_to' => $weekendNoDayAfter ? '-1' : '0'],
                        'Ambrosia' => ['today' => '0', 'tomorrow' => '0', 'dayafter_to' => $weekendNoDayAfter ? '-1' : '0'],
                    ],
                ],
                [
                    'region_id' => 120,
                    'region_name' => 'Bayern',
                    'partregion_id' => 121,
                    'partregion_name' => 'Allgäu/Oberbayern/Bay. Wald',
                    'Pollen' => [
                        'Birke' => ['today' => '0', 'tomorrow' => '0', 'dayafter_to' => '0'],
                        'Erle' => ['today' => '0', 'tomorrow' => '0', 'dayafter_to' => '0'],
                        'Esche' => ['today' => '0', 'tomorrow' => '0', 'dayafter_to' => '0'],
                        'Hasel' => ['today' => '0', 'tomorrow' => '0', 'dayafter_to' => '0'],
                        'Graeser' => ['today' => '2-3', 'tomorrow' => '3', 'dayafter_to' => '2'],
                        'Roggen' => ['today' => '1-2', 'tomorrow' => '2', 'dayafter_to' => '1'],
                        'Beifuss' => ['today' => '0', 'tomorrow' => '0', 'dayafter_to' => '0'],
                        'Ambrosia' => ['today' => '0', 'tomorrow' => '0', 'dayafter_to' => '0'],
                    ],
                ],
            ],
        ];
    }

    private function sampleOpenMeteoPayload(): array
    {
        $times = [];
        $grass = [];
        $birch = [];
        $alder = [];
        $olive = [];
        $mugwort = [];
        $ragweed = [];

        foreach (['2026-05-10', '2026-05-11', '2026-05-12', '2026-05-13', '2026-05-14'] as $idx => $date) {
            $times[] = "{$date}T12:00";
            // Open-Meteo gives Moderate grass (25 grains/m³) & Moderate birch (50 grains/m³) every day
            $grass[] = 25.0 + $idx;
            $birch[] = 50.0;
            $alder[] = 0.0;
            $olive[] = 0.0;
            $mugwort[] = 0.0;
            $ragweed[] = 0.0;
        }

        return [
            'hourly' => [
                'time' => $times,
                'alder_pollen' => $alder,
                'birch_pollen' => $birch,
                'grass_pollen' => $grass,
                'mugwort_pollen' => $mugwort,
                'olive_pollen' => $olive,
                'ragweed_pollen' => $ragweed,
            ],
        ];
    }

    public function test_maps_dwd_risk_codes_and_parses_regions_and_weekend_cutoff(): void
    {
        $this->assertNull(DwdPollenService::mapRiskCode('-1'));
        $this->assertSame(0, DwdPollenService::mapRiskCode('0'));
        $this->assertSame(1, DwdPollenService::mapRiskCode('0-1'));
        $this->assertSame(1, DwdPollenService::mapRiskCode('1'));
        $this->assertSame(2, DwdPollenService::mapRiskCode('1-2'));
        $this->assertSame(2, DwdPollenService::mapRiskCode('2'));
        $this->assertSame(3, DwdPollenService::mapRiskCode('2-3'));
        $this->assertSame(4, DwdPollenService::mapRiskCode('3'));

        Http::fake([
            'opendata.dwd.de/*' => Http::response($this->sampleDwdFeed(weekendNoDayAfter: true), 200),
        ]);

        // Region with partregion_id === -1 (Brandenburg und Berlin, ID 50)
        $berlin = app(DwdPollenService::class)->fetch(50);
        $this->assertNotNull($berlin);
        $this->assertSame('Brandenburg und Berlin', $berlin['region_name']);
        // dayafter_to was "-1" for every species -> only 2 forecast days returned
        $this->assertCount(2, $berlin['forecast']);
        $this->assertSame('2026-05-10', $berlin['forecast'][0]['date']);
        $this->assertSame(4, $berlin['forecast'][0]['tree']['risk_index']); // Birke = 3 -> Very High (4)
        $this->assertSame(2, $berlin['forecast'][0]['grass']['risk_index']); // Graeser = 2 -> Moderate (2)
        $this->assertSame(1, $berlin['forecast'][0]['weed']['risk_index']); // Beifuss = 0-1 -> Low (1)
        $this->assertSame(4, $berlin['species']['tree']['Birch']['risk_index']);
        $this->assertSame(1, $berlin['species']['grass']['Rye']['risk_index']);
    }

    public function test_upstream_failure_is_not_cached_and_recovers(): void
    {
        Http::fake([
            'opendata.dwd.de/*' => Http::sequence()
                ->push('Server Error', 503)
                ->push($this->sampleDwdFeed(), 200),
        ]);

        $service = app(DwdPollenService::class);
        $this->assertNull($service->fetch(121));
        $this->assertFalse(Cache::has(DwdPollenService::FEED_CACHE_KEY));

        $recovered = $service->fetch(121);
        $this->assertNotNull($recovered);
        $this->assertSame(121, $recovered['region_id']);
        $this->assertCount(3, $recovered['forecast']);
    }

    public function test_aggregator_prioritizes_dwd_risk_over_openmeteo_and_keeps_counts_and_5_day_horizon(): void
    {
        Http::fake([
            'opendata.dwd.de/*' => Http::response($this->sampleDwdFeed(), 200),
            'air-quality-api.open-meteo.com/*' => Http::response($this->sampleOpenMeteoPayload(), 200),
        ]);

        Setting::setValue('pollen.openmeteo_enabled', true, 'boolean', 'pollen');
        Setting::setValue('pollen.dwd_enabled', true, 'boolean', 'pollen');
        Setting::setValue('pollen.dwd_region_id', 121, 'integer', 'pollen');

        $data = app(PollenAggregator::class)->getData();
        $this->assertNotNull($data);
        $this->assertSame(['openmeteo', 'dwd'], $data['sources']);

        // Today: DWD region 121 has Grass=High (3) and Tree=None (0) — overrides Open-Meteo's Moderate (2) while keeping Open-Meteo raw counts!
        $this->assertSame(3, $data['today']['grass']['risk_index']);
        $this->assertSame(25.0, $data['today']['grass']['count']);
        $this->assertSame(0, $data['today']['tree']['risk_index']);
        $this->assertSame(50.0, $data['today']['tree']['count']);

        // 5-day forecast: days 0-2 use DWD risk (including Tree=0!), days 3-4 fall back to Open-Meteo (Tree=2)
        $this->assertCount(5, $data['forecast']);
        $this->assertSame(3, $data['forecast'][0]['grass']['risk_index']);
        $this->assertSame(4, $data['forecast'][1]['grass']['risk_index']); // DWD tomorrow = 3 -> Very High (4)
        $this->assertSame(0, $data['forecast'][2]['tree']['risk_index']);  // DWD dayafter_to = 0 -> None (0)
        $this->assertSame(2, $data['forecast'][3]['tree']['risk_index']);  // Open-Meteo day 4 fallback -> Moderate (2)
        $this->assertSame(2, $data['forecast'][4]['tree']['risk_index']);  // Open-Meteo day 5 fallback -> Moderate (2)

        // Species breakdown populated from DWD's 8 species
        $this->assertArrayHasKey('Birch', $data['species']['tree']);
        $this->assertArrayHasKey('Grass', $data['species']['grass']);
        $this->assertArrayHasKey('Rye', $data['species']['grass']);
        $this->assertArrayHasKey('Ragweed', $data['species']['weed']);
    }

    public function test_admin_pollen_page_renders_saves_and_validates_dwd_settings(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $page = $this->actingAs($admin)
            ->get(route('admin.settings.group', ['group' => 'pollen']))
            ->assertOk();

        $page->assertSee('DWD Pollen (Germany)');
        $page->assertSee('Brandenburg und Berlin');

        // Reject invalid region ID
        $this->actingAs($admin)
            ->post(route('admin.settings.update', ['group' => 'pollen']), [
                'pollen_openmeteo_enabled' => '1',
                'pollen_dwd_enabled' => '1',
                'pollen_dwd_region_id' => '999',
                'pollen_cache_minutes' => '60',
            ])
            ->assertSessionHasErrors('pollen_dwd_region_id');

        // Save valid region ID
        $this->actingAs($admin)
            ->post(route('admin.settings.update', ['group' => 'pollen']), [
                'pollen_openmeteo_enabled' => '1',
                'pollen_dwd_enabled' => '1',
                'pollen_dwd_region_id' => '50',
                'pollen_cache_minutes' => '60',
            ])
            ->assertRedirect();

        $this->assertTrue((bool) Setting::getValue('pollen.dwd_enabled'));
        $this->assertSame(50, (int) Setting::getValue('pollen.dwd_region_id'));
    }

    public function test_pre_11am_berlin_shifts_yesterdays_tomorrow_slot_into_today_and_species(): void
    {
        // Next morning at 08:00 Berlin time — before DWD's 11:00 daily publish, so feed still has last_update = 2026-05-10
        Carbon::setTestNow(Carbon::parse('2026-05-11T08:00:00+02:00'));

        Http::fake([
            'opendata.dwd.de/*' => Http::response($this->sampleDwdFeed(), 200),
        ]);

        Setting::setValue('pollen.openmeteo_enabled', false, 'boolean', 'pollen');
        Setting::setValue('pollen.dwd_enabled', true, 'boolean', 'pollen');
        Setting::setValue('pollen.dwd_region_id', 121, 'integer', 'pollen');

        $data = app(PollenAggregator::class)->getData();
        $this->assertNotNull($data);
        // Yesterday (2026-05-10) must be dropped; first forecast day must be actual today (2026-05-11)
        $this->assertCount(2, $data['forecast']);
        $this->assertSame('2026-05-11', $data['forecast'][0]['date']);
        $this->assertSame('2026-05-12', $data['forecast'][1]['date']);
        // Region 121 had Graeser today='2-3' (3), tomorrow='3' (4), dayafter_to='2' (2) -> today must be 4!
        $this->assertSame(4, $data['today']['grass']['risk_index']);
        $this->assertSame(4, $data['species']['grass']['Grass']['risk_index']);
        $this->assertSame(2, $data['species']['grass']['Rye']['risk_index']);
    }

    public function test_stale_dwd_feed_returns_null_and_aggregator_falls_back_to_openmeteo(): void
    {
        // 5 days after last_update -> all 3 DWD slots are in the past
        Carbon::setTestNow(Carbon::parse('2026-05-15T12:00:00+02:00'));

        Http::fake([
            'opendata.dwd.de/*' => Http::response($this->sampleDwdFeed(), 200),
            'air-quality-api.open-meteo.com/*' => Http::response($this->sampleOpenMeteoPayload(), 200),
        ]);

        $this->assertNull(app(DwdPollenService::class)->fetch(121));

        Setting::setValue('pollen.openmeteo_enabled', true, 'boolean', 'pollen');
        Setting::setValue('pollen.dwd_enabled', true, 'boolean', 'pollen');
        Setting::setValue('pollen.dwd_region_id', 121, 'integer', 'pollen');

        $data = app(PollenAggregator::class)->getData();
        $this->assertNotNull($data);
        $this->assertSame(['openmeteo'], $data['sources']);
    }
}
