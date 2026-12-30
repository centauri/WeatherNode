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
 * Sky Events used the time of day of the visit to pick the date of a moon
 * phase, so in the evening the list was a day early (#180). Expected moments
 * are from the US Naval Observatory.
 */
class UpcomingMoonPhasesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> date => event */
    private function phases(string $now, string $timezone, int $days = 20): array
    {
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));
        Setting::setValue('station.timezone', $timezone, 'string', 'station');

        $events = array_filter(
            app(SunMoonService::class)->getUpcomingEvents($days),
            fn (array $event): bool => $event['type'] === 'moon'
        );

        return array_column($events, 'event', 'date');
    }

    /** @return array<string, array{string}> */
    public static function timesOfDay(): array
    {
        return ['morning' => ['2026-12-08 08:00'], 'evening' => ['2026-12-08 20:00']];
    }

    #[DataProvider('timesOfDay')]
    public function test_the_date_does_not_depend_on_the_time_of_the_visit(string $now): void
    {
        $this->assertSame([
            '2026-12-09' => 'New Moon',       // 00:52 UTC
            '2026-12-17' => 'First Quarter',  // 05:42 UTC
            '2026-12-24' => 'Supermoon',      // 01:28 UTC
        ], $this->phases($now, 'Europe/Amsterdam'));
    }

    public function test_the_date_is_the_one_at_the_station(): void
    {
        $this->assertSame([
            '2026-12-08' => 'New Moon',
            '2026-12-17' => 'First Quarter',
            '2026-12-23' => 'Supermoon',
        ], $this->phases('2026-12-08 20:00', 'America/New_York'));
    }

    public function test_a_phase_of_earlier_today_is_still_listed(): void
    {
        $this->assertSame('New Moon', $this->phases('2026-12-09 22:00', 'Europe/Amsterdam')['2026-12-09'] ?? null);
        $this->assertArrayNotHasKey('2026-12-09', $this->phases('2026-12-10 08:00', 'Europe/Amsterdam'));
    }

    public function test_the_second_full_moon_of_a_month_is_a_blue_moon(): void
    {
        // 1 May 17:23 and 31 May 08:45 UTC, asked after the first one has passed.
        $this->assertSame('Blue Moon', $this->phases('2026-05-20 12:00', 'Europe/Amsterdam')['2026-05-31'] ?? null);
    }

    public function test_every_phase_of_five_years_is_listed_once(): void
    {
        $phases = $this->phases('2026-01-01 12:00', 'Europe/Amsterdam', 1825);

        // 1825 days hold 61.8 lunations of four phases.
        $this->assertEqualsWithDelta(247, count($phases), 1);
    }
}
