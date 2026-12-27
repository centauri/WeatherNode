<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Models\Setting;
use App\Models\WeatherReading;
use App\Services\Weather\Supplemental\SupplementalFeedPoller;
use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Support\SupplementalFeeds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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
            'config' => ['token' => 'eco1key'],
            'stale_minutes' => 15,
            'mappings' => [],
        ]);

        $this->post('/api/ecowitt/receive/eco1key', [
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
            'config' => ['token' => 'eco1key'],
            'stale_minutes' => 15,
            'mappings' => [],
        ]);

        $this->post('/api/ecowitt/receive/eco1key', [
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
            'config' => ['token' => 'eco1key'],
            'stale_minutes' => 15,
            'mappings' => [],
        ]);

        $this->post('/api/ecowitt/receive/eco1key', [
            'stationtype' => 'GW2000A',
            'model' => 'GW2000A',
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

    public function test_a_second_ecowitt_console_reaches_its_own_feed_next_to_an_ecowitt_primary(): void
    {
        Setting::setValue('livedata.format', 'ecoLcl', 'select', 'livedata');
        Setting::setValue('ecowitt.data_source', 'push', 'select', 'ecowitt');
        Setting::setValue('ecowitt.passkey', base64_encode('PRIMARY'), 'string', 'ecowitt');
        $this->saveEcowittFeed('eco1', 'keyone');
        $this->saveEcowittFeed('eco2', 'keytwo');

        $this->post('/api/ecowitt/receive/keytwo', ['PASSKEY' => 'SECOND', 'tempf' => '68.0'])->assertOk();

        $store = app(SupplementalFeedStore::class);
        $this->assertNull($store->get('eco1'));
        $this->assertSame(['temperature' => 20.0], $store->get('eco2')['fields']);
        $this->assertSame(0, WeatherReading::query()->count());

        $this->post('/api/ecowitt/receive', ['PASSKEY' => 'PRIMARY', 'tempf' => '50.0'])->assertOk();
        $this->assertSame(10.0, WeatherReading::query()->sole()->temperature);
    }

    public function test_the_console_of_a_disabled_feed_does_not_become_the_primary(): void
    {
        Setting::setValue('livedata.format', 'ecoLcl', 'select', 'livedata');
        Setting::setValue('ecowitt.data_source', 'push', 'select', 'ecowitt');
        $this->saveEcowittFeed('eco1', 'keyone', false);

        $this->post('/api/ecowitt/receive/keyone', ['PASSKEY' => 'SECOND', 'tempf' => '68.0'])->assertForbidden();

        $this->assertSame(0, WeatherReading::query()->count());
    }

    public function test_a_wu_upload_without_values_keeps_the_last_snapshot(): void
    {
        SupplementalFeeds::save(['id' => 'wu1', 'type' => SupplementalFeeds::TYPE_WU_PUSH, 'config' => ['station_key' => 'k']]);
        app(SupplementalFeedStore::class)->put('wu1', ['temperature' => 20.0]);

        $this->get('/api/wu/receive?PASSWORD=k&tempf=-9999&softwaretype=weewx')->assertStatus(400);

        $this->assertSame(['temperature' => 20.0], app(SupplementalFeedStore::class)->get('wu1')['fields']);
    }

    public function test_an_ecowitt_cloud_feed_works_next_to_another_primary(): void
    {
        Setting::setValue('livedata.format', 'weewx', 'select', 'livedata');
        Setting::setValue('ecowitt.application_key', 'app', 'string', 'ecowitt');
        Setting::setValue('ecowitt.api_key', 'api', 'string', 'ecowitt');
        Setting::setValue('ecowitt.mac_address', 'AA:BB', 'string', 'ecowitt');
        Http::fake(['*' => Http::response(['code' => 0, 'msg' => 'success', 'data' => [
            'outdoor' => ['temperature' => ['time' => (string) now()->timestamp, 'unit' => '℃', 'value' => '12.3']],
        ]])]);

        $fields = app(SupplementalFeedPoller::class)->fetchAndStage(['id' => 'c1', 'type' => 'ecowittAPI']);

        $this->assertEqualsWithDelta(12.3, $fields['temperature'], 0.05);
    }

    public function test_slow_feeds_do_not_hold_up_the_primary_for_long(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $id) {
            SupplementalFeeds::save(['id' => $id, 'type' => SupplementalFeeds::TYPE_JSON_PULL, 'config' => ['url' => "http://192.168.1.10/{$id}.json"]]);
        }
        Http::fake(function () {
            $this->travel(10)->seconds();

            return Http::response(null, 504);
        });

        app(SupplementalFeedPoller::class)->pollAll();
        Http::assertSentCount(2);

        // The two that failed now wait for the two that had no turn.
        app(SupplementalFeedPoller::class)->pollAll();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/d.json'));
    }

    private function saveEcowittFeed(string $id, string $token, bool $enabled = true): void
    {
        SupplementalFeeds::save([
            'id' => $id,
            'enabled' => $enabled,
            'type' => SupplementalFeeds::TYPE_ECOWITT_PUSH,
            'config' => ['token' => $token],
        ]);
    }
}
