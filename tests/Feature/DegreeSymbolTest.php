<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ClimateRecord;
use App\Models\DailySummary;
use App\Models\WeatherReading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Temperatures on the history and statistics pages read "10.0 C" (#185). */
class DegreeSymbolTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function units(): array
    {
        return ['metric' => ['metric', 'C'], 'imperial' => ['imperial', 'F']];
    }

    #[DataProvider('units')]
    public function test_every_temperature_has_a_degree_symbol(string $units, string $letter): void
    {
        Carbon::setTestNow('2026-08-11 12:00:00');
        WeatherReading::create(['recorded_at' => '2026-08-10 12:00:00', 'temperature' => 15.0]);
        DailySummary::create(['date' => '2026-08-10', 'temp_high' => 20, 'temp_low' => 10, 'temp_avg' => 15]);
        ClimateRecord::create(['month' => 8, 'day' => 10, 'avg_high' => 22, 'avg_low' => 12, 'avg_temp' => 17]);

        foreach (['/history', '/history/2026-08-10', '/statistics'] as $page) {
            $html = $this->get($page.'?units='.$units)->assertOk()->getContent();

            $this->assertStringContainsString('°'.$letter, $html, $page);
            $this->assertDoesNotMatchRegularExpression('/\d '.$letter.'\b/', strip_tags($html), $page);
        }

        // The readings table of a day is filled in by the browser.
        $this->assertStringContainsString("'°F' : '°C'", $this->get('/history/2026-08-10')->getContent());
    }
}
