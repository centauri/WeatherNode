<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The numbers Weather Display writes for a missing sensor were saved as real
 * readings (#211). Left in place, the sensor check would now report every one
 * of those sensors as failed.
 *
 * No real sensor gives these values, whatever the source of the reading. Soil
 * moisture can be in centibars, where 200 is a real reading, so only the 255
 * itself goes.
 */
return new class extends Migration
{
    private const MISSING = [
        'temp_1' => 'NOT BETWEEN -99.9 AND 254.9',
        'temp_2' => 'NOT BETWEEN -99.9 AND 254.9',
        'temp_3' => 'NOT BETWEEN -99.9 AND 254.9',
        'humidity_1' => '<= -100',
        'humidity_2' => '<= -100',
        'humidity_3' => '<= -100',
        'soil_temp_1' => '= 100',
        'soil_moisture_1' => '= 255',
    ];

    public function up(): void
    {
        $changes = [];
        $where = [];
        foreach (self::MISSING as $column => $test) {
            $changes[$column] = DB::raw("CASE WHEN {$column} {$test} THEN NULL ELSE {$column} END");
            $where[] = "{$column} {$test}";
        }

        // One pass: this table can hold years of readings.
        DB::table('weather_readings')->whereRaw('('.implode(' OR ', $where).')')->update($changes);
    }

    public function down(): void
    {
        // These were never measurements, so there is nothing to bring back.
    }
};
