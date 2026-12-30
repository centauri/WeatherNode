<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Weather\StationDayRepair;
use Illuminate\Console\Command;
use RuntimeException;

class RepairStationDays extends Command
{
    protected $signature = 'weather:repair-days
        {--dry-run : Only show what would change}
        {--undo : Put back the values from before the repair}';

    protected $description = 'Repair day totals that were added up over the day of the server instead of the day at the station';

    public function handle(StationDayRepair $repair): int
    {
        try {
            if ($this->option('undo') && $this->option('dry-run')) {
                $this->error('Use --undo or --dry-run, not both.');

                return Command::FAILURE;
            }

            if ($this->option('undo')) {
                $result = $repair->undo();
                $this->info("Put back: {$result['readings']} reading time(s) and {$result['days']} day(s). Left alone: {$result['skipped']} day(s) that changed since.");

                return Command::SUCCESS;
            }

            if (! $repair->applies() || $repair->state()['status'] === 'done') {
                $this->info('Nothing to repair.');

                return Command::SUCCESS;
            }

            $plan = $repair->check(true, 0);
            while ($plan['phase'] !== 'ready') {
                $plan = $repair->check(false, 30);
            }

            $changed = count($plan['changes']);
            $this->info("Checked {$plan['days_checked']} day(s). To change: {$changed} day(s), of which {$plan['rain_changed']} with another rain total. Readings with a wrong time: {$plan['moved']}. Days from another source, left alone: {$plan['days_kept']}.");
            if ($this->option('dry-run')) {
                return Command::SUCCESS;
            }

            $result = $repair->apply();
            $this->info("Repaired: {$result['readings']} reading time(s) and {$result['days']} day(s). Undo with --undo.");

            return Command::SUCCESS;
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
