<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Services\Weather\Normalization\WeatherReadingWriter;
use App\Services\Weather\Supplemental\SupplementalFeedPoller;
use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Support\SupplementalFeeds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A source that has stopped can keep serving its last file. Those values must
 * go stale by the time they were measured, not by the time they arrived.
 */
class SupplementalStaleFeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->freezeSecond();
    }

    public function test_a_pulled_file_that_no_longer_changes_goes_stale(): void
    {
        $this->saveFeed(SupplementalFeeds::TYPE_JSON_PULL);
        Http::fake(['*' => Http::response(['dateTime' => now()->timestamp, 'extraTemp1' => 21.4])]);

        $this->assertSame(21.4, $this->pollAndStore());
        $this->travel(20)->minutes();
        $this->assertNull($this->pollAndStore());
        $this->assertSame('stale', $this->state());
    }

    public function test_the_file_date_is_used_when_the_json_has_no_time(): void
    {
        $this->saveFeed(SupplementalFeeds::TYPE_JSON_PULL);
        Http::fake(['*' => Http::response(['extraTemp1' => 21.4], 200, ['Last-Modified' => now()->toRfc7231String()])]);

        $this->assertSame(21.4, $this->pollAndStore());
        $this->travel(20)->minutes();
        $this->assertNull($this->pollAndStore());
    }

    public function test_a_pull_without_any_time_counts_as_measured_now(): void
    {
        $this->saveFeed(SupplementalFeeds::TYPE_JSON_PULL);
        Http::fake(['*' => Http::response(['extraTemp1' => 21.4])]);

        $this->travel(20)->minutes();
        $this->assertSame(21.4, $this->pollAndStore());
    }

    public function test_pushing_an_old_file_again_does_not_make_it_fresh(): void
    {
        $this->saveFeed(SupplementalFeeds::TYPE_JSON_PUSH);

        $this->postJson('/api/sensors/push/abc', ['dateTime' => now()->subHour()->timestamp, 'extraTemp1' => 21.4])->assertOk();

        $this->assertSame('stale', $this->state());
        $this->assertArrayNotHasKey('dateTime', app(SupplementalFeedStore::class)->get('feed1')['fields']);
        $this->assertNull(app(WeatherReadingWriter::class)->store(['temperature' => 5.0])->temp_1);
    }

    public function test_a_clock_that_runs_ahead_counts_as_now(): void
    {
        $this->saveFeed(SupplementalFeeds::TYPE_JSON_PUSH);

        $this->postJson('/api/sensors/push/abc', ['timestamp' => now()->addHours(2)->toIso8601String(), 'extraTemp1' => 21.4])->assertOk();

        $this->assertTrue(app(SupplementalFeedStore::class)->get('feed1')['received_at']->equalTo(now()));
    }

    public function test_a_realtime_file_that_no_longer_changes_goes_stale(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'realtime');
        $parts = array_fill(0, 56, '0');
        [$parts[0], $parts[1], $parts[2], $parts[3]] = [now()->format('d/m/y'), now()->format('H:i:s'), '21.4', '57'];
        [$parts[13], $parts[14], $parts[15], $parts[16]] = ['km/h', 'C', 'hPa', 'mm'];
        file_put_contents($path, implode(' ', $parts)."\n");

        try {
            $this->saveFeed(SupplementalFeeds::TYPE_LOCAL_FILE, ['format' => 'weewx', 'fetch_mode' => 'file', 'file_path' => $path]);
            app(SupplementalFeedPoller::class)->pollAll();
            $this->assertSame('ok', $this->state());

            $this->travel(20)->minutes();
            app(SupplementalFeedPoller::class)->pollAll();
            $this->assertSame('stale', $this->state());
        } finally {
            unlink($path);
        }
    }

    private function pollAndStore(): ?float
    {
        app(SupplementalFeedPoller::class)->pollAll();

        return app(WeatherReadingWriter::class)->store(['temperature' => 5.0])->temp_1;
    }

    private function state(): string
    {
        return app(SupplementalFeedStore::class)->health(SupplementalFeeds::find('feed1'))['state'];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function saveFeed(string $type, array $config = ['token' => 'abc', 'url' => 'http://192.168.1.10/weathernode.json']): void
    {
        SupplementalFeeds::save([
            'id' => 'feed1',
            'name' => 'WeeWX',
            'enabled' => true,
            'type' => $type,
            'config' => $config,
            'stale_minutes' => 15,
            'mappings' => [[
                'enabled' => true,
                'source_field' => 'temp_1',
                'destination' => SupplementalFeeds::DESTINATION_CHANNEL,
                'target' => 'temp_1',
                'label' => 'Greenhouse',
                'kind' => 'temp',
                'unit' => '°C',
            ]],
        ]);
    }
}
