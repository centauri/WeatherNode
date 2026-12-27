<?php

declare(strict_types=1);

namespace Tests\Unit\Weather;

use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Services\Weather\Supplemental\SupplementalSensorMerger;
use App\Support\SupplementalFeeds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SupplementalSensorMergerTest extends TestCase
{
    use RefreshDatabase;

    private SupplementalFeedStore $store;

    private SupplementalSensorMerger $merger;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->store = app(SupplementalFeedStore::class);
        $this->merger = app(SupplementalSensorMerger::class);
    }

    public function test_primary_fill_never_overwrites_non_null_primary_fields(): void
    {
        $this->saveFeed([
            'mappings' => [[
                'enabled' => true,
                'source_field' => 'temperature',
                'destination' => SupplementalFeeds::DESTINATION_PRIMARY_FILL,
                'target' => 'temperature',
                'label' => 'Outdoor',
                'kind' => 'temp',
                'unit' => '°C',
            ]],
        ]);
        $this->store->put('feed1', ['temperature' => 99.0]);

        $merged = $this->merger->merge(['temperature' => 18.4]);

        $this->assertSame(18.4, $merged['temperature']);
    }

    public function test_primary_fill_writes_when_primary_is_null(): void
    {
        $this->saveFeed([
            'mappings' => [[
                'enabled' => true,
                'source_field' => 'rain_daily',
                'destination' => SupplementalFeeds::DESTINATION_PRIMARY_FILL,
                'target' => 'rain_daily',
                'label' => 'Rain',
                'kind' => 'rain',
                'unit' => 'mm',
            ]],
        ]);
        $this->store->put('feed1', ['rain_daily' => 3.2]);

        $merged = $this->merger->merge(['temperature' => 18.4]);

        $this->assertSame(3.2, $merged['rain_daily']);
    }

    public function test_channel_fills_free_slot(): void
    {
        $this->saveFeed([
            'mappings' => [[
                'enabled' => true,
                'source_field' => 'temperature',
                'destination' => SupplementalFeeds::DESTINATION_CHANNEL,
                'target' => 'temp_3',
                'label' => 'Greenhouse',
                'kind' => 'temp',
                'unit' => '°C',
            ], [
                'enabled' => true,
                'source_field' => 'humidity',
                'destination' => SupplementalFeeds::DESTINATION_CHANNEL,
                'target' => 'humidity_3',
                'label' => 'Greenhouse',
                'kind' => 'humidity',
                'unit' => '%',
            ]],
        ]);
        $this->store->put('feed1', ['temperature' => 21.5, 'humidity' => 55]);

        $merged = $this->merger->merge(['temperature' => 18.4]);

        $this->assertSame(21.5, $merged['temp_3']);
        $this->assertSame(55, $merged['humidity_3']);
        $this->assertSame(18.4, $merged['temperature']);
    }

    public function test_more_sensors_appends_to_extra_sensors_supplemental(): void
    {
        $this->saveFeed([
            'mappings' => [[
                'enabled' => true,
                'source_field' => 'pressure_rel',
                'destination' => SupplementalFeeds::DESTINATION_MORE,
                'target' => null,
                'label' => 'Workshop Barometer',
                'kind' => 'pressure',
                'unit' => 'hPa',
            ]],
        ]);
        $this->store->put('feed1', ['pressure_rel' => 1014.2]);

        $merged = $this->merger->merge([
            'temperature' => 18.4,
            'pressure_rel' => 1013.0,
            'extra_sensors' => ['bgt' => 22.0],
        ]);

        $this->assertSame(1013.0, $merged['pressure_rel']);
        $this->assertSame(22.0, $merged['extra_sensors']['bgt']);
        $this->assertCount(1, $merged['extra_sensors']['supplemental']);
        $this->assertSame('Workshop Barometer', $merged['extra_sensors']['supplemental'][0]['label']);
        $this->assertSame(1014.2, $merged['extra_sensors']['supplemental'][0]['value']);
    }

    public function test_stale_snapshots_are_skipped(): void
    {
        $this->saveFeed([
            'stale_minutes' => 5,
            'mappings' => [[
                'enabled' => true,
                'source_field' => 'rain_daily',
                'destination' => SupplementalFeeds::DESTINATION_PRIMARY_FILL,
                'target' => 'rain_daily',
                'label' => 'Rain',
                'kind' => 'rain',
                'unit' => 'mm',
            ]],
        ]);
        $this->store->put('feed1', ['rain_daily' => 3.2], now()->subMinutes(20));

        $merged = $this->merger->merge(['temperature' => 18.4]);

        $this->assertArrayNotHasKey('rain_daily', $merged);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function saveFeed(array $overrides): void
    {
        SupplementalFeeds::save(array_merge([
            'id' => 'feed1',
            'name' => 'Test feed',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_JSON_PUSH,
            'config' => ['token' => 'secret'],
            'stale_minutes' => 15,
            'mappings' => [],
        ], $overrides));
    }
}
