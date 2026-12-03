<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ApiKeyMiddleware;
use App\Models\Setting;
use App\Models\User;
use App\Services\Radar\DwdFutureFramesService;
use App\Services\Radar\RadarFutureFramesService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DwdFutureFramesRadarTest extends TestCase
{
    use RefreshDatabase;

    private string $originalTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalTimezone = date_default_timezone_get();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->originalTimezone);

        parent::tearDown();
    }

    private function capabilitiesXml(string $timeDimension, ?string $referenceTimeDefault = '2026-12-03T19:25:00.000Z'): string
    {
        $refDim = $referenceTimeDefault !== null
            ? "<Dimension name=\"REFERENCE_TIME\" default=\"{$referenceTimeDefault}\" units=\"ISO8601\">2026-12-03T19:20:00.000Z,{$referenceTimeDefault}</Dimension>"
            : '';

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<WMS_Capabilities version="1.3.0">
  <Capability>
    <Layer>
      <Name>Radar_rv_product_1x1km_ger</Name>
      <Dimension name="time" default="current" units="ISO8601">{$timeDimension}</Dimension>
      {$refDim}
    </Layer>
  </Capability>
</WMS_Capabilities>
XML;
    }

    public function test_coverage_check_accepts_germany_and_central_europe_and_rejects_outside_locations(): void
    {
        $service = new DwdFutureFramesService;

        // Inside Germany & Central Europe
        $this->assertTrue($service->isStationInCoverage(52.52, 13.40)); // Berlin
        $this->assertTrue($service->isStationInCoverage(48.14, 11.58)); // Munich
        $this->assertTrue($service->isStationInCoverage(52.37, 4.90));  // Amsterdam
        $this->assertTrue($service->isStationInCoverage(47.37, 8.54));  // Zurich

        // Outside DWD RV radar bounds
        $this->assertFalse($service->isStationInCoverage(37.33, -121.89)); // San Jose
        $this->assertFalse($service->isStationInCoverage(51.51, -0.13));   // London
        $this->assertFalse($service->isStationInCoverage(41.90, 12.50));   // Rome
    }

    public function test_get_future_frames_parses_interval_clamps_to_utc_z_and_pins_reference_time(): void
    {
        date_default_timezone_set('Europe/Berlin');
        Carbon::setTestNow(Carbon::parse('2026-12-03 20:32:00', 'Europe/Berlin')); // 19:32 UTC

        Http::fake([
            'maps.dwd.de/*' => Http::response(
                $this->capabilitiesXml('2026-11-30T00:00:00.000Z/2026-12-03T21:25:00.000Z/PT5M', '2026-12-03T19:25:00.000Z'),
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $service = new DwdFutureFramesService;
        $result = $service->getFutureFrames(52.52, 13.40);

        $this->assertTrue($result['success']);
        $this->assertSame('dwd', $result['provider']);
        $this->assertCount(24, $result['frames']);
        $this->assertSame('2026-12-03T19:30:00Z', $result['frames'][0]['time']);
        $this->assertSame('2026-12-03T21:25:00Z', $result['frames'][23]['time']);
        $this->assertSame('DWD', $result['frames'][0]['attribution']);
        $this->assertTrue($result['frames'][0]['requires_proxy']);

        parse_str((string) parse_url($result['frames'][0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame('dwd:Radar_rv_product_1x1km_ger', $query['LAYERS'] ?? null);
        $this->assertSame('EPSG:3857', $query['CRS'] ?? null);
        $this->assertSame('2026-12-03T19:30:00Z', $query['TIME'] ?? null);
        $this->assertSame('2026-12-03T19:25:00Z', $query['DIM_REFERENCE_TIME'] ?? null);
    }

    public function test_getcapabilities_failure_is_not_cached_and_recovers_on_next_call(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 19:32:00', 'UTC'));

        Setting::setValue('station.latitude', '52.52', 'float', 'station');
        Setting::setValue('station.longitude', '13.40', 'float', 'station');

        Http::fakeSequence()
            ->push('upstream unavailable', 503)
            ->push(
                $this->capabilitiesXml('2026-11-30T00:00:00.000Z/2026-12-03T21:25:00.000Z/PT5M'),
                200,
                ['Content-Type' => 'text/xml']
            );

        $futureFrames = app(RadarFutureFramesService::class);

        $failed = $futureFrames->getFutureFrames('dwd');
        $this->assertFalse($failed['success']);
        $this->assertSame([], $failed['frames']);

        // Because failures are never cached, the immediate retry succeeds.
        $recovered = $futureFrames->getFutureFrames('dwd');
        $this->assertTrue($recovered['success']);
        $this->assertNotEmpty($recovered['frames']);
    }

    public function test_auto_provider_selects_dwd_for_german_station_and_keeps_knmi_for_dutch_station(): void
    {
        $service = app(RadarFutureFramesService::class);

        // German station with DWD enabled -> resolves to dwd.
        Setting::setValue('station.latitude', '52.52', 'float', 'station');
        Setting::setValue('station.longitude', '13.40', 'float', 'station');
        Setting::setValue('radar.nowcast_enabled', true, 'boolean', 'radar');
        Setting::setValue('opendata.dwd.enabled', true, 'boolean', 'opendata');
        $this->assertSame('dwd', $service->resolveProviderKey('auto'));

        // Dutch station with KNMI nowcast enabled -> still prefers knmi over dwd.
        Setting::setValue('station.latitude', '52.51', 'float', 'station');
        Setting::setValue('station.longitude', '4.70', 'float', 'station');
        $this->assertSame('knmi', $service->resolveProviderKey('auto'));
    }

    public function test_future_frames_api_returns_proxied_dwd_urls_and_proxy_caches_png(): void
    {
        $this->withoutMiddleware(ApiKeyMiddleware::class);
        Carbon::setTestNow(Carbon::parse('2026-12-03 19:32:00', 'UTC'));

        Setting::setValue('station.latitude', '48.14', 'float', 'station');
        Setting::setValue('station.longitude', '11.58', 'float', 'station');
        Setting::setValue('radar.widget_future_frames_enabled', true, 'boolean', 'radar');
        Setting::setValue('radar.widget_future_frames_provider', 'dwd', 'string', 'radar');

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );

        Http::fake([
            'maps.dwd.de/geoserver/dwd/Radar_rv_product_1x1km_ger/wms*' => Http::response(
                $this->capabilitiesXml('2026-11-30T00:00:00.000Z/2026-12-03T21:25:00.000Z/PT5M'),
                200,
                ['Content-Type' => 'text/xml']
            ),
            'maps.dwd.de/geoserver/dwd/wms*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
        ]);

        $response = $this->getJson('/api/weather/radar-future-frames')->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.provider', 'dwd');

        $frames = $response->json('data.frames');
        $this->assertNotEmpty($frames);
        $this->assertSame('DWD', $frames[0]['attribution']);
        $this->assertStringStartsWith('/api/radar/future-image?url=', $frames[0]['url']);
        $this->assertStringContainsString('maps.dwd.de', $frames[0]['upstream_url']);

        $imageResponse = $this->get($frames[0]['url'])->assertOk();
        $this->assertSame($png, $imageResponse->getContent());
        Storage::disk('local')->assertExists('radar-tiles/future/'.md5($frames[0]['upstream_url']).'.img');
    }

    public function test_provider_options_and_admin_radar_page_mark_dwd_as_implemented(): void
    {
        $options = collect(app(RadarFutureFramesService::class)->getProviderOptions());
        $dwd = $options->firstWhere('key', 'dwd');

        $this->assertNotNull($dwd);
        $this->assertTrue($dwd['implemented']);

        $admin = User::factory()->create(['is_admin' => true]);
        $page = $this->actingAs($admin)
            ->get(route('admin.settings.group', 'radar'))
            ->assertOk();

        $page->assertSee('DWD (Germany &amp; Central Europe)', false);
        $page->assertDontSee('DWD (Germany &amp; Central Europe) • planned', false);
    }

    public function test_admin_radar_separates_future_frames_and_collapses_knmi_when_inactive(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        // Non-NL station with KNMI off in Open Data and NOAA selected
        Setting::setValue('station.latitude', '37.6362146', 'float', 'station');
        Setting::setValue('station.longitude', '-122.126', 'float', 'station');
        Setting::setValue('opendata.knmi.enabled', false, 'boolean', 'opendata');
        Setting::setValue('opendata.noaa.enabled', true, 'boolean', 'opendata');
        Setting::setValue('radar.widget_future_frames_provider', 'noaa', 'string', 'radar');
        Setting::setValue('radar.nowcast_enabled', true, 'boolean', 'radar');

        $inactivePage = $this->actingAs($admin)
            ->get(route('admin.settings.group', ['group' => 'radar']))
            ->assertOk();

        $inactivePage->assertSee('Future Radar Frames');
        $inactivePage->assertSee('KNMI off in Open Data');
        $inactivePage->assertSee('knmiExpanded: false', false);
        $inactivePage->assertSee('Auto currently resolves to:');
        $inactivePage->assertSee('NOAA (United States)');

        // NL station with KNMI Open Data enabled -> KNMI card expands by default
        Setting::setValue('station.latitude', '52.53', 'float', 'station');
        Setting::setValue('station.longitude', '4.71', 'float', 'station');
        Setting::setValue('opendata.knmi.enabled', true, 'boolean', 'opendata');
        Setting::setValue('radar.widget_future_frames_provider', 'auto', 'string', 'radar');

        $activePage = $this->actingAs($admin)
            ->get(route('admin.settings.group', ['group' => 'radar']))
            ->assertOk();

        $activePage->assertSee('knmiExpanded: true', false);
        $activePage->assertSee('KNMI (Netherlands)');
    }
}
