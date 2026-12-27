<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Models\WeatherReading;
use App\Services\Weather\Normalization\WeatherReadingWriter;
use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Support\SupplementalFeeds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SupplementalPushControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_invalid_token_is_rejected(): void
    {
        $this->postJson('/api/sensors/push/wrong-token', ['outTemp' => 18.4])
            ->assertForbidden();
    }

    public function test_valid_push_stages_without_creating_a_row(): void
    {
        $this->createFeed('tokensecret');

        $this->postJson('/api/sensors/push/tokensecret', [
            'units' => 'metric',
            'outTemp' => 21.5,
            'outHumidity' => 55,
        ])->assertOk()->assertSee('OK');

        $this->assertSame(0, WeatherReading::query()->count());

        $snapshot = app(SupplementalFeedStore::class)->get('feed1');
        $this->assertNotNull($snapshot);
        $this->assertSame(21.5, $snapshot['fields']['temperature']);
    }

    public function test_staged_fields_merge_on_primary_store(): void
    {
        $this->createFeed('tokensecret', [[
            'enabled' => true,
            'source_field' => 'temperature',
            'destination' => SupplementalFeeds::DESTINATION_CHANNEL,
            'target' => 'temp_2',
            'label' => 'Greenhouse',
            'kind' => 'temp',
            'unit' => '°C',
        ]]);

        $this->postJson('/api/sensors/push/tokensecret', [
            'units' => 'metric',
            'outTemp' => 21.5,
        ])->assertOk();

        $reading = app(WeatherReadingWriter::class)->store([
            'temperature' => 18.4,
            'humidity' => 60,
        ]);

        $this->assertSame(18.4, $reading->temperature);
        $this->assertSame(21.5, $reading->temp_2);
    }

    /**
     * @param  list<array<string, mixed>>  $mappings
     */
    private function createFeed(string $token, array $mappings = []): void
    {
        SupplementalFeeds::save([
            'id' => 'feed1',
            'name' => 'JSON feed',
            'enabled' => true,
            'type' => SupplementalFeeds::TYPE_JSON_PUSH,
            'config' => ['token' => $token],
            'stale_minutes' => 15,
            'mappings' => $mappings,
        ]);
    }
}
