<?php

declare(strict_types=1);

namespace Tests\Feature\Astronomy;

use App\Models\Setting;
use App\Services\Astronomy\SunMoonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The sun was shown in the north around noon. Expected values come from the
 * NOAA solar position equations.
 */
class SunDirectionTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{float, float, string, string, float, float, string}> */
    public static function moments(): array
    {
        return [
            'winter, before noon' => [52.52, 4.71, 'Europe/Amsterdam', '2027-01-01 10:49', 166.9, 13.5, 'SSE'],
            'summer morning' => [52.52, 4.71, 'Europe/Amsterdam', '2026-06-21 05:00', 67.3, 12.2, 'ENE'],
            'autumn afternoon' => [52.52, 4.71, 'Europe/Amsterdam', '2026-10-01 14:00', 222.3, 25.9, 'SW'],
            'summer evening' => [52.52, 4.71, 'Europe/Amsterdam', '2026-06-21 18:00', 287.9, 15.9, 'WNW'],
            'below the horizon' => [52.52, 4.71, 'Europe/Amsterdam', '2026-06-21 23:00', 349.8, -13.5, 'N'],
            'southern morning' => [-33.87, 151.21, 'Australia/Sydney', '2026-12-21 01:00', 51.5, 74.4, 'NE'],
            'southern afternoon' => [-33.87, 151.21, 'Australia/Sydney', '2026-06-21 05:00', 316.3, 18.0, 'NW'],
        ];
    }

    #[DataProvider('moments')]
    public function test_the_sun_is_where_it_should_be(
        float $latitude,
        float $longitude,
        string $timezone,
        string $utc,
        float $azimuth,
        float $elevation,
        string $direction,
    ): void {
        Setting::setValue('station.latitude', $latitude, 'float', 'station');
        Setting::setValue('station.longitude', $longitude, 'float', 'station');
        Setting::setValue('station.timezone', $timezone, 'string', 'station');

        $sun = app(SunMoonService::class)->getSunData(Carbon::parse($utc, 'UTC'));

        $this->assertEqualsWithDelta($azimuth, $sun['azimuth'], 1.0);
        $this->assertEqualsWithDelta($elevation, $sun['elevation'], 0.5);
        $this->assertSame($direction, $sun['direction']);
    }
}
