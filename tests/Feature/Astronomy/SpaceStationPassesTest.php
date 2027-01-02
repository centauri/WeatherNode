<?php

declare(strict_types=1);

namespace Tests\Feature\Astronomy;

use App\Models\Setting;
use App\Services\Astronomy\ISSService;
use App\Services\Astronomy\SatelliteOrbit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Without an N2YO key the page showed random times as ISS passes. They are now
 * calculated from the orbit. Expected values come from Skyfield, with the same
 * orbital elements.
 */
class SpaceStationPassesTest extends TestCase
{
    use RefreshDatabase;

    private const ISS = ['OBJECT_NAME' => 'ISS (ZARYA)', 'EPOCH' => '2026-12-31T22:57:08.675424', 'MEAN_MOTION' => 15.50086949, 'ECCENTRICITY' => 0.000638, 'INCLINATION' => 51.6329, 'RA_OF_ASC_NODE' => 41.1918, 'ARG_OF_PERICENTER' => 189.2133, 'MEAN_ANOMALY' => 170.874, 'NORAD_CAT_ID' => 25544, 'BSTAR' => 0.00013367, 'MEAN_MOTION_DOT' => 7.205e-5];

    private const TIANGONG = ['OBJECT_NAME' => 'CSS (TIANHE)', 'EPOCH' => '2026-12-31T01:05:37.921056', 'MEAN_MOTION' => 15.59539226, 'ECCENTRICITY' => 0.0006085, 'INCLINATION' => 41.4685, 'RA_OF_ASC_NODE' => 205.6682, 'ARG_OF_PERICENTER' => 176.0161, 'MEAN_ANOMALY' => 184.0726, 'NORAD_CAT_ID' => 48274, 'BSTAR' => 0.0038735, 'MEAN_MOTION_DOT' => 0.00329729];

    private const START = 1798761600; // 2027-01-01 00:00 UTC

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\ApiKeyMiddleware::class);
        Carbon::setTestNow(Carbon::createFromTimestamp(self::START, 'UTC'));
        $this->station(40.71, -74.0, 'America/New_York');
    }

    private function station(float $latitude, float $longitude, string $timezone): void
    {
        Setting::setValue('station.latitude', $latitude, 'float', 'station');
        Setting::setValue('station.longitude', $longitude, 'float', 'station');
        Setting::setValue('station.timezone', $timezone, 'string', 'station');
    }

    private function fakeCelesTrak(): void
    {
        Http::fake([
            'celestrak.org/*CATNR=25544*' => Http::response([self::ISS]),
            'celestrak.org/*CATNR=48274*' => Http::response([self::TIANGONG]),
            '*' => Http::response([], 500),
        ]);
    }

    public function test_passes_are_where_skyfield_puts_them(): void
    {
        $iss = SatelliteOrbit::fromElements(self::ISS);
        $tiangong = SatelliteOrbit::fromElements(self::TIANGONG);
        $until = self::START + 5 * 86400;

        // [satellite, latitude, longitude, passes, start, seconds, highest point, visible]
        foreach ([
            'New York, daylight' => [$iss, 40.71, -74.0, 30, 1798775220, 405, 80.7, false],
            'New York, visible' => [$iss, 40.71, -74.0, 30, 1798798845, 140, 37.7, true],
            'Sydney' => [$iss, -33.87, 151.21, 20, 1798790405, 395, 49.0, false],
            'Tiangong over Sydney' => [$tiangong, -33.87, 151.21, 27, 1798822055, 180, 69.1, true],
            'Tiangong over Singapore' => [$tiangong, 1.35, 103.82, 14, 1799099150, 240, 59.9, true],
        ] as $case => [$orbit, $latitude, $longitude, $count, $start, $seconds, $height, $visible]) {
            $passes = $orbit->passes($latitude, $longitude, self::START, $until);
            $this->assertCount($count, $passes, $case);

            $pass = collect($passes)->sortBy(fn (array $pass): int => abs($pass['start'] - $start))->first();
            $this->assertEqualsWithDelta($start, $pass['start'], 30, $case);
            $this->assertEqualsWithDelta($seconds, $pass['duration'], 30, $case);
            $this->assertEqualsWithDelta($height, $pass['max_elevation'], 3, $case);
            $this->assertSame($visible, $pass['visible'], $case);
        }
    }

    public function test_the_position_is_where_skyfield_puts_it(): void
    {
        $position = SatelliteOrbit::fromElements(self::ISS)->positionAt(self::START + 12 * 3600);

        $this->assertEqualsWithDelta(18.79, $position['latitude'], 0.2);
        $this->assertEqualsWithDelta(-77.955, $position['longitude'], 0.2);
        $this->assertEqualsWithDelta(413, $position['altitude'], 6);
    }

    public function test_the_page_gets_the_next_visible_pass_in_station_time(): void
    {
        $this->fakeCelesTrak();
        $this->artisan('weather:poll-external', ['--source' => 'iss', '--force' => true])->assertSuccessful();

        $response = $this->getJson('/api/weather/astronomy')->assertOk();

        $response->assertJsonPath('iss.pass_source', 'calculated')
            ->assertJsonPath('iss.next_pass.visible', true)
            ->assertJsonPath('iss.next_pass.rise_time_formatted', '01 Jan 05:20')
            ->assertJsonPath('tiangong.pass_source', 'calculated');
        $this->assertEqualsWithDelta(1798798845, $response->json('iss.next_pass.rise_time'), 30);
    }

    public function test_the_position_moves_between_two_visits_without_asking_another_site(): void
    {
        $this->fakeCelesTrak();
        $this->artisan('weather:poll-external', ['--source' => 'iss', '--force' => true])->assertSuccessful();
        $requests = count(Http::recorded());

        $first = $this->getJson('/api/weather/astronomy')->json('iss.location');
        $this->travelSeconds(300);
        $second = $this->getJson('/api/weather/astronomy')->json('iss.location');

        $this->assertNotEquals($first['longitude'], $second['longitude']);
        $this->assertSame(self::START + 300, $second['timestamp']);
        $this->assertCount($requests, Http::recorded());
    }

    public function test_a_pass_that_is_over_is_not_the_next_one(): void
    {
        $this->fakeCelesTrak();
        $this->artisan('weather:poll-external', ['--source' => 'iss', '--force' => true])->assertSuccessful();
        $this->travelSeconds(3 * 3600 + 50 * 60); // two passes are over by now

        $passes = $this->getJson('/api/weather/astronomy')->json('iss.all_passes');

        $this->assertNotEmpty($passes);
        $this->assertGreaterThan(now()->getTimestamp(), $passes[0]['rise_time'] + $passes[0]['duration_seconds']);
    }

    public function test_random_times_kept_by_the_previous_version_are_not_used_after_an_update(): void
    {
        $this->fakeCelesTrak();
        $random = ['success' => true, 'passes' => [['rise_time' => self::START + 600, 'duration_seconds' => 395, 'visible' => true, 'approximate' => true]], 'source' => 'estimated'];
        Cache::put('iss_passes_40.71_-74', $random, 3600);
        Cache::put('tiangong_passes_40.71_-74', $random, 3600);

        $this->artisan('weather:poll-external', ['--source' => 'iss', '--force' => true])->assertSuccessful();

        $this->assertSame('calculated', Cache::get('iss_passes')['source']);
        $this->assertSame('calculated', Cache::get('tiangong_passes')['source']);
    }

    public function test_there_are_no_made_up_times_without_orbit_data(): void
    {
        Http::fake(['*' => Http::response('down', 503)]);

        $this->assertSame([], app(ISSService::class)->getUpcomingPasses()['passes']);
        $this->artisan('weather:poll-external', ['--source' => 'iss', '--force' => true]);
        $this->getJson('/api/weather/astronomy')->assertOk()->assertJsonPath('iss', null);
    }

    public function test_orbit_data_that_is_too_old_is_not_used(): void
    {
        $this->fakeCelesTrak();
        Carbon::setTestNow(Carbon::createFromTimestamp(self::START + 11 * 86400, 'UTC'));

        $this->assertSame([], app(ISSService::class)->getUpcomingPasses()['passes']);
    }

    public function test_celestrak_is_not_asked_again_right_away(): void
    {
        Http::fake(['*' => Http::response('down', 503)]);
        $asked = fn (): int => Http::recorded(fn ($request): bool => str_contains($request->url(), 'celestrak.org'))->count();

        app(ISSService::class)->getUpcomingPasses();
        $this->travelSeconds(3601);
        app(ISSService::class)->getUpcomingPasses();
        $this->assertSame(1, $asked());

        $this->travelSeconds(3601);
        app(ISSService::class)->getUpcomingPasses();
        $this->assertSame(2, $asked());
    }

    public function test_n2yo_is_used_when_there_is_no_orbit_data(): void
    {
        Setting::setValue('iss.n2yo_api_key', 'test', 'string', 'iss');
        $n2yo = Http::response(['passes' => [['startUTC' => self::START + 3600, 'duration' => 275, 'maxEl' => 85.8, 'mag' => -3.1]]]);
        $down = true;
        Http::fake([
            'api.n2yo.com/*' => $n2yo,
            'celestrak.org/*' => function () use (&$down) {
                return $down ? Http::response('down', 503) : Http::response([self::ISS]);
            },
        ]);

        $passes = app(ISSService::class)->getUpcomingPasses();
        $this->assertSame('n2yo', $passes['source']);
        $this->assertSame('31 Dec 20:00', $passes['passes'][0]['rise_time_formatted']);

        $down = false;
        $this->travelSeconds(2 * 3600 + 1);
        $this->assertSame('calculated', app(ISSService::class)->getUpcomingPasses()['source']);
    }

    public function test_no_passes_is_a_valid_answer_that_does_not_need_n2yo(): void
    {
        Setting::setValue('iss.n2yo_api_key', 'test', 'string', 'iss');
        $this->station(89.0, 0.0, 'UTC');
        $this->fakeCelesTrak();

        $passes = app(ISSService::class)->getUpcomingPasses();

        $this->assertSame([], $passes['passes']);
        $this->assertSame('calculated', $passes['source']);
        $this->assertCount(0, Http::recorded(fn ($request): bool => str_contains($request->url(), 'n2yo.com')));
    }

    public function test_old_passes_and_positions_disappear_when_the_orbit_data_gets_too_old(): void
    {
        Http::fake([
            'celestrak.org/*CATNR=25544*' => Http::response([self::ISS]),
            'celestrak.org/*CATNR=48274*' => Http::response([['EPOCH' => self::ISS['EPOCH']] + self::TIANGONG]),
            '*' => Http::response([], 500),
        ]);
        $poll = fn () => $this->artisan('weather:poll-external', ['--source' => 'iss', '--force' => true])->assertSuccessful();

        // Half an hour before the limit of ten days there are still passes.
        $limit = (int) SatelliteOrbit::fromElements(self::ISS)->epoch + 10 * 86400;
        Carbon::setTestNow(Carbon::createFromTimestamp($limit - 1800, 'UTC'));
        $poll();
        $page = $this->getJson('/api/weather/astronomy')->assertOk();
        $this->assertNotNull($page->json('iss.next_pass'));
        $this->assertNotNull($page->json('tiangong.next_pass'));

        // The stored page data is good for four hours, but the orbit no longer is.
        $this->travelSeconds(2 * 3600);
        $poll();

        $this->getJson('/api/weather/astronomy')->assertOk()->assertJsonPath('iss', null)->assertJsonPath('tiangong', null);
    }

    public function test_broken_orbit_data_is_ignored(): void
    {
        $this->assertNull(SatelliteOrbit::fromElements(['EPOCH' => ''] + self::ISS));
        $this->assertNull(SatelliteOrbit::fromElements(['EPOCH' => 'tomorrow'] + self::ISS));
        $this->assertNull(SatelliteOrbit::fromElements([]));
        $this->assertNull(SatelliteOrbit::fromElements(['EPOCH' => 'nonsense'] + self::ISS));
        $this->assertNull(SatelliteOrbit::fromElements(['MEAN_MOTION' => 1.0] + self::ISS));
    }

    private function travelSeconds(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
    }
}
