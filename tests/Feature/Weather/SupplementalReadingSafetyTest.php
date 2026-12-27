<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Http\Middleware\ApiKeyMiddleware;
use App\Models\Setting;
use App\Models\WeatherReading;
use App\Services\Weather\Normalization\WeatherReadingWriter;
use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Support\SupplementalFeeds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * An extra feed must not cost the station a reading, change its history, or
 * put its own name on a sensor of the station.
 */
class SupplementalReadingSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_values_that_do_not_fit_the_column_are_left_out(): void
    {
        $this->feed(['a' => 'temp_1', 'b' => 'humidity_1', 'c' => 'temp_2'], ['a' => 99999.0, 'b' => -5.2, 'c' => 21.4]);

        $reading = $this->store();

        $this->assertSame(5.0, $reading->temperature);
        $this->assertNull($reading->temp_1);
        $this->assertNull($reading->humidity_1);
        $this->assertSame(21.4, $reading->temp_2);
    }

    public function test_the_reading_is_stored_when_the_merge_breaks(): void
    {
        $this->app->bind(SupplementalFeedStore::class, fn () => throw new \RuntimeException('broken'));

        $this->assertSame(5.0, $this->store()->temperature);
    }

    public function test_a_late_reading_from_the_past_gets_no_values_of_today(): void
    {
        $this->feed(['temp_1' => 'temp_1'], ['temp_1' => 21.4]);

        $this->assertNull($this->store(['recorded_at' => now()->subDay()])->temp_1);
        $this->assertSame(21.4, $this->store(['recorded_at' => now()->subMinutes(5)])->temp_1);
    }

    public function test_a_channel_of_the_primary_keeps_its_own_label(): void
    {
        Setting::setValue('ecowitt.temp1_label', 'Attic', 'string', 'ecowitt');
        $this->feed(['temp_1' => 'temp_1', 'temp_2' => 'temp_2'], ['temp_1' => 21.4, 'temp_2' => 12.3]);

        $this->store(['temp_1' => 18.0]);

        $labels = $this->dashboard()['extra_sensor_labels'];
        $this->assertEquals(['temp_1' => 'Attic', 'temp_2' => 'Label temp_2'], $labels['temps']);
        $this->assertSame('Attic', $labels['battery']['batt1']);
    }

    public function test_humidity_joins_a_temperature_only_when_it_is_the_same_sensor(): void
    {
        $this->feed(
            ['temp_7' => 'temp_1', 'cellar.humidity' => 'humidity_1', 'extraTemp3' => 'temp_2', 'extraHumid3' => 'humidity_2', 'humidity_4' => 'humidity_3'],
            ['temp_7' => 21.4, 'cellar.humidity' => 80, 'extraTemp3' => 12.3, 'extraHumid3' => 55, 'humidity_4' => 60],
        );

        $this->store(['temp_3' => 18.0, 'temp_4' => 9.0, 'humidity_4' => 70]);

        $this->assertSame(['humidity_2', 'humidity_4'], $this->dashboard()['extra_sensors']['humidity_pairs']);
    }

    public function test_the_page_without_javascript_lists_humidity_only_channels(): void
    {
        Setting::setValue('dashboard.hybrid_ssr_enabled', true, 'boolean', 'advanced');
        Setting::setValue('widgets.enabled', ['current', 'extra_temps'], 'json', 'widgets');
        $this->feed(['humidity_2' => 'humidity_2'], ['humidity_2' => 55]);
        $this->store();

        $this->get('/')->assertOk()->assertSee('Label humidity_2: 55%')->assertDontSee('No extra temperature sensors');
    }

    /**
     * @param  array<string, string>  $channels  Source field => channel
     * @param  array<string, mixed>  $values
     */
    private function feed(array $channels, array $values): void
    {
        SupplementalFeeds::save([
            'id' => 'feed1',
            'type' => SupplementalFeeds::TYPE_JSON_PUSH,
            'mappings' => array_map(fn (string $source, string $target): array => [
                'source_field' => $source,
                'destination' => SupplementalFeeds::DESTINATION_CHANNEL,
                'target' => $target,
                'label' => "Label {$target}",
            ], array_keys($channels), $channels),
        ]);
        app(SupplementalFeedStore::class)->put('feed1', $values);
    }

    /**
     * @param  array<string, mixed>  $reading
     */
    private function store(array $reading = []): WeatherReading
    {
        return app(WeatherReadingWriter::class)->store(['temperature' => 5.0, ...$reading]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboard(): array
    {
        return $this->withoutMiddleware(ApiKeyMiddleware::class)->getJson('/api/weather/dashboard')->assertOk()->json();
    }
}
