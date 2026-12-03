<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Setting;
use App\Models\User;
use App\Services\Alerts\AlertAggregatorService;
use App\Services\Alerts\AlertServiceFactory;
use App\Services\Alerts\DwdAlertService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DwdAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-03T18:00:00Z'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sampleJsonpFeed(): string
    {
        $nowMs = Carbon::now('UTC')->timestamp * 1000;
        $futureEndMs = Carbon::now('UTC')->addHours(4)->timestamp * 1000;
        $pastEndMs = Carbon::now('UTC')->subMinutes(30)->timestamp * 1000;

        $payload = [
            'time' => $nowMs,
            'warnings' => [
                '109162000' => [
                    [
                        'state' => 'Bayern',
                        'stateShort' => 'BY',
                        'regionName' => 'Stadt München',
                        'type' => 1,
                        'level' => 3,
                        'event' => 'STURMBÖEN',
                        'headline' => 'Amtliche WARNUNG vor STURMBÖEN',
                        'description' => 'Es treten Sturmböen mit Geschwindigkeiten bis 75 km/h auf.',
                        'instruction' => 'Sichern Sie lose Gegenstände.',
                        'start' => $nowMs,
                        'end' => $futureEndMs,
                    ],
                    [
                        'state' => 'Bayern',
                        'stateShort' => 'BY',
                        'regionName' => 'Stadt München',
                        'type' => 5,
                        'level' => 1,
                        'event' => 'VORABINFORMATION',
                        'headline' => 'Vorabinformation',
                        'description' => 'Minor advisory',
                        'start' => $nowMs,
                        'end' => $futureEndMs,
                    ],
                    [
                        'state' => 'Bayern',
                        'stateShort' => 'BY',
                        'regionName' => 'Stadt München',
                        'type' => 4,
                        'level' => 2,
                        'event' => 'NEBEL',
                        'headline' => 'Amtliche WARNUNG vor NEBEL',
                        'description' => 'Expired warning',
                        'start' => $pastEndMs - 3600000,
                        'end' => $pastEndMs,
                    ],
                ],
                '109184000' => [
                    [
                        'state' => 'Bayern',
                        'stateShort' => 'BY',
                        'regionName' => 'Kreis München',
                        'type' => 1,
                        'level' => 3,
                        'event' => 'STURMBÖEN',
                        'headline' => 'Amtliche WARNUNG vor STURMBÖEN',
                        'description' => 'Es treten Sturmböen mit Geschwindigkeiten bis 75 km/h auf.',
                        'instruction' => 'Sichern Sie lose Gegenstände.',
                        'start' => $nowMs,
                        'end' => $futureEndMs + 3600000,
                    ],
                ],
                '103401000' => [
                    [
                        'state' => 'Niedersachsen',
                        'stateShort' => 'NS',
                        'regionName' => 'Stadt Delmenhorst',
                        'type' => 5,
                        'level' => 2,
                        'event' => 'FROST',
                        'headline' => 'Amtliche WARNUNG vor FROST',
                        'description' => 'Es tritt leichter Frost um 0 °C auf.',
                        'start' => $nowMs,
                        'end' => $futureEndMs,
                    ],
                ],
                '111000000' => [
                    [
                        'state' => 'Brandenburg',
                        'stateShort' => 'BB',
                        'regionName' => 'Stadt Berlin',
                        'type' => 0,
                        'level' => 4,
                        'event' => 'SCHWERES GEWITTER',
                        'headline' => 'Amtliche UNWETTERWARNUNG vor SCHWEREM GEWITTER',
                        'description' => 'Schweres Gewitter mit Orkanböen.',
                        'start' => $nowMs,
                        'end' => $futureEndMs,
                    ],
                ],
            ],
            'vorabInformation' => [],
        ];

        return 'warnWetter.loadWarnings('.json_encode($payload).');';
    }

    public function test_strips_jsonp_wrapper_filters_by_state_deduplicates_and_excludes_expired_and_minor(): void
    {
        Http::fake([
            'www.dwd.de/*' => Http::response($this->sampleJsonpFeed(), 200),
        ]);

        Setting::setValue('alerts.source', 'dwd', 'select', 'alerts');
        Setting::setValue('alerts.dwd_state', 'BY', 'string', 'alerts');
        Setting::setValue('alerts.dwd_region', '', 'string', 'alerts');

        $service = AlertServiceFactory::make();
        $this->assertInstanceOf(DwdAlertService::class, $service);

        // fetchAlerts includes level 1 minor advisory, excludes expired & other states, deduplicates storm across Stadt + Kreis München
        $all = $service->fetchAlerts();
        $this->assertIsArray($all);
        $this->assertCount(2, $all);

        // getActiveAlerts filters to severity >= 2
        $active = $service->getActiveAlerts();
        $this->assertCount(1, $active);
        $this->assertSame('Amtliche WARNUNG vor STURMBÖEN', $active[0]['title']);
        $this->assertSame('wind', $active[0]['warning_type']);
        $this->assertSame(3, $active[0]['severity']);
        $this->assertSame('#F19E39', $active[0]['severity_color']);
        $this->assertSame('dwd', $active[0]['source']);
        $this->assertSame('DWD', $active[0]['source_label']);
        $this->assertSame('Stadt München, Kreis München', $active[0]['areas']);
    }

    public function test_filters_by_exact_warncell_id_and_by_district_name(): void
    {
        Http::fake([
            'www.dwd.de/*' => Http::response($this->sampleJsonpFeed(), 200),
        ]);

        // Exact 9-digit WarnCell ID ignores state filter
        $byCell = (new DwdAlertService('BY', '103401000'))->getActiveAlerts();
        $this->assertCount(1, $byCell);
        $this->assertSame('low-temperature', $byCell[0]['warning_type']);
        $this->assertSame(2, $byCell[0]['severity']);
        $this->assertSame('#FBEA55', $byCell[0]['severity_color']);
        $this->assertSame('Stadt Delmenhorst', $byCell[0]['areas']);

        // Berlin stateShort fallback via WarnCell prefix 111
        $berlin = (new DwdAlertService('BE', ''))->getActiveAlerts();
        $this->assertCount(1, $berlin);
        $this->assertSame('thunderstorm', $berlin[0]['warning_type']);
        $this->assertSame(4, $berlin[0]['severity']);
        $this->assertSame('#BB2739', $berlin[0]['severity_color']);

        // Substring filter on district name
        $stadtOnly = (new DwdAlertService('BY', 'Stadt München'))->getActiveAlerts();
        $this->assertCount(1, $stadtOnly);
        $this->assertSame('Stadt München', $stadtOnly[0]['areas']);
    }

    public function test_upstream_failure_returns_null_and_is_not_cached(): void
    {
        Http::fake([
            'www.dwd.de/*' => Http::sequence()
                ->push('Service Unavailable', 503)
                ->push($this->sampleJsonpFeed(), 200),
        ]);

        $service = new DwdAlertService('NS', '');

        $this->assertNull($service->fetchAlerts());
        $this->assertFalse(Cache::has(DwdAlertService::FEED_CACHE_KEY));

        $recovered = $service->getActiveAlerts();
        $this->assertCount(1, $recovered);
        $this->assertSame('Amtliche WARNUNG vor FROST', $recovered[0]['title']);
    }

    public function test_alert_aggregator_and_api_report_dwd_source_label_and_region(): void
    {
        Http::fake([
            'www.dwd.de/*' => Http::response($this->sampleJsonpFeed(), 200),
        ]);

        Setting::setValue('alerts.enabled', '1', 'boolean', 'alerts');
        Setting::setValue('alerts.source', 'dwd', 'select', 'alerts');
        Setting::setValue('alerts.dwd_state', 'BY', 'string', 'alerts');
        Setting::setValue('alerts.dwd_region', 'Stadt München', 'string', 'alerts');

        $alerts = (new DwdAlertService())->getActiveAlerts();
        Cache::put('weather_alerts', $alerts, now()->addMinutes(15));

        $aggregated = app(AlertAggregatorService::class)->getAll();
        $dwdAlerts = array_values(array_filter($aggregated, static fn (array $a): bool => ($a['source'] ?? '') === 'dwd'));

        $this->assertCount(1, $dwdAlerts);
        $this->assertSame('DWD', $dwdAlerts[0]['source_label']);

        $plainKey = 'test_'.bin2hex(random_bytes(12));
        ApiKey::query()->create([
            'name' => 'Test alerts key',
            'key_hash' => hash('sha256', $plainKey),
            'key_prefix' => substr($plainKey, 0, 8),
            'key_encrypted' => null,
            'is_public' => false,
        ]);

        $response = $this->withHeaders(['X-API-Key' => $plainKey])
            ->getJson('/api/data/alerts')
            ->assertOk();
        $response->assertJsonPath('source', 'dwd');
        $response->assertJsonPath('region', 'Stadt München');
        $response->assertJsonPath('alerts.0.source_label', 'DWD');

        $page = $this->get(route('alerts'))->assertOk();
        $page->assertSee('Stadt München');
        $page->assertSee('DWD');
        $page->assertSee('Amtliche WARNUNG vor STURMBÖEN');
    }

    public function test_admin_alerts_page_renders_and_saves_dwd_configuration(): void
    {
        Http::fake([
            'www.dwd.de/*' => Http::response($this->sampleJsonpFeed(), 200),
        ]);

        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.settings.alerts.update'), [
                'alerts_enabled' => '1',
                'source' => 'dwd',
                'dwd_state' => 'NRW',
                'dwd_region' => 'Köln',
            ])
            ->assertRedirect(route('admin.settings.alerts'));

        $this->assertSame('dwd', Setting::getValue('alerts.source'));
        $this->assertSame('NRW', Setting::getValue('alerts.dwd_state'));
        $this->assertSame('Köln', Setting::getValue('alerts.dwd_region'));

        $page = $this->actingAs($admin)
            ->get(route('admin.settings.alerts'))
            ->assertOk();

        $page->assertSee('DWD (Germany)');
        $page->assertSee('DWD Configuration');
        $page->assertSee('Service Connected');
    }

    public function test_stale_meteoalarm_region_name_does_not_override_dwd_region_label(): void
    {
        Setting::setValue('alerts.source', 'dwd', 'select', 'alerts');
        Setting::setValue('alerts.region_name', 'Noord-Holland', 'string', 'alerts');
        Setting::setValue('alerts.region_code', 'NL011', 'string', 'alerts');
        Setting::setValue('alerts.dwd_state', 'BY', 'string', 'alerts');
        Setting::setValue('alerts.dwd_region', 'Stadt München', 'string', 'alerts');

        $this->assertSame('Stadt München', AlertServiceFactory::configuredRegionLabel());

        Setting::setValue('alerts.dwd_region', '', 'string', 'alerts');
        $this->assertSame('Bayern', AlertServiceFactory::configuredRegionLabel());
    }

    public function test_rejects_non_array_warnings_payload_and_keeps_distinct_descriptions_separate(): void
    {
        $this->assertNull(DwdAlertService::decodeJsonpPayload('warnWetter.loadWarnings({"warnings":null});'));
        $this->assertNull(DwdAlertService::decodeJsonpPayload('warnWetter.loadWarnings({"warnings":"invalid"});'));

        $nowMs = Carbon::now('UTC')->timestamp * 1000;
        $futureEndMs = Carbon::now('UTC')->addHours(4)->timestamp * 1000;
        $payload = [
            'time' => $nowMs,
            'warnings' => [
                '109162000' => [
                    [
                        'state' => 'Bayern',
                        'stateShort' => 'BY',
                        'regionName' => 'Stadt München',
                        'type' => 1,
                        'level' => 3,
                        'event' => 'STURMBÖEN',
                        'headline' => 'Amtliche WARNUNG vor STURMBÖEN',
                        'description' => 'Böen bis 75 km/h im Flachland.',
                        'instruction' => 'Sichern Sie lose Gegenstände.',
                        'start' => $nowMs,
                        'end' => $futureEndMs,
                    ],
                ],
                '109180000' => [
                    [
                        'state' => 'Bayern',
                        'stateShort' => 'BY',
                        'regionName' => 'Kreis Garmisch-Partenkirchen',
                        'type' => 1,
                        'level' => 3,
                        'event' => 'STURMBÖEN',
                        'headline' => 'Amtliche WARNUNG vor STURMBÖEN',
                        'description' => 'Schwere Sturmböen bis 100 km/h in Gipfellagen.',
                        'instruction' => 'Meiden Sie Berglagen.',
                        'start' => $nowMs,
                        'end' => $futureEndMs,
                    ],
                ],
            ],
        ];

        Http::fake([
            'www.dwd.de/*' => Http::response('warnWetter.loadWarnings('.json_encode($payload).');', 200),
        ]);

        $alerts = (new DwdAlertService('BY', ''))->getActiveAlerts();
        $this->assertCount(2, $alerts);
    }

    public function test_poller_preserves_cached_alerts_on_dwd_outage_and_save_preserves_or_refreshes_cache(): void
    {
        Setting::setValue('alerts.enabled', '1', 'boolean', 'alerts');
        Setting::setValue('alerts.source', 'dwd', 'select', 'alerts');
        Setting::setValue('alerts.dwd_state', 'BY', 'string', 'alerts');
        Setting::setValue('alerts.dwd_region', '', 'string', 'alerts');

        $existing = [[
            'title' => 'Existing Storm Warning',
            'severity' => 3,
            'source' => 'dwd',
            'source_label' => 'DWD',
        ]];
        Cache::put('weather_alerts', $existing, now()->addMinutes(15));

        // DWD outage during scheduled poll -> keeps existing weather_alerts cache instead of overwriting with []
        // Subsequent state change -> invalidates old alerts and immediately repopulates from the recovered feed
        Http::fake([
            'www.dwd.de/*' => Http::sequence()
                ->push('Service Unavailable', 503)
                ->push($this->sampleJsonpFeed(), 200),
        ]);

        $this->artisan('weather:poll-external', ['--source' => 'alerts'])
            ->assertFailed();

        $this->assertSame($existing, Cache::get('weather_alerts'));

        // Saving unchanged enabled config must NOT wipe existing weather_alerts
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)
            ->post(route('admin.settings.alerts.update'), [
                'alerts_enabled' => '1',
                'source' => 'dwd',
                'dwd_state' => 'BY',
                'dwd_region' => '',
            ])
            ->assertRedirect(route('admin.settings.alerts'));

        $this->assertSame($existing, Cache::get('weather_alerts'));

        // Changing DWD state invalidates old alerts and immediately repopulates fresh warnings when feed succeeds
        $this->actingAs($admin)
            ->post(route('admin.settings.alerts.update'), [
                'alerts_enabled' => '1',
                'source' => 'dwd',
                'dwd_state' => 'NS',
                'dwd_region' => '',
            ])
            ->assertRedirect(route('admin.settings.alerts'));

        $refreshed = Cache::get('weather_alerts');
        $this->assertIsArray($refreshed);
        $this->assertCount(1, $refreshed);
        $this->assertSame('Amtliche WARNUNG vor FROST', $refreshed[0]['title']);
    }
}
