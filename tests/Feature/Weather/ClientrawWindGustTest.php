<?php

declare(strict_types=1);

namespace Tests\Feature\Weather;

use App\Models\WeatherReading;
use App\Services\Weather\DailySummaryCalculator;
use App\Services\Weather\LocalFiles\ClientrawParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClientrawWindGustTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function parse(string $clock, string $wind, string $lastHour, string $at, string $lastMinute): array
    {
        [$hour, $minute] = explode(':', $clock);
        $fields = array_replace(array_fill(0, 178, '0.0'), [
            0 => '12345', 2 => $wind, 29 => $hour, 30 => $minute, 31 => '00', 35 => '2', 36 => '1',
            133 => $lastHour, 134 => $at, 140 => $lastMinute, 141 => '2027',
        ]);

        return (new ClientrawParser)->parseContent(implode(' ', $fields));
    }

    #[DataProvider('gusts')]
    public function test_the_gust_is_a_recent_one(float $knots, string ...$fields): void
    {
        $this->assertEqualsWithDelta($knots * 1.852, $this->parse(...$fields)['wind_gust'], 0.06);
    }

    /** @return array<string, array<int, float|string>> */
    public static function gusts(): array
    {
        return [
            'peak of an hour ago' => [6.5, '15:01', '6.5', '11', '14:02', '6'],
            'peak of six minutes ago' => [13, '03:20', '8.7', '13', '3:14AM', '10'],
            'old peak in the morning' => [2, '07:01', '0.0', '5', '6:16_AM', '2'],
            'recent peak in the evening' => [9, '21:35', '1.0', '9', '9:30PM', '2'],
            'recent peak after noon' => [9, '12:05', '1.0', '9', '12:01_PM', '2'],
            'recent peak after midnight' => [9, '00:05', '1.0', '9', '12:01_AM', '2'],
            'peak of ten minutes ago' => [2, '12:10', '1.0', '9', '12:00', '2'],
            'peak of yesterday' => [2, '00:04', '1.0', '20', '23:58', '2'],
            'no time and no last minute' => [5.2, '16:00', '2.6', '5.2', '--', '--'],
            'no time' => [5, '16:00', '2.6', '5', '--', '3'],
        ];
    }

    public function test_the_highest_gust_of_the_day_keeps_a_peak_between_two_readings(): void
    {
        // A gust of 30 knots at 14:02, while the file is read every five minutes.
        $readings = WeatherReading::hydrate([]);
        foreach (['14:00' => ['8', '13:20'], '14:05' => ['30', '14:02'], '14:10' => ['30', '14:02'], '14:15' => ['30', '14:02']] as $clock => [$peak, $at]) {
            $readings->push(new WeatherReading($this->parse($clock, '4.0', $peak, $at, '5') + ['rain_rate' => 0]));
        }

        $this->assertEqualsWithDelta([9.3, 55.6, 55.6, 9.3], $readings->pluck('wind_gust')->all(), 0.06);
        $this->assertEqualsWithDelta(55.6, app(DailySummaryCalculator::class)->calculate($readings, 'UTC')['wind_max'], 0.06);
    }
}
