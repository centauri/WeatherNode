<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Models\Setting;
use App\Models\User;
use App\Models\WeatherReading;
use App\Services\Weather\Normalization\WeatherReadingWriter;
use App\Services\Weather\Supplemental\JsonSensorPayloadParser;
use App\Services\Weather\Supplemental\SupplementalFeedPoller;
use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Support\SupplementalFeeds;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Issue #186: a Davis station as the primary, and an Ecowitt gateway with a
 * WH57 that adds its lightning.
 */
class LightningFromSensorFeedTest extends TestCase
{
    use RefreshDatabase;

    private const LIGHTNING = ['lightning_distance', 'lightning_time', 'lightning_count', 'lightning_count_daily'];

    private string $phpTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\ApiKeyMiddleware::class);
        $this->phpTimezone = date_default_timezone_get();
        Cache::flush();
        Setting::setValue('livedata.format', 'DWL_v2api', 'select', 'livedata');
        Setting::setValue('ecowitt.application_key', 'app', 'string', 'ecowitt');
        Setting::setValue('ecowitt.api_key', 'api', 'string', 'ecowitt');
        Setting::setValue('ecowitt.mac_address', 'AA:BB', 'string', 'ecowitt');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->phpTimezone);
        parent::tearDown();
    }

    private function server(string $timezone): void
    {
        config(['app.timezone' => $timezone]);
        date_default_timezone_set($timezone);
    }

    private function feed(string $id = 'eco', array $fields = self::LIGHTNING): array
    {
        return SupplementalFeeds::save([
            'id' => $id,
            'name' => 'Ecowitt',
            'enabled' => true,
            'type' => 'ecowittAPI',
            'stale_minutes' => 30,
            'mappings' => array_map(static fn (string $field): array => [
                'source_field' => $field,
                'destination' => SupplementalFeeds::DESTINATION_PRIMARY_FILL,
                'target' => $field,
            ], $fields),
        ]);
    }

    private function fakeEcowittCloud(int $strikeAt): void
    {
        $now = (string) now()->getTimestamp();
        Http::fake(['*' => Http::response(['code' => 0, 'msg' => 'success', 'data' => [
            'outdoor' => ['temperature' => ['time' => $now, 'unit' => '℃', 'value' => '30.0']],
            'lightning' => [
                'distance' => ['time' => (string) $strikeAt, 'unit' => 'km', 'value' => '27'],
                'count' => ['time' => $now, 'unit' => '', 'value' => '4'],
            ],
        ]])]);
    }

    public static function servers(): array
    {
        return [['UTC'], ['Europe/Amsterdam'], ['America/Los_Angeles']];
    }

    #[DataProvider('servers')]
    public function test_the_dashboard_of_a_davis_station_shows_the_strikes_of_an_ecowitt_gateway(string $timezone): void
    {
        $this->server($timezone);
        $strikeAt = now()->subMinutes(12)->getTimestamp();
        $this->fakeEcowittCloud($strikeAt);
        $feed = $this->feed();

        app(SupplementalFeedPoller::class)->fetchAndStage($feed);
        app(WeatherReadingWriter::class)->store(['recorded_at' => now(), 'temperature' => 18.4, 'humidity' => 60]);

        $reading = WeatherReading::sole()->refresh();
        $this->assertSame(18.4, $reading->temperature);
        $this->assertSame([27, 4, 4], [$reading->lightning_distance, $reading->lightning_count, $reading->lightning_count_daily]);
        $this->assertSame($strikeAt, $reading->lightning_time->getTimestamp());

        $lightning = $this->getJson('/api/weather/dashboard')->assertOk()->json('lightning');
        $this->assertSame([27, 4], [$lightning['distance'], $lightning['count_daily']]);
        $this->assertSame($strikeAt, Carbon::parse($lightning['last_strike'])->getTimestamp());
    }

    /** Ecowitt as the primary had the same hours of difference. */
    public function test_the_strike_time_of_the_primary_is_right_on_a_server_outside_utc(): void
    {
        $this->server('America/Los_Angeles');
        $strikeAt = now()->subMinutes(3)->getTimestamp();

        WeatherReading::create(['recorded_at' => now(), 'lightning_time' => Carbon::createFromTimestamp($strikeAt)]);

        $this->assertSame($strikeAt, WeatherReading::sole()->lightning_time->getTimestamp());
    }

    public function test_discover_suggests_to_fill_the_main_station(): void
    {
        $this->fakeEcowittCloud(now()->subHour()->getTimestamp());
        $this->feed('eco', []);

        $fields = collect($this->actingAs(User::factory()->create(['is_admin' => true]))
            ->postJson(route('admin.settings.sensor-feeds.discover', 'eco'))
            ->assertOk()->json('fields'))->keyBy('source_field');

        foreach (self::LIGHTNING as $field) {
            $this->assertSame([SupplementalFeeds::DESTINATION_PRIMARY_FILL, $field], [$fields[$field]['destination'], $fields[$field]['target']]);
        }
    }

    /** A distance of one sensor with the count of another is not a strike. */
    public function test_lightning_comes_from_one_sensor(): void
    {
        $this->feed('first', ['lightning_count']);
        $this->feed('second');
        $store = app(SupplementalFeedStore::class);
        $store->put('first', ['lightning_count' => 2]);
        $store->put('second', ['lightning_distance' => 9, 'lightning_count' => 7]);
        $writer = app(WeatherReadingWriter::class);

        $filled = $writer->store(['recorded_at' => now(), 'temperature' => 18.4]);
        $own = $writer->store(['recorded_at' => now(), 'temperature' => 18.4, 'lightning_count' => 0]);

        $this->assertSame([2, null], [$filled->lightning_count, $filled->lightning_distance]);
        $this->assertSame([0, null], [$own->lightning_count, $own->lightning_distance]);
    }

    public function test_values_that_are_no_lightning_are_left_out(): void
    {
        $this->feed();
        app(SupplementalFeedStore::class)->put('eco', [
            'lightning_distance' => -5, 'lightning_time' => 12, 'lightning_count' => 'many', 'lightning_count_daily' => 3.0,
        ]);

        $reading = app(WeatherReadingWriter::class)->store(['recorded_at' => now(), 'temperature' => 18.4]);

        $this->assertNull($reading->lightning_distance);
        $this->assertNull($reading->lightning_time);
        $this->assertNull($reading->lightning_count);
        $this->assertSame(3, $reading->lightning_count_daily);
    }

    public function test_a_json_feed_can_send_the_distance_in_miles(): void
    {
        $parser = app(JsonSensorPayloadParser::class);

        $this->assertEqualsWithDelta(16.1, $parser->parse(['units' => 'us', 'lightning_distance' => 10])['lightning_distance'], 0.01);
        $this->assertEqualsWithDelta(16.1, $parser->parse(['lightning_distance' => ['value' => 10, 'unit' => 'miles']])['lightning_distance'], 0.01);
        $this->assertEqualsWithDelta(10.0, $parser->parse(['lightning_distance' => 10])['lightning_distance'], 0.01);
    }
}
