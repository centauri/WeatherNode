<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Models\WeatherReading;
use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Support\SupplementalFeeds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SensorFeedsControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    public function test_admin_can_view_page(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.settings.sensor-feeds'))
            ->assertOk()
            ->assertSee('Additional Sensor Feeds');
    }

    public function test_admin_can_create_json_push_feed(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.settings.sensor-feeds.store'), [
                'name' => 'Greenhouse',
                'type' => SupplementalFeeds::TYPE_JSON_PUSH,
            ])
            ->assertRedirect(route('admin.settings.sensor-feeds'));

        $feeds = SupplementalFeeds::all();
        $this->assertCount(1, $feeds);
        $this->assertSame('Greenhouse', $feeds[0]['name']);
        $this->assertNotEmpty($feeds[0]['config']['token'] ?? null);
    }

    public function test_admin_can_update_mappings_and_discover_push_snapshot(): void
    {
        $feed = SupplementalFeeds::save([
            'id' => 'feed1',
            'name' => 'JSON',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_JSON_PUSH,
            'config' => ['token' => 'abc'],
            'stale_minutes' => 15,
            'mappings' => [],
        ]);

        app(SupplementalFeedStore::class)->put('feed1', [
            'temperature' => 21.5,
            'humidity' => 55,
            'pressure_rel' => 1014.2,
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.settings.sensor-feeds.discover', 'feed1'))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['source_field' => 'temperature']);

        $this->actingAs($this->admin)
            ->post(route('admin.settings.sensor-feeds.update', 'feed1'), [
                'name' => 'JSON',
                'enabled' => '1',
                'stale_minutes' => 20,
                'mappings' => [[
                    'enabled' => '1',
                    'source_field' => 'temperature',
                    'destination' => SupplementalFeeds::DESTINATION_CHANNEL,
                    'target' => 'temp_2',
                    'label' => 'Greenhouse',
                    'kind' => 'temp',
                    'unit' => '°C',
                ]],
            ])
            ->assertRedirect(route('admin.settings.sensor-feeds'));

        $updated = SupplementalFeeds::find('feed1');
        $this->assertSame(20, $updated['stale_minutes']);
        $this->assertSame('temp_2', $updated['mappings'][0]['target']);
        $this->assertSame('Greenhouse', $updated['mappings'][0]['label']);
    }

    public function test_admin_can_delete_feed(): void
    {
        SupplementalFeeds::save([
            'id' => 'feed1',
            'name' => 'JSON',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_JSON_PUSH,
            'config' => ['token' => 'abc'],
            'mappings' => [],
        ]);

        $this->actingAs($this->admin)
            ->delete(route('admin.settings.sensor-feeds.destroy', 'feed1'))
            ->assertRedirect(route('admin.settings.sensor-feeds'));

        $this->assertSame([], SupplementalFeeds::all());
    }

    public function test_discover_dedupes_alias_fields_preferring_mapped_keys(): void
    {
        SupplementalFeeds::save([
            'id' => 'feed1',
            'name' => 'JSON',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_JSON_PUSH,
            'config' => ['token' => 'abc'],
            'stale_minutes' => 15,
            'mappings' => [[
                'enabled' => true,
                'source_field' => 'outTemp',
                'destination' => SupplementalFeeds::DESTINATION_CHANNEL,
                'target' => 'temp_3',
                'label' => 'Greenhouse',
                'kind' => 'temperature',
                'unit' => '°C',
            ]],
        ]);

        app(SupplementalFeedStore::class)->put('feed1', [
            'temperature' => 22.4,
            'outtemp' => 22.4,
            'outTemp' => 22.4,
            'humidity' => 61,
            'outhumidity' => 61,
            'outHumidity' => 61,
            'pressure_rel' => 1013.5,
            'barometer' => 1013.5,
        ]);

        $fields = $this->actingAs($this->admin)
            ->postJson(route('admin.settings.sensor-feeds.discover', 'feed1'))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('fields');

        $sourceFields = array_column($fields, 'source_field');
        $this->assertCount(3, $fields, 'aliases should collapse to one row per sensor');
        $this->assertContains('outTemp', $sourceFields);
        $this->assertNotContains('temperature', $sourceFields);
        $this->assertNotContains('outtemp', $sourceFields);
        $this->assertNotContains('outhumidity', $sourceFields);
    }

    public function test_discover_lists_each_weewx_channel_once(): void
    {
        $this->saveFeed();
        $this->postJson('/api/sensors/push/abc', ['extraTemp1' => 21.4, 'extraHumid1' => 58, 'dayRain' => 10.2])->assertOk();

        $this->assertSame(['temp_1', 'humidity_1', 'dayRain'], array_column($this->discover(), 'source_field'));
    }

    public function test_discover_keeps_the_mapping_of_a_sensor_without_a_value(): void
    {
        $mapping = $this->channelMapping('temp_2', 'temp_5', 'Shed');
        $this->saveFeed([$this->channelMapping('temp_1', 'temp_4', 'Greenhouse'), $mapping]);
        $this->postJson('/api/sensors/push/abc', ['extraTemp1' => 21.4, 'extraTemp2' => null])->assertOk();

        $fields = $this->discover();

        $this->assertSame(['temp_1', 'temp_2'], array_column($fields, 'source_field'));
        $this->assertEquals([...$mapping, 'value' => null, 'primary_occupied' => false], $fields[1]);
    }

    public function test_discover_suggests_each_free_channel_once(): void
    {
        // The primary uses channel 1 and another mapping already has channel 3.
        WeatherReading::query()->create(['recorded_at' => now(), 'temperature' => 5.0, 'temp_1' => 18.0]);
        $this->saveFeed([$this->channelMapping('temp_7', 'temp_3', 'Shed')]);
        $this->postJson('/api/sensors/push/abc', ['extraTemp1' => 21.4, 'extraTemp2' => 12.3, 'extraTemp3' => 9.9])->assertOk();

        $this->assertSame(
            ['temp_1' => 'temp_2', 'temp_2' => 'temp_4', 'temp_3' => 'temp_5', 'temp_7' => 'temp_3'],
            array_column($this->discover(), 'target', 'source_field')
        );
    }

    public function test_discover_lists_nested_sensors_apart(): void
    {
        $this->saveFeed();
        $this->postJson('/api/sensors/push/abc', ['greenhouse' => ['temperature' => 18], 'shed' => ['temperature' => 7]])->assertOk();

        $fields = $this->discover();

        $this->assertSame(['greenhouse.temperature', 'shed.temperature'], array_column($fields, 'source_field'));
        $this->assertSame(['Greenhouse Temperature', 'Shed Temperature'], array_column($fields, 'label'));
        $this->assertSame(['more_sensors', 'more_sensors'], array_column($fields, 'destination'));
    }

    public function test_discover_keeps_a_rain_rate_a_rate(): void
    {
        WeatherReading::query()->create(['recorded_at' => now(), 'rain_rate' => 0]);
        $this->saveFeed();
        $this->postJson('/api/sensors/push/abc', ['rainRate' => 12])->assertOk();

        $this->assertSame(['rain_rate', 'mm/h'], [$this->discover()[0]['kind'], $this->discover()[0]['unit']]);
    }

    public function test_two_sensors_cannot_share_a_channel(): void
    {
        $this->saveFeed();
        SupplementalFeeds::save(['id' => 'other', 'mappings' => [$this->channelMapping('temp_1', 'temp_8', 'Attic')]]);
        $save = fn (array ...$mappings) => $this->actingAs($this->admin)->post(
            route('admin.settings.sensor-feeds.update', 'feed1'),
            ['name' => 'JSON', 'enabled' => '1', 'stale_minutes' => 15, 'mappings' => $mappings]
        );
        $first = $this->channelMapping('temp_1', 'temp_4', 'Greenhouse');

        $save($first, $this->channelMapping('temp_2', 'temp_4', 'Shed'))->assertSessionHasErrors('mappings.1.target');
        $save($this->channelMapping('temp_2', 'temp_8', 'Shed'))->assertSessionHasErrors('mappings.0.target');
        $save($first, ['enabled' => '0'] + $this->channelMapping('temp_2', 'temp_4', 'Shed'))->assertSessionHasNoErrors();
        $save($first)->assertSessionHasNoErrors();
    }

    public function test_a_new_url_drops_the_values_of_the_old_one(): void
    {
        SupplementalFeeds::save(['id' => 'pull', 'type' => SupplementalFeeds::TYPE_JSON_PULL, 'config' => ['url' => 'http://192.168.1.10/a.json']]);
        $store = app(SupplementalFeedStore::class);
        $store->put('pull', ['temp_1' => 21.4]);
        $save = fn (string $url) => $this->actingAs($this->admin)->post(
            route('admin.settings.sensor-feeds.update', 'pull'),
            ['name' => 'Pull', 'enabled' => '1', 'stale_minutes' => 15, 'config' => ['url' => $url]]
        )->assertSessionHasNoErrors();

        $save('http://192.168.1.10/a.json');
        $this->assertNotNull($store->get('pull'));
        $save('http://192.168.1.10/b.json');
        $this->assertNull($store->get('pull'));
    }

    public function test_an_ecowitt_feed_shows_an_address_with_its_own_key(): void
    {
        $this->actingAs($this->admin)->post(route('admin.settings.sensor-feeds.store'), ['name' => 'Shed', 'type' => SupplementalFeeds::TYPE_ECOWITT_PUSH]);
        $token = SupplementalFeeds::all()[0]['config']['token'];

        $this->assertSame(24, strlen($token));
        $this->actingAs($this->admin)->get(route('admin.settings.sensor-feeds'))->assertSee("/api/ecowitt/receive/{$token}");
    }

    public function test_a_channel_mapping_needs_a_target(): void
    {
        $this->saveFeed();

        $this->actingAs($this->admin)
            ->post(route('admin.settings.sensor-feeds.update', 'feed1'), [
                'name' => 'JSON',
                'stale_minutes' => 15,
                'mappings' => [$this->channelMapping('temp_1', '', 'Greenhouse')],
            ])
            ->assertSessionHasErrors('mappings.0.target');

        $this->assertSame([], SupplementalFeeds::find('feed1')['mappings']);
    }

    public function test_the_form_sends_one_target_per_sensor_and_asks_before_removing(): void
    {
        $this->saveFeed();

        $html = $this->actingAs($this->admin)->get(route('admin.settings.sensor-feeds'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, "+'][target]'"), 'a second target field would overwrite the chosen channel');

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $form = (new \DOMXPath($dom))->query('//form[@data-confirm]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $form);
        $this->assertSame('return confirm(this.dataset.confirm)', $form->getAttribute('onsubmit'));
        $this->assertNotSame('', $form->getAttribute('data-confirm'));
    }

    /**
     * @param  list<array<string, mixed>>  $mappings
     */
    private function saveFeed(array $mappings = []): void
    {
        SupplementalFeeds::save([
            'id' => 'feed1',
            'name' => 'JSON',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_JSON_PUSH,
            'config' => ['token' => 'abc'],
            'stale_minutes' => 15,
            'mappings' => $mappings,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function channelMapping(string $source, string $target, string $label): array
    {
        return [
            'enabled' => true,
            'source_field' => $source,
            'destination' => SupplementalFeeds::DESTINATION_CHANNEL,
            'target' => $target,
            'label' => $label,
            'kind' => 'temp',
            'unit' => '°C',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function discover(): array
    {
        return $this->actingAs($this->admin)
            ->postJson(route('admin.settings.sensor-feeds.discover', 'feed1'))
            ->assertOk()
            ->json('fields');
    }
}
