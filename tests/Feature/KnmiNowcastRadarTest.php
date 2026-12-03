<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ApiKeyMiddleware;
use App\Models\Setting;
use App\Models\User;
use App\Services\OpenData\KnmiNowcastService;
use App\Services\OpenData\KnmiWmsConfig;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KnmiNowcastRadarTest extends TestCase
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

    private function capabilitiesXml(string $dimensionBody): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<WMS_Capabilities version="1.3.0">
  <Capability>
    <Layer>
      <Name>precipitationfc</Name>
      <Dimension name="time" units="ISO8601">{$dimensionBody}</Dimension>
      <Dimension name="reference_time" units="ISO8601">2026-11-26T11:35:00Z/2026-12-03T11:25:00Z/PT5M</Dimension>
    </Layer>
  </Capability>
</WMS_Capabilities>
XML;
    }

    public function test_times_are_utc_z_and_clamped_to_getcapabilities_even_when_app_timezone_is_europe_amsterdam(): void
    {
        date_default_timezone_set('Europe/Amsterdam');
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:32:00', 'Europe/Amsterdam')); // 11:32 UTC

        // KNMI's latest run ends at 13:25Z (10 minutes short of 11:30Z + 120m = 13:30Z).
        Http::fake([
            'anonymous.api.dataplatform.knmi.nl/*' => Http::response(
                $this->capabilitiesXml('2026-11-26T11:35:00Z/2026-12-03T13:25:00Z/PT5M'),
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $service = new KnmiNowcastService;
        $times = $service->getAvailableTimes();

        $this->assertNotEmpty($times);
        $this->assertSame('2026-12-03T11:30:00Z', $times[0]);
        $this->assertSame('2026-12-03T13:25:00Z', $times[count($times) - 1]);
        $this->assertCount(24, $times);

        foreach ($times as $time) {
            $this->assertStringEndsWith('Z', $time);
            $this->assertStringNotContainsString('+01:00', $time);
        }
    }

    public function test_summer_cest_app_timezone_still_produces_utc_z_timestamps(): void
    {
        date_default_timezone_set('Europe/Amsterdam');
        Carbon::setTestNow(Carbon::parse('2026-07-15 14:32:00', 'Europe/Amsterdam')); // 12:32 UTC

        Http::fake([
            'anonymous.api.dataplatform.knmi.nl/*' => Http::response(
                $this->capabilitiesXml('2026-07-08T12:25:00Z/2026-07-15T14:25:00Z/PT5M'),
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $service = new KnmiNowcastService;
        $times = $service->getAvailableTimes();

        $this->assertSame('2026-07-15T12:30:00Z', $times[0]);
        $this->assertSame('2026-07-15T14:25:00Z', $times[count($times) - 1]);
    }

    public function test_get_wms_url_normalizes_local_offset_timestamps_to_utc_z(): void
    {
        date_default_timezone_set('Europe/Amsterdam');

        $service = new KnmiNowcastService;
        $url = $service->getWmsUrl('2026-12-03T12:30:00+01:00');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('2026-12-03T11:30:00Z', $query['TIME'] ?? null);
        $this->assertSame('radar_forecast', $query['DATASET'] ?? null);
        $this->assertSame('precipitationfc', $query['LAYERS'] ?? null);

        // Zone-less timestamps must default to UTC rather than PHP's local timezone.
        $zonelessUrl = $service->getWmsUrl('2026-12-03T11:30:00');
        parse_str((string) parse_url($zonelessUrl, PHP_URL_QUERY), $zonelessQuery);
        $this->assertSame('2026-12-03T11:30:00Z', $zonelessQuery['TIME'] ?? null);
    }

    public function test_getcapabilities_failure_is_not_cached_and_falls_back_to_utc_window(): void
    {
        date_default_timezone_set('Europe/Amsterdam');
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:32:00', 'Europe/Amsterdam')); // 11:32 UTC

        Http::fakeSequence()
            ->push('upstream error', 503)
            ->push($this->capabilitiesXml('2026-11-26T11:35:00Z/2026-12-03T13:20:00Z/PT5M'), 200);

        $service = new KnmiNowcastService;

        $fallbackTimes = $service->getAvailableTimes();
        $this->assertSame('2026-12-03T11:30:00Z', $fallbackTimes[0]);
        $this->assertSame('2026-12-03T13:20:00Z', $fallbackTimes[count($fallbackTimes) - 1]);

        // Second call must retry GetCapabilities rather than serving a cached failure.
        $recovered = $service->getCapabilities();
        $this->assertNotNull($recovered);
        $this->assertSame('2026-12-03T13:20:00Z', $recovered['end']);
    }

    public function test_future_frames_api_proxies_knmi_urls_and_replaces_legacy_non_utc_cache(): void
    {
        $this->withoutMiddleware(ApiKeyMiddleware::class);
        Carbon::setTestNow(Carbon::parse('2026-12-03 11:32:00', 'UTC'));

        Setting::setValue('station.latitude', '52.51', 'float', 'station');
        Setting::setValue('station.longitude', '4.70', 'float', 'station');
        Setting::setValue('radar.nowcast_enabled', true, 'boolean', 'radar');
        Setting::setValue('radar.widget_future_frames_enabled', true, 'boolean', 'radar');
        Setting::setValue('radar.widget_future_frames_provider', 'knmi', 'string', 'radar');

        // Seed legacy +01:00 cached metadata as it existed before the fix.
        Cache::put('knmi_nowcast_metadata', [
            'times' => ['2026-12-03T12:30:00+01:00'],
            'urls' => [
                '2026-12-03T12:30:00+01:00' => 'https://anonymous.api.dataplatform.knmi.nl/wms/adaguc-server?TIME=2026-12-03T12%3A30%3A00%2B01%3A00',
            ],
        ], now()->addMinutes(30));

        Http::fake([
            'anonymous.api.dataplatform.knmi.nl/*' => Http::response(
                $this->capabilitiesXml('2026-11-26T11:35:00Z/2026-12-03T13:25:00Z/PT5M'),
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $response = $this->getJson('/api/weather/radar-future-frames')->assertOk();

        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.provider', 'knmi');

        $frames = $response->json('data.frames');
        $this->assertNotEmpty($frames);
        $this->assertSame('2026-12-03T11:30:00Z', $frames[0]['time']);
        $this->assertStringStartsWith('/api/radar/future-image?url=', $frames[0]['url']);
        $this->assertStringStartsWith('/api/radar/future-image?url=', $frames[0]['proxy_url']);
        $this->assertStringContainsString('2026-12-03T11%3A30%3A00Z', $frames[0]['upstream_url']);
    }

    public function test_radar_nowcast_api_returns_proxied_urls_and_utc_z_timestamps(): void
    {
        $this->withoutMiddleware(ApiKeyMiddleware::class);
        Carbon::setTestNow(Carbon::parse('2026-12-03 11:32:00', 'UTC'));

        Setting::setValue('radar.nowcast_enabled', true, 'boolean', 'radar');

        Http::fake([
            'anonymous.api.dataplatform.knmi.nl/*' => Http::response(
                $this->capabilitiesXml('2026-11-26T11:35:00Z/2026-12-03T13:25:00Z/PT5M'),
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $response = $this->getJson('/api/weather/radar-nowcast')->assertOk();

        $response->assertJsonPath('success', true);
        $times = $response->json('data.times');
        $urls = $response->json('data.urls');

        $this->assertSame('2026-12-03T11:30:00Z', $times[0]);
        $this->assertSame('2026-12-03T13:25:00Z', $times[count($times) - 1]);
        $this->assertStringStartsWith('/api/radar/future-image?url=', $urls[$times[0]]);
    }

    public function test_future_image_proxy_serves_knmi_png_and_falls_back_cleanly_on_xml_404(): void
    {
        $this->withoutMiddleware(ApiKeyMiddleware::class);

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );

        $okUrl = 'https://anonymous.api.dataplatform.knmi.nl/wms/adaguc-server?DATASET=radar_forecast&TIME=2026-12-03T11%3A30%3A00Z';
        $missingUrl = 'https://anonymous.api.dataplatform.knmi.nl/wms/adaguc-server?DATASET=radar_forecast&TIME=2026-12-03T13%3A35%3A00Z';

        Http::fake([
            $okUrl => Http::response($png, 200, ['Content-Type' => 'image/png']),
            $missingUrl => Http::response('<ServiceExceptionReport/>', 404, ['Content-Type' => 'text/xml']),
        ]);

        $okResponse = $this->get('/api/radar/future-image?url='.rawurlencode($okUrl))->assertOk();
        $this->assertSame($png, $okResponse->getContent());
        Storage::disk('local')->assertExists('radar-tiles/future/'.md5($okUrl).'.img');

        // Clear the anonymous pacing slot before testing the next uncached URL.
        Cache::forget('future_image_rate_'.KnmiWmsConfig::ANONYMOUS_HOST);

        $missingResponse = $this->get('/api/radar/future-image?url='.rawurlencode($missingUrl))->assertOk();
        $this->assertSame('image/png', $missingResponse->headers->get('Content-Type'));
        Storage::disk('local')->assertMissing('radar-tiles/future/'.md5($missingUrl).'.img');
    }

    public function test_anonymous_knmi_proxy_throttles_concurrent_misses_but_keeps_disk_hits_immediate(): void
    {
        $this->withoutMiddleware(ApiKeyMiddleware::class);

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );

        $firstUrl = 'https://anonymous.api.dataplatform.knmi.nl/wms/adaguc-server?DATASET=radar_forecast&TIME=2026-12-03T11%3A30%3A00Z';
        $secondUrl = 'https://anonymous.api.dataplatform.knmi.nl/wms/adaguc-server?DATASET=radar_forecast&TIME=2026-12-03T11%3A35%3A00Z';

        Http::fake([
            'anonymous.api.dataplatform.knmi.nl/*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
        ]);

        // 1. First uncached miss hits KNMI and caches on disk.
        $this->get('/api/radar/future-image?url='.rawurlencode($firstUrl))->assertOk();
        $this->assertCount(1, Http::recorded());

        // 2. Immediate repeat for the same URL is served from disk (200 OK, no upstream hit).
        $this->get('/api/radar/future-image?url='.rawurlencode($firstUrl))
            ->assertOk()
            ->assertHeader('X-Cache', 'HIT');
        $this->assertCount(1, Http::recorded());

        // 3. Immediate miss for a second anonymous URL is deferred with retryable 503 (not 200 transparent pixel).
        $deferred = $this->get('/api/radar/future-image?url='.rawurlencode($secondUrl))
            ->assertStatus(503);
        $this->assertNotNull($deferred->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $deferred->headers->get('Cache-Control'));
        $this->assertCount(1, Http::recorded());

        // 4. Once the pacing window clears, retrying the deferred URL succeeds.
        Cache::forget('future_image_rate_'.KnmiWmsConfig::ANONYMOUS_HOST);
        $this->get('/api/radar/future-image?url='.rawurlencode($secondUrl))->assertOk();
        $this->assertCount(2, Http::recorded());
    }

    public function test_future_image_proxy_backs_off_after_knmi_quota_403(): void
    {
        $this->withoutMiddleware(ApiKeyMiddleware::class);

        $firstUrl = 'https://anonymous.api.dataplatform.knmi.nl/wms/adaguc-server?DATASET=radar_forecast&TIME=2026-12-03T11%3A30%3A00Z';
        $secondUrl = 'https://anonymous.api.dataplatform.knmi.nl/wms/adaguc-server?DATASET=radar_forecast&TIME=2026-12-03T11%3A35%3A00Z';

        Http::fake([
            'anonymous.api.dataplatform.knmi.nl/*' => Http::response(
                ['error' => 'Quota exceeded'],
                403,
                ['Content-Type' => 'application/json']
            ),
        ]);

        $this->get('/api/radar/future-image?url='.rawurlencode($firstUrl))
            ->assertStatus(503)
            ->assertHeader('Retry-After', '60');

        // Clear rate slot to specifically verify the 60s host backoff blocks upstream calls.
        Cache::forget('future_image_rate_'.KnmiWmsConfig::ANONYMOUS_HOST);

        $this->get('/api/radar/future-image?url='.rawurlencode($secondUrl))
            ->assertStatus(503)
            ->assertHeader('Retry-After', '60');

        // Only the first request hit KNMI; the second respected the 60s host backoff.
        $this->assertCount(1, Http::recorded());
    }

    public function test_configured_knmi_wms_api_key_uses_authenticated_endpoint_with_raw_authorization_header(): void
    {
        $this->withoutMiddleware(ApiKeyMiddleware::class);
        Carbon::setTestNow(Carbon::parse('2026-12-03 11:32:00', 'UTC'));

        $apiKey = 'eyJtest-knmi-wms-secret-key';
        KnmiWmsConfig::saveApiKey($apiKey);
        Setting::setValue('radar.nowcast_enabled', true, 'boolean', 'radar');

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );

        Http::fake([
            'api.dataplatform.knmi.nl/*' => function (HttpClientRequest $request) use ($png) {
                if (str_contains($request->url(), 'REQUEST=GetCapabilities')) {
                    return Http::response(
                        $this->capabilitiesXml('2026-11-26T11:35:00Z/2026-12-03T13:25:00Z/PT5M'),
                        200,
                        ['Content-Type' => 'text/xml']
                    );
                }

                return Http::response($png, 200, ['Content-Type' => 'image/png']);
            },
        ]);

        $nowcastResponse = $this->getJson('/api/weather/radar-nowcast')->assertOk();
        $this->assertStringNotContainsString($apiKey, $nowcastResponse->getContent());

        $times = $nowcastResponse->json('data.times');
        $proxiedUrl = $nowcastResponse->json('data.urls.'.$times[0]);
        $this->assertStringStartsWith('/api/radar/future-image?url=', $proxiedUrl);
        $this->assertStringContainsString('api.dataplatform.knmi.nl', $proxiedUrl);
        $this->assertStringNotContainsString('anonymous.api.dataplatform.knmi.nl', $proxiedUrl);

        $imageResponse = $this->get($proxiedUrl)->assertOk();
        $this->assertSame($png, $imageResponse->getContent());

        // Both GetCapabilities and GetMap must send the raw key in Authorization (no "Bearer " prefix).
        Http::assertSentCount(2);
        Http::assertSent(fn (HttpClientRequest $request): bool => str_contains($request->url(), 'api.dataplatform.knmi.nl')
            && $request->header('Authorization') === [$apiKey]);
    }

    public function test_proxy_does_not_call_authenticated_knmi_host_without_configured_key(): void
    {
        $this->withoutMiddleware(ApiKeyMiddleware::class);

        $authUrl = 'https://api.dataplatform.knmi.nl/wms/adaguc-server?DATASET=radar_forecast&TIME=2026-12-03T11%3A30%3A00Z';

        Http::fake();

        $response = $this->get('/api/radar/future-image?url='.rawurlencode($authUrl))->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        Http::assertNothingSent();
    }

    public function test_satellite_wms_map_proxies_authenticated_knmi_urls_without_exposing_key(): void
    {
        $this->withoutMiddleware(ApiKeyMiddleware::class);

        $apiKey = 'eyJsatellite-knmi-wms-key';
        KnmiWmsConfig::saveApiKey($apiKey);
        Setting::setValue('satellite.wms_enabled', true, 'boolean', 'satellite');

        $response = $this->getJson('/api/weather/wms-map?layer=lwe_precipitation_rate')->assertOk();
        $this->assertStringNotContainsString($apiKey, $response->getContent());

        $url = (string) $response->json('data.url');
        $legendUrl = (string) $response->json('data.legend_url');

        $this->assertStringStartsWith('/api/radar/future-image?url=', $url);
        $this->assertStringContainsString('api.dataplatform.knmi.nl', $url);
        $this->assertStringStartsWith('/api/radar/future-image?url=', $legendUrl);
        $this->assertStringContainsString('api.dataplatform.knmi.nl', $legendUrl);
    }

    public function test_admin_radar_settings_encrypts_preserves_and_clears_knmi_wms_api_key(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        // Seed anonymous cached metadata + backoff to verify key update clears them.
        Cache::put('knmi_nowcast_metadata', [
            'times' => ['2026-12-03T11:30:00Z'],
            'urls' => [
                '2026-12-03T11:30:00Z' => 'https://anonymous.api.dataplatform.knmi.nl/wms/adaguc-server?TIME=2026-12-03T11%3A30%3A00Z',
            ],
        ], now()->addMinutes(30));
        Cache::put('future_image_backoff_anonymous.api.dataplatform.knmi.nl', true, now()->addSeconds(60));

        // 1. Save new key via admin radar settings.
        $this->actingAs($admin)
            ->post(route('admin.settings.update', 'radar'), [
                'radar_nowcast_enabled' => '1',
                'knmi_wms_api_key' => 'eyJadmin-saved-key',
            ])
            ->assertRedirect();

        $row = Setting::find(KnmiWmsConfig::SETTING_KEY);
        $this->assertNotNull($row);
        $this->assertSame('encrypted', $row->type);
        $this->assertNotSame('eyJadmin-saved-key', $row->value);
        $this->assertSame('eyJadmin-saved-key', KnmiWmsConfig::apiKey());
        $this->assertSame(KnmiWmsConfig::AUTHENTICATED_BASE_URL, KnmiWmsConfig::baseUrl());
        $this->assertFalse(Cache::has('knmi_nowcast_metadata'));
        $this->assertFalse(Cache::has('future_image_backoff_anonymous.api.dataplatform.knmi.nl'));

        // 2. Submitting blank or masked key preserves the existing encrypted key.
        $this->actingAs($admin)
            ->post(route('admin.settings.update', 'radar'), [
                'radar_nowcast_enabled' => '1',
                'knmi_wms_api_key' => '',
            ])
            ->assertRedirect();
        $this->assertSame('eyJadmin-saved-key', KnmiWmsConfig::apiKey());

        $this->actingAs($admin)
            ->post(route('admin.settings.update', 'radar'), [
                'radar_nowcast_enabled' => '1',
                'knmi_wms_api_key' => '********',
            ])
            ->assertRedirect();
        $this->assertSame('eyJadmin-saved-key', KnmiWmsConfig::apiKey());

        // 3. Clearing reverts to anonymous access.
        $this->actingAs($admin)
            ->post(route('admin.settings.update', 'radar'), [
                'radar_nowcast_enabled' => '1',
                'knmi_wms_api_key_clear' => '1',
            ])
            ->assertRedirect();
        $this->assertNull(KnmiWmsConfig::apiKey());
        $this->assertSame(KnmiWmsConfig::ANONYMOUS_BASE_URL, KnmiWmsConfig::baseUrl());
    }

    public function test_admin_radar_and_satellite_pages_render_knmi_key_field_without_exposing_saved_secret(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $secret = 'eyJsuper-secret-knmi-wms-key';
        KnmiWmsConfig::saveApiKey($secret);

        $radarPage = $this->actingAs($admin)
            ->get(route('admin.settings.group', 'radar'))
            ->assertOk();
        $radarPage->assertSee('name="knmi_wms_api_key"', false);
        $radarPage->assertSee('name="knmi_wms_api_key_clear"', false);
        $radarPage->assertSee('https://developer.dataplatform.knmi.nl/register', false);
        $radarPage->assertSee('https://developer.dataplatform.knmi.nl/apis', false);
        $radarPage->assertDontSee($secret);

        $satellitePage = $this->actingAs($admin)
            ->get(route('admin.settings.group', 'satellite'))
            ->assertOk();
        $satellitePage->assertSee('name="knmi_wms_api_key"', false);
        $satellitePage->assertSee('name="knmi_wms_api_key_clear"', false);
        $satellitePage->assertSee('https://developer.dataplatform.knmi.nl/register', false);
        $satellitePage->assertSee('https://developer.dataplatform.knmi.nl/apis', false);
        $satellitePage->assertDontSee($secret);
    }

    public function test_radar_page_renders_dynamic_per_frame_provider_badge(): void
    {
        Setting::setValue('radar.provider', 'rainviewer', 'string', 'radar');
        Setting::setValue('radar.rainviewer_mode', 'api', 'string', 'radar');

        $page = $this->get('/radar')->assertOk();
        $page->assertSee('activeFrameProviderLabel', false);
        $page->assertSee('activeFrameIsForecast', false);
        $page->assertSee('getFrameProviderLabel', false);
    }
}
