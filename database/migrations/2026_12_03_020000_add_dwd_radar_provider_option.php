<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add DWD as a selectable standalone radar provider on existing installs.
 */
return new class extends Migration
{
    private const OPTION = 'dwd:DWD';

    private const KEYS = ['radar.provider', 'radar.widget_provider'];

    public function up(): void
    {
        foreach (self::KEYS as $key) {
            $row = DB::table('settings')->where('key', $key)->first();
            if ($row === null) {
                continue;
            }

            $options = trim((string) ($row->options ?? ''));
            if ($options === '') {
                continue;
            }

            $pairs = array_values(array_filter(array_map('trim', explode(',', $options))));
            $existingKeys = array_map(fn (string $pair) => explode(':', $pair, 2)[0], $pairs);
            if (in_array('dwd', $existingKeys, true)) {
                continue;
            }

            $pairs[] = self::OPTION;

            DB::table('settings')
                ->where('key', $key)
                ->update([
                    'options' => implode(',', $pairs),
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        foreach (self::KEYS as $key) {
            $row = DB::table('settings')->where('key', $key)->first();
            if ($row === null) {
                continue;
            }

            $options = trim((string) ($row->options ?? ''));
            if ($options === '') {
                continue;
            }

            $pairs = array_values(array_filter(
                array_map('trim', explode(',', $options)),
                fn (string $pair) => $pair !== '' && explode(':', $pair, 2)[0] !== 'dwd'
            ));

            DB::table('settings')
                ->where('key', $key)
                ->update([
                    'options' => implode(',', $pairs),
                    'updated_at' => now(),
                ]);
        }
    }
};
