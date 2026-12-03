<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * KNMI HARMONIE via Open-Meteo.
 *
 * The forecast picker is built from the options string on
 * forecast.default_source. Existing installs never reseed, so the option has
 * to be appended here rather than only in the seeder.
 */
return new class extends Migration
{
    private const OPTION = 'fct_knmi_block.php:KNMI HARMONIE via Open-Meteo';

    public function up(): void
    {
        $row = DB::table('settings')->where('key', 'forecast.default_source')->first();

        if ($row === null) {
            return;
        }

        $options = (string) ($row->options ?? '');

        if ($options === '' || str_contains($options, 'fct_knmi_block.php')) {
            return;
        }

        DB::table('settings')
            ->where('key', 'forecast.default_source')
            ->update([
                'options' => $options.','.self::OPTION,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        $row = DB::table('settings')->where('key', 'forecast.default_source')->first();

        if ($row === null) {
            return;
        }

        $options = (string) ($row->options ?? '');

        DB::table('settings')
            ->where('key', 'forecast.default_source')
            ->update([
                'options' => trim(str_replace([','.self::OPTION, self::OPTION], '', $options), ','),
                'updated_at' => now(),
            ]);
    }
};
