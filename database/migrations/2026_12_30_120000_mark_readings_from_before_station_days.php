<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Day totals used to follow the day of the server (#193). An install that has
 * readings at this point can have wrong ones, and gets the repair in
 * Settings → History. A new install does not.
 */
return new class extends Migration
{
    private const KEY = 'history.station_day_repair';

    public function up(): void
    {
        if (DB::table('weather_readings')->doesntExist()) {
            return;
        }

        DB::table('settings')->insertOrIgnore([
            'key' => self::KEY,
            'value' => json_encode(['status' => 'open']),
            'type' => 'json',
            'group' => 'internal',
            'description' => 'Repair of day totals from before station days',
            'options' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', self::KEY)->delete();
    }
};
