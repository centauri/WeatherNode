<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Models\Setting;
use App\Models\WeatherReading;
use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Support\SupplementalFeeds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SupplementalSecondarySourcesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Setting::setValue('livedata.format', 'ecoLcl', 'select', 'livedata');
        Setting::setValue('ecowitt.data_source', 'push', 'select', 'ecowitt');
    }

    public function test_wu_push_stages_when_not_primary(): void
    {
        SupplementalFeeds::save([
            'id' => 'wu1',
            'name' => 'WeeWX secondary',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_WU_PUSH,
            'config' => ['station_key' => 'secondary-key'],
            'stale_minutes' => 15,
            'mappings' => [],
        ]);

        $this->get('/api/wu/receive?'.http_build_query([
            'PASSWORD' => 'secondary-key',
            'tempf' => '68.0',
            'humidity' => '55',
            'dateutc' => 'now',
        ]))->assertOk()->assertSee('success');

        $this->assertSame(0, WeatherReading::query()->count());
        $snapshot = app(SupplementalFeedStore::class)->get('wu1');
        $this->assertNotNull($snapshot);
        $this->assertEqualsWithDelta(20.0, $snapshot['fields']['temperature'], 0.1);
    }

    public function test_wu_push_rejects_when_not_primary_and_no_matching_feed(): void
    {
        $this->get('/api/wu/receive?'.http_build_query([
            'PASSWORD' => 'anything',
            'tempf' => '68.0',
            'dateutc' => 'now',
        ]))->assertForbidden();
    }

    public function test_ecowitt_push_stages_when_configured_as_supplemental_only(): void
    {
        Setting::setValue('livedata.format', 'wu', 'select', 'livedata');

        SupplementalFeeds::save([
            'id' => 'eco1',
            'name' => 'Ecowitt extras',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_ECOWITT_PUSH,
            'config' => [],
            'stale_minutes' => 15,
            'mappings' => [],
        ]);

        $this->post('/api/ecowitt/receive', [
            'tempf' => '68.0',
            'humidity' => '55',
            'dateutc' => now()->utc()->format('Y-m-d H:i:s'),
        ])->assertOk()->assertSee('OK');

        $this->assertSame(0, WeatherReading::query()->count());
        $snapshot = app(SupplementalFeedStore::class)->get('eco1');
        $this->assertNotNull($snapshot);
        $this->assertEqualsWithDelta(20.0, $snapshot['fields']['temperature'], 0.1);
    }

    public function test_ecowitt_supplemental_push_without_outdoor_sensor_is_staged(): void
    {
        Setting::setValue('livedata.format', 'wu', 'select', 'livedata');

        SupplementalFeeds::save([
            'id' => 'eco1',
            'name' => 'Ecowitt channels',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_ECOWITT_PUSH,
            'config' => [],
            'stale_minutes' => 15,
            'mappings' => [],
        ]);

        $this->post('/api/ecowitt/receive', [
            'temp1f' => '68.0',
            'humidity1' => '55',
            'dateutc' => now()->utc()->format('Y-m-d H:i:s'),
        ])->assertOk()->assertSee('OK');

        $snapshot = app(SupplementalFeedStore::class)->get('eco1');
        $this->assertNotNull($snapshot);
        $this->assertArrayNotHasKey('temperature', $snapshot['fields']);
        $this->assertEqualsWithDelta(20.0, $snapshot['fields']['temp_1'], 0.1);
        $this->assertSame(55, (int) $snapshot['fields']['humidity_1']);
    }

    public function test_ecowitt_supplemental_push_with_no_sensor_values_is_rejected(): void
    {
        Setting::setValue('livedata.format', 'wu', 'select', 'livedata');

        SupplementalFeeds::save([
            'id' => 'eco1',
            'name' => 'Ecowitt channels',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_ECOWITT_PUSH,
            'config' => [],
            'stale_minutes' => 15,
            'mappings' => [],
        ]);

        $this->post('/api/ecowitt/receive', [
            'dateutc' => now()->utc()->format('Y-m-d H:i:s'),
        ])->assertStatus(400);

        $this->assertNull(app(SupplementalFeedStore::class)->get('eco1'));
    }

    public function test_ecowitt_primary_push_still_needs_outdoor_temperature(): void
    {
        Setting::setValue('livedata.format', 'ecoLcl', 'select', 'livedata');
        Setting::setValue('ecowitt.data_source', 'push', 'select', 'ecowitt');

        $this->post('/api/ecowitt/receive', [
            'temp1f' => '68.0',
            'dateutc' => now()->utc()->format('Y-m-d H:i:s'),
        ])->assertStatus(400);

        $this->assertSame(0, WeatherReading::query()->count());
    }

    public function test_ecowitt_push_is_rejected_when_neither_primary_nor_supplemental(): void
    {
        Setting::setValue('livedata.format', 'wu', 'select', 'livedata');

        $this->post('/api/ecowitt/receive', [
            'tempf' => '68.0',
            'humidity' => '55',
            'dateutc' => now()->utc()->format('Y-m-d H:i:s'),
        ])->assertForbidden();
    }

    public function test_local_file_supplemental_feed_is_polled_during_weather_fetch(): void
    {
        Setting::setValue('livedata.format', 'ecoLcl', 'select', 'livedata');
        Setting::setValue('ecowitt.data_source', 'push', 'select', 'ecowitt');

        // Seed a primary reading so weather:fetch --save has something to summarize.
        WeatherReading::query()->create([
            'recorded_at' => now(),
            'temperature' => 18.0,
            'humidity' => 50,
        ]);

        $path = storage_path('app/test-realtime.txt');
        // Minimal realtime.txt: date time temp humidity ... with enough fields.
        $parts = array_fill(0, 56, '0');
        $parts[0] = now()->format('Y-m-d');
        $parts[1] = now()->format('H:i:s');
        $parts[2] = '21.5'; // temp
        $parts[3] = '57'; // humidity
        $parts[13] = 'km/h';
        $parts[14] = 'C';
        $parts[15] = 'hpa';
        $parts[16] = 'mm';
        file_put_contents($path, implode(' ', $parts)."\n");

        SupplementalFeeds::save([
            'id' => 'file1',
            'name' => 'WeeWX file',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_LOCAL_FILE,
            'config' => [
                'format' => 'weewx',
                'fetch_mode' => 'file',
                'file_path' => $path,
                'api_url' => '',
            ],
            'stale_minutes' => 15,
            'mappings' => [],
        ]);

        $this->artisan('weather:fetch', ['--save' => true])->assertSuccessful();

        $snapshot = app(SupplementalFeedStore::class)->get('file1');
        $this->assertNotNull($snapshot);
        $this->assertSame(21.5, $snapshot['fields']['temperature']);

        @unlink($path);
    }
}
