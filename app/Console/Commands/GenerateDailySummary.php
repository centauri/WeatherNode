<?php

namespace App\Console\Commands;

use App\Models\DailySummary;
use App\Models\WeatherReading;
use App\Services\Weather\DailySummaryCalculator;
use App\Support\StationDay;
use Illuminate\Console\Command;

class GenerateDailySummary extends Command
{
    protected $signature = 'weather:summarize {date? : Date to summarize (Y-m-d format)}';
    protected $description = 'Generate daily summary from weather readings';

    public function handle(DailySummaryCalculator $calculator): int
    {
        $date = $this->argument('date') ?? StationDay::yesterday();

        $this->info("Generating summary for {$date}...");

        $readings = WeatherReading::onStationDay($date)->get();

        if ($readings->isEmpty()) {
            $this->warn("No readings found for {$date}");
            return Command::SUCCESS;
        }

        $data = $calculator->calculate($readings, StationDay::timezone());

        // Use whereDate for reliable lookup on both SQLite and MySQL
        $summary = DailySummary::whereDate('date', $date)->first();
        if ($summary) {
            $summary->fill($data)->save();
        } else {
            $summary = DailySummary::create(array_merge(['date' => $date], $data));
        }

        $this->info("Summary generated: High {$summary->temp_high}°C, Low {$summary->temp_low}°C, Humidity low {$summary->humidity_low}%, Rain {$summary->rain_total}mm");

        return Command::SUCCESS;
    }
}
